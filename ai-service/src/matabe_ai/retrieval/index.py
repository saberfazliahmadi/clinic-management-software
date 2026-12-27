"""The approved passages of one clinic, ready for a search, and the memory that keeps them apart by clinic.

The database of Laravel is the only source. An index is a copy that can be lost at any time: then Laravel sends the
passages again."""

import time
from collections import OrderedDict, defaultdict
from collections.abc import Callable, Iterable, Iterator, Mapping, Sequence
from contextlib import contextmanager
from dataclasses import dataclass
from typing import Annotated, Literal

from pydantic import Field, StringConstraints

from matabe_ai.guidelines.candidates import MAX_LETTERS, MAX_LETTERS_OF_SECTION
from matabe_ai.guidelines.cues import Kind
from matabe_ai.guidelines.population import Population, population_of
from matabe_ai.retrieval.bm25 import Bm25
from matabe_ai.retrieval.concepts import concepts_in, concepts_of_words
from matabe_ai.retrieval.decompound import Decompounder
from matabe_ai.retrieval.embeddings import EmbeddedPassages
from matabe_ai.retrieval.fusion import RRF_K, reciprocal_rank_fusion
from matabe_ai.retrieval.normalize import Word, is_little, stems_of, tokens_of
from matabe_ai.retrieval.rerank import (
    FeatureReranker,
    PassageForReranker,
    QuestionForReranker,
    Reranker,
    Scored,
    boost_trusted,
)
from matabe_ai.retrieval.vectors import SparseVectors
from matabe_ai.schemas.envelope import StrictModel

MAX_PASSAGES = 5
# Of every fast list, and of the list that the reranker reads
MAX_CANDIDATES = 30
MAX_CLINICS = 50
# Of all clinics together
MAX_ENTRIES_IN_MEMORY = 20_000

_WEIGHT_OF_PART = 0.7
# The passage says it with another word or in the other language
_WEIGHT_OF_CONCEPT = 0.7
# Text, section and title
_WEIGHTS_OF_FIELDS = (1.0, 0.6, 0.6)

Sha256 = Annotated[str, StringConstraints(pattern=r"\A[0-9a-f]{64}\z")]
EntryId = Annotated[int, Field(ge=1)]
Score = Annotated[float, Field(ge=0)]
StageName = Literal["bm25", "vectors", "embeddings", "fusion", "rerank", "trust"]


class IndexEntry(StrictModel):
    id: EntryId
    sha256: Sha256
    text: Annotated[str, StringConstraints(min_length=1, max_length=MAX_LETTERS)]
    section: Annotated[str, StringConstraints(min_length=1, max_length=MAX_LETTERS_OF_SECTION)] | None
    title: Annotated[str, StringConstraints(min_length=1, max_length=255)]
    year: Annotated[int, Field(ge=0, le=9999)]
    language: Literal["de", "en"]
    kind: Kind
    population: Population
    guideline_population: Literal["adult", "child", "all"]
    trust_level: Annotated[int, Field(ge=1, le=2)]


class Hit(StrictModel):
    rank: Annotated[int, Field(ge=1)]
    id: EntryId
    score: Score


class Stage(StrictModel):
    name: StageName
    duration_ms: Annotated[float, Field(ge=0)]
    hits: Annotated[list[Hit], Field(max_length=MAX_CANDIDATES)]


class RetrievalTrace(StrictModel):
    """Numbers and codes only. The words that no passage has are given by their place in the question."""

    words: int
    compounds: int
    concepts: list[str]
    unknown_words: list[tuple[int, int]]
    reranker: str
    stages: list[Stage]


class FoundPassage(StrictModel):
    id: EntryId
    sha256: Sha256
    score: Score
    features: dict[str, float]


class SearchResult(StrictModel):
    outcome: Literal["ranked", "nothing_found", "index_missing", "not_searched"]
    passages: Annotated[list[FoundPassage], Field(max_length=MAX_PASSAGES)] = Field(default_factory=list)
    retrieval: RetrievalTrace | None = None


class ClinicIndex:
    def __init__(
        self,
        entries: Iterable[IndexEntry],
        version: str,
        embedded: EmbeddedPassages | None = None,
        reranker: Reranker | None = None,
    ) -> None:
        # Always the same order, so that the same passages give the same answer
        self.entries = sorted(entries, key=lambda entry: entry.id)
        self.version = version
        self._embedded = embedded
        self._reranker: Reranker = reranker or FeatureReranker()
        tokens = [_fields_of(entry) for entry in self.entries]
        self._compounds = Decompounder(
            {word.text for fields in tokens for field in fields for word in field if len(word.text) >= 5}
        )
        # The name of a drug is usually in the title, and it is no word of a list
        self._names = {
            stem
            for _, _, title in tokens
            for word in title
            if word.text.isalpha() and not is_little(word.text) and not self._means_something(word)
            for stem in stems_of(word.text)
        }
        self._bm25 = Bm25([self._terms_of(fields) for fields in tokens])
        self._concepts = [
            frozenset(code for field in fields for code in concepts_in(field, self._compounds)) for fields in tokens
        ]
        self._rarity_of_concepts = Bm25([dict.fromkeys(sorted(concepts), 1.0) for concepts in self._concepts])
        self._vectors = SparseVectors(
            ([word.text for field in fields for word in field if not is_little(word.text)], concepts)
            for fields, concepts in zip(tokens, self._concepts, strict=True)
        )

    @property
    def has_embeddings(self) -> bool:
        return self._embedded is not None

    def search(
        self,
        question: str,
        embedded_question: Sequence[float] | None = None,
        choose: Callable[[Sequence[IndexEntry]], Sequence[int]] | None = None,
    ) -> SearchResult:
        """choose() gets every passage that is good enough, the best first, and gives the places of those to show."""
        stages: list[Stage] = []
        tokens = tokens_of(question)
        codes = concepts_of_words(tokens, self._compounds)
        words = [
            _WordOfQuestion(word, self._ways_to_say(word), frozenset(found))
            for word, found in zip(tokens, codes, strict=True)
            if not is_little(word.text)
        ]
        concepts = set().union(*codes)

        with self._stage("bm25", stages) as by_words:
            by_words += self._bm25.search([word.ways for word in words])
        with self._stage("vectors", stages) as by_vectors:
            by_vectors += self._vectors.search([word.word.text for word in words], concepts)
        lists = [by_words, by_vectors]
        if self._embedded is not None and embedded_question is not None:
            with self._stage("embeddings", stages) as by_meaning:
                by_meaning += self._embedded.search(embedded_question)
            lists.append(by_meaning)
        with self._stage("fusion", stages) as fused:
            fused += reciprocal_rank_fusion([[place for place, _ in found[:MAX_CANDIDATES]] for found in lists])
        with self._stage("rerank", stages) as reranked:
            scored = self._rerank(question, words, concepts, fused[:MAX_CANDIDATES], dict(by_vectors), len(lists))
            reranked += [(passage.place, passage.score) for passage in scored]
        with self._stage("trust", stages) as shown:
            good = [passage for passage in scored if passage.score >= self._reranker.lowest_score]
            places = choose([self.entries[passage.place] for passage in good]) if choose else range(len(good))
            chosen = [good[place] for place in places][:MAX_PASSAGES]
            trusted = {passage.place for passage in chosen if self.entries[passage.place].trust_level > 1}
            chosen = boost_trusted(chosen, trusted)
            shown += [(passage.place, passage.score) for passage in chosen]

        return SearchResult(
            outcome="ranked" if chosen else "nothing_found",
            passages=[
                FoundPassage(
                    id=self.entries[passage.place].id,
                    sha256=self.entries[passage.place].sha256,
                    score=round(passage.score, 4),
                    features=passage.features,
                )
                for passage in chosen
            ],
            retrieval=RetrievalTrace(
                words=len(words),
                compounds=sum(bool(self._compounds.split(word.word.text)) for word in words),
                concepts=sorted(concepts),
                unknown_words=[(word.word.start, word.word.end) for word in words if self._is_unknown(word)],
                reranker=self._reranker.name,
                stages=stages,
            ),
        )

    @contextmanager
    def _stage(self, name: StageName, stages: list[Stage]) -> Iterator[list[tuple[int, float]]]:
        """Collects places with their scores in the order of the stage and notes how long it took."""
        started_at = time.perf_counter()
        found: list[tuple[int, float]] = []
        yield found
        duration_ms = round((time.perf_counter() - started_at) * 1000, 3)
        hits = [
            Hit(rank=rank, id=self.entries[place].id, score=round(score, 4))
            for rank, (place, score) in enumerate(found[:MAX_CANDIDATES], start=1)
        ]
        stages.append(Stage(name=name, duration_ms=duration_ms, hits=hits))

    def _terms_of(self, fields: Sequence[Sequence[Word]]) -> dict[str, float]:
        terms: defaultdict[str, float] = defaultdict(float)
        for words, weight in zip(fields, _WEIGHTS_OF_FIELDS, strict=True):
            for word in words:
                if not is_little(word.text):
                    for term in dict.fromkeys((*stems_of(word.text), *self._compounds.split(word.text))):
                        terms[term] += weight
        return dict(terms)

    def _ways_to_say(self, word: Word) -> dict[str, float]:
        parts = dict.fromkeys(self._compounds.split(word.text), _WEIGHT_OF_PART)
        return parts | dict.fromkeys(stems_of(word.text), 1.0)

    def _means_something(self, word: Word) -> bool:
        return bool(self._compounds.split(word.text) or concepts_in([word], self._compounds))

    def _is_unknown(self, word: "_WordOfQuestion") -> bool:
        return not word.concepts and not any(way in self._bm25 for way in word.ways)

    def _names_in(self, words: Sequence["_WordOfQuestion"]) -> list["_WordOfQuestion"]:
        """If no title has a word of the question, an unknown word is probably a drug without a guideline."""
        known = [word for word in words if not self._names.isdisjoint(stems_of(word.word.text))]
        return known or [word for word in words if self._is_unknown(word)]

    def _rerank(
        self,
        question: str,
        words: Sequence["_WordOfQuestion"],
        concepts: set[str],
        candidates: Sequence[tuple[int, float]],
        similarity: Mapping[int, float],
        number_of_lists: int,
    ) -> list[Scored]:
        shares = self._shares_of(words)
        names = self._names_in(words)
        shares_of_names = self._shares_of(names)
        rarity = {code: self._rarity_of_concepts.idf(code) for code in sorted(concepts)}
        asked = population_of(question)
        passages = [
            PassageForReranker(
                place=place,
                text=self.entries[place].text,
                kind=self.entries[place].kind,
                population=population_of_entry(self.entries[place]),
                words=shares.get(place, 0),
                subject=shares_of_names.get(place, 0) if names else None,
                concepts=sum(value for code, value in rarity.items() if code in self._concepts[place])
                / sum(rarity.values())
                if rarity
                else None,
                similarity=similarity.get(place, 0),
                fusion=min(1.0, score * (RRF_K + 1) / number_of_lists),
            )
            for place, score in candidates
        ]
        about = QuestionForReranker(question, frozenset(concepts), None if asked == "unclear" else asked)
        return sorted(
            self._reranker.rerank(about, passages), key=lambda passage: (-round(passage.score, 6), passage.place)
        )

    def _shares_of(self, words: Sequence["_WordOfQuestion"]) -> dict[int, float]:
        """How much of the question each passage has. A word that no passage has counts as a very rare one."""
        total = 0.0
        shares: dict[int, float] = {}
        for word in words:
            total += (rarity := min(self._bm25.idf(term) for term in word.ways))
            best = {place: _WEIGHT_OF_CONCEPT for place, codes in enumerate(self._concepts) if word.concepts & codes}
            for term, weight in word.ways.items():
                for place in self._bm25.places_of(term):
                    best[place] = max(best.get(place, 0), weight)
            for place, weight in best.items():
                shares[place] = shares.get(place, 0) + weight * rarity
        return {place: min(1.0, share / total) for place, share in shares.items()}


@dataclass(frozen=True)
class _WordOfQuestion:
    word: Word
    # Its stems and the parts of a compound, with their weights
    ways: Mapping[str, float]
    concepts: frozenset[str]


def _fields_of(entry: IndexEntry) -> tuple[list[Word], list[Word], list[Word]]:
    return tokens_of(entry.text), tokens_of(entry.section or ""), tokens_of(entry.title)


def population_of_entry(entry: IndexEntry) -> str | None:
    if entry.population != "unclear":
        return entry.population
    return None if entry.guideline_population == "all" else entry.guideline_population


class IndexStore:
    """One index for each clinic. The id of the clinic has to come from the signature."""

    def __init__(self, max_clinics: int = MAX_CLINICS, max_entries: int = MAX_ENTRIES_IN_MEMORY) -> None:
        self._max_clinics = max_clinics
        self._max_entries = max_entries
        self._indexes: OrderedDict[int, ClinicIndex] = OrderedDict()

    def put(self, clinic_id: int, index: ClinicIndex) -> None:
        self._indexes[clinic_id] = index
        self._indexes.move_to_end(clinic_id)
        # The new one always stays. A clinic that lost its index only has to send it again
        while len(self._indexes) > 1 and self._is_too_large():
            self._indexes.popitem(last=False)

    def _is_too_large(self) -> bool:
        entries = sum(len(index.entries) for index in self._indexes.values())
        return len(self._indexes) > self._max_clinics or entries > self._max_entries

    def find(self, clinic_id: int, version: str) -> ClinicIndex | None:
        index = self._indexes.get(clinic_id)
        if index is None or index.version != version:
            return None
        self._indexes.move_to_end(clinic_id)
        return index

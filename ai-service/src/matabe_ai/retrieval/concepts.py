"""Words of both languages that stand for the same idea. They only help to find a passage."""

from collections.abc import Iterator, Sequence

from matabe_ai.retrieval.decompound import Decompounder
from matabe_ai.retrieval.normalize import Word, stem_of, tokens_of
from matabe_ai.retrieval.vocabulary import CONCEPTS

type _Terms = dict[tuple[str, ...], set[str]]


def _terms_of(language: str) -> _Terms:
    terms: _Terms = {}
    for concept in CONCEPTS:
        for term in getattr(concept, language):
            stems = tuple(stem_of(word.text, language) for word in tokens_of(term))
            terms.setdefault(stems, set()).update((concept.code, *concept.broader))
    return terms


def _parts_of_terms() -> _Terms:
    """The German terms as they look inside of a longer compound: Tages-höchst-dosis has the term Höchst-dosis."""
    compounds = Decompounder()
    terms: _Terms = {}
    for concept in CONCEPTS:
        for term in concept.de:
            words = tokens_of(term)
            if len(words) == 1:
                parts = compounds.split(words[0].text) or (stem_of(words[0].text, "de"),)
                terms.setdefault(parts, set()).update((concept.code, *concept.broader))
    return terms


_TERMS = {language: _terms_of(language) for language in ("de", "en")}
_PARTS = _parts_of_terms()
_LONGEST = max(len(term) for terms in (*_TERMS.values(), _PARTS) for term in terms)


def concepts_of_words(words: Sequence[Word], compounds: Decompounder) -> list[set[str]]:
    """The concepts that each word is a part of. A phrase needs all its words in this order, so pass the little words
    too: "how much" is one of the phrases."""
    found: list[set[str]] = [set() for _ in words]
    for language, terms in _TERMS.items():
        stems = [stem_of(word.text, language) for word in words]
        for start, length, codes in _find(stems, terms):
            for place in range(start, start + length):
                found[place] |= codes
    for place, word in enumerate(words):
        for _, _, codes in _find(compounds.split(word.text), _PARTS):
            found[place] |= codes
    return found


def concepts_in(words: Sequence[Word], compounds: Decompounder) -> set[str]:
    return set().union(*concepts_of_words(words, compounds))


def _find(stems: Sequence[str], terms: _Terms) -> Iterator[tuple[int, int, set[str]]]:
    for start in range(len(stems)):
        for length in range(1, min(_LONGEST, len(stems) - start) + 1):
            if codes := terms.get(tuple(stems[start : start + length])):
                yield start, length, codes

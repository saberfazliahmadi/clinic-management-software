"""The second stage: a closer look at the few passages that the fast search found.

FeatureReranker is a weighted sum of simple features and no neural network. A cross-encoder can take its place later: it
only needs a name and the method rerank()."""

from collections.abc import Collection, Mapping, Sequence
from dataclasses import dataclass, field
from typing import ClassVar, Protocol

# A second doctor confirmed the passage. Only a tie or nearly a tie can change its order
TRUST_BOOST = 0.02

# What the question asks for, and the kind of passage that usually answers it
_KIND_OF_CONCEPT = {
    "dose": "dose",
    "maximum": "dose",
    "not_allowed": "contraindication",
    "emergency": "red_flag",
}


@dataclass(frozen=True)
class QuestionForReranker:
    text: str
    concepts: frozenset[str]
    population: str | None


@dataclass(frozen=True)
class PassageForReranker:
    place: int
    text: str
    kind: str
    population: str | None
    # How much of the question the passage has, between 0 and 1. Rare words and concepts count more
    words: float
    # The same for the names in the question, such as the drug. None: the question has no name
    subject: float | None
    # None: the question has no known concept
    concepts: float | None
    similarity: float
    fusion: float


@dataclass(frozen=True)
class Scored:
    place: int
    # Between 0 and 1. It is no probability
    score: float
    features: dict[str, float] = field(default_factory=dict)


class Reranker(Protocol):
    @property
    def name(self) -> str: ...

    @property
    def lowest_score(self) -> float:
        """A passage below it is not shown."""
        ...

    def rerank(self, question: QuestionForReranker, passages: Sequence[PassageForReranker]) -> list[Scored]: ...


class FeatureReranker:
    name = "features_v1"
    # This one and the weights were chosen with the tuning set of evaluation/
    lowest_score = 0.4
    weights: ClassVar[Mapping[str, float]] = {
        "words": 0.25,
        "subject": 0.2,
        "concepts": 0.25,
        "similarity": 0.1,
        "fusion": 0.05,
        "kind": 0.05,
        "population": 0.1,
    }
    # The question names a drug and the passage is about another one, however well the rest fits
    factor_without_subject = 0.6

    def rerank(self, question: QuestionForReranker, passages: Sequence[PassageForReranker]) -> list[Scored]:
        return [self._score(question, passage) for passage in passages]

    def _score(self, question: QuestionForReranker, passage: PassageForReranker) -> Scored:
        kinds = {_KIND_OF_CONCEPT[concept] for concept in question.concepts if concept in _KIND_OF_CONCEPT}
        features = {
            "words": passage.words,
            "subject": 0.5 if passage.subject is None else passage.subject,
            # Without a known concept the words have to say it all
            "concepts": passage.words if passage.concepts is None else passage.concepts,
            "similarity": passage.similarity,
            "fusion": passage.fusion,
            "kind": float(passage.kind in kinds) if kinds else 0.5,
            "population": _fit_of(question.population, passage.population),
        }
        score = sum(self.weights[name] * value for name, value in features.items())
        if passage.subject == 0:
            score *= self.factor_without_subject
        return Scored(passage.place, score, {name: round(value, 4) for name, value in features.items()})


def _fit_of(asked: str | None, given: str | None) -> float:
    """A passage about the other group only moves down. It is never left out for this reason."""
    if asked is None or given is None:
        return 0.5
    return float(asked == given)


def boost_trusted(passages: Sequence[Scored], trusted: Collection[int]) -> list[Scored]:
    """Gives a new order to the passages that are already chosen, so it can not push another passage off the page."""
    boosted = [
        Scored(p.place, min(1.0, p.score + TRUST_BOOST) if p.place in trusted else p.score, p.features)
        for p in passages
    ]
    return sorted(boosted, key=lambda passage: -passage.score)

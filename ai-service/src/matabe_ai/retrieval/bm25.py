"""Okapi BM25: a rare word counts more than a common one, and a long text needs more of them."""

import math
from collections.abc import Mapping, Sequence

_K1 = 1.2
_B = 0.5


class Bm25:
    def __init__(self, texts: Sequence[Mapping[str, float]]) -> None:
        """Each text is given by its terms and how often they are in it. A term of a title can count less than 1."""
        self._size = len(texts)
        lengths = [sum(terms.values()) for terms in texts]
        average = (sum(lengths) / len(lengths) if lengths else 0) or 1
        self._norms = [_K1 * (1 - _B + _B * length / average) for length in lengths]
        self._postings: dict[str, list[tuple[int, float]]] = {}
        for place, terms in enumerate(texts):
            for term, count in terms.items():
                self._postings.setdefault(term, []).append((place, count))

    def __contains__(self, term: str) -> bool:
        return term in self._postings

    def idf(self, term: str) -> float:
        """The highest value for a term that no text has."""
        count = len(self._postings.get(term, ()))
        return math.log(1 + (self._size - count + 0.5) / (count + 0.5))

    def places_of(self, term: str) -> list[int]:
        return [place for place, _ in self._postings.get(term, ())]

    def search(self, words: Sequence[Mapping[str, float]]) -> list[tuple[int, float]]:
        """Each word of the question comes with all ways to say it and their weights. Only the best way counts."""
        scores: dict[int, float] = {}
        for ways in words:
            best: dict[int, float] = {}
            for term, weight in ways.items():
                idf = self.idf(term)
                for place, count in self._postings.get(term, ()):
                    score = weight * idf * count * (_K1 + 1) / (count + self._norms[place])
                    best[place] = max(best.get(place, 0), score)
            for place, score in best.items():
                scores[place] = scores.get(place, 0) + score
        return sorted(scores.items(), key=lambda entry: (-entry[1], entry[0]))

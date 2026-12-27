"""Vectors without a trained model: pieces of 3 and 4 letters, and the concepts of concepts_de_en.json.

The pieces find spelling mistakes and words that look alike in both languages. The concepts find words that do not. This
is less than a neural embedding: a word that is in no list and looks different is not found."""

import math
from array import array
from collections import Counter
from collections.abc import Collection, Iterable, Sequence

_LETTERS = str.maketrans({"ä": "a", "ö": "o", "ü": "u", "k": "c", "z": "c", "y": "i"})
_SHARE_OF_LETTERS = 0.5


class _Space:
    """TF-IDF vectors with length 1, kept by feature, so that a search touches only what it needs."""

    def __init__(self, texts: Sequence[Counter[str]]) -> None:
        self._size = len(texts)
        self._count = Counter(feature for text in texts for feature in text)
        self._places: dict[str, array[int]] = {}
        self._weights: dict[str, array[float]] = {}
        for place, text in enumerate(texts):
            for feature, weight in self._vector_of(text).items():
                self._places.setdefault(feature, array("I")).append(place)
                self._weights.setdefault(feature, array("d")).append(weight)

    def _vector_of(self, text: Counter[str]) -> dict[str, float]:
        weights = {
            feature: (1 + math.log(count)) * math.log(1 + (self._size + 1) / (self._count[feature] + 0.5))
            for feature, count in sorted(text.items())
        }
        length = math.sqrt(math.fsum(weight * weight for weight in weights.values()))
        return {feature: weight / length for feature, weight in weights.items()} if length else {}

    def similarities_to(self, text: Counter[str]) -> dict[int, float]:
        found: dict[int, float] = {}
        for feature, weight in self._vector_of(text).items():
            for place, other in zip(self._places.get(feature, ()), self._weights.get(feature, ()), strict=True):
                found[place] = found.get(place, 0) + weight * other
        return found


class SparseVectors:
    def __init__(self, texts: Iterable[tuple[Sequence[str], Collection[str]]]) -> None:
        """Each text is given by its words and its concepts."""
        all_texts = list(texts)
        self._letters = _Space([_pieces_of(words) for words, _ in all_texts])
        self._concepts = _Space([Counter(concepts) for _, concepts in all_texts])

    def search(self, words: Sequence[str], concepts: Collection[str]) -> list[tuple[int, float]]:
        """The cosine of both parts. A question without a known concept has only its letters."""
        share = _SHARE_OF_LETTERS if concepts else 1
        scores = {place: share * score for place, score in self._letters.similarities_to(_pieces_of(words)).items()}
        for place, score in self._concepts.similarities_to(Counter(concepts)).items():
            scores[place] = scores.get(place, 0) + (1 - share) * score
        return sorted(((place, min(1.0, score)) for place, score in scores.items()), key=lambda e: (-e[1], e[0]))


def _pieces_of(words: Sequence[str]) -> Counter[str]:
    pieces: Counter[str] = Counter()
    for word in words:
        padded = f"<{word.translate(_LETTERS).replace('ph', 'f').replace('th', 't')}>"
        for length in (3, 4):
            pieces.update(padded[start : start + length] for start in range(max(1, len(padded) - length + 1)))
    return pieces

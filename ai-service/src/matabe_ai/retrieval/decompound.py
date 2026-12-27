"""Cuts German compounds into words that are known: "Nierenfunktionsstörung" is Niere, Funktion and Störung."""

from collections.abc import Iterable

from matabe_ai.retrieval.normalize import stem_of
from matabe_ai.retrieval.vocabulary import GERMAN_WORDS

_LINKS = ("", "s", "es", "n", "en", "e", "er")
_SHORTEST_COMPOUND = 7
_LONGEST_COMPOUND = 60
_SHORTEST_PART = 4
# Too short for the rule above, but part of many words
_SHORT_PARTS = frozenset({"tag"})
_MOST_PARTS = 4


class Decompounder:
    def __init__(self, words_of_the_clinic: Iterable[str] = ()) -> None:
        self._known = {
            word
            for word in (known.lower().replace("ß", "ss") for known in (*GERMAN_WORDS, *words_of_the_clinic))
            if len(word) >= _SHORTEST_PART or word in _SHORT_PARTS
        }
        self._stems = {stem_of(word, "de") for word in self._known}
        self._cache: dict[str, tuple[str, ...]] = {}

    def split(self, word: str) -> tuple[str, ...]:
        """The stems of the parts, or nothing if the word is no compound of known words."""
        if not _SHORTEST_COMPOUND <= len(word) <= _LONGEST_COMPOUND or not word.isalpha():
            return ()
        if word not in self._cache:
            parts = self._cut(word, _MOST_PARTS)
            # A known part can be a compound too: Tages-höchstdosis
            self._cache[word] = tuple(stem for part in parts for stem in (self.split(part) or (stem_of(part, "de"),)))
        return self._cache[word]

    def _cut(self, word: str, most_parts: int) -> tuple[str, ...]:
        """The way with the fewest parts. Of these the one with the shortest first part."""
        best: tuple[str, ...] = ()
        for end in range(3, len(word) - 2):
            head = self._head_of(word[:end])
            tail = self._parts_of(word[end:], most_parts - 1) if head else ()
            if head and tail and (not best or len(tail) + 1 < len(best)):
                best = (head, *tail)
        return best

    def _parts_of(self, word: str, most_parts: int) -> tuple[str, ...]:
        if self._can_end_with(word):
            return (word,)
        return self._cut(word, most_parts) if most_parts > 1 else ()

    def _can_end_with(self, part: str) -> bool:
        return part in self._known or (len(part) >= _SHORTEST_PART and stem_of(part, "de") in self._stems)

    def _head_of(self, part: str) -> str | None:
        for link in _LINKS:
            if part.endswith(link) and part[: len(part) - len(link)] in self._known:
                return part[: len(part) - len(link)]
        return None

"""Cuts a text into words and brings their forms together."""

import re
import unicodedata
from dataclasses import dataclass
from functools import lru_cache
from pathlib import Path

import snowballstemmer

LANGUAGES = {"de": "german", "en": "english"}

# What the redaction left behind is not a word of the question
_WORD = re.compile(r"\[[A-Z]+(?::[0-9]{4})?\]|\d+(?:[.,]\d+)?|[^\W\d_]+")
# German and English words that do not help to find a passage
_LITTLE_WORDS = frozenset((Path(__file__).parent / "little_words.txt").read_text(encoding="utf-8").split())
_FOLDED = str.maketrans({"ß": "ss"})
_STEMMERS = {language: snowballstemmer.stemmer(name) for language, name in LANGUAGES.items()}


@dataclass(frozen=True)
class Word:
    text: str
    # The place in the text, so that a page can show the word again
    start: int
    end: int


def tokens_of(text: str) -> list[Word]:
    """Every word and number, also the little ones, because "how much" and "not more than" have a meaning."""
    found = []
    for match in _WORD.finditer(text):
        if match[0].startswith("["):
            continue
        word = unicodedata.normalize("NFC", match[0]).lower().translate(_FOLDED).replace(",", ".")
        found.append(Word(word, match.start(), match.end()))
    return found


def is_little(word: str) -> bool:
    return word in _LITTLE_WORDS or (len(word) == 1 and not word.isdigit())


def words_of(text: str) -> list[Word]:
    return [word for word in tokens_of(unicodedata.normalize("NFC", text)) if not is_little(word.text)]


@lru_cache(maxsize=50_000)
def stem_of(word: str, language: str) -> str:
    stem: str = _STEMMERS[language].stemWord(word)
    return stem


def stems_of(word: str) -> tuple[str, ...]:
    """The German stem and the English one if it is another, because nobody says in which language a question is."""
    if not word.isalpha():
        return (word,)
    german, english = stem_of(word, "de"), stem_of(word, "en")
    return (german,) if german == english else (german, english)

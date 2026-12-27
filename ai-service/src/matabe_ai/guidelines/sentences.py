"""Divides a paragraph into sentences. In doubt two of them stay together: a half one misleads."""

import re

_ABBREVIATIONS = {
    *("abb", "abs", "allg", "bzgl", "bzw", "ca", "dr", "etc", "evtl", "ggf", "inkl", "insb", "max", "min", "mind"),
    *("nr", "prof", "s", "sog", "st", "tab", "tgl", "usw", "vgl", "zzgl", "approx", "e.g", "fig", "i.e", "incl", "no"),
    *("resp", "vs", "i.v", "p.o", "s.c", "i.m", "u.a", "z.b", "d.h", "o.g", "std", "wo"),
}
_POSSIBLE_END = re.compile(r"[.!?][)\"“”']?\s+(?=[A-ZÄÖÜ0-9(\"„“])")


def sentences_of(text: str) -> list[str]:
    sentences: list[str] = []
    start = 0
    for end in _POSSIBLE_END.finditer(text):
        word = text[start : end.start()].rsplit(" ", 1)[-1].lstrip('("„“').lower()
        if text[end.start()] == "." and (word in _ABBREVIATIONS or len(word) == 1 or word.isdigit()):
            continue
        sentences.append(text[start : end.end()].strip())
        start = end.end()
    rest = text[start:].strip()
    return [*sentences, rest] if rest else sentences

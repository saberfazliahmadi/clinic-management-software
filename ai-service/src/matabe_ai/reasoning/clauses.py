"""Facts and rules as Horn clauses: a rule has one result and only conditions that have to be true.

There is no "not", so a new fact can add a result but never take one away. Nothing is counted or made up, so every
search comes to an end."""

import re
from collections.abc import Sequence
from dataclasses import dataclass

# The only condition that is not a fact: two values are not the same
DIFFERENT = "different"

_ATOM = re.compile(r"([a-z][a-z0-9_]*)\((\w+(?:, ?\w+)*)\)")


@dataclass(frozen=True, slots=True)
class Variable:
    name: str


@dataclass(frozen=True, slots=True)
class Atom:
    """A statement like takes(part_1, fampridine). It is a fact when no term of it is a variable."""

    predicate: str
    terms: tuple[str | Variable, ...]


@dataclass(frozen=True, slots=True)
class Rule:
    name: str
    head: Atom
    body: tuple[Atom, ...]

    def __post_init__(self) -> None:
        bound = {term for atom in self.body if atom.predicate != DIFFERENT for term in atom.terms}
        used = [self.head, *(atom for atom in self.body if atom.predicate == DIFFERENT)]
        if self.head.predicate == DIFFERENT or not any(atom.predicate != DIFFERENT for atom in self.body):
            raise ValueError(f"the rule {self.name} needs a condition that is a fact")
        if any(isinstance(term, Variable) and term not in bound for atom in used for term in atom.terms):
            raise ValueError(f"the rule {self.name} uses a variable that no fact fills")
        if any(atom.predicate == DIFFERENT and len(atom.terms) != 2 for atom in self.body):
            raise ValueError(f"the rule {self.name} has to compare two values")


def parse_atom(text: str) -> Atom:
    """A name with a capital letter is a variable, as in takes(D, fampridine)."""
    match = _ATOM.fullmatch(text)
    if match is None:
        raise ValueError(f"{text!r} is not an atom")
    terms = (term.strip() for term in match[2].split(","))
    return Atom(match[1], tuple(Variable(term) if term[0].isupper() else term for term in terms))


def parse_rule(name: str, head: str, body: Sequence[str]) -> Rule:
    return Rule(name, parse_atom(head), tuple(parse_atom(text) for text in body))

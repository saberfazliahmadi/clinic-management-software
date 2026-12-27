"""What the forward and the backward search have in common. The checker does not use it on purpose."""

from collections.abc import Iterable, Iterator, Mapping
from dataclasses import dataclass

from matabe_ai.reasoning.clauses import DIFFERENT, Atom, Variable

Bindings = Mapping[Variable, str]


@dataclass(frozen=True, slots=True)
class Proof:
    """A given fact has no rule. Every other fact has the rule and the proofs of its conditions, in the same order."""

    fact: Atom
    rule: str | None = None
    because: tuple["Proof", ...] = ()


def fill(atom: Atom, bindings: Bindings) -> Atom:
    return Atom(atom.predicate, tuple(bindings.get(t, t) if isinstance(t, Variable) else t for t in atom.terms))


def match(pattern: Atom, fact: Atom, bindings: Bindings) -> dict[Variable, str] | None:
    """The values that make the pattern the same as the fact, or None."""
    if pattern.predicate != fact.predicate or len(pattern.terms) != len(fact.terms):
        return None
    result = dict(bindings)
    for term, value in zip(pattern.terms, fact.terms, strict=True):
        if isinstance(value, Variable):
            return None
        if (result.setdefault(term, value) if isinstance(term, Variable) else term) != value:
            return None
    return result


def matches(
    pattern: Atom, candidates: Iterable[Proof], bindings: Bindings
) -> Iterator[tuple[dict[Variable, str], Proof]]:
    for proof in candidates:
        result = match(pattern, proof.fact, bindings)
        if result is not None:
            yield result, proof


def prove_different(atom: Atom) -> Proof | None:
    return Proof(atom, DIFFERENT) if atom.terms[0] != atom.terms[1] else None


def order_of(body: tuple[Atom, ...], first: int | None = None) -> list[int]:
    """The order in which to look at the conditions. Next comes the one that shares the most values with those before,
    because it has the fewest candidates. A comparison waits until the facts gave both of its values."""
    order = [] if first is None else [first]
    known = {term for place in order for term in body[place].terms}
    left = [place for place in range(len(body)) if place != first]
    while left:
        place = max(left, key=lambda place: _value_of_next(body[place], known))
        left.remove(place)
        order.append(place)
        known.update(body[place].terms)
    return order


def _value_of_next(atom: Atom, known: set[str | Variable]) -> float:
    given = sum(not isinstance(term, Variable) or term in known for term in atom.terms)
    if atom.predicate == DIFFERENT:
        return 2.0 if given == len(atom.terms) else -1.0
    return given / len(atom.terms)

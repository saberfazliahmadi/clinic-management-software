"""From the facts to all results. In every round at least one condition has to come from the round before."""

from collections import defaultdict
from collections.abc import Iterable, Iterator, Sequence

from matabe_ai.reasoning.clauses import DIFFERENT, Atom, Rule
from matabe_ai.reasoning.proofs import Bindings, Proof, fill, matches, order_of, prove_different


def derive(facts: Iterable[Atom], rules: Sequence[Rule]) -> dict[Atom, Proof]:
    """Every fact that is true, with its first proof. The conditions of a proof were always proved before it."""
    known: dict[Atom, Proof] = {}
    by_predicate: dict[str, list[Proof]] = defaultdict(list)
    newest = {fact: Proof(fact) for fact in facts}
    while newest:
        known |= newest
        newest_by_predicate: dict[str, list[Proof]] = defaultdict(list)
        for proof in newest.values():
            by_predicate[proof.fact.predicate].append(proof)
            newest_by_predicate[proof.fact.predicate].append(proof)
        found: dict[Atom, Proof] = {}
        for rule in rules:
            for place, atom in enumerate(rule.body):
                if atom.predicate in newest_by_predicate:
                    for proof in _apply(rule, place, newest_by_predicate, by_predicate):
                        if proof.fact not in known:
                            found.setdefault(proof.fact, proof)
        newest = found
    return known


def _apply(
    rule: Rule, new_place: int, newest: dict[str, list[Proof]], known: dict[str, list[Proof]]
) -> Iterator[Proof]:
    order = order_of(rule.body, new_place)

    def search(step: int, bindings: Bindings, reasons: dict[int, Proof]) -> Iterator[Proof]:
        if step == len(order):
            because = tuple(reasons[place] for place in range(len(rule.body)))
            yield Proof(fill(rule.head, bindings), rule.name, because)
            return
        place = order[step]
        atom = rule.body[place]
        if atom.predicate == DIFFERENT:
            reason = prove_different(fill(atom, bindings))
            if reason:
                yield from search(step + 1, bindings, reasons | {place: reason})
            return
        candidates = newest if step == 0 else known
        for more_bindings, reason in matches(atom, candidates.get(atom.predicate, ()), bindings):
            yield from search(step + 1, more_bindings, reasons | {place: reason})

    return search(0, {}, {})

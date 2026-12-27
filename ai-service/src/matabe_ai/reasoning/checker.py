"""Checks a proof step by step. It shares no code with the two searches, so that a mistake there is noticed here."""

from collections.abc import Collection, Sequence

from matabe_ai.reasoning.clauses import Atom, Rule
from matabe_ai.reasoning.proofs import Proof


def is_valid(proof: Proof, facts: Collection[Atom], rules: Sequence[Rule]) -> bool:
    given = set(facts)
    rule_of = {rule.name: rule for rule in rules}
    checked: set[int] = set()
    # A list and not a function that calls itself, so a long proof can not reach the limit of Python
    to_check = [proof]
    while to_check:
        step = to_check.pop()
        if id(step) in checked:
            continue
        checked.add(id(step))
        if not _is_valid_step(step, given, rule_of):
            return False
        to_check.extend(step.because)
    return True


def _is_valid_step(step: Proof, given: set[Atom], rule_of: dict[str, Rule]) -> bool:
    if not all(isinstance(term, str) for term in step.fact.terms):
        return False
    if step.fact.predicate == "different":
        return step.rule == "different" and not step.because and len(set(step.fact.terms)) == 2 == len(step.fact.terms)
    if step.rule is None:
        return not step.because and step.fact in given
    rule = rule_of.get(step.rule)
    if rule is None or len(step.because) != len(rule.body):
        return False
    values: dict[object, object] = {}
    for written, proved in [(rule.head, step.fact), *zip(rule.body, (r.fact for r in step.because), strict=True)]:
        if written.predicate != proved.predicate or len(written.terms) != len(proved.terms):
            return False
        for term, value in zip(written.terms, proved.terms, strict=True):
            expected = term if isinstance(term, str) else values.setdefault(term, value)
            if expected != value:
                return False
    return True

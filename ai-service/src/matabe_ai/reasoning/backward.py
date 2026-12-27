"""From a question back to the facts. The answers to every question are kept in a table, so a rule that needs itself
does not run in a circle and no question is worked out twice."""

from collections import defaultdict
from collections.abc import Iterable, Iterator, Sequence

from matabe_ai.reasoning.clauses import DIFFERENT, Atom, Rule, Variable
from matabe_ai.reasoning.proofs import Bindings, Proof, fill, match, matches, order_of, prove_different

# The question with None for every value that is still open
_Question = tuple[str, tuple[str | None, ...]]


def prove(goal: Atom, facts: Iterable[Atom], rules: Sequence[Rule]) -> list[Proof]:
    """A proof for every fact that fits the goal, and an empty list when there is none."""
    return [proof for proof in _Search(facts, rules).answers_to(goal) if match(goal, proof.fact, {}) is not None]


class _Search:
    def __init__(self, facts: Iterable[Atom], rules: Sequence[Rule]) -> None:
        self._facts: dict[str, list[Proof]] = defaultdict(list)
        for fact in dict.fromkeys(facts):
            self._facts[fact.predicate].append(Proof(fact))
        self._rules: dict[str, list[Rule]] = defaultdict(list)
        for rule in rules:
            self._rules[rule.head.predicate].append(rule)
        self._table: dict[_Question, dict[Atom, Proof]] = {}
        self._asked_in_this_round: set[_Question] = set()
        self._has_new_answer = True

    def answers_to(self, goal: Atom) -> list[Proof]:
        answers: list[Proof] = []
        # A question inside of itself gets the answers known so far, so repeat until a round adds nothing
        while self._has_new_answer:
            self._has_new_answer = False
            self._asked_in_this_round = set()
            answers = list(self._ask(goal))
        return answers

    def _ask(self, goal: Atom) -> list[Proof]:
        question = (goal.predicate, tuple(None if isinstance(term, Variable) else term for term in goal.terms))
        answers = self._table.setdefault(question, {})
        if question not in self._asked_in_this_round:
            self._asked_in_this_round.add(question)
            for proof in self._work_out(question):
                if proof.fact not in answers:
                    answers[proof.fact] = proof
                    self._has_new_answer = True
        return list(answers.values())

    def _work_out(self, question: _Question) -> Iterator[Proof]:
        predicate, values = question
        open_goal = Atom(predicate, tuple(value or Variable(str(place)) for place, value in enumerate(values)))
        for _, proof in matches(open_goal, self._facts.get(predicate, ()), {}):
            yield proof
        for rule in self._rules.get(predicate, ()):
            bindings = _bind_head(rule.head, values)
            if bindings is not None:
                yield from self._apply(rule, order_of(rule.body), bindings, {})

    def _apply(self, rule: Rule, places: list[int], bindings: Bindings, reasons: dict[int, Proof]) -> Iterator[Proof]:
        if not places:
            yield Proof(fill(rule.head, bindings), rule.name, tuple(reasons[place] for place in range(len(rule.body))))
            return
        place, *others = places
        condition = fill(rule.body[place], bindings)
        if condition.predicate == DIFFERENT:
            reason = prove_different(condition)
            if reason:
                yield from self._apply(rule, others, bindings, reasons | {place: reason})
            return
        for more_bindings, reason in matches(rule.body[place], self._ask(condition), bindings):
            yield from self._apply(rule, others, more_bindings, reasons | {place: reason})


def _bind_head(head: Atom, values: tuple[str | None, ...]) -> dict[Variable, str] | None:
    if len(head.terms) != len(values):
        return None
    bindings: dict[Variable, str] = {}
    for term, value in zip(head.terms, values, strict=True):
        if value is not None and (bindings.setdefault(term, value) if isinstance(term, Variable) else term) != value:
            return None
    return bindings

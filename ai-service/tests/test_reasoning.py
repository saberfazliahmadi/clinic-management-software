"""The two ways of reasoning have to agree with each other, with a slow and simple third way, and with the checker."""

import itertools
from collections.abc import Iterable, Sequence
from dataclasses import replace

import pytest
from hypothesis import assume, given
from hypothesis import strategies as st

from matabe_ai.reasoning.backward import prove
from matabe_ai.reasoning.checker import is_valid
from matabe_ai.reasoning.clauses import Atom, Rule, Variable, parse_atom, parse_rule
from matabe_ai.reasoning.forward import derive

FAMILY = [
    parse_rule("parent", "ancestor(X, Y)", ["parent(X, Y)"]),
    parse_rule("grandparent", "ancestor(X, Z)", ["ancestor(X, Y)", "ancestor(Y, Z)"]),
    parse_rule("siblings", "siblings(X, Y)", ["parent(P, X)", "parent(P, Y)", "different(X, Y)"]),
]
FACTS = [
    parse_atom(text) for text in ["parent(anna, ben)", "parent(anna, cleo)", "parent(ben, dora)", "parent(dora, ben)"]
]


def test_a_text_is_read_as_a_rule() -> None:
    rule = parse_rule("seizures", "finding(seizures, D, C)", ["takes(D, fampridine)", "has(C, seizures)"])

    assert rule.head == Atom("finding", ("seizures", Variable("D"), Variable("C")))
    assert rule.body[0] == Atom("takes", (Variable("D"), "fampridine"))


@pytest.mark.parametrize(
    "text", ["takes", "takes()", "takes(D, )", "Takes(D)", "takes(d e)", "takes(D) or x(D)", "takes(D"]
)
def test_an_unclear_text_is_no_atom(text: str) -> None:
    with pytest.raises(ValueError, match="not an atom"):
        parse_atom(text)


@pytest.mark.parametrize(
    ("head", "body"),
    [
        ("finding(X, Y)", ["takes(X, a)"]),
        ("finding(X)", []),
        ("finding(X)", ["takes(X, a)", "different(X, Y)"]),
        ("different(X, Y)", ["takes(X, Y)"]),
        ("finding(X)", ["different(X, a)"]),
        ("finding(X)", ["takes(X, a)", "different(X)"]),
    ],
)
def test_a_rule_whose_result_is_not_bound_by_facts_is_refused(head: str, body: list[str]) -> None:
    with pytest.raises(ValueError, match="rule"):
        parse_rule("unsafe", head, body)


def test_both_ways_find_the_same_with_a_circle_in_the_facts() -> None:
    derived = derive(FACTS, FAMILY)

    expected = {"ben ben", "ben dora", "dora ben", "dora dora", "anna ben", "anna cleo", "anna dora"}
    assert {" ".join(map(str, fact.terms)) for fact in derived if fact.predicate == "ancestor"} == expected
    found = prove(parse_atom("ancestor(X, Y)"), FACTS, FAMILY)
    assert {" ".join(map(str, proof.fact.terms)) for proof in found} == expected


def test_a_proof_names_the_rules_and_ends_at_given_facts() -> None:
    proof = derive(FACTS, FAMILY)[parse_atom("siblings(ben, cleo)")]

    assert proof.rule == "siblings"
    assert [(reason.fact, reason.rule) for reason in proof.because] == [
        (parse_atom("parent(anna, ben)"), None),
        (parse_atom("parent(anna, cleo)"), None),
        (parse_atom("different(ben, cleo)"), "different"),
    ]


def test_a_goal_without_a_proof_has_none() -> None:
    assert prove(parse_atom("siblings(ben, ben)"), FACTS, FAMILY) == []
    assert prove(parse_atom("unknown(ben)"), FACTS, FAMILY) == []
    assert derive([], FAMILY) == {}


def test_the_checker_refuses_every_change_of_a_proof() -> None:
    proof = derive(FACTS, FAMILY)[parse_atom("siblings(ben, cleo)")]
    first, second, different = proof.because
    unknown_fact = replace(first, fact=parse_atom("parent(eva, ben)"))
    altered = [
        replace(proof, fact=parse_atom("siblings(ben, dora)")),
        replace(proof, fact=parse_atom("siblings(X, cleo)")),
        replace(proof, rule="parent"),
        replace(proof, rule="unknown"),
        replace(proof, rule=None, because=()),
        replace(proof, rule="different", because=()),
        replace(proof, because=(first, second)),
        replace(proof, because=(second, first, different)),
        replace(proof, because=(unknown_fact, second, different)),
        replace(proof, because=(first, first, replace(different, fact=parse_atom("different(ben, ben)")))),
        replace(proof, because=(first, second, replace(different, rule=None))),
        replace(proof, because=(replace(first, because=(second,)), second, different)),
    ]

    assert is_valid(proof, FACTS, FAMILY)
    assert [is_valid(changed, FACTS, FAMILY) for changed in altered] == [False] * len(altered)


def test_the_checker_uses_only_the_facts_and_rules_it_gets() -> None:
    proof = derive(FACTS, FAMILY)[parse_atom("ancestor(anna, dora)")]

    assert is_valid(proof, FACTS, FAMILY)
    assert not is_valid(proof, FACTS[1:], FAMILY)
    assert not is_valid(proof, FACTS, FAMILY[1:])


def test_a_long_chain_is_no_problem() -> None:
    chain = [Atom("parent", (f"p{number}", f"p{number + 1}")) for number in range(60)]
    goal = Atom("ancestor", ("p0", "p60"))
    rules = [FAMILY[0], parse_rule("next", "ancestor(X, Z)", ["ancestor(X, Y)", "parent(Y, Z)"])]

    assert is_valid(derive(chain, rules)[goal], chain, rules)
    assert is_valid(prove(goal, chain, rules)[0], chain, rules)


CONSTANTS = ["a", "b", "c"]
ARITIES = {"p": 1, "q": 1, "r": 2, "s": 2}
ALL_ATOMS = [
    Atom(name, terms) for name, arity in ARITIES.items() for terms in itertools.product(CONSTANTS, repeat=arity)
]


@st.composite
def rules(draw: st.DrawFn) -> list[Rule]:
    variables = st.sampled_from([Variable(name) for name in "XYZ"])
    terms = st.one_of(variables, variables, st.sampled_from(CONSTANTS))

    def atom(values: st.SearchStrategy[Variable | str]) -> Atom:
        name = draw(st.sampled_from(sorted(ARITIES)))
        return Atom(name, tuple(draw(values) for _ in range(ARITIES[name])))

    made = []
    for number in range(draw(st.integers(1, 5))):
        body = [atom(terms) for _ in range(draw(st.integers(1, 3)))]
        bound = sorted({term.name for part in body for term in part.terms if isinstance(term, Variable)})
        values: st.SearchStrategy[Variable | str] = st.sampled_from(CONSTANTS)
        if bound:
            values = st.one_of(st.sampled_from([Variable(name) for name in bound]), values)
        if len(bound) > 1 and draw(st.booleans()):
            body.append(Atom("different", (Variable(bound[0]), Variable(bound[1]))))
        made.append(Rule(f"rule_{number}", atom(values), tuple(body)))
    return made


facts_of_a_case = st.lists(st.sampled_from(ALL_ATOMS), max_size=8, unique=True)


def try_everything(facts: Iterable[Atom], rules: Sequence[Rule]) -> set[Atom]:
    """The simplest correct way: put every constant into every variable until nothing new appears."""
    known = set(facts)
    while True:
        new: set[Atom] = set()
        for rule in rules:
            names = sorted({term.name for atom in rule.body for term in atom.terms if isinstance(term, Variable)})
            for values in itertools.product(CONSTANTS, repeat=len(names)):
                chosen = dict(zip(names, values, strict=True))
                head, *body = (
                    Atom(atom.predicate, tuple(chosen[t.name] if isinstance(t, Variable) else t for t in atom.terms))
                    for atom in (rule.head, *rule.body)
                )
                if all(a.terms[0] != a.terms[1] if a.predicate == "different" else a in known for a in body):
                    new.add(head)
        if new <= known:
            return known
        known |= new


@given(facts_of_a_case, rules())
def test_forward_and_backward_find_exactly_what_is_true(facts: list[Atom], rules: list[Rule]) -> None:
    truth = try_everything(facts, rules)

    assert set(derive(facts, rules)) == truth
    for name, arity in ARITIES.items():
        everything = Atom(name, tuple(Variable(f"V{number}") for number in range(arity)))
        assert {proof.fact for proof in prove(everything, facts, rules)} == {a for a in truth if a.predicate == name}
    assert {atom for atom in ALL_ATOMS if prove(atom, facts, rules)} == truth


@given(facts_of_a_case, rules())
def test_the_checker_accepts_every_proof_of_both_ways(facts: list[Atom], rules: list[Rule]) -> None:
    derived = derive(facts, rules)

    for fact, proof in derived.items():
        assert proof.fact == fact
        assert is_valid(proof, facts, rules)
        assert is_valid(prove(fact, facts, rules)[0], facts, rules)


@given(facts_of_a_case, rules(), st.data())
def test_nothing_that_is_false_can_be_proved_by_changing_a_proof(
    facts: list[Atom], rules: list[Rule], data: st.DataObject
) -> None:
    derived = derive(facts, rules)
    false_atoms = [atom for atom in ALL_ATOMS if atom not in derived]
    assume(derived and false_atoms)
    proof = data.draw(st.sampled_from(sorted(derived.values(), key=repr)))
    false_atom = data.draw(st.sampled_from(false_atoms))

    assert not is_valid(replace(proof, fact=false_atom), facts, rules)
    if proof.because:
        place = data.draw(st.integers(0, len(proof.because) - 1))
        reasons = list(proof.because)
        reasons[place] = replace(reasons[place], fact=false_atom)
        assert not is_valid(replace(proof, because=tuple(reasons)), facts, rules)


@given(facts_of_a_case, facts_of_a_case, rules())
def test_more_facts_never_remove_a_result(facts: list[Atom], more: list[Atom], rules: list[Rule]) -> None:
    assert set(derive(facts, rules)) <= set(derive([*facts, *more], rules))

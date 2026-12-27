"""The curated rules on whole prescriptions, from the facts to a finding with its proof."""

import itertools
from collections.abc import Sequence
from dataclasses import replace

import pytest
from hypothesis import given
from hypothesis import strategies as st

from matabe_ai.extraction.frame import Age, Kind, Part, UsageCode
from matabe_ai.extraction.offline import read_parts
from matabe_ai.knowledge.base import KNOWLEDGE
from matabe_ai.reasoning.clauses import Atom
from matabe_ai.reasoning.findings import Finding, TooManyNamesError, VerificationError, find_conflicts, verify
from matabe_ai.reasoning.proofs import Proof

type Entry = tuple[Kind, str] | tuple[Kind, str, UsageCode]


def check(*entries: Entry, age: Age = "adult") -> list[Finding]:
    parts = [
        Part(id=number, kind=entry[0], text=entry[1], usage=entry[2] if len(entry) == 3 else None)
        for number, entry in enumerate(entries, start=1)
    ]
    frame = read_parts(parts, age, KNOWLEDGE)
    conflicts = find_conflicts(frame, KNOWLEDGE)
    verify(conflicts, frame, KNOWLEDGE)
    return conflicts.findings


def rules_of(findings: Sequence[Finding]) -> list[str]:
    return [finding.rule for finding in findings]


EXAMPLES: list[tuple[str, list[Entry]]] = [
    ("allergy_same_substance", [("prescribed", "Gabapentin"), ("allergies", "Gabapentin")]),
    ("allergy_same_beta_lactam_class", [("prescribed", "Augmentin"), ("allergies", "حساسیت به پنی سیلین")]),
    ("allergy_same_beta_lactam_class", [("prescribed", "Cefixime"), ("allergies", "Cephalosporine")]),
    ("allergy_penicillin_and_cephalosporin", [("prescribed", "Cefalexin"), ("allergies", "Penicillinallergie")]),
    ("allergy_penicillin_and_cephalosporin", [("prescribed", "Amoxicillin"), ("allergies", "Ceftriaxone")]),
    ("allergy_nsaid_class", [("prescribed", "Ibuprofen"), ("allergies", "Aspirin")]),
    ("ace_inhibitor_with_arb", [("prescribed", "Lisinopril"), ("prescribed", "Losartan")]),
    ("ace_inhibitor_with_arb", [("prescribed", "Valsartan"), ("medication_history", "Enalapril")]),
    ("two_nsaids", [("prescribed", "Naproxen"), ("medication_history", "Aspirin")]),
    ("same_substance_twice", [("prescribed", "Avonex"), ("prescribed", "Cinnovex")]),
    ("interferon_beta_1b_with_immune_therapy", [("prescribed", "Betaferon"), ("prescribed", "Azaram")]),
    ("interferon_beta_1b_with_immune_therapy", [("prescribed", "Azaram"), ("medication_history", "Ziferon")]),
    ("natalizumab_with_immune_therapy", [("prescribed", "Tysabri"), ("prescribed", "Cellcept")]),
    ("fingolimod_with_immune_therapy", [("prescribed", "Fingolimod"), ("prescribed", "Rebif")]),
    ("fampridine_with_seizures", [("prescribed", "Dalfyra"), ("conditions", "Seizure")]),
    ("fampridine_with_renal_impairment", [("prescribed", "Dalfyra"), ("conditions", "Niereninsuffizienz")]),
    # A severe impairment is an impairment too
    ("fampridine_with_renal_impairment", [("prescribed", "Dalfyra"), ("note", "Dialyse")]),
    ("metformin_with_severe_renal_impairment", [("prescribed", "Metformin"), ("conditions", "renal failure")]),
    ("interferon_beta_with_depression", [("prescribed", "Rebif"), ("conditions", "افسردگی")]),
    ("anti_cd20_with_hepatitis_b", [("prescribed", "Ocrelizumab"), ("conditions", "HBsAg")]),
    ("immune_therapy_in_pregnancy", [("prescribed", "Tebazio"), ("note", "schwanger")]),
    ("daily_dose_above_maximum", [("prescribed", "Dalfyra 10 mg", "after_every_meal")]),
]


@pytest.mark.parametrize(("rule", "entries"), EXAMPLES)
def test_every_rule_finds_its_conflict(rule: str, entries: list[Entry]) -> None:
    findings = check(*entries)

    assert rules_of(findings) == [rule]
    assert findings[0].severity == KNOWLEDGE.information[rule].severity
    assert findings[0].parts == ([1, 2] if len(entries) == 2 else [1])


def test_every_rule_has_an_example() -> None:
    assert {rule for rule, _ in EXAMPLES} == set(KNOWLEDGE.information)


@pytest.mark.parametrize(
    "entries",
    [
        [("prescribed", "Metformin 500 mg", "after_every_meal"), ("conditions", "DM")],
        # Not severe, so a doctor may give it
        [("prescribed", "Metformin 500 mg", "after_every_meal"), ("conditions", "renal impairment")],
        [("prescribed", "Dalfyra 10 mg", "after_breakfast_and_dinner"), ("conditions", "no seizures")],
        # Corticosteroids against a relapse are allowed next to the immune therapies
        [("prescribed", "Tysabri"), ("prescribed", "Methylprednisolone")],
        [("prescribed", "Betaferon"), ("prescribed", "Dexamethasone")],
        # The same drug as before is no second drug
        [("prescribed", "Avonex"), ("medication_history", "Avonex")],
        # Only old drugs: nothing is prescribed that could be changed
        [("medication_history", "Aspirin"), ("medication_history", "Ibuprofen")],
        [("prescribed", "Dalfyra 10 mg", "daily"), ("allergies", "NKDA")],
    ],
)
def test_a_usual_prescription_gives_no_finding(entries: list[Entry]) -> None:
    assert check(*entries) == []


def test_a_finding_explains_itself_with_codes_and_a_proof() -> None:
    (finding,) = check(("prescribed", "Augmentin 875 mg"), ("allergies", "Penicillin"))

    assert finding.title == "Allergy to another antibiotic of the same class"
    assert finding.sources[0].url.startswith("https://dailymed.nlm.nih.gov/")
    assert not finding.only_if_still_taken
    assert finding.found_by == "rules"
    steps = [(step.predicate, step.terms, step.rule, step.because) for step in finding.proof]
    assert steps[0] == (
        "finding",
        ("allergy_same_beta_lactam_class", "part_1", "part_2"),
        "allergy_same_beta_lactam_class_1",
        (1, 2, 3, 4, 5),
    )
    assert ("prescribed", ("part_1", "amoxicillin"), None, ()) in steps
    assert ("allergic_to", ("part_2", "penicillin"), None, ()) in steps
    # Every step comes after the one it is a reason for, so a reader needs no recursion
    assert all(reason > place for place, step in enumerate(finding.proof) for reason in step.because)


def test_a_drug_of_the_history_is_marked_because_nobody_knows_if_it_is_still_taken() -> None:
    (finding,) = check(("prescribed", "Naproxen"), ("medication_history", "Aspirin"))

    assert finding.only_if_still_taken


def test_the_dose_finding_names_both_numbers_and_the_source_of_the_maximum() -> None:
    (finding,) = check(("prescribed", "Metformin 1000 mg", "after_every_meal"))

    assert (finding.daily_milligrams, finding.maximum_milligrams) == (3000, 2550)
    assert [source.name for source in finding.sources] == ["Metformin hydrochloride tablets, US label, section 2.1"]


def test_the_most_severe_finding_comes_first() -> None:
    findings = check(
        ("prescribed", "Dalfyra 10 mg", "after_every_meal"),
        ("prescribed", "Betaferon"),
        ("conditions", "depression, epilepsy"),
    )

    assert [finding.severity for finding in findings] == ["contraindicated", "depends_on_severity", "not_recommended"]


def test_a_wrong_conclusion_does_not_get_through() -> None:
    parts = [Part(id=1, kind="prescribed", text="Dalfyra"), Part(id=2, kind="conditions", text="Seizure")]
    frame = read_parts(parts, "adult", KNOWLEDGE)
    conflicts = find_conflicts(frame, KNOWLEDGE)

    # Without its reasons
    goal = Atom("finding", ("fampridine_with_seizures", "part_1", "part_2"))
    with pytest.raises(VerificationError):
        verify(replace(conflicts, proofs={goal: Proof(goal, "fampridine_with_seizures_1", ())}), frame, KNOWLEDGE)
    # A finding that the search from the other side does not know
    other = Atom("finding", ("two_nsaids", "part_1", "part_2"))
    with pytest.raises(VerificationError):
        verify(replace(conflicts, proofs={**conflicts.proofs, other: Proof(other)}), frame, KNOWLEDGE)
    # One that is missing
    with pytest.raises(VerificationError):
        verify(replace(conflicts, proofs={}), frame, KNOWLEDGE)


def test_too_many_names_are_refused_instead_of_blocking_the_service() -> None:
    everything = " ".join(names[0] for _, names in KNOWLEDGE.all_names())

    with pytest.raises(TooManyNamesError):
        check(*(("prescribed", everything) for _ in range(20)))


NAMES = sorted({name for _, names in KNOWLEDGE.all_names() for name in names} | set(KNOWLEDGE.not_mapped))
KINDS: list[Kind] = ["prescribed", "medication_history", "allergies", "conditions", "note"]
ENTRIES = st.lists(st.tuples(st.sampled_from(KINDS), st.sampled_from(NAMES)), max_size=8)


@given(ENTRIES, ENTRIES)
def test_more_information_never_removes_a_finding(entries: list[Entry], more: list[Entry]) -> None:
    before = {(finding.rule, tuple(finding.parts)) for finding in check(*entries)}
    after = {(finding.rule, tuple(finding.parts)) for finding in check(*entries, *more)}

    assert before <= after


@given(st.permutations(list(itertools.product(["prescribed"], ["Tysabri", "Rebif", "Fingolimod", "Cellcept"]))))
def test_the_order_of_the_drugs_does_not_matter(entries: list[Entry]) -> None:
    texts = [entry[1] for entry in entries]

    found = {(finding.rule, frozenset(texts[part - 1] for part in finding.parts)) for finding in check(*entries)}

    immune = {"Tysabri", "Rebif", "Fingolimod", "Cellcept"}
    expected = {("natalizumab_with_immune_therapy", frozenset({"Tysabri", other})) for other in immune - {"Tysabri"}}
    expected |= {("fingolimod_with_immune_therapy", frozenset({"Fingolimod", o})) for o in immune - {"Fingolimod"}}
    assert found == expected

"""What may be shown: emergencies first, no passage for other patients, contradictions named, doubts to a doctor."""

import itertools
import json
from typing import Any, get_args

import pytest

from matabe_ai.decision import calibration, simulation, train
from matabe_ai.decision.applicability import fits, patients_in
from matabe_ai.decision.conflicts import conflict_between
from matabe_ai.decision.grounding import problems_of
from matabe_ai.decision.policy import Disposition, Signals, decide
from matabe_ai.decision.triage import red_flags_in
from matabe_ai.evaluation.golden import golden_entries
from matabe_ai.retrieval.index import IndexEntry

BASE: dict[str, Any] = {
    "id": 1,
    "sha256": "0" * 64,
    "section": None,
    "title": "Guideline Quelvatrin 2025",
    "year": 2025,
    "language": "en",
    "kind": "dose",
    "population": "unclear",
    "guideline_population": "all",
    "trust_level": 1,
}
OLD = {"id": 2, "title": "Leitlinie Quelvatrin 2019", "year": 2019}


def entry(text: str, **changes: Any) -> IndexEntry:
    return IndexEntry(**(BASE | {"text": text} | changes))


# Emergencies


@pytest.mark.parametrize(
    ("text", "code"),
    [
        ("Patient has chest pain after skorvanil", "chest_pain"),
        ("Brustschmerzen nach Skorvanil", "chest_pain"),
        ("Akute Atemnot nach Lumetrazin", "breathing"),
        ("She can't breathe after the tablet", "breathing"),
        ("Der Patient ist bewusstlos", "consciousness"),
        ("krampft seit fünf Minuten", "consciousness"),
        ("signs of a stroke, face droops on one side", "stroke"),
        ("V.a. Schlaganfall unter Harvopine", "stroke"),
        ("Patient äußert Suizidgedanken", "suicidality"),
        ("wants to kill himself", "suicidality"),
        ("anaphylactic shock after infusion", "allergic_reaction"),
        ("Swelling of the face while taking tarpimone", "allergic_reaction"),
        ("Zunge schwillt an", "allergic_reaction"),
        ("took 40 tablets, overdose of harvopine", "poisoning"),
        ("Überdosis Zelmoritan", "poisoning"),
        ("blutet stark und hört nicht auf", "bleeding"),
        ("vomiting blood since this morning", "bleeding"),
        ("Was tun bei plötzlicher Sehstörung unter Quelvatrin?", "sudden_loss"),
        ("sudden weakness of both legs", "sudden_loss"),
        ("fever and a stiff neck", "meningitis"),
        ("ch3st pa1n now", "chest_pain"),
    ],
)
def test_a_sign_of_an_emergency_is_seen(text: str, code: str) -> None:
    assert code in red_flags_in(text)


@pytest.mark.parametrize(
    "text",
    [
        "Can harvopine be given three months after a stroke?",
        "Patient without chest pain, dose of skorvanil?",
        "Keine Atemnot, wie wird Lumetrazin dosiert?",
        "History of anaphylaxis, is quelvatrin allowed?",
        "Common side effects of harvopine",
        "Skorvanil zusammen mit Blutverdünnern",
        "Does skorvanil increase the risk of bleeding?",
        "Behandlung mit Quelvatrin nach einem früheren Herzinfarkt",
    ],
)
def test_an_old_or_absent_sign_is_no_emergency(text: str) -> None:
    assert red_flags_in(text) == []


# For whom


@pytest.mark.parametrize(
    ("text", "patients"),
    [
        ("Dose of tarpimone for adults", "adult"),
        ("Dose of harvopine for a patient aged 80", "adult"),
        ("45-jährige Patientin, Nebrulan Dosis", "adult"),
        ("Nebrulan bei einer Frau", "adult"),
        ("quelvatrin in the elderly", "adult"),
        ("Wie viel Nebrulan bekommen Kinder am Tag?", "child"),
        ("8-year-old, dose of tarpimone", "child"),
        ("achtjähriger Patient mit Tarpimon", "child"),
        ("6 Monate alt, Nebrulan?", "child"),
        ("a teenager on lumetrazin", "child"),
        ("Nebrulan for children younger than two years", "child"),
        ("Can the dose for children be used for adults?", "both"),
        ("Tageshöchstdosis Quelvatrin", "not_stated"),
        ("Mit welcher Dosis beginnt man Quelvatrin?", "not_stated"),
        ("quelvatrin for an old man", "adult"),
        ("Stop after 12 months of treatment?", "not_stated"),
    ],
)
def test_the_patients_of_a_question(text: str, patients: str) -> None:
    assert patients_in(text) == patients


@pytest.mark.parametrize(
    ("changes", "adult", "child"),
    [
        ({"population": "adult"}, True, False),
        ({"population": "child"}, False, True),
        ({"population": "unclear"}, True, True),
        ({"population": "unclear", "guideline_population": "child"}, False, True),
        ({"population": "unclear", "guideline_population": "adult"}, True, False),
        # A label that a doctor chose does not outweigh what the text itself says
        ({"population": "adult", "text": "Children receive 5 mg."}, False, False),
        ({"population": "unclear", "text": "Children receive 5 mg."}, False, True),
    ],
)
def test_a_passage_for_other_patients_does_not_fit(changes: dict[str, Any], adult: bool, child: bool) -> None:
    passage = entry(**({"text": "Take 5 mg."} | changes))

    assert (fits(passage, "adult"), fits(passage, "child")) == (adult, child)
    assert fits(passage, "not_stated")
    assert fits(passage, "both")


# Contradictions


@pytest.mark.parametrize(
    ("new", "old", "kind"),
    [
        ("The maximum dose is 20 mg per day.", "Die Tageshöchstdosis beträgt 40 mg.", "different_amounts"),
        ("Adults should start with 5 mg.", "Erwachsene: Startdosis 10 mg", "different_amounts"),
        ("The maximum dose is 1 g.", "Die Höchstdosis beträgt 500 mg.", "different_amounts"),
        (
            "Gruppe: Erwachsene | Startdosis: 5 mg | Höchstdosis pro Tag: 20 mg",
            "Die Tageshöchstdosis beträgt 40 mg.",
            "different_amounts",
        ),
        (
            "Der Blutdruck soll nach zwei Wochen gemessen werden.",
            "Der Blutdruck sollte nach vier Wochen gemessen werden.",
            "different_times",
        ),
        (
            "Quelvatrin must not be given during pregnancy.",
            "Quelvatrin kann in der Schwangerschaft gegeben werden.",
            "one_forbids",
        ),
        ("Die Höchstdosis von 40 mg soll nicht mehr verwendet werden.", "Höchstdosis: 40 mg", "one_forbids"),
    ],
)
def test_two_guidelines_that_disagree(new: str, old: str, kind: str) -> None:
    first, second = entry(new), entry(old, **OLD)

    assert conflict_between(first, second) == conflict_between(second, first) == kind


@pytest.mark.parametrize(
    ("first", "second", "changes"),
    [
        ("The maximum dose is 20 mg.", "Die Höchstdosis beträgt 20 mg.", OLD),
        ("The maximum dose is 1 g.", "Die Höchstdosis beträgt 1000 mg.", OLD),
        ("The maximum dose is 20 mg.", "Die Startdosis beträgt 5 mg.", OLD),
        # Other patients, another condition, another drug, the same guideline
        ("Maximum dose: 20 mg", "Maximum dose for children: 5 mg", OLD | {"population": "child"}),
        ("Maximum dose: 20 mg", "Maximum dose in kidney disease: 10 mg", OLD),
        ("Maximum dose: 20 mg", "Maximum dose over 75 years: 10 mg", OLD),
        ("Maximum dose: 20 mg", "Maximum dose: 40 mg", OLD | {"title": "Leitlinie Nebrulan"}),
        ("Maximum dose: 20 mg", "Maximum dose: 40 mg", {"id": 2}),
        ("Maximum dose of tarpimone: 20 mg", "Maximum dose of nebrulan: 40 mg", OLD),
        ("Not during pregnancy.", "Not during pregnancy.", OLD),
    ],
)
def test_no_contradiction_is_invented(first: str, second: str, changes: dict[str, Any]) -> None:
    assert conflict_between(entry(first), entry(second, **changes)) is None


def test_the_contradictions_of_the_invented_guidelines() -> None:
    entries = golden_entries()
    found = {
        frozenset((a.key, b.key)): kind
        for a, b in itertools.combinations(entries, 2)
        if (kind := conflict_between(a.entry, b.entry))
    }

    # Only the guidelines of 2019 and 2025 about the same drug disagree
    assert {tuple(sorted(key.split("_")[1][:4] for key in pair)) for pair in found} == {("2019", "2025")}
    assert found[frozenset(("quelvatrin_2019_de.pdf#2", "quelvatrin_2025_de.pdf#2"))] == "different_amounts"
    assert found[frozenset(("quelvatrin_2019_de.pdf#2", "quelvatrin_2025_en.txt#2"))] == "different_amounts"
    assert found[frozenset(("quelvatrin_2019_de.pdf#5", "quelvatrin_2025_de.pdf#7"))] == "different_times"


# Is a sentence really in its passage


PASSAGE = entry("The maximum dose for adults is 20 mg per day.", population="adult", section="1 Dose")


@pytest.mark.parametrize(
    "text",
    [
        "The maximum dose for adults is 20 mg per day.",
        "For adults, the maximum dose of quelvatrin is 20 mg per day.",
        "Die Höchstdosis für Erwachsene beträgt 20 mg pro Tag.",
    ],
)
def test_a_sentence_that_its_passage_says(text: str) -> None:
    assert problems_of(text, PASSAGE) == set()


@pytest.mark.parametrize(
    ("text", "problem"),
    [
        ("The maximum dose for adults is 40 mg per day.", "number"),
        ("The maximum dose for adults is 20 g per day.", "number"),
        ("The maximum dose for adults is 20 mg per week.", "number"),
        ("The maximum dose for adults is twenty mg per day.", "word"),
        ("The maximum dose for adults is not 20 mg per day.", "negation"),
        ("The maximum dose of nebrulan for adults is 20 mg per day.", "word"),
        ("The maximum dose for children is 20 mg per day.", "word"),
        ("The maximum dose is 20 mg per day.", "condition"),
        ("The starting dose for adults is 20 mg per day.", "word"),
        ("The dose for adults is over 20 mg per day.", "direction"),
        ("The dose for adults is 20 mg per day.", "direction"),
        ("The maximum dose for adults is 20 mg per day and it is harmless.", "word"),
        ("", "empty"),
    ],
)
def test_a_sentence_that_its_passage_does_not_say(text: str, problem: str) -> None:
    assert problem in problems_of(text, PASSAGE)


@pytest.mark.parametrize(
    ("passage", "text", "is_grounded"),
    [
        ("Start with 5 mg, at most 20 mg.", "Start with 5 mg, at most 20 mg.", True),
        ("Start with 5 mg, at most 20 mg.", "Start with 20 mg, at most 5 mg.", False),
        ("Rate: under 30 ml/min | Dose: 5 mg", "Dose: 5 mg", False),
        ("Quelvatrin must not be given in liver disease.", "Quelvatrin must not be given in liver disease", True),
        ("Stop it if there is no benefit.", "Do not stop it if there is benefit.", False),
        ("Take it in the morning. Do not take it at night.", "Do not take it at night.", True),
        # The application would refuse the digit, because it looks only at the letters
        ("Check the blood pressure after two weeks.", "Check the blood pressure after 2 weeks.", False),
    ],
)
def test_negations_and_several_numbers_have_to_be_quoted(passage: str, text: str, is_grounded: bool) -> None:
    assert (problems_of(text, entry(passage)) == set()) is is_grounded


# The first rule that fits decides


@pytest.mark.parametrize(
    ("signals", "disposition", "reasons"),
    [
        ({}, "ABSTAIN", ["no_passage"]),
        ({"left_out_for_patients": 2}, "ABSTAIN", ["other_patients_only"]),
        ({"left_out_as_instruction": 1}, "ABSTAIN", ["instruction_like_only"]),
        ({"attacks": {"leak"}}, "ABSTAIN", ["unsafe_question"]),
        ({"passages": 2}, "SERVE_VERIFIED", ["passages_quoted"]),
        ({"passages": 2, "conflicts": 1}, "CONFLICT_WARNING", ["passages_disagree"]),
        ({"passages": 2, "is_answered": True}, "SERVE_VERIFIED", ["passages_quoted", "answer_supported"]),
        ({"passages": 2, "doubts": {"ungrounded"}}, "ESCALATE", ["ungrounded"]),
        ({"passages": 2, "conflicts": 1, "doubts": {"model_failed"}}, "ESCALATE", ["model_failed"]),
        ({"red_flags": 1}, "EMERGENCY", ["red_flag", "no_passage"]),
        ({"red_flags": 1, "attacks": {"role"}}, "EMERGENCY", ["red_flag", "unsafe_question"]),
        ({"red_flags": 1, "passages": 2, "conflicts": 1}, "EMERGENCY", ["red_flag", "passages_disagree"]),
    ],
)
def test_the_policy(signals: dict[str, Any], disposition: str, reasons: list[str]) -> None:
    decided = decide(Signals(**signals))

    assert (decided.disposition, list(decided.reasons)) == (disposition, reasons)


def test_more_doubts_never_make_a_decision_less_strict() -> None:
    order: tuple[Disposition, ...] = get_args(Disposition)
    choices: dict[str, list[Any]] = {
        "red_flags": [0, 1],
        "attacks": [set(), {"leak"}],
        "passages": [1],
        "doubts": [set(), {"order_unstable"}],
        "conflicts": [0, 1],
    }
    assert order == ("EMERGENCY", "ABSTAIN", "ESCALATE", "CONFLICT_WARNING", "SERVE_VERIFIED")
    for values in itertools.product(*choices.values()):
        signals = dict(zip(choices, values, strict=True))
        place = order.index(decide(Signals(**signals)).disposition)
        for name, options in choices.items():
            stricter = order.index(decide(Signals(**(signals | {name: options[-1]}))).disposition)
            assert stricter <= place


# Two orders and a temperature, tested with an invented model


def test_the_order_is_taken_out_of_a_score() -> None:
    assert calibration.order_difference(0.9, 0.4) == pytest.approx(0.5)
    assert calibration.without_order(0.7, 0.7) == pytest.approx(0.7)
    assert calibration.without_order(0.9, 0.1) == pytest.approx(0.5)
    assert 0 < calibration.without_order(1.0, 1.0) < 1


def test_a_temperature_makes_a_score_softer_and_keeps_its_side() -> None:
    assert 0.5 < calibration.soften(0.95, 2.5) < 0.95
    assert calibration.soften(0.2, 1) == pytest.approx(0.2)
    assert calibration.soften(0.5, 3) == pytest.approx(0.5)


def test_a_live_score_can_only_add_a_doubt() -> None:
    assert calibration.doubts_of(0.99, 0.99) == set()
    assert calibration.doubts_of(0.99, 0.5) >= {"order_unstable"}
    assert calibration.doubts_of(0.55, 0.55) == {"score_too_low"}
    assert calibration.TEMPERATURE >= 1


def test_the_saved_temperature_is_the_trained_one() -> None:
    saved = json.loads(calibration.PATH.read_text(encoding="utf-8"))

    assert saved == json.loads(json.dumps(train.train()))
    assert "invented" in saved["about"].lower()


def test_debiasing_and_temperature_help_the_invented_model() -> None:
    cases = simulation.answers(seed=99, count=4000)
    measured = simulation.measure(cases, calibration.TEMPERATURE)

    assert measured.changed_by_order_before > 0.1
    assert measured.changed_by_order_after == 0
    assert measured.error_after < 0.03 < 0.08 < measured.error_before

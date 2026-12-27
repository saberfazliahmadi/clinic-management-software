"""Guards the curated data: a typing mistake in a rule would otherwise be a rule that never matches."""

from urllib.parse import urlsplit

import pytest

from conftest import read_contract
from matabe_ai.knowledge.base import KNOWLEDGE
from matabe_ai.knowledge.words import tokens_of
from matabe_ai.reasoning.clauses import Atom, Variable

# The drugs that every new clinic has in its settings
DEFAULT_DRUGS = {
    "Cinnovex": "interferon_beta_1a",
    "Avonex": "interferon_beta_1a",
    "Recigen": "interferon_beta_1a",
    "Rebif": "interferon_beta_1a",
    "Ziferon": "interferon_beta_1b",
    "Betaferon": "interferon_beta_1b",
    "Cinnotec": None,
    "Diphosel": None,
    "Tebazio": "teriflunomide",
    "Fingolimod": "fingolimod",
    "Tysabri": "natalizumab",
    "Rituximab": "rituximab",
    "Novantrone": "mitoxantrone",
    "Cyclophosphamide": "cyclophosphamide",
    "Dalfyra": "fampridine",
    "Dexamethasone": "dexamethasone",
    "Methylprednisolone": "methylprednisolone",
    "Progio": None,
    "Ocrelizumab": "ocrelizumab",
    "Azaram": "azathioprine",
    "Cellcept": "mycophenolate",
    "IVIG": "immunoglobulin",
    "Ammorel": None,
    "Modafinil": "modafinil",
    "Lcarnitine": "levocarnitine",
    "Gabapentin": "gabapentin",
}


@pytest.mark.parametrize(("name", "substance"), DEFAULT_DRUGS.items())
def test_the_default_drugs_of_a_clinic_are_known_except_four(name: str, substance: str | None) -> None:
    assert KNOWLEDGE.substances_of(name) == ((substance,) if substance else ())


def test_the_names_without_a_confirmed_meaning_are_kept_on_a_list() -> None:
    assert list(KNOWLEDGE.not_mapped) == [name for name, substance in DEFAULT_DRUGS.items() if substance is None]


@pytest.mark.parametrize(
    ("name", "substances"),
    [
        ("AMOXICILLIN", ("amoxicillin",)),
        ("آموکسی\u200cسیلین", ("amoxicillin",)),
        # Letters of an Arabic keyboard
        ("پني سيلين", ("penicillin",)),
        ("Acetylsalicylsäure", ("aspirin",)),
        ("L-Carnitin", ("levocarnitine",)),
        ("interferon beta 1b", ("interferon_beta_1b",)),
        ("Co-Amoxiclav", ("amoxicillin", "clavulanic_acid")),
        ("Amoxicillinum", ()),
        ("", ()),
    ],
)
def test_a_name_is_found_in_every_way_to_write_it(name: str, substances: tuple[str, ...]) -> None:
    assert KNOWLEDGE.substances_of(name) == substances


def test_the_rules_use_only_values_that_exist() -> None:
    substances = set(KNOWLEDGE.substances)
    classes = {name for substance in KNOWLEDGE.substances.values() for name in substance.classes}
    predicates = {
        "prescribed": (None, substances),
        "recorded": (None, substances),
        "takes": (None, substances),
        "allergic_to": (None, substances),
        "above_daily_maximum": (None, substances),
        "in_class": (substances, classes),
        "has_condition": (None, set(KNOWLEDGE.conditions)),
        "has": (None, set(KNOWLEDGE.conditions)),
        "is_a": (set(KNOWLEDGE.conditions), set(KNOWLEDGE.conditions)),
        "different": (substances, substances),
    }

    for rule in KNOWLEDGE.rules:
        for atom in rule.body:
            for term, allowed in zip(atom.terms, predicates[atom.predicate], strict=True):
                assert isinstance(term, Variable) or term in (allowed or ()), (rule.name, atom)


def test_every_finding_names_its_own_rule() -> None:
    findings = [rule for rule in KNOWLEDGE.rules if rule.head.predicate == "finding"]

    assert {rule.head.terms[0] for rule in findings} == set(KNOWLEDGE.information)
    assert all(rule.name.startswith(str(rule.head.terms[0])) for rule in findings)
    assert len({rule.name for rule in KNOWLEDGE.rules}) == len(KNOWLEDGE.rules)
    assert len(KNOWLEDGE.information) == 17


def test_every_rule_and_every_maximum_has_an_official_source() -> None:
    hosts = {"www.ema.europa.eu", "health.ec.europa.eu", "dailymed.nlm.nih.gov"}
    sources = [source for rule in KNOWLEDGE.information.values() for source in rule.sources]
    sources += [maximum.source for maximum in KNOWLEDGE.daily_maximums.values()]

    assert all(urlsplit(source.url).scheme == "https" and urlsplit(source.url).hostname in hosts for source in sources)
    assert [name for name, rule in KNOWLEDGE.information.items() if not rule.sources] == ["daily_dose_above_maximum"]
    assert set(KNOWLEDGE.daily_maximums) <= set(KNOWLEDGE.substances)


def test_no_name_has_two_meanings() -> None:
    meanings: dict[tuple[str, ...], set[str]] = {}
    for code, names in KNOWLEDGE.all_names():
        for name in names:
            meanings.setdefault(tokens_of(name), set()).add(code)

    assert {words: codes for words, codes in meanings.items() if len(codes) > 1} == {}
    assert () not in meanings


def test_the_classes_and_wider_conditions_are_facts_for_the_reasoning() -> None:
    assert Atom("in_class", ("amoxicillin", "penicillins")) in KNOWLEDGE.facts
    assert Atom("is_a", ("severe_depression", "depression")) in KNOWLEDGE.facts


def test_the_severities_fit_the_contract() -> None:
    assert {rule.severity for rule in KNOWLEDGE.information.values()} == set(
        read_contract("medication_v1.json")["severities"]
    )

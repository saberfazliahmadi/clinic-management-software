"""The curated names of drugs and conditions and the rules. A small list that people can read and check, not a database
of all drugs: what is not in it is reported as "not checked"."""

import json
from collections.abc import Iterator
from importlib.resources import files
from typing import Any, Literal

from pydantic import Field

from matabe_ai.knowledge.words import tokens_of
from matabe_ai.reasoning.clauses import Atom, Rule, parse_rule
from matabe_ai.schemas.envelope import StrictModel

Severity = Literal["contraindicated", "not_recommended", "depends_on_severity"]
Names = dict[Literal["en", "de", "fa", "brands"], list[str]]


class Source(StrictModel):
    name: str
    url: str


class Substance(StrictModel):
    classes: list[str]
    names: Names


class Combination(StrictModel):
    names: list[str]
    substances: list[str]


class NotMapped(StrictModel):
    reason: str
    names: list[str]


class Drugs(StrictModel):
    version: Literal["1"]
    substances: dict[str, Substance]
    combinations: list[Combination]
    not_mapped: NotMapped


class Condition(StrictModel):
    is_a: str | None = None
    names: Names


class DailyMaximum(StrictModel):
    mg: int
    source: Source


class Definition(StrictModel):
    name: str
    head: str
    body: list[str]


class RuleInformation(StrictModel):
    id: str
    severity: Severity
    title: str
    explanation: str
    # The two entries that the finding is about. A rule about a single entry names it twice
    about: tuple[str, str]
    clauses: list[list[str]] = Field(min_length=1)
    sources: list[Source]


class Rules(StrictModel):
    version: Literal["1"]
    sources_checked_on: str
    conditions: dict[str, Condition]
    daily_maximums: dict[str, DailyMaximum]
    definitions: list[Definition]
    rules: list[RuleInformation]


class Meaning(StrictModel):
    """What a name stands for: substances (more than one for a combined drug) or one condition."""

    substances: tuple[str, ...] = ()
    condition: str | None = None


class KnowledgeBase:
    def __init__(self, drugs: Drugs, rules: Rules) -> None:
        self.version = f"{drugs.version}.{rules.version}"
        self.substances = drugs.substances
        self.conditions = rules.conditions
        self.daily_maximums = rules.daily_maximums
        self.not_mapped = tuple(drugs.not_mapped.names)
        self.information = {rule.id: rule for rule in rules.rules}
        self.rules: list[Rule] = [parse_rule(rule.name, rule.head, rule.body) for rule in rules.definitions]
        for rule in rules.rules:
            head = f"finding({rule.id}, {', '.join(rule.about)})"
            for number, body in enumerate(rule.clauses, start=1):
                self.rules.append(parse_rule(f"{rule.id}_{number}", head, body))
        self.facts: tuple[Atom, ...] = (
            *(Atom("in_class", (code, name)) for code, drug in drugs.substances.items() for name in drug.classes),
            *(Atom("is_a", (code, value.is_a)) for code, value in rules.conditions.items() if value.is_a),
        )
        self._combinations = drugs.combinations
        self.lexicon: dict[tuple[str, ...], Meaning] = {}
        for code, names in self.all_names():
            if code in drugs.substances:
                meaning = Meaning(substances=(code,))
            elif code in rules.conditions:
                meaning = Meaning(condition=code)
            else:
                meaning = Meaning(substances=tuple(code.split("+")))
            self.lexicon |= {tokens_of(name): meaning for name in names}
        self.longest_name = max(len(words) for words in self.lexicon)

    def all_names(self) -> Iterator[tuple[str, list[str]]]:
        by_code = {code: value.names for code, value in self.substances.items()}
        by_code |= {code: value.names for code, value in self.conditions.items()}
        for code, by_language in by_code.items():
            yield code, [name for names in by_language.values() for name in names]
        for combination in self._combinations:
            yield "+".join(combination.substances), combination.names

    def substances_of(self, name: str) -> tuple[str, ...]:
        meaning = self.lexicon.get(tokens_of(name))
        return meaning.substances if meaning else ()


def _read(name: str) -> Any:
    return json.loads(files(__package__).joinpath(name).read_text(encoding="utf-8"))


KNOWLEDGE = KnowledgeBase(Drugs.model_validate(_read("drugs_v1.json")), Rules.model_validate(_read("rules_v1.json")))

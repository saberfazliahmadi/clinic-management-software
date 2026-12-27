"""From the codes of a frame to findings with a proof.

Every finding is derived twice, forward from the facts and backward from the question, and a checker that knows neither
of the two searches goes through every proof."""

from collections.abc import Iterator, Mapping
from dataclasses import dataclass

from matabe_ai.extraction.frame import ClinicalPrescriptionFrame, FoundBy
from matabe_ai.knowledge.base import KnowledgeBase, Severity, Source
from matabe_ai.reasoning.backward import prove
from matabe_ai.reasoning.checker import is_valid
from matabe_ai.reasoning.clauses import Atom, Variable
from matabe_ai.reasoning.forward import derive
from matabe_ai.reasoning.proofs import Proof
from matabe_ai.schemas.envelope import StrictModel

# More names than any record has. The search compares them with each other and would hold up everybody else
MAX_NAMES = 120

_GOAL = Atom("finding", (Variable("Rule"), Variable("First"), Variable("Second")))
_SEVERITIES: list[Severity] = ["contraindicated", "depends_on_severity", "not_recommended"]


class TooManyNamesError(Exception):
    problem = "too_many_names"


class VerificationError(Exception):
    """The two searches do not agree or a proof has a gap. Then there is no result at all."""

    problem = "verification_failed"


class ProofStep(StrictModel):
    """One line of a proof in codes. "because" holds the places of its reasons in the list, always further down."""

    predicate: str
    terms: tuple[str, ...]
    rule: str | None
    because: tuple[int, ...]


class Finding(StrictModel):
    rule: str
    severity: Severity
    title: str
    explanation: str
    sources: list[Source]
    parts: list[int]
    # One of the drugs is only named in a text about the patient
    only_if_still_taken: bool
    found_by: FoundBy
    daily_milligrams: float | None = None
    maximum_milligrams: float | None = None
    proof: list[ProofStep]


@dataclass(frozen=True)
class Conflicts:
    proofs: Mapping[Atom, Proof]
    findings: list[Finding]


def find_conflicts(frame: ClinicalPrescriptionFrame, knowledge: KnowledgeBase) -> Conflicts:
    if len(frame.drugs) + len(frame.allergies) + len(frame.conditions) > MAX_NAMES:
        raise TooManyNamesError
    facts = _facts_of(frame, knowledge)
    known = derive([*knowledge.facts, *facts], knowledge.rules)
    proofs = {fact: proof for fact, proof in known.items() if fact.predicate == _GOAL.predicate}

    findings: dict[tuple[str, tuple[int, ...]], Finding] = {}
    for proof in proofs.values():
        finding = _finding(proof, facts, frame, knowledge)
        # Two drugs that exclude each other are found from both sides
        findings.setdefault((finding.rule, tuple(finding.parts)), finding)
    order = list(knowledge.information)
    ordered = sorted(
        findings.values(),
        key=lambda finding: (_SEVERITIES.index(finding.severity), order.index(finding.rule), finding.parts),
    )
    return Conflicts(proofs, ordered)


def verify(conflicts: Conflicts, frame: ClinicalPrescriptionFrame, knowledge: KnowledgeBase) -> None:
    facts = [*knowledge.facts, *_facts_of(frame, knowledge)]
    backward = {proof.fact: proof for proof in prove(_GOAL, facts, knowledge.rules)}
    if backward.keys() != conflicts.proofs.keys():
        raise VerificationError
    for fact, proof in [*conflicts.proofs.items(), *backward.items()]:
        if proof.fact != fact or not is_valid(proof, facts, knowledge.rules):
            raise VerificationError


def _facts_of(frame: ClinicalPrescriptionFrame, knowledge: KnowledgeBase) -> dict[Atom, FoundBy]:
    facts: dict[Atom, FoundBy] = {}
    for drug in frame.drugs:
        facts.setdefault(Atom(drug.role, (_name_of(drug.part), drug.substance)), drug.found_by)
    for allergy in frame.allergies:
        facts.setdefault(Atom("allergic_to", (_name_of(allergy.part), allergy.substance)), allergy.found_by)
    for condition in frame.conditions:
        facts.setdefault(Atom("has_condition", (_name_of(condition.part), condition.condition)), condition.found_by)
    for dose in frame.daily_doses:
        if dose.milligrams > knowledge.daily_maximums[dose.substance].mg:
            facts.setdefault(Atom("above_daily_maximum", (_name_of(dose.part), dose.substance)), "rules")
    return facts


def _name_of(part: int) -> str:
    return f"part_{part}"


def _finding(
    proof: Proof, facts: Mapping[Atom, FoundBy], frame: ClinicalPrescriptionFrame, knowledge: KnowledgeBase
) -> Finding:
    rule, *names = (str(term) for term in proof.fact.terms)
    information = knowledge.information[rule]
    reasons = [step.fact for step in _steps_of(proof)]
    sources = information.sources
    daily, maximum = None, None
    for fact in reasons:
        if fact.predicate == "above_daily_maximum":
            part, substance = fact.terms
            daily = next(
                d.milligrams for d in frame.daily_doses if (_name_of(d.part), d.substance) == (part, substance)
            )
            maximum = knowledge.daily_maximums[str(substance)].mg
            sources = [knowledge.daily_maximums[str(substance)].source]
    return Finding(
        rule=rule,
        severity=information.severity,
        title=information.title,
        explanation=information.explanation,
        sources=sources,
        parts=sorted({int(name.removeprefix("part_")) for name in names}),
        only_if_still_taken=any(fact.predicate == "recorded" for fact in reasons),
        found_by="model" if any(facts.get(fact) == "model" for fact in reasons) else "rules",
        daily_milligrams=daily,
        maximum_milligrams=maximum,
        proof=_lines_of(proof),
    )


def _steps_of(proof: Proof) -> Iterator[Proof]:
    yield proof
    for reason in proof.because:
        yield from _steps_of(reason)


def _lines_of(proof: Proof) -> list[ProofStep]:
    lines: list[ProofStep] = []
    waiting = [proof]
    # The list grows while it is read: a reason always gets a place after the line that needs it
    for step in waiting:
        first = len(waiting)
        waiting += step.because
        lines.append(
            ProofStep(
                predicate=step.fact.predicate,
                terms=tuple(str(term) for term in step.fact.terms),
                rule=step.rule,
                because=tuple(range(first, len(waiting))),
            )
        )
    return lines

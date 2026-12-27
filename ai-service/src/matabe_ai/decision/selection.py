"""Chooses the passages that a page may show, from the candidates that the search found good enough."""

from collections.abc import Sequence
from dataclasses import dataclass, field
from itertools import combinations

from matabe_ai.decision.applicability import Patients, fits
from matabe_ai.decision.conflicts import ConflictKind, conflict_between
from matabe_ai.retrieval.index import MAX_PASSAGES, IndexEntry
from matabe_ai.safety.quarantine import gives_orders


@dataclass
class Selection:
    """Give choose() to the search. The rest is known after it."""

    patients: Patients
    left_out_for_patients: int = 0
    left_out_as_instruction: int = 0
    shown: list[IndexEntry] = field(default_factory=list)

    def choose(self, candidates: Sequence[IndexEntry]) -> list[int]:
        """The places of the passages, the best first."""
        allowed = []
        for place, entry in enumerate(candidates):
            if gives_orders(entry.text, entry.section, entry.title):
                self.left_out_as_instruction += 1
            elif not fits(entry, self.patients):
                self.left_out_for_patients += 1
            else:
                allowed.append(place)
        chosen, others = allowed[:MAX_PASSAGES], allowed[MAX_PASSAGES:]
        kept: set[int] = set()
        for place in tuple(chosen):
            if place not in chosen:
                continue
            against = next((o for o in (*chosen, *others) if conflict_between(candidates[place], candidates[o])), None)
            if against is None:
                continue
            if against not in chosen:
                # A contradiction is more important than one more passage that fits
                free = next((o for o in reversed(chosen) if o not in kept and o != place), None)
                if free is None:
                    continue
                chosen[chosen.index(free)] = against
            kept |= {place, against}
        chosen.sort()
        self.shown = [candidates[place] for place in chosen]
        return chosen

    def conflicts(self) -> list[tuple[int, int, ConflictKind]]:
        """The ids of two passages, the newer one first."""
        newest_first = sorted(self.shown, key=lambda entry: (-entry.year, entry.id))
        return [
            (first.id, second.id, kind)
            for first, second in combinations(newest_first, 2)
            if (kind := conflict_between(first, second)) is not None
        ]

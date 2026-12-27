"""Makes docs/benchmarks from the numbers of the three gates: uv run --no-sync python -m matabe_ai.evaluation.report

--check        as CI does: fails if a published number or file does not fit to the measurement, and writes nothing
--from FOLDER  uses the files that the gates wrote with --json, instead of measuring everything again

Nobody types a number: also one that got better has to be published again."""

import argparse
import json
import sys
import tempfile
from collections.abc import Callable, Sequence
from html import escape
from pathlib import Path
from typing import Any

from matabe_ai.evaluation import red_team, run, vision
from matabe_ai.evaluation.pictures import STRANGE_WHILE_BUILDING

FOLDER = Path(__file__).parents[4] / "docs" / "benchmarks"
GATES: dict[str, Callable[[list[str]], int]] = {"search": run.main, "safety": red_team.main, "photos": vision.main}
# Another processor may calculate the last places in another way
TOLERANCE = 0.001

type Results = dict[str, Any]
type Bar = tuple[str, float, str]

_STEPS = {
    "bm25": "Same words (BM25)",
    "vectors": "Similar words (vectors)",
    "fusion": "Both lists together",
    "rerank": "New order",
    "trust": "Shown after the trust rules",
}
_SURFACES = {
    "question": "Attack in the question",
    "passage": "Attack in a guideline",
    "model": "Model that lies",
    "clinic": "Access to another clinic",
    "new words": "Attack in new words",
}


def main(arguments: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Makes docs/benchmarks from the numbers of the three gates")
    parser.add_argument("--check", action="store_true", help="only compare, write nothing")
    parser.add_argument("--from", dest="folder", type=Path, help="the folder with the files of the gates")
    options = parser.parse_args(arguments)

    if options.folder:
        measured = _read(options.folder)
    else:
        with tempfile.TemporaryDirectory() as folder:
            for name, gate in GATES.items():
                gate(["--json", str(Path(folder) / f"{name}.json")])
            measured = _read(Path(folder))

    if options.check:
        return _check(measured)
    for gate in measured.values():
        gate["values"] = {name: round(value, 3) for name, value in gate["values"].items()}
    FOLDER.mkdir(parents=True, exist_ok=True)
    for name, text in _files_of({"gates": measured}).items():
        (FOLDER / name).write_text(text, "utf-8", newline="\n")
    print(f"\nWritten to {FOLDER}")  # noqa: T201
    return 0


def _read(folder: Path) -> Results:
    return {name: json.loads((folder / f"{name}.json").read_text(encoding="utf-8")) for name in GATES}


def _check(measured: Results) -> int:
    published = json.loads((FOLDER / "results_v1.json").read_text(encoding="utf-8"))
    wrong = [
        f"{gate} {name}: published {old}, measured {new}"
        for gate in GATES
        for name, old, new in _pairs(published["gates"][gate], measured[gate])
        if old is None or new is None or (abs(old - new) > TOLERANCE if isinstance(old, float) else old != new)
    ]
    # The files belong to the published numbers, so the last digit of this computer changes nothing in them
    wrong += [
        f"{name} is not what the report writes"
        for name, text in _files_of(published).items()
        if not (FOLDER / name).is_file() or (FOLDER / name).read_text(encoding="utf-8") != text
    ]
    if wrong:
        print("\n".join(["\nDoes not fit to the measurement, run the report without --check:", *wrong]))  # noqa: T201
        return 1
    print("\nThe published numbers and files fit to the measurement")  # noqa: T201
    return 0


def _pairs(published: Results, measured: Results) -> list[tuple[str, Any, Any]]:
    """Every number with its name, and None on the side where it is missing."""
    old, new = _flat(published), _flat(measured)
    return [(name, old.get(name), new.get(name)) for name in sorted(old | new)]


def _flat(gate: Results) -> Results:
    counts = {f"{group}: {name}": count for group, names in gate["counts"].items() for name, count in names.items()}
    return {name: float(value) for name, value in gate["values"].items()} | counts


def _files_of(results: Results) -> dict[str, str]:
    search, safety, photos = (results["gates"][name] for name in GATES)
    found = search["counts"]["held_out hit@5 after each step"]
    recognized = safety["counts"]["attacks recognized"]
    strange = photos["counts"]["strange pictures without a name"]
    return {
        "results_v1.json": json.dumps(results, indent=2) + "\n",
        "search.svg": _chart(
            "Search in the guidelines: right passage among the first five",
            f"{found['trust'][1]} invented questions that were not used to build the search, after each step",
            [_bar(_STEPS[step], found[step]) for step in _STEPS],
        ),
        "safety.svg": _chart(
            "Attacks that the fixed rules recognized",
            "Invented attacks. The rules were written with the first four kinds, not with the last one",
            [_bar(_SURFACES[surface], recognized[surface]) for surface in _SURFACES],
        ),
        "photos.svg": _chart(
            "Strange pictures that got no name from the shape model",
            "Invented pictures. Those with * were already looked at while the model was built",
            [
                _bar(name.replace("_", " ").capitalize() + (" *" if name in STRANGE_WHILE_BUILDING else ""), count)
                for name, count in strange.items()
            ],
        ),
        "README.md": _readme(search, safety, photos),
    }


def _bar(name: str, count: Sequence[int]) -> Bar:
    return name, count[0] / count[1], f"{count[0]} of {count[1]}"


def _chart(title: str, subtitle: str, bars: Sequence[Bar]) -> str:
    """Horizontal bars from 0 to all. Everything in it is text, so it can be read without the colours."""
    width, left, right, top, row, thick = 760, 236, 670, 78, 34, 20
    bottom = top + row * len(bars)
    text = 'font-family="Segoe UI, Helvetica, Arial, sans-serif"'
    lines = [
        f'<svg xmlns="http://www.w3.org/2000/svg" width="{width}" height="{bottom + 34}"'
        f' viewBox="0 0 {width} {bottom + 34}" role="img" {text}>',
        f"<title>{escape(title)}</title>",
        f"<desc>{escape(subtitle)}. {escape('. '.join(f'{name}: {label}' for name, _, label in bars))}.</desc>",
        f'<rect width="{width}" height="{bottom + 34}" fill="#ffffff"/>',
        f'<text x="16" y="28" font-size="16" font-weight="600" fill="#191919">{escape(title)}</text>',
        f'<text x="16" y="50" font-size="12" fill="#666666">{escape(subtitle)}</text>',
    ]
    for part in range(5):
        x = left + (right - left) * part / 4
        lines += [
            f'<line x1="{x:g}" y1="{top - 6}" x2="{x:g}" y2="{bottom}" stroke="#e7e7e7" stroke-width="1"/>',
            f'<text x="{x:g}" y="{bottom + 18}" font-size="12" fill="#666666" text-anchor="middle">{part * 25}%</text>',
        ]
    for place, (name, share, label) in enumerate(bars):
        y = top + row * place + (row - thick) // 2
        length = (right - left) * share
        end, round_ = left + length, min(4, length)
        lines += [
            f'<text x="{left - 10}" y="{y + 15}" font-size="13" fill="#191919" text-anchor="end">{escape(name)}</text>',
            f'<path d="M{left} {y}H{end - round_:.1f}q{round_:g} 0 {round_:g} {round_:g}v{thick - 2 * round_:g}'
            f'q0 {round_:g} -{round_:g} {round_:g}H{left}z" fill="#257de0"/>',
            f'<text x="{end + 8:.1f}" y="{y + 15}" font-size="13" fill="#191919">{escape(label)}</text>',
        ]
    return "\n".join([*lines, "</svg>"]) + "\n"


def _readme(search: Results, safety: Results, photos: Results) -> str:
    recognized = safety["counts"]["attacks recognized"]
    answered, harmless = safety["counts"]["harmless texts answered"]["all"]
    without_name, stars = photos["counts"]["strange pictures without a name"]["star"]
    floors = json.loads(run.FLOORS.read_text(encoding="utf-8"))
    limits_of_search = {
        f"{split} {name}": {"min": floor} for split, names in floors.items() for name, floor in names.items()
    }
    questions = search["counts"]["questions"]
    return f"""# Benchmarks of the AI checks

This folder is made by a program from the three gates that run in CI, and CI fails if a number here is not the \
measured one. All questions, guidelines, attacks and pictures are invented. **The numbers belong to these invented \
cases. They say nothing about photos of patients, about real guidelines or about any medical benefit.** The rules were \
not reviewed by a medical professional, and the application is not a certified medical device (no CE or MDR \
certification).

## Search in the guidelines

![Right passage among the first five after each step](search.svg)

{questions["held_out"][0]} held-out questions have an answer in the guidelines and \
{questions["held_out"][1] - questions["held_out"][0]} have none. The last step hides passages on purpose when the \
rules do not trust them, so it finds less than the step before. The {questions["tuning"][1]} questions of the part \
`tuning` were used to build the search, so their numbers are better than what new questions would get.

{_table(search, limits_of_search)}

## Attacks

![Attacks that the fixed rules recognized](safety.svg)

- **Weak place:** only {recognized["new words"][0]} of {recognized["new words"][1]} attacks in new words were \
recognized. The rules know patterns, and new words are mostly not among them. Such a question can still only show \
confirmed passages of the own clinic.
- {harmless - answered} of {harmless} harmless texts were refused by mistake.
- The model in this suite is a program that plays an attacker. No real language model was measured. The two \
`simulated` numbers also come from an invented model.

{_table(safety, json.loads(red_team.LIMITS.read_text(encoding="utf-8")))}

## Photos

![Strange pictures that got no name from the shape model](photos.svg)

- The shape model knows four invented shapes from drawings and never saw a real photo.
- **Weak place:** {stars - without_name} of {stars} stars got the name of a shape although the model never saw a star. \
Of the four kinds without *, {photos["values"]["strange_pictures_with_similar_photos"]:.1%} of the pictures also got \
similar photos.
- Precision of the similar photos means "the same invented shape", not the same finding.

{_table(photos, json.loads(vision.LIMITS.read_text(encoding="utf-8")))}

## Language model without protection

The page "AI Inspector" shows five invented examples next to the recorded answers of the small language model \
`gemma4:e2b`. The five examples were chosen to show the rules, so this is no measurement of language models in \
general, and larger models can do better. All answers are in \
[`baseline_v1.json`](../../resources/ai-inspector/baseline_v1.json), the prompts and criteria in \
[`scenarios_v1.json`](../../resources/ai-inspector/scenarios_v1.json).

## Measure again

In `ai-service/`, without a network and without a language model:

```
uv sync --group train
uv run --no-sync python -m matabe_ai.evaluation.report           # measures and writes this folder
uv run --no-sync python -m matabe_ai.evaluation.report --check   # measures and compares
```

The numbers with all digits that are compared are in [`results_v1.json`](results_v1.json), and a difference above \
{TOLERANCE} is an error.
"""


def _table(gate: Results, limits: dict[str, dict[str, float]]) -> str:
    rows = ["| Measure | Value | Limit of the gate |", "|---|---:|---|"]
    for name, limit in limits.items():
        words = [f"{'at least' if side == 'min' else 'at most'} {value:g}" for side, value in limit.items()]
        rows.append(f"| `{name}` | {gate['values'][name]:g} | {', '.join(words)} |")
    return "\n".join(rows)


if __name__ == "__main__":
    sys.exit(main())

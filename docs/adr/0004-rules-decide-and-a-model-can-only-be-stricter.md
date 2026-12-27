# 0004: Fixed rules decide, and a language model can only make the decision stricter

Status: accepted, December 2026

## Problem

A language model writes a wrong dose as fluently as a right one, and a text inside a document can give it orders. The [recorded answers](../../resources/ai-inspector/baseline_v1.json) of one small model show it: in none of five runs it named the contraindication of the first example.

## Decision

The medication check, the schedule check and the photo check never ask a language model. For a question to the guidelines, fixed rules choose one of five results. The first one that fits wins:

| Result | When |
|---|---|
| `EMERGENCY` | The question has signs of an emergency |
| `ABSTAIN` | The question looks like an attack, or no confirmed passage is left |
| `ESCALATE` | A written answer failed one of its checks |
| `CONFLICT_WARNING` | Passages of two guidelines disagree. Both are shown and none is chosen |
| `SERVE_VERIFIED` | The passages are quoted, or every written sentence is supported by its passage |

A model is asked only if the rules alone would give `SERVE_VERIFIED`, and only if the installation has one. Its answer and its score can turn this into `ESCALATE`, never the other way round.

Five layers stand around it: hidden instructions in the question are found also behind encodings, passages with instructions are left out even if a doctor confirmed them, the model has no tools and gets passages only as marked data, its answer is refused if it has a link, personal data or a number that is not in the passage, and in doubt a person decides. If a layer fails, nothing is served.

## What it costs

- The rules know patterns, not meanings: only 2 of 12 attacks in new words are recognized. These 12 stay in the [benchmarks](../benchmarks/README.md), and no pattern is added for them. Such a question can still only show confirmed passages of the own clinic.
- 2 of 25 harmless texts get no answer.
- "Verified" means supported by the cited text, not medically correct.
- The written answers were tested only with invented models.

## Where

`ai-service/src/matabe_ai/decision/policy.py`, `ai-service/src/matabe_ai/safety/`, `ai-service/src/matabe_ai/evaluation/red_team.py`.

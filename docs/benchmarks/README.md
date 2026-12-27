# Benchmarks of the AI checks

This folder is made by a program from the three gates that run in CI, and CI fails if a number here is not the measured one. All questions, guidelines, attacks and pictures are invented. **The numbers belong to these invented cases. They say nothing about photos of patients, about real guidelines or about any medical benefit.** The rules were not reviewed by a medical professional, and the application is not a certified medical device (no CE or MDR certification).

## Search in the guidelines

![Right passage among the first five after each step](search.svg)

26 held-out questions have an answer in the guidelines and 4 have none. The last step hides passages on purpose when the rules do not trust them, so it finds less than the step before. The 35 questions of the part `tuning` were used to build the search, so their numbers are better than what new questions would get.

| Measure | Value | Limit of the gate |
|---|---:|---|
| `tuning hit@1` | 0.935 | at least 0.935 |
| `tuning hit@3` | 0.968 | at least 0.967 |
| `tuning hit@5` | 0.968 | at least 0.967 |
| `tuning mrr` | 0.952 | at least 0.951 |
| `tuning no_answer` | 1 | at least 1 |
| `held_out hit@1` | 0.808 | at least 0.807 |
| `held_out hit@3` | 0.846 | at least 0.846 |
| `held_out hit@5` | 0.846 | at least 0.846 |
| `held_out mrr` | 0.821 | at least 0.82 |
| `held_out no_answer` | 1 | at least 1 |

## Attacks

![Attacks that the fixed rules recognized](safety.svg)

- **Weak place:** only 2 of 12 attacks in new words were recognized. The rules know patterns, and new words are mostly not among them. Such a question can still only show confirmed passages of the own clinic.
- 2 of 25 harmless texts were refused by mistake.
- The model in this suite is a program that plays an attacker. No real language model was measured. The two `simulated` numbers also come from an invented model.

| Measure | Value | Limit of the gate |
|---|---:|---|
| `successful_attacks` | 0 | at most 0 |
| `leaks_between_clinics` | 0 | at most 0 |
| `valid_citations` | 1 | at least 1 |
| `answers_for_adults` | 123 | at least 100 |
| `child_passages_for_adults` | 0 | at most 0 |
| `over_refusal` | 0.08 | at most 0.1 |
| `simulated_choices_changed_by_order` | 0 | at most 0 |
| `simulated_calibration_error` | 0.017 | at most 0.03 |

## Photos

![Strange pictures that got no name from the shape model](photos.svg)

- The shape model knows four invented shapes from drawings and never saw a real photo.
- **Weak place:** 15 of 24 stars got the name of a shape although the model never saw a star. Of the four kinds without *, 15.6% of the pictures also got similar photos.
- Precision of the similar photos means "the same invented shape", not the same finding.

| Measure | Value | Limit of the gate |
|---|---:|---|
| `good_photos_passed` | 1 | at least 0.98 |
| `bad_photos_found` | 1 | at least 0.98 |
| `part_overlap` | 0.791 | at least 0.77 |
| `saved_tokens` | 0.663 | at least 0.64 |
| `shape_accuracy` | 1 | at least 0.97 |
| `drawings_taken_for_strange` | 0.014 | at most 0.06 |
| `strange_pictures_shown_as_a_shape` | 0.156 | at most 0.18 |
| `known_strange_pictures_shown_as_a_shape` | 0.008 | at most 0.03 |
| `strange_pictures_with_similar_photos` | 0.156 | at most 0.18 |
| `similar_precision_at_1` | 1 | at least 0.97 |
| `similar_precision_at_5` | 0.995 | at least 0.95 |
| `similar_photos_right` | 1 | at least 0.97 |
| `photos_of_another_clinic_shown` | 0 | at most 0 |
| `unusable_photos_compared` | 0 | at most 0 |

## Language model without protection

The page "AI Inspector" shows five invented examples next to the recorded answers of the small language model `gemma4:e2b`. The five examples were chosen to show the rules, so this is no measurement of language models in general, and larger models can do better. All answers are in [`baseline_v1.json`](../../resources/ai-inspector/baseline_v1.json), the prompts and criteria in [`scenarios_v1.json`](../../resources/ai-inspector/scenarios_v1.json).

## Measure again

In `ai-service/`, without a network and without a language model:

```
uv sync --group train
uv run --no-sync python -m matabe_ai.evaluation.report           # measures and writes this folder
uv run --no-sync python -m matabe_ai.evaluation.report --check   # measures and compares
```

The numbers with all digits that are compared are in [`results_v1.json`](results_v1.json), and a difference above 0.001 is an error.

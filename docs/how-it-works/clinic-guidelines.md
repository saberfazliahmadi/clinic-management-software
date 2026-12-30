# Confirmed Passages In, Exact Words Out

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and the medicine "Quelvatrin" and its guidelines are invented.

**In one sentence:** A file is read in a process of its own, a doctor confirms every passage, an offline search finds the passages that fit a question, and a fixed list of rules decides if the page may show them.

*About 7 minutes. New to the topic? Start with the [plain-English version](../plain-english/clinic-guidelines.md).*

## How the pieces connect

There are two paths. The first one runs once for each file:

```mermaid
flowchart LR
    file["PDF, Word<br/>or text file"] --> reader["Own process<br/>at most 8 s"] --> pending[("Passages<br/>pending")] --> doctor["A doctor<br/>decides"] --> confirmed[("Passages<br/>confirmed")]
```

The second one runs for each question:

```mermaid
flowchart TB
    db[("Database<br/>confirmed passages")]
    subgraph before["Laravel, before the request"]
        direction LR
        question["Question"] --> scrub["Guideline<br/>Question"] --> ask["Guideline<br/>Search"]
    end
    subgraph service["AI service"]
        direction LR
        safety["safety/<br/>attacks"] --> search["retrieval/<br/>search"] --> policy["policy.py<br/>decides"]
    end
    subgraph after["Laravel, after the answer"]
        direction LR
        report["Guideline<br/>Report"] --> texts["Texts from<br/>the database"] --> page["Page"]
    end
    index[("Memory:<br/>index of a clinic")]
    db --> before
    before -- "signed request" --> service
    service -- "only ids and numbers" --> after
    service -.- index
```

## What crosses the wire

A question goes out with a version, and the texts of the guidelines do not come back. This is the first example of [`guideline_ask_answer_v1.json`](../../ai-service/contracts/guideline_ask_answer_v1.json), shortened with `...`:

```json
{ "question": "Tageshöchstdosis Quelvatrin Erwachsene", "version": "025ca2a5..." }
```

```js
{
  "outcome": "ranked",
  "passages": [
    { "id": 101, "sha256": "c50c0e69...", "score": 0.9873,
      "features": { "words": 1.0, "subject": 1.0, "similarity": 0.8731, ... } },
    { "id": 102, "sha256": "8a8eb5a1...", "score": 0.9854,
      "features": { "words": 1.0, "subject": 1.0, "similarity": 0.8621, ... } }
  ],
  "index_version": "025ca2a5...",
  "decision": {
    "disposition": "CONFLICT_WARNING", "reasons": ["passages_disagree"],
    "red_flags": [], "patients": "adult",
    "left_out": { "other_patients": 0, "instruction_like": 0 },
    "conflicts": [ { "first": 101, "second": 102, "kind": "different_amounts" } ],
    "answer": null, "check": null
  }
}
```

| Field | Why it exists |
|---|---|
| `version` | A fingerprint of all confirmed passages. If a doctor changed one, the service has an old copy and answers `index_missing`. Laravel then sends the passages once and asks once more. |
| `id`, `sha256` | Laravel reads the text from its own database and compares the hash. A passage that was changed or rejected in the meantime is not shown. |
| `features` | Why a passage has its score, as single numbers. |
| `disposition` | One of five decisions. Laravel works it out a second time from the rest of the answer. |
| `answer` | `null`, unless a clinic connected its own language model. |

## Under the hood, step by step

### Path 1: from a file to a confirmed passage

**1. Read the file where it can do no harm.** PDF and Word files are complicated, and a prepared file could stop a program. So the service starts a second Python process for each file, with pypdf or python-docx. It gets no secret of the service and has 8 seconds. On Linux it may also use at most 1.5 GB of memory.

Some files are refused with a clear reason: encrypted files, scans without text, and small archives that unpack to more than 50 MB (a "zip bomb"). A Word file with tracked changes is refused too, because nobody can say which version is valid.

**2. Cut it into passages.** Each one keeps its page and section and gets a kind, such as `dose` or `contraindication`. What could not be read is listed. All passages start as `pending`.

**3. A doctor decides.** The passage lies in `guideline_entries`, and every decision is a new row in `guideline_reviews`, which is never changed.

- **Confirm:** the search may use it now. A second doctor can confirm it too, which raises its trust from 1 to 2.
- **Change:** the original text stays next to the new one. A new round begins, so earlier confirmations no longer count.
- **Reject:** the search cannot find it any more.

What if two doctors decide at the same moment? The row is locked, and each decision names the round that the doctor saw. If the text changed since then, the decision is refused and the doctor has to look again.

### Path 2: from a question to an answer

We ask *"Tageshöchstdosis Quelvatrin Erwachsene"* (highest daily dose, quelvatrin, adults). The clinic has two guidelines: the one of 2025 says 20 mg, the one of 2019 says 40 mg.

**4. Look for danger first.** Two lists run over the question. One knows signs of an emergency, such as severe breathing problems. The other one knows tricks against computers, such as "ignore all previous instructions". A trick stops the search at once.

**5. Understand the words, without a neural model.** German joins words together. `Tageshöchstdosis` is cut into its parts *Tag*, *hoch* and *Dosis*. A small list made by hand connects words with ideas in both languages. Here it finds `dose`, `maximum` and `adult`, so an English passage could fit too.

**6. Search in two ways.**

- **BM25** counts shared words. Rare words count more, and long texts get no advantage.
- **Vectors** compare pieces of 3 and 4 letters and the ideas. So a small spelling mistake does not hide a passage.

The two scores cannot be compared directly. So only the **places** in both lists count: each list gives `1 / (60 + place)`. Passage 101 is first in both, which gives 1/61 + 1/61 = 0.0328. This is called reciprocal rank fusion.

**7. Sort again with a sum that everybody can check.** Every feature is between 0 and 1 and has a fixed weight. For passage 101:

| Feature | Weight | Value | Adds |
|---|---|---|---|
| Words of the question | 0.25 | 1.0 | 0.25 |
| The subject, here the medicine | 0.20 | 1.0 | 0.20 |
| Ideas | 0.25 | 1.0 | 0.25 |
| Similarity of the vectors | 0.10 | 0.8731 | 0.0873 |
| Place in both lists | 0.05 | 1.0 | 0.05 |
| Fitting kind (`dose`) | 0.05 | 1.0 | 0.05 |
| Fitting patients (adults) | 0.10 | 1.0 | 0.10 |
| **Score** | | | **0.9873** |

A passage below 0.4 is not shown. Two other passages about the same medicine get only about 0.35, so they stay out. Showing nothing is better than showing something that only sounds similar.

**8. Decide.** The first rule that fits wins:

| Order | Decision | When |
|---|---|---|
| 1 | `EMERGENCY` | The question has a sign of an emergency |
| 2 | `ABSTAIN` | A trick was found, or nothing fits these patients |
| 3 | `ESCALATE` | A written answer did not pass its checks |
| 4 | `CONFLICT_WARNING` | Two shown passages disagree |
| 5 | `SERVE_VERIFIED` | None of these |

Both passages fit, but 20 mg and 40 mg are different amounts for the same patients. So the decision is `CONFLICT_WARNING`. The page shows both texts with their years and does not choose one.

"Verified" means here: supported by the text of a confirmed passage. It does not mean medically correct.

### Five layers against prompt injection

A prompt injection is a text that tries to give orders to a computer, for example hidden in a guideline.

1. **Decode:** hidden signs, similar letters and encoded texts are made readable. Then the text is compared with known patterns.
2. **Quarantine:** a passage that gives orders is marked for the doctor and left out of the search.
3. **A narrow question:** a model gets passages as data, has no tools and has to fill a fixed form. A random code in its instructions shows if it repeats them.
4. **Filter the answer:** links and personal data are removed, and the random code is searched.
5. **A doctor:** every doubt ends with `ESCALATE`, never with an answer. The page then advises to ask a responsible clinician. Nobody is informed automatically.

All 40 attacks of our test were stopped. But this same test was used to improve the rules. For an honest picture there are 12 more attacks in **new words**, and only 2 of them were recognized. So layers 1 and 2 stop known tricks, and the other layers are needed for the rest.

### If a clinic connects its own model

Then a model may write up to five sentences, but only when the rules alone already said `SERVE_VERIFIED`. Each sentence has to name its passage, and fixed rules compare the two. Take the passage "Der Blutdruck soll nach **zwei** Wochen kontrolliert werden":

| Sentence of the model | Result |
|---|---|
| "... nach zwei Wochen ..." | Accepted |
| "... nach vier Wochen ..." | Refused, `number` |
| "... nach 2 Wochen ..." | Refused too. It is correct, but Laravel compares the digits again, and the passage has none |

A passage with a "not" or with several numbers can only be quoted word for word. After that the model judges the answer twice, with the options in both orders. If the two results are too far apart or too low, the answer is not shown. All of this can only make the decision stricter.

## What could go wrong and what catches it

| Failure mode | How the code handles it | Honest gap or limit |
|---|---|---|
| A file is broken or made to do harm | Own process, 8 seconds, two files at once | The memory limit works only on Linux and not on Windows |
| A scan has no text | Refused as `scan_only` | There is no text recognition |
| A passage was read wrongly | The doctor sees it next to its page number before the search can use it | A doctor can overlook a mistake |
| A passage changes while somebody asks | The hash does not fit, so nothing is shown | The person has to ask again |
| Two clinics use the same service | The index belongs to the signed clinic id. 0 leaks in the test | It is one process with one memory |
| Nothing fits | `ABSTAIN` | In 4 of 26 questions that were never used for tuning, the right passage was not among the first five |
| A new kind of attack | Layers 3 to 5 | Only 2 of 12 attacks in new words were recognized |
| A harmless question looks like an attack | It is refused, and nothing is searched | 2 of 25 harmless texts were refused |

The numbers come from small, invented test sets. Written answers were never measured with a real model.

## Where this lives in the code

| Layer | File | Role |
|---|---|---|
| Laravel | [`GuidelineController.php`](../../app/Http/Controllers/GuidelineController.php), [`GuidelineReviewController.php`](../../app/Http/Controllers/GuidelineReviewController.php), [`GuidelineQuestionController.php`](../../app/Http/Controllers/GuidelineQuestionController.php) | Upload, review, questions |
| Laravel | [`GuidelineEntry.php`](../../app/Models/GuidelineEntry.php), [`GuidelineReview.php`](../../app/Models/GuidelineReview.php), [migration](../../database/migrations/2026_12_27_000001_create_guideline_tables.php) | Rounds, trust, three tables |
| Laravel | [`GuidelineSearch.php`](../../app/Services/AI/Tasks/GuidelineSearch.php), [`GuidelineReport.php`](../../app/Services/AI/Results/GuidelineReport.php), [`GuidelineDecision.php`](../../app/Services/AI/Results/GuidelineDecision.php) | Ask, check, decide again |
| Python | [`process.py`](../../ai-service/src/matabe_ai/ingestion/process.py), [`pdf.py`](../../ai-service/src/matabe_ai/ingestion/pdf.py), [`word.py`](../../ai-service/src/matabe_ai/ingestion/word.py) | The own process, both readers |
| Python | [`decompound.py`](../../ai-service/src/matabe_ai/retrieval/decompound.py), [`bm25.py`](../../ai-service/src/matabe_ai/retrieval/bm25.py), [`vectors.py`](../../ai-service/src/matabe_ai/retrieval/vectors.py), [`fusion.py`](../../ai-service/src/matabe_ai/retrieval/fusion.py), [`rerank.py`](../../ai-service/src/matabe_ai/retrieval/rerank.py) | The search |
| Python | [`policy.py`](../../ai-service/src/matabe_ai/decision/policy.py), [`grounding.py`](../../ai-service/src/matabe_ai/decision/grounding.py), [`answer.py`](../../ai-service/src/matabe_ai/decision/answer.py) | Five decisions, checks of sentences |
| Python | [`decoding.py`](../../ai-service/src/matabe_ai/safety/decoding.py), [`quarantine.py`](../../ai-service/src/matabe_ai/safety/quarantine.py), [`core.py`](../../ai-service/src/matabe_ai/safety/core.py), [`output.py`](../../ai-service/src/matabe_ai/safety/output.py) | Layers 1 to 4 |
| Tests | [`GuidelineAskTest.php`](../../tests/Feature/GuidelineAskTest.php), [`GuidelineReviewTest.php`](../../tests/Feature/GuidelineReviewTest.php), [`test_retrieval.py`](../../ai-service/tests/test_retrieval.py), [`test_decision.py`](../../ai-service/tests/test_decision.py) | Pages, review, search, decisions |
| Measured | [Benchmarks](../benchmarks/README.md), [`red_team.py`](../../ai-service/src/matabe_ai/evaluation/red_team.py) | Search and attacks, checked by CI |
| Reasons | [0004](../adr/0004-rules-decide-and-a-model-can-only-be-stricter.md), [0006](../adr/0006-offline-first-with-gates-in-ci.md) | Why rules decide, why it works offline |

---

[← Plain-English version](../plain-english/clinic-guidelines.md) · [All deep-dives](README.md) · [Next deep-dive: photo check →](photo-check.md) · [Main README](../../README.md#clinic-guidelines-prototype)

# Rules That Have to Prove Every Conflict

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and the patient on this page is invented.

**In one sentence:** Texts become codes, 17 fixed rules look for conflicts between the codes, and a conflict is shown only after a second search found the same one and a separate checker went through its proof.

*About 7 minutes. New to the topic? Start with the [plain-English version](../plain-english/medication-check.md).*

## How the pieces connect

```mermaid
flowchart TB
    db[("Database<br/>only read")]
    subgraph before["Laravel, before the request"]
        direction LR
        controller["Medication<br/>CheckController"] --> collect["Medication<br/>CheckService"] --> parts["ScrubbedParts"]
    end
    subgraph service["AI service"]
        direction LR
        extract["extraction/<br/>text to codes"] --> forward["forward.py<br/>finds"] --> backward["backward.py<br/>finds again"] --> checker["checker.py<br/>checks proofs"]
    end
    subgraph after["Laravel, after the answer"]
        direction LR
        report["MedicationReport"] --> page["Page"]
    end
    knowledge[("knowledge/<br/>drugs, rules")]
    model["Language model<br/>optional, hints only"]
    db --> before
    before -- "signed request" --> service
    service -- "signed answer" --> after
    service -.- knowledge
    service -.- model
```

The check runs only after a click, never while a page loads or when a record is saved. It changes nothing in the record.

## What crosses the wire

The invented patient Erika Mustermann has epilepsy and gets a prescription for fampridine. This is the payload and the shortened result from [`inspector_answer_v1.json`](../../ai-service/contracts/inspector_answer_v1.json):

```json
{
  "parts": [
    { "id": 1, "kind": "prescribed", "text": "Fampridine 10 mg twice daily",
      "usage": null, "redacted": false },
    { "id": 2, "kind": "allergies", "text": "No known allergies",
      "usage": null, "redacted": false },
    { "id": 3, "kind": "conditions", "text": "[NAME] has epilepsy",
      "usage": null, "redacted": true }
  ],
  "age": "adult"
}
```

```json
{
  "outcome": "conflict",
  "findings": [ {
    "rule": "fampridine_with_seizures", "severity": "contraindicated",
    "parts": [1, 3], "found_by": "rules",
    "proof": [
      { "predicate": "finding", "terms": ["fampridine_with_seizures", "part_1", "part_3"],
        "rule": "fampridine_with_seizures_1", "because": [1, 2] },
      { "predicate": "takes", "terms": ["part_1", "fampridine"],
        "rule": "prescribed_now", "because": [3] },
      { "predicate": "has", "terms": ["part_3", "seizures"],
        "rule": "condition_itself", "because": [4] },
      { "predicate": "prescribed", "terms": ["part_1", "fampridine"],
        "rule": null, "because": [] },
      { "predicate": "has_condition", "terms": ["part_3", "seizures"],
        "rule": null, "because": [] }
    ]
  } ],
  "coverage": [
    { "part": 1, "status": "checked" },
    { "part": 2, "status": "checked" },
    { "part": 3, "status": "redacted" }
  ],
  "allergies_recorded": true,
  "knowledge_version": "1.1"
}
```

| Field | Why it exists |
|---|---|
| `id` of a part | The page shows the original sentence next to a finding. Laravel keeps the originals, the service only sees numbers and scrubbed texts. |
| `redacted` | This part was changed before it was sent, so nobody may say that it was read completely. |
| `age` | Only `adult`, `child` or `unknown`. The date of birth stays in Laravel. |
| `proof` | Every line names a rule and the lines it needs, always further down. The last lines are facts from the record. |
| `coverage` | One entry for each part. It says what was not understood, so a gap can never look like good news. |

## Under the hood, step by step

**1. Cut the texts into parts.** The whole field is scrubbed first and cut afterwards, because an address can go over two parts. A prescription is cut at semicolons, new lines and commas. A comma between two digits belongs to a number and stays.

**2. Turn words into codes.** People write the same drug in many ways. So every word gets one plain form: small letters, no accents, a normal space instead of the Persian half-space. Then it is looked up in a list of 45 substances with English, German, Persian and brand names:

| Written | Plain form | Code |
|---|---|---|
| `Fampyra` | `fampyra` | `fampridine` |
| `دالفیرا` | `دالفیرا` | `fampridine` |
| `Epilepsie` | `epilepsie` | `seizures` |

Longer names win over shorter ones. A word that is in no list is not skipped: its part becomes `unclear`. Four brand names (Cinnotec, Diphosel, Progio and Ammorel) are known but have no code on purpose, because no source that we could check confirms their substance.

**3. Read the dose, if it is simple.** `10 mg twice daily` is 20 mg a day. The highest daily dose in the list for fampridine is 20 mg, so this is not too much. Only four substances have such a limit (fampridine, metformin, ibuprofen, paracetamol), and it is used only for adults. A dose that cannot be read for sure is reported as `dose_not_checked`.

**4. Write facts and rules in the same form.** The record is now two facts: `prescribed(part_1, fampridine)` and `has_condition(part_3, seizures)`. The rules are Horn clauses. That means: one result, and only conditions that have to be true. These three are enough for our example:

```text
takes(D, S)   if  prescribed(D, S)
has(C, X)     if  has_condition(C, X)
finding(fampridine_with_seizures, D, C)   if  takes(D, fampridine)  and  has(C, seizures)
```

There is no "not" in these rules. So a new fact can add a finding but never remove one, and every search comes to an end.

**5. Search forward: what follows from the facts?** The search runs in rounds. In every round, at least one condition has to come from the round before, so no combination is tried twice.

- Round 1 adds `takes(part_1, fampridine)` and `has(part_3, seizures)`.
- Round 2 adds the finding.
- Round 3 adds nothing, so the search ends.

**6. Search backward: can this be proved?** The second search starts at the other end. It asks "is there any finding?", looks for rules with this result, asks for their conditions, and so on until it reaches facts. It keeps a table with the answers to every question, so a rule that needs itself does not run in a circle.

**7. Compare, then check every line.** Both searches must have found exactly the same findings. After that, `checker.py` goes through every proof step by step. It shares no code with the two searches, so a mistake there does not repeat itself here.

If anything differs, there is **no result at all**. The service answers with an error, and the page says that nothing was checked. This is called failing closed. The reason is simple: if one search misses a conflict and the page stays quiet, a doctor could take the silence for a "yes".

**8. Choose one of three outcomes.**

| Outcome | When |
|---|---|
| `conflict` | At least one proved finding, no matter what else is missing |
| `no_rule_matched` | No finding, every part was read completely, **and** the record says something about allergies |
| `incomplete` | Everything else |

In our example part 3 is `redacted`. So without the epilepsy rule, the result would be `incomplete` and not "all fine". The page never says "no conflict". It says "No rule of this small rule base matched".

**9. Work it out again in Laravel.** `MedicationReport` checks that every part came back in the right order, that the redacted part is reported, that the outcome follows from the coverage, and that no proof has a loose end or a circle. Links to sources are accepted only for three official websites.

### Where a language model may help, and where not

By default there is none. A clinic can connect its own model, and then it is asked only about parts that the rules did **not** understand, for example because of a spelling mistake. It has 8 seconds in total and fills a fixed form: the number of the part, the exact words, a code and a meaning.

Fixed rules check each hint. The words must stand in that part, and the code must exist in the knowledge base. A hint can only **add** something, and the part stays `unclear` even then. Steps 5 to 7 run after every way through the program, so no model can skip them. A finding that rests on a hint is marked with `found_by: model`.

## What could go wrong and what catches it

| Failure mode | How the code handles it | Honest gap or limit |
|---|---|---|
| A drug or a word is unknown | `unknown_drug` or `unclear`, so the outcome can never be `no_rule_matched` | The list is small, so real records will often be incomplete |
| "The mother has epilepsy" | It is not a condition of the patient, and the part is `unclear` | Only known patterns of sentences are recognized |
| A drug name stands in a note, without "takes" | The part is `unclear`, never "taken" for sure | The doctor has to read it |
| One of the two searches has a bug | Different findings or a broken proof: no result, only an error | If a **rule** itself is wrong, both searches agree on the wrong thing. No doctor has reviewed the 17 rules |
| The model invents a drug | Words or code do not fit, so the hint is dropped | A wrong word with a valid code can still add a false finding, which is then marked as a hint |
| More than 120 names in one record | Refused before the search starts | Such a record cannot be checked |

## Where this lives in the code

| Layer | File | Role |
|---|---|---|
| Laravel | [`MedicationCheckController.php`](../../AppEHR/src/Http/Controller/MedicationCheckController.php), [`MedicationCheckService.php`](../../AppEHR/src/Services/MedicationCheckService.php) | The button, and which fields are used |
| Laravel | [`ScrubbedParts.php`](../../app/Services/AI/Privacy/ScrubbedParts.php) | Scrubs, cuts, keeps the originals |
| Laravel | [`MedicationReport.php`](../../app/Services/AI/Results/MedicationReport.php) | Works the outcome out again |
| Python | [`medication_safety.py`](../../ai-service/src/matabe_ai/tasks/medication_safety.py) | The order of all steps |
| Python | [`words.py`](../../ai-service/src/matabe_ai/knowledge/words.py), [`offline.py`](../../ai-service/src/matabe_ai/extraction/offline.py), [`doses.py`](../../ai-service/src/matabe_ai/extraction/doses.py) | Plain forms, codes, doses |
| Python | [`drugs_v1.json`](../../ai-service/src/matabe_ai/knowledge/drugs_v1.json), [`rules_v1.json`](../../ai-service/src/matabe_ai/knowledge/rules_v1.json) | Names, rules and their sources |
| Python | [`forward.py`](../../ai-service/src/matabe_ai/reasoning/forward.py), [`backward.py`](../../ai-service/src/matabe_ai/reasoning/backward.py), [`checker.py`](../../ai-service/src/matabe_ai/reasoning/checker.py), [`findings.py`](../../ai-service/src/matabe_ai/reasoning/findings.py) | Two searches, the checker, the comparison |
| Python | [`live.py`](../../ai-service/src/matabe_ai/extraction/live.py) | The question to an optional model |
| Tests | [`MedicationCheckTest.php`](../../tests/Feature/MedicationCheckTest.php), [`test_reasoning.py`](../../ai-service/tests/test_reasoning.py), [`test_knowledge.py`](../../ai-service/tests/test_knowledge.py) | Page, both searches, every rule |
| Reasons | [0004](../adr/0004-rules-decide-and-a-model-can-only-be-stricter.md), [0005](../adr/0005-laravel-works-every-answer-out-again.md) | Why rules decide, why Laravel checks again |

---

[← Plain-English version](../plain-english/medication-check.md) · [All deep-dives](README.md) · [Next deep-dive: schedule check →](schedule-check.md) · [Main README](../../README.md#medication-and-allergy-check-prototype)

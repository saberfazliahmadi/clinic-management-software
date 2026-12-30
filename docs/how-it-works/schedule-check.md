# From Thirteen Relations to One Real Timetable

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and the day on this page is invented.

**In one sentence:** Every wish about time becomes a number, a quick comparison looks for contradictions in the order, a search then looks for real times in whole minutes, and if there are none, the entries are reduced until each one that is left is needed for the conflict.

*About 7 minutes. New to the topic? Start with the [plain-English version](../plain-english/schedule-check.md).*

## How the pieces connect

```mermaid
flowchart TB
    db[("Database<br/>time of the appointment")]
    subgraph before["Laravel, before the request"]
        direction LR
        controller["Schedule<br/>CheckController"] --> entries["ScheduleEntries<br/>only numbers"] --> task["Tasks/<br/>ScheduleCheck"]
    end
    subgraph service["AI service"]
        direction LR
        paths["path_consistency.py<br/>order only"] --> search["search.py<br/>real minutes"] --> shrink["conflicts.py<br/>leaves entries out"]
    end
    subgraph after["Laravel, after the answer"]
        direction LR
        report["ScheduleReport"] --> page["Page"]
    end
    db --> before
    before -- "signed request" --> service
    service -- "signed answer" --> after
```

No language model is asked, and nothing is booked or changed.

## What crosses the wire

The invented day: an appointment from 10:00 to 10:30, then an infusion of at least 2 hours, then an observation of at least 1 hour. The observation has to be within the shift of the nurse, from 8:00 to 13:00. This is the whole payload, from [`inspector_answer_v1.json`](../../ai-service/contracts/inspector_answer_v1.json):

```json
{
  "steps": [
    { "id": 1, "starts_at": 600,  "ends_at": 630,  "minimum_minutes": null },
    { "id": 2, "starts_at": null, "ends_at": null, "minimum_minutes": 120 },
    { "id": 3, "starts_at": null, "ends_at": null, "minimum_minutes": 60 },
    { "id": 4, "starts_at": 480,  "ends_at": 780,  "minimum_minutes": null }
  ],
  "relations": [
    { "id": 1, "first": 2, "second": 1, "allowed": ["met_by", "after"] },
    { "id": 2, "first": 3, "second": 2, "allowed": ["met_by", "after"] },
    { "id": 3, "first": 3, "second": 4, "allowed": ["starts", "equals", "during", "finishes"] }
  ]
}
```

```json
{
  "outcome": "conflict",
  "schedule": null,
  "conflict": {
    "entries": [
      { "kind": "ends_at", "number": 1 }, { "kind": "minimum_minutes", "number": 2 },
      { "kind": "minimum_minutes", "number": 3 }, { "kind": "ends_at", "number": 4 },
      { "kind": "relation", "number": 1 }, { "kind": "relation", "number": 2 },
      { "kind": "relation", "number": 3 }
    ],
    "is_minimal": true, "found_by": "search", "reasons": []
  },
  "durations": [ { "step": 2, "status": "too_short" }, { "step": 3, "status": "too_short" } ]
}
```

| Field | Why it exists |
|---|---|
| `starts_at`, `ends_at` | Minutes after midnight on the day of the appointment. 600 is 10:00, and the evening before is negative. |
| `id` | A number instead of a name. The word "infusion" and the date stay in Laravel. |
| `allowed` | The wish of the form as fixed names. "After or exactly at the end" is `met_by` or `after`. |
| `entries` | The answer points at entries of the request. Laravel turns the numbers back into sentences. |
| `is_minimal` | `true` means: leave out any one of these entries, and the others fit together. It does not mean that there is no smaller conflict. |

This payload is private by design. Personal data is not removed from it, because there is **no field** that could hold any. Real times still say something about a day of a clinic, so the check needs both switches.

## Under the hood, step by step

**1. Thirteen ways for two spans of time.** James Allen showed in 1983 that two spans can stand to each other in exactly 13 ways: six pairs that mirror each other, and `equals`.

| Relation | Mirror | Picture (`A` above `B`) |
|---|---|---|
| `before` | `after` | `AAA.....`<br/>`.....BBB` |
| `meets` | `met_by` | `AAAA....`<br/>`....BBBB` |
| `overlaps` | `overlapped_by` | `AAAAA...`<br/>`...BBBBB` |
| `starts` | `started_by` | `AAA.....`<br/>`BBBBBBBB` |
| `during` | `contains` | `..AAA...`<br/>`BBBBBBBB` |
| `finishes` | `finished_by` | `.....AAA`<br/>`BBBBBBBB` |

A wish often allows several of them. So each relation gets one bit, and a wish is a number with 13 bits. "After or exactly at the end" is `1100000000000`. Two wishes about the same steps are combined with a bitwise AND: what is left is allowed by both. If nothing is left, they contradict each other.

**2. Follow the order through a third step.** The infusion is after the appointment, and the observation is after the infusion. So the observation is after the appointment, although nobody wrote this down. The function `compose()` calculates it for every pair of relations. Here two times "`met_by` or `after`" give only `after`.

**3. Repeat until nothing changes.** `path_consistency.py` compares every two steps through every third one and removes what is impossible. When a pair gets smaller, its neighbours are looked at again. This method is called PC-2 (Alan Mackworth, 1977). Every result remembers the entries it came from, so a contradiction can name its reasons.

For our day it finds **no** conflict. For example, the observation can still be `during` the shift or `finishes` it. That is right, because this step knows only the order. It does not know that 2 hours and 1 hour are too long.

And there is a second reason not to stop here. PC-2 can pass a plan that is impossible: every three steps fit together, but all of them do not. We found such a plan with five steps among 1,806 random ones, and it is a fixed test now.

**4. Look for real minutes.** `search.py` writes every entry as a limit such as "at least 120 minutes later". For all moments together it keeps a table with the largest possible distance between every two of them. A new limit updates the whole table at once.

You can follow the conflict by hand, from the end of the shift:

```text
shift ends                              780   13:00
minus 60 min of observation             720   latest start of the observation, 12:00
minus 120 min of infusion               600   latest start of the infusion, 10:00
but the appointment ends at             630   10:30, so 30 minutes are missing
```

When a wish leaves several ways open, the search tries them one after the other and goes back when one fails. This is called backtracking. It starts with the wish that has the fewest ways. If it finds times, they are compared with every entry once more before they are returned.

The search may add at most 25,000 limits for one request. It counts limits and not seconds, so the same question has the same answer on a slow and on a fast computer. The search for this day needs 16. If the limit is used up, the outcome is `undecided`, never a guess.

**5. Reduce the conflict.** Nine entries cannot all be true. But which ones matter? `shrink()` leaves out one entry after the other and searches again:

| Left out | Do the others fit now? | So this entry is |
|---|---|---|
| Appointment starts at 10:00 | No | not needed, it stays out |
| Appointment ends at 10:30 | Yes, the infusion could start at 10:00 | needed |
| Infusion takes 2 hours | Yes | needed |
| Observation takes 1 hour | Yes | needed |
| Shift starts at 8:00 | No | not needed, it stays out |
| Shift ends at 13:00 | Yes | needed |
| Each of the three relations | Yes | needed |

Seven entries are left. The conflict is now **irreducible**: leave out any one of them, and the others fit.

That is not the same as the **smallest** conflict. Think of a plan with two separate contradictions, one with 3 entries and one with 4. If the first entry that is tried belongs to the small one, the rest is still impossible because of the big one. So this entry stays out, and the search ends with the 4. With another order of the entries it ends with the 3. To find the smallest one for sure, it would have to try very many combinations. So the page only promises what is true.

**6. Check it with the other method, then in Laravel.** If PC-2 found the conflict, the search has to fail for its entries too. If it does not, there is no result. `ScheduleReport` then compares a found timetable with every entry, and it accepts only entries that were really sent.

## What could go wrong and what catches it

| Failure mode | How the code handles it | Honest gap or limit |
|---|---|---|
| A plan passes PC-2 but is impossible | A schedule is reported only after the search found real times | None known for this step |
| Too many ways to try | `undecided` after 25,000 limits | Then nothing is known about the plan |
| The 25,000 are used up while the conflict is reduced | `is_minimal` is `false`, and the page says that perhaps not all entries are needed | The conflict is right but can be longer than necessary |
| There are two conflicts | One of them is shown | After correcting it, the check has to run again |
| The times do not decide if a step is long enough | `not_checked` instead of "long enough" | The person has to add a time |
| Somebody sends another time for the appointment | The start of step 1 always comes from the database, never from the form | The change to summer time is not considered |
| A long search blocks other clinics | It runs in its own thread, and a request takes one to two seconds at most | There is only one process for all clinics |

## Where this lives in the code

| Layer | File | Role |
|---|---|---|
| Laravel | [`ScheduleCheckController.php`](../../app/Http/Controllers/ScheduleCheckController.php), [`ScheduleCheckRequest.php`](../../app/Http/Requests/ScheduleCheckRequest.php) | The form and its validation |
| Laravel | [`ScheduleEntries.php`](../../app/Services/AI/Privacy/ScheduleEntries.php), [`ScheduleWords.php`](../../app/Services/AI/Tasks/ScheduleWords.php) | Words and times to numbers and codes |
| Laravel | [`ScheduleReport.php`](../../app/Services/AI/Results/ScheduleReport.php) | Compares the answer with what was sent |
| Python | [`schedule_check.py`](../../ai-service/src/matabe_ai/tasks/schedule_check.py) | The order of all steps, the limits |
| Python | [`allen.py`](../../ai-service/src/matabe_ai/temporal/allen.py) | 13 relations as bits, `compose()` |
| Python | [`path_consistency.py`](../../ai-service/src/matabe_ai/temporal/path_consistency.py), [`search.py`](../../ai-service/src/matabe_ai/temporal/search.py), [`conflicts.py`](../../ai-service/src/matabe_ai/temporal/conflicts.py) | PC-2, real minutes, reducing |
| Both | [`schedule_v1.json`](../../ai-service/contracts/schedule_v1.json), [`schedule_answer_v1.json`](../../ai-service/contracts/schedule_answer_v1.json) | Codes, and whole real answers |
| Tests | [`ScheduleCheckTest.php`](../../tests/Feature/ScheduleCheckTest.php), [`test_path_consistency.py`](../../ai-service/tests/test_path_consistency.py), [`test_schedule_search.py`](../../ai-service/tests/test_schedule_search.py), [`schedules.py`](../../ai-service/tests/schedules.py) | Page, both methods, the plan that fools PC-2 |
| Reasons | [0005](../adr/0005-laravel-works-every-answer-out-again.md) | Why Laravel checks again |

---

[← Plain-English version](../plain-english/schedule-check.md) · [All deep-dives](README.md) · [Next deep-dive: clinic guidelines →](clinic-guidelines.md) · [Main README](../../README.md#schedule-check-prototype)

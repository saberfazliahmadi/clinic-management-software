# 0005: Laravel works every answer out again before it shows it

Status: accepted, December 2026

## Problem

A signature proves where an answer comes from, not that it is right. An error in the service, or two versions that do not fit together, could show a doctor "no conflict" for a drug that was never checked.

## Decision

- Each task has a class in `app/Services/AI/Results/` that knows what was sent. It works the result out again and gives nothing back if one detail does not fit. The page then says that nothing was checked.
- Examples: every part of a prescription has to come back in the same order, a changed part has to be reported, a proof can not have loose ends, a found schedule has to fit to the entries, the decision about a guideline has to follow from its signals, and the list of similar photos has to be the one that Laravel calculates itself.
- An unknown field, code or address of a source makes the whole answer invalid.
- Texts of guidelines are never taken from the answer. The service returns ids and hashes, and Laravel reads the confirmed passages from the database again.
- The page never says "no conflict". It says which parts were not checked.

## What it costs

- The rules of a decision exist in Python and in PHP. A change needs both, and the examples in `ai-service/contracts/`. Both test suites read these files, and the suite `Bridge` runs Laravel with the real service.
- Both sides have to calculate the same rounding, so the similarity uses whole numbers up to the last step.
- This finds errors and answers that do not fit. It does not find a medical error in a rule.

## Where

`app/Services/AI/Results/`, `ai-service/contracts/`, `tests/Bridge/`.

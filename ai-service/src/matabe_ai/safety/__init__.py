"""The layers that stand around a question to the guidelines.

1. decoding, signatures: what the question hides and whether it wants something else than a search
2. quarantine: passages that talk to a computer never reach a model or a page
3. core: the only question that a model gets, with a canary, passages as data and a strict schema
4. output: links, personal data and the canary in an answer, before decision/grounding.py reads it
5. a doctor: decision/policy.py answers ESCALATE as soon as something is not clear

Patterns only know what somebody wrote down. They make an attack harder and do not rule it out."""

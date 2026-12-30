# How the AI Features Work Under the Hood

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and every patient, medicine guideline and picture in these pages is invented.

These six pages are for engineers and for everybody who wants to know exactly what happens after the click. Each one follows **one real example** through the code: what is sent, what is calculated, what comes back, and what happens when something goes wrong. The numbers come from the code, from its test files and from the recorded measurements.

You do not need to know this codebase or medicine. Special terms are explained where they first appear. If you prefer to start without any code, read the [plain-English guides](../plain-english/README.md) first. They cover the same six topics in about three minutes each.

## The six deep-dives, in reading order

1. **[The signed border between Laravel and Python](ai-service-boundary.md)**: how eight signed lines stop changed and repeated requests, and why personal data is removed on both sides.
2. **[Rules that have to prove every conflict](medication-check.md)**: how two different searches must find the same conflict, and why a disagreement gives no result at all.
3. **[From thirteen relations to one real timetable](schedule-check.md)**: how time becomes bits and minutes, and how a conflict is reduced to the entries that matter.
4. **[Confirmed passages in, exact words out](clinic-guidelines.md)**: how a file becomes reviewed passages, how the offline search scores them, and what stands between an attack and an answer.
5. **[A photo check that can say "I do not know this"](photo-check.md)**: how a photo is measured, how a network runs without PyTorch, and how the distance to known pictures keeps it quiet.
6. **[Five fixed examples through the real code](ai-inspector.md)**: how the examples use the real classes without real data, and how 25 answers of a language model were recorded and judged.

## Three ideas that you will see on every page

- **Laravel does not trust the answer.** A signature proves who sent it. So a class in Laravel also works the result out again from what it sent.
- **In doubt there is no result.** An error, a gap or a disagreement is shown as such and never as "all fine".
- **Fixed rules decide.** A language model is optional and off. It can add a hint or write sentences that fixed rules check, but it can never make a decision less strict.

## How to read a page

Every page has the same parts: a diagram, a real request with its answer, the steps, a table with everything that can go wrong, and a map of the code. The column "Honest gap or limit" is as important as the rest. It names what the code does **not** solve.

## Would you like to see more?

- [Try the demo on your own computer](../../README.md#try-it-with-one-command), with an invented clinic.
- [Read the measured results](../benchmarks/README.md), written by a program and compared by CI.
- [Read the design decisions](../adr/README.md), with their reasons and costs.
- [Read the reference of the AI service](../../ai-service/README.md), with all addresses, settings and limits.

---

[← Back to main README](../../README.md) · [Plain-English guides](../plain-english/README.md) · [Start with the first deep-dive →](ai-service-boundary.md)

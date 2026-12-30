# MatabeOnline in Plain English

<p align="center">
  <img src="../images/flows/matabeonline-overview-flow.gif" width="100%" alt="Animated overview: on the left the clinic application, which works on its own. In the middle a protected border that removes known personal data from texts and seals every request. On the right a separate helper program that checks medicines, times, guidelines and photos." />
</p>

*The moving picture has some technical words. You can skip them, the six guides explain everything step by step.*

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and every patient and example in these guides is invented.

You need no technical knowledge for these pages. Each guide takes about three minutes, and the technical words are translated at the end of it.

## What is MatabeOnline?

A clinic has a lot to keep track of: patients, appointments, payments and the notes of every visit. MatabeOnline is a web application for this daily work.

It also has a helper that a clinic can switch on. The helper looks at a prescription, a plan for the day, a guideline or a photo, and points out what does not fit. One idea is behind all of it: **the computer gives advice, and people decide.** The helper never saves a record, changes an appointment or sends a message.

## The six guides, in reading order

1. **[A sealed envelope for every question](ai-service-boundary.md)**: how the application protects the details of a patient before the helper sees anything.
2. **[A second pair of eyes for a prescription](medication-check.md)**: how it notices that a medicine does not go with an illness, and shows the reason.
3. **[Will all of this fit into the day?](schedule-check.md)**: how it finds out that a plan is 30 minutes too long, although every line of it looks fine.
4. **[A librarian who only hands out confirmed pages](clinic-guidelines.md)**: how a question gets the exact words of the clinic's own guidelines, and no invented answer.
5. **[Is this picture good enough to look at?](photo-check.md)**: how it spots a blurry or dark photo, and why "I do not know this picture" is a good answer.
6. **[The same five tests, with and without a seatbelt](ai-inspector.md)**: how you can compare these checks with a small AI that works alone.

## Why the weak places are here too

Every guide has a part called "What it does not do". It names what the project cannot do and where its own tests went wrong. A tool for a clinic should be honest about this first. All numbers come from invented patients, questions and pictures, so they say nothing about real patients.

## Would you like to see more?

- [Try the demo on your own computer](../../README.md#try-it-with-one-command), with an invented clinic. It needs a program called Docker.
- [Read the measured results](../benchmarks/README.md), with all numbers.
- [Look under the hood](../how-it-works/README.md), in six technical pages with one real example each.
- [Read why it was built like this](../adr/README.md), in seven short notes for technical readers.

---

[← Back to main README](../../README.md) · [Start with the first guide →](ai-service-boundary.md)

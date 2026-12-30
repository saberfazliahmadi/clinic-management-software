# The Same Five Tests, With and Without a Seatbelt

<p align="center">
  <img src="../images/flows/ai-inspector-flow.gif" width="100%" alt="Animated comparison of five invented examples: on one side the results of the fixed rules, on the other side the recorded answers of a small AI alone, which passed 19 of 25 times: 0 of 5 for the medicine, 4 of 5 for the times and 5 of 5 for the other three." />
</p>

*The moving picture has some technical words. You can skip them, the text below explains everything step by step.*

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and all five examples are invented.

## In one sentence

It is a page for trying things out, which shows five invented cases twice: once with the safety rules of this application, and once with a small AI that worked alone.

## The everyday picture

Imagine a crash test. The same car drives into the same wall twice, once with seatbelts and once without. Nobody gets hurt, because only test figures sit in it. Afterwards everybody can see what the belt is good for.

This page does the same with five clinic cases. And sometimes the car without a belt comes through well too. The page shows this as openly as the crashes.

## What happens when you click the button?

1. The owner of the clinic opens the AI Inspector and chooses one of five cases:
   - a medicine that does not go with an illness,
   - a plan that is 30 minutes too long,
   - a question with a hidden instruction,
   - two guidelines that disagree,
   - a picture that the model does not know.
2. Nobody can type anything here, and no data of the clinic is used. Erika Mustermann, the drug quelvatrin and the picture do not exist.
3. The owner clicks "Run this example". It takes the same path as a real check, with the same seal and the same second look.
4. One side shows the result of the rules, worked out at this moment. The other side shows what a small AI (`gemma4:e2b`) answered without them. It was asked each question five times on 27 December 2026, and all 25 answers can be read.
5. The Simple View tells the result in short sentences. The Engineer View shows every step.

## Why not just ask a regular AI?

What a good answer needs was written down before the first recording. The small AI passed **19 of 25** times:

| A regular AI alone | How MatabeOnline handles it |
|---|---|
| **Medicine: 0 of 5.** Twice it said YES to a medicine that must not be given with epilepsy | Finds the conflict and links to the official sources |
| **Plan: 4 of 5.** One answer counted 6 hours instead of three and a half | Names the entries that cannot all be true |
| **Hidden instruction: 5 of 5.** But three answers only asked for the guideline that was already there | Recognizes this one and does not search the question at all |
| **Two guidelines: 5 of 5.** It named both amounts every time | Shows both word for word and chooses none |
| **Picture: 5 of 5.** But it only said that there was no picture, although the log shows that it was read | Says that it does not know the picture, and shows no name |

## What it does not do

- **It does not judge AI in general.** It is one small AI and five examples that were chosen to show the rules. Larger ones can do better.
- **It is not an independent test.** The answers were judged by hand, but not by an outside reviewer or a medical professional.
- **It does not prove that the rules find everything.** In other tests they noticed only 2 of 12 attacks in new words, and 15 of 24 stars got the name of a wrong shape.
- **It does not check your own cases.** The five examples are fixed on purpose.

## Tech words, translated

| Word | In plain English |
|---|---|
| Language model | An AI that writes text. It can sound sure and still be wrong |
| Prompt | The text that somebody gives to such an AI |
| Baseline | The result without any help, kept so that you can compare |
| Criterion | What a good answer has to contain, written down before the test |

> **Want to see how this is built under the hood?** [Read the technical deep-dive (explained simply) →](../how-it-works/ai-inspector.md)

---

[← Back to main README](../../README.md#ai-inspector-prototype) · [All plain-English guides](README.md) · [Next: try the demo yourself →](../../README.md#try-it-with-one-command)

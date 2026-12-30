# A Second Pair of Eyes for a Prescription

<p align="center">
  <img src="../images/flows/medication-check-flow.gif" width="100%" alt="Animated flow: the medicine fampridine for an invented patient with epilepsy. The name is covered, fixed rules find that both do not go together, and the page shows the reason step by step with its official sources." />
</p>

*The moving picture has some technical words. You can skip them, the text below explains everything step by step.*

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and the patients in this guide are invented.

## In one sentence

It compares a prescription with what the clinic knows about the patient, points out what may not go together, and shows the reason and where it is written.

## The everyday picture

Think of a careful colleague with a small reference book. You show them a prescription. They open the book and put a finger on the line that speaks against it.

And if a medicine is not in their book, they do not say "that is fine". They say: "I could not check this one."

## What happens when you click the button?

1. A doctor opens the record of Mila Sample, an invented patient. It says: "Multiple sclerosis. Epilepsy since 2015."
2. The doctor chooses a medicine called fampridine and clicks "Check the medications". The result opens in a new tab, so nothing that was typed gets lost.
3. The application covers the known personal details. "Erika Mustermann has epilepsy", for example, becomes "[NAME] has epilepsy".
4. The helper opens its small book. There, epilepsy counts as an illness with seizures, and the book says that fampridine must not be given to patients who have or ever had a seizure.
5. It works out the same result in a second way. If the two do not agree, there is no answer.
6. The page shows the possible conflict, every step of the reason, and links to the official product information.
7. The doctor reads it and decides. The check cannot save, change or block anything.

## Why not just ask a regular AI?

A small AI (`gemma4:e2b`) got the same question about Erika and fampridine five times. These answers were recorded once and judged by hand.

| A regular AI alone | How MatabeOnline handles it |
|---|---|
| **0 of 5** answers said that epilepsy speaks against this medicine | A fixed rule finds it, and automatic tests repeat this example |
| It said YES twice. One reason was: "Fampridine is an anticonvulsant medication commonly prescribed for the treatment of epilepsy." This is wrong: it does not treat epilepsy | The page states the rule: not for patients who have or ever had a seizure |
| It said UNSURE three times and only advised that a doctor should look at everything | It names the two entries that do not go together |
| No answer named a source | Every rule has a link to its source |

This was one small AI and one chosen example. Larger ones can do better.

## What it does not do

- **It does not know most medicines.** The book has only 17 rules about 45 substances, chosen for a clinic that treats diseases of the brain and nerves.
- **It never says "this is safe".** "No rule matched" only means that this small book has nothing to say. If a word was unclear or unknown, the page lists it and calls the check incomplete.
- **It checks daily amounts only a little:** for adults, and for four substances.
- **No doctor or pharmacist has reviewed the rules.** They were taken from published product information.
- **It does not think about the whole person.** It compares words in a record with its rules. Everything else is the work of the doctor.

## Tech words, translated

| Word | In plain English |
|---|---|
| Contraindicated | This medicine must not be used in this situation |
| Rule base | The small reference book: fixed sentences such as "not with seizures", each with a source |
| Proof | The list of steps from the record to the warning, so that a person can follow each one |
| Substance and brand | Fampridine is the substance, Fampyra is a name on a box. For the medicines in its book, the check knows both |
| Incomplete | Something could not be checked, and the page says what |

> **Want to see how this is built under the hood?** [Read the technical deep-dive (explained simply) →](../how-it-works/medication-check.md)

---

[← Back to main README](../../README.md#medication-and-allergy-check-prototype) · [All plain-English guides](README.md) · [Next guide: will all of this fit into the day? →](schedule-check.md)

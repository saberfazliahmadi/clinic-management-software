# Will All of This Fit into the Day?

<p align="center">
  <img src="../images/flows/schedule-check-flow.gif" width="100%" alt="Animated timeline: an appointment from 10:00 to 10:30, then an infusion of at least two hours and an observation of at least one hour. They end at 13:30, but the shift of the nurse ends at 13:00." />
</p>

*The moving picture has some technical words. You can skip them, the text below explains everything step by step.*

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and the day in this guide is invented.

## In one sentence

It tells you if the steps around an appointment fit together in time, and if they do not, it shows which entries contradict each other.

## The everyday picture

Imagine a wooden box. It stands for the shift of a nurse, from 08:00 to 13:00. You have three blocks to put in: 30 minutes, two hours and one hour.

Together they are three and a half hours long, and the box holds five. That looks easy. But the first block is nailed down at 10:00, so the last one sticks out at the end.

## What happens when you click the button?

1. Someone in the clinic opens the schedule check for an appointment at 10:00. It takes until 10:30.
2. They add an infusion of at least two hours and an observation of at least one hour. The observation has to be within the nurse's shift, which ends at 13:00.
3. They click "Check this schedule". Only times, lengths and the numbers of the steps are sent, and nothing about the patient.
4. The helper puts the blocks in order:

   | Time | Step |
   |---|---|
   | 10:00 to 10:30 | Appointment |
   | 10:30 to 12:30 | Infusion |
   | 12:30 to 13:30 | Observation |
   | **13:00** | **The shift ends, 30 minutes too early** |

5. The page says "These entries can not all be true" and lists them. If you leave out any one of them, the others fit together.
6. People decide what to change: an earlier start, another nurse or another day. The check itself books and changes nothing.

If everything fits, the page shows one possible plan as an example.

## Why not just ask a regular AI?

| A regular AI alone | How MatabeOnline handles it |
|---|---|
| A small AI (`gemma4:e2b`) did well here: **4 of 5** answers were right with the right reason | It names the entries that contradict each other and shows each step |
| One answer said NO, which is right, but it counted 6 hours instead of three and a half | A plan is shown only after its times were compared with every entry again |
| You have to check the calculation yourself | It says "duration not checked" or "could not decide" when it does not know |
| You type everything into a text, perhaps with a name | The form sends no name and no text |

This was one chosen example, and larger AIs can do better.

## What it does not do

- **It knows only the clock.** It does not know if a step is needed, how long it should take, or if a doctor or a room is free.
- **It does not look at the rest of the day.** Other appointments of the clinic are not compared.
- **It shows one problem at a time.** After you fix it, there can be another one, so check again.
- **It cannot check a length without clock times.** For "eight hours without food" it needs to know when these hours start and end.
- **Its plan is an example, not a recommendation.** There can be many others.

## Tech words, translated

| Word | In plain English |
|---|---|
| Interval | A stretch of time with a start and an end, such as 10:00 to 10:30 |
| Constraint | Something that has to be true, such as "the observation ends before the shift does" |
| Irreducible conflict | A group of entries that cannot all be true, but fit as soon as you leave out any one of them |
| Search | Trying possible times one after the other, and going back a step when one does not work |

> **Want to see how this is built under the hood?** [Read the technical deep-dive (explained simply) →](../how-it-works/schedule-check.md)

---

[← Back to main README](../../README.md#schedule-check-prototype) · [All plain-English guides](README.md) · [Next guide: a librarian who only hands out confirmed pages →](clinic-guidelines.md)

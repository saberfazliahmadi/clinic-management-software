# Is This Picture Good Enough to Look At?

<p align="center">
  <img src="../images/flows/photo-check-flow.gif" width="100%" alt="Animated flow with a picture that a computer drew: first the sharpness and the light are checked, then the part that stands out is cut out, and a very small image model either names one of four invented shapes or says that it does not know the picture." />
</p>

*The moving picture has some technical words. You can skip them, the text below explains everything step by step.*

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and the pictures in this guide were drawn by a computer.

## In one sentence

It tells a doctor if a photo is sharp and bright enough to be judged, for example before the patient leaves, and it says nothing about any illness.

## The everyday picture

You take a photo of a letter to send it to a friend. Before you send it, you look at it: is it blurry, too dark, too small? That is the main part of this check.

After that comes a very young helper who has learned only four shapes. If you show it something else, the honest answer is: "I do not know this one."

## What happens when you click the button?

1. A doctor opens a saved record and clicks the button next to a photo. The photo itself stays as it is.
2. **Can it be judged?** The check looks at sharpness, light, contrast and size. If something is wrong, the page says "Take this photo again or look at it closely" and stops there.
3. **What stands out?** Our example is a drawing of a dark round spot on a calm background. The page shows this part, and the same photo with everything else covered.
4. **Is it a known shape?** A very small image model knows only four invented shapes: no single shape, one round spot, one line and one ring. Here it says "one round spot" and colors the places that counted.
5. **Are there similar ones?** The page can list photos of the same clinic with a similar shape, only as "Photo #12", without a name.
6. **Now a star.** The model never learned stars, so it should say that it does not know such pictures, and show no name. This does not always work, as you can read below.

For most real photos, "I do not know this picture" is the expected answer. No real photo was tested.

## Why not just ask a regular AI?

| A regular AI alone | How MatabeOnline handles it |
|---|---|
| A small AI (`gemma4:e2b`) got an unknown picture. Five times it answered that there was no picture, although the log shows that it was read | It first answers a simpler question: can this photo be judged at all? |
| So this test says nothing about how well that AI reads pictures | It was measured with invented pictures, and the weak results are published too |
| You can ask it for a diagnosis, and it may try | It has no words for an illness, only for quality and four shapes |
| Many AI websites work on the computers of another company | A photo only goes to the same computer or a private network |

## What it does not do

- **It does not say if somebody is healthy or ill.** "No quality problem was found" is only about the photo.
- **It does not always notice that it does not know something.** 15 of 24 stars got the name of a shape, and these 15 also got a list of similar photos.
- **It can be wrong about the quality.** Its limits come from invented pictures. Smooth skin without a mark, for example, is reported as nearly empty.
- **Similar does not mean the same illness or the same patient.** It means a similar shape for this small model.
- **The covered photo is not anonymous.** The check does not look for faces or written names in it.

## Tech words, translated

| Word | In plain English |
|---|---|
| Out of distribution (OOD) | A picture that is unlike everything the model has learned. The right answer is "I do not know" |
| Heatmap (Grad-CAM) | Colors on a picture that show which places counted for the answer. They do not mark an illness |
| Embedding | A short fingerprint of a photo, here 128 small numbers, to find photos with a similar shape |
| Image tokens | The small pieces in which many AIs read a picture. The part that stands out needs 66 % fewer of them on average, estimated with invented pictures |

> **Want to see how this is built under the hood?** [Read the technical deep-dive (explained simply) →](../how-it-works/photo-check.md)

---

[← Back to main README](../../README.md#photo-check-prototype) · [All plain-English guides](README.md) · [Next guide: the same five tests, with and without a seatbelt →](ai-inspector.md)

# A Sealed Envelope for Every Question

<p align="center">
  <img src="../images/flows/ai-boundary-flow.gif" width="100%" alt="Animated flow: a doctor clicks a button, the application covers the name of the patient, seals the request and sends it to a separate helper program. The sealed answer is checked again before the doctor sees it. If the helper is stopped, the clinic keeps working." />
</p>

*The moving picture has some technical words. You can skip them, the text below explains everything step by step.*

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional, and the patient in this guide is invented.

## In one sentence

When a doctor asks for a check, the application covers the known personal details in the text, sends the rest to a separate helper in a sealed envelope, and checks the reply before anybody sees it.

## The everyday picture

Imagine an expert who sits in the next room. Before a note goes there, an assistant takes a black marker and covers the name of the patient. The note goes into an envelope with a wax seal.

The expert opens only envelopes with the right seal, and each one only once. The reply comes back with a seal too, and the assistant compares it with the question before the doctor reads it. If the expert is away, the clinic stays open as usual.

## What happens when you click the button?

1. **The click.** A doctor wants to prescribe a medicine called fampridine to Erika Mustermann, an invented patient, and asks for a check. Without a click, nothing about a patient is sent.
2. **Two locks.** The application looks at two switches. Both are off until the person who runs the server turns them on.
3. **The black marker.** "Erika Mustermann has epilepsy" becomes "[NAME] has epilepsy". The helper needs to know the illness, not the person.
4. **The seal.** The application adds a digital seal and the number of the clinic. This number comes from the account that is signed in, so nobody can ask in the name of another clinic.
5. **The helper.** It accepts a request for 60 seconds and only once. It looks for personal details again, checks the prescription with fixed rules and seals its reply.
6. **The second look.** The application works out the answer again. If one detail does not fit, the page says "Nothing was checked" and does not show a guess.

## Why not just ask a regular AI?

| A regular AI alone | How MatabeOnline handles it |
|---|---|
| You paste the text yourself, and the name of the patient is easily left in it | In texts about a patient, known personal details are covered before they are sent |
| Many AI websites work on the computers of another company | The helper can run on the clinic's own server and works without the internet |
| The same question can get different answers. Asked five times about Erika, a small AI (`gemma4:e2b`) said YES twice and UNSURE three times | By default, fixed rules answer: the same entries get the same result |
| You see whatever it writes | The reply is checked first. If something does not fit, you see no result |

## What it does not do

- **It does not make a text anonymous.** The application knows the name of the patient, but not the name of a cousin in the notes. Such a name can stay in the text.
- **It cannot clean photos and guideline files.** They are sent unchanged. That is why a photo only goes to the same computer or a private network.
- **The seal does not hide the content.** It proves who sent the letter and that nobody changed it. It is not a secret code.
- **A checked reply can still be medically wrong.** The second look finds replies that do not fit together. It does not find a mistake in a medical rule.

## Tech words, translated

| Word | In plain English |
|---|---|
| Sidecar | A separate helper program next to the main one. If it stops, the main program carries on |
| HMAC signature | The digital wax seal. It shows who sent a message and that nobody changed it on the way |
| Scrubbing | Covering known personal details in a text, like with a black marker |
| Fail-closed | If something is not right, show nothing instead of a guess |
| Offline | It works without the internet |

> **Want to see how this is built under the hood?** [Read the technical deep-dive (explained simply) →](../how-it-works/ai-service-boundary.md)

---

[← Back to main README](../../README.md#ai-service) · [All plain-English guides](README.md) · [Next guide: a second pair of eyes for a prescription →](medication-check.md)

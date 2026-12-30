# A Photo Check That Can Say "I Do Not Know This"

> **Research prototype, off by default, not a certified medical device.** The rules were not reviewed by a medical professional. All pictures on this page were drawn by a computer, and the shape model never saw a photo of a patient.

**In one sentence:** A photo is measured in a process of its own, a very small model that knows only four invented shapes looks at it last, and the page shows a name, a heatmap or similar photos only if the picture is close enough to what this model has seen before.

*About 7 minutes. New to the topic? Start with the [plain-English version](../plain-english/photo-check.md).*

## How the pieces connect

```mermaid
flowchart TB
    disk[("Private disk<br/>photo")]
    others[("photo_embeddings<br/>other photos")]
    subgraph before["Laravel, before the request"]
        direction LR
        controller["PhotoCheck<br/>Controller"] --> file["PhotoFile"] --> task["Tasks/<br/>PhotoCheck"]
    end
    subgraph service["AI service"]
        direction LR
        header["header.py<br/>size"] --> quality["quality.py<br/>roi.py"] --> network["network.py<br/>shape"] --> similar["similar.py"]
    end
    subgraph after["Laravel, after the answer"]
        direction LR
        report["PhotoReport"] --> page["Page"]
    end
    saved[("photo_embeddings<br/>numbers of this photo")]
    disk --> before
    others -- "same clinic only" --> before
    before -- "signed request" --> service
    service -- "signed answer" --> after
    after -- "only if known" --> saved
```

The first three boxes of the service run in a process of their own, a new one for each photo.

A photo cannot be scrubbed like a text. A face or a name on a label stays in it. So this check has one more rule: it sends a photo only to a private address, even when the connection is encrypted.

## What crosses the wire

This is the drawing `spot.jpg` with one round spot, from [`photo_answer_v1.json`](../../ai-service/contracts/photo_answer_v1.json), shortened with `...`:

```js
{
  "content_base64": "/9j/4AAQSkZJRg...", "sha256": "...",
  "candidates": [ { "id": 31, "embedding": "..." }, { "id": 32, "embedding": "..." }, ... ]
}
```

```json
{
  "disposition": "ADVISORY_ONLY", "problem": null, "reasons": [], "notes": [],
  "photo": { "type": "jpeg", "width": 800, "height": 600 },
  "measures": { "content": 0.0356, "blur": 0.0, "shadow": 91, "highlight": 192,
                "black": 0.0, "white": 0.0 },
  "region": { "method": "stands_out", "left": 429, "top": 350, "width": 191, "height": 159,
              "frame_tokens": 638, "region_tokens": 42, "saved_permille": 934 },
  "shape": { "model": "shapes-v1", "distance": 0.46, "name": "round_spot",
             "scores": { "plain": 0.0086, "round_spot": 0.9742,
                         "line": 0.0077, "ring": 0.0095 } },
  "previews": { "frame": "...", "region": "...", "heatmap": "..." },
  "embedding": "TCNCZS1hKX88...",
  "similar": [ { "id": 31, "permille": 800 } ]
}
```

| Field | Why it exists |
|---|---|
| `candidates` | The numbers of other photos of the **same** clinic. The service does not store any, so it can only compare with what is in the request. |
| `measures` | The raw values. Laravel applies the limits to them again and must reach the same decision. |
| `distance` | How far the picture is from everything the model has seen. Above 1 it counts as unknown. |
| `embedding` | 128 small numbers that describe the picture for this model. It is `null` when the picture is unknown. |
| `previews` | Small pictures for the page. They are not saved as files. |

The request has no name, no title and no number of the photo that is checked.

## Under the hood, step by step

**1. Read the size before the picture.** A small file can unpack to a huge picture and fill the memory. So `header.py` reads only the first facts of the file. More than 40 million pixels are refused before anything is decoded. A JPEG that ends too early is refused too, because the decoder would fill the rest with grey and not say so.

**2. Measure the quality with OpenCV.** Everything runs in a separate process that is stopped after 8 seconds. The photo is cut into small squares, and squares without any detail count as background. Otherwise a radiograph, which is mostly black, would always be "too dark".

| Question | Measured as | Limit | `spot.jpg` |
|---|---|---|---|
| Is it large enough? | Shorter side in pixels | at least 200 | 600 |
| Does it show something? | Share of squares with detail | at least 0.005 | 0.0356 |
| Is it sharp? | Width of an edge in pixels | at most 2.5 | 0.0 |
| Is it too dark? | Brightness below which 95 % of the content is | at least 70 | 192 |
| Is it too bright? | Brightness below which 5 % of the content is | at most 195 | 91 |
| Is there contrast? | Difference of these two | at least 25 | 101 |

Why the width of an edge? A sharp edge changes from dark to light within one pixel. In a blurry photo the same change needs many pixels. This width means the same in every photo, while a simple "sharpness score" also depends on what the photo shows.

One failed question is enough for `RETAKE_OR_MANUAL_REVIEW`. The model is not asked then.

**3. Find the interesting part.** `roi.py` looks at the four borders and works out what the background looks like, also when it gets slowly darker to one side. What differs clearly from it is the region. Here it is 191 × 159 pixels. If the background is too restless, it does not guess and takes the whole photo.

**4. Estimate what a smaller picture would save.** Many image models cut a picture into squares of 28 × 28 pixels, called tokens, and work on each one. The whole photo needs 29 × 22 = 638 of them, the region 7 × 6 = 42. That is 93 % less. The average of our invented pictures is 66 %. This is only an estimate: no such model is asked, and the photo is not sent anywhere else.

**5. Ask the shape model.** It is a small convolutional network with 46,220 numbers. Its input is the region with a small margin, at 128 × 128 pixels, and its last layer has 128 maps with 16 × 16 places. Each map reacts to something, for example to a curved edge. The mean of each map gives 128 numbers, and from these come four scores: `plain`, `round_spot`, `line` and `ring`. None of them is the name of a disease.

It was trained with PyTorch on 9,600 drawings. But PyTorch needs about 600 MB on the disk and starts slowly, and here a new process starts for every photo. So the service calculates the same layers with NumPy, and PyTorch is installed only for training and tests. The price is our own code for each layer. A test sends the same pictures through both versions, and the results may differ by less than 0.0001.

**6. Show where the model looked.** This is called Grad-CAM. Normally, a program calculates backwards through the network to find out how much each place changes the score. Here this is not necessary. Behind the last maps there is only a mean, a normalization and a sum, so the influence of a map is the same at every place and can be written down directly:

```text
influence of map k  =  head[shape, k] · scale[k] / sqrt(variance[k] + 0.00001) / 256
heat at a place     =  max(0, sum over k of  influence[k] · map[k, place])
```

256 is the number of places, 16 × 16. The test compares this heatmap with the one from the real gradients of PyTorch.

**7. Ask if the model may answer at all.** A classifier always chooses one of its names, also for a photo of a cat. The scores do not help, because they always add up to 1. So the service measures the **distance** between the 128 numbers and the typical numbers of the four shapes. Directions in which the drawings themselves differ a lot count less (this is the Mahalanobis distance). The result is divided by a limit that 98 % of new drawings keep.

- `spot.jpg` has 0.46. It is below 1, so the page shows name, heatmap and similar photos.
- `film.jpg` has 2.498. The result is `NOT_LIKE_TRAINING_IMAGES`, and all of that stays empty. This is expected for most real photos, but none was tested.

**8. Find similar photos.** The 128 numbers are packed into one byte each, from -127 to 127. Two photos are compared by the angle between their numbers, in whole thousandths:

```text
similarity = floor(1000 · (a·b) / sqrt((a·a) · (b·b)))
           = floor(1000 · 303400 / sqrt(537118 · 267552))  =  800
```

Photo 31, another round spot, gets 800 and is shown. The rings and the line get 292, 252 and 44. The limit is 500.

This is only the search half of what is often called visual RAG: it finds pictures, but no model writes a text about them. Laravel stores the numbers in the table `photo_embeddings`, sends only those of the own clinic and at most the newest 2,000. The service forgets them after the answer.

**9. Calculate it again in Laravel.** `PhotoReport` repeats the decision, the numbers of tokens and the whole list of similar photos, and it checks that the region lies inside this photo. For the list, whole numbers are used up to the last step, so that PHP and Python get exactly the same result. If something does not fit, the page says that nothing was checked.

## What could go wrong and what catches it

| Failure mode | How the code handles it | Honest gap or limit |
|---|---|---|
| A tiny file unpacks to a huge picture | The size is read first, at most 40 million pixels | Larger real photos are refused too |
| The decoder crashes or hangs | Own process, stopped after 8 seconds, two photos at once | A third photo at the same time is not checked, the person has to try again |
| The photo is blurry or too dark | Retake or look at it yourself, no name | The limits come from invented pictures. No doctor compared them with real photos |
| The model does not know the picture | Distance above 1: no name, no heatmap, no similar photos | **15 of 24 stars got the name of a shape**, and they also got similar photos. The model never saw a star |
| Photos of another clinic | They are never in the request, and Laravel accepts only ids that it sent | None known for this step |
| The model is trained again | A new version, so old numbers are not compared with new ones | Old photos have to be checked again |
| Somebody reads a diagnosis into it | The names are shapes, and the page says that similar does not mean the same disease | A person can still misunderstand it |

## Where this lives in the code

| Layer | File | Role |
|---|---|---|
| Laravel | [`PhotoCheckController.php`](../../AppEHR/src/Http/Controller/PhotoCheckController.php) | Button, clinic check, result page |
| Laravel | [`PhotoCheck.php`](../../app/Services/AI/Tasks/PhotoCheck.php), [`PhotoFile.php`](../../app/Services/AI/Privacy/PhotoFile.php) | Private address, what is sent |
| Laravel | [`PhotoReport.php`](../../app/Services/AI/Results/PhotoReport.php), [`PhotoEmbedding.php`](../../app/Models/PhotoEmbedding.php), [migration](../../database/migrations/2026_12_27_000003_create_photo_embeddings_table.php) | Calculates again, stores 128 numbers |
| Python | [`header.py`](../../ai-service/src/matabe_ai/vision/header.py), [`process.py`](../../ai-service/src/matabe_ai/vision/process.py) | Size first, own process |
| Python | [`quality.py`](../../ai-service/src/matabe_ai/vision/quality.py), [`policy.py`](../../ai-service/src/matabe_ai/vision/policy.py), [`roi.py`](../../ai-service/src/matabe_ai/vision/roi.py) | Measures, limits, region and tokens |
| Python | [`network.py`](../../ai-service/src/matabe_ai/vision/network.py), [`similar.py`](../../ai-service/src/matabe_ai/vision/similar.py) | Shape, heatmap, distance, similarity |
| Training | [`model.py`](../../ai-service/src/matabe_ai/vision/training/model.py), [`train.py`](../../ai-service/src/matabe_ai/vision/training/train.py), [`MODEL_CARD.md`](../../ai-service/src/matabe_ai/vision/training/MODEL_CARD.md) | The PyTorch version and its limits |
| Tests | [`PhotoCheckTest.php`](../../tests/Feature/PhotoCheckTest.php), [`SimilarPhotosTest.php`](../../tests/Feature/SimilarPhotosTest.php), [`test_network.py`](../../ai-service/tests/test_network.py), [`test_vision_gate.py`](../../ai-service/tests/test_vision_gate.py) | Pages, NumPy against PyTorch, limits |
| Measured | [Benchmarks](../benchmarks/README.md) | Also the 15 stars |
| Reasons | [0005](../adr/0005-laravel-works-every-answer-out-again.md), [0007](../adr/0007-numpy-in-the-service-pytorch-only-for-training.md) | Why Laravel checks again, why NumPy |

---

[← Plain-English version](../plain-english/photo-check.md) · [All deep-dives](README.md) · [Next deep-dive: AI Inspector →](ai-inspector.md) · [Main README](../../README.md#photo-check-prototype)

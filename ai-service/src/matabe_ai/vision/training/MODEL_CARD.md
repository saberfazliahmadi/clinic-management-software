# Model card: `shapes-v1`

A very small image model that tells four **invented shapes** apart: `plain` (no single shape), `round_spot`, `line` and `ring`. It exists to show how such a model can be built into the photo check safely. **It has no clinical value.**

## What it must not be used for

- It says nothing about a disease, a finding or a body part, and the names of the shapes are no names of findings.
- It was never tested with a photo of a patient, a radiograph or a scan. Its accuracy with them is unknown and nobody should guess it.
- It is not a medical device, and no decision about a patient can rest on it.

## Data

- **Only drawings of a random number generator** (`training/shapes.py`): one shape or none, on a calm background with noise, uneven light and random colors. No photo, no data of a clinic and no public collection of pictures was used.
- 9,600 drawings for the training, 2,400 others for the limit of the distance, and others again for the measurement. Every use has its own seeds.
- Before the training, every drawing goes through the same region finder as a real photo. The model gets this part with a margin of 20 %, as a square of 128 x 128 pixels.

## Model

- A small MobileNet with squeeze-and-excitation, the mean of each map, a normalization (BNNeck) and one linear layer: 46,220 numbers to learn. PyTorch trains it (`training/model.py`).
- The service calculates it with NumPy only (`vision/network.py`) and never loads PyTorch. The tests compare both: the last maps, the numbers behind the normalization, the scores and the heatmap differ by less than 0.0001.
- **Heatmap:** Grad-CAM. Because only a mean, a normalization and a linear layer follow the last maps, the gradients can be written down directly. The tests compare them with the gradients of PyTorch. A heatmap shows which places counted for the name of the shape. It does not show a finding.

## Pictures that are not like the drawings

The model always has a best shape, also for a page of text. So it first measures how far a picture is from the drawings of the training (Mahalanobis distance behind the normalization, divided by the limit). The limit is the distance that 98 % of new drawings with a good quality keep. Beyond it the answer is `NOT_LIKE_TRAINING_IMAGES`, without a name, scores or a heatmap. **This is the expected answer for most real photos**, but none was tested.

The distance is no proof, and strange pictures get through. The measurement below shows it: 15 of 24 stars got the name of one of the four shapes. A real photo with one dark mark on even skin can get a name in the same way. That is why the page always says that the name of a shape has nothing to do with a disease.

## Similar photos

The 128 numbers in front of the last layer also serve to find similar photos of the same clinic (`vision/similar.py`). They were trained only to tell the four shapes apart, so similar means: a similar shape for this model. It does not mean the same finding, disease or patient. The least similarity of 50 % was chosen with 240 other drawings, where two different shapes never came above 45 %. Numbers of different versions of the model cannot be compared, so **new weights always need a new `VERSION`** (a test checks it).

The way to measure the distance and its limit were chosen with five kinds of strange pictures (bars like on a radiograph, a page, stripes, a checkerboard and many spots). Four other kinds were only used to measure, after everything was fixed: a fan, clouds, a table and a star.

## Measured with invented pictures

`uv run python -m matabe_ai.evaluation.vision --check`, with drawings that were not in the training:

| Measured with invented pictures | Result | Limit in CI |
|---|---|---|
| Good pictures without a quality problem | 100 % of 72 | at least 98 % |
| Pictures made blurry, dark, bright or flat that are found | 100 % of 96 | at least 98 % |
| Overlap of the found region with the drawn one | 0.79 | at least 0.77 |
| Saved image tokens (estimate) | 66 % | at least 64 % |
| Right name, if a drawing gets one | 100 % of 71 | at least 97 % |
| New drawings that are taken for strange pictures | 1 of 72 | at most 6 % |
| Strange pictures that get a name, of kinds that were used to choose the limit | 1 of 120 | at most 3 % |
| **Strange pictures that get a name, of kinds that were only used to measure** | **15 of 96, all of them stars** | at most 18 % |
| **The same strange pictures that also get similar photos** | **15 of 96, the same stars** | at most 18 % |
| First similar photo shows the same shape (Precision@1) | 100 % of 77 | at least 97 % |
| First five similar photos show the same shape (Precision@5, an empty place counts as wrong) | 99.5 % | at least 95 % |
| Similar photos that show the same shape | 100 % | at least 97 % |

Only 12 of the 24 drawings of `plain` had a good quality, because an even picture is reported as nearly empty before the model is asked. So the name `plain` appears seldom.

## Training again

```
uv sync --group train
uv run --no-sync python -m matabe_ai.vision.training.train
```

It took 33 and 36 minutes on a computer with 8 threads and without a graphics card, and it writes `vision/weights_v1.npz`. The second time gave exactly the same file. Another computer can give slightly different numbers, so the saved file is the one that counts. After a new training, run the measurement above, draw the answers of the contract again and correct this page.

SHA-256 of the weights: `ca780668e46dcf27a3f3be816f8a8ec61c035fca5f414586ea1438bf1bded81f`

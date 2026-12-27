# 0007: NumPy in the service, PyTorch only for training, and "I do not know this picture"

Status: accepted, December 2026

## Problem

The shape model of the photo check has 46,220 numbers. PyTorch for the processor needs about 600 MB, starts slowly and brings many packages that need updates. And a classifier gives every picture one of its names, also a picture that it has never seen.

## Decision

- PyTorch trains the model and is only in the dependency group `train`. The service calculates the finished model with NumPy (`vision/network.py`), including the heatmap. A test compares both, and another one fails if the service imports PyTorch.
- The weights are a small file in the repository, with their SHA-256 in the [model card](../../ai-service/src/matabe_ai/vision/training/MODEL_CARD.md).
- The quality of a photo is checked first. A bad photo never reaches the model.
- Then the distance to the drawings of the training is measured. Above a limit the result is `NOT_LIKE_TRAINING_IMAGES`: no name, no scores, no heatmap and no similar photos.
- The names are four invented shapes, never a disease. The model never saw a real photo.

## What it costs

- The calculation exists twice, and a new kind of layer has to be written by hand.
- The limit is not reliable: 15 of 24 stars get the name of a shape and also similar photos, although the model never saw a star. This number stays visible in the [benchmarks](../benchmarks/README.md).
- For most real photos the expected answer is that the model does not know them. None was tested.

## Where

`ai-service/src/matabe_ai/vision/`, `app/Services/AI/Results/PhotoReport.php`.

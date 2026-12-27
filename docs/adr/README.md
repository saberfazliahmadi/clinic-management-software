# Design decisions

Why the AI part of this application is built as it is. Each file has the problem, the decision, what it costs and where to find it in the code.

| No. | Decision |
|---|---|
| [0001](0001-separate-service-that-is-off-by-default.md) | The AI service is a separate process and off by default |
| [0002](0002-signed-requests-in-the-private-network.md) | Requests and answers are signed, also inside the private network |
| [0003](0003-personal-data-is-removed-on-both-sides.md) | Personal data is removed on both sides |
| [0004](0004-rules-decide-and-a-model-can-only-be-stricter.md) | Fixed rules decide, and a language model can only make the decision stricter |
| [0005](0005-laravel-works-every-answer-out-again.md) | Laravel works every answer out again before it shows it |
| [0006](0006-offline-first-with-gates-in-ci.md) | Offline first, with measured limits in CI |
| [0007](0007-numpy-in-the-service-pytorch-only-for-training.md) | NumPy in the service, PyTorch only for training, and "I do not know this picture" |

All of it is an engineering and research prototype. The rules were not reviewed by a medical professional, and the application is not a certified medical device (no CE or MDR certification). A decision here says how the software works, not that a result is medically correct.

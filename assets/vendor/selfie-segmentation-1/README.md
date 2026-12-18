# MediaPipe Selfie Segmentation

The ID portrait tool runs the general-purpose MediaPipe selfie segmentation
model (TensorFlow.js, version 1, Apache 2.0) in the browser using the existing
TensorFlow.js runtime. The school serves the model files locally. Only the
finished ID copy is sent back to the school when saving.

[Upstream model](https://tfhub.dev/mediapipe/tfjs-model/selfie_segmentation/general/1)
from Google MediaPipe. The original model (RGB 256 × 256, inputs in [0,1])
and its single weights shard are unmodified. See LICENSE.

SHA-256 checksums

    5e565b8b98f68cbab0a2647dee1141a9f6d6c2216800888bda1ff84e8e29bcc6  model.json
    a20335f8a7fc4aa51d4911252611344c4c240dfd10a3ea2a99e1285e27b338cb  group1-shard1of1.bin

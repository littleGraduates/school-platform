# MediaPipe portrait clothing mask

The ID card editor runs this model locally to separate clothing from hair and skin.
No photo or segmentation data is sent to a remote model API.

* Google MediaPipe [SelfieMulticlass 256x256, float32 v1](https://storage.googleapis.com/mediapipe-models/image_segmenter/selfie_multiclass_256x256/float32/1/selfie_multiclass_256x256.tflite), saved as portrait.tflite.
* [@mediapipe/tasks-vision 0.10.21](https://www.npmjs.com/package/@mediapipe/tasks-vision/v/0.10.21), vision_bundle.mjs served as vision.js and the portable CPU WebAssembly loader and binary.
* Apache License 2.0. The files are unmodified.

SHA-256 checksums

    40f4123dfcd75cfa58add046919cc6f52fde66f009ff582997c09ba54c6ba27c  vision.js
    927def7b465c51b86e4b3060f93646aca4e27121f4b8fc0483786e407ea9cf1f  vision_wasm_nosimd_internal.js
    3821ea9b1f7fb8c549ef2a064ef5c85750bf375c545a49fd6eea0df44a95f1f4  vision_wasm_nosimd_internal.wasm
    c6748b1253a99067ef71f7e26ca71096cd449baefa8f101900ea23016507e0e0  portrait.tflite

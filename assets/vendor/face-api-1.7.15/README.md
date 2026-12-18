# Tiny Face Detector

The browser module and the Tiny Face Detector weights and manifest come from
[@vladmandic/face-api 1.7.15](https://www.npmjs.com/package/@vladmandic/face-api/v/1.7.15)
under the adjacent MIT license. The browser build includes TensorFlow.js,
licensed under Apache 2.0. Upstream files are `dist/face-api.esm.js`,
`model/tiny_face_detector_model.bin` and
`model/tiny_face_detector_model-weights_manifest.json`. The JS omits the
unbundled source map reference and encodes two line-ending spaces inside
diagnostic strings as `\x20`. The original face-api.js license is included
in `face-api.js-LICENSE`.

The ID card page loads this code and model from the school site only on
request. It uses bounding boxes for portrait framing and local exposure
correction. It does not match identities, infer demographics or transmit
photos to a provider. No recognition or attribute model is installed.

npm tarball integrity
`sha512-WDMmK3CfNLo8jylWqMoQgf4nIst3M0fzx1dnac96wv/dvMTN4DxC/Pq1DGtduDk1lktCamQ3MIDXFnvrdHTXDw==`

Head-and-shoulders framing uses the same verified package's
`model/face_landmark_68_tiny_model.bin` and matching weights manifest.
Jaw points set the crop for both roles and keep the optional student polo
below the face. They are discarded after drawing.

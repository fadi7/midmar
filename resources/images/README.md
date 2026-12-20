# Deployment-provided images

Official assets (signature, stamp, letterhead) are **not** shipped in this
repository. A deployment may place its own files at:

- `resources/images/signature.png`
- `resources/images/stamp.png`
- `resources/images/letterhead.png`

These paths are git-ignored so official assets are never committed. When a
file is absent, the corresponding image is simply skipped in generated PDFs.
Generic placeholders for layout work live in `placeholders/`.

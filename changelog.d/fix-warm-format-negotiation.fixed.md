- **AVIF and WebP reach visitors after the first request.** The manual
  contains rules for Apache and nginx that deliver the `.avif` or `.webp`
  file next to a variant when the client accepts it, with `Vary: Accept`
  ([web server rules](https://docs.typo3.org/p/netresearch/nr-image-optimize/main/en-us/Configuration/Index.html#configuration-negotiation-rules)).
  Without these rules the web server delivers the original format
  ([#176](https://github.com/lufox-digital/t3x-nr-image-optimize/issues/176)).
- A client that does not accept AVIF or WebP no longer gets one of them on
  the first request of a variant.
- An image file without data counts as a failed generation: it is not kept,
  and the failure is logged.

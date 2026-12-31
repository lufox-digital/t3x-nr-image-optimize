- **The processor answers in the format of the URL**, not with the AVIF or
  WebP sidecar, and sends `Vary: Accept`. Shared caches keep its answers
  for one hour (`s-maxage=3600`), browsers for a year as before.

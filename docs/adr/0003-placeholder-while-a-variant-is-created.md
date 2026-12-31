<!-- SPDX-License-Identifier: GPL-3.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->
# ADR-0003: A Placeholder With Status 503 While a Variant Is Created

**Status:** Accepted
**Date:** 2026-12-31

---

## Context

The first request for a variant creates it under a lock. Other requests for the same variant wait.
`FileLockStrategy`, the default of TYPO3, blocks in `acquire()` until the lock is free, so the waiting time had no
limit.

With a limit, a request needs an answer when the limit is reached. The browser does not repeat a request for an
`<img>` by itself, so that answer stays on the page until the page is loaded again.

## Decision

- The lock is requested with `LOCK_CAPABILITY_NOBLOCK`, every 50 ms, up to `pendingVariantWaitTime` (default 1 s,
  at most 30 s). Then the processor looks for the finished file once more.
- `pendingVariantFallback` selects the answer: `transparent` (default), `color`, `original` or `none`.
- The placeholder is a PNG with the size that the finished variant will have. Its palette has one entry.
- The placeholder has the status **503** with `Retry-After`. The original is a **302** redirect.
- All of these answers carry `Cache-Control: private, no-store` and no validators.
- The checks of the URL, the path, the storage and the signature come before the lock, and a missing original is
  answered with 404. A fallback never replaces one of these answers.
- The lock strategy that the installation prefers stays in use, also when it does not support `NOBLOCK`. A request then
  waits until the lock is free. Another strategy might not be shared by all servers of the installation, and two
  servers would create the same variant at the same time.
- If no lock can be created, the fallback is served and the error is logged. Without a lock, every request would do
  the same work at the same time.

## Reasons for the status 503

- **Browsers display it.** The HTML standard lets a server send an image with an error status
  ([images](https://html.spec.whatwg.org/multipage/images.html)). Measured with `<img>`, `<picture>` with AVIF and
  WebP sources, `loading="lazy"` and a CSS background in Chromium 161, Firefox 162 and WebKit 27.2: the PNG is
  displayed in its size, the `load` event fires, and the text below it does not move.
- **Shared caches do not take it for the image.** The URL is the one of the finished variant. A cache that stores by
  status would deliver the placeholder in its place. Fastly stores the statuses 200 and 302 by default, but not 503
  ([cache freshness](https://www.fastly.com/documentation/guides/concepts/cache/cache-freshness/)).
- **Search engines do not index it.** Google may index the content of a 2xx answer and ignores the content of a 5xx
  answer ([status codes](https://developers.google.com/crawling/docs/troubleshooting/http-status-codes)).
- **It is true.** Scripts, monitoring and the developer tools of a browser can tell the placeholder from the variant.

## Reasons for the PNG and the header

- **PNG instead of SVG.** Firefox 162 does not display an SVG with the status 503 or 404. It does display PNG and GIF.
- **One bit per pixel, written directly.** An image library needs several bytes of memory per pixel, 256 MB for the
  largest variant. The PNG for 8192 x 8192 pixels takes 16 MB, 22 ms and 8 KB, the one for 300 x 200 pixels has 115 bytes.
- **`private` next to `no-store`.** Fastly names `private` as the directive that keeps an answer out of its cache. It
  matters for the redirect, whose status 302 it stores by default.

## Trade-offs

- Google's crawlers slow down when they get many 5xx answers. Only requests that arrive while a variant is being
  created get one.
- Amazon CloudFront ignores `no-store` for a 503 answer and keeps it for the error caching minimum TTL, 10 seconds
  by default ([error caching](https://docs.aws.amazon.com/AmazonCloudFront/latest/DeveloperGuide/custom-error-pages-expiration.html)).
- A proxy that replaces error answers by its own page removes the placeholder. The page then shows the alternative
  text, as with `none`.
- The size is predicted from the header of the original. PHP reads the EXIF orientation of JPEG and TIFF only. An
  original whose orientation is stored in another way (WebP, PNG, AVIF, XMP) can get a placeholder with swapped sides
  when the URL does not state both sides of a crop.
- When the URL states no side, the variant keeps the size of the original. The placeholder is then at most 8192 pixels
  long, with the same proportions.
- Firefox 162 does not request a CSS background again when the page is reloaded in the same tab, whatever the status
  and `Cache-Control` of the answer are. A new tab gets the finished variant. Images in `<img>` and `<picture>` are
  requested again.

## Alternatives

- **Status 200.** Displayed in the same way, but the reasons above speak against it.
- **Stream the original through PHP.** The PHP process stays occupied during the download. With the redirect, the
  web server delivers the file.

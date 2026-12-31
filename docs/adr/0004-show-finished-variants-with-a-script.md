<!-- SPDX-License-Identifier: GPL-3.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->
# ADR-0004: A Script Shows Finished Variants, Opt-In

**Status:** Accepted
**Date:** 2026-12-31

---

## Context

A request that arrives while its variant is being created gets a placeholder after a short wait
([ADR-0003](0003-placeholder-while-a-variant-is-created.md)). The browser does not request it again by itself, so the
placeholder stays until the page is loaded again.

## Decision

- `Resources/Public/JavaScript/ShowFinishedVariants.js` asks for the variants whose placeholder is displayed and shows
  them when they are finished. `SourceSetViewHelper` adds it to pages on which it renders a variant.
- The setting `pendingVariantReload` switches it on. It is off by default: an update must not add JavaScript to a
  website, and a Content Security Policy may have to permit `connect-src 'self'` first.
- A question is a `HEAD` request with `Prefer: wait=0` (RFC 7240). The processor then makes one attempt for the lock and
  answers at once if another request holds it and the lock strategy supports `NOBLOCK`. If the lock is free, the
  question creates the variant. The header is used and not the method, because caches such as Varnish turn `HEAD` into
  `GET`.
- One page sends one question at a time. Two answers without a finished variant end a round. The first question of a
  round goes to the variant that waits for the longest time, the one after an unfinished variant to a new one. The
  pause comes from `Retry-After` (2 seconds before the first one) and doubles while nothing is finished. After five such
  rounds in sequence, or after a question without an answer in 30 seconds, the script stops for this page, also for
  images that are loaded later. So a page without any finished variant sends 10 questions at most, in about 30 seconds,
  whatever the number of its images is.

## Reasons

- **No additional service.** The variants could also be created in the background with Symfony Messenger. That needs a
  worker process on every installation, and a page from the page cache would start no job.
- **No request on a finished page.** Chromium and Firefox give a script the status of an image, 503 for a placeholder.
  WebKit 27.2 does not. There the script draws the image on 8 x 8 pixels and checks whether it has one color.
- **A fragment instead of a new address.** Firefox and WebKit take the same address from the memory of the page and send
  no request. With `#1` all three browsers send one, and the server and the caches see the known address.

## Trade-offs

- The browser cache cannot be asked for finished variants: they are stored with `Vary: Accept`, and the request of a
  script has another `Accept` header than the one of an image.
- CSS backgrounds and images of another host are not covered.
- A finished image with one color only looks like a placeholder where the browser gives no status, such as WebKit. It
  causes one question and is shown again.
- With the fallback `original` the page shows the original, and the script has nothing to do. The exceptions are TIFF
  files, for which the fallback is the transparent image.

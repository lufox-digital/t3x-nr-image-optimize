<!-- SPDX-License-Identifier: GPL-3.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->
# ADR-0002: The Web Server Negotiates the Image Format, the Processor Answers in the Format of the URL

**Status:** Accepted
**Date:** 2026-12-31
**Amends:** [ADR-0001](0001-format-negotiation-via-query-params.md)

---

## Context

The processor runs for the first request of a variant only. From then on the web server delivers the file
that the URL names, so the AVIF and WebP sidecars next to it reach nobody
([#176](https://github.com/lufox-digital/t3x-nr-image-optimize/issues/176)). The first request had the
opposite problem: the processor preferred AVIF, then WebP, for every client, also for one that cannot show
these formats, and allowed shared caches to keep that answer for a year.

## Decision

1. The web server chooses between `<variant>.avif`, `<variant>.webp` and `<variant>` by the `Accept` header
   and sends `Vary: Accept`. The rules for Apache and nginx are in `Documentation/Configuration/`
   (`_negotiation-apache.conf`, `_negotiation-nginx.conf`).
2. `Processor` always answers in the format of the URL. It does not inspect `Accept`.
3. `Processor` sends `Vary: Accept` and limits shared caches to one hour (`s-maxage=3600`).
4. `skipWebP` / `skipAvif` control which sidecars are generated, as in ADR-0001.

## Reasons

- **One place decides.** ADR-0001 rejects a second mechanism that can disagree with the first. Nearly all
  requests never reach PHP, so the web server has to decide; a second `Accept` parser in the processor
  would have to match the rules of every server.
- **The format of the URL is always safe.** The page asked for it, and it is correct without web server rules.
- **The first answer must not outlive its purpose.** A cache in front of the web server sees the first answer
  of every variant. With a lifetime of a year it would keep the original format and never ask for the sidecar.

## Trade-offs

- The first visitor of a variant gets the larger original format.
- Without the web server rules nobody gets AVIF or WebP. The manual says so, and `generateWebp` /
  `generateAvif` switch the unused encoding off.
- A shared cache that ignores `Vary: Accept` must not be combined with the rules; the manual warns about it.
- nginx cannot check the size of a file, so the processor removes a sidecar that the encoder left empty.

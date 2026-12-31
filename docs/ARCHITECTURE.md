<!-- SPDX-License-Identifier: GPL-3.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->
# Architecture

Agent-facing component map for `netresearch/nr-image-optimize`. Verified against the tree on 2026-08-19; when this file and the code disagree, the code wins — fix this file in the same PR.

## System overview

The extension serves processed image variants (WebP/AVIF fallbacks, responsive `srcset`) without pre-generating them: a PSR-15 middleware intercepts `/processed/*` URLs in the TYPO3 frontend stack (registered `before: typo3/cms-frontend/site` in `Configuration/RequestMiddlewares.php`) and delegates to a processor that validates the source path against symlink-aware allowed roots, encodes the variant on first request via Intervention Image (Imagick or GD), caches it on disk, and streams it with HTTP caching headers.

## Components

| Component | Path | Role |
|-----------|------|------|
| Processor | `Classes/Processor.php` | Main dispatcher: parses `/processed/...` URL, allowed-roots and non-public-storage check, signature check before creating a variant, lock, encode, stream, event dispatch |
| ProcessorInterface | `Classes/ProcessorInterface.php` | DI contract; `Services.yaml` aliases it to `Processor` |
| ProcessingMiddleware | `Classes/Middleware/ProcessingMiddleware.php` | PSR-15 entry point; matches `/processed/*`, delegates to `ProcessorInterface` |
| ImageManagerFactory | `Classes/Service/ImageManagerFactory.php` | Builds Intervention `ImageManager` (Imagick if available, else GD); wired as factory in `Services.yaml` |
| ImageManagerAdapter | `Classes/Service/ImageManagerAdapter.php` | Wraps `ImageManager`; checks the image type from the header bytes, then `SplFileInfo`-based decode (non-ASCII-path safe); implements `ImageReaderInterface` |
| VariantUrlSigner | `Classes/Service/VariantUrlSigner.php` | Signs and verifies variant URL paths (HMAC with the TYPO3 encryption key); used by `SourceSetViewHelper` and `Processor` |
| PendingVariantResponder, PendingVariantFallback | `Classes/Service/PendingVariantResponder.php`, `Classes/Service/PendingVariantFallback.php` | Settings and answers for a request that does not get the lock in time: placeholder PNG, redirect to the original, or no image; created by `Processor` |
| ImageReaderInterface | `Classes/Service/ImageReaderInterface.php` | DI contract; `Services.yaml` aliases it to `ImageManagerAdapter` |
| ImageOptimizer | `Classes/Service/ImageOptimizer.php` | Invokes external binaries (optipng/gifsicle/jpegoptim) via `proc_open` argument arrays |
| SystemRequirementsService | `Classes/Service/SystemRequirementsService.php` | Backend health check: binaries, PHP extensions, library versions |
| OptimizeOnUploadListener | `Classes/EventListener/OptimizeOnUploadListener.php` | Listens to FAL `AfterFileAddedEvent` / `AfterFileReplacedEvent`; re-entrancy-guarded |
| Events | `Classes/Event/ImageProcessedEvent.php`, `Classes/Event/VariantServedEvent.php` | Immutable PSR-14 DTOs, dispatched with guarded `try/catch` |
| Commands | `Classes/Command/` | `AnalyzeImagesCommand`, `OptimizeImagesCommand` on shared `AbstractImageCommand` |
| MaintenanceController | `Classes/Controller/MaintenanceController.php` | Extbase backend module (`Configuration/Backend/Modules.php`) |
| SourceSetViewHelper | `Classes/ViewHelpers/SourceSetViewHelper.php` | Fluid `srcset`/`sizes` markup generator with static `getimagesize()` cache; adds `ShowFinishedVariants.js` to the page when `pendingVariantReload` is on |
| ShowFinishedVariants | `Resources/Public/JavaScript/ShowFinishedVariants.js` | Frontend script: asks for variants whose placeholder is displayed (`HEAD`, `Prefer: wait=0`) and shows them when they are finished |

## Dependency rules

Enforced by phpat (`Tests/Architecture/ArchitectureTest.php`, runs inside PHPStan via `composer ci:test:php:phpstan`):

1. `Service\*` must not depend on `Controller\*` (layer violation).
2. `Event\*` must not depend on `Service\*` or `Controller\*` (events are pure DTOs).
3. `Middleware\*` must not depend on `Controller\*`.
4. `ViewHelpers\*` must not depend on `Controller\*`.
5. `Processor` must implement `ProcessorInterface` (keeps the DI alias valid).
6. `ImageManagerAdapter` must implement `ImageReaderInterface` (keeps the DI alias valid).

## Data flow

- **Serving**: HTTP `/processed/*` request → `ProcessingMiddleware` → `ProcessorInterface` (→ `Processor`) → allowed-roots + traversal check → non-public-storage check → cached variant hit, or (signed URL only) encode via `ImageReaderInterface` (→ `ImageManagerAdapter` → Intervention `ImageManager` from `ImageManagerFactory`) under a lock (not acquired in time: `PendingVariantResponder`) and write each file under a temporary name before its final one → stream response in the format of the URL with `Cache-Control: immutable`/`Vary: Accept`/`ETag`/`Last-Modified` → dispatch `ImageProcessedEvent`/`VariantServedEvent` (guarded).
- **Upload**: FAL `AfterFileAddedEvent`/`AfterFileReplacedEvent` → `OptimizeOnUploadListener` → `ImageOptimizer` (external binaries; missing binaries degrade gracefully).
- **CLI**: `AnalyzeImagesCommand`/`OptimizeImagesCommand` iterate FAL storages via `AbstractImageCommand` helpers.
- **Backend**: `MaintenanceController` renders module views from `Resources/Private/Templates/Maintenance/` and reads `SystemRequirementsService`.

## Key decisions

- Sidecar generation is controlled by query parameters, never by `Accept` in the processor: `docs/adr/0001-format-negotiation-via-query-params.md`.
- The web server negotiates AVIF/WebP by `Accept`; the processor answers in the format of the URL: `docs/adr/0002-format-negotiation-in-the-web-server.md`.
- Placeholder with status 503 while a variant is created: `docs/adr/0003-placeholder-while-a-variant-is-created.md`.
- A script of the extension replaces placeholders by finished variants, opt-in: `docs/adr/0004-show-finished-variants-with-a-script.md`.
- PHPStan level 10 with an empty baseline; path-scoped ergebnis-rule suppressions are documented inline in `Build/phpstan.neon`.
- Non-ASCII source paths are decoded via `SplFileInfo` to bypass Intervention v4's binary-content heuristic — see `CHANGELOG.md` 2.4.2.

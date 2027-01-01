Welcome! This repository contains the TYPO3 extension **`nr_image_optimize`**, which provides on-demand image optimization and responsive image helpers. Use this guide whenever you make changes so your contributions stay aligned with the project.

## Project Overview
- **Purpose**: Serve processed variants of images (including WebP/AVIF fallbacks) and generate responsive `<img>` tags via Fluid ViewHelpers.
- **Runtime**: TYPO3 12 (12.0–12.4.x) with PHP 8.2–8.4 and the Intervention Image library (Imagick driver). This is the TYPO3_12 maintenance branch; TYPO3 13.4 / 14 support lives on `main`.
- **Key Entry Points**:
    - `Classes/Processor.php`: parses `/processed/...` requests, applies resizing/cropping, encodes variants, and streams the response.
    - `Classes/Middleware/ProcessingMiddleware.php`: TYPO3 PSR-15 middleware that delegates matching requests to the processor.
    - `Classes/ViewHelpers/SourceSetViewHelper.php`: Fluid ViewHelper that builds `srcset`/`sizes` attributes and can enable responsive width variants.
    - Configuration is mainly handled via `Configuration/Services.yaml` and `Configuration/RequestMiddlewares.php`.

## Code Style & Conventions
- Follow **PSR-12** plus the rules defined in `Build/.php-cs-fixer.dist.php`.
- Files use strict types, project header docblocks, and Symfony-style imports (global namespace imports are allowed).
- Prefer dependency injection (TYPO3 service container) over static `GeneralUtility::makeInstance` when possible. Middleware & ViewHelpers are registered as services.
- Keep functions/methods short and focused. Document non-trivial behavior with docblocks or inline comments.
- When touching Fluid templates or ViewHelpers, ensure attributes/defaults stay consistent with the README examples.

## Testing & QA
- Install dependencies with `COMPOSER_NO_SECURITY_BLOCKING=1 composer install` (uses `.build/vendor`). Without the variable, Composer refuses every public TYPO3 12 release, because the fixes for its advisories are released as ELTS versions only.
- Main QA commands (see `composer.json`):
    - Code style: `composer ci:test:php:cgl`
    - Linting: `composer ci:test:php:lint`
    - Static analysis: `composer ci:test:php:phpstan`
    - Rector/Fractor dry runs: `composer ci:test:php:rector`, `composer ci:test:php:fractor`
    - Unit tests: `composer ci:test:php:unit`
    - Acceptance tests: `composer ci:test:php:acceptance`
    - Functional tests: `typo3DatabaseDriver=pdo_sqlite composer ci:test:php:functional` (they need the PHP extensions `imagick` and `pdo_sqlite`; `Build/Scripts/runTests.sh -s functional` runs them in a container that has both)
    - Fuzz tests: `composer ci:test:php:fuzz`
    - All of these except the functional and fuzz tests: `composer ci:test`
- The unit tests need the PHP extension `gd`. `Build/Scripts/runTests.sh -s unit` runs them in a container that has it.
- These scripts assume a TYPO3 testing context. While you work, run the ones that fit your change, and report the commands you executed.
- Always run `composer ci:test` before committing. When you change files below `Classes/`, `Configuration/` or `Resources/`, run the functional tests as well.

## Git Workflow Essentials
- Branch from `TYPO3_12` with a descriptive name: `feature/<slug>` or `bugfix/<slug>`. Maintenance fixes target this branch; TYPO3 13+ work targets `main`.
- Run `composer ci:test` locally **before** committing.
- Force pushes **allowed only** on your feature branch using
   `git push --force-with-lease`. Never force-push `TYPO3_12` or `main`.
- Keep commits atomic; prefer checkpoints (`feat: …`, `test: …`, `fix: …`, see `git log --oneline`).

## Directory Highlights
- `Build/`: Tooling configs (PHP CS Fixer, Rector, PHPStan, PHPUnit, etc.).
- `Resources/`: Public assets and localization. Respect existing naming/layout.
- `Configuration/`: TYPO3 DI & middleware registration.
- `Tests/`: Automated tests (Unit, Functional, Acceptance, Fuzz). Follow existing patterns when adding tests.
- `ext_emconf.php` & `composer.json`: Extension metadata. `composer.json` holds no version number. A release changes the version in `ext_emconf.php`, `Documentation/guides.xml` and `Documentation/Includes.rst.txt`, and adds an entry to `CHANGELOG.md` and `Documentation/Changelog/Index.rst`.

## Contribution Tips
- Explain how new features affect image processing (e.g., new query flags, formats, or ViewHelper attributes).
- Keep the manual in `Documentation/` in sync with code changes. The changelog entries are written in the release commit, so describe what users notice in the pull request.
- For new services/middleware, wire them up via `Configuration/Services.yaml` or `Configuration/RequestMiddlewares.php`.
- Avoid committing generated files under `.build/` or TYPO3 caches.

By following these guidelines you’ll help other agents contribute efficiently.

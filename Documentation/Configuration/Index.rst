.. SPDX-License-Identifier: GPL-3.0-or-later
.. SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

..  _configuration:

=============
Configuration
=============

The extension works out of the box with sensible defaults. All
three operating modes -- on-demand frontend processing, on-upload
compression, and bulk CLI -- activate automatically after
installation. This page documents the extension points that can
be tweaked.

..  _configuration-viewhelper:

SourceSetViewHelper
===================

The ``SourceSetViewHelper`` generates responsive ``<img>`` tags
with ``srcset`` attributes.

..  code-block:: html
    :caption: Basic ViewHelper usage

    {namespace nr=Netresearch\NrImageOptimize\ViewHelpers}

    <nr:sourceSet path="{f:uri.image(image: image)}"
                  width="1200"
                  height="800"
                  alt="{image.properties.alternative}"
                  sizes="(max-width: 768px) 100vw, 50vw"
                  responsiveSrcset="1"
    />

..  _configuration-parameters:

Parameters
----------

..  confval:: path
    :name: confval-path
    :type: string
    :required: true

    Public path to the source image (for example
    ``/fileadmin/foo.jpg``), typically generated via
    ``f:uri.image()``.

..  confval:: width
    :name: confval-width
    :type: int|float
    :Default: 0

    Base width in pixels for the rendered ``<img>``. ``0``
    resolves automatically from the source file.
    :ref:`Clamped by the processor <configuration-limits>` to
    1--8192 when baked into the variant URL.

..  confval:: height
    :name: confval-height
    :type: int|float
    :Default: 0

    Base height in pixels. ``0`` preserves aspect ratio
    relative to :confval:`width <confval-width>`.
    :ref:`Clamped by the processor <configuration-limits>`
    to 1--8192.

..  confval:: set
    :name: confval-set
    :type: array
    :Default: []

    Responsive set in the form
    ``{maxWidth: {width: int, height: int}}``. Each entry
    becomes a ``<source media="(max-width: <maxWidth>px)">``
    tag.

..  confval:: alt
    :name: confval-alt
    :type: string
    :Default: empty string

    Alternative text for the image. Always rendered (even
    when empty) to keep assistive-tech compatibility.

..  confval:: title
    :name: confval-title
    :type: string
    :Default: empty string

    HTML-escaped title attribute.

..  confval:: class
    :name: confval-class
    :type: string
    :Default: empty string

    CSS classes for the ``<img>`` tag. Include
    ``lazyload`` to switch from native to JS-based lazy
    loading (see :ref:`configuration-lazy-loading`).

..  confval:: mode
    :name: confval-mode
    :type: string
    :Default: cover

    Render mode. ``cover`` resizes images to fully cover
    the given dimensions (crop/fill). ``fit`` resizes images
    to fit within the given dimensions.

..  confval:: lazyload
    :name: confval-lazyload
    :type: boolean
    :Default: false

    Add ``loading="lazy"`` (native lazy loading).

..  confval:: responsiveSrcset
    :name: confval-responsive-srcset
    :type: boolean
    :Default: false

    Enable width-based responsive ``srcset`` instead of the
    density-based ``2x`` output (preserved for backward
    compatibility).

..  confval:: widthVariants
    :name: confval-width-variants
    :type: string|array
    :Default: 480, 576, 640, 768, 992, 1200, 1800

    Width variants for responsive ``srcset``
    (comma-separated string or array). Only honored when
    :confval:`responsiveSrcset <confval-responsive-srcset>`
    is enabled.

..  confval:: sizes
    :name: confval-sizes
    :type: string
    :Default: auto, (min-width: 992px) 991px, 100vw

    Responsive ``sizes`` attribute for the generated
    ``<img>`` tag.

..  confval:: fetchpriority
    :name: confval-fetchpriority
    :type: string
    :Default: empty string

    Native HTML ``fetchpriority`` attribute. Allowed
    values: ``high``, ``low``, ``auto``. Omitted when
    empty.

..  confval:: skipWebP
    :name: confval-skip-webp
    :type: boolean
    :Default: false

    Add ``skipWebP=1`` to every ``/processed/`` URL the
    ViewHelper renders (``src``, ``srcset``, width variants
    and ``<source>`` sets), so the processor writes no ``.webp`` sidecar
    for these variants. See
    :ref:`configuration-variant-negotiation`.

..  confval:: skipAvif
    :name: confval-skip-avif
    :type: boolean
    :Default: false

    Add ``skipAvif=1`` to every ``/processed/`` URL the
    ViewHelper renders,
    so the processor writes no ``.avif`` sidecar for these
    variants. With both flags set, each variant is written
    in its source format only. See
    :ref:`configuration-variant-negotiation`.

..  confval:: attributes
    :name: confval-attributes
    :type: array
    :Default: []

    Extra HTML attributes merged into the rendered tag.

..  note::

    Quality and output format are not exposed as ViewHelper
    arguments. Quality defaults to 75 and is baked into the
    generated ``/processed/...q<n>...`` URL; the variant's
    file extension is inherited from the source image. Only
    the generation of the WebP/AVIF sidecars can be switched
    off per call, with
    :confval:`skipWebP <confval-skip-webp>` and
    :confval:`skipAvif <confval-skip-avif>`. Use
    :ref:`the URL format <configuration-url-format>` and
    :ref:`variant negotiation <configuration-variant-negotiation>`
    to influence the served format.

..  _configuration-source-sets:

Source set configuration
========================

Define source sets per media breakpoint via the ``set``
attribute:

..  code-block:: html
    :caption: Source set with breakpoint-specific dimensions

    <nr:sourceSet
        path="{f:uri.image(
            image: image,
            width: '960',
            height: '690',
            cropVariant: 'default'
        )}"
        set="{
            480:{width: 160, height: 90},
            800:{width: 400, height: 300}
        }"
    />

..  _configuration-render-modes:

Render modes
============

``cover``
    Default. Resizes images to fully cover the provided
    width and height.

``fit``
    Resizes images so they fit within the provided width
    and height.

..  code-block:: html
    :caption: Using fit mode

    <nr:sourceSet
        path="{f:uri.image(
            image: image,
            width: '960',
            height: '690',
            cropVariant: 'default'
        )}"
        width="960"
        height="690"
        mode="fit"
    />

..  _configuration-lazy-loading:

Lazy loading
============

Both modes support lazy loading via the native
``loading="lazy"`` attribute. When using JS-based lazy
loading (``class="lazyload"``), the ``data-srcset``
attribute is added automatically.

..  _configuration-backward-compatibility:

Backward compatibility
======================

By default :confval:`responsiveSrcset <confval-responsive-srcset>`
is ``false``, preserving the existing 2x density-based
``srcset`` behavior. All existing templates continue to work
without modifications.

..  _configuration-url-format:

Variant URL format
==================

Processed variants are served from a dedicated URL path. The
ViewHelper generates these URLs automatically. Any URL of this form
is intercepted by the
:ref:`ProcessingMiddleware <developer-middleware>`, but a variant
that is not on disk yet is only created for a signed URL (see
:ref:`configuration-url-signature`):

..  code-block:: text
    :caption: URL template

    /processed/<original-path>.<mode-config>.<ext>?sig=<signature>[&<query>]

``<original-path>``
    Public path of the source image, including the
    ``/fileadmin/`` (or other storage) prefix. Path traversal
    sequences (``..``) are rejected at URL-parsing time.

``<mode-config>``
    Concatenation of one or more of:

    ``w<n>``
        Target width in pixels.

    ``h<n>``
        Target height in pixels.

    ``q<n>``
        Quality (1--100).

    ``m<n>``
        Processing mode (``0`` = cover, ``1`` = scale/fit).

``<ext>``
    Source image extension: ``jpg``, ``jpeg``, ``png``, ``gif``,
    ``webp``, ``avif``, ``bmp``, ``tif`` or ``tiff`` (any case).
    Other extensions are answered with HTTP 400. The processor answers in
    this format; the web server can answer with the ``.webp`` or
    ``.avif`` sidecar instead (see
    :ref:`configuration-variant-negotiation`).

..  code-block:: text
    :caption: Example URL

    /processed/fileadmin/photos/hero.w1200h800m0q85.jpg?sig=3f2c...

..  _configuration-url-signature:

Signed variant URLs
===================

..  versionchanged:: 2.6.1
    A variant that is not on disk yet is created only for a URL with a
    valid ``sig`` parameter. Before, any URL of the documented form
    created a variant.

..  versionchanged:: 2.7.0
    The signature also covers the ``skipWebP`` / ``skipAvif`` flags.
    URLs without flags keep their signature; URLs with a flag that
    were signed before need a new one (see below).

Creating a variant costs CPU time, memory and disk space, so the
processor creates one only when the URL carries a signature issued by
the installation itself:

*   ``sig`` is an HMAC (SHA-1, via TYPO3's ``HashService``) of the
    URL-decoded variant path -- source path, mode config and
    extension -- keyed with
    ``$GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']`` plus a
    secret specific to this extension.
*   The ``sourceSet`` ViewHelper signs every URL it renders.
*   A URL without a valid signature is answered with HTTP 403 unless
    the variant is already on disk; existing variants are served
    without a signature.
*   A URL with the ``skipWebP`` / ``skipAvif`` flags is signed over
    the path and those flags. A flag added to or removed from a
    signed URL invalidates the signature (HTTP 403 unless the
    variant is on disk). Otherwise anyone could request a variant
    first with a flag and so strip its sidecar for every visitor.
    A URL without flags is signed over the path alone, as before.

Consequences for existing installations:

*   Pages rendered before the update carry unsigned URLs. Flush the
    page cache after updating, so variants that do not exist yet can
    be created.
*   Since 2.7.0 the skip flags are signed. A URL with ``skipWebP``
    or ``skipAvif`` signed by an earlier version -- built with
    ``getResourcePath()`` or signed by hand -- is answered with
    HTTP 403 until it is signed again. Flush the page cache after
    updating if such URLs exist, and pass the flags to ``sign()``
    where you sign URLs yourself.
*   URLs written by hand in templates or content need a signature.
    Build them in PHP with
    ``SourceSetViewHelper::getResourcePath()`` or sign the path with
    the ``Netresearch\NrImageOptimize\Service\VariantUrlSigner``
    service (``sign(string $variantPath, bool $skipWebP, bool $skipAvif)``,
    with the URL-decoded path and the flags the URL carries).
*   Changing the ``encryptionKey`` invalidates all signatures; flush
    the page cache afterwards.
*   Without an ``encryptionKey`` no signature is issued or accepted.

..  _configuration-variant-negotiation:

Variant negotiation
===================

When the processor generates a variant, it writes the original
file to disk and additionally produces a ``.webp`` and an
``.avif`` sidecar (same base name), unless the format is turned
off (see :ref:`configuration-sidecar-formats`).

..  versionchanged:: 2.8.0
    The processor always answers in the format of the URL. Before, it
    answered with the AVIF or WebP sidecar whether or not the client
    accepts that format.

The web server chooses the format, because it delivers every
request after the first one:

-   **First request of a variant.** The processor writes the files
    and answers in the format of the URL, for example JPEG. It does
    not inspect the ``Accept`` request header.
-   **Every later request, without web server rules.** The web server
    delivers the file that the URL names. The sidecars exist on disk,
    but no visitor gets them.
-   **Every later request, with the rules in**
    :ref:`configuration-negotiation-rules`: The web server delivers the
    AVIF sidecar, else the WebP sidecar, else the original format. It
    takes the first file that exists and whose format the client names
    in its ``Accept`` header.

..  _configuration-negotiation-rules:

Web server rules for AVIF and WebP
----------------------------------

The sidecar of :file:`hero.w1200h800m0q85.jpg` is
:file:`hero.w1200h800m0q85.jpg.avif`: the full name of the variant plus
the suffix. A URL that ends in ``.avif`` is not negotiated.

**Apache:** append these rules to :file:`public/.htaccess`. They need
``mod_rewrite`` and ``mod_headers``; without one of them the web server
delivers the original format. Do not put them into
:file:`public/processed/`: clearing the processed images empties that
directory.

..  literalinclude:: _negotiation-apache.conf
    :language: apache
    :caption: public/.htaccess

**nginx:** the rules have two parts, one for the ``http`` block and one
for the ``server`` block. A request is handled by one ``location`` only,
so repeat the directives that your other image location sets, such as
``expires`` or further ``add_header`` lines, in this one.

..  literalinclude:: _negotiation-nginx.conf
    :language: nginx
    :caption: nginx configuration

nginx does not check the size of a file. Before you activate its rules,
delete empty sidecars that an earlier version left on disk when the
image library could not encode a format:

..  code-block:: bash
    :caption: Delete empty files below public/processed/

    find -L public/processed -type f -size 0 -delete

Check the result with a variant that exists. Each command has to show
the content type that it asks for and ``Vary: Accept``:

..  code-block:: bash
    :caption: Ask for AVIF, WebP and the original format

    curl -sI -H 'Accept: image/avif' 'https://example.org/processed/...jpg'
    curl -sI -H 'Accept: image/webp' 'https://example.org/processed/...jpg'
    curl -sI -H 'Accept: image/jpeg' 'https://example.org/processed/...jpg'

..  warning::
    A shared cache in front of the web server (CDN, reverse proxy) has to
    keep one copy per ``Accept`` header, as ``Vary: Accept`` demands. Some
    CDNs ignore this header for images or need a setting for it. With such
    a cache do not activate the rules: it would deliver AVIF to clients
    that cannot show it.

..  _configuration-skip-flags:

Skip a sidecar per URL
----------------------

Two query parameters let callers opt out of sidecar generation
for individual URLs:

``skipWebP=1``
    Do not produce a WebP variant for this URL.

``skipAvif=1``
    Do not produce an AVIF variant for this URL.

The ``sourceSet`` ViewHelper adds these flags to every URL it
renders when its :confval:`skipWebP <confval-skip-webp>` or
:confval:`skipAvif <confval-skip-avif>` argument is set.

The flags only control generation. The query string is not part
of the variant file name, so a URL with a skip flag shares its
files with the same URL without it: the web server rules use a
sidecar already written for that variant either way, and a variant
first created with a skip flag gets no such sidecar later until the processed
images are cleared (see :ref:`maintenance-clear`).

..  _configuration-sidecar-quality:

WebP/AVIF output quality
========================

..  versionadded:: 2.4.0
    The ``qualityWebp`` and ``qualityAvif`` extension configuration
    settings.

The primary variant's quality is controlled per-request via the
``q<n>`` URL segment (see :ref:`configuration-url-format`). The
``.webp`` and ``.avif`` sidecars previously reused that same numeric
quality, but AVIF's quality scale is steeper than WebP's or JPEG's --
at matching numbers an AVIF file comes out larger than the WebP
sidecar, defeating the point of serving AVIF at all.

Two extension configuration settings control sidecar quality
independently of the primary variant:

``qualityWebp`` (default ``75``)
    Output quality for the generated WebP variant. At ``100`` the WebP
    variant is encoded lossless and typically comes out several times
    larger than the primary JPEG variant.

``qualityAvif`` (default ``60``)
    Output quality for the generated AVIF variant. The lower default
    keeps AVIF variants genuinely smaller than WebP while staying
    visually comparable.

..  versionchanged:: 2.6.0
    AVIF output quality is capped at ``99``: ``qualityAvif`` for the
    AVIF variant, and the URL quality (``q100``) for processed AVIF
    originals. At ``100`` ImageMagick switches to lossless AVIF
    encoding, which returns no image data, so no AVIF variant was
    written and a processed AVIF original failed with HTTP 500.

..  code-block:: php
    :caption: config/system/additional.php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize']['qualityWebp'] = 75;
    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize']['qualityAvif'] = 60;

The settings can also be edited via the backend:
*Admin Tools > Settings > Extension Configuration >
nr_image_optimize*.

..  attention::
    Per-format quality is not part of the processed-variant cache
    filename. Changing either setting only affects newly generated
    variants -- clear already-processed images (see
    :ref:`maintenance-clear`) to apply the new quality to existing
    ones.

..  _configuration-sidecar-formats:

WebP/AVIF generation
====================

..  versionadded:: 2.6.0
    The ``generateWebp`` and ``generateAvif`` extension configuration
    settings.

By default the processor writes a ``.webp`` and an ``.avif`` file next
to every processed variant. Two switches turn either format off for the
whole installation, for example to save storage when one sidecar format
is enough:

``generateWebp`` (default ``1``)
    Write a ``.webp`` sidecar for each processed variant.

``generateAvif`` (default ``1``)
    Write an ``.avif`` sidecar for each processed variant.

..  code-block:: php
    :caption: config/system/additional.php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize']['generateWebp'] = false;
    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize']['generateAvif'] = true;

The per-URL ``skipWebP`` and ``skipAvif`` query parameters (see
:ref:`configuration-variant-negotiation`) still apply on top: a format
is generated only if its switch is on and the URL does not skip it.

..  attention::
    The switches only control generation. The web server rules still use
    sidecars already on disk. Clear already-processed images (see
    :ref:`maintenance-clear`) to remove them.

..  _configuration-cache-headers:

Cache headers
=============

Processed variant URLs are effectively content-addressed -- any
change to dimensions or quality produces a different URL. The
processor therefore responds with an immutable, long-lived cache
header:

..  code-block:: text

    Cache-Control: public, max-age=31536000, s-maxage=3600, immutable
    Vary: Accept

Browsers keep the answer for a year. Shared caches ask again after
an hour, because the web server can answer the same URL with an AVIF
or WebP sidecar from the second request on (see
:ref:`configuration-negotiation-rules`).

These values are compile-time constants and not user-configurable.
They apply to answers of the processor; the web server sets the cache
headers of the files that it delivers itself.

..  _configuration-image-driver:

Image driver selection
======================

Intervention Image is instantiated through
:php:class:`~Netresearch\\NrImageOptimize\\Service\\ImageManagerFactory`,
which selects the best available driver at runtime:

1.  **Imagick** when the ``imagick`` PHP extension is loaded
    (preferred -- supports AVIF natively if the underlying
    ImageMagick build does).
2.  **GD** when ``imagick`` is unavailable and the ``gd``
    extension is loaded.

If neither extension is present, the factory throws a
``RuntimeException`` with a descriptive message. Use the
:ref:`backend maintenance module <maintenance-system-requirements>`
to verify driver availability on your host.

..  _configuration-middleware:

Middleware registration
=======================

:file:`Configuration/RequestMiddlewares.php` registers the
``ProcessingMiddleware`` on the frontend pipeline **before**
``typo3/cms-frontend/site``. This ordering is required so the
middleware can intercept ``/processed/`` URLs before
TYPO3's frontend routing claims them. The registration has no
user-configurable options.

..  _configuration-limits:

Processor limits
================

The processor enforces the following bounds when parsing a URL:

Signature
    A variant that is not on disk yet is created only for a signed URL
    (see :ref:`configuration-url-signature`).

Image types
    Only the extensions listed in :ref:`configuration-url-format` are
    accepted, and only source files whose content is a JPEG, PNG, GIF,
    WebP, AVIF, BMP or TIFF image are decoded. Anything else is
    answered with HTTP 400.

``MAX_DIMENSION``
    Width and height are clamped to 1--8192 pixels to prevent
    denial-of-service via excessive memory allocation.

``MIN_QUALITY`` / ``MAX_QUALITY``
    Quality is clamped to 1--100.

Waiting time
    When several clients request the same uncached variant
    at the same time, one request processes it. The others
    wait for the finished file, but not longer than the
    configured time (see :ref:`configuration-pending-variant`).

..  _configuration-pending-variant:

Image while a variant is created
================================

..  versionadded:: 2.9.0
    The ``pendingVariantWaitTime``, ``pendingVariantFallback`` and
    ``pendingVariantColor`` extension configuration settings.

A variant is created by the first request for it. Another request
for the same variant that arrives in the meantime waits for the
result. Three settings say how long it waits and what it gets when
the variant is not finished by then:

..  confval:: pendingVariantWaitTime
    :name: confval-pending-variant-wait-time
    :type: int
    :Default: 1

    Waiting time in whole seconds, 0 to 30. ``0`` does not wait.

..  confval:: pendingVariantFallback
    :name: confval-pending-variant-fallback
    :type: string
    :Default: transparent

    ``transparent``
        A transparent image with the size of the requested variant.
        The page keeps its layout.

    ``color``
        An image of the same size in one color.

    ``original``
        A redirect to the original file. It is not reduced in size,
        and it has its own proportions when the variant is a crop.
        TIFF files get the transparent image, because most browsers
        do not display them.

    ``none``
        No image. The browser shows the alternative text.

..  confval:: pendingVariantColor
    :name: confval-pending-variant-color
    :type: string
    :Default: #cccccc

    Color for ``color``: ``#`` and three or six hexadecimal digits.

A value that is not valid is replaced by the default; a waiting
time outside the range is replaced by the nearest limit.

..  code-block:: php
    :caption: config/system/additional.php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize']['pendingVariantWaitTime'] = '3';
    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize']['pendingVariantFallback'] = 'color';
    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize']['pendingVariantColor'] = '#e5e7eb';

The settings can also be edited via the backend:
*Admin Tools > Settings > Extension Configuration >
nr_image_optimize*.

The transparent image, the image in one color and the answer without
an image have the status HTTP 503 with a ``Retry-After`` header;
browsers display the image regardless of the status. The redirect has
the status HTTP 302. All of them carry
``Cache-Control: private, no-store``, so the finished variant is
delivered the next time the page is loaded. Firefox keeps the image
of a CSS background when the page is reloaded in the same tab; a new
tab loads the finished variant.

..  note::
    A proxy or CDN in front of TYPO3 can change these answers:

    -   With ``fastcgi_intercept_errors`` or
        ``proxy_intercept_errors``, nginx replaces a 503 answer by
        its own error page if ``error_page`` names that status.
    -   Amazon CloudFront keeps a 503 answer for the *error caching
        minimum TTL*, 10 seconds by default.

The waiting time needs a lock strategy that can be asked without
blocking. ``FileLockStrategy`` (the default of TYPO3) and
``SimpleLockStrategy`` can. With a strategy that cannot, a request
waits until the lock is free. The extension uses the strategy with
the highest priority in the installation in both cases.
If no lock can be created, the fallback is served and the error is
logged.

..  _configuration-pending-variant-reload:

Show the finished image without a new page load
-----------------------------------------------

..  versionadded:: 2.10.0
    The ``pendingVariantReload`` extension configuration setting.

..  confval:: pendingVariantReload
    :name: confval-pending-variant-reload
    :type: boolean
    :Default: 0

    Adds a JavaScript file to pages on which the ``sourceSet``
    ViewHelper renders a variant. The file asks the server for images
    that are still being created and shows them when they are finished.

    The setting is off by default, because it adds JavaScript to the
    website. Flush the page cache after changing it. With
    ``pendingVariantFallback`` set to ``original``, the file is added
    too, but it changes only TIFF files, which get the transparent
    image.

How it works:

*   Only images with an address below ``/processed/`` on the host of
    the page are considered. CSS backgrounds are not.
*   When all images are finished, no additional request is sent. The
    exception is an image in one color in a browser that gives a script
    no status of an image, such as Safari: it causes one question.
*   The file asks for one image after the other, with a ``HEAD``
    request and the header ``Prefer: wait=0``. The processor answers
    such a request at once when another request creates the variant,
    if the lock strategy can be asked without blocking.
*   Two images that are not finished end a round of questions. The
    time until the next round comes from the ``Retry-After`` header
    and doubles while no image is finished. After five rounds in which
    no image was finished, the placeholders stay until the page is
    loaded again. Nothing is asked while the page is not visible.
*   A question without an answer ends after 30 seconds. The
    placeholders then stay until the page is loaded again.
*   A finished image is requested with ``#1`` at the end of its
    address. The other entries of ``srcset`` stay as they are.

Without JavaScript, or when a request fails, the placeholders stay
until the page is loaded again. A Content Security Policy has to
permit ``script-src 'self'`` and ``connect-src 'self'``.

..  _configuration-trusted-storage-symlinks:

Trusted storage symlinks
=========================

..  versionadded:: 2.3.0
    The ``additionalTrustedStorageSymlinks`` extension configuration
    setting.

The processor validates that both the source image and the
target variant resolve (via ``realpath()``) to a location
inside an allowed root -- the public webroot, or a Local FAL
storage's own base path -- before reading or writing anything.
This rejects requests for images reached through a symlink that
escapes those roots (for example a symlink accidentally or
maliciously pointing at :file:`/etc`).

Some deployments relocate TYPO3 core's own
:file:`_processed_` image cache -- a subdirectory *inside* a FAL
storage's own directory, e.g. :file:`fileadmin/_processed_` --
onto local/ephemeral storage, to keep frequently-rewritten
derivative images off shared/NFS storage. That leaves only a
symlink behind inside the storage, which the FAL-storage
basePath lookup above does not see (it only resolves the
storage's own base path, never looks inside it), so variant
requests for such images are rejected even though the original
file is legitimately part of the deployed application.

The ``additionalTrustedStorageSymlinks`` extension configuration
setting closes this gap on an explicit, per-instance, opt-in
basis: a comma-separated list of directory names that, when
found as a symlink directly inside a Local FAL storage's base
path, are resolved and added to the allow-list too.

..  code-block:: php
    :caption: config/system/additional.php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize']['additionalTrustedStorageSymlinks'] = '_processed_';

The setting can also be edited via the backend:
*Admin Tools > Settings > Extension Configuration >
nr_image_optimize*.

..  attention::
    This widens the set of filesystem locations the processor
    will read from and publicly serve variants of. Only add
    well-known, infrastructure-managed names here -- never a
    name an untrusted party (e.g. an FTP-only content account)
    could create on their own. The default is empty, which
    keeps today's behavior unchanged for every installation that
    does not configure it.

..  _configuration-additional-trusted-roots:

Additional trusted roots
=========================

..  versionadded:: 2.4.0
    The ``additionalTrustedRoots`` extension configuration setting.

Some deployments need to serve variants of images that live under
an absolute filesystem path that is neither the public webroot,
a Local FAL storage's own base path, nor one of the hardcoded
TYPO3-internal locations (``var/``, symlinked
:file:`processed`/:file:`uploads`, or extension-published
:file:`_assets/<hash>` directories) -- for example a custom mount
managed outside of FAL.

The ``additionalTrustedRoots`` extension configuration setting
closes this gap on an explicit, per-instance, opt-in basis: a
comma-separated list of *absolute* filesystem paths that are
realpath-resolved and added to the allow-list directly.

..  code-block:: php
    :caption: config/system/additional.php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize']['additionalTrustedRoots'] = '/mnt/custom-assets';

The setting can also be edited via the backend:
*Admin Tools > Settings > Extension Configuration >
nr_image_optimize*.

..  attention::
    This widens the set of filesystem locations the processor
    will read from and publicly serve variants of. Only add paths
    you fully trust. Relative paths are rejected outright (never
    resolved against the PHP process's working directory). The
    default is empty, which keeps today's behavior unchanged for
    every installation that does not configure it.

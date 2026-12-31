<?php

/*
 * This file is part of the package netresearch/nr-image-optimize.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\NrImageOptimize\Service;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

use function array_map;
use function crc32;
use function explode;
use function filter_var;
use function gzcompress;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_string;
use function ltrim;
use function max;
use function min;
use function pack;
use function preg_match;
use function round;
use function str_repeat;
use function strlen;
use function substr;

/**
 * Answers a request for a variant that another request still creates.
 *
 * The answer never looks finished to a cache: not to be stored, no validators,
 * and status 503 with Retry-After for everything but the redirect to the original
 * (see docs/adr/0003-placeholder-while-a-variant-is-created.md).
 */
final readonly class PendingVariantResponder
{
    private const EXTENSION_KEY = 'nr_image_optimize';

    private const DEFAULT_WAIT_SECONDS = 1;

    /**
     * Every waiting request occupies a PHP process.
     */
    private const MAX_WAIT_SECONDS = 30;

    private const DEFAULT_COLOR = '#cccccc';

    private const COLOR_PATTERN = '/\A#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/i';

    private const RETRY_AFTER_SECONDS = 2;

    /**
     * Longest side of the placeholder in pixels, as for a side in the URL.
     */
    private const MAX_DIMENSION = 8192;

    /**
     * "private" as well, because some shared caches do not observe "no-store".
     */
    private const CACHE_CONTROL = 'private, no-store';

    /**
     * Source types that most browsers do not display.
     */
    private const NOT_DISPLAYED_BY_BROWSERS = ['tif', 'tiff'];

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private ExtensionConfiguration $extensionConfiguration,
    ) {}

    /**
     * Seconds a request waits for the variant before it gets the fallback.
     *
     * @return int<0, 30>
     */
    public function getWaitSeconds(): int
    {
        $seconds = filter_var($this->getSetting('pendingVariantWaitTime'), FILTER_VALIDATE_INT);

        if ($seconds === false) {
            return self::DEFAULT_WAIT_SECONDS;
        }

        return max(0, min($seconds, self::MAX_WAIT_SECONDS));
    }

    /**
     * Build the configured fallback.
     *
     * @param string                             $originalPath URL-decoded path of the original below the public directory
     * @param string                             $extension    Lowercased extension of the original
     * @param callable(): (array{int, int}|null) $variantSize  Returns width and height of the finished variant, null if unknown
     *
     * @return ResponseInterface Placeholder image, redirect to the original, or a 503 response without an image
     */
    public function respond(string $originalPath, string $extension, callable $variantSize): ResponseInterface
    {
        $fallback = $this->getFallback();

        if ($fallback === PendingVariantFallback::Original
            && in_array($extension, self::NOT_DISPLAYED_BY_BROWSERS, true)
        ) {
            $fallback = PendingVariantFallback::Transparent;
        }

        return match ($fallback) {
            PendingVariantFallback::Transparent => $this->placeholder($variantSize, self::DEFAULT_COLOR, 0),
            PendingVariantFallback::Color       => $this->placeholder($variantSize, $this->getColor(), 255),
            PendingVariantFallback::Original    => $this->responseFactory->createResponse(302)
                ->withHeader('Location', $this->encodePath($originalPath))
                ->withHeader('Cache-Control', self::CACHE_CONTROL),
            PendingVariantFallback::None => $this->withoutImage(),
        };
    }

    /**
     * An image in one color with the size of the variant.
     *
     * @param callable(): (array{int, int}|null) $variantSize Returns width and height, null if unknown
     * @param string                             $color       "#" and three or six hexadecimal digits
     * @param int<0, 255>                        $opacity     0 for a transparent image
     */
    private function placeholder(callable $variantSize, string $color, int $opacity): ResponseInterface
    {
        $size = $variantSize();

        if ($size === null) {
            return $this->withoutImage();
        }

        // The size of the original counts when the URL names none, and that one
        // has no upper limit.
        $scale = min(1, self::MAX_DIMENSION / max($size));

        return $this->unavailable('image/png', $this->buildPng(
            max(1, (int) round($size[0] * $scale)),
            max(1, (int) round($size[1] * $scale)),
            $color,
            $opacity,
        ));
    }

    /**
     * A PNG whose palette has one entry, with one bit per pixel.
     *
     * An image library would need several bytes of memory per pixel, and
     * Firefox does not display an SVG with an error status.
     *
     * @param int         $width   Width in pixels
     * @param int         $height  Height in pixels
     * @param string      $color   "#" and three or six hexadecimal digits
     * @param int<0, 255> $opacity 0 for a transparent image
     */
    private function buildPng(int $width, int $height, string $color, int $opacity): string
    {
        $digits = substr($color, 1);

        if (strlen($digits) === 3) {
            $digits = $digits[0] . $digits[0] . $digits[1] . $digits[1] . $digits[2] . $digits[2];
        }

        // Each row: filter type 0, then palette index 0 for every pixel.
        $rows = str_repeat("\0", $height * (1 + intdiv($width + 7, 8)));

        return "\x89PNG\r\n\x1A\n"
            . $this->buildPngChunk('IHDR', pack('NNC5', $width, $height, 1, 3, 0, 0, 0))
            . $this->buildPngChunk('PLTE', pack('H6', $digits))
            . $this->buildPngChunk('tRNS', pack('C', $opacity))
            . $this->buildPngChunk('IDAT', (string) gzcompress($rows))
            . $this->buildPngChunk('IEND', '');
    }

    private function buildPngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    private function withoutImage(): ResponseInterface
    {
        return $this->unavailable('text/plain; charset=utf-8', 'Image is currently being processed');
    }

    private function unavailable(string $contentType, string $body): ResponseInterface
    {
        return $this->responseFactory->createResponse(503)
            ->withHeader('Content-Type', $contentType)
            ->withHeader('Content-Length', (string) strlen($body))
            ->withHeader('Cache-Control', self::CACHE_CONTROL)
            ->withHeader('Retry-After', (string) self::RETRY_AFTER_SECONDS)
            ->withBody($this->streamFactory->createStream($body));
    }

    /**
     * The path as an absolute-path reference on the requested host.
     *
     * Exactly one leading slash: with two, a browser would read the first
     * segment as a host name.
     */
    private function encodePath(string $path): string
    {
        return '/' . implode('/', array_map(rawurlencode(...), explode('/', ltrim($path, '/'))));
    }

    private function getFallback(): PendingVariantFallback
    {
        $value = $this->getSetting('pendingVariantFallback');

        if (!is_string($value)) {
            return PendingVariantFallback::Transparent;
        }

        return PendingVariantFallback::tryFrom($value) ?? PendingVariantFallback::Transparent;
    }

    private function getColor(): string
    {
        $value = $this->getSetting('pendingVariantColor');

        if (is_string($value) && preg_match(self::COLOR_PATTERN, $value) === 1) {
            return $value;
        }

        return self::DEFAULT_COLOR;
    }

    /**
     * Reads all settings and picks one. When a single missing setting is
     * requested, as after an update, TYPO3 writes its configuration file.
     *
     * @return mixed The configured value, null if it is missing or cannot be read
     */
    private function getSetting(string $key): mixed
    {
        try {
            $settings = $this->extensionConfiguration->get(self::EXTENSION_KEY);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($settings)) {
            return null;
        }

        return $settings[$key] ?? null;
    }
}

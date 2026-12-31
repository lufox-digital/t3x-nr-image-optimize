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

namespace Netresearch\NrImageOptimize\Tests\Unit\Service;

use Netresearch\NrImageOptimize\Service\PendingVariantFallback;
use Netresearch\NrImageOptimize\Service\PendingVariantResponder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationExtensionNotConfiguredException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\ResponseFactory;
use TYPO3\CMS\Core\Http\StreamFactory;

use function dirname;
use function file_get_contents;
use function preg_match;

#[CoversClass(PendingVariantResponder::class)]
final class PendingVariantResponderTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function waitingTimeProvider(): iterable
    {
        yield 'text number' => ['5', 5];
        yield 'number' => [5, 5];
        yield 'zero' => ['0', 0];
        yield 'below the range' => ['-1', 0];
        yield 'upper limit' => ['30', 30];
        yield 'above the range' => ['31', 30];
        yield 'empty' => ['', 1];
        yield 'text' => ['soon', 1];
        yield 'number with text' => ['5s', 1];
        yield 'fraction' => ['0.5', 1];
        yield 'too large for an integer' => ['99999999999999999999', 1];
        yield 'null' => [null, 1];
        yield 'array' => [['5'], 1];
    }

    #[Test]
    #[DataProvider('waitingTimeProvider')]
    public function waitingTimeIsClampedAndAnInvalidOneIsReplacedByTheDefault(mixed $configured, int $expected): void
    {
        self::assertSame($expected, $this->responder(['pendingVariantWaitTime' => $configured])->getWaitSeconds());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidFallbackProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'unknown' => ['blurred'];
        yield 'other case' => ['Original'];
        yield 'null' => [null];
        yield 'array' => [['original']];
    }

    #[Test]
    #[DataProvider('invalidFallbackProvider')]
    public function invalidFallbackIsReplacedByTheTransparentImage(mixed $configured): void
    {
        $this->assertTransparent($this->respond(['pendingVariantFallback' => $configured]));
    }

    #[Test]
    public function defaultsApplyWhenTheSettingsAreMissing(): void
    {
        $this->assertTransparent($this->respond([]));
        self::assertSame(1, $this->responder([])->getWaitSeconds());
    }

    #[Test]
    public function defaultsApplyWhenTheConfigurationCannotBeRead(): void
    {
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willThrowException(
            new ExtensionConfigurationExtensionNotConfiguredException('not configured', 1798745601),
        );
        $responder = new PendingVariantResponder(new ResponseFactory(), new StreamFactory(), $configuration);

        $this->assertTransparent($responder->respond('/fileadmin/image', 'jpg', static fn (): array => [50, 38]));
        self::assertSame(1, $responder->getWaitSeconds());
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function colorProvider(): iterable
    {
        yield 'six digits' => ['#12aBcF', '12abcf'];
        yield 'three digits' => ['#fA0', 'ffaa00'];
        yield 'without number sign' => ['12abcf', 'cccccc'];
        yield 'four digits' => ['#12ab', 'cccccc'];
        yield 'no hexadecimal digit' => ['#12abcg', 'cccccc'];
        yield 'name' => ['red', 'cccccc'];
        yield 'line break at the end' => ["#12abcf\n", 'cccccc'];
        yield 'text at the end' => ['#12abcf"/>', 'cccccc'];
        yield 'text at the start' => ['"/>#12abcf', 'cccccc'];
        yield 'empty' => ['', 'cccccc'];
        yield 'null' => [null, 'cccccc'];
        yield 'array' => [['#12abcf'], 'cccccc'];
    }

    #[Test]
    #[DataProvider('colorProvider')]
    public function onlyAHexadecimalColorIsUsed(mixed $configured, string $expected): void
    {
        $this->assertImage(
            $this->respond(['pendingVariantFallback' => 'color', 'pendingVariantColor' => $configured]),
            50,
            38,
            $expected,
            255,
        );
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function sizeProvider(): iterable
    {
        yield 'one pixel' => [1, 1];
        yield 'full byte per row' => [8, 3];
        yield 'one pixel more' => [9, 3];
        yield 'largest size' => [8192, 8192];
    }

    #[Test]
    #[DataProvider('sizeProvider')]
    public function imageHasTheRequestedSize(int $width, int $height): void
    {
        $response = $this->responder([])->respond('/fileadmin/image', 'jpg', static fn (): array => [$width, $height]);

        $this->assertImage($response, $width, $height, 'cccccc', 0);
        self::assertLessThan(10_000, $response->getBody()->getSize());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function displayedTypeProvider(): iterable
    {
        foreach (['jpg', 'png', 'gif', 'webp', 'avif', 'bmp'] as $extension) {
            yield $extension => [$extension];
        }
    }

    #[Test]
    #[DataProvider('displayedTypeProvider')]
    public function originalThatBrowsersDisplayIsTheTargetOfTheRedirect(string $extension): void
    {
        $response = $this->respond(['pendingVariantFallback' => 'original'], $extension);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/fileadmin/image', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function sizeIsReadOnlyForAnImageThatNeedsIt(): void
    {
        foreach (['original', 'none'] as $fallback) {
            $response = $this->responder(['pendingVariantFallback' => $fallback])->respond(
                '/fileadmin/image',
                'jpg',
                static fn (): array => self::fail('The size was read for: ' . $fallback),
            );

            self::assertNotSame('image/png', $response->getHeaderLine('Content-Type'));
        }
    }

    #[Test]
    public function defaultsInTheTemplateAreTheDefaultsOfTheCode(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 3) . '/ext_conf_template.txt');
        $settings = [];

        foreach (['pendingVariantWaitTime', 'pendingVariantFallback', 'pendingVariantColor'] as $key) {
            $matches = [];
            self::assertSame(1, preg_match('/^' . $key . ' = (.+)$/m', $template, $matches));
            $settings[$key] = $matches[1];
        }

        self::assertSame((string) $this->responder([])->getWaitSeconds(), $settings['pendingVariantWaitTime']);
        self::assertSame(PendingVariantFallback::Transparent->value, $settings['pendingVariantFallback']);
        self::assertSame('#cccccc', $settings['pendingVariantColor']);
        $this->assertImage($this->respond(['pendingVariantFallback' => 'color']), 50, 38, 'cccccc', 255);

        // Each value the backend offers is one the code knows.
        $matches = [];
        self::assertSame(1, preg_match('/type=options\[([^\]]+)\]/', $template, $matches));
        self::assertSame(
            array_column(PendingVariantFallback::cases(), 'value'),
            array_map(static fn (string $option): string => explode('=', $option)[1], explode(',', $matches[1])),
        );
    }

    /**
     * @return iterable<string, array{array{int, int}, array{int, int}}>
     */
    public static function tooLargeSizeProvider(): iterable
    {
        yield 'wide' => [[30000, 10000], [8192, 2731]];
        yield 'high' => [[10000, 30000], [2731, 8192]];
        yield 'line' => [[1_000_000, 1], [8192, 1]];
        yield 'largest size a PNG header can state' => [[2_147_483_647, 2_147_483_647], [8192, 8192]];
    }

    /**
     * @param array{int, int} $size
     * @param array{int, int} $expected
     */
    #[Test]
    #[DataProvider('tooLargeSizeProvider')]
    public function largerImageIsReducedWithItsProportions(array $size, array $expected): void
    {
        $response = $this->responder([])->respond('/fileadmin/image', 'jpg', static fn (): array => $size);

        $this->assertImage($response, $expected[0], $expected[1], 'cccccc', 0);
    }

    private function assertTransparent(ResponseInterface $response): void
    {
        $this->assertImage($response, 50, 38, 'cccccc', 0);
    }

    /**
     * Reads the PNG chunk by chunk: signature, size, checksums, palette, pixels.
     */
    private function assertImage(ResponseInterface $response, int $width, int $height, string $color, int $opacity): void
    {
        $png = (string) $response->getBody();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('image/png', $response->getHeaderLine('Content-Type'));
        self::assertSame("\x89PNG\r\n\x1A\n", substr($png, 0, 8));

        $chunks = [];
        $offset = 8;

        while ($offset < strlen($png)) {
            $length = hexdec(bin2hex(substr($png, $offset, 4)));
            self::assertIsInt($length);
            $type          = substr($png, $offset + 4, 4);
            $chunks[$type] = substr($png, $offset + 8, $length);
            self::assertSame(hash('crc32b', $type . $chunks[$type]), bin2hex(substr($png, $offset + 8 + $length, 4)));
            $offset += 12 + $length;
        }

        self::assertSame(['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'], array_keys($chunks));
        self::assertSame(sprintf('%08x%08x0103000000', $width, $height), bin2hex($chunks['IHDR']));
        self::assertSame($color, bin2hex($chunks['PLTE']));
        self::assertSame(sprintf('%02x', $opacity), bin2hex($chunks['tRNS']));

        $rows = (string) gzuncompress($chunks['IDAT']);
        self::assertSame($height * (1 + (int) ceil($width / 8)), strlen($rows));
        self::assertSame('', trim($rows, "\0"));
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function respond(array $settings, string $extension = 'jpg'): ResponseInterface
    {
        return $this->responder($settings)->respond('/fileadmin/image', $extension, static fn (): array => [50, 38]);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function responder(array $settings): PendingVariantResponder
    {
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturnCallback(
            static function (string $extension, string $path = '') use ($settings): array {
                // TYPO3 writes its configuration file when a single missing setting is requested.
                self::assertSame('', $path);

                return $settings;
            },
        );

        return new PendingVariantResponder(new ResponseFactory(), new StreamFactory(), $configuration);
    }
}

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

namespace Netresearch\NrImageOptimize\Tests\Functional;

use ArrayObject;
use Intervention\Image\Interfaces\ImageInterface;
use Netresearch\NrImageOptimize\Event\ImageProcessedEvent;
use Netresearch\NrImageOptimize\Event\VariantServedEvent;
use Netresearch\NrImageOptimize\Processor;
use Netresearch\NrImageOptimize\Service\ImageManagerAdapter;
use Netresearch\NrImageOptimize\Service\ImageManagerFactory;
use Netresearch\NrImageOptimize\Service\ImageReaderInterface;
use Netresearch\NrImageOptimize\Service\VariantUrlSigner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

use function basename;
use function dirname;
use function fclose;
use function file_put_contents;
use function fopen;
use function fstat;
use function glob;
use function mkdir;
use function str_ends_with;
use function str_repeat;

/**
 * A variant is written completely before it is served.
 */
#[CoversClass(Processor::class)]
#[UsesClass(ImageManagerAdapter::class)]
#[UsesClass(ImageManagerFactory::class)]
#[UsesClass(ImageProcessedEvent::class)]
#[UsesClass(VariantServedEvent::class)]
#[UsesClass(VariantUrlSigner::class)]
final class ProcessorCompleteVariantTest extends FunctionalTestCase
{
    use SignedVariantRequestTrait;

    private const VARIANT = '/processed/fileadmin/test-image.w50h38m0q80.png';

    protected array $testExtensionsToLoad = [
        'netresearch/nr-image-optimize',
    ];

    protected array $pathsToProvideInTestInstance = [
        'typo3conf/ext/nr_image_optimize/Tests/Functional/Fixtures/test-image.png' => 'fileadmin/test-image.png',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // The test instance is shared by all tests of this class.
        GeneralUtility::rmdir(Environment::getPublicPath() . '/processed', true);
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function formatProvider(): array
    {
        // While the requested format is written, there is nothing to serve yet.
        // While a sidecar is written, the complete requested format is served.
        return [
            'requested format' => ['.png', 403, 0],
            'WebP sidecar'     => ['.webp', 200, 8],
            'AVIF sidecar'     => ['.avif', 200, 8],
        ];
    }

    #[Test]
    #[DataProvider('formatProvider')]
    public function halfWrittenFileIsNotServed(string $format, int $expectedStatus, int $expectedSize): void
    {
        /** @var ArrayObject<int, array{int, int|null}> $seen */
        $seen = new ArrayObject();

        $processor = $this->processorWithSave(function (string $path) use ($format, $seen): void {
            file_put_contents($path, 'half');

            if (str_ends_with($path, $format)) {
                // Another request, for example of a second visitor. Without a
                // signature it gets only what is on disk already.
                $response = $this->get(Processor::class)->generateAndSend(
                    new ServerRequest(new Uri('https://example.com' . self::VARIANT)),
                );
                $seen->append([$response->getStatusCode(), $response->getBody()->getSize()]);
            }

            file_put_contents($path, 'complete');
        });

        $response = $processor->generateAndSend($this->signedVariantRequest(self::VARIANT));

        self::assertSame([[$expectedStatus, $expectedSize]], $seen->getArrayCopy());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['test-image.w50h38m0q80.png', 'test-image.w50h38m0q80.png.avif', 'test-image.w50h38m0q80.png.webp'],
            $this->writtenFiles(),
        );

        foreach ($this->writtenFiles() as $file) {
            self::assertStringEqualsFile($this->directory() . '/' . $file, 'complete');
        }
    }

    #[Test]
    public function failedWriteLeavesNoFile(): void
    {
        /** @var ArrayObject<int, string> $written */
        $written   = new ArrayObject();
        $processor = $this->processorWithSave(static function (string $path) use ($written): never {
            $written->append($path);
            file_put_contents($path, 'half');

            throw new RuntimeException('No space left on device', 1798723401);
        });

        $response = $processor->generateAndSend($this->signedVariantRequest(self::VARIANT));

        self::assertCount(1, $written);
        self::assertSame(500, $response->getStatusCode());
        self::assertSame([], $this->writtenFiles());
    }

    #[Test]
    public function abortedWritesOfOneVariantLeaveOneFileThatTheNextWriteReplaces(): void
    {
        $abort = $this->processorWithSave(static function (string $path): never {
            // What a process leaves that is killed while it writes.
            file_put_contents($path, 'half');
            file_put_contents(dirname($path) . '/seen', basename($path) . "\n", FILE_APPEND);

            throw new RuntimeException('killed', 1798723402);
        });
        $abort->generateAndSend($this->signedVariantRequest(self::VARIANT));
        $abort->generateAndSend($this->signedVariantRequest(self::VARIANT));

        $names = file($this->directory() . '/seen', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($names);
        self::assertCount(2, $names);
        self::assertSame($names[0], $names[1]);
        unlink($this->directory() . '/seen');

        file_put_contents($this->directory() . '/' . $names[0], 'half');

        $processor = $this->processorWithSave(static function (string $path): void {
            file_put_contents($path, 'complete');
        });
        $response = $processor->generateAndSend($this->signedVariantRequest(self::VARIANT, 'skipWebP=1&skipAvif=1'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['test-image.w50h38m0q80.png'], $this->writtenFiles());
        self::assertStringEqualsFile($this->directory() . '/test-image.w50h38m0q80.png', 'complete');
    }

    #[Test]
    public function copyOfAnimatedGifReplacesTheVariantInOneStep(): void
    {
        $frame    = "\x00\x21\xF9\x04\x00\x0A\x00\x00\x00\x2C";
        $original = 'GIF89a' . str_repeat($frame, 3) . "\x3B";
        file_put_contents(Environment::getPublicPath() . '/fileadmin/moving.gif', $original);

        // An empty file counts as "no variant". Its handle shows whether the
        // copy writes into the file that readers see or replaces it.
        mkdir($this->directory(), 0o777, true);
        $variant = $this->directory() . '/moving.w50h38m0q80.gif';
        file_put_contents($variant, '');
        $reader = fopen($variant, 'rb');
        self::assertIsResource($reader);

        $response = $this->get(Processor::class)->generateAndSend(
            $this->signedVariantRequest('/processed/fileadmin/moving.w50h38m0q80.gif'),
        );
        $status = fstat($reader);
        fclose($reader);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringEqualsFile($variant, $original);
        self::assertIsArray($status);
        self::assertSame(0, $status['size']);
        self::assertSame(['moving.w50h38m0q80.gif'], $this->writtenFiles());
    }

    /**
     * A processor whose images are written by the given callback.
     *
     * @param callable(string): void $save
     */
    private function processorWithSave(callable $save): Processor
    {
        $image = self::createStub(ImageInterface::class);
        $image->method('width')->willReturn(100);
        $image->method('height')->willReturn(76);
        $image->method('cover')->willReturnSelf();
        $image->method('save')->willReturnCallback(static function (?string $path = null, mixed ...$options) use ($image, $save): ImageInterface {
            $save((string) $path);

            return $image;
        });

        $reader = self::createStub(ImageReaderInterface::class);
        $reader->method('read')->willReturn($image);

        return new Processor(
            $reader,
            $this->get(LockFactory::class),
            $this->get(ResponseFactoryInterface::class),
            $this->get(StreamFactoryInterface::class),
            $this->get(EventDispatcherInterface::class),
            $this->get(StorageRepository::class),
            $this->get(ExtensionConfiguration::class),
            $this->get(VariantUrlSigner::class),
        );
    }

    private function directory(): string
    {
        return Environment::getPublicPath() . '/processed/fileadmin';
    }

    /**
     * @return list<string>
     */
    private function writtenFiles(): array
    {
        $files = glob($this->directory() . '/*');

        if ($files === false) {
            return [];
        }

        return array_map(basename(...), $files);
    }
}

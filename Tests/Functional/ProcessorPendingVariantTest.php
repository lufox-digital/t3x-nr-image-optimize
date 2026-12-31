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

use Imagick;
use Netresearch\NrImageOptimize\Event\ImageProcessedEvent;
use Netresearch\NrImageOptimize\Event\VariantServedEvent;
use Netresearch\NrImageOptimize\Processor;
use Netresearch\NrImageOptimize\Service\ImageManagerAdapter;
use Netresearch\NrImageOptimize\Service\ImageManagerFactory;
use Netresearch\NrImageOptimize\Service\PendingVariantResponder;
use Netresearch\NrImageOptimize\Service\VariantUrlSigner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Http\Message\ResponseInterface;
use ReflectionMethod;
use ReflectionProperty;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Locking\FileLockStrategy;
use TYPO3\CMS\Core\Locking\SemaphoreLockStrategy;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

use function copy;
use function dirname;
use function fclose;
use function fgets;
use function file_exists;
use function file_put_contents;
use function getimagesize;
use function glob;
use function hrtime;
use function implode;
use function mkdir;
use function proc_close;
use function proc_open;
use function str_replace;
use function strlen;

/**
 * A request for a variant that another process still creates.
 *
 * The other process is a real one: it holds the lock file of the
 * FileLockStrategy that the processor gets from the LockFactory.
 */
#[CoversClass(Processor::class)]
#[CoversClass(PendingVariantResponder::class)]
#[UsesClass(ImageManagerAdapter::class)]
#[UsesClass(ImageManagerFactory::class)]
#[UsesClass(ImageProcessedEvent::class)]
#[UsesClass(VariantServedEvent::class)]
#[UsesClass(VariantUrlSigner::class)]
final class ProcessorPendingVariantTest extends FunctionalTestCase
{
    use SignedVariantRequestTrait;

    private const VARIANT = '/processed/fileadmin/test-image.w50h38m0q80.png';

    private const NOT_STORED = 'private, no-store';

    /**
     * Red, green, blue and opacity, each 0 to 255.
     */
    private const TRANSPARENT = '204 204 204 0';

    /**
     * Arguments: lock file, milliseconds to hold the lock, file to write
     * after half of that time (or an empty string), its content.
     */
    private const LOCK_HOLDER = <<<'PHP'
        $lock = fopen($argv[1], 'c');
        flock($lock, LOCK_EX);
        echo "locked\n";
        usleep((int) $argv[2] * 500);
        if ($argv[3] !== '') {
            file_put_contents($argv[3] . '.new', $argv[4]);
            rename($argv[3] . '.new', $argv[3]);
        }
        usleep((int) $argv[2] * 500);
        PHP;

    protected array $testExtensionsToLoad = [
        'netresearch/nr-image-optimize',
    ];

    protected array $pathsToProvideInTestInstance = [
        'typo3conf/ext/nr_image_optimize/Tests/Functional/Fixtures/test-image.png' => 'fileadmin/test-image.png',
    ];

    /**
     * @var resource|null
     */
    private $lockHolder;

    /**
     * @var resource|null
     */
    private $lockHolderOutput;

    /**
     * @var array<array-key, mixed>
     */
    private array $originalConfiguration = [];

    protected function setUp(): void
    {
        parent::setUp();

        self::assertIsArray($GLOBALS['TYPO3_CONF_VARS']);
        $this->originalConfiguration = $GLOBALS['TYPO3_CONF_VARS'];

        // The test instance is shared by all tests of this class.
        GeneralUtility::rmdir(Environment::getPublicPath() . '/processed', true);
    }

    protected function tearDown(): void
    {
        if ($this->lockHolder !== null) {
            proc_terminate($this->lockHolder);
            proc_close($this->lockHolder);
        }

        $GLOBALS['TYPO3_CONF_VARS'] = $this->originalConfiguration;

        parent::tearDown();
    }

    #[Test]
    public function transparentImageOfTheVariantSizeIsServedAfterOneSecondByDefault(): void
    {
        $this->holdLock(self::VARIANT, 6000);

        [$response, $seconds] = $this->request(self::VARIANT);

        $this->assertPlaceholder($response, 50, 38);
        self::assertGreaterThanOrEqual(1.0, $seconds);
        self::assertLessThan(3.0, $seconds);
        self::assertFileDoesNotExist(Environment::getPublicPath() . self::VARIANT);
    }

    #[Test]
    public function zeroWaitingTimeAnswersAtOnce(): void
    {
        $this->configure(['pendingVariantWaitTime' => '0']);
        $this->holdLock(self::VARIANT, 6000);

        [$response, $seconds] = $this->request(self::VARIANT);

        $this->assertPlaceholder($response, 50, 38);
        self::assertLessThan(0.7, $seconds);
    }

    /**
     * @return array<string, array{string, string, float, float}>
     */
    public static function preferenceProvider(): array
    {
        return [
            'no waiting'                          => ['5', 'wait=0', 0.0, 0.7],
            'no waiting, with another preference' => ['5', 'respond-async, wait=0; foo', 0.0, 0.7],
            'upper case and quoted'               => ['5', 'WAIT = "0"', 0.0, 0.7],
            'parameter of another preference'     => ['2', 'respond-async; wait=0', 2.0, 4.0],
            'longer than configured'              => ['0', 'wait=5', 0.0, 0.7],
            'shorter than configured'             => ['2', 'wait=1', 2.0, 4.0],
            'leading zero'                        => ['2', 'wait=01', 2.0, 4.0],
        ];
    }

    #[Test]
    #[DataProvider('preferenceProvider')]
    public function clientCanOnlyPreferNotToWait(string $configured, string $preference, float $fewest, float $most): void
    {
        $this->configure(['pendingVariantWaitTime' => $configured]);
        $this->holdLock(self::VARIANT, 8000);

        [$response, $seconds] = $this->request(self::VARIANT, ['Prefer' => $preference]);

        $this->assertPlaceholder($response, 50, 38);
        self::assertGreaterThanOrEqual($fewest, $seconds);
        self::assertLessThan($most, $seconds);
    }

    #[Test]
    public function configuredWaitingTimeIsTheLimit(): void
    {
        $this->configure(['pendingVariantWaitTime' => '2']);
        $this->holdLock(self::VARIANT, 8000);

        [$response, $seconds] = $this->request(self::VARIANT);

        self::assertSame(503, $response->getStatusCode());
        self::assertGreaterThanOrEqual(2.0, $seconds);
        self::assertLessThan(4.0, $seconds);
    }

    #[Test]
    public function requestCreatesTheVariantWhenTheLockIsFreeInTime(): void
    {
        $this->configure(['pendingVariantWaitTime' => '10']);
        $this->holdLock(self::VARIANT, 600);

        [$response, $seconds] = $this->request(self::VARIANT);

        self::assertSame(200, $response->getStatusCode());
        self::assertFileExists(Environment::getPublicPath() . self::VARIANT);
        self::assertGreaterThan(0.3, $seconds);
        self::assertLessThan(8.0, $seconds);
    }

    #[Test]
    public function variantFinishedByTheOtherProcessIsServedAfterTheLockIsFree(): void
    {
        $this->configure(['pendingVariantWaitTime' => '10']);
        $this->holdLock(self::VARIANT, 600, 'finished');

        [$response] = $this->request(self::VARIANT);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('finished', (string) $response->getBody());
    }

    #[Test]
    public function variantFinishedWhileTheLockIsStillHeldIsServedAfterTheWaitingTime(): void
    {
        $this->configure(['pendingVariantWaitTime' => '2']);
        $this->holdLock(self::VARIANT, 1600, 'finished', 10000);

        [$response, $seconds] = $this->request(self::VARIANT);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('finished', (string) $response->getBody());
        self::assertStringContainsString('immutable', $response->getHeaderLine('Cache-Control'));
        // An earlier answer would come from the first look at the disk.
        self::assertGreaterThanOrEqual(2.0, $seconds);
        self::assertLessThan(6.0, $seconds);
    }

    #[Test]
    public function imageInOneColorIsServed(): void
    {
        $this->configure(['pendingVariantWaitTime' => '0', 'pendingVariantFallback' => 'color', 'pendingVariantColor' => '#1a2B3c']);
        $this->holdLock(self::VARIANT, 6000);

        [$response] = $this->request(self::VARIANT);

        $this->assertPlaceholder($response, 50, 38, '26 43 60 255');
    }

    #[Test]
    public function requestIsRedirectedToTheOriginal(): void
    {
        $path = '/processed/fileadmin/a folder/ä+%#.w50h38m0q80.png';
        $this->provideOriginal('/fileadmin/a folder/ä+%#.png');
        $this->configure(['pendingVariantWaitTime' => '0', 'pendingVariantFallback' => 'original']);
        $this->holdLock($path, 6000);

        [$response] = $this->request(str_replace(['%', '+', '#', ' '], ['%25', '%2B', '%23', '%20'], $path));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/fileadmin/a%20folder/%C3%A4%2B%25%23.png', $response->getHeaderLine('Location'));
        self::assertSame(self::NOT_STORED, $response->getHeaderLine('Cache-Control'));
        self::assertSame('', (string) $response->getBody());
    }

    #[Test]
    public function redirectStaysOnTheHostWhenThePathHasTwoSlashes(): void
    {
        $path = '/processed//fileadmin/test-image.w50h38m0q80.png';
        $this->configure(['pendingVariantWaitTime' => '0', 'pendingVariantFallback' => 'original']);
        $this->holdLock($path, 6000);

        [$response] = $this->request($path);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/fileadmin/test-image.png', $response->getHeaderLine('Location'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tiffProvider(): array
    {
        return ['tif' => ['tif'], 'tiff' => ['tiff']];
    }

    #[Test]
    #[DataProvider('tiffProvider')]
    public function transparentImageReplacesAnOriginalThatBrowsersDoNotDisplay(string $extension): void
    {
        $path = '/processed/fileadmin/scan.w50h38m0q80.' . $extension;
        $this->createImage('/fileadmin/scan.' . $extension, 100, 76);
        $this->configure(['pendingVariantWaitTime' => '0', 'pendingVariantFallback' => 'original']);
        $this->holdLock($path, 6000);

        [$response] = $this->request($path);

        $this->assertPlaceholder($response, 50, 38);
    }

    #[Test]
    public function noImageIsServed(): void
    {
        $this->configure(['pendingVariantWaitTime' => '0', 'pendingVariantFallback' => 'none']);
        $this->holdLock(self::VARIANT, 6000);

        [$response] = $this->request(self::VARIANT);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(self::NOT_STORED, $response->getHeaderLine('Cache-Control'));
        self::assertSame('2', $response->getHeaderLine('Retry-After'));
        self::assertStringStartsWith('text/plain', $response->getHeaderLine('Content-Type'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function fallbackProvider(): array
    {
        return [
            'transparent' => ['transparent'],
            'color'       => ['color'],
            'original'    => ['original'],
            'none'        => ['none'],
        ];
    }

    #[Test]
    #[DataProvider('fallbackProvider')]
    public function missingOriginalIsNotFound(string $fallback): void
    {
        $path = '/processed/fileadmin/missing.w50h38m0q80.png';
        $this->configure(['pendingVariantWaitTime' => '0', 'pendingVariantFallback' => $fallback]);
        $this->holdLock($path, 6000);

        [$response] = $this->request($path);

        self::assertSame(404, $response->getStatusCode());
    }

    #[Test]
    #[DataProvider('fallbackProvider')]
    public function requestWithoutSignatureIsRefused(string $fallback): void
    {
        $this->configure(['pendingVariantWaitTime' => '0', 'pendingVariantFallback' => $fallback]);
        $this->holdLock(self::VARIANT, 6000);

        $response = $this->get(Processor::class)->generateAndSend(
            new ServerRequest(new Uri('https://example.com' . self::VARIANT)),
        );

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function fileThatIsNoImageGetsNoPlaceholder(): void
    {
        $path = '/processed/fileadmin/text.w50h38m0q80.png';
        file_put_contents(Environment::getPublicPath() . '/fileadmin/text.png', 'text');
        $this->configure(['pendingVariantWaitTime' => '0']);
        $this->holdLock($path, 6000);

        [$response] = $this->request($path);

        self::assertSame(503, $response->getStatusCode());
        self::assertStringStartsWith('text/plain', $response->getHeaderLine('Content-Type'));
    }

    /**
     * @return array<string, array{string, int, int, string}>
     */
    public static function variantSizeProvider(): array
    {
        return [
            'cover'                                => ['jpg', 300, 200, 'w100h100m0q80'],
            'cover, larger than the original'      => ['jpg', 30, 20, 'w100h100m0q80'],
            'width only'                           => ['jpg', 301, 200, 'w100h0m0q80'],
            'height only'                          => ['jpg', 301, 200, 'w0h100m0q80'],
            'fit, limited by the width'            => ['jpg', 301, 200, 'w100h100m1q80'],
            'fit, limited by the height'           => ['jpg', 200, 301, 'w100h100m1q80'],
            'fit, larger than the original'        => ['jpg', 31, 20, 'w100h100m1q80'],
            'no size'                              => ['jpg', 300, 200, 'q80'],
            'derived height rounds to zero'        => ['png', 300, 1, 'w10h0m0q80'],
            'fit, height below one pixel'          => ['png', 300, 1, 'w10h10m1q80'],
            'derived height above the upper limit' => ['png', 1, 100, 'w100h0m0q80'],
        ];
    }

    #[Test]
    #[DataProvider('variantSizeProvider')]
    public function placeholderHasTheSizeOfTheFinishedVariant(string $extension, int $width, int $height, string $mode): void
    {
        $this->createImage('/fileadmin/size.' . $extension, $width, $height);

        $this->assertPlaceholderAndVariantHaveTheSameSize('/processed/fileadmin/size.' . $mode . '.' . $extension);
    }

    #[Test]
    #[DataProvider('orientedModeProvider')]
    public function placeholderHasTheSizeOfTheUprightVariant(string $mode): void
    {
        $file  = Environment::getPublicPath() . '/fileadmin/rotated.jpg';
        $image = new Imagick();
        $image->newImage(300, 200, 'red', 'jpg');
        $jpeg = $image->getImageBlob();

        // EXIF block with one entry: orientation 6, "turn 90 degrees clockwise".
        $tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00";
        $exif = "Exif\x00\x00" . $tiff;
        file_put_contents($file, "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

        $this->assertPlaceholderAndVariantHaveTheSameSize('/processed/fileadmin/rotated.' . $mode . '.jpg');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function orientedModeProvider(): array
    {
        return ['width only' => ['w100h0m0q80'], 'fit' => ['w100h100m1q80'], 'no size' => ['q80']];
    }

    #[Test]
    public function placeholderForAnAnimatedGifHasTheSizeOfTheOriginal(): void
    {
        $animation = new Imagick();

        foreach (['red', 'green', 'blue'] as $color) {
            $frame = new Imagick();
            $frame->newImage(40, 30, $color, 'gif');
            $frame->setImageDelay(10);
            $animation->addImage($frame);
        }

        file_put_contents(Environment::getPublicPath() . '/fileadmin/moving.gif', $animation->getImagesBlob());

        $this->assertPlaceholderAndVariantHaveTheSameSize('/processed/fileadmin/moving.w100h100m0q80.gif');
    }

    #[Test]
    public function fallbackIsServedWhenNoLockCanBeCreated(): void
    {
        // A file in the place of the lock directory.
        file_put_contents(Environment::getVarPath() . '/no-directory', '');
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['locking']['strategies'][FileLockStrategy::class]['lockFileDir']
            = str_replace(Environment::getProjectPath(), '', Environment::getVarPath()) . '/no-directory';

        [$response] = $this->request(self::VARIANT);

        $this->assertPlaceholder($response, 50, 38);
    }

    #[Test]
    public function preferredLockStrategyIsUsedAlthoughItCannotBeAskedWithoutWaiting(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['locking']['strategies'][SemaphoreLockStrategy::class]['priority'] = 100;

        [$response] = $this->request(self::VARIANT);

        self::assertSame(200, $response->getStatusCode());
        self::assertFileExists(Environment::getPublicPath() . self::VARIANT);
        self::assertCount(1, (array) glob(Environment::getVarPath() . '/lock/sem_*'));
    }

    #[Test]
    public function missingSettingsAreNotWrittenToTheConfigurationFile(): void
    {
        $this->configure([]);
        $settings = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize'];
        unset($settings['pendingVariantWaitTime'], $settings['pendingVariantFallback'], $settings['pendingVariantColor']);
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize'] = $settings;
        $this->holdLock(self::VARIANT, 6000);

        [$response] = $this->request(self::VARIANT);

        $this->assertPlaceholder($response, 50, 38);
        self::assertSame($settings, $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize']);
    }

    private function assertPlaceholderAndVariantHaveTheSameSize(string $path): void
    {
        $this->configure(['pendingVariantWaitTime' => '0']);
        $this->holdLock($path, 6000);
        [$placeholder] = $this->request($path);
        $this->releaseLock();
        [$response] = $this->request($path);

        self::assertSame(200, $response->getStatusCode());
        $size = getimagesize(Environment::getPublicPath() . $path);
        self::assertIsArray($size);
        $this->assertPlaceholder($placeholder, $size[0], $size[1]);
    }

    /**
     * @param string $color Red, green, blue and opacity of every pixel
     */
    private function assertPlaceholder(ResponseInterface $response, int $width, int $height, string $color = self::TRANSPARENT): void
    {
        $body = (string) $response->getBody();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('image/png', $response->getHeaderLine('Content-Type'));
        self::assertSame((string) strlen($body), $response->getHeaderLine('Content-Length'));
        self::assertSame(self::NOT_STORED, $response->getHeaderLine('Cache-Control'));
        self::assertSame('2', $response->getHeaderLine('Retry-After'));
        self::assertFalse($response->hasHeader('ETag'));
        self::assertFalse($response->hasHeader('Last-Modified'));

        $image = new Imagick();
        $image->readImageBlob($body, 'placeholder.png');

        self::assertSame($width . ' x ' . $height, $image->getImageWidth() . ' x ' . $image->getImageHeight());
        self::assertSame(1, $image->getImageColors());

        $pixel = $image->getImagePixelColor($width - 1, $height - 1)->getColor(2);
        self::assertSame($color, implode(' ', [$pixel['r'], $pixel['g'], $pixel['b'], $pixel['a']]));
    }

    /**
     * @param array<string, string> $settings
     */
    private function configure(array $settings): void
    {
        // Complete settings: TYPO3 writes incomplete ones to the configuration
        // file of the instance, where the next test would read them.
        $defaults = $this->get(ExtensionConfiguration::class)->get('nr_image_optimize');
        self::assertIsArray($defaults);

        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_image_optimize'] = [...$defaults, ...$settings];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{ResponseInterface, float} The response and the seconds it took
     */
    private function request(string $path, array $headers = []): array
    {
        $request = $this->signedVariantRequest($path);

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $start    = hrtime(true);
        $response = $this->get(Processor::class)->generateAndSend($request);

        return [$response, (hrtime(true) - $start) / 1e9];
    }

    /**
     * Start a process that holds the lock of a variant, and wait until it has it.
     *
     * @param string $path         URL-decoded path of the variant
     * @param int    $milliseconds Time after which the lock is free; the variant is written at half of it
     * @param string $content      Content of the variant, empty to write none
     */
    private function holdLock(string $path, int $milliseconds, string $content = '', int $extraMilliseconds = 0): void
    {
        $variant = '';

        if ($content !== '') {
            $variant = Environment::getPublicPath() . $path;
            mkdir(dirname($variant), 0o777, true);
        }

        $pipes   = [];
        $process = proc_open( // nosemgrep: netresearch.php.lang.security.exec-use.exec-use -- argument array without a shell; the values are made by this test
            [
                PHP_BINARY,
                '-r',
                self::LOCK_HOLDER . 'usleep(' . $extraMilliseconds . ' * 1000);',
                $this->lockFile($path),
                (string) $milliseconds,
                $variant,
                $content,
            ],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        self::assertSame("locked\n", fgets($pipes[1]));

        $this->lockHolder       = $process;
        $this->lockHolderOutput = $pipes[1];
    }

    /**
     * The file that the FileLockStrategy of the processor locks for a variant.
     */
    private function lockFile(string $path): string
    {
        $processor = $this->get(Processor::class);
        $locker    = (new ReflectionMethod($processor, 'getLocker'))->invoke($processor, $path . '-process');
        self::assertInstanceOf(FileLockStrategy::class, $locker);

        $file = (new ReflectionProperty($locker, 'filePath'))->getValue($locker);
        self::assertIsString($file);

        return $file;
    }

    private function releaseLock(): void
    {
        self::assertNotNull($this->lockHolder);
        self::assertNotNull($this->lockHolderOutput);

        proc_terminate($this->lockHolder);
        // The end of the output is the end of the process and of its lock.
        fgets($this->lockHolderOutput);
        fclose($this->lockHolderOutput);
        proc_close($this->lockHolder);
        $this->lockHolder = null;
    }

    private function provideOriginal(string $path): void
    {
        $file = Environment::getPublicPath() . $path;

        if (!file_exists(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }

        copy(Environment::getPublicPath() . '/fileadmin/test-image.png', $file);
    }

    private function createImage(string $path, int $width, int $height): void
    {
        $image = new Imagick();
        $image->newImage($width, $height, 'red', pathinfo($path, PATHINFO_EXTENSION));
        $image->writeImage(Environment::getPublicPath() . $path);
    }
}

<?php

/**
 * This file is part of the package netresearch/nr-image-optimize.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\NrImageOptimize\Tests\Unit;

use Netresearch\NrImageOptimize\Service\VariantUrlSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sends requests through the Processor, each in its own process, and checks
 * which ones may create a variant.
 *
 * @covers \Netresearch\NrImageOptimize\Processor
 */
class ProcessorAccessTest extends TestCase
{
    private const SKIP_FLAGS = 'skipWebP=1&skipAvif=1';

    private string $workDirectory;

    private string $publicPath;

    protected function setUp(): void
    {
        foreach (['/usr/bin/jpegoptim', '/usr/bin/optipng', '/usr/bin/gifsicle'] as $tool) {
            if (!file_exists($tool)) {
                self::markTestSkipped($tool . ' is required by the Processor');
            }
        }

        $this->workDirectory = sys_get_temp_dir() . '/nr_image_optimize_' . bin2hex(random_bytes(6));
        $this->publicPath    = $this->workDirectory . '/public';

        foreach (['fileadmin', 'protected', 'processed'] as $directory) {
            mkdir($this->publicPath . '/' . $directory, 0777, true);
        }

        mkdir($this->workDirectory . '/var/lock', 0777, true);

        $image = imagecreatetruecolor(400, 300);
        self::assertNotFalse($image);

        foreach (['/fileadmin/a.jpg', '/protected/secret.jpg', '/../outside.jpg'] as $file) {
            imagejpeg($image, $this->publicPath . $file);
        }

        imagejpeg($image, $this->publicPath . '/fileadmin/pic.txt');
        imagepng($image, $this->publicPath . '/fileadmin/png-as.jpg');

        mkdir($this->workDirectory . '/shared');
        imagejpeg($image, $this->workDirectory . '/shared/s.jpg');
        symlink($this->workDirectory . '/shared', $this->publicPath . '/linked');
        symlink($this->workDirectory . '/shared', $this->publicPath . '/protected/escape');

        file_put_contents($this->publicPath . '/fileadmin/note.jpg', 'This is no image');
        file_put_contents($this->publicPath . '/fileadmin/data.txt', 'This is no image either');
    }

    protected function tearDown(): void
    {
        if (isset($this->workDirectory)) {
            exec('rm -rf ' . escapeshellarg($this->workDirectory));
        }
    }

    public function testSignedRequestCreatesTheVariant(): void
    {
        $path = '/processed/fileadmin/a.w100h0m0q80.jpg';

        self::assertSame(200, $this->request($path, true));
        self::assertFileExists($this->publicPath . $path);
    }

    public function testSourceBelowASymlinkedDirectoryCreatesTheVariant(): void
    {
        $path = '/processed/linked/s.w100h0m0q80.jpg';

        self::assertSame(200, $this->request($path, true));
        self::assertFileExists($this->publicPath . $path);
    }

    /**
     * @return array<string, array{string, bool, int, bool}>
     */
    public static function refusedRequests(): array
    {
        return [
            'no signature'                                       => ['/processed/fileadmin/a.w100h0m0q80.jpg', false, 403, false],
            'NUL byte in the path'                               => ['/processed/fileadmin/a%00b.w100h0m0q80.jpg', false, 400, false],
            'parent directory in the path'                       => ['/processed/../outside.w100h0m0q80.jpg', true, 400, false],
            'source of a non-public storage'                     => ['/processed/protected/secret.w100h0m0q80.jpg', true, 404, false],
            'image under an extension of no image type'          => ['/processed/fileadmin/pic.w100h0m0q80.txt', true, 400, false],
            'image of another type than its extension'           => ['/processed/fileadmin/png-as.w100h0m0q80.jpg', true, 400, false],
            'source that is no image'                            => ['/processed/fileadmin/note.w100h0m0q80.jpg', true, 400, false],
            'extension of no image type'                         => ['/processed/fileadmin/data.w100h0m0q80.txt', true, 400, false],
            'source below a symlink inside a non-public storage' => ['/processed/protected/escape/s.w100h0m0q80.jpg', true, 404, false],
            'source that does not exist'                         => ['/processed/fileadmin/none.w100h0m0q80.jpg', true, 404, false],
            'storages that cannot be read'                       => ['/processed/fileadmin/a.w100h0m0q80.jpg', true, 503, true],
        ];
    }

    #[DataProvider('refusedRequests')]
    public function testRefusedRequestCreatesNoVariant(string $path, bool $sign, int $status, bool $failStorages): void
    {
        self::assertSame($status, $this->request($path, $sign, $failStorages));
        self::assertFileDoesNotExist($this->publicPath . $path);
    }

    public function testSignatureOfAnotherVariantIsRefused(): void
    {
        $other = '/processed/fileadmin/a.w100h0m0q80.jpg';
        $path  = '/processed/fileadmin/a.w999h0m0q80.jpg';

        self::assertSame(403, $this->request($path, false, false, 'sig=' . $this->sign($other)));
        self::assertFileDoesNotExist($this->publicPath . $path);
    }

    private function request(string $path, bool $sign, bool $failStorages = false, string $extraQuery = ''): int
    {
        $query = $extraQuery === '' ? self::SKIP_FLAGS : $extraQuery . '&' . self::SKIP_FLAGS;

        $process = proc_open(
            [
                PHP_BINARY,
                __DIR__ . '/Fixtures/processor-case.php',
                $this->publicPath,
                $path,
                $query,
                $sign ? '1' : '0',
                $failStorages ? '1' : '0',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        self::assertIsResource($process);

        stream_get_contents($pipes[1]);
        $errorOutput = (string) stream_get_contents($pipes[2]);
        proc_close($process);

        $lines = array_values(array_filter(explode("\n", trim($errorOutput))));
        $last  = (array) json_decode((string) end($lines), true);

        self::assertArrayHasKey('status', $last, $errorOutput);

        return (int) $last['status'];
    }

    private function sign(string $path): string
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'processor-case-key';

        return (new VariantUrlSigner())->sign($path);
    }
}

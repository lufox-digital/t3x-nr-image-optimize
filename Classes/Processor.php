<?php

/**
 * This file is part of the package netresearch/nr-image-optimize.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\NrImageOptimize;

use GuzzleHttp\Psr7\Query;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Netresearch\NrImageOptimize\Service\VariantUrlSigner;
use Psr\Http\Message\RequestInterface;
use Throwable;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Locking\Exception\LockCreateException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\HttpUtility;

class Processor
{
    /**
     * Extensions a variant URL may carry, with the image types a source file
     * of that extension must have.
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED_EXTENSIONS = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif'],
        'bmp'  => ['image/bmp', 'image/x-ms-bmp'],
        'tif'  => ['image/tiff'],
        'tiff' => ['image/tiff'],
    ];

    private RequestInterface $request;

    private string $variantUrl;

    private readonly ImageManager $imageManager;

    private ImageInterface $image;

    private ?int $targetWidth = null;

    private ?int $targetHeight = null;

    private int $targetQuality = 80;

    private int $processingMode;

    private string $pathOriginal;

    private string $pathVariant;

    private string $extension;

    public function __construct()
    {
        $this->checkRequirements();
        $this->imageManager = new ImageManager(
            new Driver()
        );
    }

    public function setRequest(RequestInterface $request): void
    {
        $this->request = $request;
    }

    private function checkRequirements(): void
    {
        if (!file_exists('/usr/bin/jpegoptim')) {
            header(HttpUtility::HTTP_STATUS_500);
            exit('jpegoptim is not installed');
        }

        if (!file_exists('/usr/bin/optipng')) {
            header(HttpUtility::HTTP_STATUS_500);
            exit('optipng is not installed');
        }

        if (!file_exists('/usr/bin/gifsicle')) {
            header(HttpUtility::HTTP_STATUS_500);
            exit('gifsicle is not installed');
        }
    }

    /**
     * Derive paths and processing parameters from the variant URL.
     *
     * Returns false when the URL is not a variant URL: it does not match the
     * pattern, it contains a NUL byte, its path contains a parent directory segment, or its extension
     * is not one of ALLOWED_EXTENSIONS.
     */
    private function gatherInformationBasedOnUrl(): bool
    {
        $information = [];

        if (
            str_contains($this->variantUrl, "\0")
            || preg_match(
                '/^(\/processed\/)(.*)\.([0-9whqm]+)\.([a-zA-Z0-9]{1,4})$/',
                $this->variantUrl,
                $information
            ) !== 1
            || preg_match('#(^|/)\.\.(/|$)#', $information[2]) === 1
            || !array_key_exists(strtolower($information[4]), self::ALLOWED_EXTENSIONS)
        ) {
            return false;
        }

        $basePath = Environment::getPublicPath();

        $this->pathVariant  = $basePath . $this->variantUrl;
        $this->pathOriginal = $basePath . '/' . $information[2] . '.' . $information[4];
        $this->extension    = strtolower($information[4]);

        if ($this->extension === 'jpeg') {
            $this->extension = 'jpg';
        }

        $this->targetWidth    = $this->getValueFromMode('w', $information[3]);
        $this->targetHeight   = $this->getValueFromMode('h', $information[3]);
        $this->targetQuality  = $this->getValueFromMode('q', $information[3]) ?? 100;
        $this->processingMode = $this->getValueFromMode('m', $information[3]) ?? 0;

        return true;
    }

    private function getValueFromMode(string $what, string $mode): ?int
    {
        if ($mode === '') {
            return null;
        }

        $modeMatch = [];

        if (preg_match_all('/([hwqm]{1})(\d+)/', $mode, $modeMatch)) {
            $key = array_search($what, $modeMatch[1], true);
            if ($key === false) {
                return null;
            }

            return (int) $modeMatch[2][$key];
        }

        return null;
    }

    private function loadOriginal(): void
    {
        $locker = $this->getLocker($this->pathOriginal . '-read');

        $count = 0;

        while ($locker->acquire() === false) {
            usleep(100000);
            ++$count;
            if ($count === 10) {
                header(HttpUtility::HTTP_STATUS_503);
                echo 'Image is currently being processed';
                exit;
            }
        }

        $this->image = $this->imageManager->read($this->pathOriginal);
        $locker->release();
    }

    private function calculateTargetDimensions(): void
    {
        $aspectRatio = $this->image->width() / $this->image->height();

        if ($this->targetHeight == null) {
            $this->targetHeight = (int) round($this->targetWidth / $aspectRatio, 0);
        }

        if ($this->targetWidth == null) {
            $this->targetWidth = (int) round($this->targetHeight * $aspectRatio, 0);
        }
    }

    private function isWebpImage(): bool
    {
        return $this->extension === 'webp';
    }

    private function isAvifImage(): bool
    {
        return $this->extension === 'avif';
    }

    private function getQueryValue(string $key): mixed
    {
        $query = Query::parse($this->request->getUri()->getQuery());

        return $query[$key] ?? null;
    }

    private function skipWebPCreation(): bool
    {
        return (bool) $this->getQueryValue('skipWebP');
    }

    private function skipAvifCreation(): bool
    {
        return (bool) $this->getQueryValue('skipAvif');
    }

    private function generateWebpVariant(): void
    {
        $this->image->toWebp($this->targetQuality);
        $this->image->save($this->pathVariant . '.webp');
    }

    private function generateAvifVariant(): void
    {
        $this->image->toAvif($this->targetQuality);
        $this->image->save($this->pathVariant . '.avif');
    }

    private function output(): void
    {
        if ($this->hasVariantFor('avif')) {
            header('Content-Type: image/avif');
            echo file_get_contents($this->pathVariant . '.avif');

            return;
        }

        if ($this->hasVariantFor('webp')) {
            header('Content-Type: image/webp');
            echo file_get_contents($this->pathVariant . '.webp');

            return;
        }

        header('Content-Type: ' . $this->image->origin()->mimetype());
        echo $this->image->encodeByExtension($this->extension, $this->targetQuality)->toString();
    }

    public function generateAndSend(): void
    {
        $this->variantUrl = urldecode($this->request->getUri()->getPath());

        $this->rejectUnlessVariantRequestIsAllowed();

        $locker = $this->getLocker($this->variantUrl . '-process');

        $lockCount = 0;
        while ($locker->acquire() === false) {
            usleep(100000);
            ++$lockCount;
            if ($lockCount === 10) {
                header(HttpUtility::HTTP_STATUS_503);
                echo 'Image is currently being processed';
                exit;
            }
        }

        $this->loadOriginal();
        $this->calculateTargetDimensions();
        $this->processImage();

        $dir = dirname($this->pathVariant);

        if (is_dir($dir) === false) {
            mkdir($dir, 0775, true);
        }

        $this->image->save($this->pathVariant, $this->targetQuality);

        if ($this->isWebpImage() === false && $this->skipWebPCreation() === false) {
            $this->generateWebpVariant();
        }

        if ($this->isAvifImage() === false && $this->skipAvifCreation() === false) {
            $this->generateAvifVariant();
        }

        $this->output();

        $locker->release();
    }

    private function processImage(): void
    {
        match ($this->processingMode) {
            1 => $this->image->scale(
                $this->targetWidth,
                $this->targetHeight
            ),
            default => $this->image->cover(
                $this->targetWidth,
                $this->targetHeight
            ),
        };
    }

    /**
     * Answer with an error status and stop unless the request may create a variant.
     *
     * 400: not a variant URL, or the source is not an image of a supported type.
     * 404: the source does not exist or belongs to
     *      a non-public Local FAL storage (the same answer, so it does not reveal which).
     * 403: the URL carries no valid signature.
     * 503: the FAL storages cannot be read, so it is unknown what is public.
     */
    private function rejectUnlessVariantRequestIsAllowed(): void
    {
        if (!$this->gatherInformationBasedOnUrl()) {
            header(HttpUtility::HTTP_STATUS_400);
            exit;
        }

        $nonPublicRoots = $this->getNonPublicStorageRoots();

        if ($nonPublicRoots === null) {
            header(HttpUtility::HTTP_STATUS_503);
            exit;
        }

        // The source path starts with the public path and holds no parent directory
        // segment, so it is inside the public path by construction. A directory
        // below it may be a symlink to a shared location, which is allowed. The
        // source is checked against the storage roots as requested and as resolved,
        // so a symlink into a non-public storage and a symlink out of one both count.
        $resolvedOriginal = realpath($this->pathOriginal);

        if (
            $resolvedOriginal === false
            || !is_file($resolvedOriginal)
            || $this->isWithin($resolvedOriginal, $nonPublicRoots)
            || $this->isWithin($this->pathOriginal, $nonPublicRoots)
        ) {
            header(HttpUtility::HTTP_STATUS_404);
            exit;
        }

        if (!$this->isSigned()) {
            header(HttpUtility::HTTP_STATUS_403);
            exit;
        }

        if (!$this->hasSupportedImageContent($resolvedOriginal)) {
            header(HttpUtility::HTTP_STATUS_400);
            exit;
        }
    }

    private function isSigned(): bool
    {
        $query     = Query::parse($this->request->getUri()->getQuery());
        $signature = $query[VariantUrlSigner::QUERY_PARAMETER] ?? null;

        return is_string($signature)
            && (new VariantUrlSigner())->isValid($this->variantUrl, $signature);
    }

    /**
     * Whether the content of the file is an image of the type its extension names.
     */
    private function hasSupportedImageContent(string $path): bool
    {
        $info = getimagesize($path);

        if ($info === false) {
            return false;
        }

        $extension = array_key_exists($this->extension, self::ALLOWED_EXTENSIONS)
            ? $this->extension
            : 'jpg';

        return in_array($info['mime'], self::ALLOWED_EXTENSIONS[$extension], true);
    }

    /**
     * Base paths of the Local FAL storages that are not public, as configured
     * and as resolved through symlinks.
     *
     * Returns null when the storages cannot be read.
     *
     * @return list<string>|null
     */
    private function getNonPublicStorageRoots(): ?array
    {
        try {
            $storages = GeneralUtility::makeInstance(StorageRepository::class)->findAll();
        } catch (Throwable) {
            return null;
        }

        $roots = [];

        foreach ($storages as $storage) {
            if ($storage->isPublic()) {
                continue;
            }

            if ($storage->getDriverType() !== 'Local') {
                continue;
            }

            $configuration = $storage->getConfiguration();
            $basePath      = (string) ($configuration['basePath'] ?? '');

            if ($basePath === '') {
                continue;
            }

            if (($configuration['pathType'] ?? 'relative') === 'relative') {
                $basePath = Environment::getPublicPath() . '/' . ltrim($basePath, '/');
            }

            $roots[] = rtrim($basePath, '/');

            $resolved = realpath($basePath);

            if ($resolved !== false) {
                $roots[] = $resolved;
            }
        }

        return $roots;
    }

    /**
     * @param list<string> $roots
     */
    private function isWithin(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            if ($path === $root || str_starts_with($path, rtrim($root, '/') . '/')) {
                return true;
            }
        }

        return false;
    }

    private function hasVariantFor(string $variant): bool
    {
        return file_exists($this->pathVariant . '.' . $variant);
    }

    /**
     * @param string $key
     *
     * @return LockingStrategyInterface
     *
     * @throws LockCreateException
     */
    public function getLocker(string $key): LockingStrategyInterface
    {
        $lockFactory = GeneralUtility::makeInstance(LockFactory::class);

        return $lockFactory->createLocker('nr_image_optimize-' . md5($key));
    }
}

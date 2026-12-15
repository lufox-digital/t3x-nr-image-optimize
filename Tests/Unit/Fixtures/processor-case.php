<?php

/**
 * This file is part of the package netresearch/nr-image-optimize.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

/*
 * Runs one request through the Processor in its own process, because the
 * processor ends every request with exit.
 *
 * Arguments: <public path> <request path> <query string> <sign: 1|0> <fail storages: 1|0>
 * The last line on stderr is a JSON object with the HTTP status.
 */

use GuzzleHttp\Psr7\ServerRequest;
use Netresearch\NrImageOptimize\Processor;
use Netresearch\NrImageOptimize\Service\VariantUrlSigner;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

require_once dirname(__DIR__, 3) . '/.build/vendor/autoload.php';

[, $publicPath, $path, $query, $sign, $failStorages] = $argv;

Environment::initialize(
    new ApplicationContext('Testing'),
    true,
    true,
    dirname($publicPath),
    $publicPath,
    dirname($publicPath) . '/var',
    dirname($publicPath) . '/config',
    'processor-case.php',
    'UNIX'
);

$GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']         = 'processor-case-key';
$GLOBALS['TYPO3_CONF_VARS']['SYS']['locking']['strategies'] = [];

$storages = new class($failStorages === '1') extends StorageRepository {
    public function __construct(private readonly bool $fail)
    {
    }

    public function findAll(): array
    {
        if ($this->fail) {
            throw new RuntimeException('Storages cannot be read');
        }

        return [
            new class {
                public function isPublic(): bool
                {
                    return false;
                }

                public function getDriverType(): string
                {
                    return 'Local';
                }

                /**
                 * @return array<string, string>
                 */
                public function getConfiguration(): array
                {
                    return ['basePath' => 'protected/', 'pathType' => 'relative'];
                }
            },
        ];
    }
};

GeneralUtility::addInstance(StorageRepository::class, $storages);

if ($sign === '1') {
    $query = VariantUrlSigner::QUERY_PARAMETER . '=' . (new VariantUrlSigner())->sign($path) . '&' . $query;
}

register_shutdown_function(static function (): void {
    $status = http_response_code();

    fwrite(STDERR, json_encode(['status' => $status === false ? 200 : $status]) . "\n");
});

$processor = new Processor();
$processor->setRequest(new ServerRequest('GET', 'http://localhost' . $path . '?' . $query));

ob_start();
$processor->generateAndSend();

<?php

/**
 * This file is part of the package netresearch/nr-image-optimize.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\NrImageOptimize\Tests\Unit\Service;

use Netresearch\NrImageOptimize\Service\VariantUrlSigner;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Netresearch\NrImageOptimize\Service\VariantUrlSigner
 */
class VariantUrlSignerTest extends TestCase
{
    private const PATH = '/processed/fileadmin/a.w800h0m0q75.jpg';

    protected function setUp(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'test-encryption-key';
    }

    public function testSignatureOfTheSamePathIsValid(): void
    {
        $signer = new VariantUrlSigner();

        self::assertTrue($signer->isValid(self::PATH, $signer->sign(self::PATH)));
    }

    public function testSignatureOfAnotherPathIsInvalid(): void
    {
        $signer = new VariantUrlSigner();

        self::assertFalse($signer->isValid('/processed/fileadmin/a.w9999h0m0q75.jpg', $signer->sign(self::PATH)));
    }

    public function testSignatureIssuedWithAnotherEncryptionKeyIsInvalid(): void
    {
        $signer    = new VariantUrlSigner();
        $signature = $signer->sign(self::PATH);

        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'another-key';

        self::assertFalse($signer->isValid(self::PATH, $signature));
    }

    public function testEmptySignatureIsInvalid(): void
    {
        self::assertFalse((new VariantUrlSigner())->isValid(self::PATH, ''));
    }

    public function testNoSignatureIsIssuedOrAcceptedWithoutEncryptionKey(): void
    {
        $signer    = new VariantUrlSigner();
        $signature = $signer->sign(self::PATH);

        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = '';

        self::assertSame('', $signer->sign(self::PATH));
        self::assertFalse($signer->isValid(self::PATH, $signature));
    }
}

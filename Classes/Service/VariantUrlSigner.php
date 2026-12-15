<?php

/**
 * This file is part of the package netresearch/nr-image-optimize.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\NrImageOptimize\Service;

use function hash_equals;
use function hash_hmac;
use function is_array;
use function is_string;

/**
 * Signs and verifies the variant path of a "/processed/" URL.
 *
 * The processor creates a variant only when its URL carries a valid
 * signature, so the variants that can be created on demand are the ones the
 * installation's own templates rendered (SourceSetViewHelper signs the
 * "/processed/" URLs it builds).
 *
 * The signature is an HMAC over the URL-decoded variant path (source path,
 * mode string and extension), keyed with the installation's encryption key
 * plus a secret specific to this purpose. The skipWebP and skipAvif query
 * flags are not signed. Adding them to a signed URL reduces the work, and
 * removing them from a URL rendered with them makes the processor create the
 * WebP and AVIF variants that the template asked to skip.
 *
 * Changing the encryption key invalidates every signature, so pages have to
 * be rendered again (cache flush) afterwards.
 */
final class VariantUrlSigner
{
    /**
     * Name of the query parameter that carries the signature.
     */
    public const QUERY_PARAMETER = 'sig';

    /**
     * Purpose-specific secret mixed into the HMAC key, so a signature issued
     * here does not validate for another use of the encryption key.
     */
    private const ADDITIONAL_SECRET = 'nr_image_optimize:processed-variant-url';

    /**
     * Return the signature for a URL-decoded variant path.
     *
     * Returns an empty string when the installation has no encryption key:
     * the HMAC key would then consist of the public secret alone, so no
     * signature is issued and isValid() accepts none.
     *
     * @param string $variantPath URL-decoded path, e.g. "/processed/fileadmin/a.w800h0m0q75.jpg"
     *
     * @return string Hex-encoded HMAC, or '' when no encryption key is configured
     */
    public function sign(string $variantPath): string
    {
        $encryptionKey = $this->getEncryptionKey();

        if ($encryptionKey === '') {
            return '';
        }

        return hash_hmac('sha256', $variantPath, $encryptionKey . self::ADDITIONAL_SECRET);
    }

    /**
     * Whether the signature is valid for the URL-decoded variant path.
     *
     * @param string $variantPath URL-decoded path as received by the processor
     * @param string $signature   Value of the QUERY_PARAMETER query parameter
     *
     * @return bool True only for a non-empty signature issued by sign() with the current encryption key
     */
    public function isValid(string $variantPath, string $signature): bool
    {
        if ($signature === '') {
            return false;
        }

        $expected = $this->sign($variantPath);

        if ($expected === '') {
            return false;
        }

        return hash_equals($expected, $signature);
    }

    /**
     * The configured TYPO3 encryption key, or '' when none is set.
     */
    private function getEncryptionKey(): string
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $system        = is_array($configuration) ? ($configuration['SYS'] ?? null) : null;
        $key           = is_array($system) ? ($system['encryptionKey'] ?? null) : null;

        return is_string($key) ? $key : '';
    }
}

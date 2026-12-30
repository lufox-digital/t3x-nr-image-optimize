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

namespace Netresearch\NrImageOptimize\Tests\Unit\Documentation;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function explode;
use function file_get_contents;
use function in_array;
use function ltrim;
use function preg_match;
use function preg_match_all;
use function str_starts_with;
use function strtr;

/**
 * Applies the expressions of the shipped Apache and nginx rules to example
 * requests. It evaluates the few directives the rules consist of and does not
 * prove that a real server accepts the files; Tests/E2E runs the Apache rules.
 */
#[CoversNothing]
final class NegotiationRulesTest extends TestCase
{
    private const RULES_DIRECTORY = __DIR__ . '/../../../Documentation/Configuration/';

    private const CHROME = 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8';

    /**
     * @param list<string> $sidecars Suffixes of the sidecars on disk
     */
    #[Test]
    #[DataProvider('requestProvider')]
    public function apacheRulesSelectTheFile(string $uri, string $accept, array $sidecars, string $expectedSuffix): void
    {
        self::assertSame($expectedSuffix, $this->apacheSuffix($uri, $accept, $sidecars));
    }

    /**
     * @param list<string> $sidecars Suffixes of the sidecars on disk
     */
    #[Test]
    #[DataProvider('requestProvider')]
    public function nginxRulesSelectTheFile(string $uri, string $accept, array $sidecars, string $expectedSuffix): void
    {
        self::assertSame($expectedSuffix, $this->nginxSuffix($uri, $accept, $sidecars));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: list<string>, 3: string}>
     */
    public static function requestProvider(): iterable
    {
        $uri  = '/processed/fileadmin/a.w100h0m0q75.jpg';
        $both = ['.avif', '.webp'];

        yield 'AVIF before WebP' => [$uri, self::CHROME, $both, '.avif'];
        yield 'WebP when there is no AVIF file' => [$uri, self::CHROME, ['.webp'], '.webp'];
        yield 'original when there is no sidecar' => [$uri, self::CHROME, [], ''];
        yield 'WebP for a client without AVIF' => [$uri, 'image/webp,image/png,*/*;q=0.8', $both, '.webp'];
        yield 'original for a client without both' => [$uri, 'image/png,image/*;q=0.8,*/*;q=0.5', $both, ''];
        yield 'original for a client that names no format' => [$uri, '*/*', $both, ''];
        yield 'original without an Accept header' => [$uri, '', $both, ''];
        yield 'q=0 refuses AVIF' => [$uri, 'image/avif;q=0,image/webp', $both, '.webp'];
        yield 'q=0.0 refuses with spaces' => [$uri, 'image/webp;q=0.000, image/avif; q=0.0', $both, ''];
        yield 'q=0 after another parameter refuses' => [$uri, 'image/avif;level=1;q=0', $both, ''];
        yield 'q=0.05 accepts' => [$uri, 'image/avif;q=0.05', $both, '.avif'];
        yield 'media types ignore case' => [$uri, 'IMAGE/AVIF', $both, '.avif'];
        yield 'image/avif-sequence is another type' => [$uri, 'image/avif-sequence', $both, ''];
        yield 'extension ignores case' => ['/processed/fileadmin/a.w100h0m0q75.PNG', self::CHROME, $both, '.avif'];
        yield 'WebP source' => ['/processed/fileadmin/a.w100h0m0q75.webp', self::CHROME, ['.avif'], '.avif'];
        yield 'AVIF source stays AVIF' => ['/processed/fileadmin/a.w100h0m0q75.avif', self::CHROME, ['.webp'], ''];
        yield 'outside of /processed/' => ['/fileadmin/a.jpg', self::CHROME, $both, ''];
    }

    #[Test]
    public function bothRulesSendVaryAndTheContentTypes(): void
    {
        $apache = $this->readRules('_negotiation-apache.conf');
        $nginx  = $this->readRules('_negotiation-nginx.conf');

        self::assertMatchesRegularExpression('/^\s*Header merge Vary Accept$/m', $apache);
        self::assertMatchesRegularExpression('/^\s*AddType image\/avif \.avif$/m', $apache);
        self::assertMatchesRegularExpression('/^\s*AddType image\/webp \.webp$/m', $apache);
        self::assertMatchesRegularExpression('/^\s*add_header Vary Accept;$/m', $nginx);
        self::assertMatchesRegularExpression('/^\s*image\/avif avif;$/m', $nginx);
        self::assertMatchesRegularExpression('/^\s*image\/webp webp;$/m', $nginx);
    }

    /**
     * The first RewriteRule whose conditions hold names the suffix.
     *
     * @param list<string> $sidecars
     */
    private function apacheSuffix(string $uri, string $accept, array $sidecars): string
    {
        $count = preg_match_all(
            '/RewriteCond %\{HTTP_ACCEPT\} "(.+)" \[NC\]\s+'
            . 'RewriteCond %\{REQUEST_FILENAME\}(\.\w+) -s\s+'
            . 'RewriteRule "(.+)" "%\{REQUEST_URI\}(\.\w+)" \[NC,L\]/',
            $this->readRules('_negotiation-apache.conf'),
            $rules,
            PREG_SET_ORDER,
        );
        self::assertSame(2, $count);

        foreach ($rules as [, $acceptPattern, $fileSuffix, $uriPattern, $targetSuffix]) {
            // In .htaccess the pattern sees the path without the leading slash.
            if (preg_match('~' . $uriPattern . '~i', ltrim($uri, '/')) === 1
                && preg_match('~' . $acceptPattern . '~i', $accept) === 1
                && in_array($fileSuffix, $sidecars, true)
            ) {
                return $targetSuffix;
            }
        }

        return '';
    }

    /**
     * The first file of try_files that is on disk names the suffix.
     *
     * @param list<string> $sidecars
     */
    private function nginxSuffix(string $uri, string $accept, array $sidecars): string
    {
        $rules = $this->readRules('_negotiation-nginx.conf');

        self::assertSame(1, preg_match('/^location ~\* "(.+)" \{$/m', $rules, $location));
        self::assertSame(1, preg_match('/^\s*try_files (.+) \S+;$/m', $rules, $tryFiles));
        self::assertSame(2, preg_match_all(
            '/^map \$http_accept (\$\w+) \{\s+default "(.+)";\s+"~\*(.+)" "(.+)";\s+\}/m',
            $rules,
            $maps,
            PREG_SET_ORDER,
        ));

        if (preg_match('~' . $location[1] . '~i', $uri) !== 1) {
            return '';
        }

        $variables = ['$uri' => ''];

        foreach ($maps as [, $variable, $default, $pattern, $value]) {
            $variables[$variable] = $default;

            if (preg_match('~' . $pattern . '~i', $accept) === 1) {
                $variables[$variable] = $value;
            }
        }

        foreach (explode(' ', $tryFiles[1]) as $file) {
            self::assertTrue(str_starts_with($file, '$uri'));

            $suffix = strtr($file, $variables);

            if ($suffix === '' || in_array($suffix, $sidecars, true)) {
                return $suffix;
            }
        }

        self::fail('try_files does not name the original file');
    }

    private function readRules(string $file): string
    {
        $rules = file_get_contents(self::RULES_DIRECTORY . $file);
        self::assertIsString($rules);

        return $rules;
    }
}

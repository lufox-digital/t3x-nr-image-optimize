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

namespace Netresearch\NrImageOptimize\Tests\Functional\Templates;

use DOMDocument;
use DOMXPath;
use Netresearch\NrImageOptimize\Controller\MaintenanceController;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Extbase\Mvc\ExtbaseRequestParameters;
use TYPO3\CMS\Extbase\Mvc\Request;
use TYPO3\CMS\Fluid\Core\Rendering\RenderingContextFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use TYPO3Fluid\Fluid\View\TemplateView;

/**
 * Renders the content section of the system requirements view.
 */
#[CoversNothing]
final class SystemRequirementsTemplateTest extends FunctionalTestCase
{
    /**
     * An ImageMagick message with a long path, plus characters that HTML escapes.
     */
    private const DETAILS = 'UnableToOpenModuleFile "/usr/lib/x86_64-linux-gnu/ImageMagick-7.1.1/modules-Q16HDRI/coders/heic.la": <b>No such file</b> & directory @ warning/module.c/GetMagickModulePath/824';

    protected array $testExtensionsToLoad = [
        'netresearch/nr-image-optimize',
    ];

    protected bool $initializeDatabase = false;

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);

        parent::tearDown();
    }

    #[Test]
    public function detailsAreShownAsTextEscapedOnce(): void
    {
        $xpath = $this->renderRequirements();

        self::assertSame(2.0, $xpath->evaluate('count(//tbody/tr/td[5])'));
        self::assertSame(self::DETAILS, $xpath->evaluate('normalize-space(//tbody/tr[1]/td[5])'));
        self::assertSame('', $xpath->evaluate('normalize-space(//tbody/tr[2]/td[5])'));
    }

    #[Test]
    public function noElementAsksForATooltip(): void
    {
        $elements = $this->renderRequirements()->query('//*[@data-bs-toggle="tooltip"] | //tbody//*[@title]');

        self::assertNotFalse($elements);
        self::assertCount(0, $elements);
    }

    /**
     * Render one item with details and one without.
     */
    private function renderRequirements(): DOMXPath
    {
        $requestParameters = (new ExtbaseRequestParameters(MaintenanceController::class))
            ->setControllerActionName('systemRequirements')
            ->setControllerName('Maintenance')
            ->setControllerExtensionName('NrImageOptimize');

        $serverRequest = (new ServerRequest('https://example.com/typo3/'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('extbase', $requestParameters);
        $serverRequest = $serverRequest->withAttribute(
            'normalizedParams',
            NormalizedParams::createFromRequest($serverRequest),
        );
        $GLOBALS['TYPO3_REQUEST'] = $serverRequest;

        $renderingContext = $this->get(RenderingContextFactory::class)->create([], new Request($serverRequest));
        $renderingContext->getTemplatePaths()->setTemplatePathAndFilename(
            __DIR__ . '/../../../Resources/Private/Templates/Maintenance/SystemRequirements.html',
        );

        $html = (new TemplateView($renderingContext))->renderSection('Content', [
            'requirements' => [
                [
                    'labelKey' => 'sysreq.imageMagickCategory',
                    'items'    => [
                        ['label' => 'with details', 'status' => 'warning', 'details' => self::DETAILS],
                        ['label' => 'without details', 'status' => 'success', 'details' => null],
                    ],
                ],
            ],
        ]);
        self::assertIsString($html);

        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NOERROR);

        return new DOMXPath($document);
    }
}

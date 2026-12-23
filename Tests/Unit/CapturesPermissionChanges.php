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

namespace Netresearch\NrImageOptimize\Tests\Unit;

use ArrayObject;
use PHPUnit\Framework\MockObject\MockObject;
use TYPO3\CMS\Core\Resource\ResourceStorage;

/**
 * Collects the values a storage double gets through setEvaluatePermissions().
 */
trait CapturesPermissionChanges
{
    /**
     * @return ArrayObject<int, bool>
     */
    private function capturePermissionChanges(ResourceStorage&MockObject $storage): ArrayObject
    {
        /** @var ArrayObject<int, bool> $captured */
        $captured = new ArrayObject();
        $storage->method('setEvaluatePermissions')
            ->willReturnCallback(static function (bool $value) use ($captured): void {
                $captured[] = $value;
            });

        return $captured;
    }
}

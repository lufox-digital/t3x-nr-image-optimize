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

namespace Netresearch\NrImageOptimize\Service;

/**
 * What a request gets while another request still creates the variant: the
 * values of the extension configuration setting "pendingVariantFallback".
 */
enum PendingVariantFallback: string
{
    case Transparent = 'transparent';
    case Color       = 'color';
    case Original    = 'original';
    case None        = 'none';
}

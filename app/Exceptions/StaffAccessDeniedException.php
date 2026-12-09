<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Custom exception thrown when an authenticated staff member tries to access
 * a card resource (loyalty card, stamp card, or voucher) that is not assigned
 * to their staff account. This replaces generic 401/403 abort calls with a
 * tailored, plain-language error page for web requests and a clean JSON 403
 * for API requests.
 */

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

class StaffAccessDeniedException extends HttpException
{
    public function __construct(?string $message = null)
    {
        parent::__construct(403, $message ?? 'Staff access denied');
    }
}

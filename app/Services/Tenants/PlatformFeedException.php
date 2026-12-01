<?php

declare(strict_types=1);

namespace App\Services\Tenants;

use RuntimeException;

/**
 * A feed call that failed. The message is written for the person using Settings (plain language, no raw response body,
 * no token, no internal detail); anything more technical goes to the log by the caller.
 */
final class PlatformFeedException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }
}

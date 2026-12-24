<?php
declare(strict_types=1);

namespace Fmb;

use RuntimeException;

/** A customer-safe, machine-readable posting or approval failure. Never carries SQL or secrets. */
final class PaymentException extends RuntimeException
{
    public const CODES = [
        'unauthorized', 'unavailable', 'invalid-mode', 'account', 'enrollment-pending',
        'insufficient', 'balance-capacity', 'posting-failed', 'schedule',
        'request-amount', 'request-recipient', 'request-unavailable', 'destination', 'account-held',
    ];

    public function __construct(public readonly string $codeName, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $codeName);
    }
}

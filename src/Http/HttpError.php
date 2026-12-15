<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

/** A request that cannot be served; becomes a JSON error response. */
final class HttpError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}

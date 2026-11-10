<?php

declare(strict_types=1);

namespace Capell\UrlManager\Exceptions;

use RuntimeException;

/**
 * Raised when a new missed URL arrives after the configured number of tracked URLs
 * is reached. It is expected under scanner traffic and is not an error to report.
 */
final class NotFoundOpportunityCapacityReachedException extends RuntimeException
{
    public static function forLimit(int $limit): self
    {
        return new self(sprintf('URL Manager already tracks %d missed URLs; new URLs are not recorded until older ones are pruned.', $limit));
    }
}

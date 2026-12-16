<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Records the warning messages.
 */
final class TestLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $warnings = [];

    /**
     * @param array<array-key, mixed> $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if ($level === 'warning') {
            $this->warnings[] = (string) $message;
        }
    }
}

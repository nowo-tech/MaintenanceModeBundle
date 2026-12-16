<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Storage;

use Nowo\MaintenanceModeBundle\Model\MaintenanceHistoryEntry;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Clock\NativeClock;

use function array_filter;
use function array_reverse;
use function array_slice;
use function array_values;
use function date_create_immutable;
use function dirname;
use function explode;
use function fclose;
use function fflush;
use function file_exists;
use function file_put_contents;
use function flock;
use function fopen;
use function ftruncate;
use function fwrite;
use function is_array;
use function is_dir;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function rewind;
use function sprintf;
use function stream_get_contents;
use function trim;

use const FILE_APPEND;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const LOCK_EX;
use const LOCK_SH;
use const LOCK_UN;

/**
 * Append-only JSONL history file.
 */
final class FilesystemMaintenanceHistoryStorage implements MaintenanceHistoryStorageInterface
{
    private readonly ClockInterface $clock;

    /**
     * @param int|null $maxAgeDays `storage.history.max_age_days` (since 1.19.0): entries older than this are removed
     *                             with each append, under an exclusive lock of the file
     */
    public function __construct(
        private readonly string $filePath,
        private readonly ?int $maxAgeDays = null,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new NativeClock();
    }

    public function append(MaintenanceHistoryEntry $entry): void
    {
        if ($this->maxAgeDays !== null) {
            $this->appendAndPrune($entry, $this->maxAgeDays);

            return;
        }

        $directory = dirname($this->filePath);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            // @codeCoverageIgnoreStart
            throw new RuntimeException(sprintf('Unable to create maintenance history directory "%s".', $directory));
            // @codeCoverageIgnoreEnd
        }

        $line = json_encode($entry->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

        if (file_put_contents($this->filePath, $line, FILE_APPEND | LOCK_EX) === false) {
            // @codeCoverageIgnoreStart
            throw new RuntimeException(sprintf('Unable to append maintenance history to "%s".', $this->filePath));
            // @codeCoverageIgnoreEnd
        }
    }

    public function list(int $limit = 50): array
    {
        if ($limit < 1) {
            return [];
        }

        if (!file_exists($this->filePath)) {
            return [];
        }

        $raw = $this->readShared();
        if ($raw === false || $raw === '') {
            return [];
        }

        $lines = array_values(array_filter(
            explode("\n", $raw),
            static fn (string $line): bool => trim($line) !== '',
        ));

        $entries = [];
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            if (!is_array($decoded)) {
                continue;
            }

            /* @var array<string, mixed> $decoded */
            $entries[] = MaintenanceHistoryEntry::fromArray($decoded);
        }

        $entries = array_reverse($entries);

        return array_slice($entries, 0, $limit);
    }

    /**
     * Rewrites the file with the entries younger than the cutoff plus the new one, holding the same exclusive lock
     * every append takes (`LOCK_EX`), so no concurrent append is lost.
     */
    private function appendAndPrune(MaintenanceHistoryEntry $entry, int $maxAgeDays): void
    {
        $directory = dirname($this->filePath);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            // @codeCoverageIgnoreStart
            throw new RuntimeException(sprintf('Unable to create maintenance history directory "%s".', $directory));
            // @codeCoverageIgnoreEnd
        }

        $handle = fopen($this->filePath, 'c+');
        if ($handle === false) {
            // @codeCoverageIgnoreStart
            throw new RuntimeException(sprintf('Unable to open maintenance history "%s".', $this->filePath));
            // @codeCoverageIgnoreEnd
        }

        try {
            flock($handle, LOCK_EX);
            $raw    = stream_get_contents($handle);
            $cutoff = $this->clock->now()->modify(sprintf('-%d days', $maxAgeDays));
            $kept   = '';
            foreach (explode("\n", is_string($raw) ? $raw : '') as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $decoded = json_decode($line, true);
                $at      = is_array($decoded) && is_string($decoded['occurred_at'] ?? null) ? date_create_immutable($decoded['occurred_at']) : false;
                if ($at !== false && $at < $cutoff) {
                    continue;
                }
                $kept .= $line . "\n";
            }
            $kept .= json_encode($entry->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $kept);
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Reads the file under a shared lock, so a retention rewrite (exclusive lock) is never seen half-written.
     */
    private function readShared(): string|false
    {
        $handle = @fopen($this->filePath, 'r');
        if ($handle === false) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        try {
            flock($handle, LOCK_SH);

            return stream_get_contents($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}

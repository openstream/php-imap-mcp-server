<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Compat;

/**
 * Remembers the last server_capabilities result per account for a day (runtime.storage_dir/capabilities).
 *
 * Used only to hide the rule tools while ManageSieve is known to be unavailable, so clients are not offered tools
 * that cannot work. Without a recent result nothing is hidden. Calling server_capabilities again refreshes it.
 */
final class CapabilityCache
{
    public const TTL_SEC = 86400;

    public function __construct(private readonly string $dir)
    {
    }

    /** @param array<string, mixed> $report */
    public function save(string $accountId, array $report, ?int $now = null): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            return; // A cache that cannot be written only means nothing is hidden.
        }
        $sieve = is_array($report['sieve'] ?? null) ? $report['sieve'] : [];
        $data = [
            'checked_at' => $now ?? time(),
            // null (check skipped) is stored as unknown, so it never hides anything.
            'sieve_ok' => is_bool($sieve['ok'] ?? null) ? $sieve['ok'] : null,
        ];
        $file = $this->file($accountId);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            return;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
        }
    }

    /** True only when a check within the last day found ManageSieve unusable. */
    public function sieveUnavailable(string $accountId, ?int $now = null): bool
    {
        $raw = @file_get_contents($this->file($accountId));
        if (!is_string($raw)) {
            return false;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_int($data['checked_at'] ?? null)) {
            return false;
        }
        $age = ($now ?? time()) - $data['checked_at'];

        return $age >= 0 && $age < self::TTL_SEC && ($data['sieve_ok'] ?? null) === false;
    }

    private function file(string $accountId): string
    {
        return $this->dir . '/' . hash('sha256', $accountId) . '.json';
    }
}

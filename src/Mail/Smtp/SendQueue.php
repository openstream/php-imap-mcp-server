<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Smtp;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Private, persistent outbox; one exclusive lock per send ID across FastCGI workers.
 * No credentials are stored. Terminal receipts retain no message body.
 */
final class SendQueue
{
    public function __construct(private readonly string $directory)
    {
    }

    /** @param array<string, mixed> $record */
    public function create(array $record): string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Outbox unavailable.');
        }
        $this->purgeExpired();
        $id = bin2hex(random_bytes(16));
        $file = @fopen($this->directory . '/' . $id . '.json', 'x+b');
        if ($file === false) {
            throw new RuntimeException('Outbox unavailable.');
        }
        try {
            chmod($this->directory . '/' . $id . '.json', 0600);
            self::write($file, $record);
        } finally {
            fclose($file);
        }

        return $id;
    }

    /** Remove expired previews; retain terminal receipts to prevent duplicate delivery. */
    public function purgeExpired(): void
    {
        $paths = glob($this->directory . '/*.json');
        foreach ($paths === false ? [] : $paths as $path) {
            try {
                $this->locked(basename($path, '.json'), static function (array $record, Closure $persist): array {
                    if (
                        ($record['status'] ?? null) === 'prepared'
                        && is_int($record['expires_at'] ?? null) && $record['expires_at'] < time()
                    ) {
                        $record = array_intersect_key($record, array_flip(['owner', 'message_id']));
                        $record['status'] = 'expired';
                        $persist($record);
                    }

                    return [];
                });
            } catch (Throwable) {
                // A busy or corrupt record must never interfere with another send or be deleted blindly.
            }
        }
    }

    /**
     * The callback must persist "sending" before any external side effect.
     * @param Closure(array<string, mixed>, Closure(array<string, mixed>): void): array<string, mixed> $operation
     * @return array<string, mixed>
     */
    public function locked(string $id, Closure $operation): array
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
            throw new RuntimeException('Invalid send ID.');
        }
        $file = @fopen($this->directory . '/' . $id . '.json', 'r+b');
        if ($file === false) {
            throw new RuntimeException('Send ID not found.');
        }
        try {
            if (!flock($file, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Send is already in progress. Do not retry automatically.');
            }
            $contents = stream_get_contents($file);
            $record = json_decode($contents === false ? '' : $contents, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($record) || array_is_list($record)) {
                throw new RuntimeException('Invalid outbox record.');
            }
            /** @var array<string, mixed> $record */
            return $operation($record, static fn (array $next) => self::write($file, $next));
        } finally {
            fclose($file);
        }
    }

    /**
     * @param resource $file
     * @param array<string, mixed> $record
     */
    private static function write($file, array $record): void
    {
        $json = json_encode($record, JSON_THROW_ON_ERROR);
        rewind($file);
        if (!ftruncate($file, 0) || fwrite($file, $json) !== strlen($json) || !fflush($file) || !fsync($file)) {
            throw new RuntimeException('Could not persist outbox state. Do not retry automatically.');
        }
    }
}

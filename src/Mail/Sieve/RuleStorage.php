<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail\Sieve;

use Cartwright\ImapMcp\Mail\Smtp\SendQueue;
use Closure;
use RuntimeException;

final class RuleStorage
{
    public readonly SendQueue $previews;

    public function __construct(private readonly string $directory)
    {
        $this->previews = new SendQueue($directory . '/previews');
    }

    /** @param Closure(): array<string, mixed> $operation
     * @return array<string, mixed>
     */
    public function locked(string $account, Closure $operation): array
    {
        $path = $this->directory . '/account-' . hash('sha256', $account) . '.lock';
        $file = fopen($path, 'c+b');
        if ($file === false) {
            throw new RuntimeException('Rule storage unavailable.');
        }
        chmod($path, 0600);
        try {
            if (!flock($file, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another rule operation is in progress.');
            }

            return $operation();
        } finally {
            fclose($file);
        }
    }

    public function isManaged(string $name, string $source): bool
    {
        if (preg_match('/^mcp-mail-[a-f0-9]{32}$/D', $name) !== 1) {
            return false;
        }
        $path = $this->directory . '/managed/' . $name . '.json';
        if (!is_file($path)) {
            return false;
        }
        $record = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        return is_array($record) && ($record['hash'] ?? null) === hash('sha256', $source);
    }

    public function register(string $name, string $source): void
    {
        if (preg_match('/^mcp-mail-[a-f0-9]{32}$/D', $name) !== 1) {
            throw new RuntimeException('Invalid managed script name.');
        }
        $this->write('managed/' . $name, ['hash' => hash('sha256', $source)]);
    }

    public function backup(string $id, SieveSnapshot $snapshot): void
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
            throw new RuntimeException('Invalid rule preview ID.');
        }
        $this->write('backups/' . $id, $snapshot->export());
    }

    /** @param array<string, mixed> $record */
    private function write(string $name, array $record): void
    {
        $path = $this->directory . '/' . $name . '.json';
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Rule storage unavailable.');
        }
        $file = fopen($path, 'x+b');
        if ($file === false) {
            throw new RuntimeException('Rule record already exists or storage is unavailable.');
        }
        try {
            chmod($path, 0600);
            $data = json_encode($record, JSON_THROW_ON_ERROR);
            if (fwrite($file, $data) !== strlen($data) || !fflush($file) || !fsync($file)) {
                throw new RuntimeException('Could not persist rule backup.');
            }
        } finally {
            fclose($file);
        }
    }
}

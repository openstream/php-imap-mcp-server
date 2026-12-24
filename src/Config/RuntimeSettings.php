<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Config;

use DateTimeZone;

/**
 * config.php 'runtime' (SPEC.md 8, 9).
 */
final class RuntimeSettings
{
    public const LANGUAGES = ['en', 'de', 'ja'];
    public const LOG_LEVELS = ['debug', 'info', 'warning', 'error'];

    public function __construct(
        public readonly DateTimeZone $timezone,
        public readonly int $imapTimeoutSec,
        public readonly int $requestBudgetSec,
        /** Holds logs/ (audit log) and lockout/; must be outside public_html. */
        public readonly string $storageDir,
        public readonly string $logLevel,
        /** Language of server-written texts (reply quote header) and the login page's fallback. */
        public readonly string $language = 'en',
    ) {
    }

    public function auditLogDir(): string
    {
        return $this->storageDir . '/logs';
    }

    public function lockoutDir(): string
    {
        return $this->storageDir . '/lockout';
    }

    /**
     * Used OAuth codes and refresh tokens, revoked grants.
     */
    public function oauthDir(): string
    {
        return $this->storageDir . '/oauth';
    }
}

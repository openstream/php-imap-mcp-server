<?php

declare(strict_types=1);

/*
 * Compatibility check for a new mail hoster: the same read-only report as the server_capabilities tool
 * (IMAP capabilities, drafts/sent/trash folders, SMTP login, ManageSieve, PHP runtime), without OAuth.
 *
 * Run it where the server will run (on the hosting, if a PHP CLI works there): many hosters allow ManageSieve
 * only from their own servers. Never sends mail, never reads messages or Sieve scripts, changes nothing.
 *
 *   MCP_IMAP_HOST=mail.example.net MCP_IMAP_USER=user@example.com op run --env-file=.env -- \
 *       php bin/check-compat.php
 *
 * Optional: MCP_IMAP_PORT (993), MCP_IMAP_ENCRYPTION (ssl|starttls), MCP_SMTP_HOST, MCP_SMTP_PORT (465),
 * MCP_SIEVE_HOST, MCP_SIEVE_PORT (4190), MCP_TRASH_FOLDER. The password comes only from MCP_IMAP_PASSWORD.
 */
if (PHP_SAPI !== 'cli' || !isset($argv)) {
    exit(1);
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
require dirname(__DIR__) . '/vendor/autoload.php';

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Compat\CapabilityProbe;
use Cartwright\ImapMcp\Mail\Imap\ImapMailbox;
use Cartwright\ImapMcp\Mail\Sieve\NetSieveClient;
use Cartwright\ImapMcp\Mail\Smtp\SmtpSender;
use Cartwright\ImapMcp\Policy\MailPolicy;

if (count($argv) > 1) {
    fwrite(STDERR, "Usage: php bin/check-compat.php (settings come from the environment, see the file header)\n");
    exit(2);
}
$env = static function (string $name, ?string $default = null): ?string {
    $value = getenv($name);

    return $value === false || $value === '' ? $default : $value;
};
$port = static function (string $name, int $default) use ($env): int {
    $value = $env($name);
    if ($value === null) {
        return $default;
    }
    if (preg_match('/^[1-9][0-9]{0,4}$/', $value) !== 1 || (int) $value > 65535) {
        fwrite(STDERR, "$name must be a port number.\n");
        exit(2);
    }

    return (int) $value;
};
$host = $env('MCP_IMAP_HOST');
$email = $env('MCP_IMAP_USER');
$password = $env('MCP_IMAP_PASSWORD');
if ($host === null || $email === null || $password === null) {
    fwrite(STDERR, "Set MCP_IMAP_HOST, MCP_IMAP_USER and MCP_IMAP_PASSWORD (from a password manager, never as an "
        . "argument).\n");
    exit(2);
}
$encryption = $env('MCP_IMAP_ENCRYPTION', 'ssl');
if (!in_array($encryption, ['ssl', 'starttls'], true)) {
    fwrite(STDERR, "MCP_IMAP_ENCRYPTION must be ssl or starttls.\n");
    exit(2);
}
$account = new Account(
    $email,
    $email,
    $password,
    $host,
    $port('MCP_IMAP_PORT', 993),
    $encryption,
    smtpHost: $env('MCP_SMTP_HOST'),
    smtpPort: $port('MCP_SMTP_PORT', 465),
    sieveHost: $env('MCP_SIEVE_HOST'),
    sievePort: $port('MCP_SIEVE_PORT', 4190),
);
$mailbox = new ImapMailbox($account, 10);
$sieve = new NetSieveClient($account);
try {
    $report = (new CapabilityProbe(
        $account,
        $mailbox,
        $sieve,
        new SmtpSender(),
        new MailPolicy(trashFolder: $env('MCP_TRASH_FOLDER')),
    ))->run();
} catch (Throwable) {
    // The probe reports failures itself; this only guards against the unexpected. Never print exception text.
    fwrite(STDERR, "The check failed unexpectedly.\n");
    exit(1);
} finally {
    $sieve->close();
    $mailbox->close();
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    "\n";
exit($report['imap']['ok'] === true ? 0 : 1);

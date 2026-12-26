<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Compat;

use Cartwright\ImapMcp\Auth\Account;
use Cartwright\ImapMcp\Mail\Deadline;
use Cartwright\ImapMcp\Mail\FolderInfo;
use Cartwright\ImapMcp\Mail\Mailbox;
use Cartwright\ImapMcp\Mail\Sieve\SieveClient;
use Cartwright\ImapMcp\Mail\Smtp\Sender;
use Cartwright\ImapMcp\Policy\MailPolicy;
use Cartwright\ImapMcp\Tools\TrashEmailTool;
use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

/**
 * What the mail server and the PHP runtime support (SPEC.md 6 "server_capabilities details").
 *
 * Read-only: logs in to IMAP, SMTP and ManageSieve and lists capabilities and folders. It never sends mail,
 * never reads Sieve scripts and never changes anything. Error texts are fixed strings, never server responses or
 * exception messages, so no credentials or server details beyond host and port can leak.
 */
final class CapabilityProbe
{
    /** Seconds the SMTP and ManageSieve checks may need; skipped when less of the request budget remains. */
    private const CHECK_RESERVE_SEC = 11.0;

    public function __construct(
        private readonly Account $account,
        private readonly Mailbox $mailbox,
        private readonly SieveClient $sieve,
        private readonly Sender $sender,
        private readonly MailPolicy $policy,
    ) {
    }

    /**
     * @return array{
     *     checked_at: string,
     *     imap: array<string, mixed>,
     *     folders: array<string, mixed>,
     *     smtp: array<string, mixed>,
     *     sieve: array<string, mixed>,
     *     php: array<string, mixed>,
     *     features: array<string, bool>
     * }
     */
    public function run(?Deadline $deadline = null): array
    {
        $imap = $this->imap();
        $imapOk = $imap['ok'] === true;
        $folders = $imapOk ? $this->folders() : ['ok' => false, 'error' => 'IMAP login failed.'];
        $smtp = $this->smtp($deadline);
        $sieve = $this->sieve($deadline);
        $move = $imapOk && $imap['move'] === true;

        return [
            'checked_at' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            'imap' => $imap,
            'folders' => $folders,
            'smtp' => $smtp,
            'sieve' => $sieve,
            'php' => self::php(),
            'features' => [
                'read' => $imapOk,
                'save_draft' => $imapOk && ($folders['drafts'] ?? null) !== null,
                'move_email' => $move,
                'trash_email' => $move && ($folders['trash'] ?? null) !== null,
                'set_flags' => $imapOk,
                'send_email' => $smtp['ok'] === true && ($folders['sent'] ?? null) !== null,
                'rules' => $sieve['ok'] === true && $sieve['fileinto'] === true,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function imap(): array
    {
        $out = ['ok' => false, 'host' => $this->account->imapHost, 'port' => $this->account->imapPort];
        try {
            $capabilities = $this->mailbox->capabilities();
        } catch (Throwable) {
            return $out + ['error' => 'IMAP connection or login failed.'];
        }
        sort($capabilities);
        $has = static fn (string $token): bool => in_array($token, $capabilities, true);

        return [
            'ok' => true,
            'host' => $out['host'],
            'port' => $out['port'],
            'capabilities' => array_slice($capabilities, 0, 100),
            'move' => $has('MOVE'),
            'uidplus' => $has('UIDPLUS'),
            'special_use' => $has('SPECIAL-USE'),
            'namespace' => $has('NAMESPACE'),
            'idle' => $has('IDLE'),
        ];
    }

    /** @return array<string, mixed> */
    private function folders(): array
    {
        try {
            $folders = $this->mailbox->listFolders();
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'The folder list could not be read.'];
        }
        $find = function (?string $configured, string $use) use ($folders): ?string {
            foreach ($folders as $folder) {
                if (!$folder->selectable) {
                    continue;
                }
                if ($configured !== null ? $folder->name === $configured : $folder->specialUse === $use) {
                    return $folder->name;
                }
            }

            return null;
        };
        $trash = TrashEmailTool::trashFolder($folders, $this->policy->trashFolder);
        $delimiters = array_values(array_unique(array_filter(
            array_map(static fn (FolderInfo $folder): ?string => $folder->delimiter, $folders),
            static fn (?string $delimiter): bool => $delimiter !== null && $delimiter !== '',
        )));

        return [
            'ok' => true,
            'count' => count($folders),
            'delimiter' => $delimiters[0] ?? null,
            'drafts' => $find($this->account->draftsFolder, 'drafts'),
            'sent' => $find($this->account->sentFolder, 'sent'),
            'trash' => $trash instanceof FolderInfo ? $trash->name : null,
            'trash_problem' => is_string($trash) ? $trash : null,
            'special_use_marked' => array_values(array_map(
                static fn (FolderInfo $folder): string => $folder->name . ' (' . $folder->specialUse . ')',
                array_filter($folders, static fn (FolderInfo $folder): bool => $folder->specialUse !== null),
            )),
        ];
    }

    /** @return array<string, mixed> */
    private function smtp(?Deadline $deadline): array
    {
        $out = ['ok' => false, 'host' => $this->account->smtpHost, 'port' => $this->account->smtpPort];
        if ($deadline !== null && $deadline->remaining() < self::CHECK_RESERVE_SEC) {
            return ['ok' => null] + $out + ['error' => 'Skipped: not enough time left in this request.'];
        }
        try {
            $this->sender->check($this->account);
        } catch (Throwable) {
            return $out + ['error' => 'SMTP connection (implicit TLS) or login failed.'];
        }

        return ['ok' => true] + $out;
    }

    /** @return array<string, mixed> */
    private function sieve(?Deadline $deadline): array
    {
        $out = ['ok' => false, 'host' => $this->account->sieveHost, 'port' => $this->account->sievePort];
        if ($deadline !== null && $deadline->remaining() < self::CHECK_RESERVE_SEC) {
            return ['ok' => null] + $out + ['error' => 'Skipped: not enough time left in this request.'];
        }
        try {
            $inventory = $this->sieve->inventory();
        } catch (Throwable) {
            return $out + [
                'error' => 'ManageSieve not reachable, no verified STARTTLS, or login failed. Many hosters only allow '
                    . 'it from their own servers; mail rules are then unavailable.',
            ];
        }
        $extensions = $inventory['extensions'];
        sort($extensions);

        return [
            'ok' => true,
            'host' => $out['host'],
            'port' => $out['port'],
            'extensions' => array_slice($extensions, 0, 100),
            'fileinto' => in_array('fileinto', $extensions, true),
            'script_count' => count($inventory['script_names']),
            'has_active_script' => $inventory['active'] !== null,
        ];
    }

    /** @return array<string, mixed> */
    private static function php(): array
    {
        $ini = static fn (string $name): ?string => ($value = ini_get($name)) === false ? null : $value;

        return [
            'version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'memory_limit' => $ini('memory_limit'),
            'max_execution_time' => $ini('max_execution_time'),
            'post_max_size' => $ini('post_max_size'),
            'openssl' => defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : null,
            'extensions' => array_values(array_filter(
                ['mbstring', 'iconv', 'intl', 'openssl', 'sodium', 'json'],
                'extension_loaded',
            )),
        ];
    }
}

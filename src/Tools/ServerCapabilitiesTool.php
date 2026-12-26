<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tools;

use Cartwright\ImapMcp\Compat\CapabilityCache;
use Cartwright\ImapMcp\Compat\CapabilityProbe;
use Cartwright\ImapMcp\Mail\Deadline;

/**
 * server_capabilities (SPEC.md 6): what the mail server and PHP support, and which tools can work with them.
 *
 * Read-only. The result is remembered for a day; while it says ManageSieve is unavailable, the rule tools are
 * not listed (CapabilityCache).
 */
final class ServerCapabilitiesTool implements Tool
{
    public function __construct(
        private readonly CapabilityProbe $probe,
        private readonly CapabilityCache $cache,
        private readonly string $accountId,
        private readonly ?Deadline $deadline = null,
    ) {
    }

    public function name(): string
    {
        return 'server_capabilities';
    }

    public function definition(): array
    {
        $object = ['type' => 'object'];

        return [
            'title' => 'Check what the mail server supports',
            'description' => 'Checks the IMAP, SMTP and ManageSieve servers and the PHP runtime: IMAP capabilities '
                . '(MOVE, UIDPLUS, SPECIAL-USE), the drafts, sent and trash folders, whether sending and mail rules '
                . 'work, and which tools can be used. Read-only; sends nothing and changes nothing. Takes a few '
                . 'seconds, so call it when setting up or when a tool fails, not before every task.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass(),
                'additionalProperties' => false,
            ],
            'outputSchema' => [
                'type' => 'object',
                'properties' => [
                    'checked_at' => ['type' => 'string'],
                    'imap' => $object,
                    'folders' => $object,
                    'smtp' => $object,
                    'sieve' => $object,
                    'php' => $object,
                    'features' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'boolean'],
                    ],
                ],
                'required' => ['checked_at', 'imap', 'folders', 'smtp', 'sieve', 'php', 'features'],
            ],
            'annotations' => MailOutput::readOnlyAnnotations(),
        ];
    }

    public function call(array $arguments): ToolResult
    {
        new Arguments($arguments, []);
        $report = $this->probe->run($this->deadline);
        $this->cache->save($this->accountId, $report);

        return ToolResult::success(MailOutput::text($report), $report)
            ->withAudit(array_map(static fn (bool $ok): int => (int) $ok, $report['features']));
    }

    public function auditArguments(array $arguments): array
    {
        return [];
    }
}

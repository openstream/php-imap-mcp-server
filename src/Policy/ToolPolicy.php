<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Policy;

use Cartwright\ImapMcp\Tools\Tool;

/**
 * Which tools are enabled (config.php 'tools', SPEC.md 6, 8). Disabled tools are not listed and cannot be called.
 */
final class ToolPolicy
{
    /**
     * Secure defaults: reading and saving drafts only. Write tools must be enabled one by one.
     * A tool that is not listed here is never enabled.
     */
    public const DEFAULTS = [
        'list_folders' => true,
        'search_emails' => true,
        'get_email' => true,
        'get_attachment' => false,
        'save_draft' => true,
        'update_draft' => false,
        'prepare_email' => false,
        'send_email' => false,
        'list_rules' => false,
        'preview_rule' => false,
        'create_rule' => false,
        'set_flags' => false,
        'move_email' => false,
        'create_folder' => false,
        'trash_email' => false,
        'server_capabilities' => false,
    ];

    /** @var array<string, bool> */
    private readonly array $enabled;

    /**
     * @param array<string, bool> $overrides from config.php; names must be keys of DEFAULTS
     */
    public function __construct(array $overrides = [])
    {
        $this->enabled = $overrides + self::DEFAULTS;
    }

    public function isEnabled(string $tool): bool
    {
        return array_key_exists($tool, self::DEFAULTS) && ($this->enabled[$tool] ?? false);
    }

    /**
     * @param list<Tool> $tools
     *
     * @return list<Tool>
     */
    public function filter(array $tools): array
    {
        return array_values(array_filter($tools, fn (Tool $tool): bool => $this->isEnabled($tool->name())));
    }
}

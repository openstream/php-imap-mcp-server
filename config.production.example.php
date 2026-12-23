<?php

declare(strict_types=1);

// Copy privately to the app root config.php (0600), outside public/. Never copy the local DDEV key.
// The production key is managed in 1Password; this file contains no secrets or public client IPs.
$privateDirectory = __DIR__ . '/var/production-oauth';
$key = trim((string) file_get_contents($privateDirectory . '/token-key'));
$networks = json_decode(
    (string) file_get_contents($privateDirectory . '/networks.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);
if (!is_array($networks) || $networks === []) {
    throw new RuntimeException('An explicit production IP allow list is required.');
}

return [
    'auth' => [
        'oauth' => [
            'resource' => 'https://mcp.example.com/mcp',
            'key' => $key,
            'imap' => ['host' => 'mail.example.net', 'port' => 993, 'encryption' => 'ssl'],
            'allowed_email_domains' => ['example.com'],
            'allowed_emails' => ['user@example.com'],
            'access_ttl_sec' => 600,
            'refresh_ttl_days' => 1,
            'clients' => [
                [
                    'id' => 'production-check',
                    'name' => 'Produktiver MCP-Verbindungstest',
                    'secret_hash' => null, // Public loopback client, mandatory PKCE S256.
                    'redirect_uris' => ['http://127.0.0.1:8766/callback'],
                ],
                [
                    'id' => 'codex',
                    'name' => 'Codex',
                    'secret_hash' => null,
                    'redirect_uris' => ['http://127.0.0.1:8767/callback'],
                ],
            ],
        ],
        'allowed_ips' => $networks,
        'allowed_origins' => [],
        'lockout' => ['max_failures' => 10, 'window_sec' => 600, 'ban_sec' => 900],
    ],
    // User-authorised persistent access to all implemented tools. Action confirmations still apply.
    'tools' => [
        'list_folders' => true,
        'search_emails' => true,
        'get_email' => true,
        'save_draft' => true,
        'prepare_email' => true,
        'send_email' => true,
        'list_rules' => true,
        'preview_rule' => true,
        'create_rule' => true,
        'set_flags' => false,
        'move_email' => false,
    ],
    'policy' => ['deny_move_to_trash' => true],
    'runtime' => [
        'timezone' => 'Europe/Zurich',
        'imap_timeout_sec' => 10,
        'request_budget_sec' => 25,
        'storage_dir' => __DIR__ . '/var',
    ],
];

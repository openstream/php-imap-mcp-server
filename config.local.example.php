<?php

declare(strict_types=1);

// DDEV-only configuration. The private key and network list are provisioned outside public/.
$privateDirectory = __DIR__ . '/var/local-oauth';
$key = file_get_contents($privateDirectory . '/token-key');
$networks = json_decode(
    (string) file_get_contents($privateDirectory . '/networks.json'),
    true,
    flags: JSON_THROW_ON_ERROR,
);

return [
    'auth' => [
        'oauth' => [
            'resource' => 'https://mcp-mail.ddev.site/mcp',
            'key' => trim((string) $key),
            'imap' => ['host' => 'mail.example.net', 'port' => 993, 'encryption' => 'ssl'],
            'allowed_email_domains' => ['example.com'],
            'allowed_emails' => ['user@example.com'],
            'access_ttl_sec' => 600,
            'refresh_ttl_days' => 1,
            'clients' => [[
                'id' => 'local-check',
                'name' => 'Lokaler MCP-Verbindungstest',
                'secret_hash' => null, // Public loopback client with mandatory PKCE S256.
                'redirect_uris' => ['http://127.0.0.1:8766/callback'],
            ]],
        ],
        'allowed_ips' => $networks,
        'allowed_origins' => [],
    ],
    // No mail content or mutation is needed for this OAuth/transport check.
    'tools' => ['list_folders' => false, 'search_emails' => false, 'get_email' => false, 'save_draft' => false],
    'runtime' => [
        'timezone' => 'Europe/Zurich',
        'imap_timeout_sec' => 10,
        'request_budget_sec' => 25,
        'storage_dir' => $privateDirectory . '/runtime',
    ],
];

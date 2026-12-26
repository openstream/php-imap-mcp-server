<?php

declare(strict_types=1);

// Copy privately to the app root config.php (0600), outside public/. Never copy the local DDEV key.
// Keep the key in a password manager; this file contains no secrets or client IPs.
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
// Hash of the bridge's client secret (bin/generate-client-secret.php); keep the secret in a password manager.
$bridgeSecretHash = trim((string) file_get_contents($privateDirectory . '/chatgpt-bridge.secret-hash'));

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
                    'name' => 'Production connection check',
                    'secret_hash' => null, // Public loopback client, mandatory PKCE S256.
                    'redirect_uris' => ['http://127.0.0.1:8766/callback'],
                ],
                [
                    'id' => 'codex',
                    'name' => 'Codex',
                    'secret_hash' => null,
                    'redirect_uris' => ['http://127.0.0.1:8767/callback'],
                ],
                [
                    // OAuth bridge for ChatGPT in the cloud, without fixed egress IPs. Confidential client:
                    // the secret replaces the IP check for this client only (token endpoint and /mcp).
                    'id' => 'chatgpt-bridge',
                    'name' => 'ChatGPT bridge',
                    'secret_hash' => $bridgeSecretHash,
                    'redirect_uris' => ['https://bridge.example.org/oauth/callback'],
                    'any_source_ip' => true,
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
        'get_attachment' => true,
        'save_draft' => true,
        'update_draft' => true,
        'prepare_email' => true,
        'send_email' => true,
        'list_rules' => true,
        'preview_rule' => true,
        'create_rule' => true,
        'set_flags' => true,
        'move_email' => true,
        'create_folder' => true,
        'trash_email' => true,
        'server_capabilities' => true,
    ],
    'policy' => ['deny_move_to_trash' => true],
    'runtime' => [
        'timezone' => 'Europe/Zurich',
        'language' => 'de',
        'imap_timeout_sec' => 10,
        'request_budget_sec' => 25,
        'storage_dir' => __DIR__ . '/var',
    ],
];

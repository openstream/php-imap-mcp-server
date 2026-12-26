<?php

declare(strict_types=1);

/*
 * php-imap-mcp-server configuration (SPEC.md 7, 8).
 *
 * Users sign in on the server's login page with their mail address and password; the server checks them with
 * an actual IMAP login and seals them into the tokens it issues. No mail password is stored in this file.
 *
 * Copy to config.php OUTSIDE public_html (e.g. ~/php-imap-mcp/config.php) and run: chmod 600 config.php
 * Check it with: php bin/check-config.php --login you@example.com
 * Unknown keys are rejected, so a typo cannot silently turn a restriction off.
 */

$tokenKey = getenv('MCP_TOKEN_KEY');
$clientSecretHash = getenv('MCP_CLAUDE_SECRET_HASH');
$bridgeSecretHash = getenv('MCP_BRIDGE_SECRET_HASH');

return [
    'auth' => [
        'oauth' => [
            // Canonical MCP endpoint, exactly as registered in the clients.
            'resource' => 'https://mcp.example.com/mcp',
            // Create with: php bin/generate-key.php. Replacing it signs every user out.
            'key' => $tokenKey === false ? '' : $tokenKey,
            'imap' => ['host' => 'mail.example.net', 'port' => 993, 'encryption' => 'ssl'],
            // SMTP (implicit TLS) and ManageSieve (STARTTLS) default to the IMAP host and ports 465 / 4190.
            // 'smtp' => ['host' => 'smtp.example.net', 'port' => 465],
            // 'sieve' => ['host' => 'mail.example.net', 'port' => 4190],
            // Only these domains may sign in; allowed_emails (optional) narrows it to exact addresses.
            'allowed_email_domains' => ['example.com'],
            'allowed_emails' => ['user@example.com'],
            'access_ttl_sec' => 3600,
            // Each refresh extends the sign-in by this many days; unused longer, the user signs in again.
            'refresh_ttl_days' => 30,
            // Pre-registered clients. Enter id and secret in the client (claude.ai: connector advanced settings).
            // Create a secret with php bin/generate-client-secret.php and put only its hash here.
            'clients' => [
                [
                    'id' => 'claude',
                    'secret_hash' => $clientSecretHash === false ? '' : $clientSecretHash,
                    // Must match exactly. claude.ai (web, desktop and mobile apps) uses this one
                    // (https://claude.com/docs/connectors/building/authentication).
                    'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
                    'name' => 'Claude',
                ],
                // A cloud OAuth bridge without fixed outgoing IPs (e.g. for ChatGPT). any_source_ip lets this one
                // confidential client use the token endpoint and /mcp from anywhere; its secret replaces the
                // IP check. Other clients stay bound to allowed_ips.
                // [
                //     'id' => 'chatgpt-bridge',
                //     'secret_hash' => $bridgeSecretHash === false ? '' : $bridgeSecretHash,
                //     'redirect_uris' => ['https://bridge.example.org/oauth/callback'],
                //     'name' => 'ChatGPT bridge',
                //     'any_source_ip' => true,
                // ],
            ],
            'folders' => ['drafts' => null, 'sent' => null], // null = detect from special-use flags
        ],
        // The login page is not IP-restricted; this applies to the MCP, token and metadata endpoints.
        // Example: loopback only. Set verified client IP ranges before deployment.
        // claude.ai connects from Anthropic's outbound ranges: https://platform.claude.com/docs/en/api/ip-addresses
        // Empty = no restriction (a warning is shown). Clients that connect from your own device (Claude Code)
        // need your IP here instead.
        'allowed_ips' => ['127.0.0.1', '::1'],
        'allowed_origins' => [],
        // Counts failed logins (per IP and per mail address) and failed client authentication at the token
        // endpoint. Bad tokens at the MCP endpoint are only logged, not counted.
        'lockout' => ['max_failures' => 10, 'window_sec' => 600, 'ban_sec' => 900],
    ],
    'tools' => [
        'list_folders' => true,
        'search_emails' => true,
        'get_email' => true,
        // Returns one attachment (max 5 MB) as text, image or base64 resource; the content is untrusted.
        'get_attachment' => false,
        'save_draft' => true,
        // Changes a draft; detects edits made in the mail client. The old version is moved to the trash.
        'update_draft' => false,
        // SMTP requires both tools and explicit approval in the client. Disabled until configured.
        'prepare_email' => false,
        'send_email' => false,
        'list_rules' => false,
        'preview_rule' => false,
        'create_rule' => false,
        // Marks up to 50 emails read/unread, flagged or answered (UID STORE); never Deleted or Draft.
        'set_flags' => false,
        // Moves up to 50 emails per call with IMAP UID MOVE; never deletes or expunges.
        'move_email' => false,
        // Creates one folder below INBOX (IMAP CREATE); the parent must exist. Never renames or deletes.
        'create_folder' => false,
        // Moves up to 50 emails to the trash folder (UID MOVE); never deletes permanently or expunges.
        'trash_email' => false,
        // Read-only report of IMAP/SMTP/ManageSieve support and PHP limits; hides rule tools if Sieve is unavailable.
        'server_capabilities' => false,
    ],
    'policy' => [
        'allowed_folders' => [],
        'search_limit_max' => 50,
        'body_max_chars' => 20000,
        'deny_move_to_trash' => true,
        // Target of trash_email. null = the folder with the \Trash special use or a common trash name.
        'trash_folder' => null,
    ],
    'runtime' => [
        'timezone' => 'Europe/Zurich', // default UTC
        // Reply quote header and login page fallback: 'en' (default), 'de' (Swiss spelling) or 'ja'.
        // The login page otherwise follows the browser's language.
        'language' => 'en',
        'imap_timeout_sec' => 10,
        'request_budget_sec' => 25,
        'storage_dir' => __DIR__ . '/var', // audit log, lockout, used OAuth codes; outside public_html
        'log_level' => 'info',
    ],
];

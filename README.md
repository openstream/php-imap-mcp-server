# php-imap-mcp-server

A client-independent [Model Context Protocol](https://modelcontextprotocol.io) (MCP) server for **one private IMAP mailbox**, written in plain PHP. It runs on ordinary PHP 8.4 shared hosting (Apache with FastCGI or PHP-FPM): no Docker, no VPS, no long-running process. OAuth 2.1 with PKCE is built in, so no third-party identity provider is needed.

It is a fork of [cartwright-jp/php-imap-mcp](https://github.com/cartwright-jp/php-imap-mcp). See [Credits](#credits-and-license).

## Features

- Read and search mail, read attachments, move mail, mark it read/flagged/answered, create folders and move mail to the trash.
- Save plain-text drafts, threaded reply drafts and inline forwards with attachments. Change drafts later without overwriting what the user edited in their mail client in the meantime.
- Attach files: attachments of other emails by reference, or files the client supplies.
- Optional SMTP sending with a mandatory preview and explicit confirmation step; the preview lists every attachment.
- Optional server-side mail rules (Sieve via ManageSieve), again with preview and confirmation.
- A read-only compatibility report (`server_capabilities`, `bin/check-compat.php`) that shows what the mail hoster supports.
- Built-in OAuth 2.1 authorization server: PKCE S256, pre-registered clients, refresh token rotation.
- The mailbox password is checked with a real IMAP login and never stored on the server.
- Stateless: every HTTP request is handled on its own, which suits FastCGI.
- Nothing is ever deleted permanently: no `EXPUNGE`, no `\Deleted` flag, no overwriting of Sieve scripts. `trash_email` only moves messages to the trash folder.
- Supports MCP protocol versions `2026-07-28` (stateless) and `2025-11-25` (served without sessions).

## Tools

Each tool is switched on or off in `config.php` (`tools`). Disabled tools are neither listed nor callable.

| Tool | Default | What it does |
|---|---|---|
| `list_folders` | on | Lists folders with special use (inbox, sent, drafts, trash, junk, ...) and message counts. |
| `search_emails` | on | Searches one folder by from, to, subject, text, List-Id, date range or unread state; newest first, paginated. |
| `get_email` | on | Returns one message: headers, body as text (HTML converted), attachment list. Can mark it as read. |
| `get_attachment` | off | Returns one attachment (at most 5 MB): text as text, PNG/JPEG/GIF/WebP as images, other files as a base64 resource. Content is untrusted. |
| `save_draft` | on | Saves a plain-text draft. Replies are threaded (`In-Reply-To`, `References`) and can quote the original. Can forward an email inline with its attachments and attach files (from other emails or supplied as base64). |
| `update_draft` | off | Changes a draft; fields not given (and the attachments) are kept. If the user changed the draft in their mail client since it was read, nothing is saved and the current version is named. The new version is saved first, then the old one is moved to the trash. |
| `move_email` | off | Moves up to 50 messages with IMAP `UID MOVE`. Refuses servers without `MOVE`; can refuse moves to trash. |
| `trash_email` | off | Moves up to 50 messages to the trash folder with IMAP `UID MOVE`. The target is the server's trash folder, never chosen by the caller; messages already in the trash are refused. |
| `create_folder` | off | Creates one folder below INBOX with IMAP `CREATE`; the parent must exist, an existing folder returns `created: false`. |
| `set_flags` | off | Marks up to 50 messages as read/unread, flagged or answered with IMAP `UID STORE`. Never touches `\Deleted` or `\Draft`. |
| `prepare_email` | off | Creates an immutable 15-minute send preview, optionally with attachments or a forwarded email; the preview lists every attachment. Sends nothing. See [docs/sending.md](docs/sending.md). |
| `send_email` | off | Sends exactly one prepared preview after confirmation, then stores a copy in Sent. |
| `list_rules` | off | Lists Sieve scripts (names only, or with source). |
| `preview_rule` | off | Builds and syntax-checks a new "header match -> move to folder" rule. Stores nothing on the server. |
| `create_rule` | off | Installs and activates exactly one confirmed rule preview. See [docs/rules.md](docs/rules.md). |
| `server_capabilities` | off | Reports what the mail server and PHP support (IMAP `MOVE`/`UIDPLUS`/`SPECIAL-USE`, drafts/sent/trash folders, SMTP and ManageSieve login) and which tools can work. Read-only. While it finds ManageSieve unavailable, the rule tools are hidden for a day. |

Message IDs are IMAP UIDs together with the folder's `UIDVALIDITY`. Tools that act on a message require the `uidvalidity` from the search result, so a stale UID can never hit a different message.

## Security model

| Layer | Behaviour |
|---|---|
| Identity | The user signs in on the server's own login page with the mailbox address and password. The server verifies them with an IMAP login. `allowed_email_domains` and the optional `allowed_emails` limit who may sign in; both are re-checked on every token use. |
| Tokens | Authorization codes, access and refresh tokens are sealed with XChaCha20-Poly1305 (libsodium) using `auth.oauth.key`. They carry the mailbox credentials encrypted; the server keeps no password and no session. Anyone holding both the key and a token can recover that password, so protect the key. |
| OAuth | Pre-registered clients only (no dynamic client registration). Exact redirect URI match, PKCE S256 required, one-time codes, refresh token rotation with reuse detection (reuse revokes the whole grant), audience check (RFC 8707), `iss` in the redirect (RFC 9207). |
| Source IP | `auth.allowed_ips` restricts the MCP, token and metadata endpoints. The login page is exempt because the user's browser opens it from anywhere. A confidential client (with `secret_hash`) can be marked `any_source_ip => true` to skip the IP check for that client only, for cloud clients without fixed egress addresses. |
| Origin | A request carrying an `Origin` header must match `auth.allowed_origins` (DNS rebinding protection). The login form only accepts its own origin plus a CSRF cookie. |
| Lockout | Failed logins are counted per IP and per mail address; failed client authentication at the token endpoint per IP. After `max_failures` within `window_sec` the source is banned for `ban_sec`. Invalid bearer tokens are logged but not counted. |
| HTTPS | With an `https` resource, plain HTTP requests are refused (not redirected). |
| No permanent deletion | No tool deletes permanently, renames or empties messages or folders, and the server never issues `EXPUNGE` or sets `\Deleted`. `trash_email` moves messages to the trash, from where they can be moved back. `move_email` and `trash_email` require `UID MOVE`. |
| Confirmations | `send_email` and `create_rule` require a prior preview and an exact confirmation string (`SEND <id>`, `CREATE <id>`). Previews are bound to the account, OAuth client and grant, and expire after 15 minutes. The send preview lists every attachment with name, type, size and SHA-256. |
| Untrusted content | Mail content, attachments and Sieve source are returned as untrusted data; tool descriptions tell the model not to follow instructions found in them. Attachments are never read from the server's file system or from URLs. |
| Audit | Every tool call and OAuth event is written to a JSON Lines audit log (no passwords, bodies or confirmation strings), kept 30 days. |

The confirmation string is an agreement with the client, not proof that a human clicked something. Only enable `send_email` and `create_rule` for clients that show the full preview and ask the user.

To sign out one login, run `php bin/revoke-grant.php GRANT_ID` (the grant id is in the audit log). To sign out everyone, replace `auth.oauth.key`.

## Requirements

- PHP 8.4 with `iconv`, `json`, `mbstring`, `openssl` and `sodium` (Composer's platform is pinned to 8.4.0).
- Apache with `mod_rewrite` and `.htaccess` support, or an equivalent setup that routes every path under the endpoint to `public/index.php` and passes the `Authorization` header.
- HTTPS with a valid certificate for the MCP endpoint.
- An IMAP server reachable with implicit TLS (`ssl`) or STARTTLS. Plaintext IMAP is not supported.
- For sending: SMTP with implicit TLS (default port 465). For rules: ManageSieve with STARTTLS (default port 4190).
- A writable directory outside the document root for `var/` (audit log, lockout, OAuth state, outbox, rule backups, capability cache).
- PHP limits: `post_max_size` of at least 8M (requests carry base64 attachments of up to 5 MiB), `memory_limit` of 128M or more. `server_capabilities` reports both.
- A PHP CLI on the host is convenient but not required: without one, build `vendor/` elsewhere and check the configuration over HTTPS (see [docs/deployment.md](docs/deployment.md)).

## Hosting compatibility

| Hoster | Status | Notes |
|---|---|---|
| Metanet (Switzerland) | In production since December 2026 | All tools work, including sending and mail rules. Details below. |
| Hostpoint (Switzerland) | Planned, see [Roadmap](#roadmap) | |
| cyon (Switzerland) | Planned, see [Roadmap](#roadmap) | |

Before relying on a new hoster, run `bin/check-compat.php` on the hosting itself, then call `server_capabilities` once the server is installed. Both show which tools can work there.

### Metanet

Tested on a Plesk-based Metanet web hosting plan with the mailbox on the same account (checked with `server_capabilities` on 26 December 2026):

- **Web PHP:** PHP 8.4 as FastCGI (`cgi-fcgi`), `memory_limit` 256M, `max_execution_time` 60 s, `post_max_size` 256M. Apache with `.htaccess`; point the subdomain's document root at `public/`.
- **IMAP:** Dovecot on port 993 (implicit TLS) with `MOVE`, `UIDPLUS`, `SPECIAL-USE`, `NAMESPACE` and `IDLE`; the hierarchy delimiter is `.` and all folders are below `INBOX`. `move_email`, `trash_email`, `set_flags` and `update_draft` work.
- **SMTP:** port 465 (implicit TLS) on the same host as IMAP; `prepare_email`/`send_email` work.
- **ManageSieve:** Dovecot Pigeonhole on port 4190 with STARTTLS, `fileinto` available. The port answered from the hosting itself but not from outside, so the server (running on the hosting) can manage rules while a check from your own computer times out. Rules written by the server coexist with the Roundcube filter script.
- **Folders:** Apple Mail adds its own `Sent Messages`, `Deleted Messages` and `Archives` next to Roundcube's `Sent`, `Trash` and `Archive`, and both carry special-use flags. The server then refuses to guess the trash folder; set `policy.trash_folder` (for example `'INBOX.Trash'`, the Roundcube default).
- **SSH:** Git and SSH deployment work. The PHP 8.4 CLI on the tested plan did not start (missing system library), so `vendor/` was built elsewhere with PHP 8.4 and the configuration was checked over HTTPS, as described in [docs/deployment.md](docs/deployment.md).
- The web PHP uses OpenSSL 1.1.1w. Certificate verification works; the version is the hoster's to update.

## Quick start

```sh
git clone <this repository> php-imap-mcp
cd php-imap-mcp
composer install --no-dev --optimize-autoloader
cp config.example.php config.php
chmod 600 config.php
```

Create the token key and one client secret:

```sh
php bin/generate-key.php            # prints 'key' => 'base64:...'
php bin/generate-client-secret.php  # prints the secret once and its 'secret_hash' => 'sha256:...'
```

Put the key and the hash into `config.php` (or load them from environment variables, as the example does). Give the secret only to the client. Then edit at least:

```php
'auth' => [
    'oauth' => [
        'resource' => 'https://mcp.example.com/mcp',
        'key' => 'base64:...',
        'imap' => ['host' => 'mail.example.net', 'port' => 993, 'encryption' => 'ssl'],
        'allowed_email_domains' => ['example.com'],
        'allowed_emails' => ['user@example.com'],
        'clients' => [
            [
                'id' => 'claude',
                'secret_hash' => 'sha256:...',
                'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
                'name' => 'Claude',
            ],
        ],
    ],
    'allowed_ips' => ['203.0.113.0/24'],
],
```

Check the configuration and, optionally, a real IMAP login (the password is asked interactively and not stored):

```sh
php bin/check-config.php --login user@example.com
```

To see whether a mail hoster supports everything (IMAP `MOVE`, special-use folders, SMTP, ManageSieve), run the read-only compatibility check, ideally on the hosting itself, because many hosters allow ManageSieve only from their own servers. Settings and the password come from the environment (see the file header); it sends nothing and changes nothing:

```sh
MCP_IMAP_HOST=mail.example.net MCP_IMAP_USER=user@example.com MCP_IMAP_PASSWORD=... php bin/check-compat.php
```

Finally make **only `public/` web-accessible**, for example by pointing the (sub)domain's document root at it. `config.php`, `src/`, `vendor/` and `var/` must stay outside the document root; the server warns in the error log if `config.php` or the storage directory is inside it. `public/.htaccess` routes every path to `index.php` and passes the `Authorization` header to PHP.

Without a valid `config.php` the server refuses to run and answers HTTP 500 with `Server configuration error`. Unknown configuration keys are errors, so a typo cannot silently disable a restriction.

For production deployment with release directories, see [docs/deployment.md](docs/deployment.md).

## Endpoints

With `resource => 'https://mcp.example.com/mcp'`:

| Path | Purpose |
|---|---|
| `/mcp` | MCP endpoint (JSON-RPC over HTTP POST, one JSON response). |
| `/mcp/authorize` | Login page and authorization endpoint. |
| `/mcp/token` | Token endpoint (`authorization_code`, `refresh_token`). |
| `/mcp/.well-known/oauth-protected-resource` | Protected resource metadata (RFC 9728). |
| `/mcp/.well-known/oauth-authorization-server`, `/mcp/.well-known/openid-configuration` | Authorization server metadata (RFC 8414). |

The issuer is the resource URL without a trailing slash. See [docs/oauth.md](docs/oauth.md) for details.

## Languages

- The **login page** is available in English (default) and German (Swiss spelling: "ss" instead of "ß", quotation marks « »). The browser's `Accept-Language` header decides; if it asks for neither, `runtime.language` is the fallback, and English if that has no login texts.
- **`runtime.language`** accepts `en`, `de` or `ja`. Besides the login fallback it sets the header line of reply quotes written by `save_draft` with `quote: "full"`, for example `On Thu, Nov 19, 2026 at 10:51 AM Name <user@example.com> wrote:` in English, and the labels of forwarded messages (`---------- Forwarded message ---------` with From, Date, Subject, To; in German `Weitergeleitete Nachricht` with Von, Datum, Betreff, An and the subject prefix `WG:`).

## Configuration overview

[`config.example.php`](config.example.php) is the commented reference. Top-level sections:

| Section | Contents |
|---|---|
| `auth.oauth` | `resource`, `key`, `imap` (host, port, encryption), `allowed_email_domains`, `allowed_emails`, `access_ttl_sec` (default 3600), `refresh_ttl_days` (default 30, extended on each refresh), `clients`, `folders` (`drafts`/`sent`, `null` = detect via special use), `smtp` and `sieve` (host/port, host defaults to the IMAP host). |
| `auth` | `allowed_ips` (IPs or CIDR; empty = any, with a warning), `allowed_origins`, `lockout` (`max_failures`, `window_sec`, `ban_sec`). |
| `tools` | One boolean per tool. |
| `policy` | `allowed_folders` (empty = all), `search_limit_max` (max 50), `body_max_chars`, `deny_move_to_trash` (default `true`), `trash_folder` (target of `trash_email`; default `null` = detected). |
| `runtime` | `timezone`, `imap_timeout_sec`, `request_budget_sec`, `storage_dir` (default `var/` next to `config.php`), `log_level`, `language`. |

A client entry has `id`, `secret_hash` (`sha256:...` or `null` for a public PKCE-only client), `redirect_uris` (https, or http on localhost), optional `name`, and optional `any_source_ip` (only allowed together with `secret_hash`).

## Client setup

Every client must be pre-registered in `auth.oauth.clients` with its client id and its **exact** redirect URI. Dynamic client registration is not offered, so the client must let you enter a client id (and secret, for confidential clients).

- **Claude (claude.ai web, desktop and mobile apps):** add a custom connector with the URL `https://mcp.example.com/mcp` and enter client id and secret in the connector's advanced settings. Redirect URI: `https://claude.ai/api/mcp/auth_callback`. Requests come from Anthropic's servers, so their published outbound IP ranges must be in `allowed_ips`.
- **Clients on your own machine** (for example Claude Code or Codex): register a client whose redirect URI is the exact loopback callback the client uses, such as `http://127.0.0.1:PORT/callback`. Such a client can be public (`secret_hash => null`, PKCE only). Requests then come from your own IP address, which must be in `allowed_ips`.
- **ChatGPT and other cloud clients via an OAuth bridge:** a cloud service without fixed egress IPs cannot be allow-listed. Register it as a confidential client with `any_source_ip`, for example:

  ```php
  [
      'id' => 'chatgpt-bridge',
      'name' => 'ChatGPT bridge',
      'secret_hash' => 'sha256:...',
      'redirect_uris' => ['https://bridge.example.org/oauth/callback'],
      'any_source_ip' => true,
  ],
  ```

  Tokens of this client are accepted from any IP; all other clients stay IP-restricted.

Whether a given client supports writing tools and confirmation prompts well must be checked per client.

## Testing

```sh
composer install
composer test    # unit tests
composer cs      # coding style (PSR-12)
composer stan    # PHPStan
composer check   # all three
```

Integration tests run against throwaway mail servers in Docker (for testing only, never in production):

```sh
docker compose up -d --wait
composer test:integration                      # Courier-IMAP on port 3993
IMAP_TEST_PORT=3994 composer test:integration  # Dovecot
docker compose down
```

The ManageSieve integration test uses the Dovecot container's isolated test account and trusts only its exported test certificate:

```sh
docker compose cp dovecot:/etc/ssl/certs/mcp-test.pem ./mcp-sieve-test.pem
SIEVE_TEST_PORT=4191 SIEVE_TEST_CA=./mcp-sieve-test.pem SIEVE_TEST_REQUIRED=1 \
  vendor/bin/phpunit --testsuite integration --filter ManageSieveTest
```

The suite contains the upstream project's tests (kept under their original names) and this fork's own; see [CONTRIBUTING.md](CONTRIBUTING.md#changes-from-upstream).

CI (`.github/workflows/ci.yml`) runs coding style, PHPStan, `composer audit --locked`, HTTP/OAuth smoke tests, unit tests on PHP 8.4 and the integration tests on both Courier-IMAP and Dovecot. A DDEV configuration (PHP 8.4, Apache with PHP-FPM) is included for local development: `ddev start`, then `ddev composer check`.

## Documentation

- [docs/architecture.md](docs/architecture.md): request flow, components, storage, release layout
- [docs/oauth.md](docs/oauth.md): OAuth details
- [docs/deployment.md](docs/deployment.md): deployment on shared hosting
- [docs/sending.md](docs/sending.md): SMTP sending
- [docs/rules.md](docs/rules.md): mail rules via ManageSieve
- [docs/SPEC.md](docs/SPEC.md): the specification (English translation of the upstream specification, updated for this fork)
- [SECURITY.md](SECURITY.md), [CONTRIBUTING.md](CONTRIBUTING.md), [CHANGELOG.md](CHANGELOG.md)

## Roadmap

- **Hostpoint compatibility:** run `bin/check-compat.php` and the full tool set on a Hostpoint web hosting account. IMAP with TLS is reachable from outside; whether ManageSieve is available (its port is not reachable from outside) and whether the web PHP meets the limits above can only be checked from the hosting.
- **cyon compatibility:** the same on a cyon web hosting account. IMAP with TLS is reachable from outside; ManageSieve again needs a check from the hosting.
- Results go into [Hosting compatibility](#hosting-compatibility), including any settings a hoster needs (such as `policy.trash_folder` or explicit SMTP/ManageSieve hosts).

## Credits and license

This project is a fork of [cartwright-jp/php-imap-mcp](https://github.com/cartwright-jp/php-imap-mcp) (see [NOTICE](NOTICE) for the copyright holder), which provides the MCP server, the IMAP layer and the OAuth implementation. The fork adds the exact address allow list, per-client IP exceptions, SMTP sending, Sieve rule management, `move_email`, `create_folder`, `trash_email`, `set_flags`, `update_draft`, attachments and forwarding, `get_attachment`, `server_capabilities`, the English/German login page and release-based deployment.

Licensed under the Apache License 2.0. See [LICENSE](LICENSE) and [NOTICE](NOTICE).

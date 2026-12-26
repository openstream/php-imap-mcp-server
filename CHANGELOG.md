# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). Changes that break existing configuration files raise the major version (from 1.0 on).

This project is a fork of [cartwright-jp/php-imap-mcp](https://github.com/cartwright-jp/php-imap-mcp), based on its version 0.2.0. Versions 0.1.0 and 0.2.0 below are the upstream releases.

## [Unreleased]

### Added

- `auth.oauth.allowed_emails`: optional exact list of mail addresses that may sign in, in addition to `allowed_email_domains`.
- SMTP sending with preview and confirmation: `prepare_email` creates an immutable plain-text preview (valid for 15 minutes, bound to the account, OAuth client and login), and `send_email` sends exactly that preview only with the confirmation string `SEND <send_id>`. At most one SMTP attempt per preview, no automatic retries, a copy is stored in the Sent folder. No Bcc. Disabled by default. `bin/purge-email-previews.php` removes expired previews.
- Mail rules over ManageSieve: `list_rules` (optionally `names_only`), `preview_rule` (a header comparison that files future mail into an existing allowed folder, syntax-checked without storing) and `create_rule` (activates exactly the approved preview with `CREATE <preview_id>`). Existing scripts are preserved and run first, a private backup is written before every change. No forwarding, automatic replies, deletion or raw Sieve input. Disabled by default.
- `move_email`: moves up to 50 messages with IMAP `UID MOVE`. `uidvalidity` is required, nothing is ever expunged, servers without MOVE are refused, and moving to the trash is refused while `policy.deny_move_to_trash` is `true` (default). Disabled by default.
- `auth.oauth.clients[].any_source_ip`: lets one confidential client (only with `secret_hash`) use the token endpoint and `/mcp` from any IP address while all other clients stay bound to `auth.allowed_ips`.
- Login page in English and German, chosen from the browser's `Accept-Language`, with `runtime.language` (`en`, `de` or `ja`) as the fallback. The reply quote header of `save_draft` follows `runtime.language` (English, German or Japanese).
- Configurable SMTP and ManageSieve endpoints: `auth.oauth.smtp` and `auth.oauth.sieve` (`host`, `port`; defaults: the IMAP host, ports 465 and 4190).
- Release deployment scripts: `bin/deploy-release.sh` activates a tested commit with a separately built `vendor` archive (digest check, release directories, atomic `.deploy/current` switch, relative shared links, health check with automatic rollback), and `bin/receive-deploy.sh` is a forced-command receiver for a dedicated SSH key. An optional GitHub Actions deploy job, disabled by default. `public/index.php` loads the active release.
- English documentation: specification, OAuth guide and deployment guide.
- `search_emails` and `get_email` return the `List-Id` header as `list_id`, and `search_emails` can filter by it, so newsletter rules can be checked against existing mail before they are created.
- `create_folder`: creates one folder below INBOX with IMAP `CREATE`, using the server's hierarchy delimiter. Strict name validation, the parent must exist (no intermediate folders), an existing folder returns `created: false`, and the result is verified by listing the folders again. Disabled by default.
- `trash_email`: moves up to 50 messages to the trash folder with IMAP `UID MOVE`. The server finds the trash folder (`\Trash` special use or a common trash name; several candidates or none are refused), `uidvalidity` is required, messages already in the trash are refused, and nothing is flagged `\Deleted` or expunged. `policy.trash_folder` names the trash folder when the server offers several candidates. `policy.deny_move_to_trash` keeps applying to `move_email` and rules. Disabled by default.
- `set_flags`: marks up to 50 messages as read/unread (`seen`), flagged (`flagged`) or answered (`answered`) with IMAP `UID STORE`. `uidvalidity` is required; `\Deleted` and `\Draft` can never be set or removed. Disabled by default.
- `get_attachment`: returns one attachment of at most 5 MiB: text as text (untrusted markers, cut at `policy.body_max_chars`), PNG/JPEG/GIF/WebP as images, everything else as a base64 embedded resource, with its SHA-256. `get_email` now lists attachments with an `index` and returns `draft`. Disabled by default.
- `update_draft`: changes a draft in the Drafts folder. Fields not given and the attachments are kept; the Message-ID and threading headers stay. If the version that was read no longer exists (the user edited or sent it in a mail client), nothing is saved and the current version is found by its Message-ID. The new version is saved first, then the old one is moved to the trash with UID MOVE (it stays, with a warning, without MOVE or a unique trash folder). Disabled by default.
- Attachments and forwarding: `save_draft`, `update_draft` and `prepare_email` accept `attachments` (copied from existing emails by reference, or supplied as base64; at most 10, 5 MiB each, 15 MiB together), and `save_draft` and `prepare_email` can forward an email inline with its attachments (`forward_uid`, `forward_folder`, `forward_uidvalidity`, `forward_attachments`). Results and the send preview list every attachment with its SHA-256. The request body limit is now 8 MiB.
- `server_capabilities`: read-only report of what the mail server and PHP support (IMAP `MOVE`, `UIDPLUS`, `SPECIAL-USE`; drafts, sent and trash folders; SMTP and ManageSieve login; PHP version and limits) and which tools can work. The result is kept for 24 hours; while ManageSieve is unavailable, the rule tools are hidden. `bin/check-compat.php` gives the same report on the command line for setting up a new hoster. Disabled by default.
- `preview_rule` accepts `rules`, a list of up to 20 rules that are syntax-checked together and activated with a single `create_rule` approval.

### Changed

- The default language of server-written texts is English; `runtime.timezone` defaults to `UTC`.
- Composer's platform is PHP 8.4; CI runs PHP 8.4.
- Dependencies updated; `symfony/mailer` and `pear/net_sieve` added.

## [0.2.0] - 2026-11-20

### Added

- `save_draft` can quote the original email below a reply: `quote: "full"` (the default `none` keeps the 0.1 behaviour). The server copies the original text with `> ` on each line under a Gmail-style Japanese header line (`2026年11月19日(木) 10:51 Name <address>:`), so the AI never rewrites it. `max_quote_chars` limits the quote (default 20000, at most `policy.body_max_chars`); a cut quote ends with `（以下省略）`. The response gains `quoted`, `quote` and `quote_truncated`; the audit log records only the method and the number of quoted characters.

## [0.1.0] - 2026-11-19

First public release.

### Added

- Remote MCP server in plain PHP for shared hosting: no daemon, one IMAP connection per request, no session state. MCP protocol version 2026-07-28, with 2025-11-25 clients supported.
- Tools: `list_folders`, `search_emails`, `get_email` (read-only) and `save_draft` (saves to the Drafts folder; replies get `In-Reply-To` and `References`). There is no way to send or delete mail.
- Japanese mail support: ISO-2022-JP, Shift_JIS (CP932 extensions), HTML-only messages converted to text, Japanese folder names (modified UTF-7). Only the text parts are fetched; attachments are listed by name, type and size.
- Sign-in with the mail account (OAuth 2.1 with PKCE, pre-registered clients): the server checks the address and password with a real IMAP login and seals them into the tokens it issues. No mail password is stored on the server.
- OAuth discovery: Protected Resource Metadata (RFC 9728), Authorization Server Metadata (RFC 8414), resource indicators (RFC 8707).
- Defences: IP allow-list (Anthropic's outbound ranges by default), Origin check, lockout after repeated failed logins or client authentication, audit log without passwords, tokens or message bodies, email content wrapped as untrusted data.
- `bin/check-config.php`, `bin/generate-key.php`, `bin/generate-client-secret.php`, `bin/revoke-grant.php`.
- Tested with Courier-IMAP and Dovecot, on PHP 8.1 to 8.4.

[0.2.0]: https://github.com/cartwright-jp/php-imap-mcp/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/cartwright-jp/php-imap-mcp/releases/tag/v0.1.0

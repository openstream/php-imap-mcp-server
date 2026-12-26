# Architecture

## Overview

```
MCP client ──HTTPS──> Apache (+ mod_rewrite) ──FastCGI──> public/index.php
                                                              │
                                                       Application::run()
                                                              │
                     ┌────────────────────────────────────────┼──────────────────────────────┐
                     │ /authorize, /token, /.well-known/*      │ /mcp                         │
                     ▼                                         ▼                              │
              OAuth endpoints                         Guard (IP, Origin, lockout, token)      │
                     │                                         │                              │
                     │                                 Mcp\Server (JSON-RPC)                  │
                     │                                         │                              │
                     │                          ToolRegistry (filtered by ToolPolicy)         │
                     │                                         │                              │
                     ▼                                         ▼                              │
            IMAP login check            ImapMailbox (IMAP)  OutgoingMail (SMTP)  RuleService (ManageSieve)
```

All outbound connections (IMAP, SMTP, ManageSieve) use TLS with certificate chain and host name verification. There is no option to turn verification off.

## Statelessness

Each HTTP request is a separate PHP run. Nothing is kept in the FastCGI worker between requests:

- No MCP sessions and no server-sent event streams. One POST in, one JSON response out. Batch requests are refused.
- The mailbox credentials travel sealed inside the access token. Each request opens the token, builds an `Account`, and connects to IMAP (and SMTP or ManageSieve) only if a tool needs it. Connections are closed at the end of the request.
- The few records that must outlive a request (used codes, rotated refresh tokens, revoked grants, lockout counters, send and rule previews) are small files under the storage directory, written atomically or under `flock`.
- A per-request time budget (`runtime.request_budget_sec`) bounds long searches, and `runtime.imap_timeout_sec` bounds each IMAP connection, so a request finishes within typical shared-hosting limits.

## Request flow

1. `public/index.php` resolves the application root (see [Release layout](#release-layout)), disables PHP error display so notices can never corrupt a JSON response, loads Composer's autoloader and calls `Application::run()`.
2. `ConfigLoader` loads and validates `config.php` (or the file named by the `PHP_IMAP_MCP_CONFIG` environment variable). On any error the server answers HTTP 500 `Server configuration error`; details go to the PHP error log only.
3. If the resource is `https` and the request is not, it is refused with 403.
4. `Application::route()` picks the handler by path suffix: `/.well-known/oauth-protected-resource`, `/.well-known/oauth-authorization-server` or `/.well-known/openid-configuration`, `/authorize`, `/token`, and everything else is the MCP endpoint.
5. **OAuth routes.** The login page (`/authorize`) is not IP-restricted. Metadata and the token endpoint go through `Guard::checkSource()` (IP allow list, Origin, lockout); if an `any_source_ip` client is configured, the token endpoint checks the IP itself after authenticating the client.
6. **MCP route.** `Guard::check()` runs, in order: source IP, `Origin`, lockout ban, bearer token. From outside `allowed_ips` only tokens of an `any_source_ip` client are accepted. A missing or expired token gets a 401 with a `WWW-Authenticate` challenge pointing to the protected resource metadata.
7. The authenticated `Principal` (account, client id, grant id) is attached to the audit context. All tools are built, `ToolPolicy` removes the disabled ones, and `Mcp\Server` handles the JSON-RPC message (`server/discover` for modern clients or `initialize` for legacy ones, `tools/list`, `tools/call`, `ping`).
8. In a `finally` block the ManageSieve and IMAP connections are closed.

## Components

| Component | Location | Role |
|---|---|---|
| `Application` | `src/Application.php` | Wiring, routing and the per-request lifecycle. |
| `ConfigLoader`, `ConfigParser`, `Config` | `src/Config/` | Load `config.php`, reject unknown keys and invalid values, collect warnings (e.g. empty IP list, config inside the document root). |
| `Guard` | `src/Auth/Guard.php` | IP allow list, Origin check, lockout ban, bearer token, per-client `any_source_ip`. |
| `Lockout` | `src/Auth/Lockout.php` | File-based failure counter per key (IP, or login IP and login address) with time window and ban. |
| `AuthorizeEndpoint`, `LoginPage`, `LoginText` | `src/Auth/OAuth/` | Login page, CSRF cookie plus Origin check, IMAP login via `CredentialVerifier`, issues the sealed authorization code. Language from `Accept-Language`, fallback `runtime.language`. |
| `TokenEndpoint`, `TokenIssuer` | `src/Auth/OAuth/` | Client authentication (`client_secret_basic`, `client_secret_post`, or none for public clients), PKCE verification, code and refresh token exchange with rotation and reuse detection. On refresh the stored credentials are re-checked with an IMAP login; a rejected password ends the grant. |
| `AccessTokenAuthenticator` | `src/Auth/OAuth/` | Opens the access token, checks expiry, audience, address allow list, that the client still exists, and that the grant is not revoked. |
| `Sealer` | `src/Auth/OAuth/Sealer.php` | XChaCha20-Poly1305 sealing of codes, tokens and login requests. The token type is bound as associated data, so one kind can never be used as another. |
| `IdStore` | `src/Auth/OAuth/IdStore.php` | One-time markers: used codes, used refresh tokens, revoked grants. |
| `Metadata` | `src/Auth/OAuth/Metadata.php` | RFC 9728 and RFC 8414 discovery documents. No registration endpoint. |
| `Mcp\Server`, `ProtocolVersion` | `src/Mcp/` | Stateless JSON-RPC over HTTP for protocol versions `2026-07-28` and `2025-11-25`. Body limit 8 MiB (room for one base64 attachment of 5 MiB). |
| `Mailbox`, `ImapMailbox` | `src/Mail/`, `src/Mail/Imap/` | IMAP access via webklex/php-imap: folders, search, fetch (one attachment at a time, size-limited), Message-ID lookup, append (drafts with `\Draft \Seen`, sent copies with `\Seen`), `UID MOVE` with `COPYUID` mapping. |
| MIME helpers | `src/Mail/Mime/` | Header decoding, charsets, HTML to text, draft building (Message-ID, `In-Reply-To`, `References`), reply quotes. |
| Tools | `src/Tools/` | `ListFoldersTool`, `SearchEmailsTool`, `GetEmailTool`, `GetAttachmentTool`, `SaveDraftTool`, `UpdateDraftTool`, `MoveEmailTool`, `TrashEmailTool`, `SetFlagsTool`, `CreateFolderTool`, `OutgoingMailTool` (`prepare_email`, `send_email`), `RulesTool` (`list_rules`, `preview_rule`, `create_rule`), `ServerCapabilitiesTool`. |
| `CapabilityProbe`, `CapabilityCache` | `src/Compat/` | Read-only report of IMAP capabilities, special folders, SMTP and ManageSieve login and the PHP runtime (`server_capabilities`, `bin/check-compat.php`); the cached result hides the rule tools while ManageSieve is unavailable. |
| `ToolPolicy` | `src/Policy/ToolPolicy.php` | Which tools exist and are enabled. Secure defaults: read tools and `save_draft` on, everything else off. |
| `MailPolicy` | `src/Policy/MailPolicy.php` | Folder allow list, search and body limits, `deny_move_to_trash`, `trash_folder`. |
| `OutgoingMail`, `SendQueue`, `SmtpSender` | `src/Mail/Smtp/` | Preview, confirmation, persistent outbox, SMTP via Symfony Mailer. See [sending.md](sending.md). |
| `RuleService`, `RuleStorage`, `NetSieveClient`, `PinnedNetSieve` | `src/Mail/Sieve/` | Sieve rule preview and activation over ManageSieve via pear/net_sieve. See [rules.md](rules.md). |
| `JsonLinesAuditLogger` | `src/Log/` | Audit log, one JSON Lines file per day. |

## Storage

Everything the server writes lives under `runtime.storage_dir` (default: `var/` next to `config.php`). It must be outside the document root. Directories are created with mode 0700; outbox and rule files with 0600.

| Path | Contents | Cleanup |
|---|---|---|
| `var/logs/audit-YYYY-MM-DD.jsonl` | Audit log: timestamp, event, IP, account, client, grant, sanitized tool arguments. | Files older than 30 days are deleted automatically. |
| `var/lockout/` | One JSON file per hashed key with failure timestamps and ban end. | Reset after a successful login. |
| `var/oauth/` | Used codes, used refresh tokens, revoked grants (one file per hashed id with its expiry). | Expire with the tokens they guard. |
| `var/outbox/` | Send previews and delivery receipts. | Expired previews lose their body on the next `prepare_email` or via `bin/purge-email-previews.php`; receipts are kept. |
| `var/rules/` | Rule previews, Sieve backups, managed script fingerprints, per-account lock files. | Never cleaned automatically. |

## Release layout

For deployments the application can be served from immutable release directories while configuration and state stay shared:

```
app-root/
├── public/               # document root: index.php and .htaccess (stable bootstrap)
├── config.php            # shared, 0600
├── var/                  # shared state, see above
└── .deploy/
    ├── current -> releases/<revision>-<digest>
    └── releases/
        └── <revision>-<digest>/
            ├── src/, vendor/, bin/, ...
            ├── config.php -> ../../../config.php
            └── var -> ../../../var
```

`public/index.php` reads the `.deploy/current` link on every request (after clearing the stat cache) and includes the release through its physical path, so a FastCGI realpath cache cannot keep serving the previous release after a switch. Without `.deploy/current` it falls back to the directory above `public/`, which is the plain checkout layout from the quick start.

The release links to `config.php` and `var/` are relative, so they resolve both inside an SSH chroot and in the web server's view of the file system. Switching releases replaces the `current` link atomically; rollbacks keep the shared outbox receipts, rule backups and OAuth state. See [deployment.md](deployment.md) for the deployment procedure.

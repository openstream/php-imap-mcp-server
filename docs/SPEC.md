# PHP IMAP MCP server for shared hosting: specification

This is the specification of php-imap-mcp-server, a fork of [cartwright-jp/php-imap-mcp](https://github.com/cartwright-jp/php-imap-mcp) (Apache-2.0). It is an English translation of the upstream specification, updated to describe what this fork implements. Source code comments refer to its sections (for example "SPEC.md 7"), so the numbering and headings are kept stable.

## 1. Overview

A remote MCP server written in plain PHP that lets AI clients such as Claude read, search and draft mail in a mailbox on a custom domain, just by placing it on ordinary shared hosting. Its main value is being "always available" without a resident process or an extra server. The upstream project was first proven in its author's own operation and then published as open source; this fork adapts it to a single private mailbox on Plesk-based shared hosting with PHP 8.4.

**Background**

- Existing IMAP/SMTP MCP servers are written in Python, Node or Go and assume a long-running process. Shared hosting is likely to kill long-running processes, so they cannot be used there as they are.
- No IMAP/SMTP MCP server that can simply be dropped onto shared hosting in PHP was found.
- Many small businesses and individuals run their custom-domain mail on shared hosting, so there are many potential users.

**Goals**

1. Make the mailbox on shared hosting usable at any time from AI clients (web, desktop and mobile).
2. Keep mail data and passwords on the same host as the mail server.
3. Give the AI the least privilege necessary and ship open source with secure defaults.

**Product name**

| Item | Name |
| --- | --- |
| Product name | `php-imap-mcp-server` (fork of `php-imap-mcp`) |
| Upstream | `cartwright-jp/php-imap-mcp` on GitHub |
| Composer package name | `cartwright-jp/php-imap-mcp` (unchanged from upstream) |
| PHP namespace | `Cartwright\ImapMcp` (unchanged from upstream) |

## 2. Scope

The upstream MVP covered reading, saving drafts and signing in with the mail account (OAuth), over IMAP only. This fork adds optional sending, mail rules and moving messages. All write tools except `save_draft` are disabled by default.

| Stage | Content |
| --- | --- |
| MVP (v0.1, upstream) | Folder list, search and listing, fetching a message body, saving drafts, OAuth with an IMAP login (no mail password in the configuration file), audit log. Works per signed-in mail account, so several users are supported |
| v0.2 (upstream) | Quoting the original message in reply drafts (`save_draft` `quote`). Attachment metadata (name, type, size) was already provided by `get_email` in v0.1 |
| Unreleased (this fork) | Exact address allow list (`auth.oauth.allowed_emails`); SMTP sending with an immutable preview and an explicit confirmation (`prepare_email`, `send_email`); ManageSieve mail rules (`list_rules`, `preview_rule`, `create_rule`); `move_email` (IMAP UID MOVE); `create_folder` (IMAP CREATE below INBOX); `trash_email` (UID MOVE to the trash folder); `set_flags` (UID STORE of \Seen, \Flagged, \Answered); `get_attachment`; `update_draft` (detects edits made in a mail client); `server_capabilities` and `bin/check-compat.php`; per-client `any_source_ip`; English/German login page and reply-quote headers in English, German or Japanese (`runtime.language`); configurable SMTP and ManageSieve hosts; release deployment scripts |
| Not implemented | A browser setup screen, a zip distribution with `vendor` |
| Future | Receiving credentials in a request header (alternative for environments where a login page cannot be hosted), integration with an external IdP |

**Non-goals**

- Deleting mail permanently. Nothing is ever expunged and no `\Deleted` flag is set. `trash_email` (disabled by default) moves messages to the trash folder, where they stay until the user or the mail server empties it; `move_email` and mail rules refuse the trash by default (`policy.deny_move_to_trash`)
- Instant notification of new mail with IMAP IDLE, or server push (they need a resident process)
- Streaming responses with SSE, or keeping MCP sessions
- Protocols other than IMAP (and SMTP/ManageSieve for the optional tools), such as POP3 or the Gmail API
- Distribution as a WordPress plugin (it would widen the attack surface)
- Sending without a preview and confirmation, Bcc, forwarding rules, automatic replies or raw Sieve input. Attachments are supported (copied from existing emails or supplied as base64), but never read from the server's file system or from URLs

## 3. Environment and prerequisites

The server targets PHP 8.4 on shared hosting and does not depend on the PHP imap extension.

| Item | Prerequisite |
| --- | --- |
| Server | Shared hosting with Apache and PHP (FastCGI), `.htaccess` allowed. Examples: Plesk-based shared hosting (this fork), XServer (upstream's original target) |
| PHP | 8.4 (Composer's platform is pinned to 8.4 and CI runs 8.4). ext-imap is not used (it was removed from core in 8.4). Required extensions: openssl, mbstring, iconv, json, sodium (sealing OAuth tokens) |
| IMAP | e.g. `mail.example.net:993` (implicit TLS) or STARTTLS |
| SMTP | Optional, only for `send_email`: implicit TLS, by default the IMAP host on port 465 |
| ManageSieve | Optional, only for the rule tools: STARTTLS, by default the IMAP host on port 4190 |
| Credentials | Full mail address and the mail account's password, entered by the user on the login page |
| Exposure | HTTPS is required |
| Clients | MCP clients that support OAuth with pre-registered clients and PKCE, such as claude.ai custom connectors (web, desktop, mobile), Claude Code or other MCP clients. Compatibility of each client has to be checked in practice |
| Connection source | Cloud-hosted clients such as claude.ai connect from the provider's cloud, not from the user's device, so the endpoint is exposed to the Internet |

**Dependencies**

- `webklex/php-imap` (`^6.2`): pure PHP IMAP implementation (no ext-imap)
  - Used for: connecting, TLS and certificate verification, LOGIN, LIST, STATUS, EXAMINE/SELECT, SEARCH, STORE, APPEND, UID MOVE
  - FETCH responses are read by the project's own parser (`Mail/Imap/ResponseParser`). webklex's high-level API (`Message`) fetches the whole message and is not used. BODYSTRUCTURE gives the structure, only the body parts are fetched, and attachment contents are read only by `get_attachment` and `update_draft`, one part at a time and size-limited (see "9. Non-functional requirements", memory). webklex's tokenizer also mishandles `)` or `NIL` right after a quoted string
  - MIME header decoding and charset conversion are done by the project itself (mbstring). Japanese charsets are treated as Microsoft's extensions (CP932 family) so that characters such as ① or ～ are not garbled
- `symfony/mime` (`^6.4` LTS): builds the MIME messages for drafts (IMAP APPEND) and outgoing mail. `egulias/email-validator` `^4.0` validates addresses
- `symfony/mailer` (`^6.4` LTS): SMTP transport for `send_email` only
- `pear/net_sieve` (`^1.5`): ManageSieve client for the rule tools
- MCP layer: the official SDK (`mcp/sdk`) is not used; a minimal JSON-RPC layer is implemented in the project, because the stateless feature set needed is small

## 4. Architecture

Only the `index.php` entry point and `.htaccess` are public; code, configuration and logs live outside the public directory. Each request connects to IMAP and disconnects again: the server is stateless. "Stateless" here means no resident process and no session; short-lived, small records such as the audit log, lockouts, used OAuth IDs, email previews and rule backups are kept in files under `runtime.storage_dir` (see "7. Authentication and security requirements").

**System layout (only two files are public)**: mail and passwords do not leave the hosting server

```mermaid
flowchart LR
    app["AI client app<br/>web, desktop, mobile"] -- tool call --> cloud["Client provider's cloud<br/>connection source"]
    subgraph host["Shared hosting"]
        subgraph pub["public/ (document root)"]
            ht[".htaccess<br/>routes everything to index.php"] --> idx["index.php<br/>the only public script"]
        end
        subgraph priv["app root (private)"]
            cfg["config.php<br/>(mode 600)"]
            var["var/<br/>audit log, lockout, OAuth IDs"]
            auth["auth and policy<br/>access token checks"]
            tools["tool execution"]
        end
        mail["mail server<br/>IMAP, optional SMTP and ManageSieve"]
    end
    cloud -- "HTTPS POST /mcp<br/>with access token" --> ht
    idx --> auth --> tools
    tools -- connect per request --> mail
```

Requests enter through the public part; only those that pass authentication and policy reach tool execution. When the mail server runs on the same host, the connection to it stays on that host.

**Request flow**

1. Check the source IP and the Origin (in PHP; an optional `.htaccess` rule can refuse IPs earlier)
2. Verify the access token (OAuth) and the lockout state. The login page, the token endpoint and the metadata are routed before this step (see "7. Authentication and security requirements")
3. Parse the JSON-RPC message and dispatch the method
4. For `tools/call`, check that the tool is enabled, then the arguments and the policy (allowed folders, result limits)
5. Connect to IMAP (or SMTP/ManageSieve) only when a tool needs it, do the work, disconnect
6. Write the audit log and answer with JSON

**Account resolution**

A layer decides from the authentication result which mail account (address and IMAP credentials) a request uses; tools receive the account and never read the configuration themselves.

- The account is obtained by decrypting the sealed access token (`Auth/OAuth/AccessTokenAuthenticator`, see "7. Authentication and security requirements"). Accounts are not written in the configuration file
- The audit log records which account each operation belongs to

**Directory layout**

```text
php-imap-mcp-server/
├── public/                 # the web server's document root
│   ├── index.php           # loads the active release and runs the application
│   └── .htaccess           # routing, no directory listing, Authorization header pass-through
├── src/
│   ├── Http/               # request and response, Origin
│   ├── Mcp/                # JSON-RPC, method dispatch, version negotiation
│   ├── Auth/               # IP checks, lockout, OAuth (login page, tokens, sealing, metadata)
│   ├── Policy/             # enabled tools, folders, limits
│   ├── Tools/              # one class per tool (schema and execution)
│   ├── Mail/               # IMAP abstraction, MIME and charsets, SMTP, Sieve
│   ├── Log/                # audit log (JSON Lines)
│   └── Config/             # loading and validating the configuration
├── bin/                    # generate-key.php, generate-client-secret.php, revoke-grant.php, check-config.php,
│                           # purge-email-previews.php, deploy-release.sh, receive-deploy.sh
├── tests/                  # Unit/, Integration/, e2e/, fixtures/
├── docs/                   # SPEC.md (this file), oauth.md, deployment.md, ...
├── config.example.php
├── docker-compose.yml      # test mail servers (Courier-IMAP, Dovecot with Pigeonhole)
└── composer.json
```

`Mail/` is abstracted behind interfaces so that tests can use either real IMAP servers or fakes. Some hosts do not pass the `Authorization` header to PHP, so `.htaccess` passes it with `RewriteRule` and `SetEnvIf`.

## 5. MCP protocol

The main target is the 2026-07-28 version of the MCP specification (stateless core), with compatibility for 2025-11-25 clients. Each POST gets exactly one JSON response; there are no sessions and no SSE. The 2026-07-28 version removed protocol-level sessions and the initialize handshake, which matches this design.

This chapter is based on the specification texts ([Streamable HTTP](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/streamable-http), [Versioning](https://modelcontextprotocol.io/specification/2026-07-28/basic/versioning), [server/discover](https://modelcontextprotocol.io/specification/2026-07-28/server/discover), [Tools](https://modelcontextprotocol.io/specification/2026-07-28/server/tools), [Caching](https://modelcontextprotocol.io/specification/2026-07-28/server/utilities/caching), [Schema](https://modelcontextprotocol.io/specification/2026-07-28/schema), [2025-11-25 Lifecycle](https://modelcontextprotocol.io/specification/2025-11-25/basic/lifecycle)).

**Endpoint**

- `POST /mcp` (for example `https://mcp.example.com/mcp`). `public/.htaccess` sets `DirectorySlash Off`, so the URL works with and without a trailing slash; Apache's default 301 from `/mcp` to `/mcp/` would make clients fail
- Requests must have `Content-Type: application/json` (otherwise `415`). Responses are always `Content-Type: application/json` (`text/event-stream` is never returned; the specification allows either)
- Methods other than `POST` (`GET`, `DELETE`, ...) get `405 Method Not Allowed` (`Allow: POST`)
- The body is limited to 8 MiB (`413` beyond that), enough for a base64 attachment of 5 MiB. PHP's `post_max_size` must be at least as large; `server_capabilities` reports it
- An `Origin` header, when present, is checked against the allow list; if not allowed, `403` (DNS rebinding protection, required by the specification)
- Responses carry `Cache-Control: no-store` and `X-Content-Type-Options: nosniff`
- `Mcp-Session-Id` is never issued and is ignored when sent (the specification forbids using session IDs for authentication)

**2026-07-28 validation (checked in this order)**

1. No `MCP-Protocol-Version` header → `400`, `-32020` (HeaderMismatch)
2. No `params._meta["io.modelcontextprotocol/protocolVersion"]` → if the header's version is unsupported `400`, `-32022`; if supported `400`, `-32602`
3. Header and `_meta` versions differ → `400`, `-32020`
4. Unsupported version → `400`, `-32022` (UnsupportedProtocolVersion). `error.data` is `{"supported": [...], "requested": "..."}`
5. No `_meta["io.modelcontextprotocol/clientCapabilities"]` object → `400`, `-32602`
6. `Mcp-Method` header missing or different from the body's `method` → `400`, `-32020`
7. For `tools/call`, `Mcp-Name` header missing or different from `params.name` → `400`, `-32020`. Values in `=?base64?…?=` form are decoded before comparing. Values with control characters or other invalid characters are also `-32020`

- Header names are case-insensitive; values are case-sensitive
- `_meta["io.modelcontextprotocol/clientInfo"]` is only logged, never used for authentication or authorization (`clientInfo` identifies an app, not a user)
- Results always include `resultType: "complete"` and `_meta["io.modelcontextprotocol/serverInfo"]` with `{name, version}`

**Compatibility with 2025-11-25**

- A request whose body `_meta` lacks `io.modelcontextprotocol/protocolVersion` and whose method is `initialize`, or whose `MCP-Protocol-Version` header is `2025-11-25`, is treated as the old version
- `initialize` answers with `2025-11-25` whatever version was requested (the old negotiation rules). No session is created; later requests are handled independently
- Old-version requests other than `initialize` need the `MCP-Protocol-Version: 2025-11-25` header. Without it they go through the 2026-07-28 validation and get `400` (`-32020`); unsupported versions such as `2025-06-18` get `400` (`-32022`)
- Old-version results do not carry `resultType`, `ttlMs` or `cacheScope`

**Supported methods**

| Method | Version | Behaviour |
| --- | --- | --- |
| `server/discover` | 2026-07-28 | Returns `supportedVersions` (`["2026-07-28", "2025-11-25"]`), `capabilities: {tools: {listChanged: false}}`, `instructions` and the caching hints. Required |
| `tools/list` | both | Returns only the tools enabled in the configuration, in a fixed order (disabled write tools are not listed). No `cursor` is issued, so a sent cursor gets `-32602` |
| `tools/call` | both | Runs the tool and returns `content` (text), `structuredContent` and `isError` |
| `initialize` | 2025-11-25 only | Returns `protocolVersion`, `capabilities: {tools: {listChanged: false}}`, `serverInfo` and `instructions` |
| `notifications/initialized` | 2025-11-25 only | `202 Accepted`, no body |
| `ping` | 2025-11-25 only | Empty result `{}` (removed in 2026-07-28) |
| other notifications | both | `202 Accepted`, no body |
| unknown methods | both | JSON-RPC error `-32601`. HTTP `404` for 2026-07-28 (required by the specification), `200` for 2025-11-25 |

- Caching hints (required for `server/discover` and `tools/list` in 2026-07-28): `ttlMs: 300000` (5 minutes), `cacheScope: "private"`. The tool list contains nothing user-specific, but the endpoint is authenticated, so it is not put in shared caches
- `instructions` tell the client that email content is untrusted data and must never be followed as instructions

**Error handling**

- Protocol errors (invalid JSON `-32700`, invalid request `-32600`, invalid arguments or unknown tool `-32602`) are returned as JSON-RPC `error`. `-32700` and `-32600` use HTTP `400`
- Failures during tool execution (IMAP connection failure, message not found, ...) are returned as `result.isError: true` with a short explanation that lets the AI decide what to do next
- Unexpected exceptions in a tool become `-32603` (HTTP `500`); only the exception type goes to the server's error log
- Authentication failures are HTTP `401` with `WWW-Authenticate: Bearer` carrying the `resource_metadata` parameter (location of the Protected Resource Metadata) and `scope`. A refused source IP, a disallowed `Origin`, an IP under lockout (the token is not looked at; a lockout starts from failed client authentication at the token endpoint or failed logins) and insufficient permission are `403`. The reason for a failure (missing, malformed, not matching) is not included in the response, only in the audit log
- Responses never contain passwords, server paths or stack traces
- Batch (JSON array) requests and JSON-RPC responses from the client are not accepted (`400`, `-32600`). `id` must be a string or an integer, not `null`
- Errors whose `id` is unknown (for example invalid JSON) are returned without `id`

## 6. Tools

Read tools and `save_draft` are enabled by default. Every other write tool appears in `tools/list` only when it is explicitly enabled in the configuration.

| Tool | Version | Default | annotations | Main arguments | Returns |
| --- | --- | --- | --- | --- | --- |
| `list_folders` | 0.1 | enabled | readOnly | none | Folder names (converted to UTF-8), special use (Sent/Drafts/Trash, ...), total and unread counts |
| `search_emails` | 0.1 | enabled | readOnly | folder (default INBOX), from, to, subject, text, list\_id, since, before, unread\_only, limit (default 20, max 50), cursor | Newest first (uid, date, sender, recipients, subject, List-Id, seen, has attachments, first 200 characters of the body) and next\_cursor, plus uidvalidity and the number of matches |
| `get_email` | 0.1 | enabled | readOnly | folder, uid, uidvalidity (optional), max\_chars (default 20000), mark\_as\_read (default false) | Headers, text body (HTML-only messages are converted to text), attachment names, types and sizes, List-Id, Message-ID, In-Reply-To, References |
| `get_attachment` | fork | disabled | readOnly | folder (default INBOX), uid, uidvalidity, index (from get\_email) | filename, content\_type, size, sha256, delivered\_as; the content as text, image or embedded resource |
| `update_draft` | fork | disabled | write (non-destructive) | uid, uidvalidity, message\_id (from get\_email), to, cc, subject, body, remove\_attachments (all optional) | uid of the new version, previous\_uid, previous\_version (moved\_to\_trash, kept, already\_gone), trash\_folder, attachments, warning |
| `save_draft` | 0.1 | enabled | write (non-destructive) | to, cc, subject, body (text), in\_reply\_to\_uid (optional), in\_reply\_to\_folder (default INBOX), in\_reply\_to\_uidvalidity (optional), quote (default none, 0.2), max\_quote\_chars (default 20000, 0.2), attachments, forward\_uid, forward\_folder, forward\_uidvalidity, forward\_attachments (fork) | UID of the draft saved with IMAP APPEND in the Drafts folder. Replies get In-Reply-To and References automatically, so the draft can be opened and sent from a mail client. With quote `full` the server quotes the original body (0.2). Lists the attachments with name, type, size and SHA-256 |
| `move_email` | fork | disabled | write (non-destructive) | folder (default INBOX), uids (1 to 50), uidvalidity (required), to\_folder | moved\_count, moved, not\_found, new\_uids |
| `trash_email` | fork | disabled | write (reversible, marked destructive) | folder (default INBOX), uids (1 to 50), uidvalidity (required) | trash\_folder, moved\_count, moved, not\_found, new\_uids |
| `create_folder` | fork | disabled | write (non-destructive) | folder (full name below INBOX) | folder, created (false when it existed already), selectable, delimiter |
| `prepare_email` | fork | disabled | write (non-destructive) | to (1 to 50), cc, subject, body (text), attachments, forward\_uid, forward\_folder, forward\_uidvalidity, forward\_attachments | send\_id, the complete immutable preview including every attachment (name, type, size, SHA-256), the exact confirmation string, expiry |
| `send_email` | fork | disabled | destructive, open world | send\_id, confirmation (`SEND <send_id>`) | Delivery status and where the sent copy was stored |
| `list_rules` | fork | disabled | readOnly | names\_only (default false) | Sieve script names, active script, sources and a state fingerprint; with names\_only only names, active name and capabilities |
| `preview_rule` | fork | disabled | write (no server change) | name, header (From, To, Cc, Subject, List-Id), match (contains or is), value, folder; or rules (a list of up to 20 such rules) | preview\_id, the complete rule and Sieve source, the exact confirmation string, expiry |
| `create_rule` | fork | disabled | destructive | preview\_id, confirmation (`CREATE <preview_id>`) | Result of storing and activating the approved script |
| `set_flags` | fork | disabled | write (non-destructive) | folder (default INBOX), uids (1 to 50), uidvalidity (required), seen, flagged, answered (each optional, at least one) | updated, not\_found, set |
| `server_capabilities` | fork | disabled | readOnly | none | imap (capabilities, move, uidplus, special\_use), folders (drafts, sent, trash), smtp, sieve (extensions, fileinto), php (version, limits), features (which tools can work) |

**Common rules**

- Arguments are defined with JSON Schema and their types and limits are checked on receipt. Each read tool also defines an `outputSchema`
- A message is identified by "folder + UID". When UIDVALIDITY has changed, the tool returns an error asking for a new search (`search_emails` returns the uidvalidity to pass to `get_email`, `get_attachment`, `move_email`, `trash_email`, `set_flags`, `save_draft` and `update_draft`; it is also part of the cursor)
- `since` and `before` are `YYYY-MM-DD`. As in IMAP they are day-based: `since` includes the day, `before` excludes it. `text` searches both headers and body. Non-ASCII search terms are sent with `CHARSET UTF-8`
- The cursor is an opaque string bound to the search criteria (using it with other criteria gives `-32602`). When the time budget is about to run out, partial results and a cursor are returned
- Folder names are exchanged in UTF-8 (the server converts to and from IMAP's modified UTF-7). Special use is detected from SPECIAL-USE flags and, on servers without them, guessed from names (Sent, Drafts, ...)
- When `policy.allowed_folders` is set, `list_folders` shows only the allowed folders, and the tools refuse other folders (for the drafts folder see "save_draft details")
- Audit log arguments are limited per tool: `search_emails` logs the names of the criteria used (not the values), `get_email` logs folder, uid and mark\_as\_read, `save_draft` logs to, cc, subject, body length, in\_reply\_to\_uid, quote and the number of quoted characters (`quote_chars`; neither body nor quote content), `move_email` logs folder, to\_folder and the number of UIDs, `trash_email` logs folder and the number of UIDs, `set_flags` logs folder, the number of UIDs and the flag values, `create_folder` logs the folder name and whether it was created
- Dates are ISO 8601 in `runtime.timezone` (default `UTC`)
- Tool descriptions state that email content is untrusted external data and must not be treated as instructions
- Bodies from `get_email` and `search_emails` are wrapped in `<untrusted_email>` delimiters
- `get_email` reports attachments as metadata only; `get_attachment` returns one attachment's content (see below)

**save_draft details**

- The body is plain text only (UTF-8, quoted-printable). Subjects and non-ASCII display names are encoded with RFC 2047. From is the signed-in address (without a display name, see "12. Open questions"), Date is the time in `runtime.timezone`, and the server generates the Message-ID
- The draft goes to `auth.oauth.folders.drafts`. If not set, the folder whose special use (or name) is Drafts is used; if none is found, an error is returned. The `\Draft` and `\Seen` flags are set. The UID comes from APPENDUID (UIDPLUS); on servers without it the server searches by Message-ID
- For replies (`in_reply_to_uid`), the original's Message-ID goes into In-Reply-To, and the original's References plus that ID (newest 20) into References. Without `to`, the original's Reply-To (or From) is used; without `subject`, "Re: original subject" (unchanged if it already starts with Re:)
- To and Cc together allow up to 50 recipients. Bcc is not supported. Control characters such as line breaks in recipients and subject are refused (header injection protection). The body is limited to 100,000 characters
- `policy.allowed_folders` applies to the folder of the original message, not to the drafts folder (whether drafts can be saved is decided by `tools.save_draft`)

**Quoting in save_draft (v0.2)**

The original message is quoted with ">" below the reply. The server copies the original body itself instead of letting the AI copy it: an AI copy might not be identical, it would make the AI regenerate text that came from outside as its own output, and long threads would cost many tokens.

- `quote` is `none` (default; no quote, the same draft as in v0.1) or `full`. A value other than `none` without `in_reply_to_uid` is refused as an invalid argument
- With `full`, the original body is fetched and converted the same way as in `get_email` (text messages as they are, HTML-only messages converted) and quoted. Earlier quotes in the body (lines starting with ">") are quoted one level deeper
- Format: the caller's body, a blank line, the quote header line, a blank line, then the quote. Each quoted line starts with "> ", empty lines become ">". Line endings (CRLF and LF) are normalised, trailing empty lines of the quote are removed, and control characters other than tab and newline are removed (as for `body`)

  ```
  (body written by the caller)

  On Thu, Nov 19, 2026 at 10:51 AM Taro Yamada <taro@example.com> wrote:

  > first line of the original
  >
  > third line of the original
  ```

- The quote header line follows Gmail's style in `runtime.language` (default `en`). The date is the original's date (the same as `get_email`'s date) in `runtime.timezone`; the sender is the first From address with its display name. Without a sender only the date is shown, without a date only the sender; without both, no header line is added (one blank line before the quote)
  - `en`: `On Thu, Nov 19, 2026 at 10:51 AM Taro Yamada <taro@example.com> wrote:`
  - `de`: `Am Do., 19. Nov. 2026 um 10:51 Uhr schrieb Taro Yamada <taro@example.com>:`
  - `ja`: `2026年11月19日(木) 10:51 山田 太郎 <taro@example.com>:`
- `max_quote_chars` limits the quoted body in characters (default 20000, at most `policy.body_max_chars`). The rest is cut and a truncation line without ">" follows the quote: `[truncated]` (en), `[gekürzt]` (de), `（以下省略）` (ja)
- If the original body is empty, neither a header line nor a quote is added
- The response gains `quoted` (whether a quote was added), `quote` (the method used) and `quote_truncated` (whether it was cut). The quoted text is not returned to the AI
- The tool description says that `quote` exists, that the server copies the original so the caller must not write the quote itself, and that the quote contains the original body regardless of the recipients (`to`, `cc`)
- Limits: HTML-only messages are converted to text, which merges blank lines and appends URLs after links, so the quote is not identical to the original's appearance. Text hidden in HTML (`display:none`, ...) is not removed and is quoted as well (see "12. Open questions")
- Not included: removing mailing-list footers, a `last` mode that quotes only the newest part without earlier quotes (see "12. Open questions")

**move_email details**

- Moves 1 to 50 messages (unique UIDs) from `folder` to the existing, selectable folder `to_folder` with IMAP `UID MOVE` (RFC 6851). Servers without the MOVE capability are refused: without it only COPY + `\Deleted` + EXPUNGE would work, and this server never expunges
- `uidvalidity` is required, so UIDs from an outdated search can never move other messages; a changed UIDVALIDITY returns an error
- Both folders must be allowed by `policy.allowed_folders`, and they must differ
- With `policy.deny_move_to_trash` (default `true`), moving to the trash folder is refused. The trash is detected by the `\Trash` special use or by the folder's last name (`Trash`, `Deleted Items`, `Deleted Messages`, `Papierkorb`)
- The result lists the moved UIDs, UIDs that were not found, and the new UIDs in the target folder when the server reports COPYUID (UIDPLUS)

**trash_email details**

- Moves 1 to 50 messages (unique UIDs) from `folder` to the trash folder with IMAP `UID MOVE`, exactly like `move_email`: `uidvalidity` is required, servers without MOVE are refused, and nothing is flagged `\Deleted` or expunged. The messages stay complete in the trash and can be moved back with `move_email` using `new_uids`
- The caller cannot choose the target. The trash folder is the one selectable folder detected as trash: the `\Trash` special use or, without SPECIAL-USE, the folder's last name (`Trash`, `Deleted Items`, `Deleted Messages`, `Papierkorb`, ...). If several folders qualify, a single one with the trash special use wins; otherwise the call is refused. `policy.trash_folder` names the trash folder explicitly and skips the detection (for servers that offer several candidates without SPECIAL-USE); if that folder does not exist, the call is refused without falling back. No trash folder is an error too; the tool never creates one
- Messages that are already in the trash are refused, so the tool never deletes anything permanently
- Both folders must be allowed by `policy.allowed_folders`. `policy.deny_move_to_trash` does not apply: enabling `trash_email` is the decision to allow it, while `move_email` and mail rules keep refusing the trash
- The tool is annotated `destructiveHint: true`, because to the user it is deleting, so clients ask before calling it. Whether and when the trash is emptied depends on the mail server and the mail clients, not on this server

**set_flags details**

- Adds or removes `\Seen` (`seen`), `\Flagged` (`flagged`, shown as a star or flag in mail clients) and `\Answered` (`answered`) on 1 to 50 messages with IMAP `UID STORE ... +FLAGS.SILENT` / `-FLAGS.SILENT`. Omitted flags stay unchanged; at least one must be given
- No other flag can be set or removed: there is no free flag list, and the mailbox layer refuses everything except these three, so `\Deleted` and `\Draft` are never touched
- `uidvalidity` is required; a changed UIDVALIDITY returns an error. UIDs that do not exist are reported in `not_found`
- The folder must be allowed by `policy.allowed_folders`

**Attachments and forwarding** (`save_draft`, `update_draft`, `prepare_email`)

- `attachments` is a list of at most 10 items: `{"from": {folder, uid, uidvalidity, index}}` copies an attachment of an existing email byte for byte (the folder must be allowed by `policy.allowed_folders`), `{filename, content_type, base64}` attaches a file the client supplies. Nothing is ever read from the server's file system or fetched from a URL
- At most 5 MiB per attachment and 15 MiB per message, decoded. Filenames must not contain `/`, `\` or control characters; the content type must be a plain MIME type (default `application/octet-stream`); base64 is decoded strictly
- `forward_uid` with `forward_folder` (default INBOX) and `forward_uidvalidity` (required) forwards an email inline: below the body the server adds a "Forwarded message" block (German "Weitergeleitete Nachricht", following `runtime.language`) with From, Date, Subject, To and Cc, then the original text (HTML converted, cut at `policy.body_max_chars`), and attaches the original's attachments unless `forward_attachments` is `false`. Without `subject` it becomes "Fwd: ..." ("WG: ..." in German). A forward is not threaded and cannot be combined with `in_reply_to_uid`
- Results and previews list each attachment with filename, content type, size and SHA-256. The audit log records only the number of attachments and the forwarded uid

**get_attachment details**

- The attachment index is the position in `get_email`'s `attachments` list (starting at 1). `get_email` also returns `draft` (the `\Draft` flag)
- At most 5 MiB decoded. Larger attachments are refused from their BODYSTRUCTURE size before anything is downloaded
- `text/*`, JSON, XML and YAML are returned as UTF-8 text inside the untrusted-content markers, cut at `policy.body_max_chars`; PNG, JPEG, GIF and WebP as MCP image content; everything else as an embedded resource (`imap-attachment:///` URI, base64 blob). The server never converts, renders or extracts text from files
- The structured result has the SHA-256 of the content, so a client can check what it received. The audit log records folder, uid, index, size and kind, never the content

**update_draft details**

- IMAP messages cannot be changed. A mail client that edits a draft saves a new message and removes the old one, so folder + UID + UIDVALIDITY identify exactly the version that was read. When that UID no longer exists in the Drafts folder or is flagged `\Deleted`, nothing is saved: the server looks the draft up by its Message-ID (from the old version or the `message_id` argument) and names the current version, which the caller reads again before applying its change. A `message_id` that does not match the UID is refused
- Only the Drafts folder (auth.oauth.folders.drafts or the `\Drafts` special use). Fields that are not given are taken from the current version; `remove_attachments` leaves out attachments by index; all other attachments are copied byte for byte (at most 15 MiB together). The body is replaced completely; an HTML or truncated body cannot be kept and requires a new `body`
- The new version keeps the Message-ID, In-Reply-To and References and gets `\Draft \Seen`. Order: APPEND the new version, then UID MOVE the old one to the trash folder (resolved like `trash_email`, including `policy.trash_folder`). Without MOVE, without a unique trash folder or when the move fails, the old version stays and `warning` says that there are two versions. Nothing is flagged `\Deleted` or expunged
- The audit log records the uid, which fields were changed, recipients, subject and body length (not the body), the outcome and the number of attachments

**server_capabilities details**

- Logs in to IMAP (CAPABILITY, folder list), SMTP (connect with implicit TLS and AUTH, then QUIT; no message) and ManageSieve (verified STARTTLS, login, script list). It never sends mail, never reads Sieve script sources or messages and changes nothing
- Reports the IMAP capability tokens and whether `MOVE`, `UIDPLUS`, `SPECIAL-USE`, `NAMESPACE` and `IDLE` are there; the drafts, sent and trash folders as the other tools would resolve them (with the reason when the trash is ambiguous); whether SMTP and ManageSieve work and whether Sieve offers `fileinto`; the PHP version, SAPI, memory and time limits; and `features`, which tools can work with this server
- Error texts are fixed strings; server responses and exception messages are never returned. Hosts and ports are the configured ones
- SMTP and ManageSieve are skipped (`ok: null`) when less than 11 seconds of the request budget remain
- The result is stored per account (hashed name) in `runtime.storage_dir/capabilities` for 24 hours. While the last result says ManageSieve is unavailable, `list_rules`, `preview_rule` and `create_rule` are not listed; a skipped check or no result hides nothing. Calling the tool again refreshes the result
- `bin/check-compat.php` produces the same report from the command line, without OAuth, for setting up a new hoster

**create_folder details**

- Creates exactly one folder with IMAP `CREATE`. The name is the full name below `INBOX`, written with the hierarchy delimiter the server reports for INBOX (for example `INBOX.Streaming` with `.`, `INBOX/Streaming` with `/`). Servers without a hierarchy below INBOX are refused
- Strict name rules: no empty name parts, no parts starting or ending with spaces, no control or invisible format characters, no wildcards (`*`, `%`), no `"` or `\`, and no `/` or `.` unless that is the delimiter; at most 10 levels below INBOX and 255 characters. Other namespaces are refused
- The parent folder must exist (it may be non-selectable). Parents are never created, so the call never creates more than one folder. A name that differs from an existing folder only in capitalisation is refused
- The folder must be allowed by `policy.allowed_folders`
- An existing folder is a success with `created: false` and no IMAP command. If `CREATE` fails because another client created the folder at the same moment, the result is the same. After `CREATE` the folder list is read again; if the folder is not listed, the call returns an error
- The folder is not subscribed, renamed or deleted, and no messages or rules are changed. It can then be used by `search_emails`, `move_email` and `preview_rule` like any other folder

**prepare_email / send_email details**

Sending is a two-step process and both tools must be enabled.

- `prepare_email` validates To and Cc (together at most 50), the subject and a UTF-8 plain-text body (at most 100,000 characters), sets the signed-in account as sender and creates an immutable preview with its Message-ID. Nothing is sent. No Bcc and no free choice of SMTP server. Attachments and forwarding work as in `save_draft` (see "Attachments and forwarding"); the preview lists every attachment
- The preview is valid for 15 minutes and bound to the account, the OAuth client and the login (grant)
- The client must show sender, all recipients, subject and the complete body to the user and obtain explicit approval. Only then may it call `send_email` with the `send_id` and the exact confirmation string `SEND <send_id>`. Changed content needs a new preview and new approval. The confirmation is an obligation of the client: the server cannot prove that a person approved, and email content never authorizes sending
- SMTP uses the configured endpoint (`auth.oauth.smtp`, default the IMAP host on port 465) with implicit TLS, certificate and host name verification, and the signed-in account's credentials. No failover and no automatic retries
- Each `send_id` triggers at most one SMTP attempt (exclusive file lock, state written before SMTP). After a crash or timeout the state stays uncertain and is not retried automatically
- After SMTP accepts the message, a copy is appended with `\Seen` to the Sent folder (special use, or `auth.oauth.folders.sent`, which must be allowed by the policy). The Sent folder is resolved before SMTP, so a missing Sent folder prevents sending. A failed Sent copy is reported and never leads to a second SMTP attempt
- The private outbox is `runtime.storage_dir/outbox` (directory 0700, files 0600). Bodies and recipients are removed after expiry or after the sending attempt; minimal receipts remain to prevent repeats. `php bin/purge-email-previews.php` removes expired previews and can run as a scheduled task

**Rule tool details (ManageSieve)**

- Connection per request to `auth.oauth.sieve` (default the IMAP host on port 4190) with mandatory STARTTLS, certificate and host name verification, no referrals, then SASL PLAIN with the signed-in account
- `list_rules` returns script names, the active script, their sources and a state fingerprint; it is not a full parser of existing rules. Sources are untrusted configuration data. With `names_only: true` it only authenticates and returns names, the active name and the capabilities (no GETSCRIPT, no CHECKSCRIPT)
- `preview_rule` builds a rule from a header comparison (From, To, Cc, Subject or List-Id; `contains` or `is`) and an existing allowed folder. The only action is `fileinto` followed by `stop`; existing messages are not touched. CHECKSCRIPT checks the syntax without storing anything on the server. The preview is valid for 15 minutes, stored privately and bound to the OAuth client and grant
- `create_rule` expects the preview ID and exactly `CREATE <preview_id>`, after the client has shown the complete preview and source and obtained explicit approval
- Existing scripts are preserved: when an active script exists, a new script includes it (`include :personal`) and adds the new rule after it, so existing rules (and their `stop`) run first. The old script is neither overwritten nor deleted. Further rules are appended only to a script whose fingerprint matches the private register. External scripts with `return`, `include` or `global` are refused conservatively
- Before writing, the server checks the folder again, compares the full script state with the preview, writes a private backup and a one-time marker under `runtime.storage_dir/rules`, stores the new script inactive, checks again and only then activates it. Uncertain results are never retried automatically. ManageSieve has no atomic compare-and-swap, so a concurrent change in another client (for example webmail) cannot be excluded completely
- No forwarding, automatic replies, deletion or raw Sieve input

## 7. Authentication and security requirements

The endpoint is exposed to the Internet, so authentication, source restrictions and least privilege are applied in several layers. The server refuses to start with an insecure configuration.

**Authentication**

- The only sign-in is OAuth with an IMAP login (below). Users enter their mail address and password on the login page
- The former static Bearer token mode (configuration with fixed tokens) was removed upstream: it needed mail passwords in the configuration file and would have doubled the defences to maintain. If the configuration contains `accounts`, `auth.tokens` or `auth.mode`, the server refuses to start and explains the migration
- Session IDs, tool arguments and `clientInfo` are never used for authentication

**OAuth with an IMAP login**

Authentication is the IMAP login itself. The mail password is stored in plain text neither on the server nor in the client. Accounts are managed in one place: the mail hosting.

1. The client starts the OAuth authorization flow and the login page `https://mcp.example.com/mcp/authorize` opens
2. The user enters mail address and password; the server checks them with a real IMAP login
3. On success, "mail address, password, expiry, token ID" are encrypted with the server's key (libsodium AEAD) and issued as the access token
4. Later requests decrypt the token and connect to IMAP with it. The server has no password store

- The server is both the resource server and a small authorization server. It supports Protected Resource Metadata (RFC 9728), Authorization Server Metadata (RFC 8414), PKCE, the `resource` parameter (RFC 8707) and audience checks
- Clients are pre-registered in the configuration (client ID, optional secret). Dynamic Client Registration is not implemented. Client ID Metadata Documents are not supported yet
- Only tokens the server issued for itself are accepted (no token passthrough)
- Access tokens are short-lived (default 1 hour, `auth.oauth.access_ttl_sec`). After expiry, the client gets a new one with the refresh token without user interaction
- Refresh tokens are sealed too and are extended on each use. Every refresh issues a new refresh token whose expiry is `auth.oauth.refresh_ttl_days` days (default 30) after issue. As long as the client keeps using it, no new login is needed; only after a longer pause does the user have to enter address and password again. There is no maximum since the first login
- A used refresh token cannot be used again (its token ID is recorded until it expires: OAuth 2.1 refresh token rotation). Reuse revokes the whole login (grant). Each refresh checks the IMAP login again; on failure no new token is issued
- User experience: address and password are entered only at the first connection. A new login is needed after a pause longer than the refresh period, after the mail password was changed, after a grant was revoked or the key replaced, or after the connector was registered again
- The login page limits attempts and only accepts configured mail domains (`allowed_email_domains`, required) and, optionally, exact addresses (`allowed_emails`). Both are required defences because the login page cannot be IP-restricted (see "Source restrictions"). It also protects against CSRF and forbids embedding (`Content-Security-Policy: frame-ancestors 'none'`)
- Individual revocation uses a small revocation list (grant IDs); revoking everyone means replacing the key. Changing the mail password makes old tokens fail at the next IMAP login
- The authorization server is implemented in the project. Cryptography uses PHP's standard sodium extension (`ext-sodium`); no OAuth dependency is added
  - Reason: libraries such as `league/oauth2-server` cover only the authorization and token endpoints; the MCP-specific parts (Protected Resource Metadata, authorization server metadata, `resource` checks, `iss`, the login page, used-ID records) would still have to be written. Their access tokens are signed JWTs whose content is readable, which does not fit sealing a password inside
  - Narrow scope: authorization code flow (PKCE with S256 only) and refresh only. Pre-registered clients only
  - Quality: the requirements of OAuth 2.1, the OAuth security BCP (RFC 9700) and the MCP authorization specification are listed with a test for each item (see [docs/oauth.md](oauth.md))
- Limit: if both the server's key and a token are stolen, the password leaks. That needs more than a plain-text configuration file would, but a dedicated mailbox for the AI is still recommended
  - Authorization codes also seal the password and travel in the browser redirect (URL), so they may end up in client-side access logs. They cannot be read without the key, expire after 5 minutes and work only once
  - In typical OAuth a leaked token does not leak the password. This design differs because the IMAP server does not support OAuth (XOAUTH2), so someone has to hold the password. Compared with a server-side password store (tokens being mere reference IDs), a compromise of the server alone does not leak passwords here; both key and token are needed
- About state: no resident process and no session. Token and authorization code contents are sealed and held by the client, not stored on the server. For OAuth's requirements, only the following short-lived, small records are kept in files (`runtime.storage_dir`):
  - IDs of used authorization codes (until about 10 minutes after issue; authorization codes are single-use in OAuth 2.1)
  - IDs of used refresh tokens (until the token's expiry)
  - IDs of revoked grants (until every refresh token of the grant would have expired)
  - Attempt counters of the login page and the token endpoint (lockout)
- Alternative: receiving credentials in a request header, for environments where no login page can be hosted, remains a future option (low priority, because the password would stay in the client configuration)

**OAuth implementation details**

The mapping between requirements and tests is in [docs/oauth.md](oauth.md).

- Configuration: `auth.oauth` is required. `accounts` and `auth.tokens` are not allowed (no passwords in the configuration)
- URLs (example: MCP at `https://mcp.example.com/mcp`)
  - Issuer: `https://mcp.example.com/mcp` (the `resource` without a trailing slash)
  - Login page: `/mcp/authorize`, token endpoint: `/mcp/token`
  - Protected Resource Metadata: `/mcp/.well-known/oauth-protected-resource` (the 401 `WWW-Authenticate` header points to it)
  - Authorization server metadata: `/mcp/.well-known/openid-configuration`, which MCP clients try and which lives inside the MCP path. `/.well-known/oauth-authorization-server/mcp` and `/.well-known/oauth-protected-resource/mcp` at the site root return the same documents when they reach `index.php` (automatically when the document root is `public/`, otherwise with a rewrite rule at the site root)
  - `public/.htaccess` passes every path to `index.php`, which routes by path. No other file in `public/` is served
- Scope: only `mail`. Which tools exist is decided by `tools.*`
- Sealed tokens: access tokens, refresh tokens, authorization codes and login page requests are all sealed with XChaCha20-Poly1305 (sodium). Each type has a prefix (such as `pim_at_`) and the type is part of the associated data, so one type cannot be used as another
- Lifetimes: authorization code 5 minutes, login page 10 minutes, access and refresh tokens as configured (above)
- Login page defences: a cookie (HttpOnly, Secure, SameSite=Lax) holding the same value as the sealed login request prevents CSRF. Origins other than the server's own are refused. `Content-Security-Policy` (`frame-ancestors 'none'`, `form-action` limited to the server and the redirect target) and `X-Frame-Options: DENY` are sent. The redirect target's host name and the client name are shown
- Login page language: the browser's `Accept-Language` decides between English and German; when it asks for neither, `runtime.language` is the fallback (English for `ja`). English is the default. German uses Swiss spelling
- Clients: pre-registered in the configuration (`id`, `secret_hash`, `redirect_uris`, `name`, `any_source_ip`). Secrets are created with `bin/generate-client-secret.php`; only the hash is written. Clients without a secret are public clients (PKCE only) and produce a warning
- `any_source_ip: true` (only allowed with a `secret_hash`): that client may use the token endpoint and `/mcp` from any IP address. The client secret replaces the IP check at the token endpoint, and outside the IP allow list `/mcp` accepts only tokens issued to such a client. Metadata is then reachable from any IP
- Revocation: per login (grant) with `php bin/revoke-grant.php <grant>`. The grant ID is recorded in the audit log (`oauth_login` and others). Revoking everyone means replacing `auth.oauth.key` (`bin/generate-key.php`)
- Audit log: `oauth_login`, `oauth_login_failed`, `oauth_token`, `oauth_grant_failed`, `oauth_client_failed`, `oauth_refresh_reuse`, `oauth_code_reuse`. The account is recorded as the mail address; passwords and tokens are never recorded
- `bin/check-config.php` shows the URLs, clients and domains. With `--login user@example.com` it asks for the password, logs in to IMAP and detects the drafts folder (the password is not stored)

**Source restrictions**

- Requests not made over HTTPS are refused with `403` on every route (MCP, login page, token, metadata). There is no redirect to HTTPS (by the time a redirect arrives, password or token have already been sent in the clear; a refusal makes the mistake visible). HTTPS is detected only from web server variables (`HTTPS`, `REQUEST_SCHEME`), never from client-controlled headers such as `X-Forwarded-Proto`. Only an `http://` `resource` (local testing on localhost) allows plain HTTP
- Allowed IP ranges (CIDR) can be configured in `auth.allowed_ips`. Use the client provider's published egress ranges and, for clients that connect from your own device (such as Claude Code), your own address. An empty list means no restriction and produces a warning
- `public/.htaccess` contains an optional, commented IP rule; PHP checks again in any case
- Repeated authentication failures lock the IP out temporarily (default: 10 failures in 10 minutes block for 15 minutes; file-based). Counted are login page failures (per IP and per mail address) and failed client authentication at the token endpoint. Token failures at the MCP endpoint are only logged, not counted: sealed tokens cannot be guessed, and the source is a cloud provider's address shared by all its users, so counting would let anyone lock out the owner, and token-less reconnect requests would count too
- Restrictions differ by endpoint:
  - MCP endpoint, token endpoint and metadata (`/.well-known/…`): called by the client's servers, so restricted by IP range (except for `any_source_ip` clients, see above)
  - Login page (`/authorize`): opened by the user's browser (including phones and on the road), so it cannot be IP-restricted. It is assumed open to the whole Internet; attempt limits (per IP and per address), the allowed mail domains and addresses, CSRF protection and no embedding are mandatory so that it does not become an open door for trying IMAP passwords

**Least privilege (secure defaults)**

- By default only reading and saving drafts are enabled. Sending, rules and moving must be enabled one by one in `tools`
- Sending is possible only through an immutable preview (`prepare_email`) and the exact confirmation string (`send_email`). The client must show the complete preview and obtain explicit approval; the server cannot verify that a person approved
- Access can be restricted to listed folders (`policy.allowed_folders`)
- Recommended: create a dedicated mail account for the AI and limit what reaches it with forwarding

**Prompt injection**

- Even if a received message contains malicious instructions, with the default tools this server cannot send mail, so leaks of the kind "make it forward mail outside" cannot happen through this server
- When `send_email` is enabled, the confirmation step is the defence: the client must show the full preview and ask the user. A client that does not enforce this can be misled into sending. Mail content never counts as approval
- Remaining risks: drafts with inappropriate content or recipients, the AI's answers themselves being steered, and leaks through other connectors in the same conversation that can send or write externally
- Measures: bodies wrapped in delimiters, warnings in tool descriptions, write tools disabled by default, a person checks recipients and content before sending

**Credentials and file layout**

- The configuration file, logs and lockout records are outside the public directory. Only `index.php` and `.htaccess` are public
- The configuration file's mode is 600. It is checked at start-up and a warning is logged if it is more permissive
- IMAP, SMTP and ManageSieve connect over TLS only and verify certificates. Plain-text connections are not supported

**Audit log**

- Every `tools/call` is recorded (time, source IP, account (mail address), OAuth client, grant, tool name, argument summary, result, duration, `clientInfo`)
- Authentication failures (reason only), valid tokens refused because of the source IP (`ip_refused`) and the start of a lockout are recorded too. Requests refused during a lockout are not recorded one by one (so logs cannot fill the disk)
- The argument summary contains only the fields each tool allows (allow-list approach). Drafts record recipients and subject; bodies and tokens are never recorded

## 8. Configuration file

The configuration is `config.php` outside the public directory, a PHP file returning an array. Its path is the app root's `config.php` (see `public/index.php`) or the `PHP_IMAP_MCP_CONFIG` environment variable. The server refuses to start when required keys are missing or values are insecure.

```php
<?php
// <app root>/config.php  (outside public/, mode 600)
return [
    // No mail passwords here: users enter them on the login page (see "7. Authentication and security requirements")
    'auth' => [
        'oauth' => [
            'resource'              => 'https://mcp.example.com/mcp',  // the MCP URL registered in the client
            'key'                   => 'base64:...',                   // bin/generate-key.php
            'imap'                  => ['host' => 'mail.example.net', 'port' => 993, 'encryption' => 'ssl'],
            'allowed_email_domains' => ['example.com'],                // required: domains that may sign in
            'allowed_emails'        => ['user@example.com'],           // optional: exact addresses (in addition)
            'access_ttl_sec'        => 3600,  // access token lifetime (60 to 86400)
            'refresh_ttl_days'      => 30,    // each refresh extends the login by this many days (1 to 365)
            'clients'               => [[
                'id' => 'claude', 'secret_hash' => 'sha256:...',   // bin/generate-client-secret.php; null = public client
                'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'name' => 'Claude',
                // 'any_source_ip' => true,  // only with secret_hash: token endpoint and /mcp from any IP
            ]],
            'folders'               => ['drafts' => null, 'sent' => null], // null = detect from special use
            'smtp'                  => ['host' => null, 'port' => 465],    // send_email; null = the IMAP host
            'sieve'                 => ['host' => null, 'port' => 4190],   // rule tools; null = the IMAP host
        ],
        'allowed_ips'     => ['203.0.113.0/24'], // not applied to the login page; empty = no restriction (warning)
        'allowed_origins' => [],
        'lockout'         => ['max_failures' => 10, 'window_sec' => 600, 'ban_sec' => 900],
    ],
    'tools' => [
        'list_folders'  => true,
        'search_emails' => true,
        'get_email'     => true,
        'get_attachment' => false,
        'save_draft'    => true,
        'update_draft'  => false,
        'prepare_email' => false,
        'send_email'    => false,
        'list_rules'    => false,
        'preview_rule'  => false,
        'create_rule'   => false,
        'move_email'    => false,
        'create_folder' => false,
        'trash_email'   => false,
        'set_flags'     => false,
        'server_capabilities' => false,
    ],
    'policy' => [
        'allowed_folders'    => [],      // empty = all folders
        'search_limit_max'   => 50,      // 1 to 50
        'body_max_chars'     => 20000,   // 1 to 200000
        'deny_move_to_trash' => true,
        'trash_folder'       => null,    // trash_email target; null = detect it
    ],
    'runtime' => [
        'timezone'           => 'UTC',   // default UTC
        'language'           => 'en',    // en, de or ja: reply quote header and login page fallback
        'imap_timeout_sec'   => 10,      // 1 to 60
        'request_budget_sec' => 25,      // 1 to 300
        'storage_dir'        => __DIR__ . '/var',  // logs, lockout, OAuth IDs, outbox, rules
        'log_level'          => 'info',  // debug, info, warning, error
    ],
];
```

**Start-up validation**

- Without `auth.oauth` (key, clients, allowed domains) the server does not start (publishing without authentication is impossible)
- Unknown keys are errors (so a typo such as `allowed_ip` cannot silently remove a restriction)
- `imap.encryption` is `ssl` (implicit TLS) or `starttls` only. Plain-text connections cannot be configured
- `any_source_ip` without `secret_hash` is an error
- Errors are reported together; messages name keys only, never values (passwords and the like)
- When start-up is refused, the response is `500` (`Server configuration error`); details go only to the server's error log
- A configuration file inside the public directory or with permissive mode produces a warning in the log
- The CLI `php bin/check-config.php` validates the configuration. With `--login <address>` it asks for the password, logs in to IMAP and detects the Drafts folder (the password is not stored)

## 9. Non-functional requirements

Every request connects to IMAP and disconnects, and answering reliably within PHP's execution time limit has top priority.

| Item | Requirement |
| --- | --- |
| Response time | p95 within 3 seconds for `search_emails` (20 results) and `get_email`, including the IMAP connection on the same host |
| Time budget | 25 seconds per request by default (`runtime.request_budget_sec`). If it is about to run out, partial results and next\_cursor are returned. IMAP connection timeout 10 seconds |
| Amount fetched | Lists fetch headers and the start of the body only. Bodies are truncated at 20,000 characters and the truncation is reported |
| Memory | Within 128 MB per request. Attachment contents are loaded only one at a time by `get_attachment` (at most 5 MiB) and `update_draft` (at most 15 MiB together) |
| Character encoding | ISO-2022-JP, Shift\_JIS, EUC-JP and other charsets, MIME-encoded headers and IMAP modified UTF-7 folder names are converted correctly to UTF-8. Unconvertible characters become replacement characters, not errors |
| Mail created | UTF-8. Subjects encoded with RFC 2047. Non-ASCII display names handled correctly |
| Logs | JSON Lines, one file per day, kept for 30 days. Passwords, tokens and bodies are never logged |
| Dependencies | Runtime dependencies are kept small (webklex/php-imap, symfony/mime, symfony/mailer, pear/net_sieve). Composer versions are locked (composer.lock) |
| Maintainability | PSR-12, PHPStan level 8, `declare(strict_types=1)` in every file |
| Availability | No resident process: it works whenever the web server works. Cron is optional (purging expired email previews) |

## 10. Distribution, installation and OSS maintenance

**Distribution**

- The GitHub repository (install with Composer)
- Releases are deployed from Git with a separately built `vendor` directory (see [docs/deployment.md](deployment.md))

**Installation (summary)**

The full procedure, including the release receiver and optional push-to-deploy, is in [docs/deployment.md](deployment.md); OAuth client setup is in [docs/oauth.md](oauth.md).

1. Put the application outside the public web root and point the (sub)domain's document root to its `public/` directory
2. Install the production dependencies with PHP 8.4 (`composer install --no-dev`)
3. Copy `config.example.php` to `config.php`, edit it and `chmod 600` it
4. Create the key with `php bin/generate-key.php` and client secrets with `php bin/generate-client-secret.php`; write the key and the secret hashes into the configuration
5. Check the IMAP connection with `php bin/check-config.php --login user@example.com`
6. Register the URL in the client, enter client ID and secret, then sign in on the login page with mail address and password

On hosting where the document root cannot be changed, upstream's approach still works: copy `public/index.php` and `public/.htaccess` into a directory such as `public_html/mcp/`, adjust the app root in `index.php`, and forward `/.well-known/oauth-authorization-server/mcp` (and `/.well-known/oauth-protected-resource/mcp`) at the site root to `mcp/index.php`.

**OSS maintenance**

- License: Apache-2.0, as upstream. `LICENSE` and `NOTICE` keep the upstream copyright notice
- Documents: README, SECURITY.md (how to report vulnerabilities), CHANGELOG, CONTRIBUTING
- Documentation language: English
- Vulnerability reports: only through GitHub private vulnerability reporting
- The README must state: the software has full access to the mailbox, the prompt injection risk, and the recommended setup (dedicated account, drafts reviewed by a person, write tools only when needed)
- Versioning: SemVer. Changes that break existing configuration files raise the major version
- CI: GitHub Actions with coding style, PHPStan, unit tests, HTTP/OAuth smoke tests, deployment script tests and integration tests (PHP 8.4)

## 11. Test strategy and acceptance criteria

Testing has two layers: automated tests with test mail servers replacing the real IMAP server, and manual checks on the real hosting.

**Automated tests**

- Unit tests (PHPUnit): JSON-RPC parsing, authentication, IP checks, policy, charset conversion, argument validation, OAuth flow, SMTP outbox and rules with fakes
- Integration tests: all tools against Courier-IMAP and Dovecot in Docker. Both must pass
- ManageSieve integration test against Dovecot with Pigeonhole: verified STARTTLS, login, CHECKSCRIPT, PUTSCRIPT, SETACTIVE, preservation of existing scripts (test account only)
- HTTP and OAuth smoke tests against a local server (`tests/e2e/ci-smoke.sh`, `tests/e2e/oauth-smoke.sh`)
- Deployment tests (`tests/e2e/deploy-release-test.py`) in disposable Git repositories, without SSH or mail
- Japanese and other non-ASCII fixtures: ISO-2022-JP, Shift\_JIS, HTML-only, non-ASCII folder names, attachments

**MVP acceptance criteria**

- [ ] Can be registered as a custom connector and `search_emails` works, including from a mobile app
- [ ] "Summarize the mail from X last week" and "Draft a reply" succeed in sequence; the draft appears threaded in the mail client's drafts folder and can be sent from there
- [ ] Requests without or with a wrong access token are refused with `401` and logged
- [ ] Requests from IPs that are not allowed are refused with `403`
- [ ] Disabled write tools do not appear in `tools/list` and are refused when called by name
- [ ] Sending is possible only with `prepare_email` and `send_email` enabled, through a preview and the exact confirmation string
- [ ] ISO-2022-JP subjects and bodies are readable without garbling
- [ ] No configuration file or log is reachable in the public directory (`https://…/mcp/config.php` and similar cannot be accessed)
- [ ] p95 response time within 3 seconds (measured 100 times on the real hosting)

**v0.2 acceptance criteria (quoting in `save_draft`)**

- [x] Without `quote` (or with `none`), the same draft as in v0.1 is created
- [x] With `quote: "full"`, the body of a text message is placed below the reply character for character, each line prefixed with "> " (empty lines ">"), with the quote header line above it
- [x] In messages with earlier quotes, those lines become one level deeper ("> >")
- [x] Replies to HTML-only messages quote the text conversion
- [x] Messages mixing Japanese, ASCII, full-width brackets and emoji (including ISO-2022-JP and Shift\_JIS) are quoted without garbling
- [x] Beyond `max_quote_chars` the quote is cut, the truncation line is added and `quote_truncated` is `true`
- [x] `quote` other than `none` without `in_reply_to_uid` is refused
- [x] The audit log contains no quoted content
- [x] A saved draft opened in a mail client shows the quote correctly and can be sent (checked upstream on real hosting)

## 12. Development process and open questions

This specification is kept in the repository as `docs/SPEC.md`. Features that are not in it are proposed first; the specification is updated before the code. Each milestone runs "plan → implement test-first → acceptance check".

**Rules for development (also for AI coding assistants)**

- `docs/SPEC.md` is the source of truth. Features not in it are not added, only proposed
- PHP 8.4, `strict_types`, PSR-12, PHPStan level 8. No ext-imap
- `composer test`, `composer stan` and `composer cs` pass after every change
- No credentials, real mail addresses or tokens in code, tests or commits
- Changes that loosen security defaults (such as enabling write tools by default) need a human decision

**Milestones (upstream)**

1. **M0 Groundwork**: repository, Composer, PHPUnit, PHPStan, CI, test mail servers in Docker
2. **M1 Protocol layer**: 2026-07-28 `server/discover`, header validation, `tools/list` with a dummy tool; 2025-11-25 `initialize` / `ping` compatibility
3. **M2 Authentication and defences**: Bearer tokens (removed after M5), IP restriction, Origin check, lockout, audit log, configuration validation
4. **M3 Read tools**: `list_folders`, `search_emails`, `get_email`, Japanese charsets
5. **M4 Drafts**: `save_draft` (with reply threading)
6. **M5 OAuth with IMAP login**: login page, sealed tokens, Protected Resource Metadata, no passwords in the configuration
7. **M6 Real-environment checks**: deployment on shared hosting and acceptance checks with real clients (v0.1)
8. **M7 Publication**: README, SECURITY.md, CHANGELOG, CONTRIBUTING, license; public release with private vulnerability reporting enabled
9. **M8 v0.2**: quoting in `save_draft`

**Fork additions**

- Exact address allow list, SMTP sending with preview and confirmation, ManageSieve rules, `move_email`, `create_folder`, `trash_email`, `any_source_ip`, English/German login page, configurable SMTP and ManageSieve hosts, release deployment scripts (see "2. Scope")

**Open questions**

- [ ] Which MCP version (2026-07-28 / 2025-11-25) each client speaks, and how it handles pre-registration, PKCE and metadata. Upstream confirmed that claude.ai connects with pre-registration, PKCE and metadata, speaks `2026-07-28`, uses `https://claude.ai/api/mcp/auth_callback`, sends the `resource` without a trailing slash, and refreshes automatically
- [ ] Whether clients of version `2025-06-18` must be supported (their method shapes used here are the same as 2025-11-25)
- [ ] When to migrate to the official PHP SDK (`mcp/sdk`)
- [ ] What to do about the old illuminate 5.4 packages pulled in by `webklex/php-imap`. Only its connection and command layer is used; either webklex's dependencies get updated or it is replaced by a minimal implementation
- [ ] Which metadata location clients actually use (inside the MCP path or at the site root)
- [ ] A display name for the draft's From (for example from the login page, the Sent folder or per-domain configuration). Some mail clients (for example classic Outlook) keep the draft's From when sending, so the recipient sees only the address
- [ ] Whether drafts should get a signature, and where it would be configured
- [ ] Whether to support Client ID Metadata Documents (SHOULD in MCP); not needed while pre-registration works
- [ ] Second stage of quoting in `save_draft` (low priority): a `last` mode quoting only the newest part, and removing mailing-list footers with configurable patterns
- [ ] A tool to repair a failed Sent copy after SMTP accepted a message (`sent_copy_failed`)
- [ ] A source-preserving Sieve parser so that existing scripts with `return`, `include` or `global` need not be refused
- [ ] Whether the client confirmation step for `send_email` and `create_rule` is enforced by each client in practice
- [x] License: Apache-2.0
- [x] Implement OAuth in the project rather than with `league/oauth2-server`
- [x] Hidden text in HTML mail (`display:none`, `hidden` attribute, ...) is not removed when converting to text: in `get_email` it is better that hidden instructions are visible to the AI and can be doubted (bodies are wrapped in `<untrusted_email>`); in a `save_draft` quote it is text written by the original sender and does little harm; removing it correctly would need an HTML parser that handles nested elements, and more dependencies

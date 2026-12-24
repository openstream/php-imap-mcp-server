# OAuth guide and requirement checklist

The server is its own small OAuth 2.1 authorization server and the resource server for the MCP endpoint. Users sign in with their mail address and password on the server's login page; the server checks them with a real IMAP login and seals them into the tokens it issues. No mail password is stored in the configuration or on the server. Background and design decisions: [SPEC.md](SPEC.md) chapter 7.

Examples below assume the MCP endpoint `https://mcp.example.com/mcp`. Replace it with your own `auth.oauth.resource`.

## Endpoints and discovery

The issuer is the `resource` without a trailing slash. All endpoints live below it, so they work wherever `index.php` is installed.

| Purpose | URL | Notes |
| --- | --- | --- |
| MCP endpoint (resource) | `https://mcp.example.com/mcp` | `POST` with `Authorization: Bearer <access token>`. Works with or without a trailing slash |
| Login page (authorization endpoint) | `https://mcp.example.com/mcp/authorize` | Opened in the user's browser. Not IP-restricted |
| Token endpoint | `https://mcp.example.com/mcp/token` | `authorization_code` and `refresh_token` grants |
| Protected Resource Metadata (RFC 9728) | `https://mcp.example.com/mcp/.well-known/oauth-protected-resource` | The `WWW-Authenticate` header of every `401` points here |
| Authorization Server Metadata (RFC 8414) | `https://mcp.example.com/mcp/.well-known/openid-configuration` | Inside the MCP path |
| Same documents at the site root | `https://mcp.example.com/.well-known/oauth-authorization-server/mcp`, `https://mcp.example.com/.well-known/oauth-protected-resource/mcp` | Served automatically when the document root is `public/` (every path reaches `index.php`). If the app lives in a subdirectory of another site, forward these paths to its `index.php` with a rewrite rule at the site root |

A `401` from the MCP endpoint looks like this:

```http
HTTP/1.1 401 Unauthorized
WWW-Authenticate: Bearer resource_metadata="https://mcp.example.com/mcp/.well-known/oauth-protected-resource", scope="mail"
```

The authorization server metadata advertises:

- `response_types_supported: ["code"]`, `response_modes_supported: ["query"]`
- `grant_types_supported: ["authorization_code", "refresh_token"]`
- `code_challenge_methods_supported: ["S256"]`
- `token_endpoint_auth_methods_supported`: `client_secret_basic`, `client_secret_post`, plus `none` when at least one public client is configured
- `scopes_supported: ["mail"]`
- `authorization_response_iss_parameter_supported: true`
- no `registration_endpoint` (no Dynamic Client Registration)

Check discovery from a machine whose IP is allowed:

```sh
u=https://mcp.example.com
curl -si -X POST "$u/mcp" -H 'Content-Type: application/json' -d '{}' | grep -iE '^HTTP|^www-authenticate'
curl -s "$u/mcp/.well-known/oauth-protected-resource"
curl -s "$u/mcp/.well-known/openid-configuration"
curl -s "$u/.well-known/oauth-authorization-server/mcp"
```

## Authorization request

Clients use the authorization code flow:

- `response_type=code`, `client_id`, `redirect_uri` (must match a registered URI exactly), `state`
- PKCE is mandatory and only `code_challenge_method=S256` is accepted; `plain` or a missing challenge is refused
- `scope=mail` (the only scope; which tools exist is decided by `tools.*` in the configuration)
- `resource=https://mcp.example.com/mcp` (RFC 8707). Scheme and host are compared case-insensitively and a trailing slash is ignored; any other resource gets `invalid_target`
- Repeated parameters are refused
- Errors found before client and redirect URI are trusted are shown on an error page and never redirected (no open redirector). Later errors are redirected with `error`, `state` and `iss`
- The successful response carries `code`, `state` and `iss` (RFC 9207)

## Login page

- The user enters the mail address and password. The server checks them with an IMAP login against `auth.oauth.imap`
- Only addresses in `auth.oauth.allowed_email_domains` (required) may sign in. If `auth.oauth.allowed_emails` is set, the address must also be in that exact list
- Control characters in the input are refused before the IMAP server is asked
- CSRF protection: the login request is sealed and must match an HttpOnly, Secure, SameSite=Lax cookie; the `Origin` must be the server's own (missing or `null` is refused). The page sends `Referrer-Policy: same-origin`
- No embedding: `Content-Security-Policy` with `frame-ancestors 'none'` and a `form-action` limited to the server and the redirect target, plus `X-Frame-Options: DENY`
- The page shows the client name and the host name of the redirect target
- The login form expires after 10 minutes
- Plain HTTP is refused with an error page (no redirect to HTTPS)

**Languages.** The page is available in English and German. The browser's `Accept-Language` header decides (quality values are respected); when it asks for neither, `runtime.language` is the fallback. English is the default, and `ja` falls back to English on the login page (it only affects the reply quote header). The German texts use Swiss spelling.

## Token endpoint

**Authorization code exchange**

- The code is valid for 5 minutes and can be used once. Reusing a code revokes the whole login that it created (`oauth_code_reuse` in the audit log)
- The `code_verifier` must match the S256 challenge; a wrong verifier does not burn the code
- The code is bound to the client, the redirect URI and the resource

**Client authentication**

- Confidential clients authenticate with HTTP Basic (`client_secret_basic`) or in the body (`client_secret_post`), not both. The secret is compared against its SHA-256 hash
- Public clients (no `secret_hash`) use PKCE only

**Token response**

```json
{"access_token": "pim_at_...", "token_type": "Bearer", "expires_in": 3600, "refresh_token": "...", "scope": "mail"}
```

All responses carry `Cache-Control: no-store` and `Pragma: no-cache`.

## Token lifetimes

| Item | Lifetime | Setting |
| --- | --- | --- |
| Login form | 10 minutes | fixed |
| Authorization code | 5 minutes, single use | fixed |
| Access token | default 3600 s | `auth.oauth.access_ttl_sec` (60 to 86400) |
| Refresh token | default 30 days after its issue, renewed on every refresh | `auth.oauth.refresh_ttl_days` (1 to 365) |

As long as a client keeps refreshing within the refresh period, the user never signs in again; there is no maximum since the first login.

## Sealed tokens

Access tokens, refresh tokens, authorization codes and login requests are sealed with XChaCha20-Poly1305 (libsodium) using `auth.oauth.key`. Each type has its own prefix and the type is part of the associated data, so one type can never be used as another. The access token contains the mail address and password, expiry, token ID, client, grant and audience.

Create the key with:

```sh
php bin/generate-key.php
```

Replacing the key invalidates every issued token: everyone has to sign in again. If both the key and a token are stolen, the password in that token can be recovered; keep the key private (configuration mode 600, outside the web root) and prefer a dedicated mailbox.

## Refresh rotation and reuse detection

- Every refresh issues a new refresh token and records the old one as used until its expiry (OAuth 2.1 rotation)
- Presenting a used refresh token again revokes the whole grant (`oauth_refresh_reuse`), following RFC 9700
- Each refresh checks the IMAP login again. A changed mail password ends the grant; a temporarily unreachable mail server does not cost the refresh token (the token is marked as used only after the IMAP check)
- A refresh for another resource or scope is refused

## Resource server checks

- Only tokens sealed by this server, of the access token type, for this resource (audience) and not expired are accepted; everything else gets `401`
- Tokens are read only from the `Authorization` header, never from the query string
- Tokens of revoked grants and of clients removed from the configuration are refused immediately
- Token failures at the MCP endpoint are logged (`auth_failed` with a reason) but do not count towards the lockout

## Registering clients

Clients are pre-registered in `auth.oauth.clients`. Each entry has:

| Key | Meaning |
| --- | --- |
| `id` | Client ID, 1 to 128 characters of `A-Z a-z 0-9 . _ ~ -`, unique |
| `secret_hash` | `sha256:` and 64 lowercase hex digits for a confidential client, or `null` for a public client (a warning is logged) |
| `redirect_uris` | Non-empty list. Must be `https` or a localhost URL, without fragment. Compared exactly |
| `name` | Shown on the login page (defaults to the ID) |
| `any_source_ip` | Optional, default `false`. See below |

**Confidential client** (for example a cloud-hosted connector):

```sh
php bin/generate-client-secret.php          # prints the secret once and its hash
php bin/generate-client-secret.php --json   # {"secret": "...", "hash": "sha256:..."}
```

Enter the client ID and the secret in the client (for claude.ai: in the custom connector's advanced settings), and put only the hash in the configuration:

```php
'clients' => [
    [
        'id' => 'claude',
        'secret_hash' => 'sha256:...',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        'name' => 'Claude',
    ],
],
```

**Public client** (for example a command-line client with a loopback callback):

```php
[
    'id' => 'cli',
    'secret_hash' => null,
    'redirect_uris' => ['http://127.0.0.1:8765/callback'],
    'name' => 'Command-line client',
],
```

Use the redirect URI that the client actually sends; do not guess callback URLs.

### any_source_ip

Some cloud clients have no published egress IP ranges, so they cannot be covered by `auth.allowed_ips`. Instead of emptying the allow list for everyone, a single confidential client can be exempted:

```php
[
    'id' => 'cloud-bridge',
    'secret_hash' => 'sha256:...',
    'redirect_uris' => ['https://bridge.example.org/oauth/callback'],
    'name' => 'Cloud bridge',
    'any_source_ip' => true,
],
```

- Only allowed together with a `secret_hash`; otherwise the configuration is refused
- That client may use the token endpoint from any IP; its client secret replaces the IP check there. Other clients calling the token endpoint from outside the allow list get `403 access_denied`
- At `/mcp`, requests from outside the allow list are accepted only with a valid token issued to an `any_source_ip` client. A missing or expired token still gets the `401` challenge (so the client can refresh); a valid token of another client gets `403` and an `ip_refused` audit record
- While any such client is configured, the metadata documents are reachable from any IP (they contain nothing secret)
- A warning is logged for each such client

## IP allow list

`auth.allowed_ips` (IP addresses or CIDR ranges) applies to the MCP endpoint, the token endpoint and the metadata, never to the login page, which the user's browser opens from anywhere.

- Use the client provider's published egress ranges for cloud clients and your own address for clients that run on your device
- An empty list accepts every IP and logs a warning
- `public/.htaccess` contains an optional, commented rule that refuses other IPs before PHP runs and leaves `/authorize` open. PHP checks again in any case
- `auth.allowed_origins` lists the browser origins allowed to call the endpoints; a request with an `Origin` header that is not listed gets `403`

## Lockout

`auth.lockout` (defaults: `max_failures` 10, `window_sec` 600, `ban_sec` 900) counts:

- failed logins on the login page, per IP and per mail address
- failed client authentication at the token endpoint, per IP

When the limit is reached, the IP (or address) is refused for `ban_sec` seconds and `lockout_started` is logged. While an IP is banned, the server answers `403` without looking at tokens. Token failures at the MCP endpoint are not counted: sealed tokens cannot be guessed, and cloud clients share egress addresses, so counting would let anyone lock the owner out.

Lockout records are files under `runtime.storage_dir/lockout/`.

## Revocation

- One login (grant): `php bin/revoke-grant.php <grant-id> [path/to/config.php]`. The grant ID appears in the audit log (`oauth_login`, `oauth_token` and `tools/call` records). The revocation is kept until every refresh token of that grant would have expired. The next request with its tokens is refused and the client has to sign in again
- Everyone: replace `auth.oauth.key` with `php bin/generate-key.php`
- Changing the mail password ends every grant of that mailbox at its next IMAP login or refresh

## Audit events

| Event | Meaning |
| --- | --- |
| `oauth_login` | Successful login on the login page (account, client, grant) |
| `oauth_login_failed` | Failed login (no password or address recorded in the failure details) |
| `oauth_token` | Code exchange or refresh |
| `oauth_grant_failed` | Invalid or expired code or refresh token, wrong verifier, resource mismatch |
| `oauth_client_failed` | Unknown client or wrong secret |
| `oauth_refresh_reuse` / `oauth_code_reuse` | Reuse detected; the grant was revoked |
| `auth_failed` | Missing, malformed, expired or revoked token at the MCP endpoint |
| `ip_refused` | A client was refused because of its source IP |
| `lockout_started` | A lockout began |

Passwords and tokens are never logged.

## Checking a configuration

```sh
php bin/check-config.php                          # validates and shows URLs, clients and domains
php bin/check-config.php --login user@example.com # asks for the password and tests the IMAP login
```

## Requirement checklist

Requirements come from the MCP authorization specification (2026-07-28), OAuth 2.1 (draft-ietf-oauth-v2-1) and the OAuth 2.0 Security BCP (RFC 9700). Tests: `tests/Unit/Auth/OAuth/OAuthFlowTest.php` (Flow), `tests/Unit/Auth/OAuth/SealerAndStoreTest.php` (Sealer), `tests/Unit/Config/OAuthConfigTest.php` (Config), `tests/Integration/OAuthImapFlowTest.php` (IMAP), `tests/e2e/oauth-smoke.sh` (E2E).

### Discovery

| Requirement | Source | Implementation |
| --- | --- | --- |
| Protected Resource Metadata with at least one `authorization_servers` entry | MCP (MUST), RFC 9728 | `Metadata::protectedResource` |
| `resource_metadata` in the 401 `WWW-Authenticate` header | MCP, RFC 9728 5.1 | `AccessTokenAuthenticator::challenge` |
| `scope` in `WWW-Authenticate` | MCP (SHOULD) | `scope="mail"` |
| Authorization server metadata where clients look, `issuer` matching | MCP (MUST) | `<issuer>/.well-known/openid-configuration` and `/.well-known/oauth-authorization-server/<path>` |
| `code_challenge_methods_supported` present | MCP (MUST) | `["S256"]` |
| `authorization_response_iss_parameter_supported: true` when `iss` is returned | RFC 9207 2.3 | `Metadata::authorizationServer` |
| No `offline_access` in `scopes_supported` | MCP (SHOULD NOT) | only `mail` |

### Authorization endpoint

| Requirement | Source | Implementation |
| --- | --- | --- |
| Exact match against registered redirect URIs | MCP (MUST), OAuth 2.1 | `OAuthClient::allowsRedirectUri` |
| No redirect before client and redirect URI are trusted | OAuth 2.1 | error page in `AuthorizeEndpoint` |
| Redirect URIs are https or localhost | MCP (MUST) | configuration validation |
| PKCE S256 only | OAuth 2.1, MCP | `AuthorizeEndpoint` |
| Refuse foreign `resource` | RFC 8707 | `invalid_target` |
| `iss` in authorization responses, including errors | RFC 9207 | `AuthorizeEndpoint` |
| Refuse repeated parameters | OAuth 2.1 3.1 | `Request::isRepeated` |
| Login CSRF protection | OAuth 2.1, RFC 9700 | sealed request + cookie + Origin check |
| No control characters in login input | — | `AuthorizeEndpoint` |
| Clickjacking protection | OAuth 2.1 | `frame-ancestors 'none'`, `X-Frame-Options: DENY` |
| Show the redirect host | MCP | login page |
| Login attempt limits per IP and per address | SPEC 7 | `Lockout` |
| Restrict mail domains (and optionally exact addresses) | SPEC 7 | `allowed_email_domains`, `allowed_emails` |
| Authentication is a real IMAP login | SPEC 7 | `CredentialVerifier` |

### Token endpoint

| Requirement | Source | Implementation |
| --- | --- | --- |
| Authorization codes single use | OAuth 2.1 (MUST) | `IdStore::markOnce` (exclusive file creation) |
| Code reuse revokes tokens issued from it | OAuth 2.1 (SHOULD) | grant revoked |
| PKCE verification | OAuth 2.1 | `TokenEndpoint` |
| Code bound to client, redirect URI and resource | OAuth 2.1, RFC 8707 | `TokenEndpoint` |
| Confidential client authentication (Basic or POST) | OAuth 2.1 2.4 | SHA-256 hash comparison |
| Public clients with PKCE only | OAuth 2.1 2.1 | `secret_hash => null` |
| Refresh token rotation | OAuth 2.1, MCP (MUST for public clients) | `TokenEndpoint::refresh` |
| Refresh token reuse revokes the grant | RFC 9700 4.14.2 | `oauth_refresh_reuse` |
| IMAP login re-checked at refresh | SPEC 7 | `CredentialVerifier` |
| `Cache-Control: no-store` | OAuth 2.1 | all responses |
| Short-lived access tokens | MCP (SHOULD) | default 1 hour |

### Resource server

| Requirement | Source | Implementation |
| --- | --- | --- |
| Accept only tokens for this audience | MCP (MUST), RFC 8707 | `aud` check |
| Refuse expired, tampered or other-type tokens with 401 | MCP, OAuth 2.1 | prefix and AEAD associated data |
| Tokens only in the Authorization header | MCP (MUST) | Bearer header only |
| No token passthrough | MCP (MUST NOT) | only self-sealed tokens |
| Revoked grants and removed clients refused | SPEC 7 | `IdStore`, `AccessTokenAuthenticator` |
| Source IP restriction, with per-client `any_source_ip` exception | SPEC 7 | `Guard`, `TokenEndpoint` |

### Transport and storage

| Requirement | Source | Implementation |
| --- | --- | --- |
| HTTPS on all endpoints; plain HTTP refused, not redirected | MCP, OAuth 2.1 1.5 | `Application::handle`, `Request` (web server variables only) |
| No passwords in the configuration | SPEC 7 | `accounts` and `auth.tokens` refused |
| No passwords, tokens or keys in logs or pages | SPEC 7 | audit records grant and client only; key hidden in `__debugInfo` |

### Not implemented

| Item | Status in the sources | Reason |
| --- | --- | --- |
| Dynamic Client Registration | MAY, discouraged | clients are pre-registered |
| Client ID Metadata Documents | SHOULD | to be considered when needed (requires SSRF protection) |
| Incremental scopes | — | single scope `mail`; tools are chosen in the configuration |

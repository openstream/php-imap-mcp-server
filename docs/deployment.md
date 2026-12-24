# Deployment on shared hosting

This guide deploys the server on ordinary shared hosting with Apache and PHP 8.4 over FastCGI (for example Plesk-based shared hosting), without Docker or a VPS. It covers the directory layout, PHP settings, the release receiver over SSH, an optional GitHub Actions push-to-deploy and manual deployment from a trusted machine.

Placeholders used below:

| Placeholder | Meaning |
| --- | --- |
| `https://mcp.example.com/mcp` | Public MCP endpoint (`auth.oauth.resource`) |
| `MCP_DEPLOY_ROOT` | Private app root on the server, the parent of the document root (for example `/srv/mcp-app` as seen in your SSH session) |
| `MCP_HEALTH_URL` | URL the deploy script checks after switching a release, normally the MCP endpoint |
| `ssh -p <port> <user>@<host>` | Your SSH access to the hosting account |
| `mail.example.net` | Your mail server |

OAuth client setup is described in [oauth.md](oauth.md), the configuration keys in [SPEC.md](SPEC.md) chapter 8.

## 1. Layout

```text
MCP_DEPLOY_ROOT/                 # private; a Git checkout of the repository ("bootstrap checkout")
├── public/                      # the only public directory: the (sub)domain's document root
│   ├── index.php
│   └── .htaccess
├── config.php                   # private configuration, mode 600, never in Git
├── var/                         # private runtime data (audit log, lockout, OAuth IDs, outbox, rules), mode 700
├── vendor/                      # only needed before the first release is activated
└── .deploy/                     # release management, never in Git
    ├── current -> releases/<commit>-<digest>
    └── releases/
        └── <commit>-<digest>/   # complete app: code from Git + vendor/ + links to config.php and var/
```

- Point the document root of the (sub)domain to `MCP_DEPLOY_ROOT/public`. Nothing else may be reachable from the web
- `public/.htaccess` sends every path to `index.php`, which also serves the OAuth discovery documents at the site root, so no extra rewrite rules are needed
- `public/index.php` reads the `.deploy/current` link on every request and loads that release's physical path, so FastCGI's realpath cache cannot keep the previous release after a switch or rollback. Without `.deploy/current` it uses the bootstrap checkout itself (`MCP_DEPLOY_ROOT`)
- `config.php` and `var/` stay at the app root and are shared by all releases. OAuth codes, lockouts, logs, send receipts and rule backups survive deployments and rollbacks
- Never run `git clean` or `git reset --hard` in the app root: they would remove `config.php`, `var/` and `.deploy/`

If the document root of an existing site cannot be changed, copy `public/index.php` and `public/.htaccess` into a subdirectory (for example `public_html/mcp/`), adjust the paths in `index.php` to the app root, and forward `/.well-known/oauth-authorization-server/mcp` and `/.well-known/oauth-protected-resource/mcp` at the site root to `mcp/index.php`. The release receiver described below assumes the standard layout.

## 2. Hosting prerequisites

- HTTPS with a valid certificate for the host name of `auth.oauth.resource`. Avoid redirects between hosts (for example `www` or `http` to `https`): clients drop the `Authorization` header on cross-host redirects, and the server refuses plain HTTP instead of redirecting
- PHP 8.4 for the web (FastCGI) with the extensions `iconv`, `json`, `mbstring`, `openssl` and `sodium`. ext-imap is not needed
- `mod_rewrite` and `.htaccess` overrides. The `.htaccess` passes the `Authorization` header to PHP, which some hosts otherwise drop
- Outgoing TLS connections from PHP to the mail server: IMAP (993 or STARTTLS), and if enabled SMTP (465) and ManageSieve (4190)
- SSH access with Git, `tar`, `curl`, a PHP CLI (any version that can compute SHA-256 and parse JSON) and GNU coreutils (`mv -T`) for the release receiver

### PHP settings

| Setting | Recommendation |
| --- | --- |
| `display_errors` | Off. `public/index.php` also turns it off so that dependency notices cannot corrupt JSON responses |
| `log_errors` | On; read problems in the hosting's PHP error log and the audit log under `var/logs/` |
| `max_execution_time` | Above `runtime.request_budget_sec` (default 25 s), for example 60 s |
| `memory_limit` | At least 128 MB |
| `open_basedir` | Must include `MCP_DEPLOY_ROOT` (the parent of the document root), so PHP can read `config.php`, `var/` and `.deploy/`. Do not loosen it beyond that |

### File permissions

```sh
chmod 600 "$MCP_DEPLOY_ROOT/config.php"
chmod 700 "$MCP_DEPLOY_ROOT/var"
```

The server warns in the log when `config.php` is readable by others or lies inside the public directory.

## 3. First installation

1. Clone the repository into `MCP_DEPLOY_ROOT`. For a private repository, use a dedicated read-only deploy key that never leaves the server, and verify the Git host's key strictly (`known_hosts`). The server must later be able to run `git fetch origin main` without interaction
2. Build the production dependencies with PHP 8.4 (section 6) and place a real `vendor/` directory in `MCP_DEPLOY_ROOT` (not a symlink: Composer's optimized autoloader computes paths relative to the real vendor directory)
3. Create the configuration outside `public/`:

   ```sh
   cd "$MCP_DEPLOY_ROOT"
   cp config.example.php config.php && chmod 600 config.php
   php bin/generate-key.php             # value for auth.oauth.key
   php bin/generate-client-secret.php   # hash for auth.oauth.clients[].secret_hash; the secret goes into the client
   ```

   Edit `auth.oauth.resource`, `auth.oauth.imap.host`, `auth.oauth.allowed_email_domains` (and optionally `allowed_emails`), the clients, `auth.allowed_ips`, `runtime.timezone` and `runtime.language`. Keep secrets out of Git and out of the web root; never put mail passwords in the configuration

4. Check the configuration with the PHP 8.4 CLI if the host provides a working one:

   ```sh
   php bin/check-config.php --login user@example.com
   ```

   If the host's PHP 8.4 CLI is not usable, check through HTTPS instead (section 8)

5. Without a `config.php`, the endpoint answers `500` with the JSON-RPC message `Server configuration error`. With a valid configuration, an unauthenticated request gets `401`

## 4. Release receiver over SSH

Releases are activated by `bin/deploy-release.sh`, which receives a tested `vendor` archive on standard input. A dedicated SSH key can only trigger this script through a forced command (`bin/receive-deploy.sh`).

### What a deployment does

`deploy-release.sh <commit> <digest>` (both lowercase hexadecimal, 40 and 64 characters):

1. Changes to `MCP_DEPLOY_ROOT` and takes the lock directory `.deploy/deploy.lock`. A second deployment fails while the lock exists
2. Stores the archive from standard input and verifies its SHA-256 digest against `<digest>`
3. Runs `git fetch origin main` and continues only if `origin/main` is exactly `<commit>`. Superseded builds exit successfully without changing the active release
4. Unless `.deploy/releases/<commit>-<digest>/.complete` exists, creates that directory from `git archive <commit>`
5. Requires that `public/index.php` and `public/.htaccess` of the release are identical to those of the bootstrap checkout. Changes to the public bootstrap need a separate, reviewed `git pull` in the bootstrap checkout first
6. Accepts only `vendor/` entries without `..` in the archive, extracts it into the release and requires `vendor/autoload.php`
7. Links `config.php` and `var` in the release to the shared files with **relative** links (`../../../config.php`, `../../../var`). An SSH session on shared hosting often sees a chroot path, while FastCGI sees the full host path; absolute links valid in one context fail in the other (for example because of `open_basedir`). Relative links work in both
8. Marks the release complete and atomically replaces `.deploy/current` (`ln -s` to `.deploy/current.next`, then `mv -Tf`)
9. Health check: an unauthenticated request to `MCP_HEALTH_URL` must return valid JSON-RPC with HTTP `401` or `403`. Only while `config.php` does not exist is HTTP `500` with `Server configuration error` accepted (OAuth is then reported as not configured)
10. On any failure after the switch, restores the previous `.deploy/current` (or removes it if there was none). The archive, the health response and the lock are always cleaned up

Old releases are kept for diagnosis and rollback; nothing is deleted automatically.

The deploy root and the health URL are taken from the environment variables `MCP_DEPLOY_ROOT` and `MCP_HEALTH_URL`.

### Installing the receiver

1. Generate a dedicated key pair for deployments. Do not reuse a personal key or the server's Git read key. Whoever holds this key can deploy PHP code, so treat it as sensitive
2. Install a private, executable copy of `bin/receive-deploy.sh` outside the web root (for example in `~/.ssh/`) and make it provide `MCP_DEPLOY_ROOT` and `MCP_HEALTH_URL` (forced commands do not read your interactive shell profile, so set them in the copy itself)
3. Restrict the public key in `~/.ssh/authorized_keys`:

   ```text
   restrict,command="/path/to/private/receive-deploy.sh" ssh-ed25519 AAAA... deploy
   ```

The receiver accepts only `deploy <40-hex commit> <64-hex digest>` in `SSH_ORIGINAL_COMMAND`: no `eval`, no interactive shell, no forwarding, no free paths. It then runs `bin/deploy-release.sh` from the bootstrap checkout in `MCP_DEPLOY_ROOT`.

The bootstrap checkout (including `bin/deploy-release.sh`, `public/index.php` and `public/.htaccess`) is not updated by deployments. Update it deliberately:

```sh
ssh -p <port> <user>@<host>
cd "$MCP_DEPLOY_ROOT"
git pull --ff-only
```

A `git pull` alone does not change the active code once `.deploy/current` exists.

## 5. Optional: push-to-deploy with GitHub Actions

`.github/workflows/ci.yml` contains a `deploy` job. It is **disabled by default** and runs only when all of these hold:

- the push is to `main` (never for pull requests)
- the `quality`, `unit` and `integration` jobs passed
- the repository variable `DEPLOY_ENABLED` is `true`

The job runs in the GitHub environment `production` with a non-cancelling concurrency group, so deployments are serialized (the server's lock serializes them as well). It:

1. Builds the locked production dependencies with PHP 8.4:

   ```sh
   composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts --no-plugins
   composer check-platform-reqs --no-dev
   composer audit --locked --no-dev
   tar -czf vendor.tar.gz vendor
   ```

2. Sends the archive over SSH with strict host key checking: `ssh -p "$DEPLOY_SSH_PORT" ... "$DEPLOY_SSH_TARGET" "deploy $GITHUB_SHA <sha256>" < vendor.tar.gz`

Configuration:

| Name | Type | Content |
| --- | --- | --- |
| `DEPLOY_ENABLED` | repository variable | `true` to enable the job |
| `DEPLOY_SSH_TARGET` | repository variable | `<user>@<host>` |
| `DEPLOY_SSH_PORT` | repository variable | SSH port |
| `DEPLOY_SSH_KNOWN_HOSTS` | repository variable | The server's verified host key lines (`known_hosts` format). Obtain them over a trusted channel; do not rely on an unverified `ssh-keyscan` or disable host key checking |
| `DEPLOY_SSH_KEY` | secret (preferably in the `production` environment) | Private key of the dedicated deployment key pair restricted by the forced command |

External actions in the workflow are pinned to commit IDs. No mail credentials are needed for any test.

## 6. Building vendor with PHP 8.4

Some shared hosts lack a working PHP 8.4 CLI even though the web runs PHP 8.4. Do not run Composer there with an older CLI and `--ignore-platform-reqs`. Build `vendor/` elsewhere with PHP 8.4 from the exact commit you deploy:

```sh
rev=$(git rev-parse origin/main)
work=$(mktemp -d)
git archive "$rev" | tar -xf - -C "$work"
cd "$work"
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts --no-plugins
composer check-platform-reqs --no-dev
composer audit --locked --no-dev
tar -czf vendor.tar.gz vendor
sha256sum vendor.tar.gz        # or: shasum -a 256 vendor.tar.gz
```

Use the same PHP minor version as the web server where possible (for example a local PHP 8.4 container). `composer.json` pins Composer's platform to PHP 8.4, and `composer.lock` must be committed; whenever the lock file changes, deploy a freshly built `vendor`.

## 7. Manual deployment from a trusted machine

Push the commit to `main` first: the server deploys only the current tip of `origin/main`. Then build `vendor.tar.gz` as in section 6 and send it.

With the restricted deployment key (forced command):

```sh
digest=$(sha256sum vendor.tar.gz | cut -d ' ' -f 1)
ssh -p <port> -i ~/.ssh/deploy_key <user>@<host> "deploy $rev $digest" < vendor.tar.gz
```

With a normal SSH login, call the script directly and provide the environment:

```sh
ssh -p <port> <user>@<host> \
  "MCP_DEPLOY_ROOT=$MCP_DEPLOY_ROOT MCP_HEALTH_URL=https://mcp.example.com/mcp sh $MCP_DEPLOY_ROOT/bin/deploy-release.sh $rev $digest" \
  < vendor.tar.gz
```

Expected output: `Release <commit> activated; unauthenticated HTTPS check passed (HTTP 401).`

## 8. Checks after deployment

From a machine whose IP is in `auth.allowed_ips`:

```sh
u=https://mcp.example.com
curl -si -X POST "$u/mcp" -H 'Content-Type: application/json' -d '{}' | grep -iE '^HTTP|^www-authenticate'   # 401
curl -s "$u/mcp/.well-known/oauth-protected-resource"
curl -s "$u/.well-known/oauth-authorization-server/mcp"
curl -si -X POST "http://mcp.example.com/mcp" -d '{}' | head -1                                                # 403 HTTPS required
curl -s -o /dev/null -w '%{http_code}\n' "$u/config.php"                                                      # must not expose anything
```

From an IP that is not allowed, `/mcp` must answer `403` (or `401` when an `any_source_ip` client is configured), while `https://mcp.example.com/mcp/authorize` still shows the login page's error screen.

Then connect a client, sign in and call a read-only tool. The audit log under `var/logs/audit-YYYY-MM-DD.jsonl` shows `auth_failed` (the first 401), `oauth_login`, `oauth_token` and `tools/call` in that order. It contains no passwords, tokens or bodies.

## 9. Rollback

Every completed release stays under `.deploy/releases/`. To return to an earlier one, switch the link atomically:

```sh
cd "$MCP_DEPLOY_ROOT"
ls -l .deploy/current .deploy/releases/
ls -l .deploy/releases/<commit>-<digest>/config.php .deploy/releases/<commit>-<digest>/var   # must be relative links
ln -s releases/<commit>-<digest> .deploy/current.next
mv -Tf .deploy/current.next .deploy/current
curl -si -X POST "$MCP_HEALTH_URL" -H 'Content-Type: application/json' -d '{}' | head -1
```

Check that the old release's `config.php` and `var` links are relative before activating it. Shared data (`config.php`, `var/`) is not rolled back. If a configuration change is incompatible with the older code, restore a matching backup of `config.php` as well.

## 10. Recovery notes

- A `.deploy/deploy.lock` left behind by a killed process or a server failure blocks further deployments. Check that no deployment is running, then remove the directory by hand; do not remove it automatically on every run
- An existing release directory without `.complete` is reported as `Incomplete release requires inspection` and is not overwritten. Inspect and remove it by hand
- If the host's Git binary and its helper programs differ in version, `deploy-release.sh` sets `GIT_EXEC_PATH` to the directory of the `git` binary it uses. For manual pulls, set `GIT_EXEC_PATH` the same way if fetches fail
- Expired email previews can be purged regularly with a scheduled task using the web's PHP version: `php bin/purge-email-previews.php`
- Never replace `var/` with an empty directory: it holds OAuth reuse records, send receipts and rule backups that prevent repeated or uncertain operations

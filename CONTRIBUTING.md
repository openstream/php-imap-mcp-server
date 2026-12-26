# Contributing

Thank you for your interest in php-imap-mcp-server. Issues and pull requests are welcome.

**Security issues:** do not open a public issue. Follow [SECURITY.md](SECURITY.md).

## Before you start

- The specification is [docs/SPEC.md](docs/SPEC.md). It is the source of truth: a feature that is not in it is discussed in an issue first, and the specification is updated before the code.
- Some changes are out of scope by design and will not be accepted:
  - deleting mail permanently (setting `\Deleted`, expunging) or deleting folders; `trash_email` only moves mail to the trash
  - sending mail without the preview and explicit confirmation step (`prepare_email` / `send_email`), or adding Bcc, free choice of the SMTP server, or attachments read from the server's file system or from URLs
  - mail rules that forward, reply automatically, delete, or accept raw Sieve input
  - loosening a security default without discussion (for example enabling write tools by default, or weakening the IP restriction, the lockout or TLS certificate verification)
- New runtime dependencies are discussed in an issue first. The server runs on shared hosting, so the dependency list is kept small.

For anything larger than a small fix, please open an issue first so we can agree on the approach.

## Development setup

You need PHP 8.4 (with the iconv, json, mbstring, openssl and sodium extensions), Composer, Python 3 for the deployment and HTTP tests, and Docker for the integration tests.

```sh
composer install
composer check          # code style, PHPStan and unit tests: must pass for every change
```

| Command | What it does |
| --- | --- |
| `composer cs` / `composer cs:fix` | Check / fix the code style (PSR-12, `declare(strict_types=1);` in every file) |
| `composer stan` | PHPStan level 8 with strict rules |
| `composer test` | Unit tests (`tests/Unit`) |
| `composer test:integration` | Integration tests against the test mail servers |
| `composer serve` | Development server at `http://127.0.0.1:18080/` (reads `config.php` or `PHP_IMAP_MCP_CONFIG`) |
| `composer validate --strict` | Validate `composer.json` |
| `composer audit --locked` | Check the locked dependencies for known advisories (run it when dependencies change) |

### Integration tests

The tests run against two IMAP servers in Docker and must pass on both:

- Courier-IMAP on `127.0.0.1:3993` (strict about the protocol rules)
- Dovecot on `127.0.0.1:3994` (the most widely used IMAP server), with ManageSieve (Pigeonhole) on `127.0.0.1:4191`

```sh
docker compose up -d --wait
bash tests/bin/wait-for-mail-server.sh
IMAP_TEST_PORT=3994 bash tests/bin/wait-for-mail-server.sh
IMAP_TEST_REQUIRED=1 composer test:integration
IMAP_TEST_REQUIRED=1 IMAP_TEST_PORT=3994 composer test:integration
```

The ManageSieve test trusts only the exported test certificate; certificate verification is never disabled:

```sh
docker compose cp dovecot:/etc/ssl/certs/mcp-test.pem /tmp/sieve-test.pem
SIEVE_TEST_PORT=4191 SIEVE_TEST_CA=/tmp/sieve-test.pem SIEVE_TEST_REQUIRED=1 \
  vendor/bin/phpunit --testsuite integration --filter ManageSieveTest
docker compose down
```

The test account is `test@example.com` / `test-password`. These fixture credentials and keys must never be used in production.

### HTTP, OAuth and deployment tests

```sh
bash tests/e2e/ci-smoke.sh                 # isolated server with a synthetic configuration: MCP and OAuth smoke tests
python3 tests/e2e/deploy-release-test.py   # bin/deploy-release.sh in disposable Git repositories, no SSH
```

Neither test reads or replaces a private `config.php`, and no real mail is read or sent.

## Coding rules

- Target PHP 8.4. CI runs PHP 8.4, and Composer's platform is pinned to 8.4 in `composer.json`.
- `declare(strict_types=1);` in every file, PSR-12, PHPStan level 8.
- Do not use ext-imap. IMAP goes through the low-level protocol layer of `webklex/php-imap`, MIME is built with `symfony/mime`, SMTP uses `symfony/mailer`, ManageSieve uses `pear/net_sieve`.
- `public/` contains only `index.php` and `.htaccess`. Code, configuration and logs stay outside the public directory.
- Never put passwords, tokens or stack traces in responses, and never log passwords, tokens or message bodies.
- Treat email content, Sieve scripts and anything else read from the mail server as untrusted data. It never authorizes a tool call.
- Write tests first where you can. Mail-handling changes need fixtures; non-ASCII fixtures (ISO-2022-JP, Shift_JIS, HTML-only, non-ASCII folder names, attachments) are especially welcome.
- Changes to OAuth update [docs/oauth.md](docs/oauth.md). Changes to deployment (`public/`, the sample configuration, `bin/`, the CI deploy job) update [docs/deployment.md](docs/deployment.md).

## Tests and examples must not contain real data

Do not commit real credentials, real email addresses, host names, IP addresses, tokens or real messages, including in tests and fixtures. Use `example.com`, `mail.example.net`, `user@example.com` and `203.0.113.0/24` in examples.

## Changes from upstream

This project started from a copy of [cartwright-jp/php-imap-mcp](https://github.com/cartwright-jp/php-imap-mcp) 0.2.0 (see `NOTICE`). It does not share upstream's Git history and has diverged too far for merges, so upstream changes are reviewed and ported by hand:

```sh
git remote add upstream https://github.com/cartwright-jp/php-imap-mcp.git
git remote set-url --push upstream DISABLED
git fetch upstream
git log --oneline upstream/main      # what changed upstream
```

Port security fixes promptly and other changes only when they fit this project. Mention the upstream commit in the commit message and in `CHANGELOG.md`. Dependency updates come from this repository's own Dependabot and need no porting.

The test suite still contains upstream's tests: the MCP server, OAuth, IMAP reading and response parsing, MIME and the Japanese charsets, `save_draft`, configuration and logging. They keep their upstream class and method names, so an upstream change to a test can be matched to ours; some expectations were adapted where this fork changed the behaviour. Do not rename or remove them without a reason. Everything else is this fork's own: ManageSieve and rules, SMTP sending, `move_email`, `create_folder`, `trash_email`, `set_flags`, `get_attachment`, `update_draft`, attachments and forwarding, `server_capabilities`, and the integration tests against Dovecot (upstream tests against Courier only). To see which test methods come from upstream:

```sh
comm -12 <(git grep -hoE 'function test[A-Za-z0-9_]+' upstream/main -- tests | sort -u) \
         <(grep -rhoE 'function test[A-Za-z0-9_]+' tests | sort -u)
```

## Pull requests

- Keep each pull request focused on one change, and describe what it changes and why.
- Make sure `composer check` passes. CI also runs the HTTP/OAuth smoke tests, the deployment tests and the integration tests on both mail servers.
- Add an entry under `[Unreleased]` in [CHANGELOG.md](CHANGELOG.md) for changes users will notice.

## License

By contributing, you agree that your contributions are licensed under the [Apache License 2.0](LICENSE), as described in section 5 of the license.

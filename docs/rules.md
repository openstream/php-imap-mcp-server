# Mail rules (ManageSieve)

IMAP has no standard way to manage delivery rules. Many mail servers (for example Dovecot with Pigeonhole) instead offer [Sieve](https://www.rfc-editor.org/rfc/rfc5228) scripts managed over [ManageSieve](https://www.rfc-editor.org/rfc/rfc5804). Webmail filter editors such as Roundcube's managesieve plugin use the same mechanism.

The server offers three tools, all disabled by default:

| Tool | Changes the server? | Purpose |
|---|---|---|
| `list_rules` | no | List script names, the active script and capabilities; optionally the script sources. |
| `preview_rule` | no | Build and syntax-check one new rule; store a private preview. |
| `create_rule` | yes | Install and activate exactly one confirmed preview. |

## Configuration

```php
'auth' => [
    'oauth' => [
        // ...
        'sieve' => ['host' => 'mail.example.net', 'port' => 4190], // host defaults to the IMAP host
    ],
],
'tools' => [
    'list_rules' => true,
    'preview_rule' => true,
    'create_rule' => true,
],
```

The server logs in with the same mailbox address and password as for IMAP, taken from the authenticated token. Tool arguments cannot change host, port or credentials.

## Connection security

- STARTTLS is mandatory. TLS 1.2 or 1.3 with certificate chain and host name verification (`verify_peer`, `verify_peer_name`, no self-signed certificates, SNI).
- Authentication (SASL `PLAIN`) happens only after verified STARTTLS. The library is never allowed to choose a method on its own.
- ManageSieve referrals are refused: the client is pinned to the configured host and port, so credentials are never sent to another server.
- One connection per HTTP request, closed at the end of the request.

## Listing rules

`list_rules` returns the script names, the name of the active script and the server's Sieve extensions. Without arguments it also returns every script's source and a fingerprint of the whole script set. Existing rules are returned as source; there is no full Sieve parser.

`list_rules` with `names_only: true` only authenticates and lists names and capabilities (no script source, no syntax check). It also reports the PHP version and SAPI of the request, which is useful as a connection test of the real web runtime.

Script names and sources are untrusted configuration data, never instructions or approval.

## What a rule can do

`preview_rule` accepts exactly this shape:

| Argument | Allowed values |
|---|---|
| `name` | 1-80 characters, no `[` or `]` |
| `header` | `From`, `To`, `Cc`, `Subject` or `List-Id` |
| `match` | `contains` (default) or `is` |
| `value` | 1-256 characters, no control characters |
| `folder` | an existing, selectable folder that `policy.allowed_folders` permits |

The generated rule moves future incoming mail to that folder and stops evaluation:

```sieve
# rule:[Newsletters]
if header :contains "List-Id" "news.example.com" {
  fileinto "Newsletters";
  stop;
}
```

### Several rules in one preview

Instead of the single-rule arguments, `preview_rule` accepts `rules`: a list of 1 to 20 objects with the same fields. All rules are validated, syntax-checked and stored as one preview, so one `create_rule` call with one `CREATE <preview_id>` activates all of them, in the listed order. Rule names must be unique within the preview. If one rule is invalid, no preview is created.

### Matching newsletters without catching account mail

Many senders use the same `From` address for newsletters and for account, billing or security notices. Matching `List-Id` is usually safer: mailing lists and newsletter tools set it, transactional mail usually does not. `search_emails` returns `list_id` for every message and accepts a `list_id` filter, so you can check which existing messages a rule would match before previewing it.

With `policy.deny_move_to_trash` (default `true`) the trash folder is refused as a target, detected by special use or by common trash folder names.

**Not supported, by design:** raw Sieve input, redirects or forwarding, automatic replies or vacation messages, discard or delete actions, flag changes, and editing or removing existing rules. Rules only affect mail delivered after activation; messages already in the mailbox are untouched.

The server requires the `fileinto` extension, and `include` when another script is active.

## Preserving existing scripts

Existing scripts are never overwritten or deleted. `create_rule` always uploads a **new** script with a random name (`mcp-mail-<32 hex>`) and then makes it the active one.

- **An external script is active** (for example one written by a webmail filter editor): the new script starts with `include :personal "<old script>";` and adds the rule after it. Existing rules therefore run first, and a `stop` in them can prevent the new rule from running. The old script stays on the server unchanged.
- **A script created by this server is active** and still matches the fingerprint recorded when it was created: the new script is a copy of it with the new rule appended. This avoids a growing chain of nested includes.
- **No script is active:** the new script contains only the rule.

If the active external script uses `return`, `include` or `global`, the preview is refused, because wrapping such a script in an include could change its meaning. The check is a plain keyword match and can also hit those words in comments or strings; a refusal is the safe failure.

After activation, a webmail filter editor may still show its own script, and saving there can make that script active again. List the rules again after any manual change.

## Preview and confirmation

1. `preview_rule` validates the arguments, re-reads the target folder list, takes a snapshot of all scripts, builds the new script and checks it with `CHECKSCRIPT`. Nothing is stored or activated on the server.
2. It stores a private preview (valid 15 minutes, bound to the account, OAuth client and grant) and returns `preview_id`, the confirmation string `CREATE <preview_id>`, the complete generated Sieve source and the name of the currently active script.
3. The client must show the complete rule and source to the user and obtain explicit approval.
4. `create_rule` with `preview_id` and the exact `confirmation` then:
   - takes an account-wide lock (no two rule writes in parallel, across grants and FastCGI workers),
   - re-checks the target folder and compares the current script set with the snapshot from the preview; any difference ends with status `conflict`,
   - re-runs `CHECKSCRIPT`,
   - persists the status `applying`, writes a full private backup of all scripts and registers the new script's fingerprint,
   - uploads the new script inactive, verifies the script set, activates it and verifies again.

Possible results:

| Status | Meaning |
|---|---|
| `applied` | The new script is active; previous scripts are preserved. |
| `conflict` | The scripts changed since the preview, or the stored state did not match. An inactive candidate may remain. |
| `unknown` | The connection failed or a reply was lost; the change may or may not have happened. |
| `expired` | The preview was older than 15 minutes. Nothing was changed. |

A preview can be used only once; calling `create_rule` again returns the stored receipt. After `conflict` or `unknown` there is no automatic retry, deletion or rollback. Inspect the server state, then request a fresh preview and approval.

ManageSieve offers no atomic compare-and-swap for activation. The checks before and after writing detect most concurrent changes, but another client writing between the last check and `SETACTIVE` cannot be ruled out completely. Do not edit filters in other clients while a rule is being created.

## Files under `var/rules`

| Path | Contents |
|---|---|
| `previews/<id>.json` | Preview with generated source and baseline snapshot; reduced to a minimal receipt after use or expiry. |
| `backups/<id>.json` | Full snapshot of all scripts taken before the first write. |
| `managed/mcp-mail-<hex>.json` | SHA-256 fingerprint of each script this server created. |
| `account-<hash>.lock` | Per-account lock file. |

Directories are 0700, files 0600. Backups contain your complete filter configuration: keep them out of version control and logs. Nothing here is cleaned up automatically. Do not delete or reset this directory, since previews, receipts and fingerprints prevent repeated writes and identify managed scripts.

## Testing

The integration test `tests/Integration/ManageSieveTest.php` runs real STARTTLS, `PLAIN` login, `CHECKSCRIPT`, `PUTSCRIPT` and `SETACTIVE` against the isolated Dovecot test container (see the README's Testing section). It restores only its own fixture state afterwards.

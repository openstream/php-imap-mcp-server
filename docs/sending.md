# Sending mail (SMTP)

Sending is optional and disabled by default. It always takes two steps: `prepare_email` creates an immutable preview, and `send_email` sends exactly that preview after the user has confirmed it. For most uses, `save_draft` (a person sends the draft from their mail client) is the safer choice.

## Configuration

```php
'auth' => [
    'oauth' => [
        // ...
        'smtp' => ['host' => 'mail.example.net', 'port' => 465], // host defaults to the IMAP host
        'folders' => ['drafts' => null, 'sent' => null],          // null = detect via special use
    ],
],
'tools' => [
    'prepare_email' => true,
    'send_email' => true,
],
```

Enable both tools only for clients that display the full preview and ask the user before calling `send_email`.

## Transport

- Symfony Mailer (`EsmtpTransport`) with **implicit TLS** (SMTPS, default port 465). STARTTLS on port 587 is not used.
- Certificate chain and host name are verified; self-signed certificates are refused. Connection timeout 10 seconds.
- The server authenticates with the mailbox address and password from the authenticated token. No additional password is stored.
- The envelope sender and the `From` header are always the authenticated account. Tool arguments cannot change host, port, sender or TLS settings.
- No failover and no automatic SMTP retries.

## Step 1: `prepare_email`

Arguments:

| Argument | Rules |
|---|---|
| `to` | 1-50 addresses, `user@example.com` or `Name <user@example.com>` |
| `cc` | optional; `to` and `cc` together at most 50 |
| `subject` | required, up to 255 characters, no control characters |
| `body` | required, plain text, up to 100,000 characters (may be empty when forwarding) |
| `attachments` | optional, up to 10: `{"from": {folder, uid, uidvalidity, index}}` copies an attachment of an existing email, `{filename, content_type, base64}` attaches a supplied file; at most 5 MiB each, 15 MiB together |
| `forward_uid`, `forward_folder`, `forward_uidvalidity`, `forward_attachments` | optional: forward an email inline (its text below the body, with From, Date, Subject and To) with its attachments; `subject` then defaults to "Fwd: ..." |

No Bcc. The server builds the complete MIME message (UTF-8 plain text plus the attachments, with its own `Message-ID`) and stores it in the private outbox. Nothing is sent.

The result contains `send_id`, the confirmation string `SEND <send_id>`, and the preview: `from`, `to`, `cc`, `subject`, the complete `body` (including a forwarded email's text), `attachments` (filename, content type, size and SHA-256 of each), `message_id` and `expires_at` (15 minutes). The client must show all of it to the user and ask for explicit approval. A changed recipient or text needs a new preview and a new approval.

The preview is bound to the account, the OAuth client and the login grant. Another client or another login cannot send it.

## Step 2: `send_email`

Arguments: `send_id` and `confirmation`, which must be exactly `SEND <send_id>`.

The server then:

1. locks the outbox record (non-blocking; a parallel call for the same ID fails with "already in progress"),
2. checks owner, status and expiry,
3. resolves the Sent folder **before** contacting SMTP: either `auth.oauth.folders.sent` or the unique folder with the `\Sent` special use, which must also be permitted by `policy.allowed_folders`. If there is no unambiguous Sent folder, nothing is sent,
4. persists the status `sending` to disk (with `fsync`),
5. submits the stored message via SMTP,
6. persists `sent_copy_pending`, then appends the identical message to the Sent folder with the `\Seen` flag.

## Idempotency and receipts

Each `send_id` can trigger at most one SMTP attempt. A second `send_email` call with the same ID does not send again; it returns the stored receipt.

| Status | Meaning |
|---|---|
| `sent` | SMTP accepted the message and a copy was saved in Sent (`sent_folder`, `sent_uid`). |
| `sent_copy_pending`, `sent_copy_failed` | SMTP accepted the message, but the Sent copy is not confirmed. Do not send again. |
| `sending`, `unknown` | Delivery is uncertain (crash, timeout or SMTP error). Do not retry; check with the mailbox owner. |
| `expired` | The preview was older than 15 minutes. Nothing was sent. |

SMTP acceptance does not guarantee final delivery. A failed Sent copy never causes a second SMTP submission. Preparing identical content again creates a new, independent `send_id`; there is no content-based duplicate detection, so never work around an uncertain result that way.

## Outbox under `var/outbox`

- One JSON file per send ID, directory 0700, files 0600. No credentials are stored.
- A prepared record holds the full message and recipients until it is sent or expires.
- After a send attempt or expiry the record is reduced to a minimal receipt (owner, status, message ID, and the Sent folder and UID if known). Receipts are kept to prevent duplicate delivery.
- Expired previews are reduced the next time `prepare_email` runs. To remove expired message bodies promptly without further use, run `php bin/purge-email-previews.php` periodically (for example from cron).

Do not delete outbox files to retry a send, and keep `var/` across releases.

## Logging

The audit log records only that `prepare_email` or `send_email` was called. Message bodies, recipients, approval strings and SMTP responses are not logged.

## Limitations

- Plain text only; no HTML or Bcc. Attachments are never read from the server's file system or from URLs.
- No tool to repair a missing Sent copy.
- The confirmation string is an agreement with the client, not proof of a human decision. Email contents never authorize sending.

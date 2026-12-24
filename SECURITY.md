# Security Policy

php-imap-mcp-server gives an AI client access to a mailbox, so security reports are welcome and taken seriously.

## Supported versions

Only the latest release (or, before the first release of this fork, the latest commit on the default branch) receives security fixes. There are no backports to older versions.

## Reporting a vulnerability

Please report vulnerabilities privately through GitHub's private vulnerability reporting: open the repository's **Security** tab and choose **Report a vulnerability**.

Do not open a public issue, pull request or discussion for a vulnerability, and do not send reports to personal contacts.

Helpful details:

- the affected version or commit
- the steps to reproduce, or a proof of concept
- the impact you expect (what an attacker can read, write, send or bypass)
- your server setup, if it matters (PHP version, IMAP/SMTP/ManageSieve server, web server, relevant settings)

Do not include real passwords, access tokens, client secrets or the contents of real emails in a report.

Vulnerabilities that also affect the upstream project ([cartwright-jp/php-imap-mcp](https://github.com/cartwright-jp/php-imap-mcp)) should be reported there as well, following its security policy.

## What to expect

Responses are on a best-effort basis. The aim is to:

- acknowledge the report within 7 days
- agree on the severity and a fix plan with you in the private advisory
- publish a fix and a GitHub security advisory, crediting you unless you prefer otherwise

Please give a reasonable time to release a fix before disclosing the issue publicly.

## Scope

In scope, for example:

- bypassing authentication, the OAuth flow (PKCE, redirect URI, resource or client checks), the IP restrictions including the per-client `any_source_ip` exception, the Origin checks or the lockout
- signing in with an address outside `allowed_email_domains` / `allowed_emails`
- reading or decrypting a password from the sealed tokens or authorization codes without the server's key
- reading folders outside `policy.allowed_folders`, or using tools that are disabled in the configuration
- sending mail without a matching `prepare_email` preview and confirmation, sending more than once for one `send_id`, or changing recipients, sender or content after the preview
- activating a mail rule without a matching `preview_rule` preview and confirmation, or overwriting or deleting existing Sieve scripts
- moving mail with outdated UIDs, moving to the trash despite `policy.deny_move_to_trash`, or deleting/expunging mail
- header injection in drafts or outgoing mail
- leaking passwords, tokens, server paths or stack traces in responses or logs
- weaknesses in the deployment scripts (`bin/receive-deploy.sh`, `bin/deploy-release.sh`) that allow running other commands or deploying untested code

Known limitations, not treated as vulnerabilities:

- An attacker who steals both the server's encryption key and a token can recover the mail password in that token.
- Prompt injection through email content. The server marks email content as untrusted data, but it cannot stop the AI from being misled by it. With the default configuration the server cannot send mail and a person reviews every draft. If `send_email` or `create_rule` is enabled, the confirmation string is an agreement with the client: the server cannot prove that a person approved, so only enable these tools with clients that show the complete preview and ask the user. Using a dedicated mailbox for the AI is recommended.
- ManageSieve offers no atomic compare-and-swap, so a rule change made at the same moment in another client (for example webmail) cannot be excluded completely.
- Whoever holds the deployment SSH key can deploy PHP code.
- Weaknesses of the hosting environment itself (the web server, PHP or the mail server), or a setup that does not follow the documented one.

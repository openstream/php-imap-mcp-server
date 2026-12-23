# Dovecot test server for integration tests (never use in production).
# Dovecot is the most common IMAP server (about 77% in the 2020 Open Email Survey). Unlike Courier it announces
# SPECIAL-USE flags and allows top-level folders, so it covers the other detection path. Built from Debian's
# own packages.
#
# Test account (login is the full address, as on XServer): test@example.com / test-password
# Folders: INBOX, Drafts, Sent, Trash, Junk with \Drafts, \Sent, \Trash, \Junk ("." delimiter).
FROM debian:bookworm-slim

RUN export DEBIAN_FRONTEND=noninteractive \
    && apt-get update \
    && apt-get install -y --no-install-recommends dovecot-imapd dovecot-managesieved dovecot-sieve ssl-cert openssl \
    && rm -rf /var/lib/apt/lists/*

RUN useradd --uid 5000 --user-group --home-dir /home/vmail --create-home vmail \
    && sed -i 's/^!include auth-system.conf.ext/#!include auth-system.conf.ext/' /etc/dovecot/conf.d/10-auth.conf \
    && echo 'test@example.com:{PLAIN}test-password' > /etc/dovecot/users \
    && chown root:dovecot /etc/dovecot/users && chmod 640 /etc/dovecot/users

COPY local.conf /etc/dovecot/local.conf
# Isolated test identity only. The public certificate is explicitly trusted by the integration client;
# peer and hostname verification remain enabled. This key is never copied out or used in production.
RUN openssl req -x509 -newkey rsa:2048 -nodes -days 365 \
    -subj '/CN=mail.example.net' -addext 'subjectAltName=DNS:mail.example.net' \
    -addext 'basicConstraints=critical,CA:TRUE' \
    -keyout /etc/ssl/private/mcp-test.key -out /etc/ssl/certs/mcp-test.pem \
    && chmod 600 /etc/ssl/private/mcp-test.key
EXPOSE 993 4190
CMD ["dovecot", "-F"]

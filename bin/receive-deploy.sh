#!/bin/sh
# Install a private copy under /.ssh/ and use it as the forced command for the Actions key.
set -eu
case "${SSH_ORIGINAL_COMMAND:-}" in 'deploy '*) ;; *) exit 2 ;; esac
# No eval: only two hexadecimal identifiers may reach the deploy script.
set -f
set -- $SSH_ORIGINAL_COMMAND
[ "$#" -eq 3 ] && [ "$1" = deploy ] || exit 2
case "$2$3" in *[!0-9a-f]*|'') exit 2 ;; esac
[ "${#2}" -eq 40 ] && [ "${#3}" -eq 64 ] || exit 2
exec /mcp.example.com/bin/deploy-release.sh "$2" "$3"

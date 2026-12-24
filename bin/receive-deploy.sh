#!/bin/sh
# Install a private copy under ~/.ssh/ and use it as the forced command for the deployment key:
#   restrict,command="/path/to/.ssh/mcp_mail_receive.sh" ssh-ed25519 AAAA...
# Set the two values below for the installation in that private copy.
set -eu
MCP_DEPLOY_ROOT=/path/to/app
MCP_HEALTH_URL=https://mcp.example.com/mcp
export MCP_DEPLOY_ROOT MCP_HEALTH_URL
case "${SSH_ORIGINAL_COMMAND:-}" in 'deploy '*) ;; *) exit 2 ;; esac
# No eval: only two hexadecimal identifiers may reach the deploy script.
set -f
set -- $SSH_ORIGINAL_COMMAND
[ "$#" -eq 3 ] && [ "$1" = deploy ] || exit 2
case "$2$3" in *[!0-9a-f]*|'') exit 2 ;; esac
[ "${#2}" -eq 40 ] && [ "${#3}" -eq 64 ] || exit 2
exec "$MCP_DEPLOY_ROOT/bin/deploy-release.sh" "$2" "$3"

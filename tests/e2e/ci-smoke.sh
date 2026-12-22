#!/usr/bin/env bash
# Isolated synthetic configuration; never reads or replaces the private config.php.
set -euo pipefail
mcp_smoke_directory=$(mktemp -d)
mcp_smoke_token=$(php tests/e2e/make-config.php "$mcp_smoke_directory")
PHP_IMAP_MCP_CONFIG="$mcp_smoke_directory/config.php" \
  php -S 127.0.0.1:18080 -t public public/index.php > "$mcp_smoke_directory/server.log" 2>&1 &
mcp_smoke_pid=$!
trap 'kill "$mcp_smoke_pid" 2>/dev/null || true; rm -rf "$mcp_smoke_directory"' EXIT
sleep 1
MCP_TOKEN="$mcp_smoke_token" bash tests/e2e/smoke.sh
bash tests/e2e/oauth-smoke.sh
php bin/check-config.php "$mcp_smoke_directory/config.php"

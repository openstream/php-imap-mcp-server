#!/bin/sh
# Invoked only after CI passes. Receives the production vendor archive on stdin.
set -eu
# The receiver sets both for the installation (see bin/receive-deploy.sh and docs/deployment.md).
root=${MCP_DEPLOY_ROOT:?MCP_DEPLOY_ROOT is required}
health_url=${MCP_HEALTH_URL:?MCP_HEALTH_URL is required}
revision=${1:-}
digest=${2:-}
case "$revision$digest" in *[!0-9a-f]*|'') exit 2 ;; esac
[ "${#revision}" -eq 40 ] && [ "${#digest}" -eq 64 ] && [ "$#" -eq 2 ] || exit 2
cd "$root"
# Some hosting chroots mix /usr/bin/git and git-core binaries of different versions. Use one binary
# for built-in child commands as well. This deployment remote uses SSH, not HTTPS helpers.
git_binary=$(command -v git)
export GIT_EXEC_PATH="${git_binary%/*}"
umask 077
mkdir -p .deploy/releases
mkdir .deploy/deploy.lock || { echo 'Another deployment holds the lock.' >&2; exit 1; }
archive="$root/.deploy/incoming-$revision.tar.gz"
body="$root/.deploy/health-$revision.json"
next="$root/.deploy/current.next"
previous=$(readlink .deploy/current || true)
switched=0
finish() {
    result=$?
    if [ "$result" -ne 0 ] && [ "$switched" -eq 1 ]; then
        if [ -n "$previous" ]; then
            ln -s "$previous" "$next"
            mv -Tf "$next" .deploy/current
        else
            rm .deploy/current
        fi
        echo 'Health check failed; previous release restored.' >&2
    fi
    rm -f "$archive" "$body" "$next"
    rmdir .deploy/deploy.lock
    exit "$result"
}
trap finish EXIT
trap 'exit 1' HUP INT TERM
cat > "$archive"
php -r 'exit(hash_file("sha256", $argv[1]) === $argv[2] ? 0 : 1);' "$archive" "$digest"
git fetch --quiet origin main
# Ignore superseded builds; only the currently tested main revision may become active.
[ "$(git rev-parse origin/main)" = "$revision" ] || { echo 'Build superseded; not deployed.'; exit 0; }
release="releases/$revision-$digest"
target="$root/.deploy/$release"
if [ ! -f "$target/.complete" ]; then
    [ ! -e "$target" ] || { echo 'Incomplete release requires inspection.' >&2; exit 1; }
    mkdir "$target"
    git archive "$revision" | tar -xf - -C "$target"
    # The public bootstrap is stable. Changing it needs a separate reviewed bootstrap update.
    php -r 'exit(hash_file("sha256", $argv[1]) === hash_file("sha256", $argv[2])
        && hash_file("sha256", $argv[3]) === hash_file("sha256", $argv[4]) ? 0 : 1);' \
        public/index.php "$target/public/index.php" public/.htaccess "$target/public/.htaccess"
    tar -tzf "$archive" | while IFS= read -r entry; do
        case "$entry" in vendor|vendor/|vendor/*) ;; *) exit 1 ;; esac
        case "/$entry/" in */../*) exit 1 ;; esac
    done
    tar -xzf "$archive" -C "$target"
    test -f "$target/vendor/autoload.php"
    mkdir -p var
    # SSH sees a chroot path; FastCGI sees /var/www/vhosts/... . Relative links work in both contexts.
    ln -s ../../../config.php "$target/config.php"
    ln -s ../../../var "$target/var"
    touch "$target/.complete"
fi
ln -s "$release" "$next"
mv -Tf "$next" .deploy/current
switched=1
status=$(curl --silent --show-error --connect-timeout 10 --max-time 25 \
    --output "$body" --write-out '%{http_code}' "$health_url")
php -r '
$response = json_decode(file_get_contents($argv[1]), true);
$status = $argv[2];
$noConfig = !is_file($argv[3]);
$ok = is_array($response) && ($response["jsonrpc"] ?? null) === "2.0"
    && (in_array($status, ["401", "403"], true)
        || ($noConfig && $status === "500"
            && ($response["error"]["message"] ?? null) === "Server configuration error"));
exit($ok ? 0 : 1);
' "$body" "$status" "$root/config.php"
switched=0
echo "Release $revision activated; unauthenticated HTTPS check passed (HTTP $status)."
if [ ! -f config.php ]; then
    echo 'OAuth is still unconfigured; mail tools remain inaccessible.'
fi

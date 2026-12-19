#!/usr/bin/env bash
# The MCP tools over real HTTP, on a throwaway Kanboard (PHP-FPM, SQLite) with McpServer, Resend and this plugin.
#
#   Test/e2e/mcp.sh [McpServer 0.7.0 checkout] [Resend 1.2.0 checkout]
#
# No real email leaves: Resend talks to a mock on the container's loopback (api.resend.com points there too) and SMTP
# to a closed loopback port. The container, its volume and its port (127.0.0.1, 18200-18299) are this run's own and are
# removed afterwards. The plugins are mounted read-only. KB_IMAGE overrides the Kanboard image (1.2.49 or later).
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
plugin="$(cd "$here/../.." && pwd)"
mcp="$(cd "${1:-$plugin/../McpServer}" && pwd)"
resend="$(cd "${2:-$plugin/../Resend}" && pwd)"
image="${KB_IMAGE:-kanboard/kanboard:v1.2.58@sha256:51a912ecd3b6df0cca2cfb521edb2cb92462c59fff427a4938465178b1f54d19}"
name="steward-mcp-e2e-$$"
work="$(mktemp -d)"

cleanup() {
  docker rm -f "$name" >/dev/null 2>&1 || true
  docker volume rm "$name" >/dev/null 2>&1 || true
  rm -rf "$work"
}
trap cleanup EXIT
docker volume create "$name" >/dev/null

cat > "$work/config.php" <<'PHP'
<?php
putenv('RESEND_API_URL=http://127.0.0.1:3999');
define('MAIL_SMTP_HOSTNAME', '127.0.0.1');
define('MAIL_SMTP_PORT', 3998);
define('LOG_DRIVER', 'stderr');
PHP
# Logs each request body and answers with the status in /tmp/mock.status; a refusal repeats the key, as a proxy might.
cat > "$work/mock.php" <<'PHP'
<?php
file_put_contents('/tmp/mock.log', json_encode(json_decode(file_get_contents('php://input'))) . "\n", FILE_APPEND);
$status = (int) @file_get_contents('/tmp/mock.status') ?: 200;
http_response_code($status);
echo json_encode($status === 200 ? ['id' => 'mock-1'] : ['message' => 'The domain is not verified. ' . ($_SERVER['HTTP_AUTHORIZATION'] ?? '')]);
PHP
chmod -R a+rX "$work"

# The stock entrypoint also chowns the plugins, which are mounted read-only here.
start='openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key -out /etc/nginx/ssl/kanboard.crt -subj /CN=localhost 2>/dev/null
cp /srv/e2e/config.php /var/www/app/data/config.php
chown -R nginx:nginx /var/www/app/data
su -s /bin/sh nginx -c "php -S 127.0.0.1:3999 /srv/e2e/mock.php >/dev/null 2>&1 &"
exec /usr/bin/s6-svscan /etc/services.d'
port=
for try in $(shuf -i 18200-18299 -n 20); do
  if docker run -d --name "$name" --cpus 2 --memory 1g -p "127.0.0.1:$try:80" -v "$name:/var/www/app/data" \
      --add-host api.resend.com:127.0.0.1 -v "$work:/srv/e2e:ro" \
      -v "$plugin:/var/www/app/plugins/Steward:ro" -v "$mcp:/var/www/app/plugins/McpServer:ro" -v "$resend:/var/www/app/plugins/Resend:ro" \
      --entrypoint /bin/sh "$image" -c "$start" >/dev/null 2>"$work/run.err"; then
    port=$try
    break
  fi
  docker rm -f "$name" >/dev/null 2>&1 || true
done
[[ -n "$port" ]] || { cat "$work/run.err" >&2; exit 1; }
for _ in $(seq 1 120); do
  curl -fs "http://127.0.0.1:$port/mcp/health" 2>/dev/null | grep -q '"status":"ok"' && break
  sleep 0.5
done
curl -fsS "http://127.0.0.1:$port/mcp/health" >/dev/null

status=0
docker exec -i -u nginx -w /var/www/app -e E2E_ORIGIN="http://127.0.0.1:$port/" "$name" php < "$here/mcp-seed.php" \
  | E2E_NAME="$name" E2E_PORT="$port" node "$here/mcp.mjs" || status=$?
[[ $status == 0 ]] || docker logs "$name" 2>&1 | grep -v 'GET\|POST' | tail -20 >&2
exit "$status"

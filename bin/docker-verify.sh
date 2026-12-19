#!/usr/bin/env bash
# Clean install, recreate, and data persistence check for the local image.
# Uses an isolated Compose project. Does not touch the working-tree config.
set -euo pipefail

IMAGE="${FREESAAS_IMAGE:-freesaas:verify-1.1.36}"
UPDATE_IMAGE="${FREESAAS_UPDATE_IMAGE:-freesaas:verify-update}"
PROJECT="${FREESAAS_DOCKER_PROJECT:-freesaas-verify}"
PORT="${FREESAAS_HTTP_PORT:-18081}"
WORKDIR="${FREESAAS_DOCKER_VERIFY_DIR:-/tmp/freesaas-docker-verify}"
MARKER="persist-$(date +%s)"
# Ephemeral bootstrap creds for this isolated verify run (not committed literals).
VERIFY_PASS="${FREESAAS_DOCKER_VERIFY_PASSWORD:-$(openssl rand -hex 16)}"
VERIFY_TOKEN="${FREESAAS_DOCKER_VERIFY_TOKEN:-$(openssl rand -hex 24)}"

mkdir -p "$WORKDIR"

write_compose() {
  local image="$1"
  cat > "$WORKDIR/docker-compose.yml" <<EOF
services:
  db:
    image: mysql:8.0
    environment:
      MYSQL_ROOT_PASSWORD: root
      MYSQL_DATABASE: freesaas
      MYSQL_USER: freesaas
      MYSQL_PASSWORD: freesaas
    volumes:
      - db:/var/lib/mysql
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "127.0.0.1", "-uroot", "-proot"]
      interval: 5s
      timeout: 5s
      retries: 30
  app:
    image: ${image}
    ports:
      - "${PORT}:80"
    volumes:
      - cfg:/var/www/html/cfg
      - var:/var/www/html/var
      - uploads:/var/www/html/assets/uploads
    environment:
      FREESAAS_DOCKER: "1"
      FREESAAS_DB_HOST: db
      FREESAAS_DB_USER: freesaas
      FREESAAS_DB_PASS: freesaas
      FREESAAS_DB_NAME: freesaas
    depends_on:
      db:
        condition: service_healthy
volumes:
  db:
  cfg:
  var:
  uploads:
EOF
}

compose() {
  docker compose -p "$PROJECT" -f "$WORKDIR/docker-compose.yml" "$@"
}

wait_login() {
  local label="$1"
  local i
  for i in $(seq 1 60); do
    if curl -fsS -o /dev/null "http://127.0.0.1:${PORT}/login"; then
      return 0
    fi
    sleep 2
  done
  echo "login page did not become ready: $label" >&2
  compose logs app >&2 || true
  exit 1
}

cleanup() {
  if [[ "${FREESAAS_DOCKER_KEEP:-}" != "1" ]]; then
    compose down -v >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

write_compose "$IMAGE"
compose down -v >/dev/null 2>&1 || true
compose up -d
wait_login "clean install"

compose exec -T app php bin/freesaas.php bootstrap \
  --login=admin --password="$VERIFY_PASS" --agent-token="$VERIFY_TOKEN" --format=json

compose exec -T -e MARKER="$MARKER" app php -r '
require "/var/www/html/app/bootstrap.php";
$pdo = Database::pdo();
$pdo->exec("CREATE TABLE IF NOT EXISTS base_docker_verify (id INT PRIMARY KEY, marker VARCHAR(64) NOT NULL)");
$st = $pdo->prepare("REPLACE INTO base_docker_verify (id, marker) VALUES (1, ?)");
$st->execute([getenv("MARKER")]);
echo "marker stored\n";
'
compose exec -T -e MARKER="$MARKER" app sh -c 'printf "%s\n" "$MARKER" > /var/www/html/var/docker-verify.txt'

compose up -d --force-recreate --no-deps app
wait_login "recreate"

compose exec -T app php bin/freesaas.php doctor --format=json >/tmp/freesaas-docker-doctor.json
compose exec -T -e MARKER="$MARKER" app php -r '
require "/var/www/html/app/bootstrap.php";
$got = Database::pdo()->query("SELECT marker FROM base_docker_verify WHERE id=1")->fetchColumn();
$file = trim((string)@file_get_contents("/var/www/html/var/docker-verify.txt"));
$salt = (string)Config::get("salts", "site", "");
if ($got !== getenv("MARKER") || $file !== getenv("MARKER")) {
    fwrite(STDERR, "persistence check failed\n");
    exit(1);
}
if ($salt === "" || str_contains($salt, "CHANGE_ME") || str_contains($salt, "docker-demo")) {
    fwrite(STDERR, "salt was not generated uniquely\n");
    exit(1);
}
echo "persist ok\n";
'

docker tag "$IMAGE" "$UPDATE_IMAGE"
write_compose "$UPDATE_IMAGE"
compose up -d --force-recreate --no-deps app
wait_login "image update"

compose exec -T -e MARKER="$MARKER" app php -r '
require "/var/www/html/app/bootstrap.php";
$got = Database::pdo()->query("SELECT marker FROM base_docker_verify WHERE id=1")->fetchColumn();
if ($got !== getenv("MARKER")) {
    fwrite(STDERR, "data lost after image update\n");
    exit(1);
}
echo "update persist ok\n";
'

echo "docker verify ok image=$IMAGE port=$PORT"

#!/usr/bin/env bash
# Prueba el modo registro de deploy-do.sh con un docker falso: sin red, sin Docker real, sin servidores.
set -euo pipefail

SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

repo="$WORK/repo"
mkdir -p "$repo/deploy-scripts" "$repo/deploy/php" "$WORK/bin" "$WORK/etc"
cp "$SRC/deploy-scripts/deploy-do.sh" "$repo/deploy-scripts/"
cp "$SRC/deploy/php/zz-scale.conf.template" "$repo/deploy/php/"
echo 'services: {}' > "$repo/compose.production.yaml"
git -C "$repo" init -q
git -C "$repo" -c user.email=t@t -c user.name=t add -A
git -C "$repo" -c user.email=t@t -c user.name=t commit -qm test
revision="$(git -C "$repo" rev-parse HEAD)"
tag="$(git -C "$repo" rev-parse --short=12 HEAD)"

cat > "$WORK/bin/docker" <<'EOF'
#!/usr/bin/env bash
echo "$*" >> "$DOCKER_LOG"
case "$1 ${2:-}" in
  "pull "*) [[ "${FAKE_PULL_FAIL:-0}" == 1 ]] && exit 1; exit 0 ;;
  "image inspect") echo "$FAKE_LABEL" ;;
esac
exit 0
EOF
chmod +x "$WORK/bin/docker"
touch "$WORK/etc/mysql-ca.pem"
cat > "$WORK/etc/production.env" <<'EOF'
COMERCIOS_NODE_ROLE=replica
COMERCIOS_IMAGE_REGISTRY=ghcr.io/example
PUBLIC_FILESYSTEM_DRIVER=s3
PRIVATE_FILESYSTEM_DRIVER=s3
PORTABILITY_OBJECT_BACKUP_VERIFIED=true
EOF

run() {
  : > "$WORK/docker.log"
  PATH="$WORK/bin:$PATH" DOCKER_LOG="$WORK/docker.log" CONFIRM_DIGITALOCEAN_DEPLOY=YES \
    COMERCIOS_ENV_FILE="$WORK/etc/production.env" COMERCIOS_SECRETS_DIR="$WORK/etc" \
    bash "$repo/deploy-scripts/deploy-do.sh" > "$WORK/out.log" 2>&1
}
fail() { echo "FAIL: $1"; cat "$WORK/out.log"; exit 1; }

FAKE_LABEL="$revision" run || fail "revisión correcta rechazada"
grep -q "^tag ghcr.io/example/comercios-rd-php:${tag} comercios-rd-php:${tag}$" "$WORK/docker.log" || fail "sin docker tag php"
grep -q "^tag ghcr.io/example/comercios-rd-nginx:${tag} comercios-rd-nginx:${tag}$" "$WORK/docker.log" || fail "sin docker tag nginx"
grep -q " build" "$WORK/docker.log" && fail "compiló en modo registro"
echo "PASS revisión correcta: pull + tag, sin build"

if FAKE_LABEL="0000000000000000000000000000000000000000" run; then fail "aceptó otra revisión"; fi
grep -q "no corresponde" "$WORK/out.log" || fail "mensaje de revisión"
grep -q " up -d" "$WORK/docker.log" && fail "levantó servicios con imagen ajena"
echo "PASS revisión distinta: abortado antes de levantar servicios"

if FAKE_PULL_FAIL=1 FAKE_LABEL="$revision" run; then fail "continuó sin imagen"; fi
grep -q " up -d" "$WORK/docker.log" && fail "levantó servicios sin imagen"
echo "PASS pull fallido: abortado"

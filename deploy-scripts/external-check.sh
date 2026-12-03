#!/usr/bin/env bash
# Verificación externa de solo lectura de un entorno publicado (staging o producción).
# Corre desde tu equipo, no desde el Droplet. No inicia sesión, no envía formularios ni escribe datos.
# Uso: bash deploy-scripts/external-check.sh staging.ejemplo.com
set -uo pipefail

domain="${1:-}"
if [[ -z "$domain" || "$domain" == *"/"* ]]; then
  echo "Uso: $0 <dominio sin https://>" >&2
  exit 2
fi
for bin in curl openssl getent timeout; do
  command -v "$bin" > /dev/null || { echo "Falta $bin" >&2; exit 2; }
done

base="https://${domain}"
failures=0
pass() { printf 'PASS %s\n' "$1"; }
fail() { printf 'FAIL %s\n' "$1"; failures=$((failures + 1)); }

ip="$(getent ahostsv4 "$domain" | awk 'NR==1 {print $1}')"
[[ -n "$ip" ]] && pass "DNS ${domain} -> ${ip}" || { fail "DNS no resuelve ${domain}"; exit 1; }

redirect="$(curl -sS -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 15 "http://${domain}/" 2>/dev/null)"
[[ "$redirect" =~ ^30[1278]\ https://"${domain}"/ ]] && pass "HTTP redirige a HTTPS" || fail "HTTP no redirige a HTTPS (${redirect})"

# curl valida cadena y nombre del certificado por defecto.
up="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 "${base}/up" 2>/dev/null)"
[[ "$up" == "200" ]] && pass "/up 200 con certificado válido" || fail "/up devolvió ${up:-error TLS/red}"

days="$(echo | timeout 15 openssl s_client -connect "${domain}:443" -servername "$domain" 2>/dev/null \
  | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)"
if [[ -n "$days" ]]; then
  left=$(( ( $(date -d "$days" +%s) - $(date +%s) ) / 86400 ))
  (( left >= 14 )) && pass "Certificado vence en ${left} días" || fail "Certificado vence en ${left} días"
else
  fail "No se pudo leer el certificado"
fi

if echo | timeout 15 openssl s_client -connect "${domain}:443" -servername "$domain" -tls1_1 > /dev/null 2>&1; then
  fail "Acepta TLS 1.1"
else
  pass "Rechaza TLS 1.1"
fi

headers="$(curl -sS -D - -o /dev/null --max-time 15 "${base}/admin/login" 2>/dev/null | tr -d '\r')"
for h in Strict-Transport-Security Content-Security-Policy X-Frame-Options X-Content-Type-Options Referrer-Policy Permissions-Policy; do
  n="$(grep -ci "^${h}:" <<< "$headers")"
  [[ "$n" == "1" ]] && pass "Cabecera ${h} (una vez)" || fail "Cabecera ${h} aparece ${n} veces"
done
grep -qiE '^server:.*[0-9]' <<< "$headers" && fail "Server expone versión" || pass "Server sin versión"
grep -qi '^x-powered-by:' <<< "$headers" && fail "Expone X-Powered-By" || pass "Sin X-Powered-By"
grep -i '^set-cookie:' <<< "$headers" | grep -vqi 'secure' && fail "Cookie sin Secure" || pass "Cookies con Secure"

for path in /.env /.git/config /composer.lock /storage/logs/laravel.log /index.php/../.env; do
  code="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 --path-as-is "${base}${path}" 2>/dev/null)"
  [[ "$code" =~ ^(403|404)$ ]] && pass "${path} bloqueado (${code})" || fail "${path} devolvió ${code}"
done

for port in 3306 6379 8080 9000 25060 33060; do
  if timeout 4 bash -c "exec 3<>/dev/tcp/${ip}/${port}" 2> /dev/null; then
    fail "Puerto ${port} abierto en ${ip}"
  else
    pass "Puerto ${port} cerrado"
  fi
done

echo "RESULTADO: ${failures} fallo(s)"
(( failures == 0 ))

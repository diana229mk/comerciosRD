# S-14 · Privatizar el repositorio y los paquetes GHCR

Estado: **pendiente**. Se ejecuta solo después de que el responsable contrate GitHub Pro y se comprueben las protecciones disponibles. No se contrata nada automáticamente.

Repositorio: `diana229mk/comerciosRD`. Paquetes: `comercios-rd-php` y `comercios-rd-nginx` (hoy públicos). Nunca pegues tokens en chats, issues, commits ni argumentos de línea de comandos.

## 0. Antes de empezar (estado verificado el 2026-12-01)

- Cuenta personal Free: `main` sin protección ni rulesets; *secret scanning* y *push protection* activos solo por ser público.
- Al pasar a privado con Pro: la protección de ramas y los rulesets siguen disponibles. *Secret scanning* y *push protection* **no** (requieren organización con GitHub Secret Protection). gitleaks en CI (P-10) los sustituye.
- Actions en privado con Pro: 3.000 min/mes incluidos; CI consume ~15 min por ejecución. Excedente: $0.006/min (Linux).
- Cambiar la visibilidad conserva el historial, los issues, los PR y los secretos de Actions.

## 1. Contratar Pro (responsable)

1. GitHub → foto de perfil → *Settings* → *Billing and plans* → *Plans and usage* → *Upgrade* a **Pro** (~$4/mes).
2. *Billing and plans* → *Spending limits* → Actions: **$0** (evita cargos por excedente; si se agotan los minutos, CI se detiene y se avisa).

## 2. Proteger `main` (antes de privatizar)

*Settings* del repositorio → *Rules* → *Rulesets* → *New branch ruleset*:

| Campo | Valor |
|---|---|
| Ruleset name | `main-protection` |
| Enforcement status | Active |
| Bypass list | Vacía |
| Target branches | *Include default branch* |
| Restrict deletions | Sí |
| Block force pushes | Sí |
| Require a pull request before merging | Sí; 0 aprobaciones (un solo desarrollador); *Dismiss stale approvals* sí |
| Require status checks to pass | Sí; *Require branches to be up to date* sí |
| Checks obligatorios | `Validación estática y dependencias`, `Dependencias JS`, `Suite Unit (Docker aislado)`, `Feature e Integration (Docker aislado)`, `Imagen de producción y escaneo` |

Comprobación: `gh api repos/diana229mk/comerciosRD/rules/branches/main` debe listar `deletion`, `non_fast_forward`, `pull_request` y `required_status_checks`. Un `git push` directo a `main` debe ser rechazado.

## 3. Privatizar el repositorio

1. *Settings* → *General* → *Danger Zone* → *Change repository visibility* → **Make private**. Confirma escribiendo el nombre.
2. Verifica: `gh repo view diana229mk/comerciosRD --json visibility` → `PRIVATE`.
3. Abre un PR trivial (o *Re-run* del último CI en `main`) y confirma los 5 checks en verde y que el ruleset sigue activo.

## 4. Privatizar los paquetes GHCR

Para cada paquete (`comercios-rd-php`, `comercios-rd-nginx`): perfil → *Packages* → paquete → *Package settings*:

1. *Manage Actions access*: el repositorio `comerciosRD` con rol **Write** (lo usa `release-images.yml` con `GITHUB_TOKEN`).
2. *Danger Zone* → *Change visibility* → **Private**.

Verifica sin credenciales: `curl -s -o /dev/null -w '%{http_code}\n' https://ghcr.io/v2/diana229mk/comercios-rd-php/manifests/<sha12>` debe dar `401` (antes daba `200`). Tras el siguiente push a `main`, *Release images* debe publicar sin errores.

## 5. Acceso del servidor a imágenes y código

En GitHub (responsable):

1. *Settings* → *Developer settings* → *Personal access tokens* → *Tokens (classic)* → *Generate new token*: nota `droplet-staging-ghcr`, caducidad 90 días, **solo** `read:packages`. Uno por entorno (staging y producción).
2. En el repositorio → *Settings* → *Deploy keys* → *Add deploy key*: la clave pública generada en el Droplet (`ssh-keygen -t ed25519 -N '' -f /root/.ssh/comerciosrd_deploy`), **sin** *Allow write access*.

En el Droplet (como root):

```bash
docker login ghcr.io -u diana229mk          # pega el token en el prompt
chmod 600 /root/.docker/config.json
printf 'Host github.com\n  IdentityFile /root/.ssh/comerciosrd_deploy\n  IdentitiesOnly yes\n' >> /root/.ssh/config
git -C /opt/comerciosrd remote set-url origin git@github.com:diana229mk/comerciosRD.git
git -C /opt/comerciosrd fetch --quiet && echo OK
```

Rotación: registra la fecha de caducidad del token; al renovarlo, repite `docker login` y revoca el anterior.

## 6. Mantener gitleaks y los controles

- No se elimina ni se omite el job de gitleaks (P-10) ni Trivy (P-09); el ruleset los vuelve obligatorios al exigir los checks de CI.
- Dependabot alerts y *Dependency graph* siguen disponibles en privado: *Settings* → *Code security* → actívalos si aparecen desactivados.

## 7. Exposición histórica de credenciales

El repositorio fue público; asume que todo su historial fue copiado.

1. Escaneo completo sin mostrar valores:

   ```bash
   gitleaks git --redact --no-banner --report-format json --report-path /tmp/gitleaks-history.json .
   jq 'length' /tmp/gitleaks-history.json
   ```

   Resultado esperado: solo los 2 hallazgos ficticios registrados en `.gitleaksignore` (verificado el 2026-12-01 sobre todo el historial).
2. Cualquier hallazgo nuevo se trata como credencial expuesta: **rotarla** en el proveedor (no basta con borrarla del historial) y registrarla en el checklist sin el valor.
3. Credenciales que nunca estuvieron en el repositorio (`APP_KEY`, MySQL, Redis, SMTP, tokens) se generan en el Droplet con `init-do-env.sh` y no requieren rotación por este motivo.
4. Borra `/tmp/gitleaks-history.json`.

## 8. Cierre

S-14 pasa a PASS cuando: Pro activo; ruleset verificado; repositorio y ambos paquetes privados (`401` anónimo); CI y *Release images* en verde después del cambio; Droplet con token `read:packages` y deploy key de solo lectura; escaneo histórico sin credenciales reales.

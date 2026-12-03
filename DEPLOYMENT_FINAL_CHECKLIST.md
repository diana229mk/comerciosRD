# Checklist final de despliegue — Comercios RD en DigitalOcean

Fuente única de seguimiento hacia producción. Complementa, sin repetir, a
[PRODUCTION_READINESS_AUDIT.md](PRODUCTION_READINESS_AUDIT.md).

- **Rama:** `main` (PR #1 fusionado el 2026-12-01, merge `c8effcb`; la rama de trabajo se conserva).
- **Último commit integrado:** `9818d5f` (fusión del PR #3, 2026-12-03). PR #2 fusionado (`8352b54`), parche Laravel 12.75.0 por GHSA-8h64-cpq2-9h2g (`b2610a3`), PR #3 fusionado (`9818d5f`). CI de `main` PASS e imágenes publicadas (Release images run `47028475672`). S-08 PR-B en el PR #4 (`feat/s08-branch-stock`, CI `47118406033` 5/5 PASS sobre `ecd4716`), fusión autorizada el 2026-12-03; el SHA de fusión y la publicación de imágenes se registran en el informe de cierre.
- **Corte de este checklist:** 2026-12-03.
- **Estrategia vigente (decisión del responsable, 2026-12-01):** los datos de `comercios_rd` son simulados y no se migran; producción arranca vacía; sin reconstrucciones locales mientras falte espacio; builds y pruebas en GitHub Actions (migraciones autorizadas solo en bases efímeras de CI); validación de infraestructura en staging de DigitalOcean; Pint pospuesto; e-CF desactivado.

**Progreso:** 29 de 58 controles cerrados (PASS, HIST o N/A) = **50,0 %**; contando los PREP al 50 % = **62,1 %** (2026-12-03: P-09 y P-10 pasan a PASS; S-08 pasa a PASS). Base: las 57 filas de las fases 1–7 más S-14. Fórmula explícita desde esta revisión; los porcentajes anteriores (50,8 % y 53,2 %) usaban una base distinta y no son comparables.

**Estado de producción: NO APTO.** La activación requiere, además, la
autorización expresa del responsable.

## Leyenda de estados

| Estado | Significado |
|---|---|
| **PASS** | Completado y verificado con evidencia de esta revisión o de la ejecución actual. |
| **HIST** | Completado con evidencia histórica, en un alcance ya documentado y sin cambios posteriores que lo invaliden. |
| **PREP** | Preparado en el repositorio, pero sin ejecutar ni verificar. |
| **PEND** | Pendiente. |
| **BLOQ** | Bloqueado por una dependencia externa o una autorización. |
| **N/A** | No aplica. |

**Necesidad para el lanzamiento** (sección «Clasificación para el lanzamiento»): CRÍTICA (indispensable para producción), NECESARIA (antes del lanzamiento), POSPONIBLE (después), N/A.

**Prioridades:** P0 bloquea el despliegue; P1 se exige antes de recibir datos
reales; P2 se exige antes de escalar.

## FASE 1 — Diagnóstico consolidado

| ID | Tarea | Prioridad | Estado | Evidencia | Bloqueo | Próxima acción |
|---|---|---|---|---|---|---|
| D-01 | Inventario Git y cambios pendientes | P0 | PASS | 43 cambios sin commit (2026-11-22), repartidos en los grupos A–F sin solapamientos y un archivo local excluido. La rama está alineada con `origin`. | — | — |
| D-02 | Rama de integración frente a `main` | P0 | PASS | PR #1 fusionado en `main` el 2026-12-01 (merge `c8effcb`, head `b1eeb73`) tras CI 5/5 PASS (run `46653821522`). CI de `main` 5/5 PASS (run `46657077624`). Sin despliegue automático: único workflow `ci.yml`, `contents: read`, sin secretos, entornos, webhooks ni publicación de imágenes; 0 deployments en GitHub. | — | — |
| D-03 | Vulnerabilidades de dependencias (`composer audit --locked`) | P0 | PASS | 2026-11-22: `laravel/framework` 12.73.0. 2026-12-01: CI falló por 20 avisos publicados el 2026-11-25 (Filament, Symfony, `league/csv`); actualización acotada a parches: Filament 3.3.54→3.3.59, Livewire 3.8.12, Symfony `http-kernel`/`http-foundation`/`html-sanitizer` 7.4.25, `mailer`/`routing` 7.4.24, `league/csv` 9.30.1; assets de Filament republicados. `composer audit --locked`: sin avisos. Validado en CI (ver Registro). | — | — |
| D-04 | Vulnerabilidades JS e imagen base | P1 | PASS | `npm audit --omit=dev`: 0 vulnerabilidades. Trivy sobre la imagen de producción (`--target app`): sin CRITICAL/HIGH con parche, CI run `45037433737` (commit `c3c8912`, PR #1). | — | — |
| D-05 | Alcance de e-CF | P0 | PASS | `ECF_ENABLED=false` está fijado en `compose.production.yaml` y lo exige `docker/production-guard.sh`. | — | — |

## FASE 2 — Integración de cambios pendientes

| ID | Tarea | Prioridad | Estado | Evidencia | Bloqueo | Próxima acción |
|---|---|---|---|---|---|---|
| G-A | Commit A: branch scope en `SaleObserver`, `AccountingOutboxService` y `PosApiTest` | P0 | PASS | Diff en `commits/A.diff`, validado en V-01 (imagen `20261122`, 485 PASS + TLS 16/123). | — | Commit `5b93600`, integrado en `main` (`c8effcb`). |
| G-B | Commit B: proxies, Redis TLS, preflight y disco público | P0 | PASS | Diff en `commits/B.diff`, validado en V-01 (imagen `20261122`, 485 PASS + TLS 16/123). Incluye las claves `portability.db_username/password` que usa F. Los tests `EdgeSecurityTest`, `SecurityPreflightTest` y `RedisTlsTest` se incluyen en el commit. | — | Commit `2b9dccc`, integrado en `main` (`c8effcb`). |
| G-C | Commit C: paquete DigitalOcean (con separación de cuentas, rollback y monitor) | P0 | PASS | `commits/C.diff` regenerado: 21 archivos (incluye `rollback-do.sh`, `ops-check.sh`, `mysql-accounts.template` y `tests/deploy/production-guard-roles.sh`); validado en V-01 (imagen `20261122`, 485 PASS + TLS 16/123). Escaneo de secretos: solo marcadores `REPLACE_WITH_*` y valores de prueba. | — | Commit `6266714`, integrado en `main` (`c8effcb`). |
| G-D | Commit D: `composer.lock` y `.dockerignore` | P0 | PASS | Incluye Symfony y Laravel 12.73.0. Audit limpio; validado en V-01 (imagen `20261122`, 485 PASS + TLS 16/123). | — | Commit `4437e45`, integrado en `main` (`c8effcb`). |
| G-F | Commit F: `LoginUnlock`, credenciales de backup, CI y checklist | P0 | PASS | 5 archivos: `LoginUnlock.php`, `PortabilityBackup.php`, `PortabilityWorkflowTest.php`, `.github/workflows/ci.yml`, `DEPLOYMENT_FINAL_CHECKLIST.md`; validado en V-01 (imagen `20261122`, 485 PASS + TLS 16/123). Depende de B (config) y C (script del guard que usa CI). | — | Commit `cdc3b08`, integrado en `main` (`c8effcb`). |
| G-E | Commit E: estado consolidado en la auditoría | P1 | PASS | Registra las 483 pruebas y `MysqlTlsTest` 16/123. | — | Commit `c8a9d6c`, integrado en `main` (`c8effcb`). |
| G-X | Excluir `compose.data02-validation.yaml` | P1 | PASS | Queda sin rastrear por decisión del responsable. | — | — |

## FASE 3 — Seguridad y bases de datos

| ID | Tarea | Prioridad | Estado | Evidencia | Bloqueo | Próxima acción |
|---|---|---|---|---|---|---|
| S-01 | Guard de pruebas: bloquear conexiones fuera del runtime autorizado | P0 | PASS | Commits `64eb858` y `0f0540d`. La suite de 2026-11-21 incluyó sondas negativas y `DatabaseConnectionGuardTest`, `DatabaseTargetPolicyTest` y `ArtisanDatabaseGuardTest`. | — | — |
| S-02 | Bloqueo de comandos destructivos (`migrate:fresh`, `refresh`, `reset`, `db:wipe`, seeders) | P0 | PASS | `ArtisanDatabaseGuardTest` (20 pruebas) en la suite de 483. | — | — |
| S-03 | `TRUNCATE` fuera del bloqueo DDL | P2 | PASS | El único uso (`login:unlock --all`) pasa a `DELETE` (F-03). En producción, `comercios_app` no tiene `DROP`, así que MySQL rechaza `TRUNCATE`. | — | — |
| S-04 | Cuentas MySQL separadas en el host (app y migrador) | P0 | HIST | Medida 6, 2026-11-20: `comercios_app` solo DML, `comercios_migrator` con DDL, `comercios_user` bloqueada, con reversión disponible. | — | — |
| S-05 | Separar cuentas en Managed MySQL (app, migrador, backup) | P0 | BLOQ | Preparado: `deploy/digitalocean/mysql-accounts.template`; `init-do-env.sh` genera las contraseñas y el SQL (0600). | Recurso externo (F-05) | Aplicarlo como `doadmin` en staging y comprobar `SHOW GRANTS`. |
| S-06 | Usuario de pruebas aislado | P0 | PASS | `comercios_storage_test` y `comercios_data02_test` con privilegios solo sobre `comercios_rd_storage_test`, confirmado por el preflight TLS de 2026-11-22. | — | — |
| S-07 | Aislamiento multiempresa (`business_id`) | P0 | HIST | Casos de SEC-01 y SEC-02 (`1138287`) y `EdgeSecurityTest` dentro de las 483. SEC-03 (contrato de NULL) sigue abierto. | Decisión funcional sobre SEC-03 | Cerrar SEC-03 (S-08). |
| S-08 | SEC-03: aislamiento entre sucursales y contrato de `branch_id` NULL | P0 | PASS | Reglas del responsable (2026-12-01); diseño y deuda técnica en `docs/s08-branch-isolation-proposal.md`. Empresas aisladas y consolidado: cumplen. **PR-A** (PR #3, `9818d5f`): G1, G2, G5, `branch_id` NULL no visible para sucursales, accountant consolidado de solo lectura, supervisor y manager atados a su sucursal, creación fallo-cerrado. **PR-B** (PR #4): G3 existencias por sucursal (`branch_stocks` alimentado solo por movimientos, venta bloqueada sin existencia local, transferencias atómicas que conservan el total), G4 catálogo compartido, existencia inicial sin sucursal falla cerrada, vistas de stock consolidado ocultas a perfiles de sucursal (`ConsolidatedStockAccess`). Sin cambios contables. CI del PR #4 run `47118406033` 5/5 PASS sobre `ecd4716` (Unit 127, Feature 314 con 2 omitidas, CxC 16, colas 41). Deuda aceptada: alertas, reposición y analítica por sucursal (TD-S08-1 a 4). | — | V-04 en staging con el commit fusionado. |
| S-09 | Integridad financiera (cobros duplicados, sobrepago, idempotencia, concurrencia) | P0 | PASS | Suite de 2026-11-21 con imagen `20261121b`: Financial 50/201, SaleCredit 42/112, concurrencia CxC 16/16, cola contable 41/41. | — | — |
| S-10 | Reembolsos, caja y asientos | P0 | HIST | Incluidos en Feature (295) y en las regresiones F1, INF-02 e INF-04. | — | — |
| S-11 | Legado de INF-05 (ventas antiguas sin evento) y reconciliador | P1 | N/A | Con base vacía (O-07) no hay ventas heredadas sin evento; el reconciliador de outbox sigue activo para ventas nuevas. | — | — |
| S-12 | HTTP-01: encabezados duplicados entre Nginx y el middleware | P2 | PREP | Commit `3b87eb2`: Nginx oculta los tres encabezados de FastCGI y los emite una sola vez desde el bloque `server`. `nginx -t` PASS en CI (run `45037978747`). | V-05 | Verificar en staging que cada encabezado aparece una vez (HTML, estáticos y errores). |
| S-13 | TLS de MySQL | P0 | PASS | `MysqlTlsTest` 16/123 el 2026-11-22 (`TLS_AES_256_GCM_SHA384`, rechazo de CA incorrecta, de hostname discordante y de servidor sin TLS). | — | — |

## FASE 4 — Infraestructura y configuración

| ID | Tarea | Prioridad | Estado | Evidencia | Bloqueo | Próxima acción |
|---|---|---|---|---|---|---|
| F-01 | El servicio `migrate` usa credenciales del migrador, no las de la app | P0 | PREP | `migrate` carga `migrator.env` y `COMERCIOS_DB_ROLE=migrator`; el guard rechaza la cuenta de la app y `doadmin`. Compose renderizado: `migrate`→`comercios_migrator`, app→`comercios_app`. `tests/deploy/production-guard-roles.sh`: 12/12. | Verificación real en staging (V-02) | — |
| F-02 | Credenciales de backup separadas para `portability:backup` | P0 | PASS | `PORTABILITY_DB_USERNAME`/`PASSWORD` solo en el scheduler (`backup.env`). El guard exige backup.env y rechaza reutilizar la cuenta de la app. Dos pruebas nuevas en `PortabilityWorkflowTest`, aprobadas en V-01. | — | Confirmar la cuenta de backup en staging (V-04). |
| F-03 | `login:unlock --all` sin `TRUNCATE` | P1 | PASS | `LoginUnlock.php`: `delete()`. `php -l` y Pint OK; suite V-01 485 PASS. | — | — |
| F-04 | Producción falla en cerrado (production guard y preflight estricto) | P0 | HIST | `docker/production-guard.sh` y `SecurityPreflightTest` dentro de las 483. | — | — |
| F-05 | Droplet, VPC, Managed MySQL 8.4, dominio, DNS y correo SMTP | P0 | BLOQ | Lista exacta en `docs/digitalocean.md` («Dependencias externas antes de staging»): 12 recursos por entorno. | Cuenta DigitalOcean, dominio, SMTP, IP de administración | El responsable crea los recursos de staging y comparte región, dominio, IP y proveedor SMTP. |
| F-06 | Cloud Firewall (22 solo desde la IP de administración; 80 y 443 públicos) | P0 | BLOQ | Solo documentado. Docker publica puertos por encima de `ufw`, así que hace falta el firewall de DigitalOcean. | F-05 | Crearlo y verificarlo con un escaneo externo en staging. |
| F-07 | Endurecimiento SSH (claves, sin root ni contraseña) y actualizaciones automáticas | P1 | PREP | `bootstrap-droplet.sh`: `unattended-upgrades` y un drop-in de sshd (sin contraseña, root solo con clave, `MaxAuthTries 3`). Se aplica solo si existe una clave y `sshd -t` pasa. | F-05 | Verificarlo en el Droplet de staging. |
| F-08 | HTTPS automático (Caddy y ACME) | P0 | PREP | `deploy/caddy/Caddyfile`. Sin verificar: requiere DNS. | F-05 | Verificarlo en staging. |
| F-09 | Sesiones, caché, colas y mantenimiento en Redis con contraseña | P0 | PREP | `compose.production.yaml` y el guard (contraseña de 16 caracteres o más). | — | Verificarlo en staging. |
| F-10 | Worker y scheduler supervisados (`restart`, healthcheck, `onOneServer`) | P0 | PREP | Healthchecks por `cmdline`: no prueban progreso real. | — | Añadir una alerta de cola atascada (O-03). |
| F-11 | Logs con rotación | P1 | PREP | json-file de 10 MB × 5 y `LOG_CHANNEL=stderr`. | — | Verificarlo en staging. |
| F-12 | Archivos privados fuera de `public/` | P0 | HIST | Pruebas de documentos privados dentro de las 483. | — | — |
| F-13 | Almacenamiento: disco local en el primer nodo; Spaces para escalar | P2 | PREP | El disco público es configurable (grupo B). | — | — |
| F-14 | Capacidad de almacenamiento del host de trabajo | P1 | N/A | 2026-12-01: 2,7 GB libres (95 %), por debajo del mínimo de 3 GB para construir. Por decisión del responsable no se reconstruyen imágenes localmente; builds y pruebas pasan a GitHub Actions (P-01, P-08). Imágenes, volúmenes y respaldos locales se conservan. | — | — |

## FASE 5 — Automatización del despliegue

| ID | Tarea | Prioridad | Estado | Evidencia | Bloqueo | Próxima acción |
|---|---|---|---|---|---|---|
| P-01 | CI: validación, lint y pruebas en GitHub Actions | P1 | PASS | `.github/workflows/ci.yml` en `main`: validación estática y `composer audit`, dependencias JS, Unit, Feature e Integration en Docker aislado y escaneo Trivy. 5/5 PASS en `main` (run `46657077624`). | — | — |
| P-02 | Despliegue reproducible con imágenes etiquetadas por commit | P0 | PREP | `deploy-do.sh` exige checkout limpio, etiqueta `comercios-rd-{php,nginx}:<sha12>` y registra `deploy-state/current` y `previous`. | V-02 | Ensayar en staging. |
| P-03 | Escaneo de vulnerabilidades de las imágenes | P1 | PASS | Trivy v0.36.0 (fijado por SHA), CRITICAL/HIGH con parche, `exit-code: 1`. 2026-12-01: falló por 6 CVE de Debian (linux-pam, zstd, linux-libc-dev); corregido con `apt-get upgrade` en la etapa base (`b1eeb73`); PASS en run `46653821522` y en `main`. 2026-12-02 (PR #2): la imagen `web` también se escanea; Nginx 1.28 (fuera de soporte, CVE críticos sin parche en su rama) → `nginx:1.30-alpine` + `apk upgrade` (`92baa25`, `815a9f7`); CI run `46746531347` PASS. | — | — |
| P-04 | Respaldo obligatorio antes de migrar | P0 | PREP | `deploy-do.sh` ejecuta `portability:backup` (cuenta de backup) antes de `migrate`; si falla, no migra. También registra `schema-changed-<sha>`. | V-02 | Ensayar en staging. |
| P-05 | Rollback de código separado del de esquema | P0 | PREP | `deploy-scripts/rollback-do.sh` (sin build, sin migraciones, conserva réplicas). Se niega si un despliegue posterior migró. Probado con un `docker` simulado: 6/6 casos. | V-07 | Ensayar en staging. |
| P-07 | Pint como puerta de CI | P2 | PEND | 235 archivos heredados no cumplen el estilo. Pospuesto por decisión del responsable (2026-12-01). | — | Tras el lanzamiento: reformatear en un commit aislado, sin cambios de lógica. |
| P-08 | Suites Feature e Integration en CI | P1 | PASS | Job `feature-integration` + `compose.ci.yaml`: MySQL 8.4 efímero (tmpfs), sonda negativa del guard, 72 migraciones con el usuario de pruebas restringido, Feature 295/1389 (2 omitidas), CxC 16/450, colas 41/1005, restauración 6/47, `MysqlTlsTest` 16/123. CI run `45039863715`: 5/5 jobs PASS. | — | — |
| P-09 | Imágenes construidas en CI y publicadas en GHCR; el Droplet no compila | P0 | PASS | `.github/workflows/release-images.yml`: tras CI aprobado en `main`, build `app` y `web`, `nginx -t`, Trivy de ambas, push `ghcr.io/diana229mk/comercios-rd-{php,nginx}:<sha12>` con etiqueta de revisión; sin `latest` ni sobrescritura; `contents: read` + `packages: write`; sin acceso a servidores. `deploy-do.sh` con `COMERCIOS_IMAGE_REGISTRY`: pull, verificación de revisión y retag; aborta antes de migrar si no coincide. `tests/deploy/deploy-do-registry.sh` 3/3 (docker simulado), en CI. Validado en el PR #2: run `46746531504` (build, `nginx -t` y Trivy de ambas imágenes; sin publicar en PR).  Primera publicación tras fusionar: Release images run `47028475672` (`comercios-rd-php` y `comercios-rd-nginx`, etiqueta `9818d5fdb4a5`). **Hallazgo:** los paquetes GHCR son **públicos** (pull anónimo del manifiesto = 200); las imágenes no contienen `.env`, `.git` ni `storage` (`.dockerignore`), así que no exponen más que el repositorio público. | — | Al privatizar el repositorio (S-14), poner ambos paquetes en privado y usar un token de solo lectura en el Droplet. |
| P-10 | Escaneo de secretos propio en CI (gitleaks) | P1 | PASS | gitleaks 8.30.1 con checksum verificado, historial completo y valores redactados, en el job estático. Historial local (29 commits): 2 hallazgos, ambos valores ficticios de prueba, registrados en `.gitleaksignore`; con ellos, 0 hallazgos. Ejecutado en el job estático del PR #2 (run `46746531347`): PASS.  Ejecutado en `main` (run `47027881877`): PASS. | — | — |
| P-11 | Verificación externa automatizada | P0 | PREP | `deploy-scripts/external-check.sh <dominio>`: DNS, HTTP→HTTPS, certificado, TLS 1.1 rechazado, `/up`, cabeceras únicas, archivos sensibles y puertos internos cerrados. Probado contra un sitio público (discrimina PASS y FAIL). | V-02 | Ejecutar en staging y en producción. |
| P-06 | Procedimiento ante un fallo de despliegue | P0 | PREP | `docs/digitalocean.md`, sección «Fallo de despliegue y rollback»: tres escenarios, mantenimiento y restauración en una base nueva. | V-07 | — |

## FASE 6 — Validación en staging

| ID | Tarea | Prioridad | Estado | Evidencia | Bloqueo | Próxima acción |
|---|---|---|---|---|---|---|
| V-01 | Reconstruir la imagen de pruebas y ejecutar la suite completa tras A–F | P0 | PASS | Local 2026-11-22: imagen `20261122` (`04724f14`), 485 PASS y TLS 16/123 (histórico). Vigente 2026-12-01 en CI (tras parches de dependencias y de la imagen base): run `46653821522` y `main` `46657077624`: Unit 127/264, Feature 295/1389 (2 omitidas), CxC 16/450, colas 41/1005, restauración 6/47, TLS 16/123, Trivy sin CRITICAL/HIGH con parche. | — | Las validaciones siguientes se ejecutan en CI, no en local. |
| V-02 | Staging en DigitalOcean (Droplet y base separados de producción) | P0 | BLOQ | — | F-05 | Desplegar con `deploy-do.sh` y `COMERCIOS_ENV_FILE` de staging. |
| V-03 | Healthchecks y `/up` en staging | P0 | BLOQ | — | V-02 | — |
| V-04 | Prueba funcional de humo (login con 2FA, venta, crédito, cobro, devolución, caja, reportes) | P0 | BLOQ | Guion F-1 a F-14 en `docs/staging-validation.md`, con la prueba de CI que ya cubre cada punto. | V-02 | Ejecutar el guion. |
| V-05 | Escaneo externo de puertos y encabezados HTTPS | P0 | BLOQ | `deploy-scripts/external-check.sh` (P-11) + `nmap` desde una red ajena. | V-02 | `RESULTADO: 0 fallo(s)`. |
| V-06 | Backup en staging y restauración en una base nueva | P0 | BLOQ | La restauración aislada local está verificada (HIST); falta hacerlo en DigitalOcean. | V-02 | `portability:backup` y `portability:restore` hacia una base nueva. |
| V-07 | Rollback de código, caída de contenedor, reinicio y alerta real | P0 | BLOQ | Procedimiento en `docs/staging-validation.md` §3 (rendimiento) y §5. | V-02, P-05 | Ensayar en staging. |

## FASE 7 — Operación y revisión final

| ID | Tarea | Prioridad | Estado | Evidencia | Bloqueo | Próxima acción |
|---|---|---|---|---|---|---|
| O-01 | Copia externa cifrada del respaldo de `comercios_rd` | P0 | N/A | Decisión y aceptación del responsable (2026-12-01): los datos de `comercios_rd` son simulados, sin valor comercial, y no requieren recuperación externa. Los respaldos locales existentes se conservan sin generar copias nuevas. | — | — |
| O-02 | Backups automáticos fuera del Droplet | P0 | PEND | Para el lanzamiento basta con los backups diarios y la recuperación a un punto en el tiempo de Managed MySQL (fuera del Droplet, incluidos en el plan). La sincronización del volumen `production_backups` con Spaces queda como POSPONIBLE. | F-05 | En staging: confirmar backups y retención de Managed MySQL y restaurar uno en un clúster o base nueva (V-06). |
| O-03 | Monitoreo y alertas (CPU, disco, memoria, `/up`, cola, edad del último backup) | P0 | PREP | `deploy-scripts/ops-check.sh` (cron: `/up`, contenedores, disco, backup < 26 h; syslog y webhook), probado con un `docker` simulado. Monitoring y Uptime de DigitalOcean documentados. | F-05; webhook o correo de alertas | Activarlo en staging y provocar una alerta. |
| O-04 | Recuperación ante desastres (RPO/RTO) | P1 | PEND | La auditoría lo deja PENDIENTE. | V-06 | Ensayo integral. |
| O-05 | Usuario master con 2FA | P0 | BLOQ | `docs/production-launch.md` §2: `make:master-admin` interactivo, sin `--password`; el preflight exige `SECURITY_2FA_REQUIRE_MASTER=true`. Las migraciones no insertan datos; no se ejecuta ningún seeder. | V-02 | — |
| O-06 | Revisión final y autorización expresa | P0 | BLOQ | Criterios objetivos P-1 a P-10 en `docs/production-launch.md` §4. | Todos los P0 | — |
| O-07 | Carga inicial de datos: base vacía o migración desde `comercios_rd` | P0 | PASS | Decisión del responsable (2026-11-22, ratificada 2026-12-01): producción arranca con **base vacía** y solo la configuración inicial indispensable (migraciones y usuario master con 2FA). Cancelada toda planificación de migración de los datos simulados de `comercios_rd`. | — | Crear el usuario master con 2FA tras el primer despliegue (O-05). |

## Clasificación para el lanzamiento (2026-12-01)

Todas las tareas no cerradas. Ninguna reclasificación retira controles de seguridad, aislamiento multiempresa, integridad financiera ni la recuperación de datos comerciales futuros.

| ID | Necesidad | Motivo |
|---|---|---|
| S-05 | CRÍTICA | Cuentas separadas (app DML, migrador, backup) en Managed MySQL. |
| F-01 | CRÍTICA | Migraciones solo con la cuenta del migrador; se verifica en V-02. |
| F-05 | CRÍTICA | Sin recursos de DigitalOcean no hay staging ni producción. |
| F-06 | CRÍTICA | Docker publica puertos por encima de `ufw`. |
| F-08 | CRÍTICA | HTTPS obligatorio. |
| F-09 | CRÍTICA | Sesiones y colas en Redis con contraseña; se verifica en V-02. |
| P-02 | CRÍTICA | Despliegue reproducible por commit. |
| P-04 | CRÍTICA | Respaldo antes de cada migración (protege datos comerciales futuros). |
| V-02, V-03, V-04, V-05 | CRÍTICA | Únicas validaciones que CI no puede hacer: infraestructura real, TLS público, firewall y humo funcional. |
| V-06 | CRÍTICA | Prueba la recuperación de datos comerciales futuros (backup y restauración en base nueva). |
| O-02 | CRÍTICA | Cubierta con los backups de Managed MySQL; se confirma en V-06. |
| O-05 | CRÍTICA | Único dato inicial de producción: usuario master con 2FA. |
| O-06 | CRÍTICA | Autorización expresa del responsable. |
| S-08 | CRÍTICA | Cerrada: PR-A (`9818d5f`) y PR-B (PR #4). Deuda técnica POSPONIBLE: alertas, reposición y analítica por sucursal (ocultas a perfiles de sucursal). |
| P-09 | CRÍTICA | Cerrada: imágenes escaneadas y publicadas en GHCR; el Droplet no compila. |
| P-11 | CRÍTICA | Automatiza V-05 en staging y producción. |
| P-10 | NECESARIA | Control de secretos independiente de la visibilidad del repositorio. |
| S-12 | NECESARIA | Se verifica dentro de V-05 sin coste adicional. |
| S-14 | NECESARIA | En espera de que el responsable contrate GitHub Pro. Procedimiento exacto en `docs/s14-private-repository.md`. |
| F-07 | NECESARIA | Endurecimiento SSH; lo aplica `bootstrap-droplet.sh`, solo verificar. |
| F-10, O-03 | NECESARIA | Monitoreo, alertas y cola atascada; activar `ops-check.sh` y Uptime check. |
| F-11 | NECESARIA | Rotación de logs; verificación en staging. |
| P-05, P-06, V-07 | NECESARIA | Rollback de código ensayado una vez en staging. |
| F-13 | POSPONIBLE | Spaces solo hace falta al escalar a más de un nodo. |
| O-04 | POSPONIBLE | Ensayo formal de DR; V-06 ya prueba la restauración. |
| P-07 | POSPONIBLE | Pint masivo, por decisión del responsable. |
| Spaces para `production_backups` | POSPONIBLE | Managed MySQL ya conserva backups fuera del Droplet. |
| O-01, F-14, S-11 | N/A | Datos simulados, builds en CI y base vacía. |

## Ruta crítica hacia producción

Dependencias (→ «habilita»):
- ~~Fusión del PR #2 → primera publicación de imágenes~~ (hecho, 2026-12-03).
- ~~S-08 PR-A y PR-B~~ (fusionados) → nuevas imágenes → V-04.
- GitHub Pro → S-14 (`docs/s14-private-repository.md`); no bloquea staging.
- F-05 + F-06 (recursos de staging) → V-02 → V-03, V-04, V-05/P-11, V-06, V-07, S-05, F-01, F-07–F-11, O-03.
- Staging PASS (con el commit que incluye S-08) → recursos de producción → O-05 → O-06.

Orden más eficiente (los pasos 1 y 2 avanzan en paralelo; staging empieza con imágenes de `main` y se revalida solo V-04 tras S-08):

1. ~~Fusionar el PR #2 y el PR #3~~ (hecho 2026-12-03; imágenes `9818d5fdb4a5` en GHCR).
2. **Responsable:** crear los recursos de staging (configuración A, guía paso a paso en `docs/digitalocean-staging-panel.md`); en paralelo, contratar GitHub Pro y aplicar S-14.
3. **Staging:** `bootstrap-droplet.sh` → `init-do-env.sh` → cuentas MySQL (S-05) → `docker login ghcr.io` de solo lectura → `deploy-do.sh` (P-02, P-04, P-09, F-01, F-09) → `external-check.sh` (V-03, V-05, F-06, F-08, S-12).
4. ~~**S-08:** PR #4 fusionado~~ → staging usa directamente las imágenes del commit fusionado; V-04 incluye `docs/staging-validation.md` (sucursales).
5. **Validación de staging** (`docs/staging-validation.md`): guion funcional (V-04, O-05), rendimiento, respaldo y restauración (V-06, O-02), fallos y rollback (V-07, P-05, P-06), alertas (O-03, F-10).
6. **Producción** (configuración B): `docs/production-launch.md`, base vacía, master con 2FA, criterios P-1 a P-10 y autorización expresa (O-06).

## Riesgos abiertos

| ID | Riesgo | Prioridad | Estado | Evidencia | Bloqueo | Próxima acción |
|---|---|---|---|---|---|---|
| S-14 | Repositorio GitHub `diana229mk/comerciosRD` **público**: expone el código y `PRODUCTION_READINESS_AUDIT.md` con hallazgos de seguridad | P1 | PEND | Cambio autorizado con condiciones; **no aplicado** porque se perderían controles (2026-12-01): (1) con cuenta personal Free, el *secret scanning* y la *push protection* (hoy activos) no existen en repos privados (requieren una organización con GitHub Secret Protection); (2) `main` no tiene protección ni rulesets y, en privado, la protección de ramas exige Pro (~$4/mes); (3) Actions en privado: 2.000 min/mes incluidos; CI consume ~15 min facturables por ejecución (~130/mes gratis; 12 ejecuciones desde el 1 de noviembre); después, $0.006/min. El historial se conserva al cambiar la visibilidad. gitleaks sobre las 29 confirmaciones: 2 hallazgos, ambos ficticios, sin credenciales reales (valores no mostrados). | Decisión del responsable (2026-12-01): contratar GitHub Pro y luego privatizar. Pendiente de que el responsable contrate Pro. | Tras Pro: verificar CI, crear la protección de `main` (PR + checks obligatorios), privatizar, **poner en privado los paquetes GHCR `comercios-rd-php` y `comercios-rd-nginx`** (hoy públicos), mantener gitleaks (P-10) y usar un token de solo lectura (`read:packages`) en el Droplet. Estado 2026-12-03: Pro aún no contratado; procedimiento completo en `docs/s14-private-repository.md`. |

## Registro

| Fecha | Acción | Resultado |
|---|---|---|
| 2026-11-21 | Suite completa con la imagen `20261121b` | 483 PASS |
| 2026-11-21 | Commit `75a7415` con push | 6 archivos de prueba |
| 2026-11-22 | Retirada de la imagen `:20261121` | PASS; nada más eliminado |
| 2026-11-22 | `MysqlTlsTest` (proyecto `comercios-rd-tls-20261121b`) | 16/123 PASS; recursos detenidos y conservados |
| 2026-11-22 | Diagnóstico de la FASE 1 | Este documento |
| 2026-11-22 | Laravel 12.73.0 y `composer audit` | Sin avisos |
| 2026-11-22 | F-01, F-02, F-03, F-07, P-01, P-02, P-04, P-05, P-06 y O-03 preparados | Guard 12/12; rollback 6/6; `ops-check` 3/3; render del Compose OK. Las pruebas PHP quedan para V-01. |
| 2026-11-22 | Build `20261122`: fallo por `mysql-accounts.sql.template` (filtro `*.sql*`); renombrado a `mysql-accounts.template` | Corregido; nada creado |
| 2026-11-22 | V-01: imagen `20261122` (`04724f14`), suite completa y `MysqlTlsTest` (`comercios-rd-tls-20261122`, conservado) | 485 PASS (2 omitidas LiveSmoke); TLS 16/123 PASS; `comercios_rd` 72 72 2 76 |
| 2026-11-22 | Commits locales A–F (`5b93600`…`c8a9d6c`), sin push | 43 archivos; árbol limpio salvo `compose.data02-validation.yaml` |
| 2026-11-22 | Push de la rama y PR #1 hacia `main`; corrección de CI (`c3c8912`) | CI 4/4 PASS (run `45037433737`); sin fusionar |
| 2026-11-22 | HTTP-01 corregido en Nginx (`3b87eb2`) y `nginx -t` en CI | CI 4/4 PASS (run `45037978747`) |
| 2026-11-22 | P-08: Feature e Integration en CI (`compose.ci.yaml`) | CI run `45039863715` 5/5 PASS: 485 pruebas + TLS 16/123 |
| 2026-11-22 | Decisión O-07: base vacía; S-11 no aplica | — |
| 2026-12-01 | Revalidación V-01 sin reconstruir: árbol actual frente al manifiesto de la imagen `20261122` (`04724f14`) | Solo difieren `.gitignore`, este checklist, `compose.ci.yaml` y `deploy/nginx/default.conf`; ningún archivo PHP ni de pruebas. Contexto de build sin archivos sensibles. CI `45039863715` sobre `a9d6694`: Unit 127/264, Feature 295/1389 (2 omitidas), CxC 16/450, colas 41/1005, restauración 6/47, TLS 16/123. Reconstrucción local no ejecutada: requiere sudo interactivo y hay 2,7 GB libres (mínimo 3 GB). `comercios_rd` no tocado. |
| 2026-12-01 | Nueva estrategia del responsable: O-01 N/A (datos simulados), base vacía ratificada, sin builds locales (F-14 N/A), Pint pospuesto, pruebas en CI, clasificación de tareas y ruta crítica | Respaldos, volúmenes e imágenes locales conservados; `comercios_rd` no tocado |
| 2026-12-01 | CI `46651403445` (`bea404e`) falló en `composer audit`: avisos nuevos del 2026-11-25. Actualización de seguridad acotada de Composer y assets de Filament | Ver D-03; la validación funcional pasa a CI (V-01 local queda histórico) |
| 2026-12-01 | Trivy: 6 CVE de Debian con parche; `apt-get upgrade` en la imagen base (`b1eeb73`) | CI run `46653821522` 5/5 PASS |
| 2026-12-01 | Fusión del PR #1 en `main` (merge `c8effcb`), autorizada por el responsable | CI de `main` run `46657077624` 5/5 PASS; 0 deployments; rama de trabajo conservada |
| 2026-12-01 | S-08: análisis frente a las reglas del responsable | Empresas aisladas (PASS); sucursales con 5 brechas; propuesta en `docs/s08-branch-isolation-proposal.md`; sin cambios de código |
| 2026-12-01 | S-14: verificaciones previas a privatizar | No aplicado: se perderían el *secret scanning* y la *push protection*; gitleaks del historial sin credenciales reales |
| 2026-12-01 | Preparados P-09 (imágenes en GHCR + modo registro), P-10 (gitleaks), P-11 (`external-check.sh`), `docs/digitalocean-plan.md`, `docs/staging-validation.md` y `docs/production-launch.md` | `deploy-do-registry.sh` 3/3; gitleaks 0 hallazgos con `.gitleaksignore`; `bash -n` OK; sin push |
| 2026-12-02 | PR #2: Trivy de la imagen `web`; Nginx 1.28 → 1.30 + `apk upgrade` (`92baa25`, `815a9f7`) | CI 6/6 PASS (runs `46746531347`, `46746531504`); sin fusionar |
| 2026-12-02 | S-08 PR-A en el PR #3 (borrador): `BranchScope` sin NULL, roles consolidados, creación fallo-cerrado, accountant solo lectura, CxC por sucursal de la venta | Primera ejecución: 29 pruebas antiguas sin sucursal asignada o con fixtures cruzados; corregidas las fixtures y el scope de CxC (no global, para no alterar la integridad de crédito). Run `46750348905` 5/5 PASS |
| 2026-12-02 | Diseño PR-B (existencias por sucursal) en `docs/s08-branch-isolation-proposal.md` | Pendiente de aprobación: cambia inventario y venta |
| 2026-12-03 | Fusión autorizada del PR #2 (`8352b54`); CI de `main` falló por GHSA-8h64-cpq2-9h2g (laravel/framework) | Actualización solo del lock a Laravel 12.75.0 (`b2610a3`); `composer audit` limpio |
| 2026-12-03 | Fusión autorizada del PR #3 (`9818d5f`) | CI de `main` PASS; Release images run `47028475672`: imágenes `9818d5fdb4a5` publicadas (P-09 PASS); gitleaks en `main` run `47027881877` (P-10 PASS). Paquetes GHCR públicos: ver S-14 |
| 2026-12-03 | S-08 PR-B implementado en el PR #4 (borrador): `branch_stocks`, transferencias entre sucursales, catálogo compartido | Primera CI: 28 fallos por fixtures sin existencia por sucursal y una fuga de contexto previa en `Business::ensureMainBranch()` (corregida con `TenantContext::run`). FEFO sin venta exige contexto del negocio del producto. Run `47033393732` 5/5 PASS (Feature 310, colas 41). Sin fusionar |
| 2026-12-03 | S-08 PR-B: revisión previa a la fusión | Riesgos hallados y corregidos (`ecd4716`): vistas de alertas, reposición, rotación, IA y paneles leían el consolidado (fuga de existencias de otras sucursales) → ocultas con `ConsolidatedStockAccess`; filtros, orden, exportación, etiquetas, cotizaciones y sustitutos con existencia local; `operationalBranchIdFor` podía crear una «Principal» implícita → falla cerrada. 4 pruebas nuevas. Run `47118406033` 5/5 PASS |
| 2026-12-03 | S-08 cerrado (PASS); deuda TD-S08-1 a 4 aceptada por el responsable | Fusión autorizada del PR #4; progreso 50,0 % (62,1 % con PREP) |
| 2026-12-03 | S-14 y guía de staging | `docs/s14-private-repository.md` y `docs/digitalocean-staging-panel.md`; nada contratado ni creado |

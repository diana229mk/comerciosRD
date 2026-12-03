# Lanzamiento a producción

Producción **no está autorizada**. Este procedimiento solo se ejecuta después de que staging apruebe [staging-validation.md](staging-validation.md) y el responsable lo autorice por escrito (O-06).

## 1. Estado inicial de la base

- La base de producción empieza **vacía**. Las migraciones crean solo el esquema; ninguna inserta datos (revisado el 2026-12-01).
- **No se ejecuta ningún seeder.** `DatabaseSeeder`, `ProductDemoSeeder`, `CustomerDemoSeeder` y `MasterUsersSeeder` son de desarrollo o demostración.
- No se importa nada de `comercios_rd` (datos simulados; decisión O-07).
- Configuración inicial indispensable, toda revisada en el env y no en la base: `ECF_ENABLED=false`, 2FA obligatorio para owner, admin y master (`security:preflight --strict` lo exige), `APP_DEBUG=false`, sesión cifrada y `Secure`, MySQL con CA y backups de la app activos.
- Único dato inicial: el administrador principal (paso 2). Las empresas las crea el master desde `/master` cuando haya un cliente real.

## 2. Administrador principal

Se hace una sola vez en el Droplet, por SSH, de forma interactiva:

```bash
cd /opt/comerciosrd
docker compose -f compose.production.yaml --env-file /etc/comerciosrd/production.env \
  --profile primary exec app php artisan make:master-admin
```

- **No uses `--password`.** El comando la pide sin eco, y así no queda en el historial del shell ni en la lista de procesos.
- La contraseña debe tener 10 o más caracteres, con mayúsculas, minúsculas, números y símbolos. Usa un correo propio que no esté compartido.
- Entra de inmediato en `https://<dominio>/master`. El sistema obliga a activar el 2FA antes de mostrar el panel. Guarda los códigos de recuperación fuera del equipo.
- Verifica que solo existe un usuario: `exec app php artisan tinker --execute="echo App\Models\User::count();"` debe devolver `1`.

## 3. e-CF

Permanece apagado (`ECF_ENABLED=false`, cubierto por `EcfDisabledTest`). Solo se activa tras implementarlo, certificarlo ante la DGII y contar con una autorización escrita aparte.

## 4. Criterios objetivos de aprobación

Producción solo se declara apta si **todos** se cumplen:

| # | Criterio | Evidencia |
|---|---|---|
| P-1 | CI de `main` 5/5 en el commit a desplegar, imágenes publicadas por `release-images` y Trivy sin CRITICAL/HIGH con parche | Enlaces a las ejecuciones |
| P-2 | Staging PASS en V-02 a V-07 con ese mismo commit, o con uno anterior cuyo diff solo toque documentación | `staging-validation.md` completo |
| P-3 | `external-check.sh <dominio>` con 0 fallos en producción | Salida guardada |
| P-4 | `security:preflight --strict` sin violaciones (lo corre `deploy-do.sh`) | Log del deploy |
| P-5 | Cuentas MySQL separadas (S-05): `SHOW GRANTS` de `comercios_app` solo con DML | Salida sin contraseñas |
| P-6 | Backups: Managed MySQL diario + PITR activo; `portability:backup` diario con menos de 26 horas (`ops-check.sh`) | Captura del panel y log |
| P-7 | Monitoring, alertas y Uptime check activos, con una alerta de prueba recibida | Correo recibido |
| P-8 | Un solo usuario (master) con 2FA, 0 empresas y `ECF_ENABLED=false` | Consultas de conteo |
| P-9 | S-08 resuelto (decisión y pruebas) y S-14 decidido | Checklist |
| P-10 | Autorización escrita del responsable (O-06) | Mensaje firmado o fechado |

## 5. Secuencia de lanzamiento

1. Crea los recursos de producción (configuración B), **separados** de staging.
2. `bootstrap-droplet.sh`, `init-do-env.sh`, cuentas MySQL y CA. Haz `git checkout <sha aprobado>`.
3. Apunta el registro A del dominio a la IP del Droplet (Let's Encrypt lo necesita). No anuncies el servicio hasta terminar el paso 5.
4. `CONFIRM_DIGITALOCEAN_DEPLOY=YES CONFIRM_PRODUCTION_MIGRATE=YES bash deploy-scripts/deploy-do.sh` (requiere autorización).
5. Sección 2 (master), P-3, P-5 a P-8.
6. Primeras 24 horas: revisa alertas, `failed_jobs` y el primer backup automático.

## 6. Rollback

Igual que en [digitalocean.md](digitalocean.md#fallo-de-despliegue-y-rollback). En el primer despliegue no hay versión anterior: si falla, se corrige hacia adelante; como la base no tiene datos comerciales, recrearla es posible sin pérdida, pero requiere autorización.

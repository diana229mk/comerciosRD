# Validación de staging (V-02 a V-07)

Staging valida **solo lo que CI no puede probar**: infraestructura real, TLS público, firewall, correo, rendimiento, respaldo y restauración en Managed MySQL, y rollback. La lógica de negocio ya está cubierta por CI en cada push a `main` (5 jobs: estático con gitleaks, frontend, Unit, Feature + Integration con MySQL desechable, imagen + Trivy). No se repite salvo que un cambio la afecte.

Reglas:
- Staging usa recursos propios (configuración A de [digitalocean-plan.md](digitalocean-plan.md)), nunca los de producción.
- La base de staging empieza vacía. Las empresas de prueba se crean por la interfaz; **no se corren seeders** ni se copian datos de `comercios_rd`.
- Cada fila se marca PASS o FAIL con fecha, commit desplegado y evidencia (captura, salida o ID de alerta). Sin evidencia no hay PASS.
- Un FAIL de seguridad, aislamiento o integridad financiera detiene la validación hasta corregirlo en CI y volver a desplegar.

## 0. Preparación (V-02)

1. Crea los recursos de la configuración A (lista en [digitalocean-plan.md](digitalocean-plan.md) y el plan de acción del informe).
2. En el Droplet, sigue [digitalocean.md](digitalocean.md) → "En el Droplet": `bootstrap-droplet.sh`, `git clone`, `init-do-env.sh`, cuentas MySQL, CA y `docker login ghcr.io` de solo lectura.
3. En `production.env`: `APP_URL=https://staging.<dominio>`, `APP_DOMAIN=staging.<dominio>`, `ECF_ENABLED=false`, SMTP de Brevo.
4. `git checkout <sha de main con imágenes publicadas>` y después:
   `CONFIRM_DIGITALOCEAN_DEPLOY=YES CONFIRM_PRODUCTION_MIGRATE=YES bash deploy-scripts/deploy-do.sh`
   (las migraciones corren solo en la base vacía de staging).
5. Crea el master de staging (ver [production-launch.md](production-launch.md#2-administrador-principal)).

## 1. Verificación automática externa (V-03, V-05, S-12)

Desde tu equipo:

```bash
bash deploy-scripts/external-check.sh staging.<dominio>
```

Comprueba DNS, redirección HTTP→HTTPS, certificado válido con más de 14 días, rechazo de TLS 1.1, `/up` 200, cabeceras de seguridad presentes **una sola vez** (cierra S-12), ausencia de versión del servidor y de `X-Powered-By`, cookies `Secure`, bloqueo de `/.env`, `/.git`, logs y `composer.lock`, y puertos 3306, 6379, 8080, 9000, 25060 y 33060 cerrados. Debe terminar con `RESULTADO: 0 fallo(s)`.

Complemento manual: `nmap -Pn --top-ports 1000 <ip>` desde una red ajena debe mostrar solo 22 (desde tu IP), 80 y 443.

## 2. Guion funcional (V-04)

Crea dos empresas (A y B) y, en A, dos sucursales (A1 y A2). Usa un navegador con perfiles separados.

| # | Área | Paso | Resultado esperado | Cubierto por CI |
|---|---|---|---|---|
| F-1 | Registro y administración de empresas | Master crea A y B desde `/master` | Slugs únicos; cada owner recibe acceso | `MasterCreateBusinessSlugTest`, `BusinessOnboardingTeamTest` |
| F-2 | Sucursales | Owner A crea A1 y A2 | Visibles solo en A | `BranchAdminScopeTest` |
| F-3 | Usuarios, roles y permisos | Owner A crea cajero en A1 y supervisor; límite de asientos | El cajero no ve administración | `SecondaryUserLoginTest`, `SecondaryUserNavTest`, `SeatLimitTest` |
| F-4 | Autenticación y 2FA | Login de owner y master | 2FA obligatorio antes del panel; códigos de recuperación; bloqueo tras intentos fallidos | Middlewares 2FA; **staging verifica el flujo real con app TOTP** |
| F-5 | Aislamiento multiempresa | Owner B intenta abrir URLs de recursos de A (copiar ID) | 403/404, nunca datos de A | `TenantIsolationTest`, `EdgeSecurityTest`, `ProductCategoryTenantTest` |
| F-6 | Aislamiento entre sucursales | Cajero A1 lista ventas y caja | Solo A1 (según la decisión de S-08) | `BranchAdminScopeTest` |
| F-7 | Productos e inventario | Producto, categoría, entrada de stock, conteo | Stock consistente | `RetailVariantStockTest`, `StockCountConcurrencyTest`, `ReorderRestockTest` |
| F-8 | Ventas y facturación interna | Venta contado con ITBIS; recibo | Totales e ITBIS correctos; e-CF no aparece | `ItbisIncludedTest`, `PosApiTest`, `EcfDisabledTest` |
| F-9 | Cajas | Abrir caja, vender, cerrar con arqueo | Diferencia 0 | `FinancialOperationsTest` |
| F-10 | Cuentas por cobrar | Venta a crédito, abono parcial, intento de sobrepago | Sobrepago rechazado; saldo correcto | `SaleCreditIntegrityTest`, `ReceivablePaymentConcurrencyTest` |
| F-11 | Devoluciones | Devolución parcial de la venta F-8 | Stock y caja revertidos | `FinancialOperationsTest` |
| F-12 | Reportes | Resumen diario y reporte por sucursal | Coinciden con F-8 a F-11 | `ScaleDailySummaryTest` |
| F-13 | Colas | Tras F-8: `docker compose … logs --since 10m worker` | Jobs procesados; `failed_jobs` vacío | `PostSaleAccountingQueueTest` |
| F-14 | Correo | Restablecer contraseña de un usuario de prueba | Llega por Brevo, con SPF y DKIM `pass` en las cabeceras | Solo staging |

## 3. Rendimiento (V-07a)

Con k6 o `hey` desde **fuera** del Droplet, 10 minutos contra `/up` y una página autenticada de lectura, subiendo hasta 50 usuarios virtuales. Criterio: p95 < 800 ms, 0 % de errores 5xx, CPU < 80 % y sin swap (gráficas de Monitoring). Es un sondeo para confirmar el supuesto de capacidad de la configuración B, no una certificación de 200 usuarios.

## 4. Respaldos y restauración (V-06)

1. `docker compose -f compose.production.yaml --env-file /etc/comerciosrd/production.env --profile primary run --rm --no-deps scheduler php artisan portability:backup` y anota la carpeta y el `MANIFEST.txt`.
2. Como `doadmin`, crea `comercios_rd_restore` y concede `ALL` **solo sobre esa base** a `comercios_migrator`.
3. Restaura con `portability:restore --from=<carpeta> --database=comercios_rd_restore` usando el env del migrador (ver [cutover-proveedor.md](cutover-proveedor.md)).
4. Compara conteos (`businesses`, `sales` con `SUM(total)`, `products`) con el `MANIFEST.txt`.
5. Revoca el `GRANT` temporal. Borrar `comercios_rd_restore` en staging requiere tu visto bueno.
6. En el panel de Managed MySQL, confirma que hay backups diarios y que la restauración a un punto en el tiempo ofrece una fecha de hoy (no hace falta ejecutarla; crearía un clúster facturable).

## 5. Fallos y rollback (V-07)

1. **Caída de un contenedor:** `docker kill` de una réplica de `app`. Compose la reinicia y `/up` vuelve en menos de 60 s.
2. **Reinicio del Droplet:** `reboot`. Todos los servicios vuelven solos (`restart: unless-stopped`) y `ops-check.sh` no alerta tras 5 minutos.
3. **Alerta real:** detén `nginx` 6 minutos. Debe llegar el correo del Uptime check y, si hay webhook, el aviso de `ops-check.sh`. Arranca `nginx` de nuevo.
4. **Rollback de código:** despliega un segundo commit de `main` (solo documentación, sin migraciones) y después corre `CONFIRM_DIGITALOCEAN_ROLLBACK=YES bash deploy-scripts/rollback-do.sh`. `deploy-state/current` vuelve al tag anterior, `/up` 200 y la venta de F-8 sigue visible.

## 6. Cierre

Staging se aprueba cuando todas las filas son PASS. Registra el resultado en `DEPLOYMENT_FINAL_CHECKLIST.md` (V-02 a V-07, S-05, S-12, O-03). Después, staging puede destruirse para no pagarlo mientras no se use.

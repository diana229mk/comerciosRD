# Guía del panel de DigitalOcean · Staging (configuración A)

Configuración A aprobada por el responsable el 2026-12-03. Costo previsto: **USD 39.15/mes** (Droplet $24 + Managed MySQL $15.15), facturado por hora. Precios de lista del 2026-12-01: confírmalos en la pantalla de resumen antes de pulsar *Create*. Esta guía no crea recursos; la ejecuta el responsable.

Datos que necesitas a mano (no los compartas por chat si son secretos): dominio y subdominio de staging, tu IP pública de administración, un correo para avisos de Let's Encrypt y la cuenta de Brevo.

## 1. Cuenta y proyecto

1. *Settings* → *Security*: activa **Two-factor authentication**.
2. *Settings* → *Billing*: método de pago y *Billing alerts* → alerta a **USD 50**.
3. *New Project*: nombre `comerciosrd-staging`, propósito *Web Application*, entorno **Staging**.

## 2. Clave SSH

En tu equipo: `ssh-keygen -t ed25519 -C comerciosrd-staging`. En *Settings* → *Security* → *SSH Keys* → *Add SSH Key*: pega **solo** el `.pub`, nombre `comerciosrd-staging`.

## 3. VPC

*Networking* → *VPC* → *Create VPC Network*:

| Campo | Valor |
|---|---|
| Datacenter region | **New York 3 (NYC3)** |
| IP range | *Generate an IP range for me* |
| Name | `comerciosrd-staging-vpc` |

## 4. Droplet

*Create* → *Droplets*:

| Campo | Valor |
|---|---|
| Region | **New York**, datacenter **NYC3** |
| VPC Network | `comerciosrd-staging-vpc` |
| Image | *OS* → **Ubuntu 24.04 (LTS) x64** |
| Size | *Shared CPU* → **Basic** → *CPU options* **Regular** → **2 vCPU / 4 GB / 80 GB SSD — $24/mo** |
| Additional storage | No |
| Backup | No (staging es reproducible) |
| Authentication | **SSH Key** → `comerciosrd-staging` (nunca *Password*) |
| Advanced options | **Add improved metrics monitoring and alerting** ✔; IPv6 opcional; sin *User data* |
| Quantity / Hostname | 1 / `comerciosrd-staging-01` |
| Tags | `comerciosrd`, `staging` |
| Project | `comerciosrd-staging` |

Anota la IP pública (no es secreta) y la IP privada de la VPC.

## 5. Managed MySQL

*Create* → *Databases*:

| Campo | Valor |
|---|---|
| Datacenter | **NYC3**, VPC `comerciosrd-staging-vpc` |
| Database engine | **MySQL**, versión **8.4** |
| Configuration | *Shared CPU* → **1 GB RAM / 1 vCPU / 10 GiB — $15.15/mo**, **1 nodo** (sin standby) |
| Name | `comerciosrd-staging-db` |
| Project / Tags | `comerciosrd-staging` / `comerciosrd`, `staging` |

Cuando esté *Online*:

1. *Settings* → *Trusted sources* → **Edit** → añade solo el Droplet `comerciosrd-staging-01`. Quita cualquier otra entrada.
2. *Overview* → *Connection details* → selector **VPC network** → anota el **host privado** (`private-…db.ondigitalocean.com`) y el puerto (25060). Descarga **CA certificate**.
3. *Users & Databases*: crea la base `comercios_rd`. Las tres cuentas (`comercios_app`, `comercios_migrator`, `comercios_backup`) se crean con `mysql-accounts.sql` desde el Droplet (ver [digitalocean.md](digitalocean.md#cuentas-mysql)); no uses `doadmin` en la app.
4. Los backups diarios y la recuperación a un punto en el tiempo vienen incluidos; no hay que activar nada.

## 6. Cloud Firewall

*Networking* → *Firewalls* → *Create Firewall*, nombre `comerciosrd-staging-fw`:

| Dirección | Tipo | Protocolo | Puerto | Origen / destino |
|---|---|---|---|---|
| Inbound | SSH | TCP | 22 | **Solo tu IP** (`x.x.x.x/32`); borra `All IPv4`/`All IPv6` |
| Inbound | HTTP | TCP | 80 | All IPv4, All IPv6 (reto ACME y redirección) |
| Inbound | HTTPS | TCP | 443 | All IPv4, All IPv6 |
| Outbound | (por defecto) | ICMP, TCP, UDP | Todos | All IPv4, All IPv6 |

*Apply to Droplets*: `comerciosrd-staging-01`. No abras 3306, 25060, 6379, 9000 ni 8080.

## 7. DNS

Donde esté el dominio (registrador o *Networking* → *Domains* si delegas en DigitalOcean): registro **A** `staging` → IP pública del Droplet, TTL 300. Comprueba con `dig +short staging.<dominio>` antes del primer despliegue (Caddy pide el certificado al arrancar).

## 8. Monitoreo y alertas

1. *Monitoring* → *Create alert policy* (Droplet `comerciosrd-staging-01`, ventana 5 min, notificación por correo): **CPU > 80 %**, **Memory > 85 %**, **Disk > 80 %**.
2. Igual para la base: *Monitoring* → *Create alert policy* → tipo **Databases** → `comerciosrd-staging-db`: CPU > 80 %, memoria > 85 %, disco > 80 %.
3. *Monitoring* → *Uptime* → *Create Uptime check*: tipo HTTPS, URL `https://staging.<dominio>/up`, regiones *US East* y otra, alerta *Down* y *SSL certificate expires* (14 días) por correo. Créalo después del primer despliegue para evitar falsas alarmas.

## 9. Brevo (SMTP)

1. *Senders, Domains & Dedicated IPs* → *Domains* → añade el dominio y publica los registros **SPF**, **DKIM** y **DMARC** que indique; espera a *Authenticated*.
2. *SMTP & API* → *SMTP* → *Generate a new SMTP key* con nombre `comerciosrd-staging`. Servidor `smtp-relay.brevo.com`, puerto **587**. La clave se escribe solo en `/etc/comerciosrd/production.env` (0600) del Droplet.

## 10. Acceso a las imágenes

Mientras S-14 siga pendiente, los paquetes GHCR son públicos y el Droplet puede descargarlos sin token. Tras S-14, sigue [s14-private-repository.md](s14-private-repository.md#5-acceso-del-servidor-a-imágenes-y-código).

## 11. Qué me entregas para continuar

Sin contraseñas ni claves: IP pública del Droplet, host privado de MySQL, subdominio de staging ya resolviendo, correo ACME y confirmación de que Brevo muestra el dominio autenticado. A partir de ahí sigue [digitalocean.md](digitalocean.md#en-el-droplet) (`bootstrap-droplet.sh`, `init-do-env.sh`, `deploy-do.sh`) y la validación de [staging-validation.md](staging-validation.md).

## Costos

| Recurso | USD/mes |
|---|---:|
| Droplet Basic 2 vCPU / 4 GB | 24.00 |
| Managed MySQL 8.4, 1 GiB, 1 nodo | 15.15 |
| VPC, Cloud Firewall, Monitoring, alertas y DNS | 0 |
| Uptime check (verifica el precio en el panel; suele tener una cuota gratuita) | 0–1 |
| Brevo gratis (300 correos/día) | 0 |
| **Total** | **39.15** (hasta 40.15 con Uptime de pago) |

Si destruyes staging después de validar, el costo es proporcional a las horas usadas (~$0.054/h).

# Plan de infraestructura DigitalOcean

Precios de lista de DigitalOcean consultados el 2026-12-01 (USD/mes, sin impuestos). Verifícalos en el panel al crear cada recurso. Nada de esto está contratado.

Base común a las tres configuraciones: región **NYC3**, **Ubuntu 24.04 LTS**, **Managed MySQL 8.4** (8.0 ya no se ofrece en clústeres nuevos), VPC privada, Cloud Firewall, Let's Encrypt automático vía Caddy, Monitoring y Uptime de DigitalOcean, SMTP Brevo e imágenes publicadas por CI en GHCR (ver [digitalocean.md](digitalocean.md#imágenes-desde-ci-sin-compilar-en-el-droplet)). VPC, Cloud Firewall, Monitoring, alertas y Let's Encrypt no tienen costo.

## A. Económica (staging)

Aprobada por el responsable el 2026-12-03. Pasos en el panel: [digitalocean-staging-panel.md](digitalocean-staging-panel.md).

| Recurso | Plan | USD/mes |
|---|---|---:|
| Droplet Basic | 2 vCPU / 4 GB / 80 GB SSD | 24.00 |
| Managed MySQL 8.4 | 1 GiB / 1 vCPU / 10 GiB, 1 nodo | 15.15 |
| Redis | Contenedor en el Droplet (`compose.production.yaml`) | 0 |
| Backups del Droplet | No (staging es desechable y reproducible) | 0 |
| Brevo | Gratis, 300 correos/día | 0 |
| DNS | Subdominio `staging.<dominio>` del dominio de producción | 0 |
| **Total** | | **39.15** |

- **Capacidad:** de 5 a 20 usuarios de prueba simultáneos. Sirve para pruebas funcionales y para una carga corta medida; no sirve para medir capacidad de producción con datos grandes.
- **Ventajas:** el más barato que sigue siendo idéntico a producción en arquitectura (misma imagen, misma MySQL gestionada con TLS, mismo firewall). Si se destruye tras validar, cuesta por hora (unos $0.054/h).
- **Limitaciones:** MySQL de 1 GiB tiene pocas conexiones y poca caché. Sin alta disponibilidad. Brevo gratis añade su logo.
- **Escalado:** no aplica; se redimensiona solo para repetir una prueba de carga.
- **Costos adicionales previsibles:** almacenamiento y transferencia de GHCR si se superan 500 MB y 1 GB/mes gratis (unos $0.25/GB de almacenamiento y $0.50/GB de transferencia; de $0 a $2 al mes). Backups semanales opcionales: +$4.80.

## B. Recomendada (lanzamiento comercial)

| Recurso | Plan | USD/mes |
|---|---|---:|
| Droplet Basic | 2 vCPU / 4 GB / 80 GB SSD | 24.00 |
| Backups diarios del Droplet | +30 % | 7.20 |
| Managed MySQL 8.4 | 2 GiB / 1 vCPU / 30 GiB, 1 nodo, backups diarios y PITR de 7 días incluidos | 30.45 |
| Redis | Contenedor en el Droplet, AOF activo | 0 |
| Brevo | Gratis al inicio; Starter (~$9) cuando haga falta volumen o quitar el logo | 0–9 |
| **Total base** | | **61.65–70.65** |
| Nodo en espera MySQL (recomendado al tener clientes que pagan) | +1 nodo 2 GiB | +30.45 → **92.10–101.10** |

- **Capacidad (supuestos):** el objetivo de diseño del nodo es `SCALE_TARGET_CONCURRENT_USERS=200`, que equivale a entre 50 y 100 comercios con 2 a 4 cajeros activos cada uno. Supone de 2 a 6 peticiones por minuto por cajero y reportes pesados en cola. **No está medido todavía**: la prueba de rendimiento de staging (V-07) lo confirma o lo corrige.
- **Ventajas:** costo bajo. La base es gestionada, con failover opcional, PITR y TLS. Se crece sin cambiar el código (`APP_REPLICAS`, `PHP_FPM_MAX_CHILDREN`, redimensionar el Droplet).
- **Limitaciones:** un solo Droplet es un punto único de falla: si cae, la recuperación es manual con el snapshot más el deploy (unos 30 minutos). Redis local: si se pierde el disco, se pierden sesiones y colas pendientes, pero no datos contables, que viven en MySQL.
- **Escalado:** (1) subir el Droplet a 4 vCPU / 8 GB ($48) y los parámetros de PHP; (2) subir MySQL a 4 GiB ($60.90) si las métricas lo piden; (3) pasar a la configuración C.
- **Costos adicionales previsibles:** dominio (unos $10–20 al año, con el registrador que elijas); Spaces para copia externa de backups de la app (+$5, posponible); GHCR ($0–2).

## C. Escalable (crecimiento del SaaS)

| Recurso | Plan | USD/mes |
|---|---|---:|
| 2 Droplets Basic | 4 vCPU / 8 GB cada uno | 96.00 |
| Backups semanales de los Droplets | +20 % | 19.20 |
| Load Balancer | 1 nodo, termina TLS | 12.00 |
| Managed MySQL 8.4 HA | 4 GiB / 2 vCPU, primario + standby | 121.80 |
| Managed Caching (Valkey) | 1 GiB, 1 nodo (HA 2 GiB+standby: $60) | 15.00 |
| Spaces | 250 GB y 1 TB de transferencia; dos buckets (fotos y documentos) | 5.00 |
| Brevo Starter | según volumen | ~9–25 |
| **Total** | | **~278–294** (con Valkey HA: ~323–339) |

- **Capacidad (supuestos):** de 500 a 1.000 usuarios simultáneos, es decir, de 200 a 400 comercios activos. Sigue la secuencia de `docs/digitalocean.md` → "Cómo crecer a un segundo servidor". Hay que medirlo con una prueba de carga antes de vender esa capacidad.
- **Ventajas:** sin punto único de falla en web, base y caché. Despliegue sin cortes posible. Discos compartidos en Spaces.
- **Limitaciones:** unas 4,5 veces el costo de B. Más piezas que operar. Exige `PORTABILITY_OBJECT_BACKUP_VERIFIED=true` y discos `s3` antes de la réplica (lo hace cumplir `deploy-do.sh`).
- **Escalado:** más Droplets réplica detrás del LB; nodos de solo lectura de MySQL solo si las métricas muestran lectura saturada; el objetivo de 10.000 usuarios exige otra ronda de diseño.
- **Costos adicionales previsibles:** transferencia por encima de lo incluido; nodos de lectura de MySQL (desde unos $60); DOCR Basic ($5) si GHCR se queda corto.

## Recomendación

- **Staging:** A, $39.15 al mes. Destrúyelo tras aprobar la validación si no se usa; se recrea con los mismos scripts.
- **Producción al lanzar:** B, $61.65 al mes. Agrega el nodo en espera de MySQL (+$30.45) al firmar los primeros clientes que pagan.
- **Ambos a la vez durante la validación:** unos $100.80 al mes, prorrateado por hora.

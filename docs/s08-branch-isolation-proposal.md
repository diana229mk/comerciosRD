# S-08 — Aislamiento entre sucursales: análisis y propuesta

Estado: **propuesta autorizada (2026-12-01); implementación dividida en dos PR** (actualizado 2026-12-03):

- **PR-A** (PR #3, **fusionado** en `main`, `9818d5f`): visibilidad, roles, creación fallo-cerrado y CxC (P1–P3, P6 parcial, P7, P8). Detalle en «Estado de la implementación».
- **PR-B** (PR #4, rama `feat/s08-branch-stock`, borrador, **sin fusionar**): existencias por sucursal, catálogo compartido y transferencias (P4, P5, resto de P6). Diseño aprobado por el responsable (2026-12-03): bloquear la venta sin existencia local. Detalle en «Estado de la implementación (PR-B)».

## Reglas de negocio (responsable, 2026-12-01)

- **Compartido dentro de la empresa:** catálogo de productos, categorías, clientes, proveedores y configuración.
- **Aislado por sucursal:** inventario y existencias, ventas, cajas y sesiones, devoluciones, movimientos financieros y operaciones comerciales.
- Owner y admin ven el consolidado según sus permisos.
- Un `branch_id` NULL **no** da acceso a todas las sucursales.
- Ninguna empresa accede a datos de otra.

## Resultado del análisis

| Regla | Cumple | Evidencia |
|---|---|---|
| Aislamiento entre empresas | **Sí** | `BusinessScope` falla cerrado si no hay empresa en contexto (`app/Scopes/BusinessScope.php:24-95`); `BelongsToBusiness` fija `business_id` y lo hace inmutable (`app/Traits/BelongsToBusiness.php:27-62`); `BranchScope` rechaza un modelo de otra empresa (`app/Scopes/BranchScope.php:80-84`); `TenantIsolationTest`, `EdgeSecurityTest`, `ProductCategoryTenantTest` en CI. No se encontró IDOR entre empresas. |
| Consolidado para owner y admin | **Sí** | `BranchAccessContext.php:31,116-118`: owner, admin, supervisor y manager sin sucursal asignada pueden alternar sucursales o ver todo; `BranchAdminScopeTest.php:78-179`. |
| Clientes, proveedores y categorías compartidos | **Sí** | No usan `ScopedByBranch`. |
| Catálogo compartido | **No (G4)** | `Product` usa `TracksBranch` + `ScopedByBranch`: un producto creado desde una sucursal queda oculto a las demás. |
| NULL no visible para todas | **No (G1)** | `BranchScope.php:48-54` añade `OR branch_id IS NULL` (salvo `StockCount`/`StockCountItem`); `TenantPolicy.php:68-91` igual. |
| Aislamiento por defecto | **No (G2)** | Un usuario no admin **sin** sucursal asignada ve toda la empresa si `strict_branch_scope` está apagado (`BranchAccessContext.php:120-122`). La feature solo se enciende al crear sucursal + admin desde el panel master (`BranchesRelationManager.php:150-153`). `TracksBranch` deja `branch_id` NULL si no hay sucursal en sesión, lo que alimenta G1. |
| Existencias por sucursal | **No (G3)** | Con `strict_branch_stock` apagado (por defecto), la venta consume lotes de cualquier sucursal; encendido, usa los de la sucursal más los lotes NULL como "fondo común" (`InventoryService.php:212-232`). |
| Hijos financieros aislados | **Parcial (G5)** | Sin `branch_id` ni scope: `Receivable`/`ReceivablePayment` (`ReceivableResource.php:408-423`, visible a admin, supervisor y accountant con `view_receivables`), `CashSessionMovement`, devoluciones, `StockTransfer`. Asientos contables (`JournalEntryResource.php:358-364`) solo para owner y admin: consolidado correcto. |

Como producción empieza vacía, **no hay registros NULL heredados**: la corrección no requiere migrar datos.

## Propuesta

| # | Cambio | Impacto comercial y financiero |
|---|---|---|
| P1 | Toda empresa nace con una sucursal "Principal", y `strict_branch_scope` y `strict_branch_stock` quedan encendidos para todas. | Mismo comportamiento para empresas de una o varias sucursales. |
| P2 | Quitar `orWhereNull` en `BranchScope` y `TenantPolicy` para los modelos operativos; los NULL solo los ven owner y admin. | Un cajero deja de ver registros sin sucursal. |
| P3 | `TracksBranch` falla cerrado: crear una venta, caja, gasto, compra, pedido, movimiento, lote o conteo sin sucursal resuelta lanza error. Owner y admin deben elegir sucursal antes de operar; jobs y CLI pasan la sucursal explícita. | Ninguna operación queda sin atribuir. |
| P4 | `Product` sin `ScopedByBranch` ni `TracksBranch`: catálogo único por empresa. La existencia por sucursal sale de `ProductBatch` e `InventoryMovement`; `products.stock` queda como total consolidado y el POS muestra la existencia de su sucursal. | Precio y producto comunes; stock separado. |
| P5 | Sin "fondo común": `product_batches.branch_id` obligatorio para lotes nuevos; la venta solo descuenta de su sucursal. | Una venta puede fallar por falta de stock local aunque otra sucursal tenga existencias; se resuelve con transferencias. |
| P6 | Scope por sucursal en los hijos: `Receivable` y `ReceivablePayment` (columna `branch_id` copiada de la venta, migración aditiva), `CashSessionMovement` y devoluciones (por el padre), `StockTransfer` (visible en origen y destino). | Cuentas por cobrar y cobros quedan en la sucursal de la venta. |
| P7 | La contabilidad sigue consolidada por empresa y solo para owner y admin (ya cumple). | Sin cambio. |
| P8 | Pruebas en CI: cajero de A1 no ve NULL ni datos de A2 (venta, caja, CxC, devolución, lote); catálogo visible en A1 y A2; stock separado; owner ve el consolidado; crear sin sucursal falla; empresa B sigue sin acceso a A. | Evita regresiones. |

Decisiones del responsable (2026-12-01), con la propuesta autorizada para implementarse en una rama con PR, sin fusionar:

1. **Rol `accountant`:** ve el consolidado de toda la empresa en **solo lectura**.
2. **Supervisor o manager:** solo owner y admin ven el consolidado. Supervisor y manager quedan limitados a su sucursal asignada; sin sucursal asignada, se les niega el acceso (falla cerrado).
3. **Venta sin stock local:** se bloquea (P5).

Esfuerzo estimado: de 2 a 3 días de desarrollo, más CI. Se hace en una rama con PR y CI 5/5; nada se fusiona sin tu autorización.

## Estado de la implementación (PR-A, PR #3)

| Cambio | Archivos | Resuelve |
|---|---|---|
| `BranchScope` sin `OR branch_id IS NULL`; solo el catálogo (`Product::branchlessRecordsAreShared()`) conserva los NULL como compartidos | `app/Scopes/BranchScope.php`, `app/Models/Product.php` | G1 |
| Aislamiento siempre activo (se ignora la feature `strict_branch_scope`); consolidado solo para owner, master, admin sin sucursal asignada y accountant (solo lectura); un rol de sucursal sin sucursal asignada se deniega | `app/Services/BranchAccessContext.php`, `BranchAccessSnapshot.php`, `AuthContextResolver.php`, `app/Livewire/BranchSwitcher.php` | G2, decisiones 1 y 2 |
| Creación fallo-cerrado: sin sucursal resuelta y con varias activas se rechaza; con una sola se atribuye a ella; el personal de una sucursal no registra operaciones en otra; el accountant no crea | `app/Traits/TracksBranch.php` | G1, G2 (P3) |
| Políticas: solo lectura para accountant; escritura sobre registros de otra sucursal o NULL → 404 | `app/Policies/TenantPolicy.php` y políticas operativas | G1, G5 |
| CxC visibles por la sucursal de su venta (`Receivable::visibleInCurrentBranch()`) en recurso, widgets y reportes; las CxC manuales quedan en el consolidado. No es global para no alterar las lecturas internas de integridad de crédito (`SaleCreditService`) | `app/Models/Receivable.php`, `ReceivableResource.php`, `Widgets/Receivables*.php`, `Pages/Reports.php`, `Pages/HardwareDashboard.php` | G5 (CxC) |
| CxP sin sucursal: solo roles consolidados | `PayableResource.php` | G5 |
| `SalesDaily` con scope de sucursal | `app/Models/SalesDaily.php` | G5 (reportes) |
| Pruebas | `tests/Feature/S08BranchIsolationTest.php` (11 casos) y fixtures de pruebas existentes con sucursal asignada | P8 |

Sin migraciones ni cambios de esquema. Sin cambios en cálculos de totales, ITBIS, crédito ni contabilidad.

## Diseño de PR-B (aprobado 2026-12-03)

Hoy la existencia es una columna global: `products.stock` y `product_variants.stock`. Solo los lotes (`product_batches.branch_id`) son por sucursal. 15 servicios leen `stock` (venta, cotización, POS, compras, conteos, alertas, reposición y analítica). El modelo actual aproxima la existencia por sucursal con «productos locales» (`products.branch_id`), lo que contradice el catálogo compartido.

| # | Cambio | Impacto |
|---|---|---|
| B1 | Tabla nueva `branch_stocks` (`business_id`, `branch_id`, `product_id`, `product_variant_id` nullable, `quantity` decimal, único por combinación). Es la existencia autoritativa por sucursal. Migración aditiva; producción arranca vacía, sin backfill. | Esquema nuevo |
| B2 | `InventoryService` es el único escritor: bloquea la fila (`lockForUpdate`) de la sucursal de la operación, valida y actualiza `branch_stocks`, `inventory_movements` y el total consolidado `products.stock`/`variants.stock` en la misma transacción. | Venta, devolución, compra, ajuste y conteo |
| B3 | Venta y cotización validan la existencia de la sucursal de la venta; si no alcanza se bloquea (decisión 3). Lotes: FEFO solo con lotes de la sucursal; `product_batches.branch_id` obligatorio para lotes nuevos; sin «fondo común» NULL. | Una venta puede fallar aunque otra sucursal tenga stock |
| B4 | Catálogo compartido: `Product` sin `ScopedByBranch` ni `TracksBranch`; `products.branch_id` queda en desuso. POS, búsqueda y alertas muestran la existencia de la sucursal activa; el consolidado muestra el total y el desglose. | Mismo producto y precio en todas las sucursales |
| B5 | Transferencias entre sucursales (`StockTransfer` con `from_branch_id`/`to_branch_id`): salida y entrada atómicas, visibles en origen y destino; sin cambio de costo. | Reabastecimiento entre sucursales |
| B6 | Conteos, alertas de mínimo, reposición y analítica (rotación, pronóstico, liquidación) por sucursal; el consolidado suma. | Corrige la agregación entre sucursales que hoy ve el supervisor |
| B7 | Pruebas en CI: venta en A1 no descuenta A2; venta sin stock local bloqueada; transferencia conserva el total; concurrencia en la misma fila; consolidado = suma. | Evita regresiones |

Riesgo: alto (lógica de inventario y venta). Mientras el PR #4 no se fusione, `main` mantiene el modelo anterior: un producto con `branch_id` es «local» de su sucursal y uno NULL es compartido con existencia común.

## Estado de la implementación (PR-B, PR #4)

| Diseño | Implementación | Estado |
|---|---|---|
| B1 | Migración `2026_12_03_100000_create_branch_stocks_and_branch_transfers.php`: `branch_stocks` (único por sucursal, producto y variante), `stock_transfers.from_branch_id`/`to_branch_id`, `stock_transfer_items.variant_id`. Aditiva, sin backfill (producción arranca vacía). | Hecho |
| B2 | `BranchStockLedger` es el único escritor de `branch_stocks`; lo invoca el evento `creating` de `InventoryMovement` (bloqueo de fila, salida sin negativos), en la misma transacción. Los movimientos son inmutables. `products.stock` sigue siendo el total consolidado. La existencia inicial de un producto (alta o importación) se registra en la sucursal operativa. | Hecho |
| B3 | Venta, POS y búsqueda validan `min(existencia de la sucursal, total)`; sin existencia local se bloquea. FEFO solo con lotes de la sucursal de la venta; sin venta, exige que el contexto del usuario sea el negocio del producto. Compras y lotes manuales registran movimientos en su sucursal. | Hecho |
| B4 | `Product` sin `ScopedByBranch` ni `TracksBranch`; columna y acción «Ajustar» con la existencia de la sucursal activa. | Hecho |
| B5 | `TransferService::transferBetweenBranches()` y acción «Transferir a sucursal»: salida y entrada atómicas, solo perfiles consolidados con escritura, misma empresa, sucursales activas; productos con lotes excluidos (se transfieren por compra/ajuste de lote). | Hecho |
| B6 | Conteos por sucursal (`branch_stocks` o lotes locales). Listado de productos (columna, orden y filtros «Stock bajo» y «Sin stock»), exportación, etiquetas, cotizaciones, sustitutos, reporte de valor de inventario y matriz de variantes usan la existencia de la sucursal activa. Las vistas que aún leen el consolidado (alertas de mínimo, reposición, rotación, analítica IA y paneles de stock) se muestran solo a perfiles consolidados en la vista consolidada o en empresas de una sucursal (`ConsolidatedStockAccess`). La existencia inicial sin sucursal resoluble falla cerrada (no crea una «Principal» implícita). | Hecho con deuda técnica (ver abajo) |
| B7 | `tests/Feature/S08BranchStockTest.php` (10 casos) y fixtures adaptadas. | Hecho: CI run `47118406033` 5/5 PASS (`ecd4716`) |

Sin cambios en precios, ITBIS, crédito ni contabilidad: ningún observador contable reacciona a `InventoryMovement`. Corrección incidental: `Business::ensureMainBranch()` dejaba el contexto de tenant enlazado; ahora usa `TenantContext::run()`.

## Deuda técnica aceptada (S-08)

Aceptada por el responsable el 2026-12-03, con la condición de que no permita accesos indebidos, decisiones operativas incorrectas ni inconsistencias financieras.

| ID | Pendiente | Mitigación vigente | Por qué no hay riesgo |
|---|---|---|---|
| TD-S08-1 | Alertas de stock mínimo por sucursal (`LowStock`, `CriticalStockWidget`, `ReorderAlerts`, alertas de ferretería) | Ocultas a perfiles atados a sucursal y a perfiles consolidados con una sucursal activa, salvo empresas de una sola sucursal | Nadie ve existencias de otra sucursal. Quien las ve está en la vista consolidada y la etiqueta indica «consolidado». |
| TD-S08-2 | Reposición sugerida por sucursal (`HardwareReplenishment`) | Mismo control | Una sugerencia sobre el consolidado no se muestra a quien compra para una sola sucursal. |
| TD-S08-3 | Rotación, inventario muerto, analítica IA y paneles de stock por sucursal | Mismo control; el panel de ferretería y el de farmacia omiten las tarjetas de stock | Informativos; no escriben movimientos ni asientos. |
| TD-S08-4 | Mínimo (`min_stock`) único por producto | Los filtros comparan la existencia local con ese mínimo | El mínimo es de catálogo; un mínimo por sucursal es mejora funcional. |

Efecto operativo: en empresas con varias sucursales, supervisores, gerentes y cajeros no ven esas páginas hasta que existan versiones por sucursal. Sin efecto contable: ventas, CxC, cajas, devoluciones y movimientos ya validan la existencia de la sucursal (`S08BranchStockTest`).


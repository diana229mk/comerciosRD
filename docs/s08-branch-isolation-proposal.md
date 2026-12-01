# S-08 — Aislamiento entre sucursales: análisis y propuesta

Estado: **propuesta autorizada (2026-12-01), en implementación**. No se ha cambiado código: la corrección modifica la atribución de ventas, la disponibilidad de stock y la visibilidad de datos financieros.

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

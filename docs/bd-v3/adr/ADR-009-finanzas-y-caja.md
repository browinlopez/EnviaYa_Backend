# ADR-009: Finanzas y caja en la V3 — cortes y giros por separado, contabilidad lista y sin usar

- **Status:** approved
- **Date:** 2026-12-02
- **Owner/approver:** dueño del producto
- **Related change/ticket:** módulo 3.8 (rama `v3/postgres`), el último antes del corte
- **Review date:** antes del corte a Devs

## Context

- VERIFIED: hoy las liquidaciones (`settlements`, `settlement_items`) marcan el pago dentro del mismo
  corte (`paid_at`). En la V3 el corte se aprueba y cada giro va aparte en `payouts`, con un tope
  acumulado (`guard_payout`, `v_settlement_payouts`).
- VERIFIED: la V3 trae contabilidad de doble partida (`ledger_accounts`, `ledger_transactions`,
  `ledger_entries`, `v_ledger_balances`) y conciliación (`reconciliations`). La guía exige que el plan
  de cuentas lo apruebe un contador. Hoy no hay nada parecido.
- VERIFIED (ADR-005 y ADR-007): la caja de cada tienda se abre sola con la primera venta de
  mostrador del día, y el turno de ayer se cierra solo sin contar la plata.
- ADR-006: el fiado no revisa la deuda de la tienda con la plataforma hasta este módulo.
- ADR-007: falta quitarle al rol de la app el permiso de borrar donde el código nunca borra.

## Decision

1. **Contabilidad lista pero sin usar.** Las tablas del ledger quedan como están. No se generan
   asientos hasta que un contador apruebe el plan de cuentas; entonces se conectan desde ventas,
   pagos y liquidaciones.
2. **Corte y giro por separado.** El panel aprueba el corte (`settlements`, con sus ventas en
   `settlement_items`) y después registra cada giro (`payouts`) con su referencia, por transferencia
   o Nequi, hasta el tope. La API del panel muestra lo pagado y lo pendiente
   (`v_settlement_payouts`).
3. **Arqueo opcional en la app del dueño.** Se agrega un botón «Cerrar caja»: muestra cuánto debería
   haber (`v_cash_session_balances`), el dueño escribe cuánto contó y se guarda la diferencia en
   `cash_register_closures`. Si no lo usa, el turno se sigue cerrando solo (ADR-005). El backend va
   en este módulo; la pantalla, en un PR de la app.
4. **El fiado vuelve a revisar la deuda de la tienda** con las liquidaciones, como hoy (cierra el
   temporal del ADR-006).
5. **Se endurecen los permisos del rol de la app.** Se le quita `DELETE` en las tablas donde el
   código nunca borra (dinero, papeles, historiales), y se prueba con su rol en `integridad.sql`.

## Consequences and risks

- La pantalla de liquidaciones del panel cambia: aprobar y registrar el giro son dos pasos.
- Los reportes financieros, del inversionista y comerciales se leen de las vistas V3.

## Validation and rollback/recovery

- Pruebas Pest sobre `vecipaya_v3_test`:
  - un corte con sus ventas, giros parciales y el tope;
  - el fiado bloqueado por deuda;
  - el arqueo con diferencia y el cierre automático;
  - los reportes del panel y del inversionista;
  - los gastos del negocio;
  - el permiso de borrar quitado, probado con el rol de la app;
  - el aislamiento entre tiendas.
- Recuperación: todo vive en la rama `v3/postgres`.

## Standard exception (if any)

Ninguna.

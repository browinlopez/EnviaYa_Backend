# ADR-008: Conjuntos y comunicación en la V3 — residencia por apartamento y datos con vencimiento

- **Status:** approved
- **Date:** 2026-12-02
- **Owner/approver:** dueño del producto
- **Related change/ticket:** módulo 3.7 (rama `v3/postgres`)
- **Review date:** al pasar el módulo de finanzas y caja (3.8)

## Context

- VERIFIED: hoy el vecino es «del conjunto» por su dirección (conjunto, torre y apartamento en
  texto) y por `buyer_complex`. En la V3 la residencia es `complex_unit_memberships`: la persona en
  un apartamento real (`complex_units`), con inicio y fin. ADR-003 ya crea la torre y el
  apartamento a partir de la dirección.
- VERIFIED: hoy la portería guarda en cada entrada una lista JSON de pedidos y un contador. En la V3
  van en `complex_entry_sales`. Los visitantes (`complex_entry_requests`, `complex_entries`) son
  datos personales (Ley 1581 de 2012).
- VERIFIED: los permisos del personal del conjunto van en `complex_role_memberships` (ADR-002). El
  perfil operativo va en `complex_staff`.
- VERIFIED: los chats pasan a `chats` y `chat_participants`, y los avisos a `notifications`, que hoy
  crecen sin límite.

## Decision

1. **La residencia se crea con la dirección.** Al guardar una dirección en un conjunto, el vecino
   queda como residente de ese apartamento. Si la borra o cambia de apartamento, la membresía se
   cierra con fecha. El administrador ve los residentes por apartamento
   (`v_complex_active_residents`).
2. **Visitantes de portería: un año y luego se anonimizan.** Una tarea programada borra el nombre,
   el documento y los datos de contacto del visitante en lo que pase de un año. Se conservan la
   hora, el apartamento y los pedidos asociados para estadísticas.
3. **Avisos leídos de más de 90 días se borran** con una tarea programada. Los no leídos y los chats
   no se tocan.
4. Las entradas de portería se unen a sus ventas con `complex_entry_sales`, sin lista JSON ni
   contador.

## Consequences and risks

- Anonimizar y borrar es irreversible. Los reclamos de más de un año sobre visitantes se responden
  sin nombre.
- ~~Un vecino con dos direcciones en conjuntos distintos tendrá dos membresías activas.~~ **Cambiado por el dueño el
  2026-12-29:** la membresía sigue solo a la dirección principal (`user_addresses.is_primary`, donde vive). Las demás son
  lugares a donde pide. Irse y volver pide otra confirmación, y las cifras cuentan solo confirmados.

### Hechos que salieron al implementarlo (aprobados por el dueño el 2026-12-02)

Son cosas que el esquema obligó a resolver o que el ADR no decía. **Ninguna está aprobada todavía**: se
revisan en el PR del módulo 3.7. Cada una dice qué se hizo y la alternativa.

**Conjuntos**

1. **La forma declarada del conjunto vuelve a la tabla** (migración 000016,
   [MR-20261202_014](../migraciones/MR-20261202_014-forma-declarada-del-conjunto.md)). VERIFIED: la V3 no tenía
   `towers_count`, `apartments_per_tower` ni `people_count`, y de ahí salen la validación de la torre al
   registrarse, las unidades y la penetración del tablero, la solicitud de cambio de forma y el formulario del
   panel. `complex_towers`/`complex_units` solo nacen con vecinos, así que no dicen cuántas hay. Alternativa:
   contar las filas de torres y apartamentos.
2. **La residencia la lleva la dirección, en el modelo** (`ResidenciaDelVecino`). Crear una dirección con
   conjunto, mudarla de apartamento, quitarle el conjunto o retirarla abre o cierra (`ended_at`) la membresía; vale
   para el registro, la app y cualquier otro camino. El rol es siempre `resident`: la app no pregunta si es
   propietario o arrendatario. Dos direcciones en el mismo apartamento son una sola membresía. `buyers.is_complex_resident`
   sigue como hoy (lo pone la dirección o el registro, no se apaga). Alternativa: pedir propietario/arrendatario.
3. **Los residentes del administrador salen de `v_complex_active_residents`**: ya no existe el vecino «sin torre»
   (toda membresía tiene su unidad) y «nuevos del mes» cuenta por `started_at`. En el resumen, `buyer_id` solo sirve
   para contar personas.
4. **Vocabulario en inglés en la V3, español en la API**: clase (`courier`, `visitor`, `service`,
   `external_delivery`) y método (`code`, `document`, `manual`) de la entrada, y estado de la autorización
   (`pending`, `approved`, `rejected`, `expired`). `LibroDeLaPorteria` devuelve el libro con las columnas y
   valores de MySQL.
5. **Los pedidos de la entrada se arman al leer** desde `complex_entry_sales` y la copia de la dirección de cada
   venta (`sale_addresses`): mismos campos (número, torre, apartamento, tienda, logo), nunca el valor. Las visitas
   siguen con `orders` nulo y `orders_count` 0. La entrada del domiciliario no lleva `complex_unit_id`: sus
   puertas son las de sus pedidos.
6. **El visitante busca o crea el apartamento** con lo que escribe el celador, como la dirección (ADR-003 §3):
   un error al teclear crea una unidad sin residentes. Alternativa: anotarlo sin unidad cuando no exista.
7. **Contestan la visita los residentes con membresía abierta**, cuenta activa y perfil de comprador (antes:
   dirección activa y rol 1). Si nadie vive en esa unidad, la unidad no se crea y responde 422 `sin_residentes`
   como hoy.
8. **La anonimización borra un poco más que el ADR** (`visitantes:anonimizar`, diario a las 4:10 de Bogotá, marca
   `operacion.ultima_anonimizacion_visitantes`): nombre, documento y teléfono, y también placa, quién autorizó y
   notas, que también identifican a alguien. Se conservan clase, método, empresa, horas, unidad, domiciliario y
   pedidos. La solicitud de autorización exige nombre: queda «Anonimizado». El runtime ya tenía `UPDATE`: no hizo
   falta migración de permisos. Alternativa: solo nombre, documento y teléfono.
9. **El historial del celador ya no dice «lo activaron/desactivaron»**: lo leía de la auditoría y en la V3 el
   runtime solo puede escribirla (`INSERT` y `SELECT (id)` sobre `audit.audits`). Alternativa: una vista de
   lectura sobre la auditoría de `complex_staff` con su permiso.
10. **Rol y ficha van juntos** al crear un celador, nombrar al administrador (el anterior queda de celador) y en
    `conjunto:dueno`: `complex_role_memberships` por `RolesDelUsuario` y `complex_staff` por `VinculosDelRol`.
11. **Borrar un conjunto** sigue exigiendo que no tenga residentes, personal ni entradas; ahora se lleva sus
    torres, apartamentos, membresías cerradas y solicitudes de visita, y suelta las direcciones retiradas que lo
    apuntaban (las FK son `RESTRICT`). Alternativa: no dejar borrar si tiene apartamentos.
12. **El filtro por conjunto de los reportes** cuenta los pedidos de compradores con una residencia abierta **o
    cerrada** en el conjunto, como `buyer_complex`, que no se cerraba al mudarse. Alternativa: solo residencias
    abiertas, o por la dirección de entrega del pedido.
13. **El código de portería (`AccesoAlConjunto`) ya sale** (`PendienteEnV3::CONJUNTOS` listo): pasa el
    domiciliario con pedidos en camino a una dirección guardada del conjunto; el contenido sale de `sale_items`.
14. **La hora de la entrada la escribe la app al segundo**: con microsegundos, una salida en el mismo segundo
    violaba `ck_complex_entries_exit_interval`.
15. **Fotos del conjunto en `MediaService`** con `residential_complexes.id`; `SqlPortable` aprende PostgreSQL
    (hora, mes y minutos) para el tablero de la portería.

**Comunicación**

16. **Vocabulario en inglés en la V3, español en la API** (CHECK del esquema): motivo de la denuncia del chat,
    tipo/canal/prioridad de la PQRS y tipo de la solicitud de la web. Alternativa: ampliar los CHECK con los
    valores en español (migración).
17. **Poda de avisos con índice parcial** (migración 000017,
    [MR-20261202_015](../migraciones/MR-20261202_015-indice-de-avisos-leidos.md)): `avisos:podar` diario a las 4:15
    de Bogotá, con marca `operacion.ultima_poda_avisos` en `platform_settings`; borra `is_read` verdadero con
    `notified_at` de más de 90 días. Un aviso leído sin `notified_at` no se borra (no se sabe su edad). El runtime
    ya tenía `DELETE` sobre `notifications`: no hizo falta migración de permisos. Alternativa: sin índice
    (recorre la tabla cada noche).
18. **«Sin leer» incluye `is_read` nulo** (la columna admite nulos en la V3); «marcar todo leído» los cuenta.
19. **El fallo de la app se perdía en silencio en la V3** (columnas `pantalla/mensaje/traza` no existen; el
    controlador traga el error): ahora escribe `screen/message/stack_trace`.
20. **PQRS desde la app: «es de su tienda»** se mira con la membresía `owner` activa
    (`NegocioDelUsuario::administra`), ya no con `owner_busines`.
21. **Panel de chats**: el chat sin mensajes va al final (`NULLS LAST`, como en MySQL).
22. **`reasons`** no la lee ningún código: queda vacía; los motivos de novedades siguen en logística.

- Decidido por el dueño (2026-12-02): la residencia sigue guardándose con la dirección, pero solo
  autoriza visitas cuando el administrador del conjunto la confirma. Va en un cambio aparte
  (backend en Devs y V3, más el panel del administrador).
  - **Hecho** (migración 000020,
    [MR-20261203_018](../migraciones/MR-20261203_018-residencia-confirmada-por-el-administrador.md)):
    `complex_unit_memberships.confirmation_status` (`pending | confirmed | rejected`, `reviewed_by`,
    `reviewed_at`). La membresía nueva nace `pending`; las que ya existían quedan `confirmed`. Volver al
    mismo apartamento ya confirmado no pide otra confirmación. El hecho 7 cambia: contestan la visita (y
    les llega la pregunta) solo los residentes con membresía abierta **y confirmada**.
  - El administrador (`conjunto:dueno`, conjunto de la sesión) usa `GET /v1/conjunto/residentes/por-confirmar`
    y `POST /v1/conjunto/residentes/{address_id}/confirmar|rechazar`; rechazar sirve también para quitar a
    un confirmado. El vecino recibe el aviso `residencia_confirmada` o `residencia_rechazada`, y
    `GET /v1/porteria/visitas` le dice `residencia` (`confirmada | pendiente | rechazada`).
  - `v3:migrar-datos` lleva `user_address.residency_state` de MySQL; sin la columna, todos `confirmed`.

## Validation and rollback/recovery

- Pruebas Pest sobre `vecipaya_v3_test`:
  - la residencia se abre y se cierra con la dirección;
  - la residencia nueva espera la confirmación del administrador para autorizar visitas;
  - el panel del administrador ve los residentes;
  - el celador registra entradas y autoriza visitas;
  - un pedido que entra por portería queda unido a su entrada;
  - el turno del celador;
  - la anonimización a un año y el borrado de avisos;
  - el chat, sus participantes y los reportes;
  - las PQRS;
  - el aislamiento entre conjuntos.
- Recuperación: todo vive en la rama `v3/postgres`.

## Standard exception (if any)

Ninguna.

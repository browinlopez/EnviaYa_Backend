# Pruebas retiradas en la V3

## Por qué se retiran

- `phpunit.xml` y `tests/Feature/**` prueban el esquema v2 (MySQL) con `RefreshDatabase` sobre SQLite en memoria o MySQL.
- En la V3 ese esquema no existe: la base es PostgreSQL con el esquema V3 ya migrado.
- La suite que queda es `tests/V3/**`, que corre `phpunit.v3.xml` sobre PostgreSQL en la CI (`.github/workflows/pruebas-pgsql.yml`).
- `tests/Unit` no se retira: pasa a correr con `phpunit.v3.xml`.
- Este mapa dice, por cada archivo retirado, qué prueba V3 cubre su intención.

## Cómo leerlo

- **cubierta**: una prueba V3 comprueba el mismo comportamiento.
- **parcial**: la V3 cubre algunos casos; la nota dice cuáles faltan.
- **sin cobertura**: ninguna prueba V3 lo comprueba; la nota da la razón.
- **pendiente**: falta de verdad y conviene portarla (va en la lista del final).
- «Portada a …»: el archivo se movió con `git mv` a `tests/V3/` y corre con `phpunit.v3.xml`.
- «Portable»: la prueba no depende del esquema (configuración, servicios puros, escaneo de código). Se puede mover casi tal cual.
- «Barrido»: `Finanzas/BarridoDeLecturasTest` solo comprueba que ningún GET responde 500. No cuenta como cobertura.
- Las rutas de la tabla son de `tests/V3/` (sin el prefijo).

## Raíz (`tests/Feature/*.php`)

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| ExampleTest.php | 2 | Despliegue/LaRaizDelApiTest | cubierta | La raíz `/` redirige (302) al sitio de `services.sitio.url`. |
| ProductSchemaTest.php | 9 | Catalogo/CatalogoDeLaTiendaTest, Catalogo/PanelDeProductosTest, Catalogo/EsquemaDelProductoTest | cubierta | Farmacia sin principio activo ni dosis obligatorios, INVIMA, fórmula y dosis a `pharmacy_products`, contenido y empaque a `products`, campo de otro tipo rechazado sin crear nada, categoría de otro tipo rechazada, abarrotes sin fila vacía, el esquema con `common` aparte. |
| ProfileTest.php | 7 | Finanzas/BorrarCuentaTest, Identidad/PerfilWebTest | cubierta | `/profile` se pinta, el invitado va a `/login`, editar nombre y correo, conservar la verificación si el correo no cambia, no tomar el correo de otro. **Era un fallo**: `ProfileUpdateRequest` ignoraba por `user_id`, que en la V3 no es columna, y todo `PATCH /profile` daba 500. Borrar la cuenta: BorrarCuentaTest. «Ya no aplica»: limpiar la fila `buyer` (la V3 anonimiza). |

## Afiliacion

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| BuscarCompradorPorTelefonoTest.php | 5 | Negocios/AfiliacionesTest | parcial | Busca por teléfono escrito con espacios. Falta: teléfono sucio en la base, números parecidos, excluir a un tendero o a quien no es comprador. |
| ElOtroBuscadorDeClientesTest.php | 3 | Negocios/AfiliacionesTest | parcial | Busca por `negocio/clientes/buscar`. Falta: teléfono guardado con espacios. |

## Ajustes

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| AjustesTest.php | 10 | Finanzas/PanelOperacionTest, Configuracion/AjustesDelPanelTest | cubierta | Valores por defecto y con su tipo, reparto imposible y tope en cero rechazados, clave inventada, sin cambios no guarda, quién cambió (`updated_by` y auditoría), restablecer, consulta 403, área sin acceso 403, el catálogo. |
| MantenimientoTest.php | 9 | Despliegue/MantenimientoPersistenteTest, Identidad/ConfiguracionDeLaAppTest, Configuracion/MantenimientoDeLaAppTest | cubierta | Apagado normal, encendido 503 con el mensaje del panel, el panel sigue vivo y lo apaga, el aviso de Bold pasa, `app/config` y el login responden, por plataforma, versión mínima inválida 422, el equipo exento fuera de `/admin`. «Ya no aplica»: `base = mysql`. |

## Alertas

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| ResumenDiarioTest.php | 8 | Comunicacion/ResumenDiarioPorAreaTest | cubierta | Sin pendientes no hay correo, cada asunto a su área (no a la que solo mira), gerencia recibe lo urgente ajeno, lo urgente primero, el correo sale, área sin gente avisa, `--seco`. **Era un fallo**: `resumen:diario` filtraba por `rol` y `state`, que no son columnas de la V3, y se caía en cuanto había algo que contar. |

## App

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| ErroresDeLaAppTest.php | 6 | Comunicacion/SoporteTest | parcial | Cubre que el fallo llega al panel. Falta: sin sesión, informe mal formado, recorte de traza y mensaje. |
| FallosEnElPanelTest.php | 6 | Comunicacion/SoporteTest | parcial | Cubre el resumen y la búsqueda. Falta: agrupar por persona y versión, y negar sin el módulo. |

## Areas

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| CategoriasPorAmbitoTest.php | 7 | Catalogo/PanelDeProductosTest | parcial | Cubre crear y ligar por `scope`. Falta: rechazar un scope inventado y que consulta no cree ni borre. |
| ClavesDeSemillaTest.php | 9 | Identidad/PerfilYCuentasDePruebaTest, Finanzas/SemillaV3Test | parcial | Cubre la clave del entorno y que sin ella no siembra. Las semillas MySQL se niegan en la V3. Falta: en producción no siembra; el admin sembrado entra al panel. |
| DireccionDeEntregaTest.php | 4 | Negocios/DireccionesTest, Ventas/PedidosConDireccionEnConjuntoTest | parcial | Cubre guardar con nombre y listarla. Falta: dirección sin calle; el domiciliario recibe las dos juntas. |
| MunicipioDeLaDireccionTest.php | 7 | Negocios/DireccionesTest | parcial | Cubre guardar con «Bogotá». Falta: tildes, desempate por departamento, municipio desconocido. |
| NivelAccesoTest.php | 11 | Identidad/PanelYPuertasTest, Areas/PermisosPorAreaTest | cubierta | Gestor modifica y consulta mira ya estaban. `PermisosPorAreaTest`: consulta en Marketing no crea cupones, consulta en SST no registra documentos ni incidentes, el auxiliar de Tecnología no reparte permisos, Tecnología cambia el nivel de otro, nadie se pone a sí mismo en consulta, `me/permissions` llega recortado. |
| PaginacionServidorTest.php | 6 | Finanzas/PanelOperacionTest, Areas/ListaBlancaDelOrdenTest | cubierta | `page` y `meta.total` ya estaban. `ListaBlancaDelOrdenTest`: techo de 200 en `per_page` y la lista blanca de `sort` (`(SELECT 1)`, `DROP TABLE`, `; delete`) en siete listados, mirando que no llegue al SQL. La búsqueda antes de contar la cubre PanelOperacionTest. |
| PanelViejoRetiradoTest.php | 4 | Areas/GuardiasDelPanelTest | cubierta | Las rutas web viejas dan 404 a un comprador con sesión (leer y escribir), el Excel nuevo pide permiso y `/dashboard` redirige al panel. |
| PermisosPorAreaTest.php | 16 | Identidad/PanelYPuertasTest, Areas/PermisosPorAreaTest | cubierta | La matriz por área (Marketing, Contabilidad, SST, Calidad, Comercial, Gerencia), solo Tecnología gestiona áreas, el área de sistema no se toca ni se borra, no se borra un área con personas, no se le quita el gestor a la propia área, gestionar implica ver, `me/permissions`. |
| RutasSinDestinoTest.php | 2 | Areas/RutasSinDestinoTest | cubierta | Portada a `tests/V3/Areas/RutasSinDestinoTest.php`. Toda ruta resuelve a un método y todo middleware existe. |

## Auth

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| AuthenticationTest.php | 4 | Auth/AuthenticationTest | cubierta | Portada a `tests/V3/Auth/AuthenticationTest.php`. Login web de Breeze. |
| AutorizacionDeDatosTest.php | 6 | Identidad/AutorizacionDeDatosTest | cubierta | Sin la casilla (app vieja: «actualízala»), en false (mensaje en español), constancia con hora del servidor, versión e IP. |
| CorreoDeVerificacionTest.php | 6 | Auth/CorreoDeVerificacionTest, Identidad/RegistroYVerificacionTest | cubierta | Portada a `tests/V3/Auth/CorreoDeVerificacionTest.php`. Marca, logo, emojis y enlace en texto. |
| EmailVerificationTest.php | 3 | Auth/VerificacionFirmadaDeBreezeTest | cubierta | Las rutas de Breeze de `routes/auth.php`: `laravel-verify-email`, el enlace firmado dispara `Verified` y redirige, hash malo 403. |
| LimiteDeAccesoTest.php | 1 | Auth/LimiteDeAccesoTest | cubierta | Portada a `tests/V3/Auth/LimiteDeAccesoTest.php`. El login limita a 10 por minuto. |
| PasswordConfirmationTest.php | 3 | Auth/PasswordConfirmationTest | cubierta | Portada a `tests/V3/Auth/PasswordConfirmationTest.php`. `confirm-password` de Breeze. |
| PasswordResetTest.php | 4 | Auth/PasswordResetTest | cubierta | Portada a `tests/V3/Auth/PasswordResetTest.php`. Restablecer la clave por correo. |
| PasswordUpdateTest.php | 2 | Auth/PasswordUpdateTest | cubierta | Portada a `tests/V3/Auth/PasswordUpdateTest.php`. `PUT /password` exige la clave actual. |
| ReenviarVerificacionWebTest.php | 7 | Identidad/RegistroYVerificacionTest | parcial | Cubre el enlace vencido renovado y que reenviar no rompe el primero (por API). Falta: la página web `/verify-email/reenviar`, que no revele quién tiene cuenta y que avise si el correo no sale. |
| RegistrationTest.php | 2 | Identidad/RegistroYVerificacionTest | parcial | Cubre que el registro de la app da el rol 1. Falta: que el `/register` web de Breeze no exista. |
| RegistroResistenteTest.php | 8 | Identidad/RegistroYVerificacionTest | parcial | Cubre el correo repetido y el reenvío. Falta: el fallo del correo no tumba el registro, un correo inexistente no delata y pulsar el enlace dos veces. |
| VerificarDesdeElPanelTest.php | 10 | Identidad/VerificarCorreoDesdeElPanelTest | cubierta | Marca manual con autor, el enlace propio no deja autor, lista y resumen, ya verificado 422, consulta 403, 404, 401, el login pasa de 403 a 200, auditoría por `admin/audits`. |

## Chat

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| ElClienteContestaLaPreordenTest.php | 3 | Ventas/PreordenDelChatTest | parcial | Cubre confirmar y pagar. Falta: el cliente no cambia precios y alguien ajeno no la toca. |
| LaConversacionEsDeUnLocalTest.php | 9 | Comunicacion/ChatTest, Comunicacion/ElChatEsDeQuienParticipaTest | parcial | Cubre un chat con dos participantes y que nadie ajeno lo lee. Falta: un chat por local, dueño con dos locales, chat de soporte o de domiciliario sin local. |
| MensajesSinLeerTest.php | 2 | Comunicacion/ChatTest | parcial | Cubre la lista con no leídos. Falta: que se borren al abrir y al responder. |
| PreordenDelClienteTest.php | 15 | Ventas/PreordenDelChatTest, Pagos/BoldDespuesDelCommitTest | parcial | Cubre armar, ajustar, pagar al precio pactado y el 409. Falta: no subir cantidades, no pagar dos veces, preorden ajena, preorden vieja sin fila, historial de quién la ajustó. |
| PreordenesDelPanelTest.php | 3 | Comunicacion/ResumenDePreordenesDelPanelTest | cubierta | Cifras, lo pagado, ajustes, por negocio y recientes, `preorders_count` en chats, periodo inválido 422, comprador 403. |

## Cobertura

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| CatalogoPublicoTest.php | 2 | Negocios/ListadosYFichaTest, Seguridad/LoAjenoNoSeVeTest | cubierta | `top-businesses-free` no trae documento, nacimiento, contacto secundario, notas ni correo del propietario. |
| CoberturaTest.php | 8 | Negocios/ListadosYFichaTest | parcial | Cubre el mapa con el tipo de negocio. Falta: ocultos, sin coordenadas, (0,0), conjuntos inactivos, sin campos de más. |
| ConjuntoDeLaDireccionTest.php | 7 | Negocios/DireccionesTest, Conjuntos/ResidenciaTest, Ventas/PedidosConDireccionEnConjuntoTest, Seguridad/CadaQuienLoSuyoTest | parcial | Una dirección a nombre de otro (403) y la torre que el conjunto no tiene (422). Falta: «mi ubicación» hereda el conjunto. |
| ConjuntosTest.php | 10 | Conjuntos/ResidenciaTest, Negocios/DireccionesTest | parcial | Cubre el panel que crea conjuntos y el registro con torre. La bandera del comprador se reemplaza por la membresía (ADR-008 §1). Falta: `complexes-free` con torres y rechazar cero torres. |
| ListadoLigeroTest.php | 12 | Catalogo/CatalogoDeLaTiendaTest, Negocios/ListadosYFichaTest, Negocios/LaAfiliacionEsDeLaSesionTest | parcial | Cubre `light`, los precios de afiliado y los favoritos. Falta: favoritos con `light`, peso del listado ligero. |

## Configuracion

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| LoQueNoAvisaCuandoEstaMalTest.php | 14 | Configuracion/LoQueNoAvisaCuandoEstaMalTest | cubierta | Portada a `tests/V3/Configuracion/LoQueNoAvisaCuandoEstaMalTest.php`. El comprobante sale de una entrega V3 en vez de un insert a mano en `invoices`. |

## Conjunto

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| AdministradorDelConjuntoTest.php | 16 | Conjuntos/ResidenciaTest, Conjuntos/AislamientoYAnonimizacionTest, Conjuntos/ResponsableDelConjuntoTest | cubierta | Conjunto sin administrador, nombrarlo (cuenta verificada, clave generada una vez), ve solo su conjunto, el anterior pasa a celador, repetir no duplica, comprador 422, consulta 403, 404, rol de conjunto sin conjunto 422, personal separado, el que ya administra otro 422, celador de otro conjunto promovido. |
| AutorizacionDelResidenteTest.php | 11 | Conjuntos/PorteriaTest, Conjuntos/ResidenciaConfirmadaTest | parcial | Cubre preguntar, contestar y ver la respuesta. Falta: vencimiento, push con etiqueta, «nadie tiene la app», quien no vive ahí no contesta, «tu pedido ya entró». |
| BorrarConjuntoTest.php | 5 | Conjuntos/BorrarConjuntoTest | cubierta | Sin nada detrás se borra, 404 si no existe, no se borra con personal, con entradas ni con residentes. |
| CifrasDeHoyTest.php | 1 | Conjuntos/PorteriaTest | parcial | Lee `conjunto/resumen`, pero no comprueba las cifras de hoy. |
| ClaveProvisionalTest.php | 7 | Identidad/InicioDeSesionTest, Conjuntos/SeguridadDelPersonalTest | cubierta | El celador nuevo sale con la clave provisional aunque el alta diga lo contrario, la portería responde 403 `must_change_password` (perfil y `conjunto/me` siguen abiertos), cambiarla abre, restablecerla la vuelve provisional y cierra sesiones, no bloquea al administrador. |
| LibroDeLaPorteriaTest.php | 6 | Conjuntos/PorteriaTest, Conjuntos/LibroSinDatosDeMasTest | cubierta | El celador ve cédula y teléfono enmascarados (también en «adentro»), el administrador completos, buscar por nombre, `%` y `_` no lo devuelven todo, la salida queda en la auditoría. |
| LibroPaginadoTest.php | 5 | Conjuntos/PorteriaTest | parcial | Cubre el filtro `kind`. Falta: 50 por página, techo de 100, cifras del día entero, `dentro`. |
| PorteriaSinValoresTest.php | 3 | Conjuntos/LibroSinDatosDeMasTest | cubierta | Verificar no trae el total ni precios (los renglones van sin precio) y el libro no trae el total ni al celador ni al administrador. |
| PorteriaTest.php | 34 | Conjuntos/PorteriaTest, Conjuntos/AislamientoYAnonimizacionTest, Conjuntos/CodigosYTopesDeLaPorteriaTest, Conjuntos/SeguridadDelPersonalTest | parcial | Entrada con código, aislamiento y reporte ya estaban. `CodigosYTopesDeLaPorteriaTest`: código vencido, el nuevo invalida el anterior, de un solo uso (el rechazado no se gasta), sin pedidos no hay ficha, domiciliario o cuenta desactivados, tope por minuto y por conjunto. Falta (no estaba en los pendientes): la cédula que sirve varias veces, la serie y las fechas de los reportes. |
| ReporteExcelDelConjuntoTest.php | 3 | Conjuntos/ExcelDelConjuntoSinFormulasTest | parcial | Ninguna celda del libro es fórmula y lo escrito por vecinos o domiciliarios queda como texto. Falta: las hojas y que las cifras sean las del JSON. |
| ReportePorCeladorTest.php | 2 | Conjuntos/PorteriaTest | parcial | Lee `conjunto/reportes`. Falta: el libro por celador y por día. |
| ResumenConCalendarioTest.php | 3 | Conjuntos/PorteriaTest | parcial | Falta: el rango `desde`/`hasta` y el 422 de más de 92 días o al revés. |
| SeguridadDelConjuntoTest.php | 8 | Conjuntos/AislamientoYAnonimizacionTest, Conjuntos/SeguridadDelPersonalTest, Conjuntos/ExcelDelConjuntoSinFormulasTest, Conjuntos/LibroSinDatosDeMasTest | cubierta | Conjunto desactivado saca a su personal, cuenta deshabilitada no sigue con su token, desactivar un celador le quita el acceso y cierra sus sesiones, auditoría de la salida, Excel sin fórmulas, 422 por fechas basura. |
| SinTurnoNoPasaNadieTest.php | 4 | Conjuntos/PorteriaTest | parcial | Cubre que sin turno no anota y que al iniciar ya puede. Falta: verificar sin turno y que el administrador no necesita turno. |
| SolicitudDeCambioDeFormaTest.php | 4 | Conjuntos/PerfilDelConjuntoTest | parcial | Cubre la PQRS en revisión. Falta: no mandar otra encima, pedir lo mismo da 422, el celador no la pide. |
| TurnosEHistorialTest.php | 12 | Conjuntos/PorteriaTest, Conjuntos/AislamientoYAnonimizacionTest | parcial | Cubre turnos y el historial ajeno. Falta: paginar el historial, horas de alerta, filtrar por fechas, cerrar el turno al desactivar. |
| VentanaDelMesPasadoTest.php | 3 | Conjuntos/VentanaDeLosDomiciliosTest | cubierta | `mes_pasado` cerrada en resumen y detalle, ventanas abiertas sin fin, rango de calendario, ventana desconocida cae a 30, rango al revés 422. |
| VisitantesTest.php | 12 | Conjuntos/PorteriaTest, Conjuntos/PerfilDelConjuntoTest, Conjuntos/AislamientoYAnonimizacionTest | parcial | Cubre anotar, la salida, la ficha y otro conjunto. Falta: sin nombre, autorizar si el conjunto lo exige, el resumen separado, el detalle sin correo ni teléfono. |
| ResidenciaConfirmadaTest.php (solo en Devs) | 14 | Conjuntos/ResidenciaConfirmadaTest, Negocios/DireccionesTest | parcial | Portada casi entera. Falta: el vecino no se confirma a sí mismo y el aviso lleva a esa dirección (enlace). |

## Credito

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| CreditoDeTiendaTest.php | 23 | Pagos/FiadoTest, Pagos/CupoDelFiadoTest, Finanzas/LiquidacionesYGirosTest | parcial | Cupo, rechazo al pasarse, abono (y abono por encima de la deuda, 422), cancelar, aislamiento, el rojo que se arrastra y la tienda que deja de fiar. `CupoDelFiadoTest`: sin afiliación no hay cupo ni compra a crédito, la suma de cupos no pasa el tope, sin tope no se fía, lo fiado y entregado no le deja deuda al domiciliario. Falta (no estaba entre los pendientes): el comprobante del abono y el corte pagado que sigue vivo. «Ya no aplica»: los literales de estados de v2. |

## Datos

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| DemostracionQaTableroTest.php | 2 | Finanzas/SemillaV3Test | sin cobertura | La semilla de demostración extiende `SemillaDeMysql`, que se niega en la V3. Solo v2. |
| DemostracionQaTest.php | 5 | Finanzas/SemillaV3Test | sin cobertura | Igual: solo v2. Si se quiere demostración en la V3, hay que escribirla de nuevo. |
| PurgaDeDemostracionTest.php | 2 | Finanzas/SemillaV3Test | sin cobertura | Igual: solo v2. |
| SemillasDeDemostracionEnProduccionTest.php | 1 | Finanzas/SemillaV3Test | sin cobertura | En la V3 esas semillas no corren en ningún entorno. |

## Domiciliarios

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| BuscarAntesDeDarDeAltaTest.php | 11 | Negocios/PanelDelDuenoYDomiciliariosTest, Logistica/FlotaDeLaTiendaTest | parcial | Cubre vincular, desvincular sin pedidos y que otra tienda no desvincula. Falta: normalizar el teléfono, `ya_es_tuyo`, 404 en vez de 403, volver a vincular. |
| ContratoDesdeLaAppTest.php | 16 | Logistica/DespachoBloqueadoTest, Logistica/AcuerdoDelDomiciliarioTest | cubierta | Leer antes de firmar, firmar con fecha y ciudad, no se refirma (409), sin aceptar, firma que no es imagen, sin documento (y escribirlo en el mismo paso), quien no es domiciliario 403, nadie firma el de otro, descargar firmado. El texto declara los 90 días de la ubicación y la suspensión con causa y plazo. |
| EntreDespacharYEntregarTest.php | 20 | Logistica/CicloDeEntregaTest, Logistica/DevolverALaTiendaTest, Ventas/CicloDelPedidoTest, Logistica/EntreDespacharYEntregarTest | cubierta | «Para tomar» a los domiciliarios de la tienda, el PIN fuera del JSON (comprador y tienda lo ven, el domiciliario 404), PIN malo con intentos y bloqueo 423, vuelto calculado en el servidor, «Llegué» una vez, soltar avisa, motivos del servidor, novedad, devolución a la tienda, pedido migrado sin PIN. |
| LaFotoDeQueSeEntregoTest.php | 8 | Logistica/CicloDeEntregaTest, Seguridad/LoAjenoNoSeVeTest | cubierta | Subir la foto ya estaba. `LoAjenoNoSeVeTest`: en la entrega de otro 404 (subir y ver), el comprador no sube, no imagen y más de 4 MB dan 422. |

## Facturas

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| ComprobanteDelPedidoTest.php | 8 | Finanzas/FacturacionTest | parcial | Cubre comprador y tienda, el ajeno, lo no entregado y el PDF firmado. Falta: sin firma no abre y la firma caduca. |
| ComprobantesTest.php | 22 | Finanzas/FacturacionTest, Finanzas/ComprobantesTest | cubierta | Emitir al entregar, anular sin borrar, lote, pendientes y comando. `ComprobantesTest` (V3): consecutivo sin huecos con el año, el desglose cuadra con descuento, motivo obligatorio (también en lote) y techo de 50, consulta no anula ni emite, área sin el módulo no los ve, sin la marca de la plataforma, consultar no emite. |

## Inversionista

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| CifrasDelResumenTest.php | 7 | Finanzas/InversionistaTest | parcial | Cubre el resumen. Falta: filtros por tipo y ciudad, «Sin ciudad», serie mensual, sin datos personales. |
| ModulosDelInversionistaTest.php | 18 | Finanzas/InversionistaTest | parcial | Cubre negocios, expansión, operación, ingresos y el Excel. Falta: percentil 90, mapa de calor, interruptor de la plata, PDF, ningún dato personal. |
| PuertaDelInversionistaTest.php | 10 | Finanzas/InversionistaTest, Identidad/PanelYPuertasTest | parcial | Cubre que solo entra el rol 7. Falta: cuenta deshabilitada, 422 por filtros, ventana de más de 366 días. |

## Marketing

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| AdsPublicTest.php | 21 | Finanzas/MercadeoTest, Finanzas/PromocionesYCuponesTest | parcial | Cubre banners vigentes por sitio, conteos sin inflar, tope por dispositivo, destacados, validar igual y el tope por minuto. Falta: segmentar por municipio, prioridad, cupón porcentual con tope, el fijo nunca negativo, vencido, mínimo. |
| CuponEnCotizacionTest.php (también en Devs) | 5 | Finanzas/PromocionesYCuponesTest | cubierta | Los cinco casos están portados (cotizar igual, motivos propios, descuento, freno y carrito sin freno). |
| MarketingAdminTest.php | 15 | Finanzas/MercadeoTest, Finanzas/PromocionesYCuponesTest | parcial | Cubre armar anunciante, campaña y banner, destacar y la campaña push una vez. «No borrar si está citado» pasa a «retirar» (ADR-009 §34). Falta: 401 y 403, campaña con fechas al revés, métricas, código en mayúsculas y único, vista previa del segmento. |
| OrderCouponTest.php | 9 | Finanzas/PromocionesYCuponesTest, Seguridad/ElClienteNoPoneElPrecioTest, Ventas/DineroDelPedidoTest | cubierta | Tope por persona, mínimo y otra tienda. El descuento no se toma del cliente: `ElClienteNoPoneElPrecioTest`. El total cuadra: `DineroDelPedidoTest`. El inexistente y el vencido responden igual: `PromocionesYCuponesTest`. Código vacío: lo rechaza la validación. |
| PromocionUsosTest.php | 10 | Finanzas/PromocionesYCuponesTest, Finanzas/PromocionAlPedirTest | cubierta | Gastar un uso, agotada, el último uso con la cotización vieja (422, lo cierra `guard_sale_discount` con la fila bloqueada) y cancelar lo devuelve. `PromocionAlPedirTest`: el reintento con la misma clave no gasta dos, cancelar dos veces devuelve uno, programada para mañana no rebaja. |

## Media

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| EntidadesConArchivosTest.php | 10 | Media/ArchivosPorAreaTest | cubierta | Área ajena no ve, consulta no sube ni borra ni cambia el principal, el gestor pasa la puerta, cada entidad a su módulo, tipo sin archivos frente a registro inexistente, toda raíz declara módulo. «Ya no aplica»: resolver el nombre de carpeta de cada entidad (detalle de v2). |
| ExtensionDelArchivoTest.php | 3 | Media/ExtensionDelArchivoTest | cubierta | Portada a `tests/V3/Media/ExtensionDelArchivoTest.php`. Un PNG llamado `.php` se guarda como `.png` (escribe `media_files` en la V3). |

## Negocio

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| AgruparVariantesTest.php | 18 | Negocio/AgruparVariantesTest | cubierta | Portada a `tests/V3/Negocio/AgruparVariantesTest.php`. Servicio puro, sin cambios. |
| AlcancePorNegocioTest.php | 14 | Negocios/PanelDelDuenoYDomiciliariosTest, Catalogo/ProductosDelDuenoTest, Ventas/ListadosDePedidosTest | parcial | Cubre `X-Negocio`, que no se usa el negocio de otro y el aislamiento. Falta: un `business_id` en el cuerpo no cambia el alcance, cuenta sin negocios, resumen de nuevos, nombre compartido, auditoría. |
| AliasDeProductoTest.php | 9 | Negocio/AliasDeProductoTest | cubierta | Normalizar el nombre, buscar por alias, el de la tienda gana al general, la carga usa el alias, espacios de más, índice único, nombre ambiguo pide el código, el alias manual no se pisa. |
| AltaDeDomiciliarioTest.php | 7 | Logistica/DespachoBloqueadoTest, Negocios/PanelDelDuenoYDomiciliariosTest | parcial | Cubre que sin acuerdo ni papeles no reparte y la vinculación. Falta: correo o cédula repetidos, no vincular por id a secas, desvinculado no ve papeles. |
| ArchivoRealDePuntoDeVentaTest.php | 3 | Negocio/ArchivoRealDePuntoDeVentaTest | cubierta | Portada a `tests/V3/Negocio/ArchivoRealDePuntoDeVentaTest.php`. Lector de `.xls` BIFF del punto de venta. |
| BolsillosDeLaSemanaTest.php | 14 | Ventas/ListadosDePedidosTest, Pagos/MostradorYAislamientoTest | parcial | Leen `negocio/ingresos`. Falta: bolsillos por medio, rangos, fechas al revés, pagado y cancelado no cuenta. |
| CargaDeCatalogoTest.php | 14 | Catalogo/CargaDeCatalogoTest | parcial | Cubre crear o reconocer productos y rechazar filas malas. Falta: encolar, no duplicar, nombre repetido, precios «a la colombiana», plantilla, carga de otra tienda. |
| CargaDeFarmaciaTest.php | 9 | Negocio/CargaDeFarmaciaTest | cubierta | Plantilla propia de farmacia, INVIMA, fórmula, principio activo y dosis a `pharmacy_products`, Sí/si/1/X, fila vacía sin ficha, valor raro avisa y vende igual, recargar no duplica, seis columnas cargan, una tienda no escribe ficha de farmacia. |
| CargaDesdePuntoDeVentaTest.php | 9 | Negocio/CargaDesdePuntoDeVentaTest | cubierta | El `.xls` viejo por la ruta de carga (la eñe sobrevive), código corto no es de barras y el de 13 sí, existencias negativas, la categoría elegida al subir, sin ella se rechaza, recargar no duplica. |
| CatalogoDeProductosTest.php | 16 | Catalogo/ProductosDelDuenoTest, Catalogo/CatalogoDeLaTiendaTest | parcial | Cubre agregar, quitar, precios en lote, copiar sin precios, código de barras y 404. Falta: proponer un código, borrador externo, `barcode` nulo. |
| ClientesDelNegocioTest.php | 9 | Negocios/AfiliacionesTest, Seguridad/CadaQuienLoSuyoTest | parcial | El buscador nuevo y la ruta vieja devuelven solo nombre, correo y teléfono (no la dirección); un comprador no prueba teléfonos ajenos (403). Falta (no estaba en los pendientes): desafiliar informa la deuda. |
| CuantoTeQuedaTest.php | 8 | Finanzas/GastosDelNegocioTest | parcial | Cubre la cuenta del mes, los fijos por días, el valor del mes y quitar un fijo viejo. Falta: costos en lote, rango del calendario, periodo cerrado. |
| DatosDelTipoDesdeElPanelTest.php | 6 | Negocio/DatosDelTipoDesdeElPanelTest | cubierta | Campos del tipo y comunes desde el panel, producto compartido no se toca (422), campo mal formado, variantes (alérgenos copiados, etiqueta repetida, compartido, renombrar, disolver). |
| DescuentoPorPromocionTest.php | 14 | Finanzas/PromocionesYCuponesTest, Finanzas/PromocionAlPedirTest | cubierta | Porcentaje, «lleva 3 paga 2» y agotada en la primera. `PromocionAlPedirTest`: no se suman (gana la mejor), la de otro producto no toca este, **el descuento no pasa del subtotal** (era un fallo: cupón y promoción juntos rompían `ck_sales_amounts` y el cliente recibía el SQL en el 422), comisión sobre el subtotal descontado, descuento congelado. Cotizar contra la dirección de otro: lo cubre Cobertura (ver Seguridad). |
| DocumentosDelDomiciliarioTest.php | 5 | Logistica/FlotaDeLaTiendaTest, Logistica/DespachoBloqueadoTest | parcial | Cubre subir papeles. Falta: a quien no reparte para ti, SOAT sin fecha, archivo ajeno. |
| DuenoConVariosLocalesTest.php | 3 | Negocios/PanelDelDuenoYDomiciliariosTest | parcial | Cubre elegir el local. Falta: el aviso de un pedido lleva su local. |
| EfectivoEnMostradorTest.php | 9 | Logistica/CustodiaDeEfectivoTest, Logistica/FlotaDeLaTiendaTest, Finanzas/LiquidacionesYGirosTest | parcial | Cubre recibir, el reintento sin doble conteo, otra tienda y el descuento en el corte. Falta: plata cobrada para otra tienda, clave que no es UUID, dos entregas iguales de verdad. |
| ElCatalogoEsDeSuOficioTest.php | 7 | Negocio/ElCatalogoEsDeSuOficioTest | cubierta | El buscador ofrece solo lo de su oficio, sin tipo ve todo, sin categoría o categoría sin oficio para todos, inactivos ocultos, el escáner no filtra. |
| EsperaDeLaFranjaTest.php | 3 | Negocio/EsperaDeLaFranjaTest | cubierta | La espera es la del pedido sin aceptar más viejo, los aceptados no cuentan, sin espera es nulo. El «entregado» de v2 es un cancelado: los triggers no dejan insertar una venta completada. |
| FichaDelDomiciliarioTest.php | 8 | Logistica/FlotaDeLaTiendaTest | parcial | Cubre la ficha y que otra tienda no la ve. Falta: solo pedidos de tu tienda, papeles faltantes y vencidos, no sirve el archivo. |
| HistorialDePedidosTest.php | 13 | Ventas/ListadosDePedidosTest | parcial | Cubre el historial y sus cifras. Falta: filtros por pago, paginar, rango recortado, porcentaje a tiempo. |
| IdempotenciaEnDineroTest.php | 13 | Finanzas/IdempotenciaEnDineroTest, Logistica/CustodiaDeEfectivoTest, Ventas/CicloDelPedidoTest | cubierta | `IdempotenciaEnDineroTest` (V3): misma venta y misma clave repite la respuesta, otra venta con la misma clave 422 `IDEMPOTENCY_KEY_REUSED`, 409 `IDEMPOTENCY_IN_PROGRESS` mientras sigue en curso, clave que no es UUID, sin clave son dos, el rechazo no gasta la clave, vence a las 24 h, clave por usuario, abono y gasto con clave, las rutas de dinero llevan el middleware, la poda. La entrega de efectivo con clave ya estaba en CustodiaDeEfectivoTest. |
| LoQueTardaLaCocinaCuentaTest.php | 7 | Negocio/LoQueTardaLaCocinaCuentaTest | cubierta | Portada a `tests/V3/Negocio/LoQueTardaLaCocinaCuentaTest.php`. El pedido con platos se arma con `Pedidos::armar` y `restaurant_products.preparation_minutes`. |
| LogoDeLaTiendaTest.php | 2 | Contrato/EntradaDelPanelYPedidosTest, Negocio/LogoDeLaTiendaTest | cubierta | El PDF no sirve de logo (ya estaba); el logo se guarda en `businesses.logo`, en R2, sin tocar la tienda vecina. |
| MasVendidosTest.php | 4 | Finanzas/MasVendidosYPulsoTest | parcial | Cubre lo entregado de la tienda. Falta: rango de fechas, `dias`, 422 por rango malo. |
| MostradorConQrTest.php | 6 | Pagos/MostradorYAislamientoTest, Finanzas/LiquidacionesYGirosTest, Pagos/BoldDespuesDelCommitTest | parcial | Cubre la espera, el cobro con comisión, el cancelado y el corte. Falta: si Bold falla, no queda venta a medias. |
| MostradorYProductoPropioTest.php | 13 | Ventas/MostradorTest, Catalogo/ProductosDelDuenoTest, Catalogo/PanelDeProductosTest, Finanzas/GastosDelNegocioTest | parcial | Cubre vender, el kardex, el vuelto, el producto propio y la bandeja del panel. Falta: el pago no alcanza, venta por valor, producto de otra tienda, precio cambiado solo en esa venta. |
| OrdenarCategoriasTest.php | 2 | Negocio/OrdenarCategoriasTest | cubierta | Lo de la tienda sale de las categorías de farmacia; la comida en una farmacia se retira (`is_active=false`, ADR-009 §26) en vez de borrarse; el ensayo no escribe. |
| PedidosPorPeriodoTest.php | 5 | Negocio/PedidosPorPeriodoTest | cubierta | «Hoy» sin el abierto viejo y con los programados de hoy, sin periodo todo lo abierto, rango a mano, periodo inválido o al revés 422. |
| PlantillaDeCatalogoTest.php | 3 | Negocio/PlantillaDeCatalogoTest | cubierta | Tres hojas con encabezados y categorías sin filas de ejemplo, «con mi catálogo» solo lo de la tienda con el código como texto, se lee la primera hoja. |
| PromocionConFechasTest.php | 11 | Finanzas/PromocionesYCuponesTest | parcial | Cubre crear y corregir. Falta: fechas exactas, tope de usos, validar fechas. |
| PromocionesDeLaTiendaTest.php | 27 | Finanzas/PromocionesYCuponesTest | parcial | Cubre crear, corregir y la tienda ajena. Falta: el aviso solo a afiliados, tope diario, retirar quita el aviso, tipos y estados, sin N+1. |
| QuitarFotosEquivocadasTest.php | 1 | — | sin cobertura | Arreglo puntual de datos v2 (`products.image`). No aplica. |
| RecibiendoPedidosTest.php | 14 | Negocios/PanelDelDuenoYDomiciliariosTest, Negocios/ListadosYFichaTest, Negocio/RecibiendoPedidosTest | cubierta | En pausa no recibe («por ahora»), pausa hasta una hora y se enciende sola, encender limpia la hora, hora pasada o lejana 422, la hora UTC de la app se guarda bien, el formulario general no la apaga, otro dueño 403. |
| RendimientoDeDomiciliariosTest.php | 5 | Logistica/FlotaDeLaTiendaTest | parcial | Falta: otra tienda, «no se puede medir», el comprador no entra. |
| TorreDeControlTest.php | 10 | Logistica/UbicacionYTorreTest | parcial | Cubre la flota, el efectivo, la posición con su edad y otra tienda. Falta: la posición de ayer no sale, canal propio de la torre. |
| UnaSolaDefinicionDeVentaTest.php | 5 | Finanzas/ReportesDelPanelTest, Pagos/MostradorYAislamientoTest | parcial | Cubre que el reporte cuenta lo entregado y cobrado. Falta: que pedidos, ingresos, historial y «cuánto te queda» den el mismo número. |
| VentasDeMisNegociosTest.php | 5 | Seguridad/LoAjenoNoSeVeTest | parcial | Nunca trae el negocio de otro dueño, ni con su `X-Negocio` (403); con el de su otra tienda junta los dos; un comprador no entra. Falta (no estaba en los pendientes): la suma igual a Ingresos y el periodo por fechas. |

## Negocios

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| LaEtiquetaDePromocionNoVaAlPesoTest.php | 2 | Negocios/LaEtiquetaDePromocionNoVaAlPesoTest | cubierta | La promoción de toda la tienda etiqueta el producto por unidad y no el de peso; el pivote trae `sale_unit`, `min_qty` y `step_qty`. |
| NegociosCercanosTest.php | 6 | Negocios/ListadosYFichaTest | parcial | Cubre el orden por distancia. Falta: `distance_km`, el costo del domicilio, `hay_cercanos`, tienda sin coordenadas. |
| TresAfiliacionesPorTipoTest.php | 2 | Negocios/AfiliacionesTest | cubierta | Tope de tres tiendas del mismo tipo. |

## Operacion

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| OperacionModulosTest.php | 17 | Finanzas/PanelOperacionTest, Comunicacion/SoporteTest, Finanzas/LiquidacionesYGirosTest | parcial | Cubre SST, PQRS y cortes. Falta: radicado consecutivo, plazo por prioridad, días de incapacidad, permisos por área de los módulos. |
| PodarUbicacionesTest.php | 4 | Logistica/UbicacionYTorreTest | parcial | Cubre la poda de 90 días y la programación. Falta: constancia y modo en seco. El índice era de MySQL. |
| SaludDeLasColasTest.php | 6 | Resiliencia/SaludDeLasColasTest | cubierta | Cola al día sin aviso, trabajo viejo y fallido fallan la comprobación, correo a una dirección de verdad solo con `--avisar`, programado en el planificador. |

## Paginacion

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| ListadosPaginadosTest.php | 10 | Finanzas/PanelOperacionTest, Identidad/PanelYPuertasTest, Areas/ListaBlancaDelOrdenTest | cubierta | Paginar, filtrar y resumir en el servidor. `ListaBlancaDelOrdenTest`: techo de `per_page`, `sort` fuera de la lista y el promedio de reseñas en `null` sin reseñas. El conteo por rol de usuarios queda en PanelYPuertasTest. |

## Pagos

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| AvisoRepetidoDeBoldTest.php | 5 | Pagos/PasarelaBoldTest | parcial | Cubre que el aviso repetido no cobra dos veces. Falta: aviso sin id, índice único, no anunciar dos veces. |
| ConsultaDelPagoTest.php | 4 | Pagos/ConsultaDelPagoTest, Pagos/PasarelaBoldTest | cubierta | Portada a `tests/V3/Pagos/ConsultaDelPagoTest.php`. La referencia es de un pago propio: la V3 da 404 a un pago ajeno antes de llamar a Bold. |
| LlamadasABoldTest.php | 3 | Pagos/LlamadasABoldTest | cubierta | Portada a `tests/V3/Pagos/LlamadasABoldTest.php`. Las siete llamadas a Bold, su clave y el error crudo. |
| BoldDespuesDelCommitTest.php (solo en Devs) | 4 | Pagos/BoldDespuesDelCommitTest | parcial | Portada. «El cupón vuelve si Bold falla» está escrita y **en `skip`: es un fallo abierto**. La venta del cobro fallido queda `draft` con su fila en `sale_discounts`, y los usos (app y `guard_sale_discount`) solo descuentan lo cancelado. Arreglarlo pide decidir entre cancelar ese borrador (pasa a verse en los listados) o cambiar el conteo en el trigger y en cuatro consultas. |

## Panel

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| ElFiltroDeEstadoTieneListaBlancaTest.php | 6 | Areas/GuardiasDelPanelTest | cubierta | Seis listados aceptan sus estados y rechazan con 422 uno inventado; la campaña de avisos no se marca enviada a mano. |

## Pedidos

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| AutorizacionDePedidoTest.php | 9 | Logistica/CicloDeEntregaTest, Ventas/CicloDelPedidoTest, Logistica/DomiciliarioDeLaSesionTest, Ventas/QuienMueveElPedidoTest | cubierta | Tomar para sí y que solo él entrega ya estaban. `QuienMueveElPedidoTest`: un desconocido o el comprador no aceptan por la tienda; un desconocido u otro domiciliario no le cargan el pedido a otro. |
| CanalesEnVivoTest.php | 8 | Comunicacion/AvisosTest, Comunicacion/ElChatEsDeQuienParticipaTest, Ventas/QuienMueveElPedidoTest | cubierta | Avisos y canal del chat ya estaban. `QuienMueveElPedidoTest`: `business.{id}` es del dueño y de sus domiciliarios, no de un desconocido, del comprador ni de otra tienda; `negocio.{id}.torre` solo del dueño. |
| CancelarConDevolucionTest.php | 12 | Pagos/EfectivoYDevolucionesTest, Finanzas/PromocionesYCuponesTest | parcial | Cubre efectivo, anular con tarjeta, reembolso después de las 9 p. m., QR a mano, no pasar de lo cobrado y el cupón que vuelve. Falta: el reporte de quién y por qué, la tienda se entera, Bold caído no frena la cancelación. |
| CancelarDesdeLaTiendaTest.php | 8 | Ventas/CancelacionYExistenciasTest, Pagos/EfectivoYDevolucionesTest | parcial | Cubre cancelar con motivo y otra tienda. Falta: ya despachado, avisos, cancelar dos veces. |
| CancelarPedidoTest.php | 4 | Ventas/CancelacionYExistenciasTest | parcial | Cubre cancelar en 1 y no en 2. Falta: el pedido de otra persona y 404. |
| CoberturaDeEntregaTest.php | 6 | Pedidos/CoberturaDeEntregaTest | cubierta | Dentro del radio se crea; fuera 422 `out_of_range` sin venta ni reserva; la cotización ya dice `reparte:false`; recoger ignora el radio; tienda sin coordenadas pasa; radio 0 sin límite; el ajuste mueve el límite. |
| CobroConPasarelaTest.php | 11 | Pagos/PasarelaBoldTest | parcial | Cubre PSE, QR, Bold que no abre, rechazado y sondeo. Falta: el pagador es el comprador del pedido, el sondeo no borra el QR, caducidad leída, pagar en línea al recoger. |
| ConCuantoPagaTest.php | 10 | Ventas/CicloDelPedidoTest (`paga_con`) | parcial | Usa `paga_con` al entregar. Falta: guardarlo al pedir, cambio negativo, valores absurdos, crédito. |
| CustodiaDeEfectivoTest.php | 11 | Logistica/CustodiaDeEfectivoTest, Logistica/ConsignacionesDelDomiciliarioTest | cubierta | El cobro sube y la consignación confirmada baja; la consignación parcial (5.000 de un total mayor), la rechazada y confirmar dos veces están en `CustodiaDeEfectivoTest`. «Ya no aplica»: el ajuste a mano de v2 (`CashMovement::AJUSTE` existe pero nadie lo escribe). |
| DatosParaLaPasarelaTest.php | 4 | Pagos/DatosParaLaPasarelaTest | cubierta | Ciudad, departamento y país que se mandan a Bold, como texto, en el intento y en el cobro. El departamento sale de la dirección (municipio → departamento), como en v2; sin municipio va nulo. |
| DineroDelPedidoTest.php | 8 | Ventas/DineroDelPedidoTest | cubierta | Comisión sobre la venta y no sobre el domicilio, el cupón baja la comisión, envío gratis con subsidio y pago igual al domiciliario, recoger sin domicilio, la comisión se congela y la nueva aplica a pedidos nuevos. |
| EfectivoEndpointsTest.php | 12 | Logistica/CustodiaDeEfectivoTest, Logistica/ConsignacionesDelDomiciliarioTest | cubierta | Saldo, declarar, confirmar, rechazar, confirmar dos veces (422) y la lista del panel. `ConsignacionesDelDomiciliarioTest`: el saldo sale de la sesión, sin monto, quien no es domiciliario, **el domiciliario no resuelve su propia consignación aunque también sea del equipo** (era un fallo: con los dos roles podía confirmarla), la nota de quien confirma. |
| ExistenciasYPrecioCeroTest.php | 8 | Ventas/CancelacionYExistenciasTest, Ventas/CicloDelPedidoTest, Catalogo/CatalogoDeLaTiendaTest, Ventas/DineroDelPedidoTest | cubierta | Descontar, saldo negativo, cancelar suelta y el reintento. `DineroDelPedidoTest`: un producto a $0 en el carrito da 422 al pedir y al cotizar. |
| LaHoraProgramadaEsLaDeAquiTest.php | 3 | Pedidos/LaHoraProgramadaEsLaDeAquiTest | cubierta | Portada a `tests/V3/Pedidos/LaHoraProgramadaEsLaDeAquiTest.php`. Hora programada en hora de Colombia. |
| LiquidacionDiariaTest.php | 9 | Finanzas/LiquidacionesYGirosTest, Finanzas/CorteSoloConLoCobradoTest | cubierta | Cortes de tienda y domiciliario, comando, sin repetir. `CorteSoloConLoCobradoTest`: el pago en espera o rechazado y el QR sin pagar no entran; el QR cobrado entra al siguiente corte. El cupón que se resta antes de la comisión: Ventas/DineroDelPedidoTest. |
| MediosQueSeCobranTest.php | 4 | Pagos/PasarelaBoldTest | cubierta | «Lista solo los medios que se cobran». |
| PedidoBajoLlaveTest.php | 4 | Ventas/PedidoBajoLlaveTest | cubierta | El pedido se lee `FOR UPDATE` dentro de la transacción que lo escribe y la cierra; si dos domiciliarios lo toman, el segundo no se lo queda; entregar deja estado y cobro juntos. |
| PedidoIdempotenteTest.php | 3 | Ventas/CicloDelPedidoTest, Pagos/BoldDespuesDelCommitTest, Finanzas/IdempotenciaEnDineroTest | cubierta | La misma clave con el mismo pedido; con otro carrito, 422 y no crea nada. |
| PedidoSoloSiSePagaTest.php | 6 | Pagos/PasarelaBoldTest | parcial | Cubre escondido hasta cobrar y que aparece al cobrar. Falta: contra entrega visible, históricos, no anunciar dos veces. |
| PedidosDelDomiciliarioTest.php | 11 | Ventas/CicloDelPedidoTest, Logistica/FlotaDeLaTiendaTest, Logistica/DomiciliarioDeLaSesionTest, Seguridad/LoAjenoNoSeVeTest | cubierta | Por tomar sin comprador ni dirección, el suyo con comprador, no le ofrece «recoger en tienda», la comisión no viaja con valor en ningún nivel (la forma congelada deja la clave en nulo). |
| PlazoDeEntregaTest.php | 15 | Pedidos/PlazoDeEntregaTest | cubierta | Ajustes en `app/config`, redondeo, tope, base, tarifa por km, plazo congelado al despachar, a tiempo, tarde y en el límite, cambiar el estándar no reescribe, en camino no se juzga. «Ya no aplica» como fila: entrega cerrada sin promesa o antes del despacho (la base no deja editar una entrega cerrada); se revisa en el modelo. |
| PosicionDelDomiciliarioTest.php | 6 | Logistica/UbicacionYTorreTest, Seguridad/CadaQuienLoSuyoTest | cubierta | Quién la ve y el 403 al desconocido ya estaban. `CadaQuienLoSuyoTest`: al entregar el comprador deja de verla, sin sesión 401. |
| RutaDelPedidoTest.php | 15 | Logistica/CicloDeEntregaTest, Pedidos/RutaDelPedidoTest | cubierta | Caché (también con decimales distintos), 503 sin clave, el fallo de Google no se guarda, 422 y 401, la ruta del pedido se guarda una vez, ajeno o inexistente 404, el domiciliario la ve, OSRM en «lng,lat» y sin ruta no se repite. |
| TarifaPorDistanciaTest.php | 7 | Pedidos/TarifaPorDistanciaTest | cubierta | Portada a `tests/V3/Pedidos/TarifaPorDistanciaTest.php`. Escalones, la base sin coordenadas y el radio máximo desde ajustes. |
| TopeDeEfectivoTest.php | 10 | Logistica/DespachoBloqueadoTest | parcial | Cubre el tope lleno. Falta: justo en el tope, ya pagado no cuenta, consignar libera, tope en cero, el tendero lo pone. |
| VenderPorPesoTest.php | 24 | Catalogo/InventarioTest, Ventas/CancelacionYExistenciasTest, Finanzas/MasVendidosYPulsoTest, Ventas/VenderPorPesoTest | cubierta | Libra en gramos y el pesaje que no cambia lo cobrado. `VenderPorPesoTest` (V3): venta por valor (**cobraba un centavo de más**: «3.000 de queso» quedaba en 3.000,01; ahora se corre la cantidad una milésima para que cuadre, también en el mostrador), la tienda que no vende por valor, app vieja 422, 200 libras, peso disparatado, nadie pesa el de otra tienda, cotización igual. |
| WebhookDeBoldTest.php | 12 | Pagos/PasarelaBoldTest, Pagos/FirmaDelAvisoDeBoldTest, Pagos/AvisosDeBoldTest | cubierta | Firma, producción sin llave, modo pruebas, repetido y aprobado en las dos primeras. `AvisosDeBoldTest`: `VOID_APPROVED` con y sin `VOIDED` en la consulta, `VOID_REJECTED` no quita el pago, el rechazado deja el pago fallido y suelta lo apartado, el aviso de un pago desconocido queda guardado con 200, todo aviso queda guardado. |

## Push

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| AvisoDeMensajeTest.php | 6 | Comunicacion/ChatTest | parcial | Cubre que llega el aviso. Falta: no al que escribe, título con el nombre, nombre de la tienda, recorte. |
| AvisoUnaVezPorPedidoTest.php | 2 | Push/AvisoUnaVezPorPedidoTest | cubierta | El mismo aviso del mismo pedido se guarda y suena una vez; los que se repiten se repiten; un pedido real deja un aviso por paso. |
| AvisosDePedidoTest.php | 9 | Push/AvisosDePedidoTest | cubierta | Push al aceptar, despachar (domiciliario y comprador) y entregar; `order_id` y `business_id` en los datos para abrir el pedido; título con lo que pasó; pedido nuevo a todos los dueños; la promoción sale una vez en lote; con tarjeta la tienda se entera cuando Bold confirma. |
| CadaTelefonoPorSuCaminoTest.php | 5 | Push/CadaTelefonoPorSuCaminoTest | cubierta | Portada a `tests/V3/Push/CadaTelefonoPorSuCaminoTest.php`. APNs para iPhone y Firebase para Android. |
| NotificacionesTest.php | 13 | Finanzas/MercadeoTest, Push/TelefonosDeLaPersonaTest | parcial | `/devices`: registrar sin duplicar, validar y 401, el teléfono cambia de dueño, revivir un token muerto, cerrar sesión lo borra, nadie retira el de otro (200 sin revelar). Falta: tokens muertos, lotes y contadores de las campañas. |
| RecogerYProgramadosTest.php | 6 | Push/RecogerYProgramadosTest | parcial | «Listo para recoger» una vez (422 a domicilio o sin aceptar, 403 otra tienda), entrega en mano con PIN, recoger no llama domiciliarios, recordatorios de 30 y 15 min del programado a domicilio. **Fallo abierto, prueba en `skip`**: el programado para recoger nunca se recuerda (`OrdersSales::PROGRAMADO_SQL` y `is_scheduled` solo miran `delivery`). No se arregló porque cambia `is_scheduled` en la respuesta de los pedidos para recoger. |
| RecordatoriosYCodigoParaRecogerTest.php | 4 | Ventas/PedidoYCodigoDeLaSesionTest, Ventas/ListadosDePedidosTest | parcial | Cubre el código para recoger y el bloqueo. Falta: recordatorios a los 30 y 15 minutos. |

## Rendimiento

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| ConsultasAlCrearPedidoTest.php | 5 | — | sin cobertura | Cuenta consultas sobre el esquema v2; no aplica tal cual. Rehacer en la V3 si hace falta. |
| ConsultasPorNegocioTest.php | 5 | — | sin cobertura | N+1 en la vitrina, medido sobre v2. Igual que la anterior. |
| ConsultasPorPedidoTest.php | 3 | — | sin cobertura | N+1 en el tablero, medido sobre v2. |
| EfectivoDeLaFlotaTest.php | 3 | — | sin cobertura | Cálculo por lotes contra uno a uno, sobre v2. |
| FiltroDeFechasTest.php | 11 | Rendimiento/FiltroDeFechasTest | cubierta | Portada a `tests/V3/Rendimiento/FiltroDeFechasTest.php`. Las fechas viajan como lista `VALUES`: el rol de la app no crea tablas, ni temporales. |
| LosIndicesDeclaradosExistenTest.php | 3 | — | sin cobertura | Índices de las migraciones MySQL. La V3 tiene otro esquema: no aplica. |
| MedidaDeLaPeticionTest.php | 9 | Rendimiento/MedidaDeLaPeticionTest | cubierta | Portada a `tests/V3/Rendimiento/MedidaDeLaPeticionTest.php`. Las personas salen de `Personas::con`. |
| PedidosPorTomarTest.php | 4 | Ventas/PedidosConDireccionEnConjuntoTest | parcial | Cubre «sin carga perezosa». Falta: por tomar sin comprador ni dirección (ver PedidosDelDomiciliario). |
| PlanDeLasConsultasCalientesTest.php | 5 | — | sin cobertura | `EXPLAIN` de MySQL: no aplica. |
| PresupuestoDeConsultasTest.php | 7 | Rendimiento/PresupuestoDeConsultasTest | cubierta | Portada a `tests/V3/Rendimiento/PresupuestoDeConsultasTest.php`. Las personas salen de `Personas::con`. |
| TableroDePedidosTest.php | 4 | Ventas/ListadosDePedidosTest | parcial | Cubre los pedidos en curso. Falta: cerrados hoy sí, de otros días no. |
| TableroDelPanelTest.php | 3 | Finanzas/PanelOperacionTest | parcial | Cubre el inicio. Falta: los dos nombres de cada cifra coinciden. |
| TorreDeControlTest.php | 2 | — | sin cobertura | Una consulta por moto: medido sobre v2. |
| UnDiaComoRangoTest.php | 5 | — | sin cobertura | El día como rango usa el índice (MySQL); el guardia de `whereDate` va en FiltroDeFechas. |

## Reportes

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| ExcelSinFormulasTest.php | 2 | Reportes/ExcelSinFormulasTest | cubierta | Portada a `tests/V3/Reportes/ExcelSinFormulasTest.php`. Arma la tienda con los ayudantes V3 y busca su fila en vez de suponer la 2. |
| FiltrosPorNegocioYConjuntoTest.php | 8 | Finanzas/ReportesDelPanelTest, Finanzas/PanelOperacionTest | parcial | Cubre el filtro por conjunto y los domiciliarios por tienda. Falta: `reports-desglose`, 404 por métrica, productos por negocio. |
| LibroExcelTest.php | 6 | Finanzas/ReportesDelPanelTest | parcial | Cubre los libros. Falta: periodo pedido, fechas al revés, área sin reportes, consulta sí descarga. |
| ReportesTest.php | 9 | Finanzas/ReportesDelPanelTest | parcial | Cubre las cifras base. Falta: periodo anterior, filtro por municipio, concentración, tipo inexistente, rango acotado. |

## Resiliencia

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| TopesDeLasLlamadasHttpTest.php | 3 | Resiliencia/TopesDeLasLlamadasHttpTest | cubierta | Portada a `tests/V3/Resiliencia/TopesDeLasLlamadasHttpTest.php`. El escáner salta `Http::fake` (el ensayo de `bold:comprobar` no sale a la red). |
| TopesDelAlmacenamientoTest.php | 3 | Resiliencia/TopesDelAlmacenamientoTest | cubierta | Portada a `tests/V3/Resiliencia/TopesDelAlmacenamientoTest.php`. Topes de los discos y la sonda contra un servidor mudo. |

## Respaldos

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| AvisosDeLasCopiasTest.php | 6 | Respaldos/AvisosDeLasCopiasTest | cubierta | Portada a `tests/V3/Respaldos/AvisosDeLasCopiasTest.php`. Avisos de fallo y latido de las copias. |
| ElRespaldoNoVaABucketPublicoTest.php | 6 | Respaldos/ElRespaldoNoVaABucketPublicoTest, Despliegue/RespaldoDeLaV3Test | cubierta | Portada a `tests/V3/Respaldos/ElRespaldoNoVaABucketPublicoTest.php`. Un disco con URL pública aborta el respaldo. |

## Solicitudes

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| SolicitudesWebTest.php | 22 | Comunicacion/SoporteTest, Comunicacion/SolicitudesDeLaWebTest | parcial | Sin consentimiento no se guarda, la trampa anti-bots, adjunto en el disco privado con nombre al azar y ruta oculta, tipo de archivo, sin adjunto en otro formulario, descarga con permiso (Calidad sí, SST no) y 404 sin adjunto. Falta: plazo de la eliminación de cuenta y el radicado sin repetir. |

## Soporte

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| AyudaDesdeLaAppTest.php | 7 | Comunicacion/SoporteTest, Seguridad/CadaQuienLoSuyoTest | cubierta | Pedido ajeno 403, sin sesión 401, tipo inválido 422, cada quien ve los suyos, el dueño relaciona un pedido de su tienda y no uno de otra. |

## Usuarios

| Archivo retirado | Pruebas | Cubierta por (V3) | Estado | Nota |
|---|---|---|---|---|
| CambioDeCorreoTest.php | 4 | Usuarios/CambioDeCorreoTest, Identidad/PerfilYCuentasDePruebaTest | cubierta | Portada a `tests/V3/Usuarios/CambioDeCorreoTest.php`. Cambiar el correo exige la contraseña. |

## Contrato

No se retira: los 36 archivos y las tres instantáneas (`superficie-api.json`, `superficie-web.json`,
`forma-de-las-respuestas.json`) se movieron a `tests/V3/Contrato/` (190 pruebas).

- 16 pasaban tal cual (solo se acortaron los comentarios); 20 se rearmaron con los ayudantes V3 sin aflojar
  ninguna afirmación. Ninguno se retiró.
- `superficie-api.json` se regeneró: +3 rutas de #55 (`GET v1/conjunto/residentes/por-confirmar`,
  `POST …/{id}/confirmar`, `POST …/{id}/rechazar`); ninguna quitada ni cambiada.
- `forma-de-las-respuestas.json`: `order.has_review` pasa de `null` a `int` (la V3 manda 0, #37) y
  `review.business.created_at` de `null` a `string` (en la V3 no puede ser nulo).

## Seguridad

No se retira: 19 archivos en `tests/V3/Seguridad/` (152 pruebas), todos en verde; ninguna regresión.

| Archivo | Destino | Nota |
|---|---|---|
| ElChatEsDeQuienParticipaTest | Comunicacion/ElChatEsDeQuienParticipaTest | Ya estaba en la V3; se sumaron «por su número» y «cambiar el mensaje de otro». |
| LaAfiliacionEsDeQuienPreguntaTest | Negocios/LaAfiliacionEsDeLaSesionTest | Ya estaba; se sumó «sin sesión nadie está afiliado». |
| FavoritosYResenasSonDeQuienPreguntaTest | Seguridad/ (3 casos) + Negocios/FavoritosYResenasTest | El caso feliz ya lo cubría la V3. |
| Los otros 18 | `tests/V3/Seguridad/<mismo nombre>` | 6 pasaban tal cual; el resto rearmado con los ayudantes V3. |

Los cuatro de seguridad solo de `Devs` (#38, #41, #44) quedan cubiertos por
`Ventas/PedidoYCodigoDeLaSesionTest`, `Logistica/DomiciliarioDeLaSesionTest` y
`Pagos/FirmaDelAvisoDeBoldTest`, completados en #67.

## Resumen

| Estado | Archivos |
|---|---|
| cubierta | 95 |
| parcial | 83 |
| sin cobertura | 13 |
| **Total** | **191** (189 de v3 más 2 solo de Devs; CuponEnCotizacion está en las dos ramas y cuenta una vez) |

- 26 de las «cubierta» son archivos portados a `tests/V3/` (147 pruebas). Ya no quedan en `tests/Feature`.
- Los 35 pendientes de la lista de abajo se cubrieron en la V3 (#74 a #80). De ellos quedan dos fallos
  abiertos con su prueba en `skip`: el cupón que no vuelve si Bold falla y el programado para recoger
  que no se recuerda (ver sus filas).
- Los 13 «sin cobertura» que quedan no son pendientes:
  - semillas de demostración solo de v2 (4);
  - pruebas de rendimiento o índices atadas a MySQL o al esquema v2 (8);
  - un arreglo puntual de datos (1).
- Varias «parcial» dicen en su nota lo que falta y no estaba entre los pendientes.

## Pendientes por riesgo

### 1. Dinero

1. ~~Pedidos/WebhookDeBoldTest~~: cubierta por Pagos/AvisosDeBoldTest.
2. ~~Pedidos/DineroDelPedidoTest~~: cubierta por Ventas/DineroDelPedidoTest.
3. ~~Negocio/IdempotenciaEnDineroTest~~: cubierta por Finanzas/IdempotenciaEnDineroTest.
4. ~~Pedidos/PedidoBajoLlaveTest~~: cubierta por Ventas/PedidoBajoLlaveTest.
5. ~~Credito/CreditoDeTiendaTest~~: cubierta por Pagos/CupoDelFiadoTest (y FiadoTest).
6. ~~Pedidos/LiquidacionDiariaTest~~: cubierta por Finanzas/CorteSoloConLoCobradoTest.
7. ~~Pedidos/EfectivoEndpointsTest y CustodiaDeEfectivoTest~~: cubierta por Logistica/ConsignacionesDelDomiciliarioTest; arreglado que el domiciliario del equipo confirmara su propia consignación.
8. ~~Marketing/PromocionUsosTest y OrderCouponTest~~: cubierta por Finanzas/PromocionAlPedirTest, PromocionesYCuponesTest y Seguridad/ElClienteNoPoneElPrecioTest.
9. ~~Negocio/DescuentoPorPromocionTest~~: cubierta por Finanzas/PromocionAlPedirTest; arreglado el descuento que pasaba del subtotal.
10. ~~Pedidos/ExistenciasYPrecioCeroTest~~: cubierta por Ventas/DineroDelPedidoTest.
11. ~~Facturas/ComprobantesTest~~: cubierta por Finanzas/ComprobantesTest.
12. Pagos/BoldDespuesDelCommit (Devs): el cupón vuelve si Bold falla. **Fallo abierto**, prueba escrita en `skip` (ver la fila).
13. ~~Pedidos/VenderPorPesoTest~~: cubierta por Ventas/VenderPorPesoTest; arreglado el centavo de más en la venta por valor.
14. ~~Pedidos/DatosParaLaPasarelaTest~~: cubierta por Pagos/DatosParaLaPasarelaTest; `province` vuelve a llevar el departamento.

### 2. Seguridad y privacidad

1. ~~Areas/PermisosPorAreaTest y NivelAccesoTest~~: cubierta por Areas/PermisosPorAreaTest.
2. ~~Areas/PaginacionServidorTest y Paginacion/ListadosPaginadosTest~~: cubierta por Areas/ListaBlancaDelOrdenTest.
3. ~~Media/EntidadesConArchivosTest~~: cubierta por Media/ArchivosPorAreaTest.
4. ~~Pedidos/AutorizacionDePedidoTest~~: cubierta por Ventas/QuienMueveElPedidoTest.
5. ~~Pedidos/CanalesEnVivoTest~~: cubierta por Ventas/QuienMueveElPedidoTest.
6. ~~Conjunto/PorteriaTest~~: cubierta por Conjuntos/CodigosYTopesDeLaPorteriaTest.
7. ~~Conjunto/SeguridadDelConjuntoTest y ClaveProvisionalTest~~: cubierta por Conjuntos/SeguridadDelPersonalTest.
8. ~~Negocio/VentasDeMisNegociosTest~~: cubierta por Seguridad/LoAjenoNoSeVeTest.
9. ~~Conjunto/ReporteExcelDelConjuntoTest~~: fórmulas cubiertas por Conjuntos/ExcelDelConjuntoSinFormulasTest.
10. ~~Domiciliarios/LaFotoDeQueSeEntregoTest~~: cubierta por Seguridad/LoAjenoNoSeVeTest.
11. ~~Privacidad~~: cubierta por Conjuntos/LibroSinDatosDeMasTest, Seguridad/LoAjenoNoSeVeTest y Seguridad/CadaQuienLoSuyoTest.
12. ~~Soporte/AyudaDesdeLaAppTest y Cobertura/ConjuntoDeLaDireccionTest~~: cubierta por Seguridad/CadaQuienLoSuyoTest.
13. ~~Areas/PanelViejoRetiradoTest~~: cubierta por Areas/GuardiasDelPanelTest.
14. ~~Auth/AutorizacionDeDatosTest y Solicitudes/SolicitudesWebTest~~: cubierta por Identidad/AutorizacionDeDatosTest y Comunicacion/SolicitudesDeLaWebTest.
15. ~~Domiciliarios/ContratoDesdeLaAppTest~~: cubierta por Logistica/AcuerdoDelDomiciliarioTest.

### 3. Pérdida de datos

1. ~~Conjunto/BorrarConjuntoTest~~: cubierta por Conjuntos/BorrarConjuntoTest.
2. ~~Operacion/SaludDeLasColasTest~~: cubierta por Resiliencia/SaludDeLasColasTest.

### 4. Resto (funcional, riesgo medio o bajo)

- ~~Ajustes y operación~~: Configuracion/AjustesDelPanelTest, Configuracion/MantenimientoDeLaAppTest, Identidad/VerificarCorreoDesdeElPanelTest, Areas/GuardiasDelPanelTest.
- ~~Avisos push~~: Push/AvisosDePedidoTest, AvisoUnaVezPorPedidoTest, TelefonosDeLaPersonaTest, RecogerYProgramadosTest (el programado para recoger queda como fallo abierto).
- ~~Pedidos y entrega~~: Pedidos/CoberturaDeEntregaTest, PlazoDeEntregaTest, RutaDelPedidoTest; Negocio/RecibiendoPedidosTest; Logistica/EntreDespacharYEntregarTest; Catalogo/EsquemaDelProductoTest.
- ~~Conjunto~~: Conjuntos/ResponsableDelConjuntoTest, VentanaDeLosDomiciliosTest.
- ~~Catálogo y carga~~: los once en `tests/V3/Negocio` y `tests/V3/Negocios` con el mismo nombre.
- ~~Varios~~: Comunicacion/ResumenDePreordenesDelPanelTest, ResumenDiarioPorAreaTest, Identidad/PerfilWebTest, Auth/VerificacionFirmadaDeBreezeTest, Despliegue/LaRaizDelApiTest.

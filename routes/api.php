<?php

use App\Http\Controllers\Admin\Api\AccesoDeLaCuentaController;
use App\Http\Controllers\Admin\Api\AdminApiController;
use App\Http\Controllers\Admin\Api\AjustesApiController;
use App\Http\Controllers\Admin\Api\AjustesDelAreaController;
use App\Http\Controllers\Admin\Api\AnunciantesApiController;
use App\Http\Controllers\Admin\Api\AprobacionDeNegociosController;
use App\Http\Controllers\Admin\Api\AreasApiController;
use App\Http\Controllers\Admin\Api\AuditoriaApiController;
use App\Http\Controllers\Admin\Api\BannersApiController;
use App\Http\Controllers\Admin\Api\BloqueoDeClienteController;
use App\Http\Controllers\Admin\Api\CambiosDeFormaApiController;
use App\Http\Controllers\Admin\Api\CampanasApiController;
use App\Http\Controllers\Admin\Api\CamposDeTipoDeNegocioController;
use App\Http\Controllers\Admin\Api\CategoriasApiController;
use App\Http\Controllers\Admin\Api\ChatsApiController;
use App\Http\Controllers\Admin\Api\CobrosSinPedidoApiController;
use App\Http\Controllers\Admin\Api\ConjuntosApiController;
use App\Http\Controllers\Admin\Api\CreditosDeDomicilioController;
use App\Http\Controllers\Admin\Api\CuadreConBoldApiController;
use App\Http\Controllers\Admin\Api\CuentasDePruebaDePagosApiController;
use App\Http\Controllers\Admin\Api\CuponesApiController;
use App\Http\Controllers\Admin\Api\DatafonosApiController;
use App\Http\Controllers\Admin\Api\DenunciasDeChatApiController;
use App\Http\Controllers\Admin\Api\DestacadosApiController;
use App\Http\Controllers\Admin\Api\DevolucionesApiController;
use App\Http\Controllers\Admin\Api\DocumentosApiController;
use App\Http\Controllers\Admin\Api\DocumentosDomiciliarioApiController;
use App\Http\Controllers\Admin\Api\DomiciliariosApiController;
use App\Http\Controllers\Admin\Api\DomiciliosGratisApiController;
use App\Http\Controllers\Admin\Api\EquipoDeLaTiendaApiController;
use App\Http\Controllers\Admin\Api\FacturasApiController;
use App\Http\Controllers\Admin\Api\FallosDeLaAppApiController;
use App\Http\Controllers\Admin\Api\HorarioDeLaTiendaApiController;
use App\Http\Controllers\Admin\Api\ImpulsoresApiController;
use App\Http\Controllers\Admin\Api\IncidentesApiController;
use App\Http\Controllers\Admin\Api\LecturaDelModuloController;
use App\Http\Controllers\Admin\Api\MarketingApiController;
use App\Http\Controllers\Admin\Api\MediosApiController;
use App\Http\Controllers\Admin\Api\MensajesDeTodosLosDiasController;
use App\Http\Controllers\Admin\Api\MetodosDePagoApiController;
use App\Http\Controllers\Admin\Api\ModulosDelConjuntoController;
use App\Http\Controllers\Admin\Api\NegociosApiController;
use App\Http\Controllers\Admin\Api\NovedadesYEvidenciaController;
use App\Http\Controllers\Admin\Api\OpcionesDeFiltroController;
use App\Http\Controllers\Admin\Api\OperacionApiController;
use App\Http\Controllers\Admin\Api\OperacionDelConjuntoApiController;
use App\Http\Controllers\Admin\Api\PagosApiController;
use App\Http\Controllers\Admin\Api\PedidosApiController;
use App\Http\Controllers\Admin\Api\PqrsApiController;
use App\Http\Controllers\Admin\Api\ProductosApiController;
use App\Http\Controllers\Admin\Api\PromocionesDelPanelController;
use App\Http\Controllers\Admin\Api\PropietariosApiController;
use App\Http\Controllers\Admin\Api\ReferidosApiController;
use App\Http\Controllers\Admin\Api\RegistrosDeLaTiendaApiController;
use App\Http\Controllers\Admin\Api\ReportesApiController;
use App\Http\Controllers\Admin\Api\ReportesExcelController;
use App\Http\Controllers\Admin\Api\ResenasApiController;
use App\Http\Controllers\Admin\Api\ResidentesDelConjuntoController;
use App\Http\Controllers\Admin\Api\SeguridadApiController;
use App\Http\Controllers\Admin\Api\SolicitudesApiController;
use App\Http\Controllers\Admin\Api\SosDeLaTorreController;
use App\Http\Controllers\Admin\Api\SurtidoDeLaTiendaApiController;
use App\Http\Controllers\Admin\Api\TiendasApiController;
use App\Http\Controllers\Admin\Api\UnidadesDelConjuntoController;
use App\Http\Controllers\Admin\Api\UsuariosApiController;
use App\Http\Controllers\Admin\Comercial\CaptacionController;
use App\Http\Controllers\Admin\Comercial\ClientesInactivosController;
use App\Http\Controllers\Admin\Comercial\PagosDeImpulsadoresController;
use App\Http\Controllers\Admin\Comercial\ProspectosController;
use App\Http\Controllers\Admin\Comercial\TableroComercialController;
use App\Http\Controllers\AppConfigController;
use App\Http\Controllers\Auth\AccesoBiometricoController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\ClaveController;
use App\Http\Controllers\Auth\EsperaDeVerificacionController;
use App\Http\Controllers\Auth\RegistroController;
use App\Http\Controllers\Auth\VerificacionDeCorreoController;
use App\Http\Controllers\Business\AffiliationController;
use App\Http\Controllers\Business\BusinessController;
use App\Http\Controllers\Business\CategoryBusinessController;
use App\Http\Controllers\Business\ConsultaDeNegociosController;
use App\Http\Controllers\Business\FavoriteController;
use App\Http\Controllers\Buyer\MiCreditoController;
use App\Http\Controllers\Buyer\MiSaldoAFavorController;
use App\Http\Controllers\Buyer\ResidentialComplexController;
use App\Http\Controllers\Category\CategoryController;
use App\Http\Controllers\Chat\ChatController;
use App\Http\Controllers\Chat\PreordenesPendientesController;
use App\Http\Controllers\Chat\RecibosDelChatController;
use App\Http\Controllers\CoberturaController;
use App\Http\Controllers\Conjunto\AsambleasController;
use App\Http\Controllers\Conjunto\AutorizacionesController;
use App\Http\Controllers\Conjunto\AvisosProgramadosController;
use App\Http\Controllers\Conjunto\CarteleraController;
use App\Http\Controllers\Conjunto\CarteraController;
use App\Http\Controllers\Conjunto\CasosController;
use App\Http\Controllers\Conjunto\CeladoresController;
use App\Http\Controllers\Conjunto\CensoController;
use App\Http\Controllers\Conjunto\CoeficientesController;
use App\Http\Controllers\Conjunto\ConfiguracionController;
use App\Http\Controllers\Conjunto\ContabilidadController;
use App\Http\Controllers\Conjunto\ConvivenciaController;
use App\Http\Controllers\Conjunto\CuotasController;
use App\Http\Controllers\Conjunto\InvitacionesController;
use App\Http\Controllers\Conjunto\MiConjuntoController;
use App\Http\Controllers\Conjunto\MudanzasController;
use App\Http\Controllers\Conjunto\MultasController;
use App\Http\Controllers\Conjunto\PaquetesController;
use App\Http\Controllers\Conjunto\PorteriaController;
use App\Http\Controllers\Conjunto\RecaudoController;
use App\Http\Controllers\Conjunto\ResidenciasController;
use App\Http\Controllers\Conjunto\ResidentesController;
use App\Http\Controllers\Conjunto\ResumenDelConjuntoController;
use App\Http\Controllers\Conjunto\SolicitudDeCambioController;
use App\Http\Controllers\Conjunto\TurnosController;
use App\Http\Controllers\Conjunto\VisitantesController;
use App\Http\Controllers\Conjunto\ZonasController;
use App\Http\Controllers\DeviceTokenController;
use App\Http\Controllers\Domiciliary\CobroConDatafonoController;
use App\Http\Controllers\Domiciliary\CobroEnLaPuertaController;
use App\Http\Controllers\Domiciliary\ContratoDelDomiciliarioController;
use App\Http\Controllers\Domiciliary\DomiciliaryController;
use App\Http\Controllers\Domiciliary\EnCaminoController;
use App\Http\Controllers\Domiciliary\EvidenciaDeEntregaController;
use App\Http\Controllers\Domiciliary\IngresosDelDomiciliarioController;
use App\Http\Controllers\Domiciliary\PedidosDelDomiciliarioController;
use App\Http\Controllers\ErroresDeLaAppController;
use App\Http\Controllers\Inversionista\TableroDelInversionistaController;
use App\Http\Controllers\LandingRequestController;
use App\Http\Controllers\Marketing\AdsController;
use App\Http\Controllers\Negocio\AltaDeDomiciliarioController;
use App\Http\Controllers\Negocio\CajaDeLaTiendaController;
use App\Http\Controllers\Negocio\CancelacionDelPedidoController;
use App\Http\Controllers\Negocio\CargaDeCatalogoController;
use App\Http\Controllers\Negocio\CatalogoController;
use App\Http\Controllers\Negocio\CerrarElDiaController;
use App\Http\Controllers\Negocio\CierreDelDiaController;
use App\Http\Controllers\Negocio\CierresDelNegocioController;
use App\Http\Controllers\Negocio\ClientesDelNegocioController;
use App\Http\Controllers\Negocio\CobroConDatafonoDelNegocioController;
use App\Http\Controllers\Negocio\CompraDelEmpleadoController;
use App\Http\Controllers\Negocio\ComprasDelNegocioController;
use App\Http\Controllers\Negocio\ConjuntosParaLaTiendaController;
use App\Http\Controllers\Negocio\ConteoDelNegocioController;
use App\Http\Controllers\Negocio\CreditosDelNegocioController;
use App\Http\Controllers\Negocio\CuadreDeCajaController;
use App\Http\Controllers\Negocio\CuantoTeQuedaController;
use App\Http\Controllers\Negocio\DatafonosDelNegocioController;
use App\Http\Controllers\Negocio\DesempenoDeDomiciliariosController;
use App\Http\Controllers\Negocio\DeudaDelEquipoController;
use App\Http\Controllers\Negocio\DevolucionesController;
use App\Http\Controllers\Negocio\DocumentosDelDomiciliarioController;
use App\Http\Controllers\Negocio\EfectivoDeLaTiendaController;
use App\Http\Controllers\Negocio\EmpleadoComoClienteController;
use App\Http\Controllers\Negocio\EntregasAlDuenoController;
use App\Http\Controllers\Negocio\EquipoDelNegocioController;
use App\Http\Controllers\Negocio\FichaDelDomiciliarioController;
use App\Http\Controllers\Negocio\HistorialDePedidosController;
use App\Http\Controllers\Negocio\HorarioDelNegocioController;
use App\Http\Controllers\Negocio\InventarioDelNegocioController;
use App\Http\Controllers\Negocio\KardexDelNegocioController;
use App\Http\Controllers\Negocio\MasCompradosController;
use App\Http\Controllers\Negocio\MasVendidosController;
use App\Http\Controllers\Negocio\MiNegocioController;
use App\Http\Controllers\Negocio\MisCortesController;
use App\Http\Controllers\Negocio\PesajeDelPedidoController;
use App\Http\Controllers\Negocio\ProductosDelNegocioController;
use App\Http\Controllers\Negocio\PromocionesController;
use App\Http\Controllers\Negocio\RendimientoDeDomiciliariosController;
use App\Http\Controllers\Negocio\RespuestasRapidasController;
use App\Http\Controllers\Negocio\ResumenPorDiaController;
use App\Http\Controllers\Negocio\TorreDeControlController;
use App\Http\Controllers\Negocio\TrasladosDelNegocioController;
use App\Http\Controllers\Negocio\VentaDeMostradorController;
use App\Http\Controllers\Negocio\VentasDeMisNegociosController;
use App\Http\Controllers\Operacion\EfectivoController;
use App\Http\Controllers\Order\ComprobanteDelPedidoController;
use App\Http\Controllers\Order\ConsultaDePedidosController;
use App\Http\Controllers\Order\CotizacionController;
use App\Http\Controllers\Order\GeolocalizacionDePedidoController;
use App\Http\Controllers\Order\ListoParaRecogerController;
use App\Http\Controllers\Order\MediosDePagoController;
use App\Http\Controllers\Order\OrderController;
use App\Http\Controllers\Order\PinDeEntregaController;
use App\Http\Controllers\Order\RutaDelPedidoController;
use App\Http\Controllers\Payment\BancosPseController;
use App\Http\Controllers\Payment\BoldWebhookController;
use App\Http\Controllers\Payment\PaymentController;
use App\Http\Controllers\Product\DestacadosDeProductoController;
use App\Http\Controllers\Product\EsquemaDeProductoController;
use App\Http\Controllers\Product\ProductController;
use App\Http\Controllers\Referidos\ReferidosController;
use App\Http\Controllers\RegistroDeVisitaController;
use App\Http\Controllers\Review\ResenasDeDomiciliarioController;
use App\Http\Controllers\Review\ResenasDeNegocioController;
use App\Http\Controllers\Review\ReviewController;
use App\Http\Controllers\Seguridad\ReporteDeChatController;
use App\Http\Controllers\Seguridad\SosController;
use App\Http\Controllers\Soporte\AyudaDesdeLaAppController;
use App\Http\Controllers\User\AsambleasDelVecinoController;
use App\Http\Controllers\User\CarteraDelVecinoController;
use App\Http\Controllers\User\CasosDelVecinoController;
use App\Http\Controllers\User\CensoDelVecinoController;
use App\Http\Controllers\User\ConvivenciaDelVecinoController;
use App\Http\Controllers\User\CuentasDelVecinoController;
use App\Http\Controllers\User\DireccionesController;
use App\Http\Controllers\User\InvitacionesDeVisitaController;
use App\Http\Controllers\User\MiConjuntoDelVecinoController;
use App\Http\Controllers\User\MudanzasDelVecinoController;
use App\Http\Controllers\User\NotificacionesController;
use App\Http\Controllers\User\RecaudoDelVecinoController;
use App\Http\Controllers\User\UserController;
use App\Http\Controllers\User\VisitasPorAutorizarController;
use App\Services\Conjuntos\AlertasDelConjunto;
use App\Services\Reportes\LecturaDeModulos;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| RUTAS PÚBLICAS (sin token)
|--------------------------------------------------------------------------
| Regla: acá solo va lo que un usuario SIN sesión necesita. Todo lo demás
| vive en el grupo auth:sanctum de abajo. Cada bloque público lleva rate
| limiting (throttle:intentos,minutos) porque son la superficie de ataque.
*/

// --- Autenticación: por red y correo, tope por red; el freno por cuenta va en el login ---
Route::middleware('throttle:acceso')->group(function () {
    Route::post('/register', [RegistroController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
});

// La app pregunta cada pocos segundos si ya se verificó el correo: 30 por minuto le sobran.
Route::post('/register/espera', EsperaDeVerificacionController::class)->middleware('throttle:30,1');

// --- Recuperación de cuenta: pocos intentos, ventana larga (envían correo) ---
Route::middleware('throttle:5,10')->group(function () {
    Route::post('/forgot-password', [ClaveController::class, 'resetPassword']);
    Route::post('/reset-password', [ClaveController::class, 'resetPasswordConfirm']);
});

/*
 * REENVIAR LA VERIFICACIÓN: 10 POR MINUTO.
 *
 * Estaba con el resto de la recuperación de cuenta, a 5 cada 10 minutos, y
 * ahí estorba más de lo que protege: quien no recibió el correo lo pide dos o
 * tres veces seguidas, se queda sin intentos y tiene que esperar diez minutos
 * mirando una pantalla que solo dice «demasiados intentos». Y en móvil muchos
 * usuarios comparten IP por el CGNAT del operador, así que el vecino gasta
 * los intentos de uno.
 *
 * Reenviar manda SIEMPRE al correo de la cuenta, así que no sirve para
 * llevarse el enlace de nadie. Lo que el límite evita es usarlo para
 * inundar un buzón ajeno, y para eso 10 por minuto sobra.
 *
 * AQUÍ DECÍA «nunca revela si existe», Y SÍ LO REVELA: un correo que no
 * existe recibe «Si el correo existe, se enviará un enlace» y uno
 * registrado y ya verificado recibe «El correo ya está verificado». Se
 * distinguen. Está dicho en el controlador y queda como decisión en
 * `docs/laravel-12/ANTES-DE-EMPUJAR.md`, porque unificar los mensajes
 * tiene un precio: quien ya está verificado leería «se enviará un
 * enlace» y no recibiría nada.
 */
Route::middleware('throttle:10,1')->group(function () {
    Route::post('/resend-verification-email', [VerificacionDeCorreoController::class, 'resendVerificationEmail']);
    /*
     * AQUI HABIA UNA SEGUNDA GRAFIA de la misma ruta,
     * `/email/resend-verification`, al mismo metodo de este mismo
     * controlador. Retirada el 16 de noviembre de 2026: ningun cliente
     * la llamaba --solo tres pruebas, repuntadas-- y el metodo sigue
     * alcanzable por la linea de arriba, que es la que llama la app.
     *
     * Esta en `scripts/rutas-candidatas.json` y
     * `LasRetiradasNoVuelvenTest` comprueba que no vuelva.
     */
});

// --- Catálogo público: lo que la app muestra antes de loguearse ---
// 300/min y no menos: la app dispara varias de estas por pantalla, y en
// producción muchos usuarios móviles comparten IP (CGNAT del operador).
Route::middleware('throttle:300,1')->group(function () {
    Route::get('categories-business/indexFree', [CategoryBusinessController::class, 'index']);
    Route::get('categories-free', [CategoryController::class, 'index']);
    /*
     * Los conjuntos van acá y no bajo `/admin` porque la pantalla de registro
     * los necesita ANTES de que exista la cuenta. Solo nombre y dirección: lo
     * justo para elegir uno.
     */
    Route::get('complexes-free', [ResidentialComplexController::class, 'index']);
    // El registro aún no tiene sesión y necesita las torres reales; solo códigos y nombres.
    Route::middleware('throttle:60,1')->get('complexes-free/{id}/towers', [ResidentialComplexController::class, 'towers'])
        ->whereNumber('id');
    Route::get('top-businesses-free', [ConsultaDeNegociosController::class, 'indexByQualification'])->middleware('sesion:cuenta,invitado,user_id');
    /*
     * Los puntos del mapa de cobertura de la web pública. Va acá y no bajo
     * `/admin` porque lo consume un sitio sin cuenta; devuelve lo justo
     * para pintar un pin y nada de personas. Ver CoberturaController.
     */
    Route::get('cobertura-free', CoberturaController::class);
    // Las reseñas de un negocio se ven sin sesión (la respuesta no expone
    // datos de contacto del reseñador).
    Route::post('reviews/business/by', [ResenasDeNegocioController::class, 'listReviewsByBusiness']);
});

/*
 * --- Los formularios de la web pública ---
 *
 * Van fuera del grupo de arriba porque su límite es otro: aquello son
 * lecturas de catálogo que la app dispara a decenas por pantalla, y esto es
 * una persona escribiendo una vez. Seis por minuto deja margen para
 * reintentar cuando falla la red y corta el envío automático.
 *
 * No exige token a propósito: quien escribe todavía no tiene cuenta, que es
 * justamente el punto. Las defensas están en el controlador.
 */
Route::middleware('throttle:6,1')->group(function () {
    Route::post('solicitudes-free', [LandingRequestController::class, 'store']);
});

// El formulario del visitante en la web: por IP y, para que nadie adivine códigos, por código.
Route::middleware('throttle:visitas-free')->prefix('visitas-free')->group(function () {
    Route::post('consultar', [RegistroDeVisitaController::class, 'consultar']);
    Route::post('registrar', [RegistroDeVisitaController::class, 'registrar']);
});

/*
 * --- Publicidad: la ve todo el mundo, con sesión y sin ella ---
 *
 * Va en la zona pública a propósito: exigir token dejaría sin banners
 * justamente a quien todavía no se ha registrado, que es el público al que más
 * interesa alcanzar. Cuando SÍ llega un token, el controlador lo aprovecha por
 * el guard `sanctum` para segmentar por rol y atribuir el evento.
 */
Route::middleware('throttle:300,1')->group(function () {
    Route::get('ads/banners', [AdsController::class, 'banners']);
    Route::get('ads/featured', [AdsController::class, 'featured']);
});

// Límite propio: con 300 por minuto se podían probar códigos de cupón hasta dar con uno.
Route::post('ads/coupons/validate', [AdsController::class, 'validateCoupon'])
    ->middleware('throttle:cupones');

Route::post('ads/banners/{id}/track', [AdsController::class, 'track'])
    ->middleware('throttle:anuncios-eventos');

/*
 * --- El PDF de un comprobante, por enlace firmado ---
 *
 * Sin token a proposito, y no por descuido: lo abre el navegador del telefono
 * o una pestana nueva del panel, y ninguno de los dos manda la cabecera de la
 * sesion. La llave es la firma, que caduca a la media hora y ampara un solo
 * comprobante; el JSON que la entrega SI exige sesion y comprueba que el
 * pedido sea de quien pregunta.
 *
 * `signed:relative` y no `signed`: detras del proxy del despliegue la peticion
 * puede llegarle a Laravel como http aunque el mundo la haya pedido por https,
 * y una firma que mira el dominio se daria por falsa justo ahi.
 */
Route::get('comprobantes/{id}/pdf', [ComprobanteDelPedidoController::class, 'pdf'])
    ->middleware(['signed:relative', 'throttle:30,1'])
    ->name('comprobantes.pdf');

// El recibo de administración, por lo mismo: lo abre el navegador del celular.
Route::get('recibos-del-conjunto/{id}/pdf', [RecaudoController::class, 'recibo'])
    ->middleware(['signed:relative', 'throttle:30,1'])->whereNumber('id')
    ->name('recibos-del-conjunto.pdf');

// --- Webhooks de terceros: sin token de usuario, protegidos por firma HMAC ---
Route::post('webhooks/bold', [BoldWebhookController::class, 'handle'])
    ->middleware('throttle:120,1');

/*
 * Lo que la app pregunta ANTES de iniciar sesión: si la plataforma está en
 * mantenimiento y si su versión sigue sirviendo.
 *
 * Público a propósito. Detrás del token, una app vieja que ya no puede
 * autenticarse tampoco podría enterarse de que tiene que actualizarse: se
 * quedaría en un error sin explicación. No devuelve nada sensible —dos banderas,
 * dos versiones y dos mensajes escritos para leerse en pantalla—.
 *
 * Con throttle alto: la app lo consulta al abrir y al volver del fondo, y en
 * producción muchos usuarios móviles comparten IP por el CGNAT del operador.
 */
Route::get('app/config', AppConfigController::class)
    ->middleware('throttle:600,1');

/*
 * Donde la app avisa de que se rompio.
 *
 * Publico porque puede reventar ANTES de iniciar sesion —resolviendo la sesion
 * guardada, que es justo uno de los sitios donde puede pasar—. El limite es
 * bajo a proposito: escribir sin autenticacion es superficie de ataque, y una
 * app que manda mas de veinte fallos por minuto no esta informando, esta en un
 * bucle.
 */
Route::post('app/errores', ErroresDeLaAppController::class)
    ->middleware('throttle:20,1');

/*
|--------------------------------------------------------------------------
| RUTAS AUTENTICADAS (auth:sanctum)
|--------------------------------------------------------------------------
| Todo endpoint nuevo se agrega AQUÍ por defecto. Solo se saca al bloque
| público con una razón explícita (y con throttle).
|
| audit.api registra cada escritura (POST/PUT/PATCH/DELETE) en
| storage/logs/audit-*.log con usuario, ruta, resultado e IP. Los cambios
| de datos además quedan en la tabla `audits` (auditoría de modelos).
|
| cuenta.habilitada rechaza (403, reason account_disabled) a quien tenga
| `user.state` = 0 y le borra el token: antes solo se miraba al iniciar sesión.
*/
Route::middleware(['auth:sanctum', 'cuenta.habilitada', 'audit.api'])->group(function () {
    /*
     * AYUDA: radicar un PQRS desde la app.
     *
     * Cae en la misma bandeja del panel, con su radicado y su plazo. Va con
     * tope de envíos porque manda a una cola de trabajo humana: cinco
     * reclamos en un minuto no son cinco problemas, son alguien golpeando el
     * botón.
     */
    Route::middleware('throttle:5,10')->post('/ayuda', [AyudaDesdeLaAppController::class, 'store']);
    Route::get('/ayuda', [AyudaDesdeLaAppController::class, 'index']);

    /*
     * SOS: el botón rojo del domiciliario y del tendero.
     *
     * TOPE ALTO Y NO BAJO, al revés que `/ayuda`. Ahí cinco envíos en un
     * minuto son alguien golpeando el botón; aquí son alguien asustado, y
     * contestarle «demasiados intentos» a quien está pidiendo auxilio es
     * exactamente el fallo que no se puede cometer. Las repeticiones no
     * ensucian nada: dentro de tres minutos el controlador devuelve la misma
     * alerta en vez de crear otra.
     */
    Route::middleware('throttle:30,1')->post('/sos', [SosController::class, 'lanzar']);
    Route::middleware('throttle:30,1')->patch('/sos/{id}', [SosController::class, 'afinar']);

    /* Los bancos de PSE. Sin esta lista el cliente no puede elegir el suyo, y
       sin banco elegido no hay cobro que abrir. */
    Route::get('/pse/bancos', [BancosPseController::class, 'index']);

    // Cualquier cuenta con sesión: la app lo pide al guardar una dirección dentro de un conjunto.
    Route::get('/complexes/{id}/towers', [ResidentialComplexController::class, 'towers'])->whereNumber('id');

    /* El trazo de la ruta. Pasa por aqui para que la clave de Google no
       viaje dentro de la app, donde cualquiera la saca. */
    Route::middleware('throttle:60,1')->get('/rutas', RutaDelPedidoController::class);

    // Auth
    Route::get('/profile', [AuthController::class, 'profile']);
    Route::post('/logout', [AuthController::class, 'logout']);

    /*
     * ENTRAR CON LA HUELLA.
     *
     * `habilitar` se llama con una sesion normal ya abierta —o sea despues de
     * escribir la contrasena— y devuelve el token que el telefono guarda en su
     * llavero, detras de la huella. `entrar` lo cambia por una sesion de
     * verdad. `olvidar` lo mata: es "saca mi cuenta de este telefono".
     *
     * Ese token NO sirve para nada mas, y quien lo impide es
     * `SoloParaCambiarPorSesion`, en el grupo `api` entero: Sanctum guarda las
     * habilidades pero no las aplica por su cuenta.
     */
    Route::post('/biometrico', [AccesoBiometricoController::class, 'habilitar']);
    Route::post('/biometrico/entrar', [AccesoBiometricoController::class, 'entrar']);
    Route::delete('/biometrico', [AccesoBiometricoController::class, 'olvidar']);

    /*
     * El teléfono se registra para poder recibir notificaciones.
     *
     * La app llama al POST al iniciar sesión y cada vez que el proveedor le rota
     * el token; al DELETE al cerrar sesión. Sin esto, el módulo de
     * Notificaciones resuelve segmentos y no le llega a nadie.
     */
    Route::post('devices', [DeviceTokenController::class, 'store']);
    Route::delete('devices', [DeviceTokenController::class, 'destroy']);

    /*
    |----------------------------------------------------------------------
    | Seguridad de la cuenta PROPIA: segundo factor y sesiones abiertas.
    |----------------------------------------------------------------------
    | Sin `modulo:` a propósito: no es una sección del panel, es la cuenta de
    | quien está entrando. No hay forma de tocar el segundo factor de otra
    | persona ni de ver sus sesiones, y eso es deliberado — quien administra
    | accesos reparte áreas, no factores de autenticación ajenos.
    |
    | El throttle es estricto: probar códigos de seis dígitos a ciegas es
    | justamente el ataque contra el que sirve el segundo factor.
    */
    Route::prefix('admin/security')->middleware('throttle:20,1')->group(function () {
        Route::get('/', [SeguridadApiController::class, 'estado']);

        Route::post('two-factor', [SeguridadApiController::class, 'iniciarDosFactores']);
        Route::post('two-factor/confirm', [SeguridadApiController::class, 'confirmarDosFactores']);
        Route::delete('two-factor', [SeguridadApiController::class, 'desactivarDosFactores']);
        Route::post('two-factor/recovery-codes', [SeguridadApiController::class, 'regenerarCodigos']);

        Route::delete('sessions/others', [SeguridadApiController::class, 'cerrarLasDemas']);
        // Las de un dispositivo de una vez: antes eran N peticiones y alguna podía fallar a medias.
        Route::post('sessions/cerrar-varias', [SeguridadApiController::class, 'cerrarVarias']);
        Route::delete('sessions/{id}', [SeguridadApiController::class, 'cerrarSesion']);
    });

    /*
     * Pagos (Bold): el usuario siempre está logueado cuando paga.
     * Antes eran públicos: cualquiera podía crear intents de pago.
     *
     * AQUÍ HABÍA DOS RUTAS QUE NO PODÍAN FUNCIONAR, y se retiraron:
     *
     *   POST /bold/payment → PaymentController::makePayment()
     *        Ese método NO EXISTE en el controlador —`makePayment` es de
     *        `BoldService`—, así que la ruta reventaba con un error fatal en
     *        cualquier llamada. No se rompió a nadie al quitarla: pasa de dar
     *        500 a dar 404, que es lo que siempre debió dar.
     *
     *   POST /bold/intent → PaymentController::createIntent()
     *        El método sí existe, pero NO es un manejador de ruta: recibe
     *        `OrdersSales $order` y la URL no lleva parámetro, así que Laravel
     *        le inyectaba un modelo VACÍO. Habría creado una intención de pago
     *        con orden nula y montos en cero, o reventado en `$order->buyer`.
     *
     * Las dos son internas: `OrderController::store` las llama con sus
     * argumentos, que es como están escritas. Exponerlas como endpoint fue un
     * descuido, y nadie las llamaba —ni la app, ni los paneles, ni las pruebas.
     *
     * `status/{ref}` sí es un manejador de verdad y se queda.
     */
    Route::prefix('bold')->group(function () {
        Route::get('/status/{ref}', [PaymentController::class, 'checkStatus']);
    });
    // Alias estilo dev97 que usa la app (GET /payment/status?referenceId=)
    Route::get('payment/status', [PaymentController::class, 'checkStatusByReference']);

    Route::prefix('users')->group(function () {
        /*
         * La campana. Los métodos existían comentados y sin ruta, así que la
         * tabla `notifications` llevaba desde el principio sin usar. Siempre
         * del usuario en sesión: no reciben `user_id`.
         */
        Route::get('/notifications', [NotificacionesController::class, 'getNotifications']);
        Route::put('/notifications/read', [NotificacionesController::class, 'markNotificationAsRead']);
        Route::put('/notifications/read-all', [NotificacionesController::class, 'markAllNotificationsAsRead']);

        /*
         * AQUI ESTABA `GET /v1/users`, y lo que devolvia era el listado del
         * personal --`where('rol', 4)`-- con nombre, CORREO, telefono y
         * direccion de cada uno, dentro de un grupo cuyo unico guardia es
         * `auth:sanctum`. Es decir: a cualquiera con sesion. Medido contra la
         * respuesta real, un COMPRADOR recibia 200 y dieciseis filas.
         *
         * Y no la llamaba nadie. Dos buscadores independientes, cada uno con
         * su grupo de control: `scripts/rutas_sin_llamada_http.py` no la ve
         * como camino en ninguno de los cuatro clientes, y
         * `scripts/rutas_sin_llamante.py` no la encuentra en ninguna version
         * publicada --1.0.0 a 1.0.12-- ni en los 202 commits de la historia
         * de la app. Lo que los clientes llaman es `/admin/users`, que esta
         * detras de `modulo:usuarios`, mas `/users/notifications`,
         * `/users/password` y `/users/update`.
         *
         * Figuro viva un tiempo por un falso positivo: el detector buscaba
         * `users` como subcadena y eso sale en `/admin/users` y en la clave
         * de cache `useQuery(["users"])`. Un falso positivo en un detector de
         * codigo muerto no da error: deja la ruta viva.
         */
        // Detalle usuario
        // Actualizar el perfil propio (solo datos de contacto)
        Route::put('/update', [UserController::class, 'update']);
        // Cambiar la contraseña propia (exige la actual)
        Route::put('/password', [UserController::class, 'updatePassword'])
            ->middleware('throttle:5,1');
        // Eliminar usuario
        Route::delete('/delete', [UserController::class, 'desactivate']);
        // Direcciones
        Route::post('/addresses', [DireccionesController::class, 'getAddresses'])->middleware('sesion:cuenta,rechazar,user_id');
        Route::post('/addresses/add', [DireccionesController::class, 'addAddress'])->middleware('sesion:cuenta,rechazar,user_id');
        Route::post('/addresses/{id}/principal', [DireccionesController::class, 'ponerPrincipal'])
            ->whereNumber('id')->middleware('throttle:20,1');
        // La comprobación de que la dirección es de quien pide va dentro del
        // controlador: el identificador solo no basta para autorizar.
        Route::delete('/addresses/{id}', [DireccionesController::class, 'deleteAddress'])->middleware('sesion:cuenta,rechazar,user_id');
        // Perfil buyer
    });

    // Productos tendero
    Route::prefix('product')->group(function () {
        // Formulario dinámico: campos y categorías según el tipo del negocio
        Route::get('schema', [EsquemaDeProductoController::class, 'schema'])->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:productos', 'sesion:negocio,ajeno,business_id']);
        Route::post('index', [ProductController::class, 'index'])->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:productos', 'sesion:negocio,rechazar,business_id']);
        Route::post('create', [ProductController::class, 'store'])->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:productos', 'sesion:negocio,rechazar,business_id']);
        Route::post('topProductsBusiness', [DestacadosDeProductoController::class, 'mostPopularProducts'])->middleware('sesion:negocio,rechazar,business_id');
    });

    /*
     * LAS CATEGORIAS SON DE LA PLATAFORMA, NO DE UNA TIENDA.
     *
     * Escribirlas estaba abierto a cualquier sesion: con la cuenta de un
     * comprador se creaban, renombraban y BORRABAN las categorias con las que
     * se organiza el catalogo de todos los negocios. Borrar una deja sin
     * seccion a los productos que colgaban de ella.
     *
     * Leerlas se deja como estaba: la app las necesita para pintar el
     * formulario de un producto, y no dicen nada de nadie.
     */
    Route::prefix('categories')->group(function () {
        Route::middleware('admin')->group(function () {
            Route::post('/create', [CategoryController::class, 'store']);
            Route::put('/update', [CategoryController::class, 'update']);
            Route::delete('/delete', [CategoryController::class, 'destroy']);
        });
    });

    /*
     * De `categories-business` solo queda la lectura.
     *
     * Las cuatro escrituras —crear, renombrar, borrar y ver una— se
     * retiraron el 11 de noviembre de 2026: ningun cliente las llamaba, ni
     * en su codigo de hoy ni en los 202 commits de la historia de la app.
     * El grupo `admin` que las envolvia se fue con ellas, porque un grupo de
     * middleware sin rutas dentro no protege nada.
     */
    Route::prefix('categories-business')->group(function () {
        Route::get('index', [CategoryBusinessController::class, 'index']);
    });

    // Ordenes
    Route::prefix('orders')->group(function () {
        Route::post('user', [ConsultaDePedidosController::class, 'ordersUser'])->middleware('sesion:cuenta,rechazar,user_id'); // Usuario comprador
        Route::post('business', [ConsultaDePedidosController::class, 'ordersBusiness'])->middleware('sesion:negocio,rechazar,business_id'); // Tendero / negocio
        Route::post('IncomeBusiness', [ConsultaDePedidosController::class, 'incomeBusiness'])->middleware('sesion:negocio,rechazar,business_id'); // Tendero / negocio
        Route::post('orders', [OrderController::class, 'store'])->middleware('sesion:cuenta,rechazar,user_id')->middleware('idempotente'); // Crear orden

        /*
         * Cuanto costaria este carrito, sin crear nada.
         *
         * El carrito sumaba precios y anadia la tarifa por su cuenta. Con el
         * descuento por promociones eso ya no se puede: depende de que
         * promociones estan vigentes y cual rebaja mas, que solo sabe el
         * servidor. Devuelve el mismo desglose que se congela al pedir.
         */
        Route::post('cotizar', [CotizacionController::class, 'cotizar']);
        Route::put('update', [OrderController::class, 'updateStatus']); // Crear orden
        // Cancelar es del comprador dueño del pedido y solo antes de que la
        // tienda lo acepte; la comprobación va dentro del controlador.
        Route::put('{id}/cancel', [OrderController::class, 'cancel']);
        Route::post('geolocation', [GeolocalizacionDePedidoController::class, 'storeGeolocation'])->middleware('sesion:ficha,rechazar,domiciliary_id');
        Route::get('geolocation/latest', [ConsultaDePedidosController::class, 'latest']);

        /*
         * EL COMPROBANTE DE MI PEDIDO.
         *
         * El comprador no tenia ningun papel de su compra: el comprobante se
         * emitia al entregar y se quedaba donde solo entra la administracion.
         * El pedido se resuelve contra el comprador de la SESION, nunca contra
         * un identificador del cuerpo.
         */
        Route::get('{id}/comprobante', [ComprobanteDelPedidoController::class, 'mio']);
        // El PIN de entrega que el comprador le dice al domiciliario.
        Route::get('{id}/pin', [PinDeEntregaController::class, 'delComprador']);
    });

    Route::get('paymentMethods', [MediosDePagoController::class, 'paymentMethods']); // Listar metodos de pago

    // Chat
    Route::prefix('chats')->group(function () {
        Route::post('/user-chats', [ChatController::class, 'getUserChats'])->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:chats', 'sesion:cuenta,rechazar,user_id']); // listar chats de un user
        Route::post('/messages', [ChatController::class, 'getMessages'])->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:chats', 'sesion:cuenta,rechazar,user_id']);   // listar mensajes
        Route::post('/updateMessage', [ChatController::class, 'updateMessage'])->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:chats']); // Actualizar mensaje estado
        Route::post('/send-message', [ChatController::class, 'sendMessage'])->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:chats', 'sesion:cuenta,rechazar,user_id']); // enviar mensaje
        Route::post('/{chat}/entregado', [RecibosDelChatController::class, 'entregado'])->whereNumber('chat')->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:chats']);
        Route::post('/{chat}/leido', [RecibosDelChatController::class, 'leido'])->whereNumber('chat')->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:chats']);
    });

    // Lo que el comprador tiene por pagar o por contestar, para su inicio.
    Route::get('preordenes/pendientes', [PreordenesPendientesController::class, 'delComprador']);

    // Negocios
    Route::prefix('businesses')->group(function () {
        Route::get('index', [ConsultaDeNegociosController::class, 'index'])->middleware('sesion:cuenta,invitado,user_id');
        Route::get('top-businesses', [ConsultaDeNegociosController::class, 'indexByQualification'])->middleware('sesion:cuenta,invitado,user_id');
        // Dar de alta un aliado es una operacion del equipo: implica
        // contrato y verificacion, no un formulario abierto a cualquiera.
        Route::post('store', [BusinessController::class, 'store'])->middleware('admin');
        Route::post('show', [ConsultaDeNegociosController::class, 'show'])->middleware('sesion:cuenta,invitado,user_id');
        // Para ofrecer horas de entrega que la tienda sí atiende, no una ventana fija.
        Route::get('{id}/horario', [HorarioDelNegocioController::class, 'verDelComprador'])
            ->whereNumber('id')->middleware('sesion:cuenta,invitado,user_id');
        Route::put('update', [BusinessController::class, 'update'])->middleware('sesion:negocio,rechazar,busines_id');
        Route::prefix('affiliations')->group(function () {
            Route::post('/AfiliationUser', [AffiliationController::class, 'AfiliationUser'])->middleware('sesion:cuenta,ajeno,user_id');
            // El administrador entra como la tienda, solo si el dueño le dio «Clientes».
            Route::post('/getAffiliatedUsers', [AffiliationController::class, 'getAffiliatedUsers'])->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:clientes', 'sesion:negocio,rechazar,busines_id']);
            Route::post('/DesafiliationUser', [AffiliationController::class, 'DesafiliationUser'])->middleware('sesion:cuenta,ajeno,user_id');
            Route::post('toggleBusinesses', [AffiliationController::class, 'toggle'])->middleware(['como-la-tienda', 'clave.propia', 'permiso-tienda:clientes', 'sesion:negocio,rechazar,busines_id']);
            /*
             * Buscar a una persona por su telefono es cosa de quien puede
             * afiliarla: el tendero. Estaba abierto a cualquier cuenta
             * autenticada --tambien a un comprador-- y probando numeros se
             * sacaban datos de gente que no es cliente de nadie.
             *
             * El middleware `negocio` no pisa nada aca: esta ruta no recibe
             * `busines_id`, asi que solo hace de puerta.
             */
            Route::get('searchBusinesses', [AffiliationController::class, 'searchBuyerByPhone'])
                ->middleware(['negocio', 'clave.propia', 'permiso-tienda:clientes']);
        });
    });

    // El residente contesta si deja entrar a quien está en la portería.
    Route::get('porteria/visitas', [VisitasPorAutorizarController::class, 'pendientes']);
    Route::post('porteria/visitas/{id}/respuesta', [VisitasPorAutorizarController::class, 'responder'])
        ->whereNumber('id')
        ->middleware('throttle:30,1');

    // El residente invita con un enlace que él mismo comparte.
    Route::get('porteria/invitaciones', [InvitacionesDeVisitaController::class, 'index']);
    Route::post('porteria/invitaciones', [InvitacionesDeVisitaController::class, 'store'])->middleware('throttle:20,1');
    Route::post('porteria/invitaciones/{id}/anular', [InvitacionesDeVisitaController::class, 'anular'])->whereNumber('id');

    // Lo que el vecino ve de su conjunto. `vive.aqui` exige residencia confirmada y el módulo prendido.
    Route::get('mi-conjunto', [MiConjuntoDelVecinoController::class, 'index']);
    Route::prefix('mi-conjunto')->controller(MiConjuntoDelVecinoController::class)->group(function () {
        Route::get('paquetes', 'paquetes')->middleware('vive.aqui:paquetes');
        Route::get('comunicados', 'comunicados')->middleware('vive.aqui:cartelera');
        Route::get('zonas', 'zonas')->middleware('vive.aqui:zonas');
        Route::get('zonas/{id}/horas', 'horas')->middleware('vive.aqui:zonas')->whereNumber('id');
        Route::get('reservas', 'reservas')->middleware('vive.aqui:zonas');
        Route::post('reservas', 'pedir')->middleware(['vive.aqui:zonas', 'throttle:20,1']);
        Route::post('reservas/{id}/cancelar', 'cancelar')->middleware('vive.aqui:zonas')->whereNumber('id');
    });
    Route::prefix('mi-conjunto/casos')->middleware('vive.aqui:pqrs')->controller(CasosDelVecinoController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store')->middleware('throttle:5,10');
        Route::get('{id}', 'show')->whereNumber('id');
        Route::post('{id}/mensajes', 'responder')->middleware('throttle:20,1')->whereNumber('id');
    });
    Route::prefix('mi-conjunto/mudanzas')->middleware('vive.aqui:mudanzas')->controller(MudanzasDelVecinoController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('turnos', 'turnos');
        Route::post('/', 'store')->middleware('throttle:20,1');
        Route::post('{id}/cancelar', 'cancelar')->whereNumber('id');
    });
    Route::prefix('mi-conjunto/convivencia')->middleware('vive.aqui:convivencia')->controller(ConvivenciaDelVecinoController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show')->whereNumber('id');
        Route::post('{id}/mensajes', 'responder')->middleware('throttle:20,1')->whereNumber('id');
        Route::post('{id}/apelar', 'apelar')->middleware('throttle:10,1')->whereNumber('id');
    });
    Route::get('mi-conjunto/cartera', [CarteraDelVecinoController::class, 'show'])->middleware('vive.aqui:cartera');
    Route::prefix('mi-conjunto/recaudo')->middleware('vive.aqui:recaudo')->controller(RecaudoDelVecinoController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store')->middleware('throttle:10,1');
    });
    Route::prefix('mi-conjunto/asambleas')->middleware('vive.aqui:asamblea')->controller(AsambleasDelVecinoController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show')->whereNumber('id');
        Route::post('{id}/asistencia', 'asistencia')->whereNumber('id');
        Route::post('{id}/llegada', 'llegar')->whereNumber('id');
        Route::post('{id}/poder', 'darPoder')->middleware('throttle:10,1')->whereNumber('id');
        Route::post('{id}/poder/retirar', 'retirarPoder')->whereNumber('id');
        Route::post('{id}/votaciones/{votacion}/voto', 'votar')->middleware('throttle:30,1')->whereNumber(['id', 'votacion']);
    });
    Route::get('mi-conjunto/cuentas', [CuentasDelVecinoController::class, 'index'])->middleware('vive.aqui:contabilidad');
    Route::prefix('mi-conjunto/censo')->middleware('vive.aqui:censo')->controller(CensoDelVecinoController::class)->group(function () {
        Route::get('/', 'show');
        Route::put('/', 'guardar')->middleware('throttle:20,1');
    });

    // El crédito que las tiendas le dieron a quien pregunta.
    Route::get('creditos', [MiCreditoController::class, 'index']);
    Route::get('creditos/tienda/{negocioId}', [MiCreditoController::class, 'enTienda'])->whereNumber('negocioId');
    // Su saldo a favor por devoluciones, tienda por tienda; se usa al pagar en esa tienda.
    Route::get('saldo-a-favor', [MiSaldoAFavorController::class, 'index']);
    Route::get('saldo-a-favor/tienda/{negocioId}', [MiSaldoAFavorController::class, 'enTienda'])->whereNumber('negocioId');

    // ADR-011: sin `negocio` ni `como-la-tienda`, porque compra el empleado y no la tienda.
    Route::prefix('mi-tienda')->middleware('clave.propia')->controller(CompraDelEmpleadoController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('{negocio}/catalogo', 'catalogo')->whereNumber('negocio');
        Route::post('{negocio}/cotizar', 'cotizar')->whereNumber('negocio');
        Route::post('{negocio}/pedidos', 'pedir')->whereNumber('negocio')->middleware('idempotente');
        Route::get('{negocio}/pedidos', 'compras')->whereNumber('negocio');
    });

    Route::prefix('favorites')->group(function () {
        Route::post('toggle', [FavoriteController::class, 'toggleFavorite'])->middleware('sesion:cuenta,rechazar,user_id');
        Route::post('index', [FavoriteController::class, 'myFavorites'])->middleware('sesion:cuenta,rechazar,user_id');
    });

    // «Veci invita Veci» (P14): el usuario ve su código y su progreso de metas.
    Route::get('referidos/mio', [ReferidosController::class, 'mio']);

    /*
     * PANEL DE ALIADOS: el inversionista (rol 7).
     *
     * Puerta propia (`inversionista`), aparte de `negocio` y `conjunto`: mira
     * la plataforma entera y solo en cifras agregadas. Sin nombres, teléfonos
     * ni pedidos sueltos: ver `App\Services\Inversionista`.
     *
     * Queda sujeta al modo de mantenimiento como las otras dos secciones del
     * panel (`AppEnMantenimiento` no la exime).
     *
     * Un endpoint por módulo del menú, todos con los mismos filtros, más las
     * opciones de la barra de filtros y la descarga del informe.
     */
    Route::prefix('inversionista')->middleware('inversionista')->group(function () {
        Route::get('me', [TableroDelInversionistaController::class, 'mio']);
        Route::get('opciones', [TableroDelInversionistaController::class, 'opciones']);
        Route::get('resumen', [TableroDelInversionistaController::class, 'resumen']);
        Route::get('negocios', [TableroDelInversionistaController::class, 'negocios']);
        Route::get('expansion', [TableroDelInversionistaController::class, 'expansion']);
        Route::get('usuarios', [TableroDelInversionistaController::class, 'usuarios']);
        Route::get('operacion', [TableroDelInversionistaController::class, 'operacion']);
        Route::get('ingresos', [TableroDelInversionistaController::class, 'ingresos']);
        // El informe arma los seis módulos de una vez: va con freno, como las
        // otras descargas.
        Route::get('informe', [TableroDelInversionistaController::class, 'informe'])->middleware('throttle:10,1');
    });

    /*
     * PANEL DE ALIADOS: dueños de conjunto y celadores.
     *
     * Puerta propia (`conjunto`) y no `admin`: son dos edificios distintos.
     * El middleware deja el conjunto de quien pide en la petición, así que
     * ningún controlador de acá tiene que acordarse de acotar leyendo un
     * parámetro — que es justo como se filtran los datos de otro sin querer.
     */
    Route::prefix('conjunto')->middleware(['conjunto', 'clave.propia'])->group(function () {
        Route::get('me', [MiConjuntoController::class, 'mio']);

        // El tablero lo ven los dos: el celador también necesita saber cuánto
        // movimiento lleva el turno.
        Route::get('resumen', [ResumenDelConjuntoController::class, 'resumen']);

        /*
         * Los reportes son del ADMINISTRADOR. Un celador tiene delante a quien
         * entra; no le corresponde el histórico del edificio ni con qué
         * frecuencia pide cada torre.
         */
        Route::get('reportes', [ResumenDelConjuntoController::class, 'reporte'])
            ->middleware('conjunto:dueno');
        Route::get('reportes/excel', [ResumenDelConjuntoController::class, 'excel'])
            ->middleware('conjunto:dueno');
        Route::get('reportes/pdf', [ResumenDelConjuntoController::class, 'pdf'])
            ->middleware(['conjunto:dueno', 'throttle:10,1']);

        // Con límite propio: una portería real verifica unas pocas personas
        // por minuto, y sin tope se podían probar cédulas en serie. Dos topes:
        // por celador y por CONJUNTO (`porteria-conjunto`, en AppServiceProvider),
        // para que repartir el intento entre varias cuentas no lo multiplique.
        Route::post('porteria/verificar', [PorteriaController::class, 'verificar'])
            ->middleware(['throttle:40,1', 'throttle:porteria-conjunto', 'en.turno']);
        Route::get('porteria/entradas', [PorteriaController::class, 'entradas']);

        /*
         * CONTROL DE ACCESO DE QUIEN NO ES USUARIO DE LA PLATAFORMA.
         *
         * Visitas, personal de servicio y domicilios de otras plataformas. No
         * se crea ninguna cuenta: quien viene hoy a ver a su hermana no tiene
         * por que ser usuario de VeciPa'Ya. Sus datos viven en la entrada, que
         * es el hecho que importa.
         *
         * Las registra el CELADOR, que es quien esta en la puerta, asi que no
         * llevan `conjunto:dueno`.
         */
        Route::post('porteria/visitantes', [VisitantesController::class, 'registrar'])->middleware('en.turno');
        Route::put('porteria/entradas/{id}/salida', [VisitantesController::class, 'salida'])->middleware('en.turno');
        Route::get('porteria/adentro', [VisitantesController::class, 'adentro']);
        Route::post('porteria/invitados', [InvitacionesController::class, 'buscar'])->middleware(['throttle:40,1', 'en.turno']);
        Route::get('invitaciones', [InvitacionesController::class, 'index'])->middleware('conjunto:dueno');
        Route::get('invitaciones/excel', [InvitacionesController::class, 'excel'])->middleware(['conjunto:dueno', 'throttle:20,1']);
        Route::get('invitaciones/{id}', [InvitacionesController::class, 'show'])->middleware('conjunto:dueno')->whereNumber('id');

        // Opcional para el celador en turno: ahorra el citófono cuando el residente tiene la app.
        Route::post('porteria/autorizaciones', [AutorizacionesController::class, 'pedir'])
            ->middleware(['throttle:30,1', 'en.turno']);
        Route::get('porteria/autorizaciones/{id}', [AutorizacionesController::class, 'ver'])
            ->whereNumber('id');

        // Los celadores los administra el dueño, no el equipo interno: es
        // quien sabe quién trabaja en su portería.
        Route::get('residentes', [ResidentesController::class, 'residentes'])
            ->middleware('conjunto:dueno');
        // El detalle: quienes son, no cuantos. Sin correo ni telefono.
        Route::get('residentes/detalle', [ResidentesController::class, 'residentesDetalle'])
            ->middleware('conjunto:dueno');
        // Solo el administrador confirma quién vive: con eso el vecino autoriza visitas.
        Route::get('residentes/por-confirmar', [ResidenciasController::class, 'porConfirmar'])
            ->middleware('conjunto:dueno');
        Route::post('residentes/{id}/confirmar', [ResidenciasController::class, 'confirmar'])
            ->middleware(['conjunto:dueno', 'throttle:60,1'])->whereNumber('id');
        Route::post('residentes/{id}/rechazar', [ResidenciasController::class, 'rechazar'])
            ->middleware(['conjunto:dueno', 'throttle:60,1'])->whereNumber('id');

        // La ficha del conjunto y su foto: del administrador.
        Route::put('perfil', [MiConjuntoController::class, 'actualizar'])
            ->middleware('conjunto:dueno');
        Route::post('perfil/foto', [MiConjuntoController::class, 'subirFoto'])
            ->middleware('conjunto:dueno');
        // Las torres y los apartamentos no se cambian desde aquí: se PIDEN.
        // Radica un PQRS de petición y deja la solicitud «en revisión».
        Route::get('perfil/cambio-de-forma', [SolicitudDeCambioController::class, 'ultima'])
            ->middleware('conjunto:dueno');
        Route::post('perfil/cambio-de-forma', [SolicitudDeCambioController::class, 'solicitar'])
            ->middleware(['conjunto:dueno', 'throttle:5,10']);

        Route::get('celadores', [CeladoresController::class, 'celadores'])
            ->middleware('conjunto:dueno');
        Route::post('celadores', [CeladoresController::class, 'crearCelador'])
            ->middleware('conjunto:dueno');
        Route::put('celadores/{id}', [CeladoresController::class, 'cambiarCelador'])
            ->middleware('conjunto:dueno');
        // Lo que hizo un celador: entradas, salidas, turnos, alta y bajas.
        Route::get('celadores/{id}/historial', [CeladoresController::class, 'historial'])
            ->middleware('conjunto:dueno')->whereNumber('id');

        /*
         * LOS TURNOS. El celador abre y cierra el suyo (uno abierto como
         * mucho); el administrador ve quién está en la puerta y los turnos
         * recientes.
         */
        Route::get('turno', [TurnosController::class, 'mio']);
        Route::post('turno/iniciar', [TurnosController::class, 'iniciar'])->middleware('throttle:20,1');
        Route::post('turno/terminar', [TurnosController::class, 'terminar'])->middleware('throttle:20,1');
        Route::get('turnos', [TurnosController::class, 'index'])
            ->middleware('conjunto:dueno');

        // Cartelera: publica el administrador; el tope diario lo pone Ajustes.
        Route::get('cartelera', [CarteleraController::class, 'index'])->middleware(['modulo.conjunto:cartelera', 'conjunto:dueno']);
        Route::post('cartelera', [CarteleraController::class, 'publicar'])->middleware(['modulo.conjunto:cartelera', 'conjunto:dueno', 'throttle:10,1']);
        Route::post('cartelera/{id}/retirar', [CarteleraController::class, 'retirar'])->middleware(['modulo.conjunto:cartelera', 'conjunto:dueno'])->whereNumber('id');
        Route::put('cartelera/{id}', [CarteleraController::class, 'editar'])->middleware(['modulo.conjunto:cartelera', 'conjunto:dueno', 'throttle:20,1'])->whereNumber('id');

        Route::prefix('cartelera/programados')->middleware(['modulo.conjunto:cartelera', 'conjunto:dueno'])->controller(AvisosProgramadosController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'programar')->middleware('throttle:30,1');
            Route::put('{id}', 'cambiar')->whereNumber('id');
            Route::post('{id}/pausar', 'pausar')->whereNumber('id');
            Route::post('{id}/reanudar', 'reanudar')->whereNumber('id');
            Route::post('{id}/cancelar', 'cancelar')->whereNumber('id');
        });

        // Lo que cada conjunto ajusta: horario de avisos y alertas.
        Route::prefix('configuracion')->middleware('conjunto:dueno')->controller(ConfiguracionController::class)->group(function () {
            Route::get('/', 'show');
            Route::put('horario', 'horario');
            Route::put('alertas/{alerta}', 'alerta')->whereIn('alerta', array_keys(AlertasDelConjunto::CATALOGO));
        });

        // Paquetes: el celador los mueve con el turno abierto, igual que la portería.
        Route::get('paquetes', [PaquetesController::class, 'index'])->middleware('modulo.conjunto:paquetes');
        Route::post('paquetes', [PaquetesController::class, 'registrar'])->middleware(['modulo.conjunto:paquetes', 'en.turno', 'throttle:60,1']);
        Route::post('paquetes/{id}/entregar', [PaquetesController::class, 'entregar'])->middleware(['modulo.conjunto:paquetes', 'en.turno'])->whereNumber('id');
        Route::post('paquetes/{id}/devolver', [PaquetesController::class, 'devolver'])->middleware(['modulo.conjunto:paquetes', 'en.turno'])->whereNumber('id');

        // Zonas comunes: el celador ve las reservas de hoy; el resto es del administrador.
        Route::get('zonas/reservas', [ZonasController::class, 'reservas'])->middleware('modulo.conjunto:zonas');
        Route::get('zonas', [ZonasController::class, 'index'])->middleware(['modulo.conjunto:zonas', 'conjunto:dueno']);
        Route::post('zonas', [ZonasController::class, 'crear'])->middleware(['modulo.conjunto:zonas', 'conjunto:dueno']);
        Route::put('zonas/{id}', [ZonasController::class, 'editar'])->middleware(['modulo.conjunto:zonas', 'conjunto:dueno'])->whereNumber('id');
        Route::post('zonas/reservas', [ZonasController::class, 'reservar'])->middleware(['modulo.conjunto:zonas', 'conjunto:dueno', 'throttle:30,1']);
        Route::post('zonas/reservas/{id}/cancelar', [ZonasController::class, 'cancelar'])->middleware(['modulo.conjunto:zonas', 'conjunto:dueno'])->whereNumber('id');
        Route::post('zonas/reservas/{id}/aprobar', [ZonasController::class, 'aprobar'])->middleware(['modulo.conjunto:zonas', 'conjunto:dueno'])->whereNumber('id');
        Route::post('zonas/reservas/{id}/rechazar', [ZonasController::class, 'rechazar'])->middleware(['modulo.conjunto:zonas', 'conjunto:dueno'])->whereNumber('id');

        // PQRS de los vecinos: solo la administración.
        Route::prefix('casos')->middleware(['modulo.conjunto:pqrs', 'conjunto:dueno'])->controller(CasosController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('{id}', 'show')->whereNumber('id');
            Route::post('{id}/responder', 'responder')->middleware('throttle:30,1')->whereNumber('id');
            Route::post('{id}/estado', 'estado')->whereNumber('id');
        });

        // Mudanzas: el celador ve las de hoy; el resto es del administrador.
        Route::get('mudanzas', [MudanzasController::class, 'index'])->middleware('modulo.conjunto:mudanzas');
        Route::prefix('mudanzas')->middleware(['modulo.conjunto:mudanzas', 'conjunto:dueno'])->controller(MudanzasController::class)->group(function () {
            Route::get('ajustes', 'ajustes');
            Route::put('ajustes', 'guardarAjustes');
            Route::get('turnos', 'turnos');
            Route::post('/', 'programar')->middleware('throttle:30,1');
            Route::post('{id}/aprobar', 'aprobar')->whereNumber('id');
            Route::post('{id}/rechazar', 'rechazar')->whereNumber('id');
            Route::post('{id}/cancelar', 'cancelar')->whereNumber('id');
        });

        // Sin exigir el censo: las visitas con vehículo se reconocen en todos los conjuntos.
        Route::get('porteria/placa', [CensoController::class, 'placa'])->middleware(['throttle:40,1', 'en.turno']);
        Route::get('censo', [CensoController::class, 'index'])->middleware(['modulo.conjunto:censo', 'conjunto:dueno']);
        Route::put('censo/ajustes', [CensoController::class, 'ajustes'])->middleware(['modulo.conjunto:censo', 'conjunto:dueno']);
        Route::post('censo/{id}/revisar', [CensoController::class, 'revisar'])->middleware(['modulo.conjunto:censo', 'conjunto:dueno', 'throttle:60,1'])->whereNumber('id');

        // Convivencia y cartera: solo la administración. El celador no llega a ninguna de las dos.
        Route::prefix('convivencia')->middleware(['modulo.conjunto:convivencia', 'conjunto:dueno'])->controller(ConvivenciaController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'registrar')->middleware('throttle:20,1');
            Route::get('{id}', 'show')->whereNumber('id');
            Route::post('{id}/mensajes', 'escribir')->middleware('throttle:30,1')->whereNumber('id');
            Route::post('{id}/cerrar', 'cerrar')->whereNumber('id');
            Route::post('{id}/anular', 'anular')->whereNumber('id');
        });
        Route::prefix('convivencia')->middleware(['modulo.conjunto:convivencia', 'conjunto:dueno'])->controller(MultasController::class)->group(function () {
            Route::get('multas/ajustes', 'ajustes');
            Route::put('multas/ajustes', 'guardarAjustes');
            Route::post('{id}/multa/advertir', 'advertir')->middleware('throttle:20,1')->whereNumber('id');
            Route::post('{id}/multa', 'imponer')->middleware('throttle:20,1')->whereNumber('id');
            Route::post('{id}/multa/resolver', 'resolver')->middleware('throttle:20,1')->whereNumber('id');
            Route::post('{id}/multa/anular', 'anular')->middleware('throttle:20,1')->whereNumber('id');
        });
        Route::prefix('cuotas')->middleware(['modulo.conjunto:recaudo', 'conjunto:dueno'])->controller(CuotasController::class)->group(function () {
            Route::get('/', 'index');
            Route::put('/', 'guardar')->middleware('throttle:30,1');
            Route::put('mora', 'mora')->middleware('throttle:30,1');
            Route::put('tasas', 'tasa')->middleware('throttle:30,1');
            Route::get('apartamentos', 'apartamentos');
            Route::put('apartamentos', 'apartamento')->middleware('throttle:120,1');
            Route::post('fijos', 'agregarFijo')->middleware('throttle:120,1');
            Route::post('fijos/{id}/quitar', 'quitarFijo')->whereNumber('id');
            Route::post('cobros', 'cobrar')->middleware('throttle:10,1');
            Route::post('cobros/{id}/anular', 'anularElMes')->middleware('throttle:10,1')->whereNumber('id');
            Route::post('cargos/{id}/anular', 'anular')->middleware('throttle:60,1')->whereNumber('id');
        });
        Route::prefix('cartera')->middleware(['modulo.conjunto:cartera', 'conjunto:dueno'])->controller(CarteraController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('plantilla', 'plantilla');
            Route::post('/', 'subir')->middleware('throttle:10,1');
            Route::get('cargas/{id}', 'carga')->whereNumber('id');
            Route::get('cargas/{id}/por-corregir', 'porCorregir')->whereNumber('id');
            Route::post('renglones', 'agregar')->middleware('throttle:120,1');
            Route::put('renglones/{id}', 'corregir')->middleware('throttle:120,1')->whereNumber('id');
            Route::post('renglones/{id}/quitar', 'quitar')->whereNumber('id');
            Route::get('cortes', 'cortes');
            Route::post('cortes', 'empezarCorte')->middleware('throttle:20,1');
            Route::post('cortes/{id}/usar', 'usarCorte')->whereNumber('id');
            Route::put('ajustes', 'ajustes');
            Route::delete('/', 'retirar');
        });
        Route::prefix('coeficientes')->middleware(['modulo.conjunto:asamblea,recaudo', 'conjunto:dueno'])->controller(CoeficientesController::class)->group(function () {
            Route::get('/', 'index');
            Route::put('/', 'poner');
            Route::get('plantilla', 'plantilla');
            Route::post('cargas', 'subir')->middleware('throttle:10,1');
            Route::get('cargas/{id}/por-corregir', 'porCorregir')->whereNumber('id');
        });
        Route::prefix('asambleas')->middleware(['modulo.conjunto:asamblea', 'conjunto:dueno'])->controller(AsambleasController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'citar')->middleware('throttle:10,1');
            Route::put('ajustes', 'ajustes');
            Route::get('{id}', 'show')->whereNumber('id');
            Route::put('{id}', 'cambiar')->whereNumber('id');
            Route::post('{id}/documentos', 'documentos')->middleware('throttle:10,1')->whereNumber('id');
            Route::post('{id}/cancelar', 'cancelar')->whereNumber('id');
            Route::post('{id}/empezar', 'empezar')->whereNumber('id');
            Route::post('{id}/terminar', 'terminar')->whereNumber('id');
            Route::get('{id}/apartamentos', 'apartamentos')->whereNumber('id');
            Route::post('{id}/asistencia', 'asistencia')->whereNumber('id');
            Route::post('{id}/poderes/{poder}', 'poder')->whereNumber(['id', 'poder']);
            Route::post('{id}/votaciones', 'crearVotacion')->whereNumber('id');
            Route::put('{id}/votaciones/{votacion}', 'corregirVotacion')->whereNumber(['id', 'votacion']);
            Route::post('{id}/votaciones/{votacion}/abrir', 'abrirVotacion')->whereNumber(['id', 'votacion']);
            Route::post('{id}/votaciones/{votacion}/cerrar', 'cerrarVotacion')->whereNumber(['id', 'votacion']);
            Route::post('{id}/votaciones/{votacion}/anular', 'anularVotacion')->whereNumber(['id', 'votacion']);
            Route::post('{id}/votaciones/{votacion}/votos', 'anotarVoto')->whereNumber(['id', 'votacion']);
            Route::get('{id}/acta', 'borradorDelActa')->middleware('throttle:10,1')->whereNumber('id');
            Route::post('{id}/acta', 'publicarActa')->middleware('throttle:10,1')->whereNumber('id');
        });
        Route::prefix('contabilidad')->middleware(['modulo.conjunto:contabilidad', 'conjunto:dueno'])->controller(ContabilidadController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'anotar')->middleware('throttle:60,1');
            Route::put('ajustes', 'ajustes');
            Route::get('informe', 'informe')->middleware('throttle:10,1');
            Route::post('cierres', 'cerrar');
            Route::post('cierres/reabrir', 'reabrir');
            Route::post('categorias', 'crearCategoria');
            Route::put('categorias/{id}', 'cambiarCategoria')->whereNumber('id');
            Route::put('presupuesto', 'guardarPresupuesto');
            Route::get('presupuesto/{anio}', 'presupuesto')->where('anio', '20[0-9]{2}');
            Route::get('{id}', 'show')->whereNumber('id');
            Route::put('{id}', 'corregir')->whereNumber('id');
            Route::post('{id}/anular', 'anular')->whereNumber('id');
        });
        Route::prefix('recaudo')->middleware(['modulo.conjunto:recaudo', 'conjunto:dueno'])->controller(RecaudoController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'anotar')->middleware('throttle:60,1');
            Route::put('ajustes', 'ajustes')->middleware('throttle:10,1');
            Route::get('comprobantes', 'comprobantes')->middleware('throttle:6,1');
            Route::get('{id}', 'show')->whereNumber('id');
            Route::post('{id}/confirmar', 'confirmar')->whereNumber('id');
            Route::post('{id}/rechazar', 'rechazar')->whereNumber('id');
            Route::post('{id}/anular', 'anular')->whereNumber('id');
        });
    });

    /*
     * PANEL DEL TENDERO. Vive en el mismo panel de aliados que los conjuntos:
     * las dos son gente que trabaja CON la plataforma y no EN ella.
     *
     * Todas estas rutas apuntan a los MISMOS controladores que ya atienden a
     * la app movil. La diferencia esta en la puerta: `negocio` resuelve el
     * local de quien pide contra la cadena de propiedad y lo escribe en la
     * peticion, pisando lo que haya mandado el cliente.
     *
     * Eso importa porque los endpoints originales (`/orders/business`,
     * `/product/index`, `/businesses/update`) reciben el `business_id` en el
     * cuerpo y le creen: con el numero de otra tienda devuelven sus pedidos,
     * con nombre, telefono y direccion de cada comprador. Aca ese numero no se
     * puede elegir.
     */
    Route::prefix('negocio')->middleware(['negocio', 'clave.propia', 'permiso-tienda'])->group(function () {
        Route::get('me', [MiNegocioController::class, 'mio']);
        Route::get('preordenes/pendientes', [PreordenesPendientesController::class, 'delNegocio']);
        Route::put('me', [MiNegocioController::class, 'actualizar'])->middleware('dueno');
        // Para escoger en «Mi negocio» el conjunto donde queda la tienda.
        Route::get('conjuntos', [ConjuntosParaLaTiendaController::class, 'index']);

        /*
         * «Recibiendo pedidos». Un interruptor, no un formulario: se pulsa
         * desde la barra del panel con un cliente delante. Ver
         * `MiNegocioController@recibiendo`.
         */
        Route::put('me/recibiendo', [MiNegocioController::class, 'recibiendo']);
        Route::post('me/logo', [MiNegocioController::class, 'logo'])->middleware('dueno');

        // El horario: la costumbre de la semana; arriba está la pausa de ahora. Excepciones de a un día.
        Route::get('horario', [HorarioDelNegocioController::class, 'ver']);
        Route::put('horario', [HorarioDelNegocioController::class, 'guardar']);
        Route::put('horario/excepciones', [HorarioDelNegocioController::class, 'ponerExcepcion']);
        Route::delete('horario/excepciones/{fecha}', [HorarioDelNegocioController::class, 'quitarExcepcion'])
            ->where('fecha', '\d{4}-\d{2}-\d{2}');

        /* El efectivo que los domiciliarios le entregan a la tienda en el
           mostrador. Ver EfectivoDeLaTiendaController. */
        Route::get('mas-vendidos', [MasVendidosController::class, 'index'])->middleware('dueno');

        /*
         * TUS VENTAS POR NEGOCIO: todos los negocios del dueno, no el activo.
         * La lista la pone el middleware desde la sesion. Ver el controlador.
         */
        Route::get('mis-negocios/ventas', [VentasDeMisNegociosController::class, 'index'])->middleware('dueno');
        // ADR-009 §3: el arqueo es opcional; sin él, el turno se cierra solo con la venta del otro día.
        Route::get('caja', [CajaDeLaTiendaController::class, 'estado'])->middleware('modulo-tienda:mostrador');
        Route::post('caja/cerrar', [CajaDeLaTiendaController::class, 'cerrar'])->middleware('idempotente')->middleware('modulo-tienda:mostrador');
        Route::get('efectivo', [EfectivoDeLaTiendaController::class, 'index']);
        Route::post('efectivo/{id}/entregas', [EfectivoDeLaTiendaController::class, 'recibir'])
            ->whereNumber('id')->middleware('idempotente');

        /*
         * DENUNCIAR A UN COMPRADOR DESDE EL CHAT.
         *
         * Va en el grupo `negocio` porque esto lo hace el tendero y porque de
         * ahi sale la tienda desde la que denuncia, sin tener que preguntarla.
         *
         * `throttle:5,10` y no el `30,1` del SOS: aquello es una emergencia en
         * la calle y conviene que pase siempre; esto se escribe con calma, y
         * cinco en diez minutos ya son mas de las que nadie escribe de verdad.
         */
        Route::middleware('throttle:5,10')
            ->post('chats/{chat}/reportes', [ReporteDeChatController::class, 'reportar'])
            ->whereNumber('chat');

        // Las respuestas rápidas del chat: del negocio, iguales en el panel y en la app del tendero.
        Route::get('respuestas-rapidas', [RespuestasRapidasController::class, 'index']);
        Route::post('respuestas-rapidas', [RespuestasRapidasController::class, 'crear']);
        Route::put('respuestas-rapidas/{id}', [RespuestasRapidasController::class, 'editar'])->whereNumber('id');
        Route::delete('respuestas-rapidas/{id}', [RespuestasRapidasController::class, 'retirar'])->whereNumber('id');

        // Pedidos. `updateStatus` ya comprobaba pertenencia por su cuenta
        // —es la unica del grupo que lo hacia— y se reutiliza tal cual.
        Route::get('pedidos', [ConsultaDePedidosController::class, 'ordersBusiness']);

        /*
         * EL ARCHIVO. El tablero trae lo abierto y lo cerrado de hoy; todo lo
         * anterior se consulta aca, con su rango de fechas y paginado. Antes
         * venia todo junto en la misma respuesta, que crecia sin tope.
         */
        Route::get('pedidos/historial', [HistorialDePedidosController::class, 'index']);
        Route::put('pedidos/estado', [OrderController::class, 'updateStatus']);
        // Para recoger: «ya está listo», y al cliente le llega el aviso.
        Route::post('pedidos/{id}/listo', ListoParaRecogerController::class)->whereNumber('id');
        // El cobro al datáfono del domiciliario, desde el panel mientras sale la app nueva.
        Route::post('pedidos/{id}/cobro-datafono', [CobroConDatafonoDelNegocioController::class, 'generar'])->whereNumber('id')
            ->middleware(['throttle:10,1', 'idempotente']);
        Route::get('pedidos/{id}/cobro-datafono', [CobroConDatafonoDelNegocioController::class, 'estado'])->whereNumber('id');
        Route::delete('pedidos/{id}/cobro-datafono', [CobroConDatafonoDelNegocioController::class, 'efectivo'])->whereNumber('id');
        // Los datáfonos Bold de la tienda; uno lo pueden llevar varios domiciliarios.
        Route::get('datafonos', [DatafonosDelNegocioController::class, 'index']);
        Route::post('datafonos', [DatafonosDelNegocioController::class, 'guardar'])->middleware('throttle:30,1');
        Route::delete('datafonos/{id}', [DatafonosDelNegocioController::class, 'quitar'])->whereNumber('id');
        Route::put('datafonos/{id}', [DatafonosDelNegocioController::class, 'renombrar'])->whereNumber('id');
        // El que se queda en el Mostrador, uno por tienda; y dárselo a varios domiciliarios de una vez.
        Route::put('datafonos/{id}/mostrador', [DatafonosDelNegocioController::class, 'mostrador'])->whereNumber('id')
            ->middleware('throttle:30,1');
        Route::put('datafonos/{id}/domiciliarios', [DatafonosDelNegocioController::class, 'domiciliarios'])->whereNumber('id')
            ->middleware(['throttle:30,1', 'modulo-tienda:domiciliarios']);

        /*
         * CANCELAR. La tienda no tenía cómo: el único camino al estado 5
         * exige ser el comprador Y que el pedido no se haya aceptado, o sea
         * que al tendero que se queda sin producto no le quedaba puerta.
         */
        Route::put('pedidos/{id}/cancelar', [CancelacionDelPedidoController::class, 'cancelar']);
        Route::get('pedidos/{id}/comprobante', [ComprobanteDelPedidoController::class, 'deMiTienda']);
        // El PIN, por si el cliente no lo encuentra.
        Route::get('pedidos/{id}/pin', [PinDeEntregaController::class, 'delNegocio']);
        // Devolver parte de un pedido entregado; sin `lineas` cierra la devolución en la puerta de siempre.
        Route::get('pedidos/{id}/devolvible', [DevolucionesController::class, 'devolvibleDelPedido'])->whereNumber('id');
        Route::post('pedidos/{id}/devolucion', [DevolucionesController::class, 'devolverDelPedido'])->whereNumber('id')
            ->middleware('idempotente');
        Route::post('pedidos/{id}/cambio', [DevolucionesController::class, 'cambioDelPedido'])->whereNumber('id')
            ->middleware('idempotente');
        Route::get('ingresos', [ConsultaDePedidosController::class, 'incomeBusiness'])->middleware('dueno');

        /*
         * EL CATÁLOGO, DESDE UNA TIENDA.
         *
         * El tendero ENCUENTRA productos, no los inventa. Antes `POST
         * productos` iba a `ProductController@store`, que recibía nombre y
         * categoría en texto libre y creaba una fila en `products` —el catálogo
         * maestro de toda la plataforma— mientras el `update` de al lado le
         * impedía, con razón, cambiarle una tilde a un producto compartido. Se
         * defendía una puerta y la otra estaba abierta.
         *
         * Ahora `POST productos` recibe `products_id`, `price` y `amount`. Para
         * lo que de verdad no existe está `catalogo/proponer`, que es un camino
         * aparte y deja marcado de dónde salió.
         */
        Route::get('catalogo', [CatalogoController::class, 'buscar']);
        Route::get('catalogo/codigo/{barcode}', [CatalogoController::class, 'porCodigo']);
        Route::post('catalogo/proponer', [CatalogoController::class, 'proponer']);

        Route::get('productos', [ProductosDelNegocioController::class, 'index']);
        // Lo que más compran, con Mostrador y pedidos: lo usa quien vende, no solo el dueño.
        Route::get('productos/mas-comprados', [MasCompradosController::class, 'index']);
        Route::post('productos', [ProductosDelNegocioController::class, 'agregar'])->middleware('sin-precio:costo');

        /*
         * Las rutas fijas van ANTES que `productos/{id}`: si no, «precios» y
         * «copiar» entran por el comodín y llegan al controlador como un id que
         * no es un número.
         */
        Route::put('productos/precios', [ProductosDelNegocioController::class, 'precios'])->middleware('dueno');

        // Inventario opcional: interruptores, alertas, proveedores y compras; el conteo siempre está.
        Route::get('inventario/ajustes', [InventarioDelNegocioController::class, 'ajustes'])->middleware('modulo-tienda:inventario');
        Route::put('inventario/ajustes', [InventarioDelNegocioController::class, 'guardar'])->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::get('inventario/alertas', [InventarioDelNegocioController::class, 'alertas'])->middleware('modulo-tienda:inventario');
        Route::put('productos/{id}/minimo', [InventarioDelNegocioController::class, 'minimo'])->whereNumber('id')->middleware('modulo-tienda:inventario');
        Route::get('inventario/proveedores', [ComprasDelNegocioController::class, 'proveedores'])->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::post('inventario/proveedores', [ComprasDelNegocioController::class, 'crearProveedor'])->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::put('inventario/proveedores/{id}', [ComprasDelNegocioController::class, 'editarProveedor'])->whereNumber('id')->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::delete('inventario/proveedores/{id}', [ComprasDelNegocioController::class, 'retirarProveedor'])->whereNumber('id')->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::get('inventario/compras', [ComprasDelNegocioController::class, 'index'])->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::post('inventario/compras', [ComprasDelNegocioController::class, 'crear'])->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::get('inventario/compras/{id}', [ComprasDelNegocioController::class, 'ver'])->whereNumber('id')->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::put('inventario/compras/{id}', [ComprasDelNegocioController::class, 'editar'])->whereNumber('id')->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::post('inventario/compras/{id}/confirmar', [ComprasDelNegocioController::class, 'confirmar'])->whereNumber('id')->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::post('inventario/compras/{id}/devolver', [ComprasDelNegocioController::class, 'devolver'])->whereNumber('id')->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::post('inventario/compras/{id}/cancelar', [ComprasDelNegocioController::class, 'cancelar'])->whereNumber('id')->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::post('inventario/compras/{id}/recibir', [ComprasDelNegocioController::class, 'recibir'])->whereNumber('id')->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::get('inventario/conteos', [ConteoDelNegocioController::class, 'index'])->middleware('modulo-tienda:inventario');
        Route::post('inventario/conteos', [ConteoDelNegocioController::class, 'abrir'])->middleware('modulo-tienda:inventario');
        Route::get('inventario/conteos/{id}', [ConteoDelNegocioController::class, 'ver'])->whereNumber('id')->middleware('modulo-tienda:inventario');
        Route::put('inventario/conteos/{id}', [ConteoDelNegocioController::class, 'anotar'])->whereNumber('id')->middleware('modulo-tienda:inventario');
        Route::delete('inventario/conteos/{id}/productos/{producto}', [ConteoDelNegocioController::class, 'quitar'])->whereNumber(['id', 'producto'])->middleware('modulo-tienda:inventario');
        Route::post('inventario/conteos/{id}/cancelar', [ConteoDelNegocioController::class, 'cancelar'])->whereNumber('id')->middleware('modulo-tienda:inventario');
        Route::post('inventario/conteos/{id}/aprobar', [ConteoDelNegocioController::class, 'aprobar'])->whereNumber('id')->middleware('modulo-tienda:inventario');
        Route::get('inventario/existencias', [KardexDelNegocioController::class, 'existencias'])->middleware('modulo-tienda:inventario');
        Route::get('inventario/movimientos', [KardexDelNegocioController::class, 'movimientos'])->middleware('modulo-tienda:inventario');
        Route::post('inventario/ajustes-manuales', [KardexDelNegocioController::class, 'ajustar'])->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::get('inventario/traslados', [TrasladosDelNegocioController::class, 'index'])->middleware('modulo-tienda:inventario');
        Route::post('inventario/traslados', [TrasladosDelNegocioController::class, 'crear'])->middleware(['dueno', 'modulo-tienda:inventario']);
        Route::get('inventario/traslados/por-recibir', [TrasladosDelNegocioController::class, 'porRecibir'])->middleware('modulo-tienda:inventario');
        Route::get('inventario/traslados/{id}', [TrasladosDelNegocioController::class, 'ver'])->whereNumber('id')->middleware('modulo-tienda:inventario');
        Route::post('inventario/traslados/{id}/recibir', [TrasladosDelNegocioController::class, 'recibir'])->whereNumber('id')->middleware('modulo-tienda:inventario');
        Route::post('inventario/traslados/{id}/cancelar', [TrasladosDelNegocioController::class, 'cancelar'])->whereNumber('id')->middleware(['dueno', 'modulo-tienda:inventario']);

        /*
         * «CUÁNTO TE QUEDA»: la cuenta del negocio (ventas, costo de lo
         * vendido, comisión y gastos), los costos de sus productos y sus
         * gastos fijos y sueltos.
         */
        Route::get('cuanto-te-queda', [CuantoTeQuedaController::class, 'cuenta'])->middleware('dueno');
        // El Cierre del día: la caja de hoy pedido por pedido y la cuenta con VeciPa'Ya.
        Route::get('cierre-del-dia', CierreDelDiaController::class);
        // El cuadre a ciegas: cuenta la caja de hoy y guarda la diferencia con su nota.
        Route::post('cierre-del-dia/cuadre', CuadreDeCajaController::class)->middleware('idempotente');
        // Cerrar el día: guarda la foto con el conteo, cuando ya terminó el horario; vale el último.
        Route::post('cierre-del-dia/cerrar', CerrarElDiaController::class)->middleware('idempotente');
        // Los cierres guardados: el dueño revisa cómo quedó cada día y los descarga.
        Route::middleware('dueno')->prefix('cierres')->group(function () {
            Route::get('/', [CierresDelNegocioController::class, 'index']);
            Route::get('excel', [CierresDelNegocioController::class, 'excel']);
            Route::get('{id}', [CierresDelNegocioController::class, 'show'])->whereNumber('id');
            Route::get('{id}/pdf', [CierresDelNegocioController::class, 'pdf'])->whereNumber('id');
        });
        // La plata día por día con la regla del Cierre: el panel no suma filas del historial.
        Route::get('resumen-por-dia', ResumenPorDiaController::class);
        /*
         * LA VENTA EN EL MOSTRADOR: lo que se vende en persona, sin app.
         * Entra en «Cuánto te queda» y descuenta el inventario. Ver
         * `VentaDeMostradorController`.
         */
        Route::post('ventas-mostrador', [VentaDeMostradorController::class, 'registrar'])->middleware('idempotente')->middleware('modulo-tienda:mostrador');
        Route::get('ventas-mostrador', [VentaDeMostradorController::class, 'delDia'])->middleware('modulo-tienda:mostrador');
        // Con qué se puede cobrar: el efectivo siempre; QR y datáfono si el Administrador los encendió.
        Route::get('ventas-mostrador/formas-de-pago', [VentaDeMostradorController::class, 'formasDePago'])->middleware('modulo-tienda:mostrador');
        // La pantalla enseña el descuento de la promoción antes de anotar la venta.
        Route::post('ventas-mostrador/cotizar', [VentaDeMostradorController::class, 'cotizar'])->middleware('modulo-tienda:mostrador');
        // El QR Bre-B: cómo va el pago y cancelarlo si el vecino no pagó.
        Route::get('ventas-mostrador/{id}/pago', [VentaDeMostradorController::class, 'pago'])->whereNumber('id')->middleware('modulo-tienda:mostrador');
        Route::post('ventas-mostrador/{id}/cancelar', [VentaDeMostradorController::class, 'cancelar'])->whereNumber('id')->middleware('idempotente')->middleware('modulo-tienda:mostrador');
        // Devolver o cambiar una venta ya cobrada: efectivo de la caja o transferencia a mano.
        Route::get('ventas-mostrador/{id}/devolvible', [DevolucionesController::class, 'devolvibleDelMostrador'])->whereNumber('id')
            ->middleware('modulo-tienda:mostrador');
        Route::post('ventas-mostrador/{id}/devolucion', [DevolucionesController::class, 'devolverDelMostrador'])->whereNumber('id')
            ->middleware(['idempotente', 'modulo-tienda:mostrador']);
        Route::post('ventas-mostrador/{id}/cambio', [DevolucionesController::class, 'cambioDelMostrador'])->whereNumber('id')
            ->middleware(['idempotente', 'modulo-tienda:mostrador']);
        // La transferencia de una devolución del Mostrador la hace el tendero; aquí la ve y la marca hecha.
        Route::get('devoluciones', [DevolucionesController::class, 'index'])->middleware('modulo-tienda:mostrador');
        Route::post('devoluciones/{id}/transferida', [DevolucionesController::class, 'transferida'])->whereNumber('id')
            ->middleware(['idempotente', 'modulo-tienda:mostrador']);
        // El datáfono rechazó, o el cliente cambió de QR a tarjeta: la misma venta va otra vez.
        Route::post('ventas-mostrador/{id}/cobro-datafono', [VentaDeMostradorController::class, 'cobroDatafono'])->whereNumber('id')
            ->middleware(['throttle:10,1', 'idempotente', 'modulo-tienda:mostrador']);
        /*
         * «Hormiga culona, $3.000»: un producto que el catálogo no tiene,
         * solo para esta tienda, con nombre y precio. Ver `crearPropio`.
         */
        Route::post('productos/propio', [CatalogoController::class, 'propio'])->middleware('sin-precio:costo');
        Route::get('costos', [CuantoTeQuedaController::class, 'costos'])->middleware('dueno');
        Route::put('costos', [CuantoTeQuedaController::class, 'guardarCostos'])->middleware('dueno');
        Route::get('gastos', [CuantoTeQuedaController::class, 'gastos'])->middleware('dueno');
        Route::post('gastos', [CuantoTeQuedaController::class, 'crearGasto'])->middleware('idempotente')->middleware('dueno');
        Route::put('gastos/{id}', [CuantoTeQuedaController::class, 'actualizarGasto'])->whereNumber('id')->middleware('dueno');
        Route::delete('gastos/{id}', [CuantoTeQuedaController::class, 'quitarGasto'])->whereNumber('id')->middleware('dueno');
        Route::get('productos/tiendas-para-copiar', [ProductosDelNegocioController::class, 'tiendasParaCopiar'])->middleware('dueno');
        Route::post('productos/copiar', [ProductosDelNegocioController::class, 'copiar'])->middleware('dueno');
        Route::get('productos/esquema', [EsquemaDeProductoController::class, 'schema']);

        Route::get('productos/cargas', [CargaDeCatalogoController::class, 'historial'])->middleware('dueno');
        Route::post('productos/cargas', [CargaDeCatalogoController::class, 'subir'])->middleware('dueno');
        Route::get('productos/cargas/plantilla', [CargaDeCatalogoController::class, 'plantilla'])->middleware('dueno');
        Route::get('productos/cargas/{id}', [CargaDeCatalogoController::class, 'ver'])->middleware('dueno');

        Route::put('productos/{id}', [ProductosDelNegocioController::class, 'update'])->middleware('sin-precio:price,costo');
        // Sin ruta de foto: las fotos de los productos las pone el equipo desde el panel.
        Route::post('productos/{id}/variantes', [ProductosDelNegocioController::class, 'crearVariante'])->middleware('sin-precio:costo');
        Route::delete('productos/{id}', [ProductosDelNegocioController::class, 'quitar']);

        Route::get('domiciliarios', [DomiciliaryController::class, 'listDomiciliariesByBusiness']);

        /*
         * Como le va a cada uno: entregas, minutos medios y cumplimiento del
         * plazo. La consulta ya existia para el panel de administracion; aca
         * se abre recortada a la tienda de la sesion.
         *
         * Va ANTES que cualquier `domiciliarios/{id}` que se anada despues:
         * una ruta fija detras de un comodin no se alcanza nunca.
         */
        Route::get('domiciliarios/rendimiento', [RendimientoDeDomiciliariosController::class, 'index']);
        // Índice 0–100 por domiciliario con los pedidos de esta tienda; también antes de `{id}`.
        Route::get('domiciliarios/desempeno', [DesempenoDeDomiciliariosController::class, 'index']);

        /* La tienda da de alta o vincula a sus domiciliarios. Antes que el
           comodín {id}: `buscar` es una ruta fija. */
        // Con límite: devuelven nombre y teléfono a partir de un dato exacto,
        // y sin tope se podían probar cédulas en serie.
        Route::get('domiciliarios/buscar', [AltaDeDomiciliarioController::class, 'buscar'])
            ->middleware('throttle:30,1')->middleware('modulo-tienda:domiciliarios');
        Route::post('domiciliarios', [AltaDeDomiciliarioController::class, 'guardar'])
            ->middleware('throttle:30,1')->middleware('modulo-tienda:domiciliarios');

        /*
         * QUITARLO DE LA FLOTA. Baja el vínculo, no la persona: su cuenta,
         * sus papeles y lo que ya entregó se quedan. Y se niega mientras
         * lleve pedidos encima o efectivo de la tienda sin entregar; ver el
         * controlador.
         *
         * Detrás del `post` y antes del comódin `{id}` de la ficha, por el
         * mismo motivo que `buscar`.
         */
        Route::delete('domiciliarios/{id}', [AltaDeDomiciliarioController::class, 'desvincular'])
            ->whereNumber('id')->middleware('modulo-tienda:domiciliarios');
        // Lo que compra en la tienda, su cupo y lo que debe (ADR-011).
        Route::get('domiciliarios/{id}/cliente', [EmpleadoComoClienteController::class, 'delDomiciliario'])
            ->whereNumber('id')->middleware('modulo-tienda:domiciliarios');

        /*
         * LA FICHA DE UNO. Solo lectura y recortada a esta tienda: entregas y
         * pedidos encima son los SUYOS, de los otros negocios sale el nombre, y
         * de los documentos la situacion y no el archivo.
         *
         * Detras de `rendimiento` por lo que avisa el comentario de arriba: el
         * comodin se traga la ruta fija que venga despues.
         */
        Route::get('domiciliarios/{id}', [FichaDelDomiciliarioController::class, 'show'])
            ->whereNumber('id');

        // Los papeles de SUS domiciliarios: subirlos y verlos (a través del
        // backend, sin URL pública). Exige el vínculo; ver el controlador.
        Route::put('domiciliarios/{id}/datafonos', [DatafonosDelNegocioController::class, 'delDomiciliario'])
            ->whereNumber('id')->middleware('modulo-tienda:domiciliarios');
        Route::post('domiciliarios/{id}/documentos', [DocumentosDelDomiciliarioController::class, 'subir'])
            ->whereNumber('id')->middleware('modulo-tienda:domiciliarios');
        Route::get('domiciliarios/{id}/documentos/{tipo}/archivo', [DocumentosDelDomiciliarioController::class, 'ver'])
            ->whereNumber('id')->whereAlpha('tipo')->middleware('modulo-tienda:domiciliarios');

        /*
         * LA TORRE DE CONTROL de su flota: quien reparte, que lleva encima
         * cada uno y cuanta plata carga, en UNA llamada.
         *
         * Los datos existen repartidos en tres endpoints, pero esta pantalla
         * se refresca sola: con seis domiciliarios serian ocho llamadas por
         * vuelta.
         */
        Route::get('torre', [TorreDeControlController::class, 'index']);

        /*
         * EL PESAJE. El tendero registra cuanto peso de verdad lo que va en la
         * bolsa. NO cambia el total: el precio lo fijo el cliente al pedir
         * --«3.000 de queso» o «500 g de tomate»-- y es lo que paga. Esto es
         * para el inventario y para dejar constancia.
         *
         * Va en el grupo `negocio`, que resuelve la tienda desde la sesion:
         * nadie pesa el pedido de otro.
         */
        Route::put('pedidos/pesaje', [PesajeDelPedidoController::class, 'registrar']);

        /*
         * Crédito de la tienda: cupos rotativos para sus clientes afiliados.
         * Ver `CreditoDeTienda`.
         */
        /*
         * Sus clientes. Afiliar es lo que convierte a un comprador cualquiera
         * en cliente de ESTA tienda: quien recibe sus promociones y a quien se
         * le puede fiar.
         *
         * `clientes/buscar` va antes que cualquier `clientes/{id}`: una ruta
         * fija detras de un comodin no se alcanza nunca.
         */
        Route::get('clientes/buscar', [ClientesDelNegocioController::class, 'buscar']);
        Route::post('clientes/{userId}', [ClientesDelNegocioController::class, 'afiliar'])->whereNumber('userId');
        Route::delete('clientes/{userId}', [ClientesDelNegocioController::class, 'desafiliar'])->whereNumber('userId');
        // El saldo a favor del cliente en esta tienda, con su libro de movimientos.
        Route::get('clientes/{userId}/saldo-a-favor', [ClientesDelNegocioController::class, 'saldoAFavor'])->whereNumber('userId');

        // Es también la lista de Clientes: sin «Fiado» o con el módulo apagado sale sin las cifras.
        Route::get('creditos', [CreditosDelNegocioController::class, 'index']);
        // Lo que le debe el equipo, con quien ya salió y todavía debe (ADR-011).
        Route::get('creditos/equipo', DeudaDelEquipoController::class)->middleware('modulo-tienda:creditos');
        Route::put('creditos/{userId}', [CreditosDelNegocioController::class, 'asignar'])->whereNumber('userId')->middleware(['dueno', 'modulo-tienda:creditos']);
        // Los medios activos de la tienda para anotar cómo pagó el cliente su abono.
        Route::get('creditos/medios-de-abono', [CreditosDelNegocioController::class, 'mediosDeAbono'])->middleware('modulo-tienda:creditos');
        Route::post('creditos/{userId}/abonos', [CreditosDelNegocioController::class, 'abonar'])->whereNumber('userId')->middleware('idempotente')->middleware('modulo-tienda:creditos');
        Route::get('creditos/{userId}/movimientos', [CreditosDelNegocioController::class, 'movimientos'])->whereNumber('userId')->middleware('modulo-tienda:creditos');
        Route::get('creditos/{userId}/movimientos/{movimientoId}/comprobante', [CreditosDelNegocioController::class, 'comprobante'])->whereNumber(['userId', 'movimientoId'])->middleware('modulo-tienda:creditos');

        Route::get('resenas', [ResenasDeNegocioController::class, 'listReviewsByBusiness']);

        // El equipo del dueño: sus administradores, a qué tiendas entran y lo que hicieron.
        Route::middleware('dueno')->group(function () {
            Route::get('equipo', [EquipoDelNegocioController::class, 'index']);
            Route::post('equipo', [EquipoDelNegocioController::class, 'crear'])->middleware('throttle:10,1');
            Route::get('equipo/bitacora', [EquipoDelNegocioController::class, 'bitacora']);
            Route::get('equipo/{userId}/cliente', [EmpleadoComoClienteController::class, 'delEquipo'])->whereNumber('userId');
            Route::put('equipo/{userId}', [EquipoDelNegocioController::class, 'asignar'])->whereNumber('userId');
            Route::put('equipo/{userId}/permisos', [EquipoDelNegocioController::class, 'permisos'])->whereNumber('userId');
            Route::post('equipo/{userId}/clave', [EquipoDelNegocioController::class, 'clave'])
                ->whereNumber('userId')->middleware('throttle:10,1');
            Route::post('entregas-al-dueno/{id}/resolver', [EntregasAlDuenoController::class, 'resolver'])->whereNumber('id');
        });
        // Mis pagos de VeciPa'Ya: los cortes de la tienda abierta; el administrador necesita `plata`.
        Route::get('cortes', [MisCortesController::class, 'index']);
        Route::get('cortes/{id}', [MisCortesController::class, 'show'])->whereNumber('id');
        Route::get('entregas-al-dueno', [EntregasAlDuenoController::class, 'index']);
        Route::post('entregas-al-dueno', [EntregasAlDuenoController::class, 'registrar'])->middleware('idempotente');

        /*
         * Promociones escritas.
         *
         * Corregir y retirar alcanzan al AVISO EN LA CAMPANA del cliente —esas
         * filas son nuestras y se reescriben o se borran—, pero no al zumbido
         * que ya sonó en su teléfono. Los mensajes de la app lo dicen así en
         * vez de prometer que la promoción desaparece del todo.
         */
        Route::get('promociones', [PromocionesController::class, 'index'])->middleware(['dueno', 'modulo-tienda:promociones']);
        Route::post('promociones', [PromocionesController::class, 'store'])->middleware(['dueno', 'modulo-tienda:promociones']);
        Route::put('promociones/{id}', [PromocionesController::class, 'update'])->middleware(['dueno', 'modulo-tienda:promociones']);
        Route::delete('promociones/{id}', [PromocionesController::class, 'destroy'])->middleware(['dueno', 'modulo-tienda:promociones']);
    });

    // Domiciliario
    Route::prefix('domiciliaries')->group(function () {
        Route::get('/listDomiciliariesByBusiness', [DomiciliaryController::class, 'listDomiciliariesByBusiness'])->middleware('sesion:negocio,rechazar,busines_id');      // Listar todos
        // Dar de alta a un domiciliario ata una persona a la plataforma
        // —contrato, documentos, cuenta para cobrar—: lo hace el equipo.
        Route::post('/createDomiciliary', [DomiciliaryController::class, 'createDomiciliary'])
            ->middleware('admin');
        Route::post('/showDomiciliary', [DomiciliaryController::class, 'showDomiciliary']);      // Obtener uno
        Route::post('/updateDomiciliary', [DomiciliaryController::class, 'updateDomiciliary'])->middleware('sesion:cuenta,ajeno,user_id');  // Actualizar
        Route::post('/incomeDomiciliary', [IngresosDelDomiciliarioController::class, 'incomeDomiciliary'])->middleware('sesion:ficha,rechazar,domiciliary_id');

        /*
         * El efectivo que ESTE domiciliario tiene encima.
         *
         * Sin identificador en la ruta a propósito: sale de la sesión. Con un
         * parámetro, cualquiera podría consultar —o intentar saldar— el saldo
         * de otro.
         */
        Route::get('/cash-balance', [EfectivoController::class, 'miSaldo']);

        /*
         * LA FOTO DE QUE SE ENTREGO.
         *
         * Aparte de marcar el pedido como entregado, y a proposito: la
         * evidencia NO es obligatoria. Si fueran la misma llamada, una foto
         * que no sube --y en la calle no sube la mitad-- impediria cerrar
         * una entrega que SI ocurrio, y reintentar la subida reintentaria
         * la entrega. Puede llegar tarde, o no llegar.
         *
         * Sin identificador de domiciliario: sale de la sesion, igual que
         * el acuerdo y el efectivo. Y se comprueba que el pedido sea SUYO;
         * no basta con ser domiciliario.
         */
        Route::post('/orders/{id}/evidencia', [EvidenciaDeEntregaController::class, 'guardar'])
            ->whereNumber('id');
        Route::get('/orders/{id}/evidencia', [EvidenciaDeEntregaController::class, 'ver'])
            ->whereNumber('id');

        /* En la calle: «Llegué», soltar el pedido y reportar una novedad. */
        Route::get('/motivos', [EnCaminoController::class, 'motivos']);
        Route::post('/orders/{id}/llegue', [EnCaminoController::class, 'llegue']);
        Route::post('/orders/{id}/soltar', [EnCaminoController::class, 'soltar']);
        Route::post('/orders/{id}/novedad', [EnCaminoController::class, 'novedad']);

        /*
         * SU acuerdo de vinculacion: leerlo y firmarlo desde el telefono.
         *
         * Hasta ahora solo se firmaba en el panel de administracion, o sea que
         * vincularse exigia coincidir fisicamente con alguien del equipo y la
         * firma de una persona quedaba capturada desde la sesion de otra.
         *
         * Sin identificador en la ruta, como el saldo de efectivo: sale de la
         * sesion. Con un parametro, cualquiera podria leer --o firmar-- el
         * acuerdo de otro.
         */
        Route::get('/contrato', [ContratoDelDomiciliarioController::class, 'mostrar']);
        Route::post('/contrato', [ContratoDelDomiciliarioController::class, 'firmar']);

        /*
         * Su código de entrada a los conjuntos. Caduca en cinco minutos: lo
         * que se tarda en llegar de la moto a la portería.
         */
        Route::post('/access-code', [IngresosDelDomiciliarioController::class, 'codigoDeAcceso']);
        Route::post('/deposits', [EfectivoController::class, 'declararDeposito']);

        /*
         * SUS pedidos: los que le asignaron y los que puede tomar.
         *
         * Existe porque la app los pedia a `/orders/business`, o sea que se
         * bajaba la lista ENTERA de la tienda —con nombre, telefono y
         * direccion de cada comprador— y filtraba en el telefono. Al cerrar
         * aquel endpoint a quien no es dueno del negocio, el domiciliario se
         * quedo viendo "0 de 3" con cuatro entregas encima.
         *
         * Aca el ambito sale de la sesion, y los datos de la persona solo
         * viajan en los pedidos que YA son suyos.
         */
        Route::get('/pedidos', [PedidosDelDomiciliarioController::class, 'mios']);

        // En la puerta: cambiar el efectivo por un QR, seguir el cobro o volver a efectivo.
        Route::post('/pedidos/{id}/cobro-qr', [CobroEnLaPuertaController::class, 'generar'])->whereNumber('id')
            ->middleware('throttle:10,1');
        Route::get('/pedidos/{id}/cobro-qr', [CobroEnLaPuertaController::class, 'estado'])->whereNumber('id');
        Route::delete('/pedidos/{id}/cobro-qr', [CobroEnLaPuertaController::class, 'efectivo'])->whereNumber('id');

        // En la puerta, con el datáfono Bold que lleva: el cliente escoge ahí tarjeta, QR o Nequi.
        Route::post('/pedidos/{id}/cobro-datafono', [CobroConDatafonoController::class, 'generar'])->whereNumber('id')
            ->middleware(['throttle:10,1', 'idempotente']);
        Route::get('/pedidos/{id}/cobro-datafono', [CobroConDatafonoController::class, 'estado'])->whereNumber('id');
        Route::delete('/pedidos/{id}/cobro-datafono', [CobroConDatafonoController::class, 'efectivo'])->whereNumber('id');
    });

    /*
     * RESEÑAS.
     *
     * De las quince de este bloque, los clientes de hoy usan TRES: `store`,
     * `business/by` (público, más arriba) y `domiciliary/by`. Las otras doce
     * son el CRUD completo de antes de que se reescribiera la capa de datos de
     * la app.
     *
     * No se retiran porque la 1.0.8 está publicada en las tiendas y no se puede
     * leer qué llama: borrar una que todavía use le rompe la pantalla a alguien
     * que no puede actualizar hasta que la tienda apruebe la versión nueva.
     *
     * La lista completa, y cómo decidir con el registro de auditoría en la
     * mano, está en `Documentacion/SUPERFICIE-DE-API-SIN-USO.md`, al lado de este
     * proyecto.
     */
    Route::prefix('reviews')->group(function () {
        Route::post('store', [ReviewController::class, 'store'])->middleware('sesion:cuenta,rechazar,user_id');

        // Negocios
        // (business/by es público, está arriba en la zona de catálogo)

        // Domiciliarios
        Route::post('domiciliary/by', [ResenasDeDomiciliarioController::class, 'listReviewsByDomiciliary']);

        // Usuarios
    });

    /*
    |----------------------------------------------------------------------
    | SUPERADMINISTRACIÓN (rol 4)
    |----------------------------------------------------------------------
    | Superficie JSON para el panel de React (EnviaYa_Admin). Los
    | controladores de Admin\* que ya existían sirven al panel Blade de
    | routes/web.php: devuelven vistas y dependen de la sesión, así que no
    | le sirven a un SPA con token.
    |
    | Todo el bloque pasa por el middleware `admin`, que exige rol 4. La
    | validación del cliente es comodidad; esta es la que cuenta.
    |
    | Encima va `modulo:<clave>` —y `modulo:<clave>,gestionar` en lo que
    | escribe—, que comprueba el área de la persona contra el catálogo de
    | App\Support\PanelModules. `admin` responde "¿es del equipo?" y `modulo`
    | responde "¿le toca esta sección, y puede tocarla o solo mirarla?".
    |
    | Los endpoints transversales (ubicaciones, medios, mis permisos) no llevan
    | puerta de módulo: son auxiliares de otras pantallas, y ponerles una
    | obligaría a conceder módulos sueltos solo para que cargue un selector.
    */
    Route::prefix('admin')->middleware('admin')->group(function () {
        // Lo que puede el usuario actual. Sin puerta: todo el que entra al
        // panel necesita esto para saber qué menú dibujar.
        Route::get('me/permissions', [AreasApiController::class, 'mios']);

        Route::get('overview', [AdminApiController::class, 'overview'])
            ->middleware('modulo:panel');

        Route::get('users', [UsuariosApiController::class, 'users'])->middleware('modulo:usuarios');
        // Domicilios gratis del usuario: la central compensa un reclamo sin tocar la base.
        Route::get('users/{id}/delivery-credits', [CreditosDeDomicilioController::class, 'index'])
            ->whereNumber('id')->middleware('modulo:usuarios');
        Route::post('users/{id}/delivery-credits', [CreditosDeDomicilioController::class, 'store'])
            ->whereNumber('id')->middleware(['modulo:usuarios,gestionar', 'throttle:30,1']);
        Route::post('delivery-credits/{credit}/revocar', [CreditosDeDomicilioController::class, 'revocar'])
            ->whereNumber('credit')->middleware('modulo:usuarios,gestionar');
        Route::post('users', [UsuariosApiController::class, 'storeUser'])->middleware('modulo:usuarios,gestionar');
        Route::get('users/{id}', [UsuariosApiController::class, 'showUser'])->middleware('modulo:usuarios');
        Route::get('users/{id}/resumen', [UsuariosApiController::class, 'resumenUser'])->whereNumber('id')->middleware('modulo:usuarios');
        Route::get('users/{id}/copia-de-datos', [UsuariosApiController::class, 'copiaDeLosDatos'])->whereNumber('id')->middleware('modulo:usuarios,gestionar');
        Route::put('users/{id}', [UsuariosApiController::class, 'updateUser'])->middleware('modulo:usuarios,gestionar');
        // Ayudar a entrar sin ver claves: enlace de recuperación, quitar el 2FA perdido y ver sus aparatos.
        Route::post('users/{id}/enlace-de-clave', [AccesoDeLaCuentaController::class, 'enlaceDeClave'])
            ->whereNumber('id')->middleware(['modulo:usuarios,gestionar', 'throttle:10,1']);
        Route::delete('users/{id}/segundo-factor', [AccesoDeLaCuentaController::class, 'quitarSegundoFactor'])
            ->whereNumber('id')->middleware(['modulo:usuarios,gestionar', 'throttle:10,1']);
        Route::get('users/{id}/aparatos', [AccesoDeLaCuentaController::class, 'aparatos'])
            ->whereNumber('id')->middleware('modulo:usuarios');
        // Calidad y Operaciones bloquean a un cliente con motivo; editar la cuenta sigue en `usuarios`.
        Route::post('users/{id}/bloqueo', BloqueoDeClienteController::class)
            ->whereNumber('id')->middleware(['modulo:usuarios.bloqueo,gestionar', 'throttle:30,1']);

        Route::get('impulsadores', [ImpulsoresApiController::class, 'index'])->middleware('modulo:comercial.impulsadores');
        Route::post('impulsadores', [ImpulsoresApiController::class, 'store'])->middleware('modulo:comercial.impulsadores,gestionar');
        Route::put('impulsadores/{id}', [ImpulsoresApiController::class, 'update'])->whereNumber('id')->middleware('modulo:comercial.impulsadores,gestionar');
        Route::post('impulsadores/{id}/acceso', [ImpulsoresApiController::class, 'acceso'])->whereNumber('id')->middleware('modulo:comercial.impulsadores,gestionar');

        // El tablero es de gerencia, los prospectos del equipo y la captación de quien anda en campo.
        Route::prefix('comercial')->group(function () {
            Route::get('resumen', TableroComercialController::class)->middleware('modulo:comercial');
            Route::get('asesores', [ProspectosController::class, 'asesores'])->middleware('modulo:comercial');

            Route::get('prospectos', [ProspectosController::class, 'index'])->middleware('modulo:comercial.prospectos');
            Route::get('prospectos/para-hoy', [ProspectosController::class, 'paraHoy'])->middleware('modulo:comercial.prospectos');
            Route::get('prospectos/{id}', [ProspectosController::class, 'show'])->whereNumber('id')->middleware('modulo:comercial.prospectos');
            Route::post('prospectos', [ProspectosController::class, 'store'])->middleware('modulo:comercial.prospectos,gestionar');
            Route::put('prospectos/{id}', [ProspectosController::class, 'update'])->whereNumber('id')->middleware('modulo:comercial.prospectos,gestionar');
            Route::post('prospectos/{id}/eventos', [ProspectosController::class, 'anotar'])->whereNumber('id')->middleware('modulo:comercial.prospectos,gestionar');
            Route::post('prospectos/desde-solicitud/{solicitudId}', [ProspectosController::class, 'desdeSolicitud'])
                ->whereNumber('solicitudId')->middleware(['modulo:comercial.prospectos,gestionar', 'modulo:solicitudes']);

            Route::post('captacion', [CaptacionController::class, 'store'])->middleware(['modulo:comercial.captacion,gestionar', 'throttle:30,1']);
            Route::get('captacion/mias', [CaptacionController::class, 'mias'])->middleware('modulo:comercial.captacion');
            Route::get('captacion/mis-pagos', [CaptacionController::class, 'misPagos'])->middleware('modulo:comercial.captacion');
            Route::get('conjuntos', [CaptacionController::class, 'conjuntos'])->middleware('modulo:comercial.captacion');

            // Genera quien gestiona impulsadores; paga quien gestiona los cortes (Contabilidad).
            Route::get('pagos', [PagosDeImpulsadoresController::class, 'index'])->middleware('modulo:comercial.pagos');
            Route::get('pagos/pendientes', [PagosDeImpulsadoresController::class, 'pendientes'])->middleware('modulo:comercial.pagos');
            Route::get('pagos/excel', [PagosDeImpulsadoresController::class, 'excel'])->middleware('modulo:comercial.pagos');
            Route::get('pagos/{id}', [PagosDeImpulsadoresController::class, 'show'])->whereNumber('id')->middleware('modulo:comercial.pagos');
            Route::post('pagos', [PagosDeImpulsadoresController::class, 'generar'])->middleware(['modulo:comercial.pagos', 'modulo:comercial.impulsadores,gestionar']);
            Route::post('pagos/{id}/pagado', [PagosDeImpulsadoresController::class, 'pagar'])->whereNumber('id')->middleware('modulo:comercial.pagos,gestionar');
            Route::post('pagos/{id}/anular', [PagosDeImpulsadoresController::class, 'anular'])->whereNumber('id')->middleware(['modulo:comercial.pagos', 'modulo:comercial.impulsadores,gestionar']);

            Route::get('inactivos', [ClientesInactivosController::class, 'index'])->middleware('modulo:comercial.inactivos');
            Route::get('inactivos/cupones', [ClientesInactivosController::class, 'cupones'])->middleware('modulo:comercial.inactivos');
            Route::post('inactivos/cupon', [ClientesInactivosController::class, 'enviar'])->middleware(['modulo:comercial.inactivos,gestionar', 'throttle:10,1']);
        });

        /*
         * Dar por bueno un correo sin que su dueño abra el enlace.
         *
         * Ruta aparte y no un campo más de `updateUser`: no es editar un dato,
         * es afirmar algo que nadie comprobó. Tener su propio verbo la deja
         * visible en el registro de auditoría y permite negarla sin negar el
         * resto de la edición.
         */
        Route::post('users/{id}/verify-email', [UsuariosApiController::class, 'verifyUserEmail'])->middleware('modulo:usuarios,gestionar');

        // Transversal: lo consumen los formularios de negocios, conjuntos y
        // segmentación de banners.
        Route::get('locations', [NegociosApiController::class, 'locations']);

        // Archivos de cualquier entidad: negocios, productos, usuarios, conjuntos.
        Route::get('storage', [MediosApiController::class, 'storageStatus'])->middleware('modulo:ajustes');

        /*
        | Ajustes de la plataforma: reglas de la operación y control de la app.
        |
        | Guardar mueve plata (el reparto del domicilio entra en cada pedido
        | nuevo) y puede parar la operación entera (el mantenimiento), así que
        | pide `gestionar` y queda auditado con autor y valor anterior.
        */
        Route::get('settings', [AjustesApiController::class, 'index'])->middleware('modulo:ajustes');
        // La tarifa de Bold explica la comisión de cada pago: quien cuadra la lee sin entrar a Ajustes.
        Route::get('settings/pasarela', [AjustesApiController::class, 'pasarela'])->middleware('modulo:pagos|liquidaciones');
        Route::put('settings', [AjustesApiController::class, 'update'])->middleware('modulo:ajustes,gestionar');
        Route::put('settings/restablecer', [AjustesApiController::class, 'restablecer'])->middleware('modulo:ajustes,gestionar');

        // Contabilidad los consulta para cuadrar; prenderlos o apagarlos sigue siendo de Ajustes.
        Route::get('payment-methods', [MetodosDePagoApiController::class, 'index'])->middleware('modulo:ajustes|liquidaciones');
        Route::put('payment-methods/{id}', [MetodosDePagoApiController::class, 'update'])
            ->whereNumber('id')->middleware('modulo:ajustes,gestionar');
        Route::put('payment-forms/{id}', [MetodosDePagoApiController::class, 'updateForm'])
            ->whereNumber('id')->middleware('modulo:ajustes,gestionar');
        Route::get('payment-test-accounts', [CuentasDePruebaDePagosApiController::class, 'index'])->middleware('modulo:ajustes');
        Route::post('payment-test-accounts', [CuentasDePruebaDePagosApiController::class, 'store'])
            ->middleware('modulo:ajustes,gestionar');
        Route::delete('payment-test-accounts/{userId}', [CuentasDePruebaDePagosApiController::class, 'destroy'])
            ->whereNumber('userId')->middleware('modulo:ajustes,gestionar');
        // `medios` traduce la entidad de la URL a su módulo y exige `ver` para
        // consultar y `gestionar` para tocar. Sin esto eran las únicas rutas de
        // /admin sin puerta: cualquiera del equipo podía borrar el logo de un
        // negocio, y el reparto por áreas se saltaba por acá.
        Route::middleware('medios')->group(function () {
            Route::get('media/{entidad}/{id}', [MediosApiController::class, 'media']);
            Route::post('media/{entidad}/{id}', [MediosApiController::class, 'uploadMedia']);
            Route::delete('media/{entidad}/{id}', [MediosApiController::class, 'deleteMedia']);
            Route::put('media/{entidad}/{id}/principal', [MediosApiController::class, 'setPrimaryMedia']);
        });

        /*
        | Comprobantes de entrega.
        |
        | Sin POST: se emiten solos cuando un pedido llega a "entregado". La
        | única escritura es ANULAR, y pide `gestionar` porque deja constancia
        | permanente en la contabilidad.
        */
        Route::get('invoices', [FacturasApiController::class, 'index'])->middleware('modulo:facturas');
        // Recupera las entregas que se quedaron sin comprobante. No crea nada
        // nuevo —solo emite lo que ya está entregado— pero escribe, así que pide
        // `gestionar`.
        Route::post('invoices/emitir-pendientes', [FacturasApiController::class, 'emitirPendientes'])->middleware('modulo:facturas,gestionar');
        Route::get('invoices/{id}', [FacturasApiController::class, 'show'])->middleware('modulo:facturas');
        Route::get('invoices/{id}/pdf', [FacturasApiController::class, 'pdf'])->middleware('modulo:facturas');
        Route::put('invoices/{id}/anular', [FacturasApiController::class, 'anular'])->middleware('modulo:facturas,gestionar');
        // En lote, con un motivo compartido: el error que lleva a anular casi
        // nunca es de un solo comprobante. Tope de 50 por petición.
        Route::put('invoices/anular-lote', [FacturasApiController::class, 'anularLote'])->middleware('modulo:facturas,gestionar');

        Route::get('businesses', [NegociosApiController::class, 'businesses'])->middleware('modulo:negocios');
        // Propietarios para el selector «Dueño» del formulario de negocio.
        Route::get('businesses/owner-options', [NegociosApiController::class, 'ownerOptions'])->middleware('modulo:negocios');
        Route::get('businesses/complex-options', [NegociosApiController::class, 'complexOptions'])->middleware('modulo:negocios');
        // Selector de tiendas liviano: busca por nombre, NIT o dirección; `ids` trae las ya elegidas.
        Route::get('businesses/opciones', [NegociosApiController::class, 'opciones'])->middleware('modulo:negocios');
        Route::get('promociones', [PromocionesDelPanelController::class, 'index'])->middleware('modulo:negocios');
        Route::post('promociones/{id}/retirar', [PromocionesDelPanelController::class, 'retirar'])->whereNumber('id')->middleware('modulo:negocios,gestionar');
        Route::post('businesses', [NegociosApiController::class, 'storeBusiness'])->middleware('modulo:negocios,gestionar');
        // Solo números: sin esto, `businesses/opciones` caía aquí como si «opciones» fuera un id.
        Route::get('businesses/{id}', [NegociosApiController::class, 'showBusiness'])->whereNumber('id')->middleware('modulo:negocios');
        Route::get('businesses/{id}/datafonos', [DatafonosApiController::class, 'delNegocio'])->whereNumber('id')->middleware('modulo:negocios');
        // La cuenta de Bold es una sola: VeciPa'Ya decide qué datáfono va a cada tienda.
        Route::get('datafonos', [DatafonosApiController::class, 'deLaCuenta'])->middleware('modulo:negocios');
        Route::post('businesses/{id}/datafonos', [DatafonosApiController::class, 'asignar'])
            ->whereNumber('id')->middleware('modulo:negocios,gestionar');
        Route::delete('businesses/{id}/datafonos/{datafonoId}', [DatafonosApiController::class, 'quitar'])
            ->whereNumber(['id', 'datafonoId'])->middleware('modulo:negocios,gestionar');
        // Finanzas de SOLO LECTURA de la tienda: caja, fiado, gastos y margen.
        Route::get('businesses/{id}/finanzas', [NegociosApiController::class, 'finanzas'])
            ->whereNumber('id')->middleware('modulo:negocios.finanzas');
        Route::get('businesses/{id}/fiado', [NegociosApiController::class, 'fiado'])
            ->whereNumber('id')->middleware('modulo:negocios.finanzas');
        Route::put('businesses/{id}', [NegociosApiController::class, 'updateBusiness'])->whereNumber('id')->middleware('modulo:negocios,gestionar');
        // Lo que llega de la app de aliados nace pendiente; publicarlo es decisión de la central.
        Route::post('businesses/aprobar-lote', [AprobacionDeNegociosController::class, 'aprobarVarios'])->middleware('modulo:negocios,gestionar');
        Route::post('businesses/{id}/aprobar', [AprobacionDeNegociosController::class, 'aprobar'])->whereNumber('id')->middleware('modulo:negocios,gestionar');
        Route::post('businesses/{id}/rechazar', [AprobacionDeNegociosController::class, 'rechazar'])->whereNumber('id')->middleware('modulo:negocios,gestionar');

        Route::get('products', [ProductosApiController::class, 'products'])->middleware('modulo:productos');
        // Va ANTES de 'products/{id}': con el orden invertido, Laravel toma
        // "categorias" como identificador y responde 404.
        Route::get('products/categorias', [ProductosApiController::class, 'productCategories'])->middleware('modulo:productos');
        Route::post('products', [ProductosApiController::class, 'storeProduct'])->middleware('modulo:productos,gestionar');
        Route::get('products/{id}', [ProductosApiController::class, 'showProduct'])->middleware('modulo:productos');
        Route::put('products/{id}', [ProductosApiController::class, 'updateProduct'])->middleware('modulo:productos,gestionar');
        Route::post('products/estado-lote', [ProductosApiController::class, 'estadoEnLote'])->middleware('modulo:productos,gestionar');
        // La bandeja de productos de tenderos: al catálogo general o solo en su tienda.
        Route::post('products/{id}/catalogo-general', [ProductosApiController::class, 'catalogoGeneral'])->middleware('modulo:productos,gestionar');

        Route::get('orders', [PedidosApiController::class, 'orders'])->middleware('modulo:ordenes');
        // Novedades de la calle y evidencia de la entrega, para resolver reclamos.
        Route::get('delivery-issues', [NovedadesYEvidenciaController::class, 'index'])->middleware('modulo:ordenes');
        Route::post('delivery-issues/{id}/gestionar', [NovedadesYEvidenciaController::class, 'gestionar'])
            ->whereNumber('id')->middleware('modulo:ordenes,gestionar');
        Route::get('orders/{id}/evidencia', [NovedadesYEvidenciaController::class, 'evidencia'])
            ->whereNumber('id')->middleware('modulo:ordenes');
        // Va ANTES de `orders/{id}`: ese comodín no restringe a número y se comería «torre-de-control».
        Route::get('orders/torre-de-control', [PedidosApiController::class, 'torre'])->middleware('modulo:ordenes');
        // Los SOS de la calle y de las tiendas: la Torre es donde Operaciones mira en vivo.
        Route::get('torre/sos', [SosDeLaTorreController::class, 'index'])->middleware('modulo:ordenes');
        Route::post('torre/sos/{id}/atendido', [SosDeLaTorreController::class, 'atender'])
            ->whereNumber('id')->middleware('modulo:ordenes,gestionar');
        // SST ve órdenes sin el módulo de negocios: trae solo los nombres. También va antes del comodín.
        Route::get('orders-opciones', [OpcionesDeFiltroController::class, 'ordenes'])->middleware('modulo:ordenes');
        Route::get('orders/{id}', [PedidosApiController::class, 'showOrder'])->middleware('modulo:ordenes');
        // Intervenir el despacho mueve dinero y estado, así que pide gestión del módulo.
        Route::post('orders/{id}/asignar-domiciliario', [PedidosApiController::class, 'asignarDomiciliario'])
            ->whereNumber('id')->middleware('modulo:ordenes,gestionar');
        Route::post('orders/{id}/mover-estado', [PedidosApiController::class, 'moverEstado'])
            ->whereNumber('id')->middleware('modulo:ordenes,gestionar');

        Route::get('domiciliaries', [DomiciliariosApiController::class, 'domiciliaries'])->middleware('modulo:domiciliarios');
        Route::post('domiciliaries', [DomiciliariosApiController::class, 'storeDomiciliary'])->middleware('modulo:domiciliarios,gestionar');
        Route::get('domiciliaries/{id}', [DomiciliariosApiController::class, 'showDomiciliary'])->middleware('modulo:domiciliarios');
        Route::get('domiciliaries/{id}/datafonos', [DatafonosApiController::class, 'delDomiciliario'])
            ->whereNumber('id')->middleware('modulo:domiciliarios');
        Route::put('domiciliaries/{id}', [DomiciliariosApiController::class, 'updateDomiciliary'])->middleware('modulo:domiciliarios,gestionar');
        Route::post('domiciliaries/{id}/contrato', [DomiciliariosApiController::class, 'signContract'])->middleware('modulo:domiciliarios,gestionar');

        // Papeles del domiciliario (cédula, licencia, SOAT…): ver la flota no da derecho a ellos.
        Route::get('domiciliaries/{id}/documentos', [DocumentosDomiciliarioApiController::class, 'index'])
            ->whereNumber('id')->middleware('modulo:sst.documentos');
        Route::post('domiciliaries/{id}/documentos', [DocumentosDomiciliarioApiController::class, 'store'])
            ->whereNumber('id')->middleware('modulo:sst.documentos,gestionar');
        Route::delete('domiciliaries/{id}/documentos/{docId}', [DocumentosDomiciliarioApiController::class, 'destroy'])
            ->whereNumber(['id', 'docId'])->middleware('modulo:sst.documentos,gestionar');

        Route::get('payments', [PagosApiController::class, 'payments'])->middleware('modulo:pagos');
        Route::get('payments/aviso-bold', [PagosApiController::class, 'avisoDeBold'])->middleware('modulo:pagos');
        // Lo que VeciPa'Ya pone por los domicilios gratis: es costo suyo y Contabilidad lo cuadra por mes.
        Route::get('payments/domicilios-gratis', DomiciliosGratisApiController::class)->middleware('modulo:pagos');
        // Devoluciones y saldo a favor que registran las tiendas: plata que sale y que se debe al cliente.
        Route::get('payments/devoluciones', [DevolucionesApiController::class, 'devoluciones'])->middleware('modulo:pagos');
        Route::get('payments/saldos-a-favor', [DevolucionesApiController::class, 'saldos'])->middleware('modulo:pagos');

        // Inventario y caja de las tiendas: el panel supervisa, no opera.
        Route::middleware('modulo:negocios')->prefix('tiendas')->group(function () {
            // Inventario y caja son finanzas privadas del tendero: no basta con ver el negocio.
            Route::middleware('modulo:negocios.finanzas')->group(function () {
                Route::get('inventario', [TiendasApiController::class, 'inventario']);
                Route::get('inventario/negativos', [TiendasApiController::class, 'negativos']);
                Route::get('inventario/traslados', [TiendasApiController::class, 'traslados']);
                Route::get('cajas', [TiendasApiController::class, 'cajas']);
                Route::get('{id}/existencias', [TiendasApiController::class, 'existencias'])->whereNumber('id');
                Route::get('{id}/movimientos', [TiendasApiController::class, 'movimientos'])->whereNumber('id');
                Route::get('{id}/cierre-del-dia', [TiendasApiController::class, 'cierre'])->whereNumber('id');
                Route::get('{id}/cuadres-de-caja', [TiendasApiController::class, 'cuadres'])->whereNumber('id');
                Route::get('{id}/cierres', [TiendasApiController::class, 'cierres'])->whereNumber('id');
                Route::get('{id}/configuracion', [TiendasApiController::class, 'configuracion'])->whereNumber('id');
                Route::get('{id}/cierres/excel', [TiendasApiController::class, 'cierresExcel'])->whereNumber('id');
                Route::get('{id}/cierres/{cierre}', [TiendasApiController::class, 'cierreGuardado'])->whereNumber(['id', 'cierre']);
                Route::get('{id}/cierres/{cierre}/pdf', [TiendasApiController::class, 'cierrePdf'])->whereNumber(['id', 'cierre']);
            });
            // Compras, proveedores, conteos y entregas al dueño: también son las cuentas del tendero.
            Route::middleware('modulo:negocios.finanzas')->prefix('{id}')->whereNumber('id')->group(function () {
                Route::get('proveedores', [RegistrosDeLaTiendaApiController::class, 'proveedores']);
                Route::get('compras', [RegistrosDeLaTiendaApiController::class, 'compras']);
                Route::get('compras/{compra}', [RegistrosDeLaTiendaApiController::class, 'compra'])->whereNumber('compra');
                Route::get('conteos', [RegistrosDeLaTiendaApiController::class, 'conteos']);
                Route::get('conteos/{conteo}', [RegistrosDeLaTiendaApiController::class, 'conteo'])->whereNumber('conteo');
                Route::get('entregas-al-dueno', [RegistrosDeLaTiendaApiController::class, 'entregasAlDueno']);
            });
            Route::prefix('{id}')->whereNumber('id')->group(function () {
                // Horario y pausa: lo mismo que maneja el tendero, para dar de alta la tienda completa.
                Route::get('horario', [HorarioDeLaTiendaApiController::class, 'ver']);
                Route::middleware('modulo:negocios,gestionar')->group(function () {
                    Route::put('horario', [HorarioDeLaTiendaApiController::class, 'guardar']);
                    Route::put('horario/excepciones', [HorarioDeLaTiendaApiController::class, 'ponerExcepcion']);
                    Route::delete('horario/excepciones/{fecha}', [HorarioDeLaTiendaApiController::class, 'quitarExcepcion'])
                        ->where('fecha', '\d{4}-\d{2}-\d{2}');
                    Route::put('recibiendo', [HorarioDeLaTiendaApiController::class, 'recibiendo']);
                });
                // El surtido: precio y existencias por tienda; retirar apaga la oferta.
                Route::get('surtido', [SurtidoDeLaTiendaApiController::class, 'index']);
                Route::get('surtido/catalogo', [SurtidoDeLaTiendaApiController::class, 'catalogo']);
                Route::middleware('modulo:negocios,gestionar')->group(function () {
                    Route::post('surtido', [SurtidoDeLaTiendaApiController::class, 'agregar']);
                    Route::put('surtido/{producto}', [SurtidoDeLaTiendaApiController::class, 'actualizar'])->whereNumber('producto');
                    Route::post('surtido/{producto}/retirar', [SurtidoDeLaTiendaApiController::class, 'retirar'])->whereNumber('producto');
                });
                Route::get('equipo/bitacora', [EquipoDeLaTiendaApiController::class, 'bitacora']);
                Route::post('equipo/{userId}/desactivar', [EquipoDeLaTiendaApiController::class, 'desactivar'])
                    ->whereNumber('userId')->middleware('modulo:negocios,gestionar');
            });
            Route::get('{id}/modulos', [TiendasApiController::class, 'modulos'])->whereNumber('id');
            Route::put('{id}/modulos', [TiendasApiController::class, 'guardarModulos'])
                ->whereNumber('id')->middleware('modulo:negocios,gestionar');
        });
        // Cobros que Bold hizo sin pedido que los esperara: mueven plata, así que piden `gestionar`.
        Route::post('payments/{id}/sin-capturar/devolver', [CobrosSinPedidoApiController::class, 'devolver'])
            ->whereNumber('id')->middleware(['modulo:pagos,gestionar', 'idempotente']);
        Route::post('payments/{id}/sin-capturar/asignar', [CobrosSinPedidoApiController::class, 'asignar'])
            ->whereNumber('id')->middleware(['modulo:pagos,gestionar', 'idempotente']);
        Route::post('payments/{id}/sin-capturar/descartar', [CobrosSinPedidoApiController::class, 'descartar'])
            ->whereNumber('id')->middleware(['modulo:pagos,gestionar', 'idempotente']);
        // El cuadre diario con Bold (ADR-009 hecho 42): ver pide `ver`; resolver o recuadrar, `gestionar`.
        Route::get('payments/cuadres', [CuadreConBoldApiController::class, 'index'])->middleware('modulo:pagos');
        Route::get('payments/cuadres/{id}', [CuadreConBoldApiController::class, 'show'])->whereNumber('id')->middleware('modulo:pagos');
        Route::post('payments/cuadres/correr', [CuadreConBoldApiController::class, 'correr'])->middleware('modulo:pagos,gestionar');
        Route::post('payments/cuadres/renglones/{id}/resolver', [CuadreConBoldApiController::class, 'resolver'])
            ->whereNumber('id')->middleware('modulo:pagos,gestionar');
        Route::post('payments/{id}/consultar-bold', [PagosApiController::class, 'consultarEnBold'])
            ->whereNumber('id')->middleware(['modulo:pagos,gestionar', 'idempotente']);
        // Devoluciones atascadas: mueven plata, así que piden `gestionar` y aceptan `Idempotency-Key`.
        Route::post('payments/refunds/{id}/reintentar', [PagosApiController::class, 'reintentarDevolucion'])
            ->whereNumber('id')->middleware(['modulo:pagos,gestionar', 'idempotente']);
        Route::post('payments/refunds/{id}/hecha', [PagosApiController::class, 'marcarDevolucionHecha'])
            ->whereNumber('id')->middleware(['modulo:pagos,gestionar', 'idempotente']);

        Route::get('reviews', [ResenasApiController::class, 'reviews'])->middleware('modulo:resenas');
        Route::delete('reviews', [ResenasApiController::class, 'deleteReview'])->middleware('modulo:resenas,gestionar');
        // En lote: moderar es un trabajo por tandas, y de a una son cuatro clics
        // por reseña. Con tope de 100 por petición.
        Route::delete('reviews/lote', [ResenasApiController::class, 'deleteReviews'])->middleware('modulo:resenas,gestionar');
        // Ocultar se deshace y deja quién y por qué; una o varias por petición (tope 100).
        Route::post('reviews/ocultar', [ResenasApiController::class, 'ocultar'])->middleware('modulo:resenas,gestionar');
        Route::post('reviews/restaurar', [ResenasApiController::class, 'restaurar'])->middleware('modulo:resenas,gestionar');

        /*
         * Las cuatro van detrás de `categorias`, que NO es `modulo:categorias`:
         * es el middleware que mira el `scope` de la peticion y exige
         * `categorias` o `categorias-negocio` segun cual de los dos catalogos
         * se este tocando. Con la clave fija, `categorias-negocio` era un
         * modulo de la matriz que no protegia ninguna ruta.
         */
        Route::middleware('categorias')->group(function () {
            Route::get('categories', [CategoriasApiController::class, 'categories']);
            Route::post('categories', [CategoriasApiController::class, 'storeCategory']);
            Route::put('categories', [CategoriasApiController::class, 'updateCategory']);
            Route::delete('categories', [CategoriasApiController::class, 'deleteCategory']);
        });

        // La definición vive en el tipo y el valor en cada negocio; se administran desde «Cat. de negocio».
        Route::get('business-categories/{id}/fields', [CamposDeTipoDeNegocioController::class, 'index'])
            ->whereNumber('id')->middleware('modulo:categorias-negocio|negocios'); // La ficha del negocio también los lee.
        Route::post('business-categories/{id}/fields', [CamposDeTipoDeNegocioController::class, 'store'])
            ->whereNumber('id')->middleware('modulo:categorias-negocio,gestionar');
        Route::put('business-category-fields/{field}', [CamposDeTipoDeNegocioController::class, 'update'])
            ->whereNumber('field')->middleware('modulo:categorias-negocio,gestionar');
        Route::delete('business-category-fields/{field}', [CamposDeTipoDeNegocioController::class, 'destroy'])
            ->whereNumber('field')->middleware('modulo:categorias-negocio,gestionar');

        Route::get('complexes', [ConjuntosApiController::class, 'complexes'])->middleware('modulo:conjuntos');
        Route::post('complexes', [ConjuntosApiController::class, 'storeComplex'])->middleware('modulo:conjuntos,gestionar');
        Route::put('complexes/{id}', [ConjuntosApiController::class, 'updateComplex'])->middleware('modulo:conjuntos,gestionar');
        Route::delete('complexes/{id}', [ConjuntosApiController::class, 'deleteComplex'])->middleware('modulo:conjuntos,gestionar');

        /*
         * El personal del conjunto: quién lo administra y quién está en la
         * portería. Va bajo el módulo `conjuntos` y no bajo `usuarios` a
         * propósito: quien administra los conjuntos es quien tiene que poder
         * darles un responsable, y hasta ahora eso solo se podía por consola
         * (`php artisan conjunto:dueno`).
         */
        Route::get('complexes/{id}/staff', [ConjuntosApiController::class, 'complexStaff'])->middleware('modulo:conjuntos');

        // Lo que cada conjunto lleva en Aliados, visto y atendido desde el panel.
        Route::prefix('complexes/{id}')->whereNumber('id')->group(function () {
            Route::get('modulos', [ModulosDelConjuntoController::class, 'index'])->middleware('modulo:conjuntos');
            Route::put('modulos', [ModulosDelConjuntoController::class, 'cambiar'])->middleware('modulo:conjuntos,gestionar');
            Route::get('cartelera', [OperacionDelConjuntoApiController::class, 'cartelera'])->middleware('modulo:conjuntos');
            Route::post('cartelera/{comunicado}/retirar', [OperacionDelConjuntoApiController::class, 'retirarComunicado'])
                ->whereNumber('comunicado')->middleware('modulo:conjuntos,gestionar');
            Route::put('cartelera/{comunicado}', [OperacionDelConjuntoApiController::class, 'editarComunicado'])
                ->whereNumber('comunicado')->middleware('modulo:conjuntos,gestionar');
            Route::get('paquetes', [OperacionDelConjuntoApiController::class, 'paquetes'])->middleware('modulo:conjuntos');
            Route::get('zonas', [OperacionDelConjuntoApiController::class, 'zonas'])->middleware('modulo:conjuntos');
            Route::get('zonas/reservas', [OperacionDelConjuntoApiController::class, 'reservas'])->middleware('modulo:conjuntos');
            Route::get('celadores', [OperacionDelConjuntoApiController::class, 'celadores'])->middleware('modulo:conjuntos');
            Route::post('celadores', [OperacionDelConjuntoApiController::class, 'crearCelador'])
                ->middleware(['modulo:conjuntos,gestionar', 'throttle:10,1']);
            Route::put('celadores/{celador}', [OperacionDelConjuntoApiController::class, 'cambiarCelador'])
                ->whereNumber('celador')->middleware('modulo:conjuntos,gestionar');
            Route::get('entradas', [OperacionDelConjuntoApiController::class, 'entradas'])->middleware('modulo:conjuntos');
            Route::get('autorizaciones', [OperacionDelConjuntoApiController::class, 'autorizaciones'])->middleware('modulo:conjuntos');
            // Quién estuvo en la puerta y lo que hizo cada celador, como lo ve el administrador.
            Route::get('turnos', [OperacionDelConjuntoApiController::class, 'turnos'])->middleware('modulo:conjuntos');
            Route::get('celadores/{celador}/historial', [OperacionDelConjuntoApiController::class, 'historialDelCelador'])
                ->whereNumber('celador')->middleware('modulo:conjuntos');
        });
        Route::post('complexes/{id}/owner', [ConjuntosApiController::class, 'assignComplexOwner'])->middleware('modulo:conjuntos,gestionar');

        // Torres y apartamentos: se corrigen desde el panel; apagar no borra, y con residentes no se apaga.
        Route::get('complexes/{id}/units', [UnidadesDelConjuntoController::class, 'index'])
            ->whereNumber('id')->middleware('modulo:conjuntos');
        Route::post('complexes/{id}/towers', [UnidadesDelConjuntoController::class, 'storeTower'])
            ->whereNumber('id')->middleware('modulo:conjuntos,gestionar');
        Route::put('complex-towers/{tower}', [UnidadesDelConjuntoController::class, 'updateTower'])
            ->whereNumber('tower')->middleware('modulo:conjuntos,gestionar');
        Route::post('complex-towers/{tower}/units', [UnidadesDelConjuntoController::class, 'storeUnits'])
            ->whereNumber('tower')->middleware('modulo:conjuntos,gestionar');
        Route::put('complex-units/{unit}', [UnidadesDelConjuntoController::class, 'updateUnit'])
            ->whereNumber('unit')->middleware('modulo:conjuntos,gestionar');

        // Confirmar quién vive: lo hace el administrador desde Aliados; la central cubre donde no hay.
        Route::get('complexes/{id}/residents', [ResidentesDelConjuntoController::class, 'index'])
            ->whereNumber('id')->middleware('modulo:conjuntos');
        Route::post('complexes/{id}/residents/{address}/confirmar', [ResidentesDelConjuntoController::class, 'confirmar'])
            ->whereNumber(['id', 'address'])->middleware('modulo:conjuntos,gestionar');
        Route::post('complexes/{id}/residents/{address}/rechazar', [ResidentesDelConjuntoController::class, 'rechazar'])
            ->whereNumber(['id', 'address'])->middleware('modulo:conjuntos,gestionar');

        /*
        |------------------------------------------------------------------
        | ROLES Y ACCESOS
        |------------------------------------------------------------------
        | La llave que reparte todas las demás. Exige `gestionar` incluso para
        | listar: ver el mapa completo de quién puede qué ya es información
        | que solo le corresponde a Tecnología.
        */
        Route::middleware('modulo:areas,gestionar')->group(function () {
            Route::get('areas', [AreasApiController::class, 'index']);
            Route::post('areas', [AreasApiController::class, 'store']);
            Route::put('areas/{id}', [AreasApiController::class, 'update']);
            Route::delete('areas/{id}', [AreasApiController::class, 'destroy']);

            Route::get('areas-members', [AreasApiController::class, 'miembros']);
            Route::put('areas-members/{userId}', [AreasApiController::class, 'asignarArea']);
        });

        Route::get('owners', [PropietariosApiController::class, 'owners'])->middleware('modulo:propietarios');
        Route::get('owners/options', [PropietariosApiController::class, 'ownerOptions'])->middleware('modulo:propietarios');
        Route::post('owners', [PropietariosApiController::class, 'storeOwner'])->middleware('modulo:propietarios,gestionar');
        Route::put('owners/{id}', [PropietariosApiController::class, 'updateOwner'])->middleware('modulo:propietarios,gestionar');

        Route::get('chats', [ChatsApiController::class, 'chats'])->middleware('modulo:chats');
        // Las denuncias del tendero desde el chat: antes quedaban guardadas sin que nadie las viera.
        Route::get('chats/denuncias', [DenunciasDeChatApiController::class, 'index'])->middleware('modulo:chats');
        Route::get('chats/denuncias/{id}', [DenunciasDeChatApiController::class, 'show'])
            ->whereNumber('id')->middleware('modulo:chats');
        Route::put('chats/denuncias/{id}', [DenunciasDeChatApiController::class, 'update'])
            ->whereNumber('id')->middleware('modulo:chats,gestionar');
        Route::get('preordenes/resumen', [ChatsApiController::class, 'preordenes'])->middleware('modulo:chats');
        Route::get('preordenes/{id}', [ChatsApiController::class, 'preorden'])->whereNumber('id')->middleware('modulo:chats');
        Route::get('chats/{chatId}/messages', [ChatsApiController::class, 'chatMessages'])->middleware('modulo:chats');
        Route::post('chats/{chatId}/soporte', [ChatsApiController::class, 'mensajeDeSoporte'])->whereNumber('chatId')->middleware(['modulo:chats,gestionar', 'throttle:30,1']);

        Route::get('audits', [AuditoriaApiController::class, 'audits'])->middleware('modulo:auditoria');

        // Lo que se rompio en el telefono de alguien. Lo manda el
        // `ErrorBoundary` de la app a `POST /v1/app/errores`.
        Route::get('fallos', [FallosDeLaAppApiController::class, 'fallos'])->middleware('modulo:fallos');
        Route::get('fallos/resumen', [FallosDeLaAppApiController::class, 'resumen'])->middleware('modulo:fallos');
        // Resuelto o ignorado (con nota), por filas o por el grupo mensaje + pantalla.
        Route::post('fallos/marcar', [FallosDeLaAppApiController::class, 'marcar'])->middleware('modulo:fallos,gestionar');

        /*
         * Va ANTES que `reports/{kind}`: si fuera después, `{kind}` se comería
         * "desglose" y respondería "tipo de reporte no válido".
         */
        Route::get('reports-desglose', [ReportesApiController::class, 'desglose'])
            ->middleware('modulo:reportes.financiero');
        // El informe con la marca (PDF o Excel); arma cinco reportes, así que se le pone techo.
        Route::get('reports-informe', [ReportesApiController::class, 'informe'])
            ->middleware(['reporte', 'throttle:10,1']);
        Route::post('reports-informe/enviar', [ReportesApiController::class, 'enviarInforme'])
            ->middleware(['reporte', 'throttle:5,1']);
        Route::get('reports-metas', [ReportesApiController::class, 'metas'])
            ->middleware(['modulo:reportes.financiero', 'modulo:reportes.operacional']);
        // Las reglas de negocio que no son técnicas: cada área fija las suyas sin abrir Ajustes.
        foreach ([
            'metas' => ['modulo:reportes.metas', 'modulo:reportes.metas,gestionar'],
            'referidos' => ['modulo:comercial.referidos', 'modulo:comercial.referidos,gestionar'],
            'impulsadores' => ['modulo:comercial.impulsadores', 'modulo:comercial.impulsadores,gestionar'],
        ] as $grupo => [$ver, $gestionar]) {
            Route::get("ajustes-del-area/{$grupo}", [AjustesDelAreaController::class, 'ver'])
                ->defaults('grupo', $grupo)->middleware($ver);
            Route::put("ajustes-del-area/{$grupo}", [AjustesDelAreaController::class, 'guardar'])
                ->defaults('grupo', $grupo)->middleware($gestionar);
        }
        // Qué mirar para decidir arriba de cada módulo, con el permiso de ese módulo.
        foreach (LecturaDeModulos::MODULOS as $modulo => $permiso) {
            Route::get("lectura/{$modulo}", LecturaDelModuloController::class)
                ->defaults('modulo', $modulo)->middleware("modulo:{$permiso}");
        }
        Route::get('reports-cohortes', [ReportesApiController::class, 'cohortes'])->middleware('modulo:reportes.comercial');

        Route::get('reports-opciones', [OpcionesDeFiltroController::class, 'reportes'])->middleware('reporte');
        Route::get('reports/{kind}', [ReportesApiController::class, 'report'])->middleware('reporte');
        // El libro de Excel multi-hoja. Vivía en el panel anterior en Blade, con
        // sesión web y sin autorización por área; acá queda detrás del módulo.
        Route::get('reports/{kind}/excel', ReportesExcelController::class)->middleware('reporte');

        /*
        |------------------------------------------------------------------
        | SST · CALIDAD · CONTABILIDAD
        |------------------------------------------------------------------
        | Comparten controlador porque comparten forma, pero NO permisos: cada
        | bloque va detrás de su propio módulo, así que SST no alcanza las
        | liquidaciones aunque el código viva al lado.
        */
        Route::prefix('sst')->group(function () {
            Route::get('documentos', [DocumentosApiController::class, 'documentos'])->middleware('modulo:sst.documentos');
            Route::post('documentos', [DocumentosApiController::class, 'storeDocumento'])->middleware('modulo:sst.documentos,gestionar');
            Route::put('documentos/{id}', [DocumentosApiController::class, 'updateDocumento'])->middleware('modulo:sst.documentos,gestionar');
            Route::delete('documentos/{id}', [DocumentosApiController::class, 'deleteDocumento'])->middleware('modulo:sst.documentos,gestionar');

            Route::get('incidentes', [IncidentesApiController::class, 'incidentes'])->middleware('modulo:sst.incidentes');
            Route::post('incidentes', [IncidentesApiController::class, 'storeIncidente'])->middleware('modulo:sst.incidentes,gestionar');
            Route::put('incidentes/{id}', [IncidentesApiController::class, 'updateIncidente'])->middleware('modulo:sst.incidentes,gestionar');
        });

        Route::prefix('pqrs')->group(function () {
            Route::get('/', [PqrsApiController::class, 'pqrs'])->middleware('modulo:pqrs');
            Route::post('/', [PqrsApiController::class, 'storePqrs'])->middleware('modulo:pqrs,gestionar');
            Route::get('responsables', [PqrsApiController::class, 'responsables'])->middleware('modulo:pqrs,gestionar');
            Route::get('{id}', [PqrsApiController::class, 'showPqrs'])->middleware('modulo:pqrs');
            Route::get('{id}/historial', [PqrsApiController::class, 'historialPqrs'])->whereNumber('id')->middleware('modulo:pqrs');
            Route::put('{id}', [PqrsApiController::class, 'updatePqrs'])->middleware('modulo:pqrs,gestionar');
            Route::post('{id}/notes', [PqrsApiController::class, 'addPqrsNote'])->middleware('modulo:pqrs,gestionar');
            // Si el caso es un cambio de torres de un conjunto, se ve y se aplica desde el PQRS.
            Route::get('{id}/cambio-de-forma', [CambiosDeFormaApiController::class, 'delPqrs'])
                ->whereNumber('id')->middleware('modulo:pqrs');
            Route::post('cambios-de-forma/{id}/aplicar', [CambiosDeFormaApiController::class, 'aplicar'])
                ->whereNumber('id')->middleware(['modulo:pqrs,gestionar', 'modulo:conjuntos,gestionar']);
        });

        /*
         * Las solicitudes de la web. Sin `store`: nacen en el formulario
         * público y no tiene sentido crear una a mano desde el panel; lo que
         * se hace acá es atenderlas.
         */
        Route::prefix('solicitudes')->group(function () {
            Route::get('/', [SolicitudesApiController::class, 'solicitudes'])->middleware('modulo:solicitudes');
            Route::get('responsables', [PqrsApiController::class, 'responsables'])->middleware('modulo:solicitudes,gestionar');
            Route::get('{id}', [SolicitudesApiController::class, 'showSolicitud'])->middleware('modulo:solicitudes');
            Route::get('{id}/historial', [SolicitudesApiController::class, 'historialSolicitud'])->whereNumber('id')->middleware('modulo:solicitudes');
            Route::get('{id}/adjunto', [SolicitudesApiController::class, 'adjuntoSolicitud'])->middleware('modulo:solicitudes');
            Route::put('{id}', [SolicitudesApiController::class, 'updateSolicitud'])->middleware('modulo:solicitudes,gestionar');
            Route::post('{id}/eliminar-cuenta', [SolicitudesApiController::class, 'eliminarCuenta'])
                ->whereNumber('id')->middleware('modulo:solicitudes,gestionar');
        });

        /*
         * Efectivo en la calle. `saldos` responde la pregunta que antes no se
         * podía hacer: cuánto dinero nuestro tiene encima cada domiciliario.
         */
        Route::middleware('modulo:efectivo')->group(function () {
            Route::get('cash-deposits', [EfectivoController::class, 'index']);
            Route::get('cash-balances', [EfectivoController::class, 'saldos']);
        });

        // El equipo registra un pago del domiciliario (lo crea y lo confirma).
        Route::post('cash-deposits', [EfectivoController::class, 'registrar'])
            ->middleware('modulo:efectivo,gestionar');

        Route::put('cash-deposits/{id}', [EfectivoController::class, 'resolver'])
            ->middleware('modulo:efectivo,gestionar');

        Route::prefix('settlements')->group(function () {
            Route::get('/', [OperacionApiController::class, 'liquidaciones'])->middleware('modulo:liquidaciones');
            Route::post('/', [OperacionApiController::class, 'generarLiquidacion'])->middleware('modulo:liquidaciones,gestionar');
            Route::get('sin-corte', [OperacionApiController::class, 'ventasSinCorte'])->middleware('modulo:liquidaciones');
            Route::get('{id}', [OperacionApiController::class, 'showLiquidacion'])->middleware('modulo:liquidaciones');
            Route::put('{id}', [OperacionApiController::class, 'updateLiquidacion'])->middleware('modulo:liquidaciones,gestionar');
            Route::delete('{id}', [OperacionApiController::class, 'deleteLiquidacion'])->middleware('modulo:liquidaciones,gestionar');
            // ADR-009 §2: cada giro del corte aprobado va aparte, con su referencia, hasta el tope.
            Route::post('{id}/payouts', [OperacionApiController::class, 'registrarGiro'])
                ->whereNumber('id')->middleware(['modulo:liquidaciones,gestionar', 'idempotente']);
            Route::post('{id}/adjustments', [OperacionApiController::class, 'registrarAjuste'])
                ->whereNumber('id')->middleware(['modulo:liquidaciones,gestionar', 'idempotente']);
            Route::delete('{id}/adjustments/{ajuste}', [OperacionApiController::class, 'anularAjuste'])
                ->whereNumber(['id', 'ajuste'])->middleware('modulo:liquidaciones,gestionar');
        });

        /*
        |------------------------------------------------------------------
        | MARKETING
        |------------------------------------------------------------------
        | Mismo prefijo y mismo middleware `admin` que el resto del panel:
        | desde afuera es la misma API. Cambia solo el controlador, porque
        | AdminApiController ya es demasiado grande para seguir creciendo.
        |
        | La contraparte pública de estos endpoints —lo que consultan la app
        | y la web— está arriba, bajo `ads/*`.
        */
        Route::prefix('marketing')->group(function () {
            Route::get('overview', [MarketingApiController::class, 'overview'])
                ->middleware('modulo:marketing');

            // «Veci invita Veci» (P14): monitor de quién invitó a quién y premios dados.
            Route::get('referidos', [ReferidosApiController::class, 'index'])->middleware('modulo:comercial.referidos');

            Route::get('advertisers', [AnunciantesApiController::class, 'advertisers'])->middleware('modulo:marketing.anunciantes');
            Route::post('advertisers', [AnunciantesApiController::class, 'storeAdvertiser'])->middleware('modulo:marketing.anunciantes,gestionar');
            Route::put('advertisers/{id}', [AnunciantesApiController::class, 'updateAdvertiser'])->middleware('modulo:marketing.anunciantes,gestionar');
            Route::delete('advertisers/{id}', [AnunciantesApiController::class, 'deleteAdvertiser'])->middleware('modulo:marketing.anunciantes,gestionar');

            Route::get('campaigns', [CampanasApiController::class, 'campaigns'])->middleware('modulo:marketing.campanas');
            Route::post('campaigns', [CampanasApiController::class, 'storeCampaign'])->middleware('modulo:marketing.campanas,gestionar');
            Route::put('campaigns/{id}', [CampanasApiController::class, 'updateCampaign'])->middleware('modulo:marketing.campanas,gestionar');
            Route::delete('campaigns/{id}', [CampanasApiController::class, 'deleteCampaign'])->middleware('modulo:marketing.campanas,gestionar');

            Route::get('banners', [BannersApiController::class, 'banners'])->middleware('modulo:marketing.banners');
            Route::post('banners', [BannersApiController::class, 'storeBanner'])->middleware('modulo:marketing.banners,gestionar');
            Route::get('banners/{id}', [BannersApiController::class, 'showBanner'])->middleware('modulo:marketing.banners');
            Route::put('banners/{id}', [BannersApiController::class, 'updateBanner'])->middleware('modulo:marketing.banners,gestionar');
            Route::delete('banners/{id}', [BannersApiController::class, 'deleteBanner'])->middleware('modulo:marketing.banners,gestionar');
            Route::get('banners/{id}/metrics', [BannersApiController::class, 'bannerMetrics'])->middleware('modulo:marketing.banners');

            Route::get('coupons', [CuponesApiController::class, 'coupons'])->middleware('modulo:marketing.cupones');
            Route::post('coupons', [CuponesApiController::class, 'storeCoupon'])->middleware('modulo:marketing.cupones,gestionar');
            Route::put('coupons/{id}', [CuponesApiController::class, 'updateCoupon'])->middleware('modulo:marketing.cupones,gestionar');
            Route::delete('coupons/{id}', [CuponesApiController::class, 'deleteCoupon'])->middleware('modulo:marketing.cupones,gestionar');
            Route::get('coupons/{id}/redemptions', [CuponesApiController::class, 'couponRedemptions'])->middleware('modulo:marketing.cupones');

            Route::get('featured', [DestacadosApiController::class, 'featured'])->middleware('modulo:marketing.destacados');
            Route::post('featured', [DestacadosApiController::class, 'storeFeatured'])->middleware('modulo:marketing.destacados,gestionar');
            Route::put('featured/{id}', [DestacadosApiController::class, 'updateFeatured'])->middleware('modulo:marketing.destacados,gestionar');
            Route::delete('featured/{id}', [DestacadosApiController::class, 'deleteFeatured'])->middleware('modulo:marketing.destacados,gestionar');

            Route::get('push', [MarketingApiController::class, 'pushCampaigns'])->middleware('modulo:marketing.notificaciones');
            Route::post('push', [MarketingApiController::class, 'storePushCampaign'])->middleware('modulo:marketing.notificaciones,gestionar');
            Route::post('push/preview', [MarketingApiController::class, 'pushPreview'])->middleware('modulo:marketing.notificaciones');
            Route::get('push/diarios', [MensajesDeTodosLosDiasController::class, 'index'])->middleware('modulo:marketing.notificaciones');
            Route::put('push/diarios/{id}', [MensajesDeTodosLosDiasController::class, 'horario'])->whereNumber('id')->middleware('modulo:marketing.notificaciones,gestionar');
            Route::post('push/diarios/{id}/mensajes', [MensajesDeTodosLosDiasController::class, 'crear'])->whereNumber('id')->middleware('modulo:marketing.notificaciones,gestionar');
            Route::put('push/diarios/mensajes/{id}', [MensajesDeTodosLosDiasController::class, 'editar'])->whereNumber('id')->middleware('modulo:marketing.notificaciones,gestionar');
            Route::delete('push/diarios/mensajes/{id}', [MensajesDeTodosLosDiasController::class, 'borrar'])->whereNumber('id')->middleware('modulo:marketing.notificaciones,gestionar');
            Route::put('push/{id}', [MarketingApiController::class, 'updatePushCampaign'])->middleware('modulo:marketing.notificaciones,gestionar');
            Route::post('push/{id}/send', [MarketingApiController::class, 'sendPushCampaign'])->middleware('modulo:marketing.notificaciones,gestionar');
            Route::post('push/{id}/cancel', [MarketingApiController::class, 'cancelPushCampaign'])->middleware('modulo:marketing.notificaciones,gestionar');
            Route::post('push/{id}/withdraw', [MarketingApiController::class, 'withdrawPushCampaign'])->middleware('modulo:marketing.notificaciones,gestionar');
        });
    });
});

<?php

use App\Http\Controllers\Auth\VerificacionDeCorreoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| RUTAS WEB
|--------------------------------------------------------------------------
|
| Acá queda MUY poco a propósito. La administración vive entera en el panel de
| React contra `/v1/admin/*`, y la aplicación móvil contra el resto del API.
| Lo que sobrevive en el servidor web son tres cosas que necesitan una página
| de verdad: la portada pública, la verificación de correo y la recuperación de
| contraseña (el enlace del correo tiene que abrir en algún sitio).
|
| POR QUÉ SE RETIRÓ EL PANEL ANTERIOR EN BLADE
|
| Había un segundo administrador completo colgado de acá —negocios,
| domiciliarios, categorías, conjuntos, productos, propietarios y reportes— y
| su único guardia era `auth`. Ni rol ni módulo ni área: toda la autorización
| que se construyó (`admin` + `modulo:<clave>` + nivel de acceso) protege
| `/v1/admin/*` y no llegaba hasta acá.
|
| El login web autentica con `Auth::attempt` contra la tabla `user` sin filtrar
| por rol, y en esa tabla están también los compradores y los domiciliarios. El
| resultado era que cualquier comprador, con su propio correo y su clave, podía
| entrar a `/admin/negocios`, editar y borrar registros, y descargarse el
| reporte financiero de la plataforma.
|
| No se le puso el middleware que le faltaba: se retiró. Todo lo que hacía está
| en el panel nuevo, así que mantener dos administradores en paralelo era
| duplicar el trabajo de cada cambio y dejar abierta una puerta que nadie mira.
| Los libros de Excel, que era lo único que solo existía acá, se movieron a
| `/v1/admin/reports/{kind}/excel`, detrás de `modulo:reportes`.
|
| Los controladores (`App\Http\Controllers\Admin\*`, sin contar `Admin\Api`) y
| las vistas (`resources/views/admin`) se borraron en el mismo cambio.
*/

/*
 * LA RAÍZ REDIRIGE AL SITIO PÚBLICO.
 *
 * Acá vivía la landing vieja en Blade, la de la plantilla comprada. Ya no:
 * el sitio público es `EnviaYa_Landing`, un proyecto aparte que se despliega
 * solo. Mantener dos landings significaba que cambiar un texto obligaba a
 * acordarse de las dos, y la de acá se quedó atrás hace meses.
 *
 * Se redirige en vez de devolver 404 porque quien llega a la raíz del API por
 * un enlace viejo o escribiendo el dominio a mano debería acabar donde está el
 * contenido, no en una página de error.
 */
Route::get('/', function () {
    return redirect()->away(config('services.sitio.url'));
});

// --- Verificación de correo de la app móvil (token propio, no el firmado de
//     Laravel: la app abre este enlace desde el correo). ---
Route::get('/verify-email', [VerificacionDeCorreoController::class, 'verify'])
    ->name('verify.email');

// Pedir otro enlace desde la misma página de error, sin tener que ir a la app.
// Mismo límite que el reenvío del API: 10 por minuto (ver routes/api.php).
Route::post('/verify-email/reenviar', [VerificacionDeCorreoController::class, 'reenviarDesdeLaWeb'])
    ->middleware('throttle:10,1')
    ->name('verify.email.reenviar');

require __DIR__.'/auth.php';

<?php

use App\Models\IdempotencyKey;
use App\Support\Alertas\Latido;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Tareas programadas
|--------------------------------------------------------------------------
|
| Para que esto corra en el servidor hace falta UNA línea en el cron:
|
|     * * * * * cd /ruta/del/proyecto && php artisan schedule:run >> /dev/null 2>&1
|
| Sin ella nada de acá se ejecuta, y el resumen diario queda como un comando
| que hay que acordarse de lanzar — es decir, como no tenerlo.
*/

// A las 7 de la mañana, hora de Colombia: antes de que arranque la operación,
// para que lo urgente se atienda el mismo día y no al siguiente.
Schedule::command('resumen:diario')
    ->dailyAt('07:00')
    ->timezone('America/Bogota')
    // Sin solapamiento: si un envío se atasca, el del día siguiente no arranca
    // encima y manda todo dos veces.
    ->withoutOverlapping();

/*
| Copias de seguridad.
|
| Limpiar antes de copiar, y no al revés: si el disco está lleno, la copia
| nueva falla y encima se queda sin espacio para el intento siguiente.
|
| `monitor:backups` es lo que convierte esto en un respaldo de verdad: revisa
| que la última copia exista y no esté vacía. Sin esa comprobación, un fallo
| silencioso en la copia se descubre el día que hay que restaurar.
*/
Schedule::command('backup:clean')
    ->dailyAt('02:00')
    ->timezone('America/Bogota');

Schedule::command('backup:run')
    ->dailyAt('02:30')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

// RPO de una hora: solo la base, a otra carpeta del mismo bucket, y se guardan 48 horas.
Schedule::command('respaldos:horario')
    ->hourlyAt(15)
    ->withoutOverlapping(50);

// Una vez al mes se restaura la última copia en una base desechable y se manda el resultado.
Schedule::command('respaldos:probar-restauracion')
    ->monthlyOn(2, '05:00')
    ->timezone('America/Bogota')
    ->withoutOverlapping(180);

Schedule::command('backup:monitor')
    ->dailyAt('08:00')
    ->timezone('America/Bogota');

/*
| Que los trabajos en cola se esten procesando.
|
| LO QUE ESTO CIERRA: noventa y cuatro trabajos llevaban en la cola desde el 8
| de septiembre con cero intentos --ochenta avisos push, siete trazados de ruta
| y siete cargas de catalogo-- y no habia forma de enterarse. Encolar siempre
| funciona, asi que la peticion del comprador acaba bien; lo que deja de pasar
| es lo de despues, en tres pantallas distintas y sin un solo error.
|
| A las 07:45, justo despues del resumen de las 07:00: si alguien va a abrir el
| correo de la operacion por la maniana, los dos avisos llegan juntos.
|
| `--avisar` manda correo cuando algo esta mal. Sin eso la salida se va a
| /dev/null y el comando no vigila nada.
*/
Schedule::command('colas:comprobar --avisar')
    ->dailyAt('07:45')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

/*
| Liquidaciones del día anterior, en borrador.
|
| A las 3 de la mañana: después de la copia de seguridad —para que el respaldo
| no incluya un corte a medias— y antes del resumen de las 7, para que quien lo
| abra ya vea el saldo del día.
|
| Ayer y no hoy: a esa hora el día de hoy sigue abierto, y liquidar un día a
| medias obligaría a un segundo corte por los pedidos de la tarde.
|
| El comando es idempotente: descarta los pedidos que ya estén en otro corte
| vivo, así que un reintento no duplica nada.
*/
Schedule::command('liquidaciones:diarias')
    ->dailyAt('03:00')
    ->timezone('America/Bogota')
    ->withoutOverlapping()
    ->after(fn () => Latido::marcar('liquidaciones:diarias'));

/*
| Poda de la auditoria.
|
| `audits` guarda una fila por cada cambio de cada modelo auditable, con el
| antes y el despues en JSON: 1,7 kB por fila medidos en esta base. Sin poda
| crece indefinidamente, y a mil cambios al dia son unos 600 MB al anio.
|
| Mensual y no diaria: se conserva un horizonte de dos anios, asi que lo que
| sobra en un dia cualquiera son las filas de un solo dia de hace dos anios. No
| hay prisa, y una tarea que corre poco molesta poco.
|
| El domingo 1 a las 4 de la maniana: despues de la copia de seguridad, para
| que lo podado quede respaldado al menos una vez mas, y en el dia de menos
| pedidos.
*/
Schedule::command('auditoria:podar')
    ->monthlyOn(1, '04:00')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Las ubicaciones de los repartos, a los noventa dias
|--------------------------------------------------------------------------
|
| El acuerdo de vinculacion que firma el domiciliario DECLARA ese plazo. Sin
| esta linea, el contrato diria una cosa y la base guardaria la otra para
| siempre: es la clase de desajuste que convierte un documento de respaldo en
| una prueba en contra.
|
| Todas las noches a las cuatro. No es una poda mensual como la de auditoria
| porque esto crece a una fila por minuto por domiciliario en reparto, y
| porque un plazo de conservacion declarado se cumple el dia que vence, no el
| primero del mes siguiente.
*/
Schedule::command('ubicaciones:podar')
    ->dailyAt('04:00')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

// Los avisos programados y las alertas de cada conjunto, dentro de su horario.
Schedule::command('conjuntos:avisos')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// La cuota del mes, los intereses y las multas en firme, en el horario de cada conjunto.
Schedule::command('conjuntos:cobros')
    ->hourlyAt(7)
    ->withoutOverlapping(30);

// El vehículo de una visita que ya debe salir: suena en la portería y llega a la campana.
Schedule::command('porteria:vehiculos-sin-salir')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// Los visitantes de portería pierden nombre, documento y contacto al año (ADR-008 §2, Ley 1581).
Schedule::command('visitantes:anonimizar')
    ->dailyAt('04:10')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

// Un resumen por tienda a primera hora, antes de abrir: lo que se acaba y lo que vence.
Schedule::command('inventario:avisar')
    ->dailyAt('06:30')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

// La foto del paquete solo sirve mientras se aclara la entrega: a los 90 días sobra.
Schedule::command('paquetes:podar-fotos')
    ->dailyAt('04:12')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

// Las fotos y placas de casos y mudanzas ya terminados no se guardan más de lo necesario.
Schedule::command('conjuntos:podar-casos')
    ->dailyAt('04:16')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

// Los PQRS resueltos sin seguimiento nuevo en los días del ajuste se cierran solos.
Schedule::command('pqrs:cerrar-resueltos')
    ->dailyAt('07:05')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

// ADR-008 §3: los avisos leídos de más de 90 días; después de la poda de ubicaciones.
Schedule::command('avisos:podar')
    ->dailyAt('04:15')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

/*
| Los pedidos programados, media hora antes: a la tienda se le recuerda y, si
| va a domicilio, se anuncia a los domiciliarios. Cada minuto para que el aviso
| no llegue tarde; marca `recordado_at` y no repite.
*/
Schedule::command('pedidos:recordar-programados')
    ->everyMinute()
    ->withoutOverlapping()
    ->after(fn () => Latido::marcar('pedidos:recordar-programados'));

// Antes que el envío: deja la campaña del mensaje del día y el envío la manda ese mismo minuto.
Schedule::command('push:mensajes-del-dia')
    ->everyMinute()
    ->withoutOverlapping(5);

// Candado de 10 min: si un despliegue corta la tarea, no queda parada un día entero.
Schedule::command('push:enviar-programadas')
    ->everyMinute()
    ->withoutOverlapping(10);

// ADR-006 hecho 14: el cobro en línea que nadie pagó en una hora se captura o suelta lo apartado; el QR de la puerta, a sus 10 min + 2.
Schedule::command('pagos:vencer-cobros')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->after(fn () => Latido::marcar('pagos:vencer-cobros'));

// La preorden confirmada sin pagar en una hora se anula y el cliente recibe el aviso.
Schedule::command('preordenes:vencer')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->after(fn () => Latido::marcar('preordenes:vencer'));

// ADR-006 hecho 6: el reembolso que Bold está revisando se cierra cuando Bold lo aprueba o rechaza.
Schedule::command('pagos:consultar-devoluciones')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->after(fn () => Latido::marcar('pagos:consultar-devoluciones'));

// ADR-009 hecho 42: el día anterior contra Bold, de madrugada, cuando ya no entran cobros de ayer.
Schedule::command('pagos:cuadrar-bold')
    ->dailyAt('05:15')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

// A las 24 h una clave ya no protege a nadie: el reintento llega en minutos, no al otro día.
Schedule::command('model:prune', ['--model' => [IdempotencyKey::class]])
    ->dailyAt('04:30')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

// Avisa por correo al equipo (ALERTAS_CORREO) de errores, colas, Bold, respaldos y tareas paradas.
Schedule::command('alertas:revisar')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// Antes de abrir el día: quien se registró o compró sin que se le reconociera por el celular.
Schedule::command('comercial:emparejar')
    ->dailyAt('05:30')
    ->timezone('America/Bogota')
    ->withoutOverlapping();

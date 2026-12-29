<?php

use App\Support\DominioPropio;

/*
 * LAS DOS PAREJAS DE BOLD CONVIVEN, Y `BOLD_ENTORNO` ELIGE CUAL SE USA.
 *
 * El panel de Bold entrega, para la MISMA integracion de API pagos en linea,
 * una pareja de pruebas y una de produccion: llave de identidad (la que va en
 * `Authorization: x-api-key`) y llave secreta (la que firma el webhook).
 *
 * Antes solo cabia una pareja en el entorno, asi que pasar de ensayar a cobrar
 * de verdad obligaba a pegar cuatro valores nuevos en el panel de despliegue
 * —y a tener los otros guardados en algun sitio para poder volver—. Media
 * migracion mal pegada deja la identidad de un entorno con la secreta del
 * otro: el cobro se crea pero el webhook se rechaza por firma invalida, y eso
 * no se ve hasta que un cliente paga.
 *
 * Ahora las cuatro viven juntas y se cambia UNA linea. `BOLD_ENTORNO` deja de
 * ser una etiqueta y pasa a mandar de verdad.
 *
 * Los nombres sin sufijo siguen funcionando como respaldo: un despliegue que
 * todavia no tenga las nuevas no se cae el dia que esto suba.
 */
// Falla cerrado: el sandbox solo si se escribe «prueba»; vacía o mal escrita es producción.
$boldEntorno = env('BOLD_ENTORNO') === 'prueba' ? 'prueba' : 'produccion';

if ($boldEntorno === 'produccion') {
    $boldIdentidad = env('BOLD_IDENTITY_KEY_PRODUCCION')
        ?: env('BOLD_IDENTITY_KEY') ?: env('BOLD_API_KEY', '');
    $boldSecreta = env('BOLD_SECRET_KEY_PRODUCCION')
        ?: env('BOLD_SECRET_KEY') ?: env('BOLD_WEBHOOK_SECRET', '');
} else {
    $boldIdentidad = env('BOLD_IDENTITY_KEY_PRUEBA')
        ?: env('BOLD_IDENTITY_KEY') ?: env('BOLD_API_KEY', '');
    $boldSecreta = env('BOLD_SECRET_KEY_PRUEBA')
        ?: env('BOLD_SECRET_KEY') ?: env('BOLD_WEBHOOK_SECRET', '');
}

// Entorno propio y opcional: el datáfono se prueba sin pasar los pagos de la app al sandbox.
$boldDatafonoEntorno = (env('BOLD_DATAFONO_ENTORNO') ?: $boldEntorno) === 'prueba' ? 'prueba' : 'produccion';

// La llave «API datáfono» es otra integración de Bold: cobra en el datáfono y firma sus avisos.
$boldDatafono = $boldDatafonoEntorno === 'produccion'
    ? env('BOLD_DATAFONO_KEY_PRODUCCION', '')
    : env('BOLD_DATAFONO_KEY_PRUEBA', '');

// Bold firma los avisos de la API de pagos en línea con la llave secreta del Botón de pagos.
$boldBoton = $boldEntorno === 'produccion'
    ? env('BOLD_BOTON_SECRET_KEY_PRODUCCION', '')
    : env('BOLD_BOTON_SECRET_KEY_PRUEBA', '');

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Los enlaces que comparte la app: fijo, porque SITIO_URL puede seguir en el dominio anterior.
    'landing' => [
        'url' => env('LANDING_URL', 'https://vecipaya.com'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * BOLD TIENE DOS PRODUCTOS, Y SUS LLAVES NO SON INTERCAMBIABLES.
     *
     *   API de pagos en linea  ->  api_key, la de los llamados (x-api-key).
     *                              Es la que ya cobra hoy.
     *   Boton de pagos         ->  identity_key (PUBLICA: viaja al cliente en
     *                              data-api-key) + secret_key (firma de
     *                              integridad, y firma del webhook de los
     *                              pagos que nazcan del boton).
     *
     * Y cada una tiene su gemela de pruebas, con exactamente la misma pinta:
     * mirando la cadena NO se distingue produccion de prueba. Por eso el
     * entorno se DICE, en vez de deducirlo de la llave.
     */
    /*
     * La clave de Google que calcula rutas vive SOLO aquí.
     *
     * La app llamaba a Directions con la suya, metida en el paquete, y una
     * clave de servicio web no se puede restringir por aplicación: Google
     * solo deja restringirla por IP. Desde el servidor sí se puede.
     */
    'google' => [
        'maps_server_key' => env('GOOGLE_MAPS_SERVER_KEY', ''),
    ],

    /*
     * Quién traza las rutas de los pedidos: 'osrm' (libre, sin clave ni
     * cobro) o 'google' (Directions, se factura por llamada). La URL de
     * OSRM por defecto es la pública de demostración.
     */
    'rutas' => [
        'proveedor' => env('RUTAS_PROVEEDOR', 'osrm'),
        'osrm_url' => env('RUTAS_OSRM_URL', 'https://router.project-osrm.org'),
    ],

    'bold' => [
        /*
         * El valor por defecto era 'https://integrations.api.bold.co', que es
         * OTRO servicio. Funcionaba solo porque el .env lo pisa; el dia que
         * falte la variable en el panel de despliegue, los cobros se irian a
         * un host que no es el nuestro. Un valor por defecto que miente hace
         * mas dano que no tener ninguno.
         */
        'base_url' => env('BOLD_BASE_URL', 'https://api.online.payments.bold.co'),

        /*
         * CUANTO SE ESPERA A BOLD ANTES DE RENDIRSE.
         *
         * El cliente HTTP de Laravel no pone limite por defecto, y estas
         * llamadas se hacen DENTRO de la peticion del comprador. Con Octane
         * los trabajadores son un grupo fijo: sin tope, una pasarela que deja
         * de contestar los agota esperando y tumba todo el backend, no solo
         * los pagos.
         *
         * Quince segundos es holgado para un cobro -Bold suele responder en
         * menos de dos- y cinco para abrir la conexion. Configurables porque
         * el dia de un incidente conviene poder apretarlos sin desplegar.
         */
        'timeout' => (int) env('BOLD_TIMEOUT', 15),
        'connect_timeout' => (int) env('BOLD_CONNECT_TIMEOUT', 5),
        /*
         * DOS POR ENTORNO, Y LOS NOMBRES VIEJOS MENTIAN.
         *
         * Bold entrega por integracion una pareja: LLAVE DE IDENTIDAD y LLAVE
         * SECRETA. Para la API de pagos en linea -la que cobra aqui- la de
         * identidad es la que va en 'Authorization: x-api-key', y la secreta
         * es la que firma el webhook (HMAC-SHA256 sobre el cuerpo en base64).
         * Hay una pareja de pruebas y otra de produccion; cual se usa lo
         * decide BOLD_ENTORNO, arriba del archivo.
         *
         * 'BOLD_API_KEY' nunca fue una llave aparte: era la de identidad con
         * otro nombre. Y 'BOLD_WEBHOOK_SECRET' tampoco era un secreto propio
         * del webhook: es la llave secreta del comercio. Dos nombres distintos
         * para la misma pareja invitan a poner una donde va la otra.
         *
         * Comprobado contra api.online.payments.bold.co el 2026-10-13, con las
         * dos parejas: con la de identidad responde 201 y crea la intencion
         * -o sea, autentica-; con la secreta responde 403, lo mismo que sin
         * mandar llave. Las dos llaves de una pareja NO son intercambiables.
         *
         * Los nombres con sufijo mandan; los de siempre quedan de respaldo
         * para que el despliegue que ya los tiene puestos no se caiga el dia
         * que esto suba. Con los nuevos en el panel, los viejos sobran.
         */
        'identity_key' => $boldIdentidad,
        'secret_key' => $boldSecreta,

        /* Los de siempre, para no tocar BoldService ni el webhook: mismo
           valor, nombre heredado. */
        'api_key' => $boldIdentidad,
        'webhook_secret' => $boldSecreta,
        'boton_secret_key' => (string) $boldBoton,

        /* 'prueba' o 'produccion'. Ya no es solo una etiqueta: de aqui sale
           la pareja de llaves que se usa, arriba del archivo. */
        'entorno' => $boldEntorno,

        // API Integrations: el datáfono enlazado al pedido (developers.bold.co/api-integrations).
        'datafono_key' => (string) $boldDatafono,
        'datafono_entorno' => $boldDatafonoEntorno,
        'integrations_url' => env('BOLD_INTEGRATIONS_URL', 'https://integrations.api.bold.co'),
        // El correo de la cuenta Bold dueña de los datáfonos; Bold lo pide en cada cobro.
        'datafono_email' => env('BOLD_DATAFONO_EMAIL', ''),

        // Firma con llave vacía solo si se pide a mano y nunca con BOLD_ENTORNO=produccion.
        'modo_pruebas' => $boldEntorno !== 'produccion'
            && filter_var(env('BOLD_MODO_PRUEBAS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Tarifa de domicilio en COP. El total de la orden se calcula en el
    // servidor: subtotal de productos (precios reales) + esta tarifa.
    'delivery_fee' => env('DELIVERY_FEE', 2000),

    // Cuántos pedidos puede llevar un domiciliario al mismo tiempo (estado 3).
    // Al llegar al tope no puede aceptar ni le pueden despachar más hasta
    // que entregue alguno.
    'max_active_deliveries' => env('MAX_ACTIVE_DELIVERIES', 3),

    // Porción de la tarifa de domicilio que le corresponde al domiciliario.
    // El resto queda para la plataforma. Se calcula al crear la orden y se
    // guarda ahí, así que cambiar este valor no reescribe lo ya entregado.
    /*
     * Comisión de la plataforma sobre la venta del negocio.
     *
     * Es el valor de fábrica: el vigente lo publica el panel y lo lee
     * `Ajustes::valor('operacion.comision_plataforma')`. Hasta ahora la
     * plataforma no le retenía NADA al negocio —`LiquidacionService` daba
     * `platform_fee = 0` siempre— y su único ingreso era su porción del
     * domicilio.
     */
    'platform_commission' => (float) env('PLATFORM_COMMISSION', 0.03),

    // Desde el 2026-12-19 el domiciliario no cobra parte del domicilio: solo bonificaciones aparte.
    'domiciliary_share' => env('DOMICILIARY_SHARE', 0.0),

    // La última versión aprobada en cada tienda; la app ofrece actualizar a quien tenga una anterior.
    'version_tienda' => [
        'android' => (string) env('VERSION_TIENDA_ANDROID', ''),
        'ios' => (string) env('VERSION_TIENDA_IOS', ''),
    ],

    /*
     * Datos de la empresa que firma el acuerdo de vinculación con los
     * domiciliarios. Van en configuración y no en el código del documento
     * porque son los que cambian: NIT, representante legal y ciudad.
     *
     * Si el NIT o el representante están vacíos, el contrato sale con la
     * línea en blanco, tal cual la plantilla en papel.
     */
    /*
     * NOTIFICACIONES A LOS TELÉFONOS (Firebase Cloud Messaging).
     *
     * Sin `FCM_CREDENTIALS` el módulo de Notificaciones sigue funcionando —se
     * arman las campañas, se resuelve el segmento, se cuentan los dispositivos—
     * pero no entrega nada, y la pantalla lo DICE. Nunca finge haber enviado.
     *
     * La cuenta de servicio la da Firebase en Configuración del proyecto →
     * Cuentas de servicio → Generar nueva clave. NUNCA va al repositorio: su
     * clave privada da acceso de administrador al proyecto —mandarle una
     * notificación a cualquier usuario de la plataforma, entre otras cosas— y
     * este repositorio es público. Subida una vez, queda en el historial
     * aunque después se borre el archivo.
     *
     * DOS FORMAS DE DÁRSELA, y con despliegue desde GitHub sólo sirve la
     * primera:
     *
     *  · `FCM_CREDENTIALS_JSON` — el contenido del archivo, en la variable de
     *    entorno del servidor. En base64 preferiblemente: es una sola línea, y
     *    así el panel no estropea los saltos de línea de la clave privada.
     *
     *  · `FCM_CREDENTIALS` — la ruta a un archivo puesto a mano en el
     *    servidor, fuera de `public/`.
     */
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS', ''),
        'credentials_json' => env('FCM_CREDENTIALS_JSON', ''),
        'project_id' => env('FCM_PROJECT_ID', ''),
    ],

    /*
     * Apple, para las notificaciones a iPhone.
     *
     * Van directo a APNs y no por Firebase porque el token que registra la app
     * en iOS es el NATIVO de Apple, y Firebase solo acepta los suyos. Ver
     * `PushApns`.
     *
     * `APNS_PRODUCTION` tiene que coincidir con el `aps-environment` con el que
     * se compilo la app: los tokens de sandbox no valen en produccion ni al
     * reves, y Apple responde `BadDeviceToken` sin decir cual es el problema.
     */
    'apns' => [
        // La clave .p8, en base64 y en una linea (o su ruta en el servidor).
        'key' => env('APNS_KEY', ''),
        'key_path' => env('APNS_KEY_PATH', ''),
        'key_id' => env('APNS_KEY_ID', ''),
        'team_id' => env('APNS_TEAM_ID', ''),
        // El bundle de la app: es el `apns-topic` de cada envio.
        'bundle_id' => env('APNS_BUNDLE_ID', ''),
        'production' => env('APNS_PRODUCTION', false),
    ],

    'contrato' => [
        'empresa' => env('CONTRATO_EMPRESA', 'MARCAVA GROUP S.A.S.'),
        'nit' => env('CONTRATO_NIT', ''),
        'plataforma' => env('CONTRATO_PLATAFORMA', "VECIPA'YA"),
        'representante' => env('CONTRATO_REPRESENTANTE', ''),
        'representante_cc' => env('CONTRATO_REPRESENTANTE_CC', ''),
        'ciudad' => env('CONTRATO_CIUDAD', 'Barranquilla'),
    ],

    /*
     * LA WEB PÚBLICA
     *
     * De acá salen los enlaces que el backend manda hacia fuera: a dónde va
     * el usuario después de confirmar su correo y qué logotipo se pinta en los
     * correos de aviso. Estaba escrito a mano en tres archivos apuntando a
     * vecipaya.com, que dejó de responder; el enlace de confirmación llevaba
     * a un dominio caído y a una ruta que la landing ni siquiera tenía.
     *
     * VUELVE A vecipaya.com el 2026-09-14. La plataforma se había mudado a
     * otro dominio cuando aquel sitio cayó, y ahora es ese dominio el que
     * dejó de apuntar al servidor (resuelve a 54.237.127.126, otra máquina).
     * Los subdominios nuevos: api., admin., aliados. y ws. de vecipaya.com.
     */
    'sitio' => [
        'url' => rtrim(DominioPropio::url(env('SITIO_URL'), 'https://vecipaya.com'), '/'),

        /*
         * EL BUZÓN, EN EL DOMINIO QUE TIENE CORREO.
         *
         * vecipaya.com tiene MX activos (mx1 y mx2.hostinger.com); ni el
         * dominio anterior ni vecipaya.com.co los tienen —el segundo ni siquiera
         * existe—. Una dirección en un dominio sin MX rebota, y un correo que
         * rebota es peor que uno viejo: quien escribe cree que llegó.
         */
        'correo' => env('SITIO_CORREO', 'gerencia@vecipaya.com'),
        'correo_soporte' => env('SITIO_CORREO_SOPORTE', 'gerencia@vecipaya.com'),
    ],

    /*
     * MAPA DE COBERTURA DE LA WEB PÚBLICA
     *
     * Los conjuntos residenciales se publican con su coordenada exacta, igual
     * que los comercios. Es lo que hace útil al mapa, pero es una decisión de
     * producto: si algún día se prefiere no señalar dónde vive la gente, se
     * apaga acá y el mapa sigue funcionando solo con los comercios.
     */
    'cobertura' => [
        'incluir_conjuntos' => filter_var(
            env('COBERTURA_INCLUIR_CONJUNTOS', true),
            FILTER_VALIDATE_BOOLEAN,
        ),
    ],
];

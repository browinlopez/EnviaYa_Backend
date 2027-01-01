<?php

declare(strict_types=1);

namespace App\Support;

/**
 * QUÉ SE PUEDE AJUSTAR DESDE EL PANEL
 *
 * Fuente única: de acá salen el formulario de la pantalla, las reglas de
 * validación, el tipo al que se convierte cada valor y el valor por defecto. Con
 * el catálogo en un solo sitio no puede pasar que la pantalla ofrezca un campo
 * que el servidor rechaza, ni que un ajuste se guarde como texto y se lea como
 * número.
 *
 * El VALOR POR DEFECTO sale de la configuración, o sea del `.env`. Así una
 * instalación nueva funciona sin sembrar nada y el `.env` sigue siendo la línea
 * base; la tabla solo guarda lo que alguien cambió a propósito.
 *
 * AGREGAR UN AJUSTE es añadir una entrada acá. No hace falta migrar la tabla ni
 * tocar la pantalla.
 */
class CatalogoDeAjustes
{
    /** Grupos, en el orden en que se pintan. */
    public const GRUPOS = [
        'operacion' => [
            'titulo' => 'Reglas de la operación',
            'ayuda' => 'Gobiernan cómo se reparte el dinero y cuándo el panel considera que algo va mal. Se aplican de inmediato a lo nuevo; lo ya entregado guardó sus cifras y no se reescribe.',
        ],
        'pasarela' => [
            'titulo' => 'Comisión de Bold (estimada)',
            'ayuda' => 'Bold no informa por la API cuánto cobra en cada pago: se estima con esta tarifa y se guarda en cada pago en línea al confirmarse. Copie la tarifa de su contrato o del reporte de transacciones de Bold. Cambiarla no reescribe los pagos ya confirmados.',
        ],
        'metas' => [
            'titulo' => 'Metas del mes',
            'ayuda' => 'Lo que se espera lograr cada mes. Reportes muestra el avance y a qué ritmo va el mes. En 0, esa meta no se sigue.',
        ],
        'soporte' => [
            'titulo' => 'Soporte',
            'ayuda' => 'Cómo nos escriben tiendas, conjuntos y clientes cuando necesitan ayuda. El panel de aliados lo lee al abrir; la app, desde la versión de enero.',
        ],
        'app' => [
            'titulo' => 'Control de la aplicación móvil',
            'ayuda' => 'Permite parar la app y exigir una versión mínima sin publicar nada en las tiendas. Lo que se ponga acá lo lee la app al abrir, y el servidor además lo aplica.',
        ],
    ];

    /**
     * @return array<string, array{
     *     grupo: string, etiqueta: string, tipo: string, ayuda: string,
     *     defecto: mixed, reglas: string, sufijo?: string, min?: float, max?: float
     * }>
     */
    public static function todos(): array
    {
        return [
            /* ------------------------- OPERACIÓN ------------------------- */

            'operacion.reparto_domiciliario' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Reparto del domicilio al domiciliario',
                'tipo' => 'porcentaje',
                'sufijo' => '% del domicilio',
                'ayuda' => 'En 0 desde el 19 de diciembre: el domicilio es de VeciPa\'Ya y al domiciliario solo se le pagan bonificaciones aparte. Se guarda en cada pedido al crearlo, así que cambiarlo no altera lo ya entregado ni las liquidaciones cerradas.',
                'defecto' => (float) config('services.domiciliary_share', 0.25),
                'reglas' => 'required|numeric|min:0|max:1',
            ],

            'operacion.tarifa_domicilio' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Tarifa de domicilio',
                'tipo' => 'entero',
                'sufijo' => 'COP',
                'ayuda' => 'Lo que paga el cliente por la entrega. La app la consulta al abrir, así que cambiarla acá se ve en el teléfono sin publicar una versión nueva. Se congela en cada pedido al crearlo: subirla no reescribe lo ya entregado. Los pedidos que el cliente recoge en el negocio no la pagan.',
                'defecto' => (int) config('services.delivery_fee', 2000),
                'reglas' => 'required|integer|min:0|max:100000',
            ],

            'operacion.tarifa_mismo_conjunto' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Domicilio dentro del mismo conjunto',
                'tipo' => 'entero',
                'sufijo' => 'COP',
                'ayuda' => 'Lo que paga un vecino cuando la tienda queda en su mismo conjunto, sin importar la distancia. Fuera del conjunto rige la tarifa de domicilio por distancia. Se congela en cada pedido al crearlo.',
                'defecto' => 1000,
                'reglas' => 'required|integer|min:0|max:100000',
            ],

            /*
             * LA TARIFA POR DISTANCIA.
             *
             * Hasta ahora el domicilio costaba lo mismo a una cuadra que al
             * otro lado del barrio, y quien hacia el viaje largo cobraba igual
             * que quien cruzaba la calle.
             *
             * La escala es regular a proposito: un radio base con la tarifa de
             * arriba, y de ahi en adelante un escalon fijo. Con
             * 1,5 km / 1 km / $1.000 sale lo pactado —hasta 1,5 km $2.000,
             * hasta 2,5 km $3.000, hasta 3,5 km $4.000— y se puede mover sin
             * tocar codigo. Una tabla de tramos sueltos daria mas libertad y
             * exigiria pantalla propia; esto se configura con tres numeros.
             */
            'operacion.radio_base_km' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Radio de la tarifa base',
                'tipo' => 'decimal',
                'sufijo' => 'km',
                'ayuda' => 'Hasta esta distancia en línea recta entre el negocio y la dirección, el domicilio cuesta la tarifa base. Más allá empieza a subir por escalones.',
                'defecto' => 1.5,
                'reglas' => 'required|numeric|min:0.1|max:50',
            ],

            'operacion.paso_km' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Cada cuánto sube',
                'tipo' => 'decimal',
                'sufijo' => 'km',
                'ayuda' => 'Pasado el radio base, cada cuántos kilómetros sube un escalón la tarifa.',
                'defecto' => 1.0,
                'reglas' => 'required|numeric|min:0.1|max:50',
            ],

            'operacion.paso_precio' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Cuánto sube cada escalón',
                'tipo' => 'entero',
                'sufijo' => 'COP',
                'ayuda' => 'Lo que se suma a la tarifa por cada escalón de distancia. Se congela en el pedido al crearlo, como el resto de lo que decide dinero.',
                'defecto' => 1000,
                'reglas' => 'required|integer|min:0|max:100000',
            ],

            'operacion.radio_maximo_km' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Hasta dónde se entrega',
                'tipo' => 'decimal',
                'sufijo' => 'km',
                'ayuda' => 'Distancia máxima a la que un negocio reparte. Más allá no aparece en la lista de quien busca, y su catálogo se puede mirar pero no pedir. En 0 no hay límite.',
                'defecto' => 6.0,
                'reglas' => 'required|numeric|min:0|max:100',
            ],

            'operacion.desvio_peso_max' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Desvío máximo al pesar',
                'tipo' => 'porcentaje',
                'ayuda' => 'Cuánto puede alejarse el peso real de lo que pidió el cliente. Es lo único que limita a quien pone el peso en el mostrador: sin tope, un pedido de $8.000 se podría convertir en uno de $80.000 y el cliente lo pagaría en la puerta sin haberlo aceptado nunca. Demasiado estricto y no se puede cortar un trozo de queso de verdad; demasiado laxo y no protege nada.',
                'defecto' => 0.25,
                'reglas' => 'required|numeric|min:0.01|max:1',
            ],

            'operacion.comision_plataforma' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Comisión de la plataforma sobre la venta',
                'tipo' => 'porcentaje',
                'sufijo' => '% de la venta',
                'ayuda' => 'De lo que vende un negocio, cuánto retiene la plataforma al liquidarle. Se calcula sobre lo que recibe el negocio: el subtotal de productos menos los descuentos que paga él —los de la plataforma o de un anunciante no la bajan; el domicilio va aparte, con su propio reparto— y se congela en cada pedido al crearlo: subirla no rehace liquidaciones ya emitidas ni le cambia a nadie lo que se le pagó el mes pasado.',
                'defecto' => (float) config('services.platform_commission', 0.03),
                'reglas' => 'required|numeric|min:0|max:1',
            ],

            'operacion.bono_bienvenida_activo' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Bono de bienvenida activo',
                'tipo' => 'booleano',
                'ayuda' => 'Interruptor maestro del bono de bienvenida al comprador. Apagado, la economía del pedido se comporta igual que siempre y nadie recibe domicilios gratis. Encendido, la primera compra lleva el domicilio gratis y suma unos cuantos más por unos días.',
                'defecto' => false,
                'reglas' => 'required|boolean',
            ],

            'operacion.bono_bienvenida_porcentaje' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Descuento de bienvenida',
                'tipo' => 'porcentaje',
                'ayuda' => 'Qué porción del subtotal se le descuenta al comprador en su primera compra. Lo pone la plataforma, no se le cobra a la tienda. Tiene tope.',
                'defecto' => 0.20,
                'reglas' => 'required|numeric|min:0|max:1',
            ],

            'operacion.bono_bienvenida_tope' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Tope del descuento de bienvenida',
                'tipo' => 'entero',
                'sufijo' => 'COP',
                'ayuda' => 'El máximo que puede descontar el bono de bienvenida en la primera compra, por grande que sea el carrito.',
                'defecto' => 4000,
                'reglas' => 'required|integer|min:0',
            ],

            'operacion.bono_bienvenida_domicilios_gratis' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Domicilios gratis de bienvenida',
                'tipo' => 'entero',
                'sufijo' => 'domicilios',
                'ayuda' => 'Cuántos domicilios gratis se le abonan al comprador en su primera compra, además del de esa misma compra. Caducan a los días que diga el ajuste de abajo.',
                'defecto' => 3,
                'reglas' => 'required|integer|min:0|max:50',
            ],

            'operacion.bono_bienvenida_dias' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Días de vigencia del bono',
                'tipo' => 'entero',
                'sufijo' => 'días',
                'ayuda' => 'Cuántos días duran los domicilios gratis de bienvenida antes de caducar. Se cuentan desde la primera compra.',
                'defecto' => 7,
                'reglas' => 'required|integer|min:1|max:365',
            ],

            'operacion.referidos_activo' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Programa de referidos activo',
                'tipo' => 'booleano',
                'ayuda' => 'Interruptor maestro de «Veci invita Veci». Apagado, se sigue guardando quién invitó a quién pero no se reparte ningún premio. Encendido, cuando un referido completa su primera compra, el que lo invitó gana domicilios gratis al llegar a cada meta de amigos.',
                'defecto' => false,
                'reglas' => 'required|boolean',
            ],

            'operacion.referidos_vigencia_dias' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Vigencia de los domicilios de referido',
                'tipo' => 'entero',
                'sufijo' => 'días',
                'ayuda' => 'Cuántos días duran los domicilios gratis que gana quien invita antes de caducar. Se cuentan desde que se gana el premio.',
                'defecto' => 30,
                'reglas' => 'required|integer|min:1|max:365',
            ],

            'operacion.comision_conjunto_activa' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Comisión del conjunto activa',
                'tipo' => 'booleano',
                'ayuda' => 'Interruptor maestro de la comisión del conjunto. Apagado, los pedidos no congelan ninguna comisión de conjunto y nada cambia. Encendido, cada pedido entregado dentro de un conjunto congela un porcentaje de la tarifa base del domicilio como comisión para ese conjunto.',
                'defecto' => false,
                'reglas' => 'required|boolean',
            ],

            'operacion.comision_conjunto_ventana_dias' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Ventana de volumen del conjunto',
                'tipo' => 'entero',
                'sufijo' => 'días',
                'ayuda' => 'Cuántos días hacia atrás se promedian los pedidos entregados de un conjunto para decidir su tramo de comisión (3, 4 o 5%). Si el conjunto lleva menos días, se divide entre los que lleva.',
                'defecto' => 30,
                'reglas' => 'required|integer|min:1|max:365',
            ],

            'operacion.comision_conjunto_umbral_medio' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Umbral del 4% del conjunto',
                'tipo' => 'entero',
                'sufijo' => 'pedidos/día',
                'ayuda' => 'Promedio diario de pedidos a partir del cual el conjunto pasa del 3% al 4%.',
                'defecto' => 100,
                'reglas' => 'required|integer|min:0',
            ],

            'operacion.comision_conjunto_umbral_alto' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Umbral del 5% del conjunto',
                'tipo' => 'entero',
                'sufijo' => 'pedidos/día',
                'ayuda' => 'Promedio diario de pedidos a partir del cual el conjunto pasa del 4% al 5%.',
                'defecto' => 200,
                'reglas' => 'required|integer|min:0',
            ],

            'operacion.comision_conjunto_pct_bajo' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Comisión del conjunto · tramo bajo',
                'tipo' => 'porcentaje',
                'ayuda' => 'Porcentaje de la tarifa base que gana el conjunto por debajo del umbral del 4%.',
                'defecto' => 0.03,
                'reglas' => 'required|numeric|min:0|max:1',
            ],

            'operacion.comision_conjunto_pct_medio' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Comisión del conjunto · tramo medio',
                'tipo' => 'porcentaje',
                'ayuda' => 'Porcentaje de la tarifa base que gana el conjunto entre los dos umbrales.',
                'defecto' => 0.04,
                'reglas' => 'required|numeric|min:0|max:1',
            ],

            'operacion.comision_conjunto_pct_alto' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Comisión del conjunto · tramo alto',
                'tipo' => 'porcentaje',
                'ayuda' => 'Porcentaje de la tarifa base que gana el conjunto por encima del umbral del 5%.',
                'defecto' => 0.05,
                'reglas' => 'required|numeric|min:0|max:1',
            ],

            'operacion.tiempo_entrega_min' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Plazo base de entrega',
                'tipo' => 'entero',
                'sufijo' => 'minutos',
                'ayuda' => 'Lo que se promete para una entrega al lado del negocio: preparar el pedido y salir. A esto se le suman los minutos por kilómetro. El plazo se congela en cada pedido al despacharlo, así que subirlo no convierte en "a tiempo" entregas pasadas que llegaron tarde: cada domiciliario se mide contra el plazo que regía ese día.',
                'defecto' => 20,
                'reglas' => 'required|integer|min:5|max:240',
            ],

            'operacion.minutos_por_km' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Minutos por kilómetro',
                'tipo' => 'entero',
                'sufijo' => 'minutos/km',
                'ayuda' => 'Lo que suma cada kilómetro entre el negocio y la dirección. El total se redondea hacia arriba de cinco en cinco, porque nadie promete "23 minutos". En 0 el plazo vuelve a ser uno solo para todos.',
                'defecto' => 4,
                'reglas' => 'required|integer|min:0|max:60',
            ],

            'operacion.tiempo_entrega_max' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Plazo máximo prometido',
                'tipo' => 'entero',
                'sufijo' => 'minutos',
                'ayuda' => 'El tope del cálculo por distancia: una dirección en el borde de la cobertura no debería prometer hora y media. Nunca baja del plazo base.',
                'defecto' => 60,
                'reglas' => 'required|integer|min:5|max:240',
            ],

            'operacion.minutos_sin_domiciliario' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Espera máxima sin domiciliario',
                'tipo' => 'entero',
                'sufijo' => 'minutos',
                'ayuda' => 'Un pedido que el negocio ya aceptó y sigue sin domiciliario después de este tiempo sale como aviso en el Inicio. Solo en el panel: no manda correo.',
                'defecto' => 15,
                'reglas' => 'required|integer|min:1|max:240',
            ],

            'operacion.entregas_simultaneas' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Entregas a la vez por domiciliario',
                'tipo' => 'entero',
                'ayuda' => 'Tope de pedidos activos que puede llevar una misma persona. Subirlo aumenta la capacidad y empeora los tiempos; bajarlo hace lo contrario. En 0 no hay límite.',
                'defecto' => (int) config('services.max_active_deliveries', 3),
                'reglas' => 'required|integer|min:0|max:20',
            ],

            'operacion.exigir_documentos_domiciliario' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Exigir documentos al domiciliario',
                'tipo' => 'booleano',
                'ayuda' => 'Encendido, un domiciliario dado de alta por una tienda no recibe pedidos hasta tener la cédula, la licencia y el SOAT vigentes. Apagado, recibe pedidos sin ellos y la carga de documentos sigue disponible.',
                'defecto' => false,
                'reglas' => 'required|boolean',
            ],

            'operacion.comision_impulsador' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Comisión por descarga de impulsador',
                'tipo' => 'entero',
                'ayuda' => 'Lo que se le acredita a un impulsador por cada descarga atribuida a su código.',
                'defecto' => 2500,
                'reglas' => 'required|integer|min:0',
            ],

            'conjunto.comunicados_por_dia' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Comunicados por día de cada conjunto',
                'tipo' => 'entero',
                'sufijo' => 'comunicados',
                'ayuda' => 'Cuántos comunicados puede publicar un conjunto en un día. Más de tres cansan al vecino. En 0 no hay tope.',
                'defecto' => 3,
                'reglas' => 'required|integer|min:0|max:50',
            ],

            'comercial.meta_impulsador_mes' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Meta mensual de cada impulsador',
                'tipo' => 'entero',
                'sufijo' => 'registros',
                'ayuda' => 'Registros atribuidos que se espera de cada impulsador en el mes. A uno se le puede poner otra en su ficha. En 0 no se sigue.',
                'defecto' => 0,
                'reglas' => 'required|integer|min:0|max:100000',
            ],

            'comercial.vigencia_captacion_dias' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Días que vale una captación',
                'tipo' => 'entero',
                'ayuda' => 'Si la persona captada se registra con su celular dentro de estos días, la descarga se le paga al impulsador aunque no escriba el código.',
                'defecto' => 60,
                'reglas' => 'required|integer|min:1|max:365',
            ],

            /*
             * El tope existe para proteger al CLIENTE, no al servidor.
             *
             * Una promoción llega como notificación al teléfono de gente que se
             * afilió a la tienda por su voluntad. Tres avisos al día de la misma
             * tienda y esa gente apaga las notificaciones de la app entera —no
             * las de esa tienda, las de todas—, y entonces tampoco se enteran de
             * que su pedido va en camino. El daño no se queda en quien abusa.
             *
             * Se pone acá y no como constante para poder subirlo un diciembre
             * sin tocar código.
             */
            'operacion.promociones_por_dia' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Promociones que puede enviar un negocio al día',
                'tipo' => 'entero',
                'ayuda' => 'Cuántas veces al día puede un negocio avisar a sus clientes afiliados. Subirlo mucho hace que la gente silencie los avisos de la app, y entonces se pierden también los de sus pedidos. En 0 no hay límite.',
                'defecto' => 2,
                'reglas' => 'required|integer|min:0|max:10',
            ],

            'operacion.horas_estancado' => [
                'grupo' => 'operacion',
                'etiqueta' => 'Horas para considerar un pedido atascado',
                'tipo' => 'entero',
                'sufijo' => 'horas',
                'ayuda' => 'A partir de acá el pedido aparece en "requieren atención" y entra en el resumen diario por correo. Bajarlo llena la lista de casos que todavía iban bien; subirlo esconde los que ya se enfriaron.',
                'defecto' => 24,
                'reglas' => 'required|integer|min:1|max:240',
            ],

            /* --------------------------- METAS --------------------------- */

            'pasarela.bold_tarjeta_porcentaje' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'Bold · tarjeta · porcentaje',
                'tipo' => 'porcentaje',
                'sufijo' => '% del pago',
                'ayuda' => 'Parte del valor de cada pago con tarjeta que se queda Bold, antes de IVA.',
                'defecto' => 0.0,
                'reglas' => 'required|numeric|min:0|max:0.2',
            ],

            'pasarela.bold_tarjeta_fijo' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'Bold · tarjeta · valor fijo',
                'tipo' => 'entero',
                'sufijo' => 'COP por pago',
                'ayuda' => 'Lo que Bold cobra además por cada pago con tarjeta, antes de IVA. En 0 si su tarifa es solo porcentaje.',
                'defecto' => 0,
                'reglas' => 'required|integer|min:0|max:20000',
            ],

            'pasarela.bold_pse_porcentaje' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'Bold · PSE · porcentaje',
                'tipo' => 'porcentaje',
                'sufijo' => '% del pago',
                'ayuda' => 'Parte del valor de cada pago con PSE que se queda Bold, antes de IVA.',
                'defecto' => 0.0,
                'reglas' => 'required|numeric|min:0|max:0.2',
            ],

            'pasarela.bold_pse_fijo' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'Bold · PSE · valor fijo',
                'tipo' => 'entero',
                'sufijo' => 'COP por pago',
                'ayuda' => 'Lo que Bold cobra además por cada pago con PSE, antes de IVA. En 0 si su tarifa es solo porcentaje.',
                'defecto' => 0,
                'reglas' => 'required|integer|min:0|max:20000',
            ],

            'pasarela.bold_nequi_porcentaje' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'Bold · Nequi · porcentaje',
                'tipo' => 'porcentaje',
                'sufijo' => '% del pago',
                'ayuda' => 'Parte del valor de cada pago con Nequi que se queda Bold, antes de IVA.',
                'defecto' => 0.0,
                'reglas' => 'required|numeric|min:0|max:0.2',
            ],

            'pasarela.bold_nequi_fijo' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'Bold · Nequi · valor fijo',
                'tipo' => 'entero',
                'sufijo' => 'COP por pago',
                'ayuda' => 'Lo que Bold cobra además por cada pago con Nequi, antes de IVA. En 0 si su tarifa es solo porcentaje.',
                'defecto' => 0,
                'reglas' => 'required|integer|min:0|max:20000',
            ],

            'pasarela.bold_qr_porcentaje' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'Bold · QR (puerta, app y mostrador) · porcentaje',
                'tipo' => 'porcentaje',
                'sufijo' => '% del pago',
                'ayuda' => 'Parte del valor de cada pago con QR (puerta, app y mostrador) que se queda Bold, antes de IVA. En el QR del mostrador la paga la tienda, como hasta ahora.',
                'defecto' => (float) config('operacion.comision_qr', 0.0289),
                'reglas' => 'required|numeric|min:0|max:0.2',
            ],

            'pasarela.bold_qr_fijo' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'Bold · QR (puerta, app y mostrador) · valor fijo',
                'tipo' => 'entero',
                'sufijo' => 'COP por pago',
                'ayuda' => 'Lo que Bold cobra además por cada pago con QR (puerta, app y mostrador), antes de IVA. En 0 si su tarifa es solo porcentaje.',
                'defecto' => 0,
                'reglas' => 'required|integer|min:0|max:20000',
            ],

            'pasarela.bold_datafono_porcentaje' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'Bold · datáfono · porcentaje',
                'tipo' => 'porcentaje',
                'sufijo' => '% del pago',
                'ayuda' => 'Parte de cada cobro con el datáfono (tarjeta, QR o Nequi) que se queda Bold, antes de IVA. Revísela con su tarifa de Bold.',
                'defecto' => (float) config('operacion.comision_qr', 0.0289),
                'reglas' => 'required|numeric|min:0|max:0.2',
            ],

            'pasarela.bold_datafono_fijo' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'Bold · datáfono · valor fijo',
                'tipo' => 'entero',
                'sufijo' => 'COP por pago',
                'ayuda' => 'Lo que Bold cobra además por cada cobro con el datáfono, antes de IVA. En 0 si su tarifa es solo porcentaje.',
                'defecto' => 0,
                'reglas' => 'required|integer|min:0|max:20000',
            ],

            'pasarela.bold_iva' => [
                'grupo' => 'pasarela',
                'etiqueta' => 'IVA sobre la comisión de Bold',
                'tipo' => 'porcentaje',
                'sufijo' => '% de la comisión',
                'ayuda' => 'Si su tarifa de Bold es «más IVA», ponga 19 %. En 0 si los valores de arriba ya lo incluyen.',
                'defecto' => 0.0,
                'reglas' => 'required|numeric|min:0|max:0.5',
            ],

            'metas.pedidos_mes' => [
                'grupo' => 'metas',
                'etiqueta' => 'Pedidos entregados en el mes',
                'tipo' => 'entero',
                'sufijo' => 'pedidos',
                'ayuda' => 'Pedidos de la app entregados entre el primer y el último día del mes. En 0 no se sigue.',
                'defecto' => 0,
                'reglas' => 'required|integer|min:0|max:10000000',
            ],

            'metas.ventas_mes' => [
                'grupo' => 'metas',
                'etiqueta' => 'Ventas de la app en el mes',
                'tipo' => 'entero',
                'sufijo' => 'COP',
                'ayuda' => 'Lo que pagaron los clientes por pedidos entregados de la app, con domicilio y descuentos ya aplicados. En 0 no se sigue.',
                'defecto' => 0,
                'reglas' => 'required|integer|min:0|max:100000000000',
            ],

            'metas.a_tiempo' => [
                'grupo' => 'metas',
                'etiqueta' => 'Entregas a tiempo',
                'tipo' => 'porcentaje',
                'sufijo' => '% de las entregas',
                'ayuda' => 'Parte de las entregas medidas que llegan dentro del plazo prometido. En 0 no se sigue.',
                'defecto' => 0.0,
                'reglas' => 'required|numeric|min:0|max:1',
            ],

            /* --------------------- CONTROL DE LA APP --------------------- */

            'app.mantenimiento' => [
                'grupo' => 'app',
                'etiqueta' => 'App en mantenimiento',
                'tipo' => 'booleano',
                'ayuda' => 'Encendido, la app deja de operar y el servidor responde 503 a las peticiones de compradores y domiciliarios. El panel sigue funcionando —si no, no habría forma de apagarlo— y los avisos de pago de la pasarela también, para no perder cobros en curso.',
                'defecto' => false,
                'reglas' => 'required|boolean',
            ],

            'app.mantenimiento_mensaje' => [
                'grupo' => 'app',
                'etiqueta' => 'Mensaje de mantenimiento',
                'tipo' => 'texto_largo',
                'ayuda' => 'Lo que lee la persona en la app mientras está parado. Un mensaje con una hora estimada evita la mitad de las llamadas.',
                'defecto' => 'Estamos en mantenimiento y volvemos en un rato. Gracias por la paciencia.',
                'reglas' => 'nullable|string|max:300',
            ],

            'soporte.whatsapp' => [
                'grupo' => 'soporte',
                'etiqueta' => 'WhatsApp de soporte',
                'tipo' => 'telefono',
                'ayuda' => 'El número al que llevan los botones «Escríbenos por WhatsApp», con el 57 adelante y sin espacios: 573001234567.',
                'defecto' => '573002464966',
                'reglas' => 'required|string|regex:/^57\d{10}$/',
            ],

            'soporte.dias_para_cerrar_pqrs' => [
                'grupo' => 'soporte',
                'etiqueta' => 'Días para cerrar solo un PQRS resuelto',
                'tipo' => 'entero',
                'sufijo' => 'días',
                'ayuda' => 'Un PQRS resuelto se cierra solo pasados estos días si nadie le volvió a escribir seguimiento. Si el cliente vuelve a escribir, anótalo en el seguimiento y el caso no se cierra solo.',
                'defecto' => 5,
                'reglas' => 'required|integer|min:1|max:60',
            ],

            'app.version_minima_android' => [
                'grupo' => 'app',
                'etiqueta' => 'Versión mínima en Android',
                'tipo' => 'version',
                'ayuda' => 'Quien tenga una anterior verá que debe actualizar antes de seguir. Se usa cuando una versión vieja ya no habla bien con el servidor. Vacío = no se exige ninguna.',
                'defecto' => '',
                'reglas' => 'nullable|string|max:20|regex:/^\d+(\.\d+){0,3}$/',
            ],

            'app.version_minima_ios' => [
                'grupo' => 'app',
                'etiqueta' => 'Versión mínima en iOS',
                'tipo' => 'version',
                'ayuda' => 'Igual que la de Android, aparte porque las tiendas aprueban en tiempos distintos y casi nunca van a la par.',
                'defecto' => '',
                'reglas' => 'nullable|string|max:20|regex:/^\d+(\.\d+){0,3}$/',
            ],

            'app.version_tienda_android' => [
                'grupo' => 'app',
                'etiqueta' => 'Última versión en Play Store',
                'tipo' => 'version',
                'ayuda' => 'Quien tenga una anterior verá una invitación a actualizar que puede dejar para después. Ponla cuando la tienda ya la muestre a todos. Vacío = no se avisa.',
                'defecto' => (string) config('services.version_tienda.android', ''),
                'reglas' => 'nullable|string|max:20|regex:/^\d+(\.\d+){0,3}$/',
            ],

            'app.version_tienda_ios' => [
                'grupo' => 'app',
                'etiqueta' => 'Última versión en App Store',
                'tipo' => 'version',
                'ayuda' => 'Igual que la de Play Store, aparte porque Apple aprueba en otros tiempos.',
                'defecto' => (string) config('services.version_tienda.ios', ''),
                'reglas' => 'nullable|string|max:20|regex:/^\d+(\.\d+){0,3}$/',
            ],

            'app.mensaje_actualizacion' => [
                'grupo' => 'app',
                'etiqueta' => 'Mensaje al exigir actualización',
                'tipo' => 'texto_largo',
                'ayuda' => 'Lo que se le dice a quien tiene una versión por debajo de la mínima.',
                'defecto' => 'Hay una versión nueva con mejoras importantes. Actualiza para seguir pidiendo.',
                'reglas' => 'nullable|string|max:300',
            ],
        ];
    }

    public static function existe(string $clave): bool
    {
        return array_key_exists($clave, self::todos());
    }

    public static function definicion(string $clave): ?array
    {
        return self::todos()[$clave] ?? null;
    }

    /** Las reglas de validación de todo el catálogo, para un `validate()`. */
    public static function reglas(): array
    {
        $reglas = [];

        foreach (self::todos() as $clave => $def) {
            // Los ajustes llegan como un objeto plano: {"operacion.horas_estancado": 24}
            $reglas[$clave] = 'sometimes|'.$def['reglas'];
        }

        return $reglas;
    }

    /**
     * Convierte el texto guardado al tipo que declara el catálogo.
     *
     * Todo se guarda como texto en una sola columna, así que sin esto
     * `app.mantenimiento` volvería como la cadena "0" —que en PHP es falsa, pero
     * en JSON es `"0"` y en JavaScript es VERDADERA—. Un modo mantenimiento que
     * se enciende solo por el tipo de dato es exactamente el fallo que nadie
     * encuentra leyendo el código.
     */
    public static function convertir(string $clave, ?string $crudo): mixed
    {
        $def = self::definicion($clave);

        if (! $def || $crudo === null) {
            return $def['defecto'] ?? null;
        }

        return match ($def['tipo']) {
            'porcentaje' => (float) $crudo,
            'decimal' => (float) $crudo,
            'entero' => (int) $crudo,
            'booleano' => filter_var($crudo, FILTER_VALIDATE_BOOLEAN),
            default => $crudo,
        };
    }

    /** El texto con el que se guarda un valor ya validado. */
    public static function aTexto(string $clave, mixed $valor): string
    {
        $def = self::definicion($clave);

        return match ($def['tipo'] ?? 'texto') {
            'booleano' => filter_var($valor, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            default => (string) $valor,
        };
    }
}

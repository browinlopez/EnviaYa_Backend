<?php

declare(strict_types=1);

namespace App\Support;

/** Módulos que aún leen tablas de MySQL en la rama V3; cada llamada marca un sitio a reabrir. */
final class PendienteEnV3
{
    public const CATALOGO = 'catalogo';

    public const PEDIDOS = 'pedidos';

    public const PROMOCIONES = 'promociones';

    public const CREDITO = 'credito';

    public const PAGOS = 'pagos';

    public const LOGISTICA = 'logistica';

    public const GASTOS = 'gastos';

    public const FACTURACION = 'facturacion';

    public const FINANZAS = 'finanzas';

    public const CONJUNTOS = 'conjuntos';

    /** @var list<string> los que ya pasaron: su módulo los añade aquí al pasar a la V3 */
    private static array $listos = [
        self::CATALOGO, self::PEDIDOS, self::PAGOS, self::CREDITO, self::LOGISTICA, self::CONJUNTOS,
    ];

    // Mientras falte, quien llama responde vacío en vez de consultar una tabla que la V3 no tiene.
    public static function listo(string $modulo): bool
    {
        return in_array($modulo, self::$listos, true);
    }
}

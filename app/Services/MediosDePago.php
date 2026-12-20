<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// Quién puede usar cada medio: encendido para todos, o solo para las cuentas de prueba.
final class MediosDePago
{
    private const CLAVE = 'medios_de_pago.disponibles';

    public const APAGADO = 'apagado';

    public const PRUEBAS = 'pruebas';

    public const ENCENDIDO = 'encendido';

    /** @return list<int> */
    public static function para(?int $userId): array
    {
        $datos = Cache::remember(self::CLAVE, 600, fn () => [
            'medios' => DB::table('payment_methods')->get(['id', 'status', 'only_testers'])
                ->map(fn ($m) => ['id' => (int) $m->id, 'estado' => self::estadoDe((int) $m->status, (bool) $m->only_testers)])
                ->all(),
            'cuentas' => DB::table('payment_test_accounts')->pluck('user_id')->map(fn ($id) => (int) $id)->all(),
        ]);
        $esDePrueba = $userId !== null && in_array($userId, $datos['cuentas'], true);

        return array_values(array_map(fn (array $m) => $m['id'], array_filter($datos['medios'], fn (array $m) => $m['estado'] === self::ENCENDIDO
            || ($m['estado'] === self::PRUEBAS && $esDePrueba))));
    }

    public static function disponible(int $metodo, ?int $userId): bool
    {
        return in_array($metodo, PagoEnLinea::metodosQueSeCobran(), true) && in_array($metodo, self::para($userId), true);
    }

    public static function estadoDe(int $status, bool $soloPruebas): string
    {
        return $soloPruebas ? self::PRUEBAS : ($status === 1 ? self::ENCENDIDO : self::APAGADO);
    }

    public static function olvidar(): void
    {
        Cache::forget(self::CLAVE);
    }
}

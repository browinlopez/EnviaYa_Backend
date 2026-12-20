<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;
use App\Models\Referidos\CodigoDeReferido;
use App\Models\Referidos\Referido;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * «VECI INVITA VECI» (P14).
 *
 * Cada usuario tiene un código. Quien se registra con el código de otro queda
 * atado a él como referido pendiente; cuando completa su primera compra, el
 * que invitó gana domicilios gratis SOLO al llegar a cada meta de amigos
 * calificados: 1 amigo da 1, 3 dan 2 más, 5 dan 3 más y 10 dan 5 más. Los
 * amigos intermedios no dan premio suelto, suman para la meta siguiente.
 */
class ProgramaDeReferidos
{
    /** Meta de amigos calificados => domicilios que se ganan al tocarla. */
    private const METAS = [1 => 1, 3 => 2, 5 => 3, 10 => 5];

    private const LETRAS = 'ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(private readonly BilleteraDeDomicilios $billetera) {}

    public function activo(): bool
    {
        return (bool) Ajustes::valor('operacion.referidos_activo');
    }

    public function codigoDe(int $userId): string
    {
        $existente = CodigoDeReferido::where('user_id', $userId)->value('code');
        if ($existente !== null) {
            return $existente;
        }

        try {
            return CodigoDeReferido::create(['user_id' => $userId, 'code' => $this->codigoLibre()])->code;
        } catch (QueryException) {
            return (string) CodigoDeReferido::where('user_id', $userId)->value('code');
        }
    }

    public function registrarInvitacion(int $referidoUserId, ?string $codigo): void
    {
        $codigo = strtoupper((string) preg_replace('/[\s\-]+/', '', (string) $codigo));
        if ($codigo === '') {
            return;
        }

        $referidorId = (int) CodigoDeReferido::whereRaw("REPLACE(code, '-', '') = ?", [$codigo])->value('user_id');
        if ($referidorId <= 0 || $referidorId === $referidoUserId) {
            return;
        }

        if (Referido::where('referred_user_id', $referidoUserId)->exists()) {
            return;
        }

        try {
            Referido::create([
                'referrer_user_id' => $referidorId,
                'referred_user_id' => $referidoUserId,
                'code' => $codigo,
                'status' => Referido::PENDIENTE,
            ]);
        } catch (QueryException) {
            // La unicidad de referido ya cerró una carrera: no hay nada que hacer.
        }
    }

    public function calificarPorVenta(OrdersSales $venta): void
    {
        if (! $this->activo()) {
            return;
        }

        $referidoUserId = (int) DB::table('buyers')->where('id', $venta->buyer_id)->value('user_id');
        if ($referidoUserId <= 0) {
            return;
        }

        DB::transaction(function () use ($referidoUserId, $venta) {
            $referido = Referido::where('referred_user_id', $referidoUserId)
                ->where('status', Referido::PENDIENTE)
                ->lockForUpdate()
                ->first();

            if ($referido === null) {
                return;
            }

            $referido->update([
                'status' => Referido::CALIFICADO,
                'qualified_sale_id' => $venta->id,
                'qualified_at' => now(),
            ]);

            $calificados = Referido::where('referrer_user_id', $referido->referrer_user_id)
                ->where('status', Referido::CALIFICADO)
                ->count();

            $premio = self::METAS[$calificados] ?? 0;
            if ($premio > 0) {
                $this->billetera->otorgar(
                    (int) $referido->referrer_user_id,
                    $premio,
                    (int) Ajustes::valor('operacion.referidos_vigencia_dias'),
                    'referido',
                    (int) $venta->id,
                );
            }
        });
    }

    /** @return array{code:string,calificados:int,pendientes:int,domicilios_ganados:int,proxima_meta:?int,faltan_para_meta:?int} */
    public function resumen(int $userId): array
    {
        $calificados = Referido::where('referrer_user_id', $userId)->where('status', Referido::CALIFICADO)->count();
        $pendientes = Referido::where('referrer_user_id', $userId)->where('status', Referido::PENDIENTE)->count();

        $metas = array_keys(self::METAS);
        sort($metas);
        $proxima = null;
        foreach ($metas as $meta) {
            if ($meta > $calificados) {
                $proxima = $meta;
                break;
            }
        }

        $ganados = 0;
        foreach (self::METAS as $meta => $premio) {
            if ($calificados >= $meta) {
                $ganados += $premio;
            }
        }

        return [
            'code' => $this->codigoDe($userId),
            'calificados' => $calificados,
            'pendientes' => $pendientes,
            'domicilios_ganados' => $ganados,
            'proxima_meta' => $proxima,
            'faltan_para_meta' => $proxima !== null ? $proxima - $calificados : null,
        ];
    }

    private function codigoLibre(): string
    {
        // Una letra y cuatro números (A2345): se dicta y se escribe rápido.
        do {
            $letra = self::LETRAS[random_int(0, strlen(self::LETRAS) - 1)];
            $code = $letra.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } while (CodigoDeReferido::where('code', $code)->exists());

        return $code;
    }
}

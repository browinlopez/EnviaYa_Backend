<?php

declare(strict_types=1);

namespace App\Services\Comercial;

use App\Models\Comercial\WinbackSend;
use App\Models\Marketing\Coupon;
use App\Models\User;
use App\Queries\ClientesInactivos;
use App\Services\Avisos;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// El cupón llega como aviso a la app: solo al inactivo de verdad que no recibió otro hace poco.
class RegresoDeClientes
{
    public function __construct(private readonly ClientesInactivos $inactivos) {}

    /** @return Collection<int, Coupon> los que se pueden mandar hoy */
    public function cuponesVigentes(): Collection
    {
        return Coupon::query()->vigente()->orderBy('ends_at')->get()
            ->reject(fn (Coupon $c) => $c->agotado())->values();
    }

    /**
     * @param  list<int>  $usuarios
     * @return array{enviados: int, omitidos: int}
     */
    public function enviar(int $cuponId, array $usuarios, int $dias, User $autor): array
    {
        $cupon = $this->cuponesVigentes()->firstWhere('id', $cuponId);
        if ($cupon === null) {
            throw ValidationException::withMessages(['coupon_id' => 'Ese cupón ya no está vigente o se agotó.']);
        }

        // Solo quien sale en la lista: el endpoint no sirve para escribirle a cualquiera.
        $validos = DB::query()->fromSub($this->inactivos->consulta($dias), 'i')
            ->whereIn('i.user_id', $usuarios)->pluck('i.user_id')->map(fn ($id) => (int) $id);

        $enviados = 0;
        foreach ($validos as $userId) {
            $nuevo = DB::transaction(function () use ($userId, $cupon, $dias, $autor) {
                User::whereKey($userId)->lockForUpdate()->first();
                $reciente = WinbackSend::where('user_id', $userId)
                    ->where('sent_at', '>', now()->subDays(ClientesInactivos::ESPERA_ENTRE_ENVIOS))->exists();

                return $reciente ? null : WinbackSend::create([
                    'user_id' => $userId, 'coupon_id' => $cupon->id, 'coupon_code' => $cupon->code,
                    'inactive_days' => $dias, 'sent_by' => $autor->getKey(), 'sent_at' => now(),
                ]);
            });

            if ($nuevo !== null) {
                Avisos::para($userId, 'cupon_de_regreso', $this->mensaje($cupon), array_filter([
                    'coupon_code' => $cupon->code,
                    'link_type' => $cupon->business_id ? 'business' : null,
                    'link_value' => $cupon->business_id ? (string) $cupon->business_id : null,
                ]));
                $enviados++;
            }
        }

        return ['enviados' => $enviados, 'omitidos' => count($usuarios) - $enviados];
    }

    public function mensaje(Coupon $c): string
    {
        $pesos = fn ($v) => '$'.number_format((float) $v, 0, ',', '.');
        $beneficio = match ($c->type) {
            Coupon::TIPO_PORCENTAJE => rtrim(rtrim(number_format((float) $c->value, 2, ',', '.'), '0'), ',').' % de descuento',
            Coupon::TIPO_FIJO => $pesos($c->value).' de descuento',
            default => 'el domicilio gratis',
        };

        return "Te extrañamos en VeciPa'Ya. Usa el código {$c->code} y llévate {$beneficio} en tu próximo pedido.";
    }
}

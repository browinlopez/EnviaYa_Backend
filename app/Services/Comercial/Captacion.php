<?php

declare(strict_types=1);

namespace App\Services\Comercial;

use App\Models\Business;
use App\Models\Comercial\Prospect;
use App\Models\Comercial\ProspectEvent;
use App\Models\Marketing\Promoter;
use App\Models\Operacion\LandingRequest;
use App\Models\Order\OrdersSales;
use App\Models\User;
use App\Services\Ajustes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Un prospecto se capta, se sigue y se reconoce por el celular al registrarse y comprar.
class Captacion
{
    // Solo dígitos, sin el 57 de Colombia; lo que no quede en diez dígitos no se puede emparejar.
    public static function normalizarCelular(?string $telefono): ?string
    {
        $digitos = (string) preg_replace('/\D/', '', (string) $telefono);

        if (strlen($digitos) === 12 && str_starts_with($digitos, '57')) {
            $digitos = substr($digitos, 2);
        }

        return strlen($digitos) === 10 ? $digitos : null;
    }

    /**
     * @param  array<string, mixed>  $datos  ya validados
     * @return array{0: Prospect, 1: bool} el prospecto y si ya existía
     */
    public function registrar(array $datos, User $autor, ?int $promoterId = null): array
    {
        $celular = self::normalizarCelular($datos['phone'] ?? null);
        $tipo = $datos['kind'] ?? 'comprador';

        if ($tipo === 'comprador' && $celular === null) {
            throw ValidationException::withMessages(['phone' => 'Escribe un celular de 10 dígitos.']);
        }

        // Quien ya tiene cuenta no es un cliente nuevo: no se capta ni se paga por él.
        if ($tipo === 'comprador' && $this->usuarioConCelular($celular) !== null) {
            throw ValidationException::withMessages(['phone' => 'Ese celular ya tiene cuenta en VeciPa\'Ya.']);
        }

        $promoterId ??= Promoter::where('user_id', $autor->getKey())->where('status', 1)->value('id');

        return DB::transaction(function () use ($datos, $autor, $celular, $tipo, $promoterId) {
            $abierto = $celular === null ? null : Prospect::where('phone', $celular)
                ->where('kind', $tipo)
                ->whereIn('stage', Prospect::ABIERTAS)
                ->lockForUpdate()
                ->latest('captured_at')
                ->first();

            if ($abierto !== null) {
                $this->anotar($abierto, 'visita', $datos['notes'] ?? 'Se volvió a captar.', $autor);

                return [$abierto, true];
            }

            $prospecto = Prospect::create([
                'kind' => $tipo,
                'source' => $datos['source'] ?? 'calle',
                'stage' => 'captado',
                'name' => trim((string) $datos['name']),
                'phone' => $celular,
                'phone_raw' => $datos['phone'] ?? null,
                'email' => $datos['email'] ?? null,
                'complex_id' => $datos['complex_id'] ?? null,
                'tower_unit' => $datos['tower_unit'] ?? null,
                'business_name' => $datos['business_name'] ?? null,
                'neighborhood' => $datos['neighborhood'] ?? null,
                'latitude' => $datos['latitude'] ?? null,
                'longitude' => $datos['longitude'] ?? null,
                'notes' => $datos['notes'] ?? null,
                'promoter_id' => $promoterId,
                'captured_by' => $autor->getKey(),
                'assigned_to' => $datos['assigned_to'] ?? null,
                'landing_request_id' => $datos['landing_request_id'] ?? null,
                'captured_at' => now(),
                'data_consent_at' => $datos['data_consent_at'] ?? now(),
            ]);

            return [$prospecto, false];
        });
    }

    /** @param  array<string, mixed>  $cambios  ya validados */
    public function cambiar(Prospect $prospecto, array $cambios, User $autor): Prospect
    {
        return DB::transaction(function () use ($prospecto, $cambios, $autor) {
            $antes = $prospecto->stage;
            $this->revisarEtapa($prospecto, $cambios['stage'] ?? $antes);

            if (array_key_exists('assigned_to', $cambios) && (int) $cambios['assigned_to'] !== (int) $prospecto->assigned_to) {
                $nombre = $cambios['assigned_to'] ? User::whereKey($cambios['assigned_to'])->value('name') : null;
                $this->anotar($prospecto, 'asignacion', $nombre ? "Asignado a {$nombre}." : 'Sin asesor.', $autor);
            }

            if (in_array($cambios['stage'] ?? null, Prospect::SIN_SEGUIMIENTO, true)) {
                $cambios['next_contact_at'] = null;
                $cambios['next_contact_note'] = null;
            }
            $this->anotarRecordatorio($prospecto, $cambios, $autor);

            $prospecto->fill($cambios)->save();

            if (isset($cambios['stage']) && $cambios['stage'] !== $antes) {
                $this->evento($prospecto, 'etapa', null, $autor->getKey(), $antes, $cambios['stage']);
            }

            return $prospecto->refresh();
        });
    }

    public function anotar(Prospect $prospecto, string $tipo, ?string $nota, User $autor): ProspectEvent
    {
        return $this->evento($prospecto, $tipo, $nota, $autor->getKey());
    }

    // Captado con ese celular y dentro de la vigencia: se convierte y se le paga al impulsador.
    public function convertirPorRegistro(User $usuario): void
    {
        $celular = self::normalizarCelular($usuario->phone);
        if ($celular === null) {
            return;
        }

        $registro = $usuario->created_at ?? now();
        $prospecto = Prospect::where('phone', $celular)
            ->where('kind', 'comprador')
            ->whereIn('stage', Prospect::ABIERTAS)
            ->whereNull('converted_user_id')
            ->where('captured_at', '<=', $registro)
            ->where('captured_at', '>=', $registro->copy()->subDays($this->vigencia()))
            ->lockForUpdate()
            ->latest('captured_at')
            ->first();

        if ($prospecto === null) {
            return;
        }

        $antes = $prospecto->stage;
        $prospecto->forceFill([
            'converted_user_id' => $usuario->getKey(),
            'registered_at' => $registro,
            'stage' => 'registrado',
        ])->save();
        $this->evento($prospecto, 'conversion', 'Se registró en la app con el mismo celular.', null, $antes, 'registrado');

        if ($prospecto->promoter_id === null) {
            return;
        }

        $activo = Promoter::whereKey($prospecto->promoter_id)->where('status', 1)->exists();
        if (! $activo) {
            return;
        }

        // Si ya escribió un código, esa descarga es la que se paga; el índice único impide la segunda.
        DB::table('promoter_downloads')->insertOrIgnore([
            'promoter_id' => $prospecto->promoter_id,
            'user_id' => $usuario->getKey(),
            'amount' => (int) Ajustes::valor('operacion.comision_impulsador'),
            'via' => 'telefono',
            'prospect_id' => $prospecto->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function marcarPrimeraCompra(OrdersSales $venta): void
    {
        $userId = (int) DB::table('buyers')->where('id', $venta->buyer_id)->value('user_id');
        if ($userId <= 0) {
            return;
        }

        $prospecto = Prospect::where('converted_user_id', $userId)->whereNull('first_purchase_at')->first();
        if ($prospecto === null) {
            return;
        }

        $this->activar($prospecto, Carbon::parse($venta->completed_at ?? now()));
    }

    // Celulares agregados después del registro y compras ya hechas. Se puede repetir.
    public function emparejar(): int
    {
        $hechos = 0;
        $desde = now()->subDays($this->vigencia() + 1);

        $candidatos = Prospect::where('kind', 'comprador')
            ->whereIn('stage', Prospect::ABIERTAS)
            ->whereNull('converted_user_id')
            ->whereNotNull('phone')
            ->where('captured_at', '>=', $desde)
            ->orderBy('captured_at')
            ->get(['id', 'phone']);

        foreach ($candidatos as $c) {
            $usuario = $this->usuarioConCelular($c->phone);
            $yaEnlazado = $usuario !== null && Prospect::where('converted_user_id', $usuario->getKey())->exists();

            if ($usuario !== null && ! $yaEnlazado) {
                DB::transaction(fn () => $this->convertirPorRegistro($usuario));
                $hechos += (int) Prospect::whereKey($c->id)->whereNotNull('converted_user_id')->exists();
            }
        }

        $sinCompra = Prospect::whereNotNull('converted_user_id')->whereNull('first_purchase_at')->get();
        foreach ($sinCompra as $p) {
            $primera = DB::table('sales as s')
                ->join('buyers as b', 'b.id', '=', 's.buyer_id')
                ->where('b.user_id', $p->converted_user_id)
                ->where('s.status', 'completed')
                ->min('s.completed_at');

            if ($primera !== null) {
                $this->activar($p, Carbon::parse($primera));
                $hechos++;
            }
        }

        return $hechos;
    }

    // La solicitud de la web ya trae la autorización de datos; sin ella no se pasa a prospecto.
    public function desdeSolicitud(LandingRequest $solicitud, User $autor): Prospect
    {
        $tipos = ['business' => 'tienda', 'residential_complex' => 'conjunto', 'neighbor' => 'comprador'];
        $tipo = $tipos[$solicitud->getRawOriginal('type')] ?? null;

        $motivo = match (true) {
            $tipo === null => 'Solo se convierten solicitudes de comercio, conjunto o vecino.',
            $solicitud->accepted_at === null => 'Esa persona no autorizó el uso de sus datos.',
            Prospect::where('landing_request_id', $solicitud->getKey())->exists() => 'Esa solicitud ya es un prospecto.',
            default => null,
        };
        if ($motivo !== null) {
            throw ValidationException::withMessages(['solicitud' => $motivo]);
        }

        [$prospecto] = $this->registrar([
            'kind' => $tipo,
            'source' => 'web',
            'name' => mb_substr((string) ($solicitud->name ?: 'Sin nombre'), 0, 150),
            'phone' => mb_substr((string) $solicitud->contact, 0, 30),
            'email' => $solicitud->contact_email,
            'neighborhood' => mb_substr((string) $solicitud->neighborhood, 0, 120) ?: null,
            'notes' => $solicitud->message,
            'landing_request_id' => $solicitud->getKey(),
            'data_consent_at' => $solicitud->accepted_at,
        ], $autor);

        return $prospecto;
    }

    // En un comprador, registrado y activo los pone el sistema: a mano serían cifras falsas.
    private function revisarEtapa(Prospect $prospecto, string $nueva): void
    {
        if ($nueva === $prospecto->stage) {
            return;
        }

        $manuales = [...Prospect::ABIERTAS, 'descartado', ...($prospecto->kind === 'comprador' ? [] : ['activo'])];

        if ($prospecto->converted_user_id !== null || ! in_array($nueva, $manuales, true)) {
            throw ValidationException::withMessages(['stage' => 'Esa etapa la pone el sistema cuando la persona se registra o compra.']);
        }
    }

    // Solo un prospecto de tienda sin convertir: si no, dos tiendas contarían por el mismo.
    public function tiendaPorCrear(int $id): Prospect
    {
        $prospecto = Prospect::query()->findOrFail($id);
        if ($prospecto->kind !== 'tienda' || $prospecto->converted_business_id !== null) {
            throw ValidationException::withMessages(['prospect_id' => 'Ese prospecto no es una tienda por crear o ya tiene su tienda.']);
        }

        return $prospecto;
    }

    // La tienda ya existe: el prospecto se cierra como activo y queda enlazado a ella.
    public function convertirEnTienda(Prospect $prospecto, Business $negocio, User $autor): void
    {
        // Bloqueado y revisado otra vez: dos altas a la vez del mismo prospecto dejaban dos tiendas.
        $prospecto = Prospect::query()->lockForUpdate()->findOrFail($prospecto->getKey());
        if ($prospecto->converted_business_id !== null) {
            throw ValidationException::withMessages(['prospect_id' => 'Ese prospecto ya tiene su tienda.']);
        }
        $antes = $prospecto->stage;
        $prospecto->forceFill([
            'converted_business_id' => $negocio->getKey(), 'registered_at' => $prospecto->registered_at ?? now(),
            'stage' => 'activo', 'next_contact_at' => null, 'next_contact_note' => null,
        ])->save();
        $this->evento($prospecto, 'conversion', "Se creó la tienda {$negocio->name}.", $autor->getKey(), $antes, 'activo');
    }

    public function vigencia(): int
    {
        return max(1, (int) Ajustes::valor('comercial.vigencia_captacion_dias'));
    }

    private function activar(Prospect $prospecto, Carbon $cuando): void
    {
        $antes = $prospecto->stage;
        $prospecto->forceFill(['first_purchase_at' => $cuando, 'stage' => 'activo', 'next_contact_at' => null, 'next_contact_note' => null])->save();
        $this->evento($prospecto, 'conversion', 'Hizo su primera compra.', null, $antes, 'activo');
    }

    /** @param  array<string, mixed>  $cambios */
    private function anotarRecordatorio(Prospect $prospecto, array $cambios, User $autor): void
    {
        if (! array_key_exists('next_contact_at', $cambios)) {
            return;
        }
        $antes = $prospecto->next_contact_at?->toDateString();
        $nueva = $cambios['next_contact_at'];
        $nota = $cambios['next_contact_note'] ?? null;

        if ($nueva === $antes && $nota === $prospecto->next_contact_note) {
            return;
        }
        $this->anotar($prospecto, 'recordatorio', $nueva === null
            ? 'Sin recordatorio.'
            : 'Contactar el '.Carbon::parse($nueva)->locale('es')->isoFormat('D [de] MMMM').($nota ? ": {$nota}" : '.'), $autor);
    }

    private function usuarioConCelular(?string $celular): ?User
    {
        if ($celular === null) {
            return null;
        }

        return User::whereRaw(User::soloDigitos('phone').' in (?, ?)', [$celular, '57'.$celular])->orderBy('id')->first();
    }

    private function evento(Prospect $p, string $tipo, ?string $nota, mixed $userId, ?string $de = null, ?string $a = null): ProspectEvent
    {
        return ProspectEvent::create([
            'prospect_id' => $p->id, 'type' => $tipo, 'note' => $nota, 'user_id' => $userId,
            'from_stage' => $de, 'to_stage' => $a,
        ]);
    }
}

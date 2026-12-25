<?php

declare(strict_types=1);

namespace App\Services\Identidad;

use App\Models\User;
use App\Models\User\UserAddress;
use App\Services\MediaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

// Borrar la cuenta (exigencia de Apple): en la V3 las FK son RESTRICT y el historial se queda.
final class BajaDeLaCuenta
{
    public const NOMBRE = 'Cuenta eliminada';

    public const MENSAJE = 'Mensaje eliminado';

    // La misma frase que exige `app.guard_sale_address`: con otra, la base rechaza el cambio.
    public const DIRECCION = 'Dirección eliminada';

    // Quita los datos de la persona y cierra todo acceso; pedidos, pagos y entregas quedan sin nombre.
    public function anonimizar(User $usuario): void
    {
        $id = (int) $usuario->getKey();

        $archivos = DB::transaction(function () use ($id): array {
            // Sin pasar por el modelo: la auditoría guardaría en `old_values` los datos que se borran.
            DB::table('users')->where('id', $id)->update([
                'name' => self::NOMBRE,
                'email' => "eliminada-{$id}@vecipaya.invalid",
                'phone' => null,
                'address' => null,
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'email_verification_token_hash' => null,
                'status' => 0,
                'deleted_at' => now(),
                'updated_at' => now(),
            ]);

            // Por el modelo: retirar la dirección también cierra la residencia en el conjunto (ADR-008).
            UserAddress::where('user_id', $id)->where('status', 1)->get()
                ->each(fn (UserAddress $d) => $d->update(['state' => 0]));

            DB::table('buyers')->where('user_id', $id)->update(['status' => 0]);
            DB::table('couriers')->where('user_id', $id)->update(['status' => 0, 'is_available' => false]);
            DB::table('owners')->where('user_id', $id)->update(['status' => 0]);
            DB::table('business_memberships')->where('user_id', $id)->update(['is_active' => false]);
            DB::table('complex_role_memberships')->where('user_id', $id)->update(['is_active' => false]);
            DB::table('complex_staff')->where('user_id', $id)->update(['is_active' => false]);

            DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)->where('tokenable_id', $id)->delete();
            DB::table('device_tokens')->where('user_id', $id)->delete();

            $this->olvidarLoQueEscribio($id);
            $this->olvidarDondeVive($id);

            return $this->olvidarSusPapeles($id);
        });

        // Fuera de la transacción: un archivo borrado no vuelve si la base se devuelve.
        foreach ($archivos as $clave) {
            try {
                Storage::disk(MediaService::DISCO)->delete($clave);
            } catch (Throwable $e) {
                Log::error('Baja de cuenta: quedó un archivo sin borrar.', ['clave' => $clave, 'error' => $e->getMessage()]);
            }
        }
    }

    // El comando y el panel rechazan por lo mismo: dos listas de motivos se separan con el tiempo.
    public function impedimento(?User $usuario): ?string
    {
        if (! $usuario || self::yaEliminada($usuario)) {
            return 'La cuenta no existe o ya se eliminó.';
        }
        if ($usuario->area_id !== null) {
            return 'Es una cuenta del equipo: se retira desde el panel.';
        }
        if (($n = $this->pedidosSinTerminar($usuario)) > 0) {
            return "Tiene {$n} pedidos sin terminar: se elimina cuando cierren.";
        }

        return null;
    }

    public static function yaEliminada(User $usuario): bool
    {
        return $usuario->email === "eliminada-{$usuario->getKey()}@vecipaya.invalid";
    }

    // Lo que la persona no puede dejar a medias: compras o entregas sin terminar.
    public function pedidosSinTerminar(User $usuario): int
    {
        $id = (int) $usuario->getKey();

        return DB::table('sales as s')->whereIn('s.status', ['pending', 'confirmed'])
            ->where(fn ($q) => $q
                ->whereIn('s.buyer_id', DB::table('buyers')->where('user_id', $id)->select('id'))
                ->orWhereExists(fn ($a) => $a->from('delivery_assignments as d')
                    ->join('couriers as c', 'c.id', '=', 'd.courier_id')
                    ->whereColumn('d.sale_id', 's.id')->whereNull('d.ended_at')->where('c.user_id', $id)))
            ->count();
    }

    // Las estrellas se quedan porque hacen el promedio; el comentario es de la persona.
    private function olvidarLoQueEscribio(int $id): void
    {
        $compradores = DB::table('buyers')->where('user_id', $id)->pluck('id');
        $repartidores = DB::table('couriers')->where('user_id', $id)->pluck('id');

        DB::table('business_user_favorites')->where('user_id', $id)->delete();
        DB::table('notifications')->where('user_id', $id)->delete();
        DB::table('business_reviews')->whereIn('buyer_id', $compradores)->update(['comment' => null]);
        DB::table('courier_reviews')->whereIn('buyer_id', $compradores)->update(['comment' => null]);
        DB::table('user_reviews')->where('user_id', $id)->orWhereIn('courier_id', $repartidores)->update(['comment' => null]);

        // La tarjeta de una preorden es un documento de la venta, no una conversación.
        DB::table('messages')->where('user_id', $id)
            ->whereNotExists(fn ($q) => $q->from('preorders')->whereColumn('preorders.message_id', 'messages.id'))
            ->update(['content' => self::MENSAJE]);
    }

    private function olvidarDondeVive(int $id): void
    {
        DB::table('sale_addresses')
            ->whereIn('sale_id', DB::table('sales')->select('sales.id')
                ->join('buyers', 'buyers.id', '=', 'sales.buyer_id')->where('buyers.user_id', $id))
            ->update([
                'address_line' => self::DIRECCION, 'user_address_id' => null,
                'complex_name' => null, 'tower' => null, 'apartment' => null,
                'latitude' => null, 'longitude' => null, 'recipient_name' => null, 'recipient_phone' => null,
            ]);

        DB::table('user_addresses')->where('user_id', $id)->update([
            'address' => self::DIRECCION, 'street' => null, 'name' => null, 'latitude' => null, 'longitude' => null,
            'complex_id' => null, 'complex_unit_id' => null,
        ]);
    }

    /** @return list<string> */
    private function olvidarSusPapeles(int $id): array
    {
        $repartidores = DB::table('couriers')->where('user_id', $id)->pluck('id');
        $papeles = DB::table('courier_documents')->whereIn('courier_id', $repartidores);

        // El contrato firmado se conserva: lo pide la norma laboral.
        $contratos = DB::table('couriers')->where('user_id', $id)->whereNotNull('contract_media_id')->pluck('contract_media_id');
        $archivos = DB::table('media_files')->whereNotIn('id', $contratos)
            ->where(fn ($q) => $q
                ->whereIn('id', (clone $papeles)->whereNotNull('media_id')->select('media_id'))
                ->orWhere(fn ($u) => $u->where('entity_type', 'usuarios')->where('entity_id', $id)))
            ->get(['id', 'object_key']);

        $papeles->delete();
        DB::table('media_files')->whereIn('id', $archivos->pluck('id'))->delete();
        DB::table('courier_location_history')->whereIn('courier_id', $repartidores)->delete();
        DB::table('couriers')->where('user_id', $id)->update(['document' => null]);

        return array_values($archivos->pluck('object_key')->map(fn ($k) => (string) $k)->all());
    }
}

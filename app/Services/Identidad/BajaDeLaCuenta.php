<?php

declare(strict_types=1);

namespace App\Services\Identidad;

use App\Models\Conjunto\ComplexMove;
use App\Models\User;
use App\Models\User\UserAddress;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\FotosDeCasos;
use App\Services\MediaService;
use Illuminate\Database\Query\Builder;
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

            // Un enlace suyo ya compartido no puede seguir abriendo la portería.
            DB::table('complex_visit_invitations')->where('user_id', $id)->whereNull('cancelled_at')
                ->where('visit_date', '>=', now()->toDateString())->update(['cancelled_at' => now(), 'updated_at' => now()]);

            DB::table('complex_moves')->where('created_by', $id)->whereIn('status', ComplexMove::VIVAS)
                ->where('starts_at', '>', now())->update(['status' => ComplexMove::CANCELADA, 'cancelled_at' => now(), 'updated_at' => now()]);

            DB::table('buyers')->where('user_id', $id)->update(['status' => 0]);
            DB::table('couriers')->where('user_id', $id)->update(['status' => 0, 'is_available' => false]);
            DB::table('owners')->where('user_id', $id)->update(['status' => 0]);
            DB::table('business_memberships')->where('user_id', $id)->update(['is_active' => false]);
            DB::table('complex_role_memberships')->where('user_id', $id)->update(['is_active' => false]);
            DB::table('complex_staff')->where('user_id', $id)->update(['is_active' => false]);

            DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)->where('tokenable_id', $id)->delete();
            DB::table('device_tokens')->where('user_id', $id)->delete();

            return $this->olvidar($id);
        });

        $this->borrarArchivos($archivos);
    }

    // Las bajas de antes del 24 de diciembre de 2026 cerraron la cuenta y dejaron todo esto.
    public function repasar(int $id): void
    {
        $this->borrarArchivos(DB::transaction(fn (): array => $this->olvidar($id)));
    }

    /** @return list<int> */
    public function dadasDeBaja(): array
    {
        return array_values(DB::table('users')->whereNotNull('deleted_at')
            ->whereRaw("email = 'eliminada-' || id || '@vecipaya.invalid'")
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    /** @return array<string, int> */
    public function loQueQueda(int $id): array
    {
        $compradores = DB::table('buyers')->where('user_id', $id)->select('id');
        $repartidores = DB::table('couriers')->where('user_id', $id)->select('id');

        return [
            'favoritos' => DB::table('business_user_favorites')->where('user_id', $id)->count(),
            'avisos' => DB::table('notifications')->where('user_id', $id)->count(),
            'comentarios' => DB::table('business_reviews')->whereIn('buyer_id', $compradores)->whereNotNull('comment')->count()
                + DB::table('courier_reviews')->whereIn('buyer_id', $compradores)->whereNotNull('comment')->count()
                + $this->resenasDePersonas($id)->whereNotNull('comment')->count(),
            'mensajes' => $this->mensajes($id)->where('content', '<>', self::MENSAJE)->count(),
            'casos_del_conjunto' => DB::table('complex_cases')->where('user_id', $id)->where('description', '<>', self::MENSAJE)->count()
                + DB::table('complex_moves')->where('created_by', $id)->whereNotNull('plate')->count()
                + DB::table('complex_censuses')->where('submitted_by', $id)->whereNull('ended_at')->count()
                + DB::table('complex_incident_messages')->where('user_id', $id)->where('from_admin', false)->where('body', '<>', self::MENSAJE)->count(),
            'direcciones' => $this->direccionesDePedidos($id)->where('address_line', '<>', self::DIRECCION)->count()
                + DB::table('user_addresses')->where('user_id', $id)->where('address', '<>', self::DIRECCION)->count(),
            'documentos' => DB::table('courier_documents')->whereIn('courier_id', $repartidores)->count()
                + $this->archivos($id)->count()
                + DB::table('couriers')->where('user_id', $id)->whereNotNull('document')->count(),
            'recorridos' => DB::table('courier_location_history')->whereIn('courier_id', $repartidores)->count(),
        ];
    }

    /** @return list<string> */
    private function olvidar(int $id): array
    {
        $this->olvidarLoQueEscribio($id);
        $this->olvidarDondeVive($id);

        return $this->olvidarSusPapeles($id);
    }

    /** @param list<string> $archivos */
    private function borrarArchivos(array $archivos): void
    {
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
        if (($n = $this->pedidosSinTerminar((int) $usuario->getKey())) > 0) {
            return "Tiene {$n} pedidos sin terminar: se elimina cuando cierren.";
        }

        return null;
    }

    public static function yaEliminada(User $usuario): bool
    {
        return $usuario->email === "eliminada-{$usuario->getKey()}@vecipaya.invalid";
    }

    // Lo que la persona no puede dejar a medias: compras o entregas sin terminar.
    public function pedidosSinTerminar(int $id): int
    {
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

        DB::table('business_user_favorites')->where('user_id', $id)->delete();
        DB::table('notifications')->where('user_id', $id)->delete();
        DB::table('business_reviews')->whereIn('buyer_id', $compradores)->update(['comment' => null]);
        DB::table('courier_reviews')->whereIn('buyer_id', $compradores)->update(['comment' => null]);
        $this->resenasDePersonas($id)->update(['comment' => null]);

        $this->mensajes($id)->update(['content' => self::MENSAJE]);

        // El caso queda para la administración con su respuesta, sin lo que escribió la persona.
        DB::table('complex_cases')->where('user_id', $id)->update(['subject' => self::MENSAJE, 'description' => self::MENSAJE]);
        DB::table('complex_case_messages')->where('user_id', $id)->where('from_admin', false)->update(['body' => self::MENSAJE]);
        DB::table('complex_incident_messages')->where('user_id', $id)->where('from_admin', false)->update(['body' => self::MENSAJE]);
        DB::table('complex_moves')->where('created_by', $id)->update(['plate' => null, 'note' => null]);
        // El registro queda seis meses más; lo borra `conjuntos:podar-casos`.
        CensoDelConjunto::desactivar(DB::table('complex_censuses')->where('submitted_by', $id)->pluck('id'));
    }

    private function olvidarDondeVive(int $id): void
    {
        $this->direccionesDePedidos($id)->update([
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
        $archivos = $this->archivos($id)->get(['id', 'object_key']);

        DB::table('courier_documents')->whereIn('courier_id', $repartidores)->delete();
        DB::table('media_files')->whereIn('id', $archivos->pluck('id'))->delete();
        DB::table('courier_location_history')->whereIn('courier_id', $repartidores)->delete();
        DB::table('couriers')->where('user_id', $id)->update(['document' => null]);

        return array_values($archivos->pluck('object_key')->map(fn ($k) => (string) $k)->all());
    }

    private function resenasDePersonas(int $id): Builder
    {
        return DB::table('user_reviews')->where(fn ($q) => $q->where('user_id', $id)
            ->orWhereIn('courier_id', DB::table('couriers')->where('user_id', $id)->select('id')));
    }

    // La tarjeta de una preorden es un documento de la venta, no una conversación.
    private function mensajes(int $id): Builder
    {
        return DB::table('messages')->where('user_id', $id)
            ->whereNotExists(fn ($q) => $q->from('preorders')->whereColumn('preorders.message_id', 'messages.id'));
    }

    private function direccionesDePedidos(int $id): Builder
    {
        return DB::table('sale_addresses')->whereIn('sale_id', DB::table('sales')->select('sales.id')
            ->join('buyers', 'buyers.id', '=', 'sales.buyer_id')->where('buyers.user_id', $id));
    }

    // El contrato firmado se conserva: lo pide la norma laboral.
    private function archivos(int $id): Builder
    {
        $domiciliario = fn () => DB::table('couriers')->where('user_id', $id);

        return DB::table('media_files')
            ->whereNotIn('id', $domiciliario()->whereNotNull('contract_media_id')->select('contract_media_id'))
            ->where(fn ($q) => $q
                ->whereIn('id', DB::table('courier_documents')->whereNotNull('media_id')
                    ->whereIn('courier_id', $domiciliario()->select('id'))->select('media_id'))
                ->orWhere(fn ($u) => $u->where('entity_type', 'usuarios')->where('entity_id', $id))
                ->orWhere(fn ($f) => $f->whereIn('entity_type', FotosDeCasos::ENTIDADES)->where('uploaded_by', $id)));
    }
}

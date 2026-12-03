<?php

declare(strict_types=1);

namespace App\Services\Identidad;

use App\Models\User;
use App\Models\User\UserAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// Borrar la cuenta (exigencia de Apple): en la V3 las FK son RESTRICT y el historial se queda.
final class BajaDeLaCuenta
{
    public const NOMBRE = 'Cuenta eliminada';

    // Quita los datos de la persona y cierra todo acceso; pedidos, pagos y entregas quedan sin nombre.
    public function anonimizar(User $usuario): void
    {
        $id = (int) $usuario->getKey();

        DB::transaction(function () use ($id) {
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
        });
    }
}

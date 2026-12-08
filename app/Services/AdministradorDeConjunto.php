<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Conjunto\ComplexStaff;
use App\Models\User;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Nombrar al administrador de un conjunto. Son 150 lineas con tres reglas que no se ven leyendo el controlador: aceptar un correo que ya existe (mudarse o reponer un acceso es mas frecuente que equivocarse), NO quitarle el administrador a otro conjunto, y devolver la contrasena generada una sola vez.
 */
class AdministradorDeConjunto
{
    /*
     * Este servicio SI devuelve `response()->json()`, a diferencia del
     * resto. Es deliberado y esta a medias: el metodo mezcla la regla con
     * la respuesta HTTP, y separarlo bien exige repensar los cuatro
     * caminos de error que tiene dentro. Se mueve entero ahora —que ya es
     * ganancia: 150 lineas fuera del controlador y un sitio unico donde
     * vive la regla— y se limpia cuando alguien lo toque de verdad.
     */

    /**
     * Crea o repone al administrador de un conjunto.
     *
     * Acepta un correo que ya exista: mudarse de conjunto o reponer un acceso
     * perdido es mas frecuente que equivocarse, y fallar con "ese correo ya
     * esta usado" obligaria a borrar la cuenta a mano en la base.
     */
    public function assignComplexOwner(Request $request, $id)
    {
        $conjunto = DB::table('residential_complexes')->where('id', $id)->first();
        abort_if(! $conjunto, 404, 'El conjunto no existe.');
        $id = (int) $id;

        $datos = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:20',
            'password' => 'nullable|string|min:8|max:72',
        ]);

        // Nombrarla aquí dejaría sin administrador al conjunto que ya administra.
        $yaEs = DB::table('complex_staff as cs')
            ->join('residential_complexes as rc', 'rc.id', '=', 'cs.complex_id')
            ->join('users as u', 'u.id', '=', 'cs.user_id')
            ->where('u.email', $request->input('email'))
            ->where('cs.role', ComplexStaff::DUENO)
            ->where('cs.is_active', true)
            ->where('cs.complex_id', '!=', $id)
            ->first(['rc.name']);

        if ($yaEs) {
            return response()->json([
                'message' => "Esa persona ya administra {$yaEs->name}. Nombrarla aca dejaria ese "
                    .'conjunto sin administrador. Usa otro correo, o nombrale primero un reemplazo alli.',
            ], 422);
        }

        $generada = empty($datos['password']);
        $clave = $generada ? Str::password(14) : $datos['password'];

        $existente = User::where('email', $datos['email'])->first();

        // Una cuenta de otro rol tiene perfil y pedidos que quedarían colgando de un rol que no los ve.
        if ($existente && ! in_array((int) $existente->rol, [ComplexStaff::ROL_DUENO, ComplexStaff::ROL_CELADOR], true)) {
            return response()->json([
                'message' => 'Ese correo ya pertenece a otra cuenta de la plataforma '
                    ."({$existente->name}). Usa un correo distinto para el administrador del conjunto.",
            ], 422);
        }

        $roles = app(RolesDelUsuario::class);
        $vinculos = app(VinculosDelRol::class);

        $usuario = DB::transaction(function () use ($datos, $clave, $existente, $id, $request, $roles, $vinculos) {
            $usuario = $existente ?? new User(['email' => $datos['email'], 'qualification' => 0]);
            $usuario->fill([
                'name' => $datos['name'],
                'phone' => $datos['phone'] ?? $existente?->phone,
                'password' => Hash::make($clave),
                'state' => true,
            ])->forceFill(['email_verified_at' => now()])->save();
            $userId = (int) $usuario->getKey();

            // El administrador anterior queda de celador, con su rol y su ficha.
            $anteriores = ComplexStaff::where('complex_id', $id)
                ->where('role', ComplexStaff::DUENO)
                ->where('user_id', '!=', $userId)
                ->pluck('user_id');

            foreach ($anteriores as $anterior) {
                $roles->cambiar((int) $anterior, ComplexStaff::ROL_CELADOR, ['complex_id' => $id]);
                $vinculos->ponerEnConjunto((int) $anterior, $id, ComplexStaff::ROL_CELADOR);
            }

            $roles->cambiar($usuario, ComplexStaff::ROL_DUENO, ['complex_id' => $id]);
            $vinculos->ponerEnConjunto($userId, $id, ComplexStaff::ROL_DUENO, $request->user()?->user_id);

            return $userId;
        });

        return response()->json([
            'message' => $existente ? 'Acceso repuesto.' : 'Administrador creado.',
            'user_id' => $usuario,
            'email' => $datos['email'],
            // Solo cuando la genero el servidor: si la escribio quien llama,
            // devolverla no aporta nada y la deja en un log mas.
            'password' => $generada ? $clave : null,
        ], $existente ? 200 : 201);
    }

    /* ==================================================================
       PROPIETARIOS
       ================================================================== */
}

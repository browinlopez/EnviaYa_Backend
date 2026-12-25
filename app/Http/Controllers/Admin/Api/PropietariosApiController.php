<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CrearPropietarioRequest;
use App\Models\Order\OrdersSales;
use App\Models\Owner\Owner;
use App\Models\User;
use App\Queries\PropietariosDelPanel;
use App\Services\Negocios\DuenosDelNegocio;
use App\Support\RangoDeFechas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class PropietariosApiController extends Controller
{
    /** El listado del panel. La consulta vive en `Queries/PropietariosDelPanel`. */
    public function owners(Request $request)
    {
        // Por fecha de alta de la cuenta, que es la que muestra la tabla.
        return response()->json(
            (new PropietariosDelPanel(OrdersSales::ENTREGADO))->listado(RangoDeFechas::delPanel($request))
        );

    }

    /** Tipos de documento y negocios libres, para los selectores de la ficha. */
    public function ownerOptions()
    {
        return response()->json(
            (new PropietariosDelPanel(OrdersSales::ENTREGADO))->opcionesDeLaFicha()
        );
    }

    /**
     * Crea un propietario: la cuenta de usuario (rol 2) y su ficha `owner`.
     *
     * Se hace en una transacción porque un usuario sin fila en `owner` puede
     * entrar a la app pero no administrar nada, y eso es peor que no existir.
     */
    public function storeOwner(CrearPropietarioRequest $request)
    {
        $datos = $request->validated();

        $ownerId = DB::transaction(function () use ($datos) {
            // El rol 2 sale de la membresía al vincular un negocio; sin negocio queda sin rol (ADR-002).
            $userId = (int) User::create([
                'name' => $datos['name'],
                'email' => $datos['email'],
                'password' => Hash::make($datos['password']),
                'phone' => $datos['phone'] ?? null,
                'address' => $datos['address'] ?? null,
                'state' => (bool) ($datos['state'] ?? true),
                'qualification' => 0,
                // Lo da de alta un administrador: sin verificar, el login lo
                // rechazaría y la cuenta nacería inservible.
                'email_verified_at' => now(),
            ])->getKey();

            $ownerId = (int) Owner::create([
                'user_id' => $userId,
                'document_type_id' => $datos['document_type_id'] ?? null,
                'document_number' => $datos['document_number'] ?? null,
                'birthdate' => $datos['birthdate'] ?? null,
                'contact_secondary' => $datos['contact_secondary'] ?? null,
                'notes' => $datos['notes'] ?? null,
                'state' => (int) ($datos['state'] ?? 1),
            ])->getKey();

            $this->asignarNegocios($ownerId, $datos['business_ids'] ?? []);

            return $ownerId;
        });

        return response()->json(['message' => 'Propietario creado.', 'owner_id' => $ownerId], 201);
    }

    public function updateOwner(Request $request, $id)
    {
        $owner = DB::table('owners')->where('id', $id)->first();
        abort_if(! $owner, 404, 'El propietario no existe.');

        $datos = $request->validate([
            'name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($owner->user_id)],
            'password' => 'sometimes|nullable|string|min:6',
            'phone' => 'sometimes|nullable|string|max:20',
            'address' => 'sometimes|nullable|string|max:255',
            'document_type_id' => 'sometimes|nullable|integer|exists:document_types,id',
            'document_number' => 'sometimes|nullable|string|max:50',
            'birthdate' => 'sometimes|nullable|date',
            'contact_secondary' => 'sometimes|nullable|string|max:45',
            'notes' => 'sometimes|nullable|string',
            'state' => 'sometimes|boolean',
            'business_ids' => 'sometimes|array',
            'business_ids.*' => 'integer|exists:businesses,id',
        ]);

        DB::transaction(function () use ($datos, $owner, $id) {
            $cuenta = array_filter([
                'name' => $datos['name'] ?? null,
                'email' => $datos['email'] ?? null,
                'phone' => array_key_exists('phone', $datos) ? $datos['phone'] : null,
                'address' => array_key_exists('address', $datos) ? $datos['address'] : null,
            ], fn ($v) => $v !== null);

            if (array_key_exists('state', $datos)) {
                $cuenta['status'] = (int) $datos['state'];
            }
            if (! empty($datos['password'])) {
                $cuenta['password'] = Hash::make($datos['password']);
            }
            if ($cuenta) {
                DB::table('users')->where('id', $owner->user_id)->update($cuenta);
            }

            // Apagarlo bloquea el login, no el token que ya tenía: se le cierran las sesiones abiertas.
            if (array_key_exists('state', $datos) && ! $datos['state']) {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $owner->user_id)
                    ->delete();
            }

            $ficha = [];
            // Nombres de la API a la izquierda, columnas V3 a la derecha.
            $columnas = ['document_type_id' => 'document_type_id', 'document_number' => 'document_number',
                'birthdate' => 'birth_date', 'contact_secondary' => 'contact_secondary', 'notes' => 'notes'];
            foreach ($columnas as $campo => $columna) {
                if (array_key_exists($campo, $datos)) {
                    $ficha[$columna] = $datos[$campo];
                }
            }
            if (array_key_exists('state', $datos)) {
                $ficha['status'] = (int) $datos['state'];
            }
            if ($ficha) {
                DB::table('owners')->where('id', $id)->update($ficha);
            }

            if (array_key_exists('business_ids', $datos)) {
                $this->asignarNegocios((int) $id, $datos['business_ids']);
            }
        });

        return response()->json(['message' => 'Propietario actualizado.']);
    }

    /**
     * Reescribe qué negocios administra un propietario.
     *
     * Un negocio tiene un dueño y solo uno: al asignarlo se retira de quien lo
     * tuviera antes, o quedaría con dos administradores y ninguno de los dos
     * sabría por qué ve pedidos ajenos.
     */
    private function asignarNegocios(int $ownerId, array $ids): void
    {
        app(DuenosDelNegocio::class)->reasignar($ownerId, $ids);
    }

    /* ==================================================================
       CONVERSACIONES
       ================================================================== */
}

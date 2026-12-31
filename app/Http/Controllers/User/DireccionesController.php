<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\AgregarDireccionRequest;
use App\Http\Requests\User\BorrarDireccionRequest;
use App\Http\Requests\User\DireccionesDelUsuarioRequest;
use App\Http\Resources\Usuario\DireccionResource;
use App\Models\Buyer\ResidentialComplex;
use App\Models\User\UserAddress;
use App\Services\Conjuntos\CatalogoDelConjunto;
use App\Services\Conjuntos\DireccionPrincipal;
use App\Services\MunicipioPorNombre;
use App\Services\ResidenciaDelConjunto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DireccionesController extends Controller
{
    use ComprobarPertenencia;

    // Obtener direcciones del usuario con jerarquía completa
    public function getAddresses(DireccionesDelUsuarioRequest $request)
    {

        /*
         * La direccion de la casa de otra persona, con coordenadas.
         *
         * `user_id` llegaba en el cuerpo y no se comparaba con nadie: con
         * cualquier cuenta se listaban las direcciones de cualquiera, y los
         * identificadores son correlativos.
         */
        if ($no = $this->negarCuentaAjena($request, $request->user_id)) {
            return $no;
        }

        $addresses = UserAddress::where('user_id', $request->user_id)
            ->where('status', 1)
            ->with([
                'alias:id,name',
                'complex:id,name',
                'unit.tower',
                'municipality:id,name,department_id',
                'municipality.department:id,name,country_id',
                'municipality.department.country:id,name,iso_code',
            ])
            ->get();

        // Una consulta para todas: la residencia vive en la membresía, no en la dirección.
        $residencias = app(ResidenciaDelConjunto::class)->estadosDe((int) $request->user_id);

        $addresses = $addresses->map(function ($address) use ($residencias) {
            $address->setAttribute('residency_state', $residencias[(int) $address->complex_unit_id] ?? null);

            return (new DireccionResource($address))->resolve();
        });

        return response()->json($addresses);
    }

    // Agregar dirección a un usuario
    public function addAddress(AgregarDireccionRequest $request)
    {

        /*
         * Si no se reconoce el municipio se guarda igual, sin él.
         *
         * Rechazar la dirección por eso dejaría a alguien sin poder pedir por
         * vivir en un municipio que todavía no está en la tabla —y la dirección
         * del mapa, que es la que usa el domiciliario, ya está completa—.
         */
        $municipioId = $request->municipality_id
            ?? MunicipioPorNombre::resolver($request->municipality, $request->department);

        if ($no = $this->negarCuentaAjena($request, $request->user_id)) {
            return $no;
        }

        $conjunto = $this->conjuntoDeLaDireccion($request);

        if ($conjunto['complex_id']) {
            $c = ResidentialComplex::find($conjunto['complex_id']);
            if ($c && ! $c->torreValida($conjunto['tower'])) {
                return response()->json([
                    'message' => "{$c->name} tiene {$c->towers_count} torres: revisa el número de la torre.",
                    'errors' => ['tower' => ['Esa torre no existe en el conjunto.']],
                ], 422);
            }
            // Solo cuando la app eligió el conjunto: la heredada por cercanía ya es una unidad que existe.
            if ($c && $request->complex_id && ! app(CatalogoDelConjunto::class)->admite((int) $c->id, $conjunto['tower'], $conjunto['apartment'])) {
                return CatalogoDelConjunto::apartamentoInventado($c, $conjunto['tower']);
            }
        }

        $address = app(DireccionPrincipal::class)->agregar((int) $request->user_id, [
            'address' => $request->address,
            'street' => $request->street,
            'complex_id' => $conjunto['complex_id'],
            'tower' => $conjunto['tower'],
            'apartment' => $conjunto['apartment'],
            'municipality_id' => $municipioId,
            'alias_id' => $request->alias_id,
            'nombre' => $request->nombre ? trim((string) $request->nombre) : null,
            'latitude' => $request->latitude,
            'longitude' => $request->longitude,
            'state' => true,
        ], $request->boolean('es_principal'), $request->integer('reemplaza_a') ?: null);

        return response()->json($address, 201);
    }

    /** A cuántos metros del conjunto se da por hecho que la dirección es la suya. */
    private const CERCA_DEL_CONJUNTO_M = 150;

    // Con «mi ubicación» en casa la dirección llegaba sin conjunto y la portería rechazaba.
    /** @return array{complex_id: int|null, tower: string|null, apartment: string|null} */
    private function conjuntoDeLaDireccion(AgregarDireccionRequest $request): array
    {
        if ($request->complex_id) {
            return [
                'complex_id' => (int) $request->complex_id,
                'tower' => $request->tower,
                'apartment' => $request->apartment,
            ];
        }

        $nada = ['complex_id' => null, 'tower' => null, 'apartment' => null];

        // La casa junto al conjunto quedaba con la torre del registro aunque dijera que no era ahí.
        if ($request->has('en_conjunto') && $request->en_conjunto !== null && ! $request->boolean('en_conjunto')) {
            return $nada;
        }

        if ($request->latitude === null || $request->longitude === null) {
            return $nada;
        }

        // Sus conjuntos salen de sus propias direcciones: la residencia es de la dirección (ADR-008 §1).
        $conjuntos = ResidentialComplex::query()
            ->whereIn('id', UserAddress::where('user_id', $request->user_id)
                ->whereNotNull('complex_id')->select('complex_id'))
            ->whereNotNull('latitude')->whereNotNull('longitude')
            ->get(['id', 'latitude', 'longitude']);

        foreach ($conjuntos as $c) {
            $metros = self::metrosEntre(
                (float) $request->latitude, (float) $request->longitude,
                (float) $c->latitude, (float) $c->longitude,
            );

            if ($metros > self::CERCA_DEL_CONJUNTO_M) {
                continue;
            }

            $anterior = UserAddress::with('unit.tower')
                ->where('user_id', $request->user_id)
                ->where('complex_id', $c->complex_id)
                ->whereNotNull('complex_unit_id')
                ->orderByDesc('id')
                ->first();

            if ($anterior) {
                return [
                    'complex_id' => (int) $c->complex_id,
                    'tower' => $anterior->tower,
                    'apartment' => $anterior->apartment,
                ];
            }
        }

        return $nada;
    }

    /** Distancia en metros entre dos puntos (haversine). */
    private static function metrosEntre(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    // Donde vive: solo esta abre residencia, y la administración del conjunto la confirma.
    public function ponerPrincipal(Request $request, int $id): JsonResponse
    {
        $userId = (int) $request->user()->user_id;
        $direccion = app(DireccionPrincipal::class)->poner($userId, $id);
        if (! $direccion) {
            return response()->json(['message' => 'La dirección no existe o no es tuya.'], 404);
        }

        $estados = app(ResidenciaDelConjunto::class)->estadosDe($userId);

        return response()->json([
            'message' => 'Listo: esta es la dirección donde vives.',
            'address_id' => $direccion->address_id,
            'residency_state' => $estados[(int) $direccion->complex_unit_id] ?? null,
        ]);
    }

    /**
     * RETIRAR UNA DIRECCIÓN
     *
     * La app ofrecía el botón de borrar desde hacía tiempo —con su diálogo de
     * confirmación y todo— y al aceptar no ocurría nada, porque este endpoint
     * no existía.
     *
     * Se marca como inactiva en vez de borrarla: los pedidos ya hechos
     * apuntan a ella, y eliminarla de verdad dejaría el histórico sin poder
     * decir a dónde se entregó.
     *
     * La comprobación de pertenencia es lo importante: sin ella, cualquiera
     * con sesión podría retirar la dirección de otra persona probando
     * identificadores.
     */
    public function deleteAddress(BorrarDireccionRequest $request, $id)
    {

        // Sin esto se borraba la direccion de cualquiera pasando su user_id.
        if ($no = $this->negarCuentaAjena($request, $request->user_id)) {
            return $no;
        }

        $address = UserAddress::whereKey($id)
            ->where('user_id', $request->user_id)
            ->first();

        if (! $address) {
            return response()->json([
                'message' => 'La dirección no existe o no es tuya.',
            ], 404);
        }

        app(DireccionPrincipal::class)->retirar($address);

        return response()->json(['message' => 'Dirección eliminada.']);
    }
}

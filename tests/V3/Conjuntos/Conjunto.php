<?php

declare(strict_types=1);

namespace Tests\V3\Conjuntos;

use App\Models\Conjunto\ComplexStaff;
use App\Models\User;
use App\Models\User\UserAddress;
use App\Services\Conjuntos\DireccionPrincipal;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\VinculosDelRol;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Un conjunto con su administrador y su celador, y vecinos con dirección; se deshace al final.
final class Conjunto
{
    public int $id;

    public User $dueno;

    public User $celador;

    /** @param array<string, mixed> $datos */
    public static function armar(array $datos = []): self
    {
        $c = new self;
        $c->id = (int) DB::table('residential_complexes')->insertGetId($datos + [
            'name' => 'Conjunto '.Str::random(6), 'address' => 'Calle 80 # 10-20',
            'towers_count' => 5, 'apartments_per_tower' => 20,
        ]);
        $c->dueno = self::personal(ComplexStaff::ROL_DUENO, $c->id);
        $c->celador = self::personal(ComplexStaff::ROL_CELADOR, $c->id);

        return $c;
    }

    public static function personal(int $rol, int $complexId): User
    {
        $usuario = User::create([
            'name' => 'Personal '.$rol, 'email' => 'v3-'.Str::lower(Str::random(10)).'@vecipaya.test',
            'password' => Hash::make(Personas::CLAVE), 'state' => true, 'email_verified_at' => now(),
        ]);
        app(VinculosDelRol::class)->ponerEnConjunto((int) $usuario->getKey(), $complexId, $rol);
        app(RolesDelUsuario::class)->asignar($usuario, $rol, ['complex_id' => $complexId]);

        return $usuario->fresh();
    }

    // Confirmado por defecto: casi todas las pruebas son de quien ya autoriza visitas.
    public function vecino(string $torre, string $apto, bool $confirmado = true): User
    {
        $vecino = Personas::con(1);
        $this->direccion($vecino, $torre, $apto);

        if ($confirmado) {
            DB::table('complex_unit_memberships')->where('user_id', $vecino->getKey())->whereNull('ended_at')
                ->update(['confirmation_status' => 'confirmed']);
        }

        return $vecino;
    }

    public function direccion(User $vecino, string $torre, string $apto): UserAddress
    {
        return UserAddress::create([
            'user_id' => $vecino->getKey(), 'address' => 'Calle 80 # 10-20', 'complex_id' => $this->id,
            'tower' => $torre, 'apartment' => $apto, 'latitude' => 4.65, 'longitude' => -74.05, 'state' => 1,
        ]);
    }

    // La persona ya tenía casa en otra parte y se muda aquí: esta pasa a ser su principal.
    public function seMuda(User $vecino, string $torre, string $apto): UserAddress
    {
        $direccion = $this->direccion($vecino, $torre, $apto);

        return app(DireccionPrincipal::class)->poner((int) $vecino->getKey(), (int) $direccion->getKey()) ?? $direccion;
    }

    // El celador con el turno abierto: sin turno la portería no lo deja anotar.
    public function enTurno(): void
    {
        Sanctum::actingAs($this->celador);
        test()->postJson('/v1/conjunto/turno/iniciar')->assertCreated();
    }

    /** @return list<array{unidad: int, torre: string, apto: string}> */
    public static function residencias(User $vecino, bool $abiertas = true): array
    {
        return DB::table('complex_unit_memberships as m')
            ->join('complex_units as u', 'u.id', '=', 'm.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->where('m.user_id', $vecino->getKey())
            ->when($abiertas, fn ($q) => $q->whereNull('m.ended_at'), fn ($q) => $q->whereNotNull('m.ended_at'))
            ->orderBy('m.id')
            ->get(['u.id as unidad', 't.code as torre', 'u.unit_code as apto'])
            ->map(fn ($f) => ['unidad' => (int) $f->unidad, 'torre' => $f->torre, 'apto' => $f->apto])
            ->all();
    }
}

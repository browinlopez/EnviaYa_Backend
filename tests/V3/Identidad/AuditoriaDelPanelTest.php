<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Una fila con claves sensibles, escrita con el rol de la app como lo hace el paquete de auditoría.
function auditoriaConSecretos(User $autor): void
{
    DB::table('audit.audits')->insert([
        'user_type' => User::class,
        'user_id' => $autor->getKey(),
        'event' => 'updated',
        'auditable_type' => User::class,
        'auditable_id' => $autor->getKey(),
        'old_values' => json_encode(['name' => 'Antes', 'password' => 'hash-viejo', 'delivery_pin' => '1234']),
        'new_values' => json_encode(['name' => 'Después', 'remember_token' => 'tok',
            'two_factor_secret' => 'sec', 'perfil' => ['pin_hash' => 'h', 'phone' => '300']]),
        'ip_address' => '10.0.0.1',
    ]);
}

it('el administrador lista la auditoría desde la vista, sin valores sensibles', function () {
    $admin = Personas::con(4);
    auditoriaConSecretos($admin);
    Sanctum::actingAs($admin);

    $r = $this->getJson('/v1/admin/audits?page=1&event=updated&days=1&search=Persona')->assertOk()
        ->assertJsonMissingPath('unavailable');

    $fila = collect($r->json('data'))->firstWhere('auditable_id', $admin->getKey());
    $valores = $fila['old_values'].' '.$fila['new_values'];
    expect($fila)->toHaveKeys(['id', 'event', 'auditable_type', 'url', 'ip_address', 'created_at',
        'user_name', 'user_email'])
        ->and($fila['user_email'])->toBe($admin->email)
        ->and($valores)->toContain('Antes', 'Después', '300')
        ->and($valores)->not->toContain('password', 'hash-viejo', 'token', 'secret', 'pin', '1234')
        ->and($r->json('summary.actualizados'))->toBeGreaterThanOrEqual(1)
        ->and($r->json('summary.personas'))->toBeGreaterThanOrEqual(1);
});

it('quien no es administrador no lee la auditoría', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/admin/audits?page=1')->assertForbidden();
});

it('el rol de la app sigue sin leer la tabla de auditoría', function () {
    $puede = DB::selectOne("SELECT has_table_privilege('audit.audits', 'SELECT') AS tabla,
        has_column_privilege('audit.audits', 'old_values', 'SELECT') AS valores,
        has_table_privilege('audit.audits_panel', 'SELECT') AS vista");

    expect($puede->tabla)->toBeFalse()->and($puede->valores)->toBeFalse()->and($puede->vista)->toBeTrue();
});

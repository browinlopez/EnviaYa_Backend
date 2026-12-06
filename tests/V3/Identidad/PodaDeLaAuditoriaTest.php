<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// ADR-009 hecho 12: dos años de auditoría; el runtime solo poda por la función de la base.
function auditoriaDeHace(int $meses, string $tipo): void
{
    DB::table('audit.audits')->insert([
        'event' => 'updated',
        'auditable_type' => $tipo,
        'auditable_id' => 1,
        'created_at' => now()->subMonths($meses),
        'updated_at' => now()->subMonths($meses),
    ]);
}

it('la poda borra la auditoría de más de dos años y deja la reciente', function () {
    auditoriaDeHace(25, 'Poda\Vieja');
    auditoriaDeHace(23, 'Poda\Reciente');

    $this->artisan('auditoria:podar --tanda=100')
        ->expectsOutputToContain('de más de dos años')
        ->assertSuccessful();

    $quedan = DB::table('audit.audits_panel')->where('auditable_type', 'like', 'Poda%')->pluck('auditable_type');
    expect($quedan->all())->toBe(['Poda\Reciente']);
});

it('en seco no borra nada', function () {
    auditoriaDeHace(25, 'Poda\Vieja');

    $this->artisan('auditoria:podar --seco')->assertSuccessful();

    expect(DB::table('audit.audits_panel')->where('auditable_type', 'Poda\Vieja')->count())->toBe(1);
});

it('el rol de la app sigue sin poder borrar auditoría por su cuenta', function () {
    auditoriaDeHace(25, 'Poda\Vieja');

    expect(fn () => DB::table('audit.audits')->where('auditable_type', 'Poda\Vieja')->delete())
        ->toThrow(QueryException::class);
});

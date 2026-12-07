<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function borrarComoLaApp(string $tabla): ?string
{
    $db = DB::connection('pgsql_v3');
    $db->beginTransaction();
    try {
        $db->table($tabla)->whereRaw('false')->delete();

        return null;
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } finally {
        $db->rollBack();
    }
}

it('el rol de la app no borra dinero, papeles ni historial', function (string $tabla) {
    expect(borrarComoLaApp($tabla))->toBe('42501');
})->with(['payments', 'payment_refunds', 'sales', 'sale_items', 'invoices', 'settlements', 'payouts', 'cash_deposits',
    'cash_movements', 'cash_register_closures', 'store_credit_movements', 'delivery_events', 'support_requests',
    'users', 'businesses', 'sale_discounts', 'promotions', 'ledger_entries']);

it('el rol de la app sí borra donde el código borra', function (string $tabla) {
    expect(borrarComoLaApp($tabla))->toBeNull();
})->with(['notifications', 'courier_location_history', 'business_user_favorites', 'personal_access_tokens',
    'idempotency_keys', 'settlement_items', 'business_expenses', 'media_files']);

// Cada módulo que borra declara CON_BORRADO en su migración; aquí se suman todas.
it('las migraciones declaran exactamente lo que el rol puede borrar', function () {
    $declarado = collect(glob(base_path('database/migrations_v3/*.php')))
        ->flatMap(function (string $archivo) {
            $migracion = require $archivo;

            return defined($migracion::class.'::CON_BORRADO') ? $migracion::CON_BORRADO : [];
        });

    $puede = collect(DB::select("SELECT table_name FROM information_schema.role_table_grants
        WHERE table_schema = 'app' AND privilege_type = 'DELETE' AND grantee = current_user"))->pluck('table_name');

    expect($puede->unique()->sort()->values()->all())->toBe($declarado->unique()->sort()->values()->all());
});

// Y que el horario sea de las que se pueden borrar, que es de lo que depende guardarlo.
it('el horario del negocio se puede reescribir', function (string $tabla) {
    expect(borrarComoLaApp($tabla))->toBeNull();
})->with(['business_hour_intervals', 'business_hour_exceptions']);

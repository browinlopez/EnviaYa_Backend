<?php

declare(strict_types=1);

use App\Http\Resources\Domiciliario\DomiciliarioDeLaFlotaResource;
use App\Http\Resources\Domiciliario\DomiciliarioEnElTableroResource;
use App\Http\Resources\Domiciliario\DomiciliarioEnLaPorteriaResource;
use App\Http\Resources\Resena\DomiciliarioDeLaResenaResource;
use App\Models\Domiciliary;
use App\Models\User;
use Illuminate\Support\Collection;

// Seis pantallas publican al mismo domiciliario: se fija qué lleva cada forma.
function unDomiciliarioDeVerdad(): Domiciliary
{
    $u = new User;
    $u->setRawAttributes([
        'user_id' => 11,
        'name' => 'Beto',
        'email' => 'beto@example.com',
        'phone' => '3005550011',
        'qualification' => '5.00',
        'state' => 1,
    ], true);

    $d = new Domiciliary;
    $d->setRawAttributes([
        'domiciliary_id' => 5,
        'user_id' => 11,
        'available' => 1,
        'document' => '1020304050',
        'qualification' => '4.60',
        'state' => 1,
    ], true);
    $d->setRelation('user', $u);

    return $d;
}

/** @return array<string, array<int, string>> */
function lasCarasDelDomiciliario(): array
{
    $d = unDomiciliarioDeVerdad();

    return [
        'flota' => array_keys((new DomiciliarioDeLaFlotaResource(
            $d,
            enCurso: 1,
            maxSimultaneos: 3,
            puedeTomar: true,
            papelesFaltantes: [],
            efectivo: 50000.0,
            tope: 200000.0,
        ))->resolve()),

        'tablero' => array_keys((new DomiciliarioEnElTableroResource(
            $d,
            id: 5,
            suyos: new Collection,
            efectivo: 50000.0,
            tope: 200000.0,
            posicion: null,
        ))->resolve()),

        'porteria' => array_keys((new DomiciliarioEnLaPorteriaResource(
            $d,
            historial: ['entradas' => 40],
        ))->resolve()),

        'resena' => array_keys((new DomiciliarioDeLaResenaResource($d))->resolve()),
    ];
}

it('el documento del domiciliario sale SOLO en la porteria', function () {
    $caras = lasCarasDelDomiciliario();

    expect($caras['porteria'])->toContain('document');

    foreach (['flota', 'tablero', 'resena'] as $cual) {
        expect($caras[$cual])->not->toContain('document');
    }
});

it('CONTROL: las cuatro caras traen de verdad lo suyo', function () {
    // Control: con cuatro listas vacías, «no sale el documento» también sería verdad.
    foreach (lasCarasDelDomiciliario() as $cual => $claves) {
        // toContain toma valores, no un mensaje: el nombre de la forma va por withMessage.
        expect($claves)->toContain('domiciliary_id');
        expect(count($claves))->toBeGreaterThan(4);
    }
});

it('la flota y el tablero dicen las mismas cifras con nombres distintos', function () {
    $caras = lasCarasDelDomiciliario();

    $equivalencias = [
        'available' => 'disponible',
        'cash_on_hand' => 'efectivo',
        'cash_limit' => 'tope_efectivo',
        'cash_room' => 'le_cabe',
    ];

    foreach ($equivalencias as $enIngles => $enCastellano) {
        expect($caras['flota'])->toContain($enIngles);
        expect($caras['tablero'])->toContain($enCastellano);

        // Cruzarlos «para que cuadren» engordaría la respuesta con un duplicado.
        expect($caras['flota'])->not->toContain($enCastellano);
        expect($caras['tablero'])->not->toContain($enIngles);
    }
});

it('entre las cuatro caras medibles no hay una sola clave comun mas alla del id', function () {
    $caras = lasCarasDelDomiciliario();
    $comunes = array_values(array_intersect(...array_values($caras)));

    // Ninguna clave común a las seis: por eso no se unen en una sola forma.
    expect($comunes)->toBe(['domiciliary_id']);
});

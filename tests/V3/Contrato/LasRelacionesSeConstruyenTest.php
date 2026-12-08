<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;

// Una relación con una clase inexistente solo revienta al llamarla: aquí se construyen todas.

/** @return array<int, array{0: string, 1: string}> */
function todosLosMetodosDeRelacion(): array
{
    $raiz = base_path('app/Models');
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS)
    );

    $casos = [];

    foreach ($it as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        $fuente = file_get_contents($fichero->getPathname());

        if (! preg_match('/namespace\s+([^;]+);/', $fuente, $ns)
            || ! preg_match('/\bclass\s+(\w+)\s+extends/', $fuente, $cl)) {
            continue;
        }

        $clase = trim($ns[1]).'\\'.$cl[1];

        if (! class_exists($clase) || ! is_subclass_of($clase, Model::class)) {
            continue;
        }

        // Solo las que declaran devolver una relación: se pueden llamar a ciegas sin tocar la base.
        foreach ((new ReflectionClass($clase))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() !== $clase
                || $m->getNumberOfParameters() !== 0) {
                continue;
            }

            $tipo = $m->getReturnType();

            if (! $tipo instanceof ReflectionNamedType
                || ! is_subclass_of($tipo->getName(), Relation::class)) {
                continue;
            }

            $casos[] = [$clase, $m->getName()];
        }
    }

    return $casos;
}

it('todas las relaciones declaradas se construyen sin reventar', function () {
    $casos = todosLosMetodosDeRelacion();

    // Control: si el recorrido dejara de encontrarlas, la lista vacía pasaría en verde.
    expect(count($casos))->toBeGreaterThan(100);

    $rotas = [];

    foreach ($casos as [$clase, $metodo]) {
        try {
            (new $clase)->{$metodo}();
        } catch (Throwable $e) {
            $rotas[] = $clase.'::'.$metodo.'()  ->  '.$e->getMessage();
        }
    }

    expect($rotas)->toBe([]);
});

it('CONTROL: la prueba ve de verdad una relacion que apunta a la nada', function () {
    // Control: construir una relación rota tiene que lanzar, o la prueba de arriba está ciega.
    $roto = new class extends Model
    {
        public function alVacio(): HasMany
        {
            /* @phpstan-ignore-next-line argument.type (es el punto de la prueba) */
            return $this->hasMany('App\Models\ClaseQueNoExiste');
        }
    };

    // Error y no Throwable: con una interfaz, toThrow compara el mensaje y no el tipo.
    expect(fn () => $roto->alVacio())->toThrow(Error::class);
});

it('ninguna relacion se queda sin tipo de retorno', function () {
    // Una relación sin tipo no la vería la prueba de arriba ni Larastan: aquí se exige el tipo.
    $raiz = base_path('app/Models');
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS)
    );

    $tipos = 'belongsToMany|belongsTo|hasManyThrough|hasOneThrough|hasMany|hasOne'
        .'|morphMany|morphOne|morphToMany|morphTo';
    $barra = chr(92);
    $rx = '~public function (\w+)\(\)(\s*:\s*[\w'.$barra.$barra.'|]+)?\s*\{'
        .'\s*return \$this->('.$tipos.')\(~';

    $sinTipo = [];
    $conTipo = 0;

    foreach ($it as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        preg_match_all($rx, file_get_contents($fichero->getPathname()), $m, PREG_SET_ORDER);

        foreach ($m as $x) {
            if (trim($x[2]) === '') {
                $sinTipo[] = basename($fichero->getPathname()).'::'.$x[1].'()  '.$x[3];
            } else {
                $conTipo++;
            }
        }
    }

    // Control: si el patrón no viera tipos, la lista «sin tipo» saldría vacía estando ciega.
    expect($conTipo)->toBeGreaterThan(100);

    expect($sinTipo)->toBe([]);
});

it('ninguna relacion se queda sin genericos', function () {
    // Sin genéricos PHPStan no sabe a qué apunta la relación y el segundo salto queda sin revisar.
    $raiz = base_path('app/Models');
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS)
    );

    $tipos = 'BelongsToMany|BelongsTo|HasManyThrough|HasOneThrough|HasMany|HasOne'
        .'|MorphToMany|MorphMany|MorphOne|MorphTo';

    /* El docbloque de encima, si lo hay, y la firma. */
    $rx = '~(/\*\*(?:[^*]|\*(?!/))*\*/\s*)?public function (\w+)\(\)\s*:\s*('.$tipos.')\b~';

    $sinGenericos = [];
    $conGenericos = 0;

    foreach ($it as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        preg_match_all($rx, file_get_contents($fichero->getPathname()), $m, PREG_SET_ORDER);

        foreach ($m as $x) {
            if (preg_match('~@return\s+\\\\?(?:'.$tipos.')\s*<~', $x[1] ?? '')) {
                $conGenericos++;
            } else {
                $sinGenericos[] = basename($fichero->getPathname()).'::'.$x[2].'()';
            }
        }
    }

    // Control: si el patrón no viera genéricos, la lista saldría llena: falla por el lado ruidoso.
    expect($conGenericos)->toBeGreaterThan(100);

    expect($sinGenericos)->toBe([]);
});

it('ningun generico esta escrito DENTRO del tipo de retorno', function () {
    // El genérico en la firma es error de sintaxis: solo vale en el docbloque.
    $raiz = base_path('app/Models');
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS)
    );

    /* Un `<` justo detrás del tipo de retorno de un método. */
    $rx = '~public function (\w+)\(\)\s*:\s*\\\\?\w+\s*<~';

    $invalidos = [];
    $revisados = 0;

    foreach ($it as $fichero) {
        if ($fichero->getExtension() !== 'php') {
            continue;
        }

        $revisados++;

        if (preg_match_all($rx, file_get_contents($fichero->getPathname()), $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $invalidos[] = basename($fichero->getPathname()).'::'.$x[1].'()';
            }
        }
    }

    // Control: con la carpeta vacía, «ninguno inválido» sería verdad sin significar nada.
    expect($revisados)->toBeGreaterThan(60);

    // Control: el patrón tiene que reconocer la forma mala, o pasaría con cualquier expresión.
    expect(preg_match($rx, 'public function campaign(): BelongsTo<AdCampaign, $this>'))->toBe(1);
    expect(preg_match($rx, 'public function campaign(): BelongsTo'))->toBe(0);

    expect($invalidos)->toBe([]);
});

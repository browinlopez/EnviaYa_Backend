<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Imports\LectorDeArchivoDeCatalogo;
use App\Jobs\AvisarAlConjunto;
use App\Jobs\ProcesarCoeficientes;
use App\Models\Conjunto\ComplexCoefficientUpload;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

// Cuánto pesa cada apartamento en la asamblea, en porcentaje. Lo dice el reglamento.
final class CoeficientesDelConjunto
{
    public const COLUMNAS = ['torre', 'apartamento', 'coeficiente'];

    private const CARPETA = 'coeficientes';

    private const TOPE_FILAS = 5000;

    private const ERRORES_A_LA_VISTA = 50;

    // El redondeo del reglamento nunca da 100 exacto.
    private const HOLGURA = 0.1;

    public function __construct(
        private readonly LectorDeArchivoDeCatalogo $lector,
        private readonly CarteraDelConjunto $cartera,
        private readonly UnidadDelConjunto $unidades,
    ) {}

    /** @return array{apartamentos: int, suma: float, completo: bool, faltan: int} */
    public function resumen(int $complexId): array
    {
        $t = DB::table('complex_unit_coefficients')->where('complex_id', $complexId)->selectRaw('count(*) as n, coalesce(sum(coefficient), 0) as suma')->first();
        $suma = round((float) $t->suma, 4);
        // Donde ya vive alguien confirmado y aún no hay coeficiente: ese apartamento no podría votar.
        $faltan = DB::table('v_complex_active_residents as v')->where('v.complex_id', $complexId)->where('v.confirmation_status', 'confirmed')
            ->whereNotExists(fn ($q) => $q->from('complex_unit_coefficients as k')->whereColumn('k.complex_unit_id', 'v.complex_unit_id'))
            ->distinct()->count('v.complex_unit_id');

        return ['apartamentos' => (int) $t->n, 'suma' => $suma, 'completo' => abs($suma - 100) <= self::HOLGURA, 'faltan' => $faltan];
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    public function lista(int $complexId, array $f): array
    {
        [$pagina, $porPagina] = [(int) ($f['pagina'] ?? 1), (int) ($f['por_pagina'] ?? 50)];
        $q = DB::table('complex_unit_coefficients as k')->join('complex_units as u', 'u.id', '=', 'k.complex_unit_id')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->where('k.complex_id', $complexId)
            ->when($f['torre'] ?? null, fn ($w, $x) => $w->where('t.code', UnidadDelConjunto::codigoDeTorre((string) $x)))
            ->when($f['apartamento'] ?? null, fn ($w, $x) => $w->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento((string) $x)));
        $total = (clone $q)->count();

        return [
            'data' => $q->orderByRaw('length(t.code), t.code, length(u.unit_code), u.unit_code')->forPage($pagina, $porPagina)->get(['u.id', 't.code', 'u.unit_code', 'k.coefficient'])
                ->map(fn ($x) => ['unit_id' => (int) $x->id, 'tower' => $x->code, 'apartment' => $x->unit_code, 'coefficient' => (float) $x->coefficient])->all(),
            'resumen' => $this->resumen($complexId),
            'carga' => self::ficha(ComplexCoefficientUpload::where('complex_id', $complexId)->orderByDesc('id')->first()),
            'meta' => ['page' => $pagina, 'per_page' => $porPagina, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $porPagina))],
        ];
    }

    /** @param  array{tower: string, apartment: string, coefficient: float|string}  $datos */
    public function poner(int $complexId, int $quien, array $datos): void
    {
        $this->cartera->queQuepa($complexId, $datos['tower'], $datos['apartment']);
        DB::transaction(fn () => $this->escribir($complexId, $quien, [['torre' => $datos['tower'], 'apartamento' => $datos['apartment'], 'coeficiente' => (float) $datos['coefficient']]]));
    }

    public function recibir(int $complexId, int $quien, UploadedFile $archivo): ComplexCoefficientUpload
    {
        // La librería reconoce el formato por la extensión.
        $ruta = $archivo->storeAs(self::CARPETA, Str::uuid().'.'.strtolower($archivo->getClientOriginalExtension()), 'local');
        $carga = ComplexCoefficientUpload::create([
            'complex_id' => $complexId, 'path' => $ruta, 'errors' => [], 'status' => ComplexCoefficientUpload::PROCESANDO,
            'file_name' => Str::limit($archivo->getClientOriginalName(), 180, ''), 'created_by' => $quien,
        ]);
        ProcesarCoeficientes::dispatch($carga->id);

        return $carga;
    }

    public function carga(int $complexId, int $id): ?ComplexCoefficientUpload
    {
        return ComplexCoefficientUpload::where('complex_id', $complexId)->whereKey($id)->first();
    }

    public function procesar(ComplexCoefficientUpload $carga): void
    {
        try {
            $r = $this->revisar($carga->complex_id, Storage::disk('local')->path((string) $carga->path));
        } catch (Throwable $e) {
            report($e);
            $this->fallo($carga, 'No pudimos leer el archivo. Guárdalo como Excel (.xlsx) y prueba otra vez.');

            return;
        }
        if ($r['filas'] === []) {
            $this->fallo($carga, $r['problema'] ?? 'Ninguna fila sirvió. Los coeficientes siguen como estaban.', $r['errores']);

            return;
        }
        DB::transaction(function () use ($carga, $r) {
            $this->escribir($carga->complex_id, $carga->created_by, $r['filas']);
            $this->terminar($carga, ComplexCoefficientUpload::LISTA, null, $r['errores'], count($r['filas']));
        });
        $malas = count($r['errores']);
        $suma = $this->resumen($carga->complex_id);
        $this->avisar($carga, 'Coeficientes cargados: '.count($r['filas']).'.'.($malas > 0 ? " Por corregir: {$malas}." : '')
            .($suma['completo'] ? '' : ' Suman '.number_format($suma['suma'], 2, ',', '.').' % y deberían sumar 100 %.'));
    }

    /** @param  list<array<string, mixed>>  $errores */
    public function fallo(ComplexCoefficientUpload $carga, string $porQue, array $errores = []): void
    {
        $this->terminar($carga, ComplexCoefficientUpload::FALLIDA, $porQue, $errores);
        $this->avisar($carga, $porQue);
    }

    /** @return array<string, mixed>|null */
    public static function ficha(?ComplexCoefficientUpload $c): ?array
    {
        if ($c === null) {
            return null;
        }
        // Sin noticias en 15 minutos: el trabajador se cayó y no alcanzó a decirlo.
        $seCayo = $c->status === ComplexCoefficientUpload::PROCESANDO && $c->created_at->lt(now()->subMinutes(15));

        return [
            'id' => $c->id, 'archivo' => $c->file_name, 'estado' => $seCayo ? ComplexCoefficientUpload::FALLIDA : $c->status,
            'mensaje' => $seCayo ? 'La carga se interrumpió. Sube el archivo otra vez.' : $c->message,
            'cargadas' => $c->rows_ok, 'por_corregir' => $c->rows_bad, 'errores' => array_slice($c->errors, 0, self::ERRORES_A_LA_VISTA),
            'subida' => $c->created_at->toIso8601String(),
        ];
    }

    /** «1,25», «1.25 %» o 1.25. Null si no es una cifra. */
    public static function numero(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $t = (string) preg_replace('/[\s%\x{00A0}]/u', '', (string) $v);

        return preg_match('/^\d{1,3}([.,]\d{1,10})?$/', $t) === 1 ? (float) str_replace(',', '.', $t) : null;
    }

    /** @return array{filas: list<array{torre: string, apartamento: string, coeficiente: float}>, errores: list<array<string, mixed>>, problema: string|null} */
    private function revisar(int $complexId, string $ruta): array
    {
        $crudas = array_values($this->lector->leer($ruta));
        $faltan = $crudas === [] ? [] : array_diff(self::COLUMNAS, array_keys($crudas[0]));
        $problema = match (true) {
            $crudas === [] => 'El archivo no tiene filas.',
            $faltan !== [] => 'Falta la columna '.implode(', ', $faltan).'. Usa la plantilla.',
            count($crudas) > self::TOPE_FILAS => 'El archivo pasa de 5.000 filas.',
            default => null,
        };
        if ($problema !== null) {
            return ['filas' => [], 'errores' => [], 'problema' => $problema];
        }
        $filas = $errores = $vistas = [];
        foreach ($crudas as $i => $cruda) {
            $cruda = array_map(self::texto(...), array_intersect_key($cruda, array_flip(self::COLUMNAS)));
            if (implode('', $cruda) === '') {
                continue;
            }
            $torre = UnidadDelConjunto::codigoDeTorre($cruda['torre']);
            $apto = UnidadDelConjunto::codigoDeApartamento($cruda['apartamento']);
            $valor = self::numero($cruda['coeficiente']);
            $motivo = match (true) {
                $torre === null || $apto === null => 'Falta la torre o el apartamento.',
                $valor === null => 'El coeficiente no es un número. Escríbelo como 1,25.',
                $valor <= 0 || $valor > 100 => 'El coeficiente va de 0 a 100.',
                isset($vistas["{$torre}|{$apto}"]) => 'Ese apartamento ya está en la fila '.$vistas["{$torre}|{$apto}"].'.',
                default => $this->noCabe($complexId, $torre, $apto),
            };
            if ($motivo !== null) {
                // La fila 1 son los títulos.
                $errores[] = ['fila' => $i + 2, 'motivo' => $motivo] + array_map(fn ($v) => Str::limit($v, 60, ''), $cruda);

                continue;
            }
            $vistas["{$torre}|{$apto}"] = $i + 2;
            $filas[] = ['torre' => (string) $torre, 'apartamento' => (string) $apto, 'coeficiente' => (float) $valor];
        }
        // Una columna con formato de porcentaje llega como 0,0125: todo suma 1 en vez de 100.
        $suma = array_sum(array_column($filas, 'coeficiente'));
        if (count($filas) > 1 && $suma > 0.9 && $suma < 1.1) {
            $filas = array_map(fn ($f) => ['coeficiente' => $f['coeficiente'] * 100] + $f, $filas);
        }

        return ['filas' => $filas, 'errores' => $errores, 'problema' => null];
    }

    private function noCabe(int $complexId, string $torre, string $apto): ?string
    {
        try {
            $this->cartera->queQuepa($complexId, $torre, $apto);
        } catch (DomainException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** @param  list<array{torre: string, apartamento: string, coeficiente: float}>  $filas */
    private function escribir(int $complexId, ?int $quien, array $filas): void
    {
        DB::table('residential_complexes')->where('id', $complexId)->lockForUpdate()->first(['id']);
        $nuevas = [];
        foreach ($filas as $f) {
            $unidad = (int) $this->unidades->buscarOCrear($complexId, $f['torre'], $f['apartamento']);
            $nuevas[$unidad] = ['complex_unit_id' => $unidad, 'complex_id' => $complexId, 'coefficient' => round($f['coeficiente'], 6), 'updated_by' => $quien, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk(array_values($nuevas), 500) as $grupo) {
            DB::table('complex_unit_coefficients')->upsert($grupo, ['complex_unit_id'], ['coefficient', 'updated_by', 'updated_at']);
        }
    }

    /** @param  list<array<string, mixed>>  $errores */
    private function terminar(ComplexCoefficientUpload $carga, string $estado, ?string $mensaje, array $errores, int $buenas = 0): void
    {
        Storage::disk('local')->delete((string) $carga->path);
        $carga->update(['status' => $estado, 'message' => $mensaje, 'errors' => $errores, 'rows_ok' => $buenas, 'rows_bad' => count($errores), 'path' => null, 'finished_at' => now()]);
    }

    private function avisar(ComplexCoefficientUpload $carga, string $mensaje): void
    {
        if ($carga->created_by !== null) {
            AvisarAlConjunto::dispatch([$carga->created_by], 'coeficientes_cargados', $mensaje, ['complex_id' => $carga->complex_id]);
        }
    }

    // Excel guarda «101» como 101.0: así no sale «1010» al quitar el punto.
    private static function texto(mixed $v): string
    {
        return trim(is_float($v) && floor($v) === $v ? (string) (int) $v : (string) $v);
    }
}

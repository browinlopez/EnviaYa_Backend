<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Domiciliary;
use App\Models\Operacion\DomiciliaryDocument;
use Illuminate\Support\Collection;

// Lo que le falta para repartir a quien dio de alta una tienda; a los del equipo no se les exige.
class PapelesDelDomiciliario
{
    public const REQUERIDOS = ['cedula', 'licencia', 'soat'];

    private const ROTULOS = [
        'cedula' => 'la cédula',
        'licencia' => 'la licencia',
        'soat' => 'el SOAT',
    ];

    /** Si la regla le aplica: lo creó una tienda. */
    public function leAplica(Domiciliary $d): bool
    {
        return $d->registrado_por_negocio !== null;
    }

    /** Si hoy se exige tener los papeles para poder recibir pedidos. */
    public function exige(): bool
    {
        return (bool) Ajustes::valor('operacion.exigir_documentos_domiciliario');
    }

    /** Lo que BLOQUEA recibir pedidos: los faltantes, solo si hoy se exigen. */
    public function bloquea(Domiciliary $d): array
    {
        return $this->exige() ? $this->faltantes($d) : [];
    }

    /** Las claves de lo que falta: 'cedula', 'licencia', 'soat'. */
    public function faltantes(Domiciliary $d): array
    {
        return $this->faltantesDeVarios(collect([$d]))[(int) $d->id] ?? [];
    }

    /**
     * Lo mismo para toda una flota, con los papeles de todos en una consulta.
     *
     * @param  iterable<Domiciliary>  $domiciliarios
     * @return array<int, list<string>> id del domiciliario => claves que le faltan
     */
    public function faltantesDeVarios(iterable $domiciliarios): array
    {
        $aplican = collect($domiciliarios)->filter(fn (Domiciliary $d) => $this->leAplica($d));
        $papeles = $aplican->isEmpty() ? collect() : DomiciliaryDocument::whereIn('courier_id', $aplican->map(fn ($d) => (int) $d->id)->all())
            ->where('status', 1)
            ->whereIn('type', DomiciliaryDocument::enV3(self::REQUERIDOS))
            ->get()
            ->groupBy(fn ($doc) => (int) $doc->courier_id);

        return collect($domiciliarios)->mapWithKeys(fn (Domiciliary $d) => [(int) $d->id => $this->leAplica($d)
            ? $this->faltanSegun($papeles->get((int) $d->id, collect())) : []])->all();
    }

    /**
     * @param  Collection<int, DomiciliaryDocument>  $papeles
     * @return list<string>
     */
    private function faltanSegun(Collection $papeles): array
    {
        // El acuerdo no cuenta: ya no se firma en la app (decisión del 2026-12-24).
        $faltan = [];

        $vigentes = $papeles
            ->filter(fn ($doc) => in_array($doc->situacion(), ['vigente', 'por_vencer', 'sin_vencimiento'], true))
            ->pluck('type')
            ->all();

        foreach (self::REQUERIDOS as $tipo) {
            if (! in_array($tipo, $vigentes, true)) {
                $faltan[] = $tipo;
            }
        }

        return $faltan;
    }

    /** «la cédula, la licencia y el SOAT». */
    public function enPalabras(array $faltan): string
    {
        $t = array_map(fn ($k) => self::ROTULOS[$k] ?? $k, $faltan);

        if (count($t) <= 1) {
            return $t[0] ?? '';
        }

        return implode(', ', array_slice($t, 0, -1)).' y '.end($t);
    }
}

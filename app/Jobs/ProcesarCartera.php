<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Conjunto\ComplexBalanceUpload;
use App\Services\Conjuntos\CarteraDelConjunto;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

// En la cola, la administración sigue trabajando mientras se revisan todas las filas.
class ProcesarCartera implements ShouldQueue
{
    use Queueable;

    // Sin reintento: que se vea que falló y la suban otra vez.
    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $cargaId) {}

    public function handle(CarteraDelConjunto $cartera): void
    {
        $carga = ComplexBalanceUpload::find($this->cargaId);
        if ($carga?->status === ComplexBalanceUpload::PROCESANDO) {
            $cartera->procesar($carga);
        }
    }

    public function failed(Throwable $e): void
    {
        $carga = ComplexBalanceUpload::find($this->cargaId);
        if ($carga?->status === ComplexBalanceUpload::PROCESANDO) {
            app(CarteraDelConjunto::class)->fallo($carga, 'No pudimos leer el archivo. Guárdalo como Excel (.xlsx) y prueba otra vez.');
        }
    }
}

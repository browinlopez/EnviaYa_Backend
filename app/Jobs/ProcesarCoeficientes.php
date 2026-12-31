<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Conjunto\ComplexCoefficientUpload;
use App\Services\Conjuntos\CoeficientesDelConjunto;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

// En la cola, la administración sigue trabajando mientras se revisan todas las filas.
class ProcesarCoeficientes implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $cargaId) {}

    public function handle(CoeficientesDelConjunto $coeficientes): void
    {
        $carga = ComplexCoefficientUpload::find($this->cargaId);
        if ($carga?->status === ComplexCoefficientUpload::PROCESANDO) {
            $coeficientes->procesar($carga);
        }
    }

    public function failed(Throwable $e): void
    {
        $carga = ComplexCoefficientUpload::find($this->cargaId);
        if ($carga?->status === ComplexCoefficientUpload::PROCESANDO) {
            app(CoeficientesDelConjunto::class)->fallo($carga, 'No pudimos leer el archivo. Guárdalo como Excel (.xlsx) y prueba otra vez.');
        }
    }
}

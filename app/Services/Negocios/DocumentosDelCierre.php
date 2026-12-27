<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use App\Exports\Cierres\CierresDelDiaExport;
use App\Models\Business;
use App\Support\PdfDeMarca;
use Carbon\CarbonInterface;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

// Las descargas de los cierres: las mismas para el dueño en Aliados y para el panel.
class DocumentosDelCierre
{
    public function __construct(private readonly CierresDeLaTienda $cierres) {}

    public function excel(int $negocioId, CarbonInterface $desde, CarbonInterface $hasta): BinaryFileResponse
    {
        $tienda = (string) Business::query()->whereKey($negocioId)->value('name');

        return Excel::download(
            new CierresDelDiaExport($tienda, $this->cierres->historial($negocioId, $desde, $hasta), $desde, $hasta),
            'cierres-'.$desde->toDateString().'-a-'.$hasta->toDateString().'.xlsx',
        );
    }

    public function pdf(int $negocioId, int $id): ?Response
    {
        $detalle = $this->cierres->detalle($negocioId, $id);
        if ($detalle === null) {
            return null;
        }

        $tienda = (string) Business::query()->whereKey($negocioId)->value('name');
        $archivo = PdfDeMarca::generar(fn () => view('documentos.cierre-del-dia', ['tienda' => $tienda] + $detalle)->render());

        return response($archivo, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="cierre-'.$detalle['cierre']['fecha'].'.pdf"',
        ]);
    }
}

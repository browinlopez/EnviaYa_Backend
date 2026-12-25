<?php

declare(strict_types=1);

namespace App\Services\Inversionista;

use App\Support\PdfDeMarca;
use Carbon\Carbon;

/**
 * EL INFORME DEL INVERSIONISTA: LOS SEIS MÓDULOS EN UN ARCHIVO.
 *
 * No vuelve a consultar nada por su cuenta: le pide a cada módulo sus datos
 * con la MISMA ventana y los MISMOS filtros, de modo que el Excel y el PDF
 * dicen exactamente lo que dicen las pantallas. Con consultas aparte basta un
 * `where` distinto para que el archivo traiga otra cifra parecida, y eso no se
 * nota hasta que alguien compara los dos en una junta.
 */
class InformeDelInversionista
{
    public function __construct(
        private ResumenDelInversionista $resumen,
        private NegociosDelInversionista $negocios,
        private ExpansionDelInversionista $expansion,
        private UsuariosDelInversionista $usuarios,
        private OperacionDelInversionista $operacion,
        private IngresosDelInversionista $ingresos,
    ) {}

    public function datos(array $pedido): array
    {
        [$v, $f] = $this->resumen->contexto($pedido);
        $opciones = $this->resumen->opciones();

        $ciudad = collect($opciones['ciudades'])->firstWhere('id', $f['municipality_id']);
        $tipo = collect($opciones['tipos'])->firstWhere('id', $f['tipo']);

        return [
            'periodo' => $this->resumen->periodo($v),
            'filtros' => $f,
            'alcance' => [
                'ciudad' => $ciudad['nombre'] ?? null,
                'tipo' => $tipo['nombre'] ?? null,
            ],
            'generado' => Carbon::now()->toIso8601String(),
            /*
             * La plata total, solo con el interruptor encendido
             * (`config/inversionista.php`): sin él, ni ventas, ni ingreso,
             * ni la hoja de Ingresos. Los promedios van siempre.
             */
            'ver_ingresos' => BaseDelInversionista::verIngresos(),
            ...BaseDelInversionista::segunElInterruptor([
                'resumen' => $this->resumen->datos($v, $f),
                'negocios' => $this->negocios->datos($v, $f),
                'expansion' => $this->expansion->datos($v, $f),
                'usuarios' => $this->usuarios->datos($v, $f),
                'operacion' => $this->operacion->datos($v, $f),
            ]),
            ...(BaseDelInversionista::verIngresos() ? ['ingresos' => $this->ingresos->datos($v, $f)] : []),
        ];
    }

    /** «informe-vecipaya-2026-11-01-a-2026-11-30». */
    public function nombre(array $datos, string $extension): string
    {
        return 'informe-vecipaya-'.$datos['periodo']['desde'].'-a-'.$datos['periodo']['hasta'].'.'.$extension;
    }

    /** El mismo informe en PDF, en carta y sin nada externo. */
    public function pdf(array $datos): string
    {
        $dia = Carbon::parse($datos['generado'])->locale('es')->isoFormat('D [de] MMMM [de] YYYY');

        return PdfDeMarca::generar(
            fn (array $paginas) => view('documentos.informe-inversionista', ['d' => $datos, 'paginas' => $paginas])->render(),
            pie: "VeciPa'Ya · Informe para inversionistas · {$dia}",
            conPortada: true,
        );
    }
}

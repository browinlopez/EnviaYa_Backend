<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Payment\BoldTerminal;

// En el Mostrador el efectivo sale siempre; QR y datáfono, según los enciende el Administrador.
final class FormasDePagoDelMostrador
{
    public const METODOS = ['efectivo' => 1, 'qr' => PagoEnLinea::QR, 'datafono' => PagoEnLinea::DATAFONO];

    public const APAGADA = 'Ese medio de pago no está activo. Cobra de otra forma.';

    private const LABELS = ['efectivo' => 'Efectivo', 'qr' => 'QR', 'datafono' => 'Datáfono'];

    public function __construct(private readonly CobroDeMostradorConDatafono $datafono) {}

    // El efectivo es la plata de la caja de la tienda: no pasa por la plataforma y no se apaga.
    public static function encendida(string $forma, ?int $userId): bool
    {
        return $forma === 'efectivo' || (isset(self::METODOS[$forma]) && MediosDePago::disponible(self::METODOS[$forma], $userId));
    }

    /** @return list<array<string, mixed>> */
    public function para(int $negocio, ?int $userId): array
    {
        $formas = [];

        foreach (self::METODOS as $forma => $metodo) {
            if (! self::encendida($forma, $userId)) {
                continue;
            }

            $fila = ['forma' => $forma, 'label' => self::LABELS[$forma], 'metodo' => $metodo];

            if ($forma === 'datafono') {
                $datafonos = $this->datafono->datafonos($negocio);

                // Sin un datáfono guardado no hay a dónde mandar el cobro.
                if ($datafonos->isEmpty()) {
                    continue;
                }

                $fila['datafonos'] = $datafonos->map(fn (BoldTerminal $d) => ['id' => (int) $d->id, 'name' => $d->nombre()])->values()->all();
            }

            $formas[] = $fila;
        }

        return $formas;
    }
}

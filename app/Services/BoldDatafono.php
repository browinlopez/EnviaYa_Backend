<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FalloDeLaPasarela;

// API Integrations de Bold: otro host y otra llave, con los mismos topes de tiempo que BoldService.
class BoldDatafono extends BoldService
{
    public function __construct()
    {
        $this->apiUrl = rtrim((string) config('services.bold.integrations_url'), '/');
        $this->apiKey = (string) config('services.bold.datafono_key');
    }

    public function configurado(): bool
    {
        return $this->apiKey !== '';
    }

    /** @return list<array{model: string, serial: string, name: string, status: string}> */
    public function terminales(): array
    {
        $respuesta = $this->peticion()->get("{$this->apiUrl}/payments/binded-terminals");

        if ($respuesta->failed()) {
            throw FalloDeLaPasarela::desde($respuesta);
        }

        $lista = $respuesta->json('payload.available_terminals');

        return array_values(array_map(fn (array $t) => [
            'model' => (string) ($t['terminal_model'] ?? ''),
            'serial' => (string) ($t['terminal_serial'] ?? ''),
            'name' => (string) ($t['name'] ?? ''),
            'status' => (string) ($t['status'] ?? ''),
        ], array_filter(is_array($lista) ? $lista : [], 'is_array')));
    }

    // Manda el cobro al datáfono; `payment_method` vacío: el cliente escoge tarjeta, QR o Nequi.
    public function cobrar(string $modelo, string $serial, string $referencia, int $monto, string $descripcion): string
    {
        $respuesta = $this->peticion()->post("{$this->apiUrl}/payments/app-checkout", [
            'amount' => ['currency' => 'COP', 'total_amount' => $monto, 'tip_amount' => 0, 'taxes' => []],
            'payment_method' => '',
            'terminal_model' => $modelo,
            'terminal_serial' => $serial,
            'reference' => $referencia,
            'user_email' => (string) config('services.bold.datafono_email'),
            'description' => mb_substr($descripcion, 0, 100),
        ]);

        if ($respuesta->failed()) {
            throw FalloDeLaPasarela::desde($respuesta);
        }

        return (string) $respuesta->json('payload.integration_id');
    }

    // Respaldo del aviso: Bold pide no usarla de más, así que la llama solo quien ya esperó un rato.
    /** @return list<array<string, mixed>> */
    public function consultar(string $referencia): array
    {
        $respuesta = $this->peticion()->get(
            "{$this->apiUrl}/payments/webhook/notifications/".rawurlencode($referencia),
            ['is_external_reference' => 'true'],
        );

        if ($respuesta->failed()) {
            throw FalloDeLaPasarela::desde($respuesta);
        }

        $avisos = $respuesta->json('notifications');

        return array_values(array_filter(is_array($avisos) ? $avisos : [], 'is_array'));
    }
}

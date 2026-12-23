<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Marketing\PushCampaign;
use App\Services\Push\Notificador;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EnviarLotePush implements ShouldQueue
{
    use Queueable;

    // El worker la atiende después de `default`: un pedido nunca espera a una campaña.
    public const COLA = 'campanas';

    public const INTENTOS_POR_TELEFONO = 3;

    /** @var list<int> */
    private const ESPERAS = [30, 120];

    public int $tries = 3;

    // Por debajo del `retry_after` de 90 s: si no, otro worker lo tomaría a medias.
    public int $timeout = 75;

    /** @var list<int> */
    public array $backoff = [30, 120];

    // Fuera del constructor: un lote encolado antes de este cambio no la trae y se rompería.
    public int $intento = 1;

    /**
     * @param  list<string>  $tokens
     */
    public function __construct(
        public int $campanaId,
        public array $tokens,
    ) {
        $this->onQueue(self::COLA);
    }

    public function handle(Notificador $notificador): void
    {
        $campana = PushCampaign::find($this->campanaId);

        if (! $campana) {
            return;
        }

        $ultimo = $this->intento >= self::INTENTOS_POR_TELEFONO;
        $quedan = $notificador->enviarLote($campana, $this->tokens, $ultimo);

        if ($quedan['pendientes'] !== []) {
            $this->otro($quedan['pendientes'], $this->intento, 0);
        }

        if ($quedan['reintentar'] !== []) {
            $this->otro($quedan['reintentar'], $this->intento + 1, self::ESPERAS[$this->intento - 1] ?? 120);
        }
    }

    /** @param  list<string>  $tokens */
    private function otro(array $tokens, int $intento, int $espera): void
    {
        $lote = new self($this->campanaId, $tokens);
        $lote->intento = $intento;

        dispatch($lote->delay($espera));
    }
}

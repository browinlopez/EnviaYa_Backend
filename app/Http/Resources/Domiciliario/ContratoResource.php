<?php

declare(strict_types=1);

namespace App\Http\Resources\Domiciliario;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// El acuerdo del domiciliario; `object` y no el modelo: llega la fila de `couriers` con el nombre.
class ContratoResource extends JsonResource
{
    public function __construct(
        object $domiciliario,
        private readonly ?string $url,
        /** @var list<array{tipo:string,texto:string}> El acuerdo rendido en secciones, tal como lo devuelve `ContratoService::comoTexto()`. */
        private readonly array $texto,
    ) {
        parent::__construct($domiciliario);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $d = $this->resource;

        return [
            'firmado' => $d->contract_signed_at !== null,
            'firmado_el' => $d->contract_signed_at,
            'ciudad' => $d->contract_city,
            'documento' => $d->document,
            'nombre' => $d->name,
            'falta_documento' => empty($d->document),
            'url' => $this->url,
            'texto' => $this->texto,
        ];
    }
}

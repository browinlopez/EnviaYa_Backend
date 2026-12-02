<?php

declare(strict_types=1);

namespace App\Models\Product;

use App\Models\Concerns\NombresDeAntes;
use Illuminate\Database\Eloquent\Model;

// Una carga de catálogo por Excel y cómo le fue; ya es un registro, por eso no se audita.
/**
 * @property int $id
 * @property int $business_id
 * @property string $status
 * @property array<string, mixed>|null $summary
 * @property-read int $catalog_upload_id
 * @property int $busines_id
 * @property string $archivo
 * @property string|null $nombre_original
 * @property string $estado
 * @property int $filas
 * @property int $creados
 * @property int $actualizados
 * @property int $rechazados
 * @property array<string, mixed>|null $resumen
 */
class CatalogUpload extends Model
{
    use NombresDeAntes;

    protected $table = 'catalog_uploads';

    /** @var array<string, array{0: string, 1: ?string}> */
    protected array $nombresDeAntes = [
        'catalog_upload_id' => ['id', 'int'],
        'busines_id' => ['business_id', 'int'],
        'archivo' => ['file_path', null],
        'nombre_original' => ['original_filename', null],
        'filas' => ['row_count', 'int'],
        'creados' => ['created_count', 'int'],
        'actualizados' => ['updated_count', 'int'],
        'rechazados' => ['rejected_count', 'int'],
    ];

    // La V3 guarda el estado en inglés; la app sigue leyendo el de antes.
    public const ESTADOS = [
        'pendiente' => 'pending',
        'procesando' => 'processing',
        'terminada' => 'completed',
        'fallida' => 'failed',
    ];

    protected $fillable = [
        'busines_id',
        'user_id',
        'archivo',
        'nombre_original',
        'category_id',
        'estado',
        'filas',
        'creados',
        'actualizados',
        'rechazados',
        'resumen',
    ];

    protected $casts = ['summary' => 'array'];

    public function getEstadoAttribute(): string
    {
        $estado = array_search($this->attributes['status'] ?? 'pending', self::ESTADOS, true);

        return $estado === false ? (string) $this->attributes['status'] : $estado;
    }

    public function setEstadoAttribute(string $estado): void
    {
        $this->attributes['status'] = self::ESTADOS[$estado] ?? $estado;
    }

    /** @return array<string, mixed>|null */
    public function getResumenAttribute(): ?array
    {
        return $this->summary;
    }

    /** @param array<string, mixed>|null $resumen */
    public function setResumenAttribute(?array $resumen): void
    {
        $this->summary = $resumen;
    }
}

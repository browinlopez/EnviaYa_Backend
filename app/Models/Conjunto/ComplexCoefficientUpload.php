<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

// Qué pasó con cada Excel de coeficientes. `path` solo vive mientras se procesa.
/**
 * @property int $id
 * @property int $complex_id
 * @property string $file_name
 * @property string|null $path
 * @property string $status
 * @property int $rows_ok
 * @property int $rows_bad
 * @property list<array<string, mixed>> $errors
 * @property string|null $message
 * @property int|null $created_by
 * @property Carbon $created_at
 */
class ComplexCoefficientUpload extends Model
{
    public const PROCESANDO = 'procesando';

    public const LISTA = 'lista';

    public const FALLIDA = 'fallida';

    protected $table = 'complex_coefficient_uploads';

    protected $fillable = ['complex_id', 'file_name', 'path', 'status', 'rows_ok', 'rows_bad', 'errors', 'message', 'created_by', 'finished_at'];

    protected $casts = ['errors' => 'array', 'finished_at' => 'datetime'];
}

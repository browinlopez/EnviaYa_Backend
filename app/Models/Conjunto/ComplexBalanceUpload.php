<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

// Qué pasó con cada Excel. `path` solo vive mientras se procesa.
/**
 * @property int $id
 * @property int $complex_id
 * @property int|null $sheet_id
 * @property Carbon|null $cutoff_date
 * @property bool $adds_to_current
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
class ComplexBalanceUpload extends Model
{
    public const PROCESANDO = 'procesando';

    public const LISTA = 'lista';

    public const FALLIDA = 'fallida';

    protected $table = 'complex_balance_uploads';

    protected $fillable = [
        'complex_id', 'sheet_id', 'cutoff_date', 'adds_to_current', 'file_name', 'path', 'status',
        'rows_ok', 'rows_bad', 'errors', 'message', 'created_by', 'finished_at',
    ];

    protected $casts = ['cutoff_date' => 'date', 'adds_to_current' => 'boolean', 'errors' => 'array', 'finished_at' => 'datetime'];
}

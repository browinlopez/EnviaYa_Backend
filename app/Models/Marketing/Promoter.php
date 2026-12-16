<?php

declare(strict_types=1);

namespace App\Models\Marketing;

use App\Services\Ajustes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Promoter extends Model
{
    protected $table = 'promoters';

    protected $fillable = ['name', 'phone', 'email', 'code', 'status', 'created_by'];

    /** @return HasMany<PromoterDownload, $this> */
    public function downloads(): HasMany
    {
        return $this->hasMany(PromoterDownload::class, 'promoter_id');
    }

    /** Un código corto, único y sin caracteres ambiguos (nada de O/0, I/1, L). */
    public static function generarCodigo(): string
    {
        $alfabeto = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

        do {
            $sufijo = '';
            for ($i = 0; $i < 6; $i++) {
                $sufijo .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
            }
            $code = 'IMP-'.$sufijo;
        } while (self::where('code', $code)->exists());

        return $code;
    }

    /** Atribuye una descarga al impulsador del código, si existe y está activo. */
    public static function atribuir(string $codigo, int $userId): void
    {
        $impulsador = self::where('code', $codigo)->where('status', 1)->first();

        if (! $impulsador) {
            return;
        }

        $impulsador->downloads()->create([
            'user_id' => $userId,
            'amount' => (int) Ajustes::valor('operacion.comision_impulsador'),
        ]);
    }
}

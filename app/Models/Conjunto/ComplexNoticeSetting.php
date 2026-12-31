<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

// Entre qué horas salen los avisos automáticos del conjunto y cuándo suena su alarma de vehículos.
/**
 * @property int $complex_id
 * @property string $sends_from
 * @property string $sends_until
 * @property int $vehicle_alert_hours
 * @property string $vehicle_alert_from
 */
class ComplexNoticeSetting extends Model
{
    protected $table = 'complex_notice_settings';

    protected $primaryKey = 'complex_id';

    public $incrementing = false;

    protected $fillable = ['complex_id', 'sends_from', 'sends_until', 'vehicle_alert_hours', 'vehicle_alert_from'];

    protected $attributes = [
        'sends_from' => '08:00', 'sends_until' => '20:00', 'vehicle_alert_hours' => 3, 'vehicle_alert_from' => '17:30',
    ];

    protected $casts = ['vehicle_alert_hours' => 'integer'];

    public static function de(int $complexId): self
    {
        return self::findOr($complexId, fn () => new self(['complex_id' => $complexId]));
    }

    // `$hora` ya en hora de Colombia.
    public function deja(CarbonInterface $hora): bool
    {
        $reloj = $hora->format('H:i');

        return $reloj >= substr($this->sends_from, 0, 5) && $reloj < substr($this->sends_until, 0, 5);
    }

    /** @return array{sends_from: string, sends_until: string, vehicle_alert_hours: int, vehicle_alert_from: string} */
    public function paraElPanel(): array
    {
        return [
            'sends_from' => substr($this->sends_from, 0, 5), 'sends_until' => substr($this->sends_until, 0, 5),
            'vehicle_alert_hours' => $this->vehicle_alert_hours, 'vehicle_alert_from' => substr($this->vehicle_alert_from, 0, 5),
        ];
    }
}

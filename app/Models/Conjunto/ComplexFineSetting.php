<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;

// Si el conjunto pone multas y cuántos días da para responder y para apelar.
/**
 * @property int $complex_id
 * @property bool $is_on
 * @property int $answer_days
 * @property int $appeal_days
 */
class ComplexFineSetting extends Audit
{
    protected $table = 'complex_fine_settings';

    protected $primaryKey = 'complex_id';

    public $incrementing = false;

    protected $fillable = ['complex_id', 'is_on', 'answer_days', 'appeal_days'];

    protected $casts = ['is_on' => 'boolean', 'answer_days' => 'integer', 'appeal_days' => 'integer'];

    protected $attributes = ['is_on' => false, 'answer_days' => 5, 'appeal_days' => 30];

    public static function de(int $complexId): self
    {
        return self::find($complexId) ?? new self(['complex_id' => $complexId]);
    }

    /** @return array{is_on: bool, answer_days: int, appeal_days: int} */
    public function ficha(): array
    {
        return ['is_on' => $this->is_on, 'answer_days' => $this->answer_days, 'appeal_days' => $this->appeal_days];
    }
}

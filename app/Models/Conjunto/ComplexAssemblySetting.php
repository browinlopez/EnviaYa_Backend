<?php

declare(strict_types=1);

namespace App\Models\Conjunto;

use App\Models\Audit\Audit;

// Las reglas de las asambleas de un conjunto. Sin fila valen las de fábrica.
/**
 * @property int $complex_id
 * @property string $quorum_percent
 * @property int|null $proxies_per_person
 * @property int $notice_days
 * @property bool $debtors_vote
 */
class ComplexAssemblySetting extends Audit
{
    protected $table = 'complex_assembly_settings';

    protected $primaryKey = 'complex_id';

    public $incrementing = false;

    protected $fillable = ['complex_id', 'quorum_percent', 'proxies_per_person', 'notice_days', 'debtors_vote'];

    protected $attributes = ['quorum_percent' => 50, 'proxies_per_person' => null, 'notice_days' => 15, 'debtors_vote' => true];

    protected $casts = ['proxies_per_person' => 'integer', 'notice_days' => 'integer', 'debtors_vote' => 'boolean'];

    public static function de(int $complexId): self
    {
        return self::find($complexId) ?? new self(['complex_id' => $complexId]);
    }

    /** @return array<string, mixed> */
    public function ficha(): array
    {
        return [
            'quorum_percent' => (float) $this->quorum_percent, 'proxies_per_person' => $this->proxies_per_person,
            'notice_days' => $this->notice_days, 'debtors_vote' => $this->debtors_vote,
        ];
    }
}

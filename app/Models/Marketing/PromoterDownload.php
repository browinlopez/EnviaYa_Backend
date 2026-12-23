<?php

declare(strict_types=1);

namespace App\Models\Marketing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromoterDownload extends Model
{
    protected $table = 'promoter_downloads';

    protected $fillable = ['promoter_id', 'user_id', 'amount', 'via', 'prospect_id'];

    /** @return BelongsTo<Promoter, $this> */
    public function promoter(): BelongsTo
    {
        return $this->belongsTo(Promoter::class, 'promoter_id');
    }
}

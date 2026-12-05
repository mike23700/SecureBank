<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyUsage extends Model
{
    protected $table = 'daily_usage';

    /**
     * Cle primaire composite (user_id, day) : Eloquent ne la gere pas.
     * Les services utiliseront des requetes explicites (INSERT ON CONFLICT, FOR UPDATE).
     */
    protected $primaryKey = null;

    public $incrementing = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['day' => 'date', 'total_amount' => 'integer', 'tx_count' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

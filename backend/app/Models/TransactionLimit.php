<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionLimit extends Model
{
    use HasFactory;

    /** `scope` et `user_id` sont fixes par le code (limite par defaut seedee, limite par utilisateur via admin). */
    protected $fillable = ['per_transfer_max', 'daily_max', 'daily_count_max'];

    protected function casts(): array
    {
        return ['per_transfer_max' => 'integer', 'daily_max' => 'integer', 'daily_count_max' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

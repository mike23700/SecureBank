<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Profile extends Model
{
    use HasFactory;

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /** `user_id` est attribue via la relation, jamais depuis une requete. */
    protected $fillable = ['phone', 'address', 'birth_date', 'locale', 'notification_prefs'];

    protected function casts(): array
    {
        return ['birth_date' => 'date', 'notification_prefs' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

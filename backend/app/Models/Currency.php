<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Currency extends Model
{
    use HasFactory;

    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    /** `code` et `minor_unit` sont immuables (trigger) : jamais mass-assignables. */
    protected $fillable = ['name', 'active'];

    protected function casts(): array
    {
        return ['minor_unit' => 'integer', 'active' => 'boolean'];
    }
}

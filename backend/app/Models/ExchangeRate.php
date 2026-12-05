<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExchangeRate extends Model
{
    use HasFactory;

    protected $fillable = ['base', 'quote', 'rate', 'valid_from'];

    protected function casts(): array
    {
        // `rate` reste une chaine decimale (NUMERIC(20,10)) : jamais de float.
        return ['rate' => 'string', 'valid_from' => 'datetime'];
    }
}

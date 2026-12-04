<?php

namespace App\Models;

use Database\Factories\ExchangeRateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'currency',
    'rate_to_uah',
    'buy_rate',
    'sell_rate',
    'source',
    'fetched_at',
])]
class ExchangeRate extends Model
{
    /** @use HasFactory<ExchangeRateFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'rate_to_uah' => 'decimal:6',
            'buy_rate' => 'decimal:6',
            'sell_rate' => 'decimal:6',
            'fetched_at' => 'datetime',
        ];
    }
}

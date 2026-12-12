<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Tariff extends Model
{
    protected $fillable = ['court_id', 'price_per_hour', 'currency', 'effective_from', 'effective_until'];

    protected $casts = [
        'price_per_hour' => 'decimal:2',
        'effective_from' => 'date',
        'effective_until' => 'date',
    ];

    public function court(): BelongsTo
    {
        return $this->belongsTo(Court::class);
    }
}

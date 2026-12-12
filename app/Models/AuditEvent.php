<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditEvent extends Model
{
    protected $fillable = ['actor_id', 'action', 'entity_type', 'entity_id', 'result', 'context'];

    protected $casts = [
        'context' => 'array',
    ];
}

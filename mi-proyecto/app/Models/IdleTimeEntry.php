<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IdleTimeEntry extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'user_id',
        'started_at_utc',
        'ended_at_utc',
        'elapsed_seconds',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'started_at_utc' => 'datetime',
            'ended_at_utc' => 'datetime',
            'elapsed_seconds' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

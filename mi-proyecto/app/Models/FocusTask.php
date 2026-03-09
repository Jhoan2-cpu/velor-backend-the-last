<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FocusTask extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'user_id',
        'sort_order',
        'name',
        'icon_tag',
        'color_tag',
        'alarm_time_local',
        'timer_initial_seconds',
        'timer_remaining_seconds',
        'timer_started_at_utc',
        'timer_ended_at_utc',
        'stopwatch_elapsed_seconds',
        'stopwatch_started_at_utc',
        'stopwatch_ended_at_utc',
        'total_tracked_seconds',
        'active_mode',
        'state',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'timer_initial_seconds' => 'integer',
            'timer_remaining_seconds' => 'integer',
            'timer_started_at_utc' => 'datetime',
            'timer_ended_at_utc' => 'datetime',
            'stopwatch_elapsed_seconds' => 'integer',
            'stopwatch_started_at_utc' => 'datetime',
            'stopwatch_ended_at_utc' => 'datetime',
            'total_tracked_seconds' => 'integer',
            'version' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

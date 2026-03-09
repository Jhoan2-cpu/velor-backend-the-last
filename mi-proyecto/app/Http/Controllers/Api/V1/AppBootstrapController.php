<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FocusTask;
use App\Models\FocusTimeEntry;
use App\Models\IdleTimeEntry;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class AppBootstrapController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $settings = $user->settings()->first();

        $includeList = collect(explode(',', (string) $request->query('include', '')))
            ->map(fn (string $part): string => trim($part))
            ->filter()
            ->values();

        Log::info('app_bootstrap.request', [
            'user_id' => (int) $user->id,
            'include' => $includeList->all(),
        ]);

        $data = [];

        if ($includeList->contains('tasks')) {
            $tasks = FocusTask::query()
                ->where('user_id', $user->id)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            $data['tasks'] = $tasks->map(fn (FocusTask $task): array => [
                'id' => (string) $task->id,
                'title' => $task->name,
                'color_tag' => $task->color_tag,
                'icon_tag' => $task->icon_tag,
                'target_duration_seconds' => (int) $task->timer_initial_seconds,
                'alarm_time_local' => $task->alarm_time_local,
                'sort_order' => (int) $task->sort_order,
                'focus_time_total_seconds' => (int) $task->total_tracked_seconds,
                'focus_sessions_count' => 0,
            ])->all();
        }

        if ($includeList->contains('preferences')) {
            $data['preferences'] = [
                'locale' => $settings?->locale ?? $user->locale,
                'time_zone_name' => $settings?->time_zone_name ?? 'America/Lima',
            ];
        }

        if ($includeList->contains('daily_log')) {
            $timeZoneName = $settings?->time_zone_name ?? 'America/Lima';
            $dailyLog = $this->buildDailyLogPayload((int) $user->id, $timeZoneName);

            Log::info('app_bootstrap.daily_log_payload', [
                'user_id' => (int) $user->id,
                'date_local' => $dailyLog['date_local'],
                'time_zone_name' => $dailyLog['time_zone_name'],
                'focus_time_entries_count_today' => count($dailyLog['focus_time_entries']),
                'idle_time_entries_count_today' => count($dailyLog['idle_time_entries']),
                'tracked_seconds' => $dailyLog['tracked_seconds'],
                'untracked_seconds' => $dailyLog['untracked_seconds'],
                'total_seconds' => $dailyLog['total_seconds'],
            ]);

            if (
                empty($dailyLog['focus_time_entries'])
                && empty($dailyLog['idle_time_entries'])
            ) {
                Log::warning('app_bootstrap.daily_log_empty', [
                    'user_id' => (int) $user->id,
                    'date_local' => $dailyLog['date_local'],
                    'time_zone_name' => $dailyLog['time_zone_name'],
                ]);
            }

            $data['daily_log'] = $dailyLog;
        }

        if ($includeList->contains('dashboard_stats')) {
            $data['dashboard_stats'] = [
                'focus_time_today_seconds' => 0,
                'focus_sessions_today_count' => 0,
            ];
        }

        if ($includeList->contains('active_focus_session')) {
            $activeTask = FocusTask::query()
                ->where('user_id', $user->id)
                ->where('state', 'working')
                ->orderByDesc('updated_at')
                ->first();

            $data['active_focus_session'] = $activeTask ? [
                'task_id' => (string) $activeTask->id,
                'state' => $activeTask->state,
                'active_mode' => $activeTask->active_mode,
                'version' => (int) $activeTask->version,
                'timer_started_at_utc' => $activeTask->timer_started_at_utc?->toIso8601ZuluString(),
                'stopwatch_started_at_utc' => $activeTask->stopwatch_started_at_utc?->toIso8601ZuluString(),
            ] : null;
        }

        return response()->json([
            'data' => $data,
        ]);
    }

    /**
     * @return array{
     *   date_local: string,
     *   time_zone_name: string,
     *   focus_time_entries: array<int, array{
     *     id: string,
     *     focus_task_id_nullable: string|null,
     *     task_title_snapshot: string|null,
     *     task_icon_snapshot: string|null,
     *     task_color_snapshot: string|null,
     *     mode_snapshot: string,
     *     started_at_utc: string|null,
     *     ended_at_utc: string|null,
     *     elapsed_seconds: int
     *   }>,
     *   idle_time_entries: array<int, array{
     *     id: string,
     *     started_at_utc: string|null,
     *     ended_at_utc: string|null,
     *     elapsed_seconds: int,
     *     reason: string|null
     *   }>,
     *   tracked_seconds: int,
     *   untracked_seconds: int,
     *   total_seconds: int
     * }
     */
    private function buildDailyLogPayload(int $userId, string $timeZoneName): array
    {
        [$dateLocal, $dayStartUtc, $nextDayStartUtc] = $this->todayUtcBounds($timeZoneName);

        $focusEntries = FocusTimeEntry::query()
            ->where('user_id', $userId)
            ->whereNotNull('ended_at_utc')
            ->where('ended_at_utc', '>=', $dayStartUtc)
            ->where('ended_at_utc', '<', $nextDayStartUtc)
            ->orderByDesc('started_at_utc')
            ->orderByDesc('id')
            ->get();

        $idleEntries = IdleTimeEntry::query()
            ->where('user_id', $userId)
            ->whereRaw(
                'COALESCE(ended_at_utc, started_at_utc) >= ? AND COALESCE(ended_at_utc, started_at_utc) < ?',
                [$dayStartUtc, $nextDayStartUtc]
            )
            ->orderByDesc('started_at_utc')
            ->orderByDesc('id')
            ->get();

        $mappedFocusEntries = $focusEntries->map(static function (FocusTimeEntry $entry): array {
            return [
                'id' => (string) $entry->id,
                'focus_task_id_nullable' => $entry->focus_task_id_nullable !== null ? (string) $entry->focus_task_id_nullable : null,
                'task_title_snapshot' => $entry->task_title_snapshot,
                'task_icon_snapshot' => $entry->task_icon_snapshot,
                'task_color_snapshot' => $entry->task_color_snapshot,
                'mode_snapshot' => $entry->mode_snapshot,
                'started_at_utc' => $entry->started_at_utc?->toIso8601ZuluString(),
                'ended_at_utc' => $entry->ended_at_utc?->toIso8601ZuluString(),
                'elapsed_seconds' => (int) $entry->elapsed_seconds,
            ];
        })->all();

        $mappedIdleEntries = $idleEntries->map(static function (IdleTimeEntry $entry): array {
            return [
                'id' => (string) $entry->id,
                'started_at_utc' => $entry->started_at_utc?->toIso8601ZuluString(),
                'ended_at_utc' => $entry->ended_at_utc?->toIso8601ZuluString(),
                'elapsed_seconds' => (int) $entry->elapsed_seconds,
                'reason' => $entry->reason,
            ];
        })->all();

        $trackedSeconds = (int) $focusEntries->sum('elapsed_seconds');
        $untrackedSeconds = (int) $idleEntries->sum('elapsed_seconds');

        return [
            'date_local' => $dateLocal,
            'time_zone_name' => $timeZoneName,
            'focus_time_entries' => $mappedFocusEntries,
            'idle_time_entries' => $mappedIdleEntries,
            'tracked_seconds' => $trackedSeconds,
            'untracked_seconds' => $untrackedSeconds,
            'total_seconds' => $trackedSeconds + $untrackedSeconds,
        ];
    }

    /**
     * @return array{0: string, 1: Carbon, 2: Carbon}
     */
    private function todayUtcBounds(string $timeZoneName): array
    {
        $nowUtc = Carbon::now('UTC');
        $localNow = $nowUtc->copy()->setTimezone($timeZoneName);
        $dateLocal = $localNow->toDateString();
        $dayStartLocal = $localNow->copy()->startOfDay();
        $nextDayStartLocal = $dayStartLocal->copy()->addDay();

        return [
            $dateLocal,
            $dayStartLocal->copy()->setTimezone('UTC'),
            $nextDayStartLocal->copy()->setTimezone('UTC'),
        ];
    }
}

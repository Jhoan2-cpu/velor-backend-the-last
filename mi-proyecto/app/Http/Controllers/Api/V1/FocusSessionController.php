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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class FocusSessionController extends Controller
{
    private const RUNTIME_ROUNDING_THRESHOLD_MS = 780;

    public function start(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'task_id' => ['required', 'string'],
            'timer_mode' => ['required', 'in:timer,stopwatch'],
            'event_at_utc' => ['required', 'string'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $serverNow = Carbon::now('UTC');
        $eventAtUtc = $this->parseUtcEventTimestamp($validated['event_at_utc']);

        $result = DB::transaction(function () use ($user, $validated, $eventAtUtc, $serverNow): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $task = FocusTask::query()
                ->where('user_id', $user->id)
                ->where('id', (int) $validated['task_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($task->state !== 'idle') {
                return $this->runtimeConflict(
                    'Task is not idle. Only idle -> working is allowed in start.',
                    $task
                );
            }

            $workingTask = FocusTask::query()
                ->where('user_id', $user->id)
                ->where('state', 'working')
                ->where('id', '!=', $task->id)
                ->lockForUpdate()
                ->first();

            if ($workingTask) {
                return $this->activeSessionConflict($workingTask);
            }

            if ($validated['timer_mode'] === 'timer') {
                if ((int) $task->timer_initial_seconds <= 0) {
                    return $this->runtimeConflict(
                        'Task requires timer_initial_seconds > 0 to start in timer mode.',
                        $task
                    );
                }

                $task->active_mode = 'timer';
                $task->state = 'working';
                $task->timer_started_at_utc = $eventAtUtc;
                $task->timer_ended_at_utc = null;
                $task->timer_remaining_seconds = (int) $task->timer_initial_seconds;
            } else {
                $task->active_mode = 'stopwatch';
                $task->state = 'working';
                $task->stopwatch_started_at_utc = $eventAtUtc;
                $task->stopwatch_ended_at_utc = null;
            }

            $task->version = (int) $task->version + 1;
            $task->save();

            $this->closeOpenIdleEntryForUser((int) $user->id, $eventAtUtc, 'working_started');

            return $this->startSuccessPayload($task->fresh(), $serverNow, $eventAtUtc);
        });

        return response()->json($result['body'], $result['status']);
    }

    public function pause(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'event_at_utc' => ['required', 'string'],
            'time_zone_name' => ['sometimes', 'string', 'timezone'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $serverNow = Carbon::now('UTC');
        $eventAtUtc = $this->parseUtcEventTimestamp($validated['event_at_utc']);

        $result = DB::transaction(function () use ($user, $validated, $eventAtUtc, $serverNow): array {
            $lockedUser = User::query()
                ->with('settings')
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $effectiveTimeZoneName = $this->resolveEffectiveTimeZoneName(
                $validated['time_zone_name'] ?? null,
                $lockedUser
            );

            Log::info('daily_log.pause_context', [
                'user_id' => (int) $user->id,
                'task_id' => null,
                'event_at_utc' => $eventAtUtc->toIso8601ZuluString(),
                'time_zone_name_effective' => $effectiveTimeZoneName,
                'time_zone_name_request' => $validated['time_zone_name'] ?? null,
            ]);

            $task = FocusTask::query()
                ->where('user_id', $user->id)
                ->where('state', 'working')
                ->lockForUpdate()
                ->first();

            if (!$task) {
                return $this->runtimeConflictWithoutTask('No working task found to pause.');
            }

            if ((int) $validated['expected_version'] !== (int) $task->version) {
                return $this->versionConflict($task);
            }

            if ($task->active_mode === 'stopwatch') {
                if (!$task->stopwatch_started_at_utc) {
                    return $this->runtimeConflict('stopwatch_started_at_utc is missing for active stopwatch session.', $task);
                }

                $segmentStart = $task->stopwatch_started_at_utc->copy();
                $elapsed = $this->elapsedSeconds($segmentStart, $eventAtUtc);

                $task->state = 'paused';
                $task->stopwatch_ended_at_utc = $eventAtUtc;
                $task->stopwatch_elapsed_seconds = (int) $task->stopwatch_elapsed_seconds + $elapsed;
                $task->total_tracked_seconds = (int) $task->total_tracked_seconds + $elapsed;
                $task->version = (int) $task->version + 1;
                $task->save();

                $this->insertSnapshot($task, $segmentStart, $eventAtUtc, $elapsed, 'working_to_pause');
                $this->openIdleEntryFromPause((int) $user->id, $eventAtUtc, 'working_to_pause');

                $dailyLogToday = $this->buildDailyLogTodayPayload(
                    (int) $user->id,
                    $eventAtUtc,
                    $effectiveTimeZoneName
                );

                return $this->pauseSuccessPayload($task->fresh(), $serverNow, $eventAtUtc, $dailyLogToday);
            }

            if ($task->active_mode === 'timer') {
                if (!$task->timer_started_at_utc) {
                    return $this->runtimeConflict('timer_started_at_utc is missing for active timer session.', $task);
                }

                $segmentStart = $task->timer_started_at_utc->copy();
                $deltaRounded = $this->elapsedSeconds($segmentStart, $eventAtUtc);
                $remainingActual = max(0, (int) $task->timer_remaining_seconds);
                $consumed = min($remainingActual, $deltaRounded);
                $newRemaining = max(0, $remainingActual - $consumed);

                $task->state = 'paused';
                $task->timer_ended_at_utc = $eventAtUtc;
                $task->timer_remaining_seconds = $newRemaining;
                $task->total_tracked_seconds = (int) $task->total_tracked_seconds + $consumed;
                $task->version = (int) $task->version + 1;
                $task->save();

                $this->insertSnapshot($task, $segmentStart, $eventAtUtc, $consumed, 'working_to_pause');
                $this->openIdleEntryFromPause((int) $user->id, $eventAtUtc, 'working_to_pause');

                $dailyLogToday = $this->buildDailyLogTodayPayload(
                    (int) $user->id,
                    $eventAtUtc,
                    $effectiveTimeZoneName
                );

                return $this->pauseSuccessPayload($task->fresh(), $serverNow, $eventAtUtc, $dailyLogToday);
            }

            return $this->runtimeConflict('Active session mode is not supported for pause.', $task);
        });

        return response()->json($result['body'], $result['status']);
    }

    public function resume(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'task_id' => ['required', 'string'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'event_at_utc' => ['required', 'string'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $serverNow = Carbon::now('UTC');
        $eventAtUtc = $this->parseUtcEventTimestamp($validated['event_at_utc']);

        $result = DB::transaction(function () use ($user, $validated, $serverNow, $eventAtUtc): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $task = FocusTask::query()
                ->where('user_id', $user->id)
                ->where('id', (int) $validated['task_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($task->state !== 'paused') {
                return $this->runtimeConflict(
                    'Task is not paused. Only paused -> working is allowed in resume.',
                    $task
                );
            }

            if (!in_array($task->active_mode, ['stopwatch', 'timer'], true)) {
                return $this->runtimeConflict(
                    'Task mode is not supported. Only paused timer|stopwatch task can resume in this condition.',
                    $task
                );
            }

            if ((int) $validated['expected_version'] !== (int) $task->version) {
                return $this->versionConflict($task);
            }

            $workingTask = FocusTask::query()
                ->where('user_id', $user->id)
                ->where('state', 'working')
                ->where('id', '!=', $task->id)
                ->lockForUpdate()
                ->first();

            if ($workingTask) {
                return $this->activeSessionConflict($workingTask);
            }

            if ($task->active_mode === 'timer' && (int) $task->timer_remaining_seconds <= 0) {
                return $this->runtimeConflict(
                    'Timer cannot resume because timer_remaining_seconds is 0. Use stop/reset flow.',
                    $task
                );
            }

            $task->state = 'working';

            if ($task->active_mode === 'timer') {
                $task->timer_started_at_utc = $eventAtUtc;
                $task->timer_ended_at_utc = null;
            } else {
                $task->stopwatch_started_at_utc = $eventAtUtc;
                $task->stopwatch_ended_at_utc = null;
            }

            $task->version = (int) $task->version + 1;
            $task->save();

            $this->closeOpenIdleEntryForUser((int) $user->id, $eventAtUtc, 'paused_to_working');

            return $this->resumeSuccessPayload($task->fresh(), $serverNow, $eventAtUtc);
        });

        return response()->json($result['body'], $result['status']);
    }

    public function stop(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'task_id' => ['required', 'string'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'event_at_utc' => ['required', 'string'],
            'stop_reason' => ['required', 'in:stopped_from_paused,stopped'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $serverNow = Carbon::now('UTC');
        $eventAtUtc = $this->parseUtcEventTimestamp($validated['event_at_utc']);

        $result = DB::transaction(function () use ($user, $validated, $serverNow, $eventAtUtc): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $task = FocusTask::query()
                ->where('user_id', $user->id)
                ->where('id', (int) $validated['task_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $workingTask = FocusTask::query()
                ->where('user_id', $user->id)
                ->where('state', 'working')
                ->where('id', '!=', $task->id)
                ->lockForUpdate()
                ->first();

            if ($workingTask) {
                return $this->activeSessionConflict($workingTask);
            }

            if ((int) $validated['expected_version'] !== (int) $task->version) {
                return $this->versionConflict($task);
            }

            $stopReason = (string) $validated['stop_reason'];
            $mode = $task->active_mode;

            if ($stopReason === 'stopped') {
                if ($task->state !== 'working' || !in_array($mode, ['timer', 'stopwatch'], true)) {
                    return $this->runtimeConflict(
                        'Task must be working in timer|stopwatch mode to stop with stop_reason=stopped.',
                        $task
                    );
                }

                if ($mode === 'timer') {
                    if (!$task->timer_started_at_utc) {
                        return $this->runtimeConflict('timer_started_at_utc is missing for active timer session.', $task);
                    }

                    $segmentStart = $task->timer_started_at_utc->copy();
                    $deltaRounded = $this->elapsedSeconds($segmentStart, $eventAtUtc);
                    $remainingActual = max(0, (int) $task->timer_remaining_seconds);
                    $consumed = min($remainingActual, $deltaRounded);

                    $snapshot = $this->insertSnapshot(
                        $task,
                        $segmentStart,
                        $eventAtUtc,
                        $consumed,
                        'stopped',
                        'timer',
                        null
                    );

                    $task->state = 'idle';
                    $task->timer_started_at_utc = null;
                    $task->timer_ended_at_utc = null;
                    $task->timer_remaining_seconds = (int) $task->timer_initial_seconds;
                    $task->total_tracked_seconds = (int) $task->total_tracked_seconds + $consumed;
                    $task->version = (int) $task->version + 1;
                    $task->save();

                    $this->closeOpenIdleEntryForUser((int) $user->id, $eventAtUtc, 'stopped');
                    $this->openIdleEntryFromPause((int) $user->id, $eventAtUtc, 'stopped');

                    return $this->stopSuccessPayload(
                        $task->fresh(),
                        $serverNow,
                        $eventAtUtc,
                        $consumed,
                        'stopped',
                        'timer',
                        $snapshot
                    );
                }

                if (!$task->stopwatch_started_at_utc) {
                    return $this->runtimeConflict('stopwatch_started_at_utc is missing for active stopwatch session.', $task);
                }

                $segmentStart = $task->stopwatch_started_at_utc->copy();
                $elapsedFinal = $this->elapsedSeconds($segmentStart, $eventAtUtc);

                $snapshot = $this->insertSnapshot(
                    $task,
                    $segmentStart,
                    $eventAtUtc,
                    $elapsedFinal,
                    'stopped',
                    'stopwatch',
                    null
                );

                $task->state = 'idle';
                $task->stopwatch_elapsed_seconds = 0;
                $task->stopwatch_started_at_utc = null;
                $task->stopwatch_ended_at_utc = null;
                $task->total_tracked_seconds = (int) $task->total_tracked_seconds + $elapsedFinal;
                $task->version = (int) $task->version + 1;
                $task->save();

                $this->closeOpenIdleEntryForUser((int) $user->id, $eventAtUtc, 'stopped');
                $this->openIdleEntryFromPause((int) $user->id, $eventAtUtc, 'stopped');

                return $this->stopSuccessPayload(
                    $task->fresh(),
                    $serverNow,
                    $eventAtUtc,
                    $elapsedFinal,
                    'stopped',
                    'stopwatch',
                    $snapshot
                );
            }

            if ($task->state !== 'paused' || !in_array($mode, ['stopwatch', 'timer'], true)) {
                return $this->runtimeConflict(
                    'Task must be paused in timer|stopwatch mode to stop with stop_reason=stopped_from_paused.',
                    $task
                );
            }

            $elapsedFinal = $mode === 'timer'
                ? max(0, (int) $task->timer_initial_seconds - (int) $task->timer_remaining_seconds)
                : max(0, (int) $task->stopwatch_elapsed_seconds);

            $segmentStart = $mode === 'timer'
                ? ($task->timer_started_at_utc?->copy() ?? $task->timer_ended_at_utc?->copy() ?? $eventAtUtc->copy())
                : ($task->stopwatch_started_at_utc?->copy() ?? $task->stopwatch_ended_at_utc?->copy() ?? $eventAtUtc->copy());

            if ($segmentStart->gt($eventAtUtc)) {
                $segmentStart = $eventAtUtc->copy();
            }

            $snapshot = $this->insertSnapshot(
                $task,
                $segmentStart,
                $eventAtUtc,
                $elapsedFinal,
                'stopped_from_paused',
                $mode,
                null
            );

            $task->state = 'idle';

            if ($mode === 'timer') {
                $task->timer_started_at_utc = null;
                $task->timer_ended_at_utc = null;
                $task->timer_remaining_seconds = (int) $task->timer_initial_seconds;
            } else {
                $task->stopwatch_elapsed_seconds = 0;
                $task->stopwatch_started_at_utc = null;
                $task->stopwatch_ended_at_utc = null;
            }

            $task->version = (int) $task->version + 1;
            $task->save();

            $this->closeOpenIdleEntryForUser((int) $user->id, $eventAtUtc, 'stopped_from_paused');
            $this->openIdleEntryFromPause((int) $user->id, $eventAtUtc, 'stopped_from_paused');

            return $this->stopSuccessPayload(
                $task->fresh(),
                $serverNow,
                $eventAtUtc,
                $elapsedFinal,
                'stopped_from_paused',
                $mode,
                $snapshot
            );
        });

        return response()->json($result['body'], $result['status']);
    }

    public function active(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $now = Carbon::now('UTC');

        $task = FocusTask::query()
            ->where('user_id', $user->id)
            ->where('state', 'working')
            ->orderByDesc('updated_at')
            ->first();

        if (!$task) {
            return response()->json([
                'data' => [
                    'server_now_utc' => $now->toIso8601ZuluString(),
                    'task' => null,
                ],
            ]);
        }

        return response()->json([
            'data' => [
                'server_now_utc' => $now->toIso8601ZuluString(),
                'task' => $this->taskSummary($task),
            ],
        ]);
    }

    public function dailyLog(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'time_zone_name' => ['sometimes', 'string', 'timezone'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $lockedUser = User::query()
            ->with('settings')
            ->whereKey($user->id)
            ->firstOrFail();

        $effectiveTimeZoneName = $this->resolveEffectiveTimeZoneName(
            $validated['time_zone_name'] ?? null,
            $lockedUser
        );

        $eventAtUtc = isset($validated['date'])
            ? Carbon::createFromFormat('Y-m-d H:i:s', $validated['date'].' 12:00:00', $effectiveTimeZoneName)
                ->setTimezone('UTC')
            : Carbon::now('UTC');

        Log::info('daily_log.fetch_request', [
            'user_id' => (int) $user->id,
            'date_request' => $validated['date'] ?? null,
            'time_zone_name_effective' => $effectiveTimeZoneName,
            'time_zone_name_request' => $validated['time_zone_name'] ?? null,
            'event_at_utc' => $eventAtUtc->toIso8601ZuluString(),
        ]);

        $dailyLog = $this->buildDailyLogTodayPayload(
            (int) $user->id,
            $eventAtUtc,
            $effectiveTimeZoneName
        );

        return response()->json([
            'data' => $dailyLog,
        ]);
    }

    /**
     * @return array{0: Carbon, 1: int}
     */
    private function closeWorkingSegment(FocusTask $task, Carbon $now): array
    {
        if ($task->active_mode === 'timer') {
            $startedAt = $task->timer_started_at_utc?->copy() ?? $now->copy();
            $deltaRounded = $this->elapsedSeconds($startedAt, $now);
            $remainingActual = max(0, (int) $task->timer_remaining_seconds);
            $consumed = min($remainingActual, $deltaRounded);
            $task->timer_remaining_seconds = max(0, $remainingActual - $consumed);
            $task->timer_started_at_utc = null;
            $task->timer_ended_at_utc = $now;

            return [$startedAt, $consumed];
        }

        $startedAt = $task->stopwatch_started_at_utc?->copy() ?? $now->copy();
        $elapsed = $this->elapsedSeconds($startedAt, $now);
        $task->stopwatch_elapsed_seconds = (int) $task->stopwatch_elapsed_seconds + $elapsed;
        $task->stopwatch_started_at_utc = null;
        $task->stopwatch_ended_at_utc = $now;

        return [$startedAt, $elapsed];
    }

    private function insertSnapshot(
        FocusTask $task,
        Carbon $segmentStart,
        Carbon $endedAt,
        int $elapsedSeconds,
        string $stopReason,
        ?string $modeSnapshot = null,
        ?int $timerTargetSnapshotSeconds = null
    ): FocusTimeEntry {
        $effectiveMode = $modeSnapshot ?? $task->active_mode;
        $effectiveTimerTarget = $timerTargetSnapshotSeconds;

        if ($effectiveTimerTarget === null && $effectiveMode === 'timer') {
            $effectiveTimerTarget = (int) $task->timer_initial_seconds;
        }

        return FocusTimeEntry::create([
            'user_id' => $task->user_id,
            'focus_task_id_nullable' => $task->id,
            'task_title_snapshot' => $task->name,
            'task_icon_snapshot' => $task->icon_tag,
            'task_color_snapshot' => $task->color_tag,
            'timer_target_snapshot_seconds' => $effectiveTimerTarget,
            'mode_snapshot' => $effectiveMode,
            'started_at_utc' => $segmentStart,
            'ended_at_utc' => $endedAt,
            'elapsed_seconds' => max(0, $elapsedSeconds),
            'stop_reason' => $stopReason,
        ]);
    }

    private function resolveTaskForPause(User $user, ?string $taskId): ?FocusTask
    {
        if ($taskId !== null) {
            return FocusTask::query()
                ->where('user_id', $user->id)
                ->where('id', (int) $taskId)
                ->lockForUpdate()
                ->firstOrFail();
        }

        return FocusTask::query()
            ->where('user_id', $user->id)
            ->where('state', 'working')
            ->lockForUpdate()
            ->first();
    }

    private function resolveTaskForResume(User $user, ?string $taskId): ?FocusTask
    {
        if ($taskId !== null) {
            return FocusTask::query()
                ->where('user_id', $user->id)
                ->where('id', (int) $taskId)
                ->lockForUpdate()
                ->firstOrFail();
        }

        $pausedTasks = FocusTask::query()
            ->where('user_id', $user->id)
            ->where('state', 'paused')
            ->lockForUpdate()
            ->get();

        if ($pausedTasks->count() === 1) {
            return $pausedTasks->first();
        }

        return null;
    }

    private function resolveTaskForStop(User $user, ?string $taskId): ?FocusTask
    {
        if ($taskId !== null) {
            return FocusTask::query()
                ->where('user_id', $user->id)
                ->where('id', (int) $taskId)
                ->lockForUpdate()
                ->firstOrFail();
        }

        $workingTask = FocusTask::query()
            ->where('user_id', $user->id)
            ->where('state', 'working')
            ->lockForUpdate()
            ->first();

        if ($workingTask) {
            return $workingTask;
        }

        $pausedTasks = FocusTask::query()
            ->where('user_id', $user->id)
            ->where('state', 'paused')
            ->lockForUpdate()
            ->get();

        if ($pausedTasks->count() === 1) {
            return $pausedTasks->first();
        }

        return null;
    }

    private function elapsedSeconds(Carbon $start, Carbon $end): int
    {
        $startMicros = ((int) $start->format('U') * 1000000) + (int) $start->format('u');
        $endMicros = ((int) $end->format('U') * 1000000) + (int) $end->format('u');

        if ($endMicros <= $startMicros) {
            return 0;
        }

        $deltaMicros = $endMicros - $startMicros;
        $deltaMillis = intdiv($deltaMicros, 1000);
        $wholeSeconds = intdiv($deltaMillis, 1000);
        $remainderMillis = $deltaMillis % 1000;

        if ($remainderMillis >= self::RUNTIME_ROUNDING_THRESHOLD_MS) {
            return $wholeSeconds + 1;
        }

        return $wholeSeconds;
    }

    private function openIdleEntryFromPause(int $userId, Carbon $startedAtUtc, string $reason): void
    {
        $existingOpenEntry = IdleTimeEntry::query()
            ->where('user_id', $userId)
            ->whereNull('ended_at_utc')
            ->lockForUpdate()
            ->first();

        if ($existingOpenEntry) {
            return;
        }

        IdleTimeEntry::create([
            'user_id' => $userId,
            'started_at_utc' => $startedAtUtc,
            'ended_at_utc' => null,
            'elapsed_seconds' => 0,
            'reason' => $reason,
        ]);
    }

    private function closeOpenIdleEntryForUser(int $userId, Carbon $endedAtUtc, string $reason): void
    {
        $openEntry = IdleTimeEntry::query()
            ->where('user_id', $userId)
            ->whereNull('ended_at_utc')
            ->orderByDesc('started_at_utc')
            ->lockForUpdate()
            ->first();

        if (!$openEntry) {
            return;
        }

        $effectiveEnd = $endedAtUtc->copy();
        $startedAt = $openEntry->started_at_utc?->copy() ?? $effectiveEnd->copy();

        if ($effectiveEnd->lt($startedAt)) {
            $effectiveEnd = $startedAt->copy();
        }

        $openEntry->ended_at_utc = $effectiveEnd;
        $openEntry->elapsed_seconds = $this->elapsedSeconds($startedAt, $effectiveEnd);
        $openEntry->reason = $reason;
        $openEntry->save();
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
    private function buildDailyLogTodayPayload(int $userId, Carbon $eventAtUtc, string $timeZoneName): array
    {
        [$dateLocal, $dayStartUtc, $nextDayStartUtc] = $this->localDayUtcBounds($eventAtUtc, $timeZoneName);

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

        Log::info('daily_log.pause_result', [
            'user_id' => $userId,
            'date_local' => $dateLocal,
            'time_zone_name' => $timeZoneName,
            'day_start_utc' => $dayStartUtc->toIso8601ZuluString(),
            'next_day_start_utc' => $nextDayStartUtc->toIso8601ZuluString(),
            'focus_time_entries_count' => $focusEntries->count(),
            'idle_time_entries_count' => $idleEntries->count(),
            'focus_time_entry_ids' => $focusEntries->pluck('id')->take(10)->map(fn ($id) => (string) $id)->values()->all(),
            'idle_time_entry_ids' => $idleEntries->pluck('id')->take(10)->map(fn ($id) => (string) $id)->values()->all(),
            'tracked_seconds' => $trackedSeconds,
            'untracked_seconds' => $untrackedSeconds,
            'total_seconds' => $trackedSeconds + $untrackedSeconds,
        ]);

        if ($focusEntries->isEmpty() && $idleEntries->isEmpty()) {
            Log::warning('daily_log.pause_empty', [
                'user_id' => $userId,
                'date_local' => $dateLocal,
                'time_zone_name' => $timeZoneName,
                'day_start_utc' => $dayStartUtc->toIso8601ZuluString(),
                'next_day_start_utc' => $nextDayStartUtc->toIso8601ZuluString(),
                'event_at_utc' => $eventAtUtc->toIso8601ZuluString(),
            ]);
        }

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

    private function resolveEffectiveTimeZoneName(?string $timeZoneFromRequest, User $user): string
    {
        if ($timeZoneFromRequest !== null && $timeZoneFromRequest !== '') {
            return $timeZoneFromRequest;
        }

        $settingsTimeZone = $user->settings?->time_zone_name;

        if (is_string($settingsTimeZone) && $settingsTimeZone !== '') {
            return $settingsTimeZone;
        }

        return 'America/Lima';
    }

    /**
     * @return array{0: string, 1: Carbon, 2: Carbon}
     */
    private function localDayUtcBounds(Carbon $eventAtUtc, string $timeZoneName): array
    {
        $eventLocal = $eventAtUtc->copy()->setTimezone($timeZoneName);
        $dateLocal = $eventLocal->toDateString();
        $dayStartLocal = $eventLocal->copy()->startOfDay();
        $nextDayStartLocal = $dayStartLocal->copy()->addDay();

        return [
            $dateLocal,
            $dayStartLocal->copy()->setTimezone('UTC'),
            $nextDayStartLocal->copy()->setTimezone('UTC'),
        ];
    }

    private function parseUtcEventTimestamp(string $eventAtUtc): Carbon
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/', $eventAtUtc)) {
            throw ValidationException::withMessages([
                'event_at_utc' => ['The event_at_utc field must be an ISO-8601 UTC timestamp ending in Z.'],
            ]);
        }

        try {
            return Carbon::parse($eventAtUtc)->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'event_at_utc' => ['The event_at_utc field is invalid.'],
            ]);
        }
    }

    /**
     * @return array{status: int, body: array}
     */
    private function successPayload(FocusTask $task, Carbon $now): array
    {
        return [
            'status' => 200,
            'body' => [
                'data' => [
                    'server_now_utc' => $now->toIso8601ZuluString(),
                    'task' => $this->taskSummary($task),
                ],
            ],
        ];
    }

    /**
     * @return array{status: int, body: array}
     */
    private function startSuccessPayload(FocusTask $task, Carbon $serverNow, Carbon $effectiveEventAt): array
    {
        $isTimerMode = $task->active_mode === 'timer';

        return [
            'status' => 200,
            'body' => [
                'data' => [
                    'server_now_utc' => $serverNow->toIso8601ZuluString(),
                    'effective_event_at_utc' => $effectiveEventAt->toIso8601ZuluString(),
                    'active_focus_session' => [
                        'task_id' => (string) $task->id,
                        'timer_mode' => $task->active_mode,
                        'session_state' => $task->state,
                        'target_seconds' => $isTimerMode ? (int) $task->timer_initial_seconds : null,
                        'last_resumed_at_utc' => $isTimerMode
                            ? $task->timer_started_at_utc?->toIso8601ZuluString()
                            : $task->stopwatch_started_at_utc?->toIso8601ZuluString(),
                        'elapsed_seconds_total' => $isTimerMode
                            ? max(0, (int) $task->timer_initial_seconds - (int) $task->timer_remaining_seconds)
                            : (int) $task->stopwatch_elapsed_seconds,
                        'version' => (int) $task->version,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{status: int, body: array}
     */
    private function resumeSuccessPayload(FocusTask $task, Carbon $serverNow, Carbon $effectiveEventAt): array
    {
        $isTimerMode = $task->active_mode === 'timer';

        return [
            'status' => 200,
            'body' => [
                'data' => [
                    'server_now_utc' => $serverNow->toIso8601ZuluString(),
                    'effective_event_at_utc' => $effectiveEventAt->toIso8601ZuluString(),
                    'active_focus_session' => [
                        'task_id' => (string) $task->id,
                        'timer_mode' => $task->active_mode,
                        'session_state' => $task->state,
                        'target_seconds' => $isTimerMode ? (int) $task->timer_initial_seconds : null,
                        'last_resumed_at_utc' => $isTimerMode
                            ? $task->timer_started_at_utc?->toIso8601ZuluString()
                            : $task->stopwatch_started_at_utc?->toIso8601ZuluString(),
                        'elapsed_seconds_total' => $isTimerMode
                            ? max(0, (int) $task->timer_initial_seconds - (int) $task->timer_remaining_seconds)
                            : (int) $task->stopwatch_elapsed_seconds,
                        'version' => (int) $task->version,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{status: int, body: array}
     */
    private function pauseSuccessPayload(
        FocusTask $task,
        Carbon $serverNow,
        Carbon $effectiveEventAt,
        array $dailyLogToday
    ): array
    {
        $isTimerMode = $task->active_mode === 'timer';

        return [
            'status' => 200,
            'body' => [
                'data' => [
                    'server_now_utc' => $serverNow->toIso8601ZuluString(),
                    'effective_event_at_utc' => $effectiveEventAt->toIso8601ZuluString(),
                    'active_focus_session' => [
                        'task_id' => (string) $task->id,
                        'timer_mode' => $task->active_mode,
                        'session_state' => $task->state,
                        'target_seconds' => $isTimerMode ? (int) $task->timer_initial_seconds : null,
                        'last_paused_at_utc' => $isTimerMode
                            ? $task->timer_ended_at_utc?->toIso8601ZuluString()
                            : $task->stopwatch_ended_at_utc?->toIso8601ZuluString(),
                        'elapsed_seconds_total' => $isTimerMode
                            ? max(0, (int) $task->timer_initial_seconds - (int) $task->timer_remaining_seconds)
                            : (int) $task->stopwatch_elapsed_seconds,
                        'version' => (int) $task->version,
                    ],
                    'daily_log_today' => $dailyLogToday,
                ],
            ],
        ];
    }

    /**
     * @return array{status: int, body: array}
     */
    private function stopSuccessPayload(
        FocusTask $task,
        Carbon $serverNow,
        Carbon $effectiveEventAt,
        int $elapsedSecondsFinal,
        string $stopReason,
        string $timerMode,
        FocusTimeEntry $snapshot
    ): array {
        return [
            'status' => 200,
            'body' => [
                'data' => [
                    'server_now_utc' => $serverNow->toIso8601ZuluString(),
                    'effective_event_at_utc' => $effectiveEventAt->toIso8601ZuluString(),
                    'active_focus_session' => null,
                    'stopped_session_summary' => [
                        'task_id' => (string) $task->id,
                        'timer_mode' => $timerMode,
                        'elapsed_seconds_final' => $elapsedSecondsFinal,
                        'stop_reason' => $stopReason,
                    ],
                    'created_time_entry_id' => (string) $snapshot->id,
                ],
            ],
        ];
    }

    /**
     * @return array{status: int, body: array}
     */
    private function activeSessionConflict(FocusTask $activeTask): array
    {
        return [
            'status' => 409,
            'body' => [
                'message' => 'Another task is already working.',
                'code' => 'ACTIVE_SESSION_CONFLICT',
                'data' => [
                    'current' => [
                        'id' => (string) $activeTask->id,
                        'state' => $activeTask->state,
                        'active_mode' => $activeTask->active_mode,
                        'version' => (int) $activeTask->version,
                        'updated_at' => $activeTask->updated_at?->toIso8601ZuluString(),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{status: int, body: array}
     */
    private function runtimeConflict(string $message, FocusTask $task): array
    {
        return [
            'status' => 409,
            'body' => [
                'message' => $message,
                'code' => 'FOCUS_RUNTIME_CONFLICT',
                'data' => [
                    'current' => [
                        'id' => (string) $task->id,
                        'state' => $task->state,
                        'active_mode' => $task->active_mode,
                        'version' => (int) $task->version,
                        'updated_at' => $task->updated_at?->toIso8601ZuluString(),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{status: int, body: array}
     */
    private function runtimeConflictWithoutTask(string $message): array
    {
        return [
            'status' => 409,
            'body' => [
                'message' => $message,
                'code' => 'FOCUS_RUNTIME_CONFLICT',
                'data' => [
                    'current' => null,
                ],
            ],
        ];
    }

    /**
     * @return array{status: int, body: array}
     */
    private function versionConflict(FocusTask $task): array
    {
        return [
            'status' => 409,
            'body' => [
                'message' => 'Version conflict.',
                'code' => 'TASK_VERSION_CONFLICT',
                'data' => [
                    'current' => [
                        'id' => (string) $task->id,
                        'version' => (int) $task->version,
                        'updated_at' => $task->updated_at?->toIso8601ZuluString(),
                    ],
                ],
            ],
        ];
    }

    private function taskSummary(FocusTask $task): array
    {
        return [
            'id' => (string) $task->id,
            'state' => $task->state,
            'active_mode' => $task->active_mode,
            'version' => (int) $task->version,
        ];
    }
}

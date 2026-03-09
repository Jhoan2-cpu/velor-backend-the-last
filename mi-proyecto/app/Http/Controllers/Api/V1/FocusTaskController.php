<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FocusTask;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FocusTaskController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $tasks = FocusTask::query()
            ->where('user_id', $user->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $tasks->map(fn (FocusTask $task): array => $this->toCrudPayload($task))->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'color_tag' => ['nullable', 'string', 'max:32'],
            'icon_tag' => ['nullable', 'string', 'max:60'],
            'alarm_time_local' => ['nullable', 'date_format:H:i'],
            'timer_initial_seconds' => ['nullable', 'integer', 'min:0'],
            'target_duration_seconds' => ['nullable', 'integer', 'min:0'],
            'active_mode' => ['sometimes', 'in:timer,stopwatch'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $task = DB::transaction(function () use ($user, $validated): FocusTask {
            $sortOrder = ((int) FocusTask::query()->where('user_id', $user->id)->max('sort_order')) + 1;
            $targetDuration = $this->resolveTargetDurationSeconds($validated);

            return FocusTask::create([
                'user_id' => $user->id,
                'sort_order' => $sortOrder,
                'name' => $validated['name'],
                'icon_tag' => $validated['icon_tag'] ?? 'briefcase',
                'color_tag' => $validated['color_tag'] ?? '#F9AB00',
                'alarm_time_local' => $validated['alarm_time_local'] ?? null,
                'timer_initial_seconds' => $targetDuration,
                'timer_remaining_seconds' => $targetDuration,
                'stopwatch_elapsed_seconds' => 0,
                'active_mode' => $validated['active_mode'] ?? 'timer',
                'state' => 'idle',
                'version' => 1,
            ]);
        });

        return response()->json([
            'data' => $this->toCrudPayload($task->fresh()),
        ], 201);
    }

    public function update(Request $request, string $taskId): JsonResponse
    {
        $validated = $request->validate([
            'if_version' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'color_tag' => ['sometimes', 'nullable', 'string', 'max:32'],
            'icon_tag' => ['sometimes', 'nullable', 'string', 'max:60'],
            'alarm_time_local' => ['sometimes', 'nullable', 'date_format:H:i'],
            'timer_initial_seconds' => ['sometimes', 'integer', 'min:0'],
            'target_duration_seconds' => ['sometimes', 'integer', 'min:0'],
            'active_mode' => ['sometimes', 'nullable', 'in:timer,stopwatch'],
            'state' => ['sometimes', 'nullable', 'in:idle,working,paused'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $task = FocusTask::query()
            ->where('id', $taskId)
            ->where('user_id', $user->id)
            ->firstOrFail();

        if ((int) $validated['if_version'] !== (int) $task->version) {
            return $this->versionConflictResponse($task);
        }

        $targetDuration = $this->resolveTargetDurationSeconds($validated, $task->timer_initial_seconds);
        $updates = [
            'name' => $validated['name'] ?? $task->name,
            'icon_tag' => array_key_exists('icon_tag', $validated) ? ($validated['icon_tag'] ?? 'briefcase') : $task->icon_tag,
            'color_tag' => array_key_exists('color_tag', $validated) ? ($validated['color_tag'] ?? '#F9AB00') : $task->color_tag,
            'alarm_time_local' => $validated['alarm_time_local'] ?? $task->alarm_time_local,
            'timer_initial_seconds' => $targetDuration,
            'active_mode' => array_key_exists('active_mode', $validated) ? ($validated['active_mode'] ?? 'timer') : $task->active_mode,
            'state' => array_key_exists('state', $validated) ? ($validated['state'] ?? 'idle') : $task->state,
            'version' => (int) $task->version + 1,
        ];

        if (
            array_key_exists('timer_initial_seconds', $validated)
            || array_key_exists('target_duration_seconds', $validated)
        ) {
            $updates['timer_remaining_seconds'] = $targetDuration;
        }

        $task->fill($updates);
        $task->save();

        return response()->json([
            'data' => $this->toCrudPayload($task->fresh()),
        ]);
    }

    public function destroy(Request $request, string $taskId): JsonResponse|Response
    {
        $ifVersionRaw = $request->query('if_version') ?? $request->header('If-Match');

        if (is_string($ifVersionRaw)) {
            $ifVersionRaw = trim(str_replace('W/', '', $ifVersionRaw), "\" \t\n\r\0\x0B");
        }

        $request->merge([
            'if_version' => $ifVersionRaw,
        ]);

        $validated = $request->validate([
            'if_version' => ['required', 'integer', 'min:1'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $task = FocusTask::query()
            ->where('id', $taskId)
            ->where('user_id', $user->id)
            ->firstOrFail();

        if ((int) $validated['if_version'] !== (int) $task->version) {
            return $this->versionConflictResponse($task);
        }

        $task->delete();

        return response()->noContent();
    }

    public function reorder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ordered_task_ids' => ['required', 'array', 'min:1'],
            'ordered_task_ids.*' => ['required', 'string'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $orderedIds = array_values(array_map('intval', $validated['ordered_task_ids']));
        $uniqueIds = array_values(array_unique($orderedIds));

        if (count($orderedIds) !== count($uniqueIds)) {
            throw ValidationException::withMessages([
                'ordered_task_ids' => ['Duplicate task IDs are not allowed.'],
            ]);
        }

        $userTaskIds = FocusTask::query()
            ->where('user_id', $user->id)
            ->pluck('id')
            ->map(fn (int $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();

        $incomingSorted = $uniqueIds;
        sort($incomingSorted);

        if ($incomingSorted !== $userTaskIds) {
            throw ValidationException::withMessages([
                'ordered_task_ids' => ['The ordered_task_ids list must include all user task IDs exactly once.'],
            ]);
        }

        DB::transaction(function () use ($orderedIds, $user): void {
            foreach ($orderedIds as $index => $taskId) {
                FocusTask::query()
                    ->where('user_id', $user->id)
                    ->where('id', $taskId)
                    ->update(['sort_order' => $index + 1]);
            }
        });

        $tasks = FocusTask::query()
            ->where('user_id', $user->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $tasks->map(fn (FocusTask $task): array => $this->toCrudPayload($task))->all(),
        ]);
    }

    private function resolveTargetDurationSeconds(array $validated, ?int $fallback = null): int
    {
        if (array_key_exists('target_duration_seconds', $validated)) {
            return (int) $validated['target_duration_seconds'];
        }

        if (array_key_exists('timer_initial_seconds', $validated)) {
            return (int) $validated['timer_initial_seconds'];
        }

        return $fallback ?? 0;
    }

    private function versionConflictResponse(FocusTask $task): JsonResponse
    {
        return response()->json([
            'message' => 'Version conflict.',
            'code' => 'TASK_VERSION_CONFLICT',
            'data' => [
                'current' => [
                    'id' => (string) $task->id,
                    'version' => (int) $task->version,
                    'updated_at' => $task->updated_at?->toIso8601ZuluString(),
                ],
            ],
        ], 409);
    }

    private function toCrudPayload(FocusTask $task): array
    {
        return [
            'id' => (string) $task->id,
            'user_id' => (string) $task->user_id,
            'sort_order' => (int) $task->sort_order,
            'name' => $task->name,
            'icon_tag' => $task->icon_tag,
            'color_tag' => $task->color_tag,
            'alarm_time_local' => $task->alarm_time_local,
            'active_mode' => $task->active_mode,
            'state' => $task->state,
            'timer_initial_seconds' => (int) $task->timer_initial_seconds,
            'timer_remaining_seconds' => (int) $task->timer_remaining_seconds,
            'timer_started_at_utc' => $task->timer_started_at_utc?->toIso8601ZuluString(),
            'timer_ended_at_utc' => $task->timer_ended_at_utc?->toIso8601ZuluString(),
            'stopwatch_elapsed_seconds' => (int) $task->stopwatch_elapsed_seconds,
            'stopwatch_started_at_utc' => $task->stopwatch_started_at_utc?->toIso8601ZuluString(),
            'stopwatch_ended_at_utc' => $task->stopwatch_ended_at_utc?->toIso8601ZuluString(),
            'total_tracked_seconds' => (int) $task->total_tracked_seconds,
            'target_duration_seconds' => (int) $task->timer_initial_seconds,
            'version' => (int) $task->version,
            'created_at' => $task->created_at?->toIso8601ZuluString(),
            'updated_at' => $task->updated_at?->toIso8601ZuluString(),
        ];
    }
}

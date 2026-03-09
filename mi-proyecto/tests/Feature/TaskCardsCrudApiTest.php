<?php

namespace Tests\Feature;

use App\Models\FocusTask;
use App\Models\FocusTimeEntry;
use App\Models\IdleTimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TaskCardsCrudApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_focus_tasks_list_returns_only_authenticated_user_tasks(): void
    {
        [$user, $accessToken] = $this->createAuthenticatedUser();
        $otherUser = $this->seedUser('other@velor.app');

        $this->seedTask($user, 1, 'Task A');
        $this->seedTask($user, 2, 'Task B');
        $this->seedTask($otherUser, 1, 'Other Task');

        $response = $this->withToken($accessToken)->getJson('/api/v1/focus/tasks');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.user_id', (string) $user->id)
            ->assertJsonPath('data.1.user_id', (string) $user->id)
            ->assertJsonStructure([
                'data' => [
                    [
                        'id',
                        'user_id',
                        'sort_order',
                        'name',
                        'icon_tag',
                        'color_tag',
                        'alarm_time_local',
                        'active_mode',
                        'state',
                        'timer_initial_seconds',
                        'timer_remaining_seconds',
                        'timer_started_at_utc',
                        'timer_ended_at_utc',
                        'stopwatch_elapsed_seconds',
                        'stopwatch_started_at_utc',
                        'stopwatch_ended_at_utc',
                        'total_tracked_seconds',
                        'target_duration_seconds',
                        'version',
                        'created_at',
                        'updated_at',
                    ],
                ],
            ]);
    }

    public function test_create_task_returns_version_and_target_duration_shape(): void
    {
        [, $accessToken] = $this->createAuthenticatedUser();

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus/tasks', [
            'name' => 'Programar la alarma para manana',
            'color_tag' => '#F9AB00',
            'icon_tag' => 'briefcase',
            'alarm_time_local' => '07:00',
            'timer_initial_seconds' => 4200,
            'target_duration_seconds' => 4200,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Programar la alarma para manana')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.target_duration_seconds', 4200);
    }

    public function test_update_task_with_valid_if_version_increments_version(): void
    {
        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, 1, 'Task A');

        $response = $this->withToken($accessToken)->patchJson("/api/v1/focus/tasks/{$task->id}", [
            'if_version' => 1,
            'name' => 'Task A updated',
            'target_duration_seconds' => 4500,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.name', 'Task A updated')
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.target_duration_seconds', 4500);
    }

    public function test_update_task_with_stale_if_version_returns_conflict(): void
    {
        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, 1, 'Task A');

        $response = $this->withToken($accessToken)->patchJson("/api/v1/focus/tasks/{$task->id}", [
            'if_version' => 0,
            'name' => 'Task A updated',
        ]);

        $response->assertStatus(422);

        $response = $this->withToken($accessToken)->patchJson("/api/v1/focus/tasks/{$task->id}", [
            'if_version' => 2,
            'name' => 'Task A updated',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'TASK_VERSION_CONFLICT')
            ->assertJsonPath('data.current.id', (string) $task->id)
            ->assertJsonPath('data.current.version', 1);
    }

    public function test_delete_task_validates_version_and_supports_if_match_header(): void
    {
        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, 1, 'Task A');

        $this->withToken($accessToken)
            ->deleteJson("/api/v1/focus/tasks/{$task->id}?if_version=2")
            ->assertStatus(409)
            ->assertJsonPath('code', 'TASK_VERSION_CONFLICT');

        $this->withToken($accessToken)
            ->withHeader('If-Match', '1')
            ->deleteJson("/api/v1/focus/tasks/{$task->id}")
            ->assertNoContent();
    }

    public function test_reorder_persists_sort_order_and_bootstrap_returns_tasks_shape(): void
    {
        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task1 = $this->seedTask($user, 1, 'Task A');
        $task2 = $this->seedTask($user, 2, 'Task B');
        $task3 = $this->seedTask($user, 3, 'Task C');

        $reorderResponse = $this->withToken($accessToken)->postJson('/api/v1/tasks/reorder', [
            'ordered_task_ids' => [(string) $task3->id, (string) $task1->id, (string) $task2->id],
        ]);

        $reorderResponse->assertOk()
            ->assertJsonPath('data.0.id', (string) $task3->id)
            ->assertJsonPath('data.1.id', (string) $task1->id)
            ->assertJsonPath('data.2.id', (string) $task2->id);

        $bootstrapResponse = $this->withToken($accessToken)->getJson(
            '/api/v1/app/bootstrap?include=tasks,preferences,daily_log,dashboard_stats,active_focus_session'
        );

        $bootstrapResponse->assertOk()
            ->assertJsonPath('data.tasks.0.id', (string) $task3->id)
            ->assertJsonPath('data.tasks.0.title', 'Task C')
            ->assertJsonPath('data.tasks.0.sort_order', 1)
            ->assertJsonPath('data.preferences.locale', 'es');
    }

    public function test_bootstrap_daily_log_returns_today_entries_and_totals(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-08 01:22:23', 'UTC'));

        try {
            [$user, $accessToken] = $this->createAuthenticatedUser();
            $task = $this->seedTask($user, 1, 'Task A');

            FocusTimeEntry::create([
                'user_id' => $user->id,
                'focus_task_id_nullable' => $task->id,
                'task_title_snapshot' => $task->name,
                'task_icon_snapshot' => $task->icon_tag,
                'task_color_snapshot' => $task->color_tag,
                'timer_target_snapshot_seconds' => 4200,
                'mode_snapshot' => 'timer',
                'started_at_utc' => Carbon::parse('2026-03-07T19:58:12Z'),
                'ended_at_utc' => Carbon::parse('2026-03-07T20:05:44Z'),
                'elapsed_seconds' => 452,
                'stop_reason' => 'working_to_pause',
            ]);

            FocusTimeEntry::create([
                'user_id' => $user->id,
                'focus_task_id_nullable' => $task->id,
                'task_title_snapshot' => $task->name,
                'task_icon_snapshot' => $task->icon_tag,
                'task_color_snapshot' => $task->color_tag,
                'timer_target_snapshot_seconds' => 4200,
                'mode_snapshot' => 'timer',
                'started_at_utc' => Carbon::parse('2026-03-08T05:01:00Z'),
                'ended_at_utc' => Carbon::parse('2026-03-08T05:10:00Z'),
                'elapsed_seconds' => 540,
                'stop_reason' => 'working_to_pause',
            ]);

            IdleTimeEntry::create([
                'user_id' => $user->id,
                'started_at_utc' => Carbon::parse('2026-03-07T18:10:00Z'),
                'ended_at_utc' => Carbon::parse('2026-03-07T18:15:30Z'),
                'elapsed_seconds' => 330,
                'reason' => 'working_to_pause',
            ]);

            IdleTimeEntry::create([
                'user_id' => $user->id,
                'started_at_utc' => Carbon::parse('2026-03-08T05:10:00Z'),
                'ended_at_utc' => null,
                'elapsed_seconds' => 0,
                'reason' => 'working_to_pause',
            ]);

            $response = $this->withToken($accessToken)->getJson('/api/v1/app/bootstrap?include=daily_log');

            $response->assertOk()
                ->assertJsonPath('data.daily_log.date_local', '2026-03-07')
                ->assertJsonPath('data.daily_log.time_zone_name', 'America/Lima')
                ->assertJsonPath('data.daily_log.tracked_seconds', 452)
                ->assertJsonPath('data.daily_log.untracked_seconds', 330)
                ->assertJsonPath('data.daily_log.total_seconds', 782);

            $focusEntries = $response->json('data.daily_log.focus_time_entries');
            $idleEntries = $response->json('data.daily_log.idle_time_entries');

            $this->assertCount(1, $focusEntries);
            $this->assertCount(1, $idleEntries);
            $this->assertSame('452', (string) $focusEntries[0]['elapsed_seconds']);
            $this->assertSame('330', (string) $idleEntries[0]['elapsed_seconds']);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function createAuthenticatedUser(): array
    {
        $user = $this->seedUser();

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'secret12345',
        ])->assertOk();

        return [$user, (string) $loginResponse->json('data.access_token')];
    }

    private function seedUser(string $email = 'anton@velor.app'): User
    {
        $user = User::create([
            'display_name' => 'Anton Rivera',
            'email' => $email,
            'password_hash' => Hash::make('secret12345'),
            'locale' => 'es',
        ]);

        $user->settings()->create([
            'locale' => 'es',
            'time_zone_name' => 'America/Lima',
        ]);

        return $user;
    }

    private function seedTask(User $user, int $sortOrder, string $name): FocusTask
    {
        return FocusTask::create([
            'user_id' => $user->id,
            'sort_order' => $sortOrder,
            'name' => $name,
            'icon_tag' => 'briefcase',
            'color_tag' => '#F9AB00',
            'alarm_time_local' => '07:00',
            'timer_initial_seconds' => 4200,
            'timer_remaining_seconds' => 4200,
            'stopwatch_elapsed_seconds' => 0,
            'total_tracked_seconds' => 0,
            'active_mode' => 'timer',
            'state' => 'idle',
            'version' => 1,
        ]);
    }
}

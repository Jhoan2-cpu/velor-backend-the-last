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

class FocusSessionRuntimeApiTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_start_from_idle_sets_task_to_working(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, ['active_mode' => 'stopwatch']);
        $eventAtUtc = '2026-03-06T12:00:00.123Z';

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/start', [
            'task_id' => (string) $task->id,
            'timer_mode' => 'stopwatch',
            'event_at_utc' => $eventAtUtc,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.active_focus_session.task_id', (string) $task->id)
            ->assertJsonPath('data.active_focus_session.session_state', 'working')
            ->assertJsonPath('data.active_focus_session.timer_mode', 'stopwatch')
            ->assertJsonPath('data.active_focus_session.target_seconds', null)
            ->assertJsonPath('data.active_focus_session.elapsed_seconds_total', 0)
            ->assertJsonPath('data.active_focus_session.version', 2)
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:00:00Z');

        $task->refresh();
        $this->assertSame('working', $task->state);
        $this->assertSame('stopwatch', $task->active_mode);
        $this->assertSame('2026-03-06T12:00:00Z', $task->stopwatch_started_at_utc?->toIso8601ZuluString());
    }

    public function test_start_from_idle_in_timer_mode_sets_remaining_to_configured_duration(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'stopwatch',
            'state' => 'idle',
            'timer_initial_seconds' => 1500,
            'timer_remaining_seconds' => 23,
            'version' => 20,
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/start', [
            'task_id' => (string) $task->id,
            'timer_mode' => 'timer',
            'event_at_utc' => '2026-03-06T12:00:15.123Z',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:00:15Z')
            ->assertJsonPath('data.active_focus_session.task_id', (string) $task->id)
            ->assertJsonPath('data.active_focus_session.timer_mode', 'timer')
            ->assertJsonPath('data.active_focus_session.session_state', 'working')
            ->assertJsonPath('data.active_focus_session.target_seconds', 1500)
            ->assertJsonPath('data.active_focus_session.elapsed_seconds_total', 0)
            ->assertJsonPath('data.active_focus_session.last_resumed_at_utc', '2026-03-06T12:00:15Z')
            ->assertJsonPath('data.active_focus_session.version', 21);

        $task->refresh();
        $this->assertSame('working', $task->state);
        $this->assertSame('timer', $task->active_mode);
        $this->assertSame(1500, $task->timer_initial_seconds);
        $this->assertSame(1500, $task->timer_remaining_seconds);
        $this->assertSame('2026-03-06T12:00:15Z', $task->timer_started_at_utc?->toIso8601ZuluString());
        $this->assertNull($task->timer_ended_at_utc);
    }

    public function test_start_closes_open_idle_entry_with_effective_event_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, ['active_mode' => 'stopwatch']);

        IdleTimeEntry::create([
            'user_id' => $user->id,
            'started_at_utc' => Carbon::parse('2026-03-06T11:59:00Z'),
            'ended_at_utc' => null,
            'elapsed_seconds' => 0,
            'reason' => 'working_to_pause',
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/start', [
            'task_id' => (string) $task->id,
            'timer_mode' => 'stopwatch',
            'event_at_utc' => '2026-03-06T12:00:00.500Z',
        ]);

        $response->assertOk();

        $idleEntry = IdleTimeEntry::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($idleEntry);
        $this->assertSame('2026-03-06T12:00:00Z', $idleEntry->ended_at_utc?->toIso8601ZuluString());
        $this->assertSame(60, $idleEntry->elapsed_seconds);
        $this->assertSame('working_started', $idleEntry->reason);
    }

    public function test_pause_from_working_updates_elapsed_and_inserts_snapshot(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'stopwatch',
            'state' => 'working',
            'version' => 5,
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:12Z'));

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/pause', [
            'expected_version' => 5,
            'event_at_utc' => '2026-03-06T12:00:12.456Z',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.active_focus_session.task_id', (string) $task->id)
            ->assertJsonPath('data.active_focus_session.session_state', 'paused')
            ->assertJsonPath('data.active_focus_session.timer_mode', 'stopwatch')
            ->assertJsonPath('data.active_focus_session.target_seconds', null)
            ->assertJsonPath('data.active_focus_session.version', 6)
            ->assertJsonPath('data.active_focus_session.elapsed_seconds_total', 12)
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:00:12Z');

        $task->refresh();
        $this->assertSame('paused', $task->state);
        $this->assertSame(12, $task->stopwatch_elapsed_seconds);
        $this->assertSame(12, $task->total_tracked_seconds);
        $this->assertSame('2026-03-06T12:00:00Z', $task->stopwatch_started_at_utc?->toIso8601ZuluString());
        $this->assertSame('2026-03-06T12:00:12Z', $task->stopwatch_ended_at_utc?->toIso8601ZuluString());

        $snapshot = FocusTimeEntry::query()->where('focus_task_id_nullable', $task->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame('stopwatch', $snapshot->mode_snapshot);
        $this->assertSame(12, $snapshot->elapsed_seconds);
        $this->assertSame('working_to_pause', $snapshot->stop_reason);
        $this->assertSame('2026-03-06T12:00:00Z', $snapshot->started_at_utc?->toIso8601ZuluString());
        $this->assertSame('2026-03-06T12:00:12Z', $snapshot->ended_at_utc?->toIso8601ZuluString());

        $idleEntry = IdleTimeEntry::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($idleEntry);
        $this->assertSame('2026-03-06T12:00:12Z', $idleEntry->started_at_utc?->toIso8601ZuluString());
        $this->assertNull($idleEntry->ended_at_utc);
        $this->assertSame('working_to_pause', $idleEntry->reason);
    }

    public function test_pause_from_working_in_timer_updates_remaining_and_inserts_snapshot(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'timer',
            'state' => 'working',
            'version' => 21,
            'timer_initial_seconds' => 1500,
            'timer_remaining_seconds' => 1500,
            'timer_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/pause', [
            'expected_version' => 21,
            'event_at_utc' => '2026-03-06T12:05:17.456Z',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.active_focus_session.task_id', (string) $task->id)
            ->assertJsonPath('data.active_focus_session.timer_mode', 'timer')
            ->assertJsonPath('data.active_focus_session.session_state', 'paused')
            ->assertJsonPath('data.active_focus_session.target_seconds', 1500)
            ->assertJsonPath('data.active_focus_session.last_paused_at_utc', '2026-03-06T12:05:17Z')
            ->assertJsonPath('data.active_focus_session.elapsed_seconds_total', 317)
            ->assertJsonPath('data.active_focus_session.version', 22)
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:05:17Z');

        $task->refresh();
        $this->assertSame('paused', $task->state);
        $this->assertSame('timer', $task->active_mode);
        $this->assertSame('2026-03-06T12:00:00Z', $task->timer_started_at_utc?->toIso8601ZuluString());
        $this->assertSame('2026-03-06T12:05:17Z', $task->timer_ended_at_utc?->toIso8601ZuluString());
        $this->assertSame(1183, $task->timer_remaining_seconds);
        $this->assertSame(317, $task->total_tracked_seconds);
        $this->assertSame(22, $task->version);

        $snapshot = FocusTimeEntry::query()->where('focus_task_id_nullable', $task->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame('timer', $snapshot->mode_snapshot);
        $this->assertSame(1500, $snapshot->timer_target_snapshot_seconds);
        $this->assertSame(317, $snapshot->elapsed_seconds);
        $this->assertSame('working_to_pause', $snapshot->stop_reason);
        $this->assertSame('2026-03-06T12:00:00Z', $snapshot->started_at_utc?->toIso8601ZuluString());
        $this->assertSame('2026-03-06T12:05:17Z', $snapshot->ended_at_utc?->toIso8601ZuluString());

        $idleEntry = IdleTimeEntry::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($idleEntry);
        $this->assertSame('2026-03-06T12:05:17Z', $idleEntry->started_at_utc?->toIso8601ZuluString());
        $this->assertNull($idleEntry->ended_at_utc);
        $this->assertSame('working_to_pause', $idleEntry->reason);
    }

    public function test_pause_from_working_floors_fractional_elapsed_seconds(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'stopwatch',
            'state' => 'working',
            'version' => 5,
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T12:00:00.000Z'),
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/pause', [
            'expected_version' => 5,
            'event_at_utc' => '2026-03-06T12:00:03.779Z',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.active_focus_session.elapsed_seconds_total', 3)
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:00:03Z');

        $task->refresh();
        $this->assertSame(3, $task->stopwatch_elapsed_seconds);
        $this->assertSame(3, $task->total_tracked_seconds);

        $snapshot = FocusTimeEntry::query()->where('focus_task_id_nullable', $task->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame(3, $snapshot->elapsed_seconds);
    }

    public function test_pause_from_working_rounds_up_when_fraction_reaches_780ms(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'stopwatch',
            'state' => 'working',
            'version' => 5,
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T12:00:00.000Z'),
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/pause', [
            'expected_version' => 5,
            'event_at_utc' => '2026-03-06T12:00:03.780Z',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.active_focus_session.elapsed_seconds_total', 4)
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:00:03Z');

        $task->refresh();
        $this->assertSame(4, $task->stopwatch_elapsed_seconds);
        $this->assertSame(4, $task->total_tracked_seconds);

        $snapshot = FocusTimeEntry::query()->where('focus_task_id_nullable', $task->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame(4, $snapshot->elapsed_seconds);
    }

    public function test_pause_from_working_in_timer_caps_consumed_to_remaining_seconds(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'timer',
            'state' => 'working',
            'version' => 21,
            'timer_initial_seconds' => 1500,
            'timer_remaining_seconds' => 2,
            'timer_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
            'total_tracked_seconds' => 0,
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/pause', [
            'expected_version' => 21,
            'event_at_utc' => '2026-03-06T12:00:03.780Z',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.active_focus_session.elapsed_seconds_total', 1500);

        $task->refresh();
        $this->assertSame(0, $task->timer_remaining_seconds);
        $this->assertSame(2, $task->total_tracked_seconds);

        $snapshot = FocusTimeEntry::query()->where('focus_task_id_nullable', $task->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame(2, $snapshot->elapsed_seconds);
    }

    public function test_pause_returns_daily_log_today_filtered_by_effective_local_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T20:05:44Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'stopwatch',
            'state' => 'working',
            'version' => 5,
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T20:00:00Z'),
        ]);

        $sameLocalDayEntry = FocusTimeEntry::create([
            'user_id' => $user->id,
            'focus_task_id_nullable' => $task->id,
            'task_title_snapshot' => 'Session earlier',
            'task_icon_snapshot' => 'code',
            'task_color_snapshot' => '#0F9D58',
            'timer_target_snapshot_seconds' => null,
            'mode_snapshot' => 'stopwatch',
            'started_at_utc' => Carbon::parse('2026-03-06T17:58:00Z'),
            'ended_at_utc' => Carbon::parse('2026-03-06T18:00:00Z'),
            'elapsed_seconds' => 120,
            'stop_reason' => 'working_to_pause',
        ]);

        $previousLocalDayEntry = FocusTimeEntry::create([
            'user_id' => $user->id,
            'focus_task_id_nullable' => $task->id,
            'task_title_snapshot' => 'Session yesterday',
            'task_icon_snapshot' => 'code',
            'task_color_snapshot' => '#0F9D58',
            'timer_target_snapshot_seconds' => null,
            'mode_snapshot' => 'stopwatch',
            'started_at_utc' => Carbon::parse('2026-03-05T22:50:00Z'),
            'ended_at_utc' => Carbon::parse('2026-03-05T23:00:00Z'),
            'elapsed_seconds' => 600,
            'stop_reason' => 'working_to_pause',
        ]);

        $sameLocalDayIdleEntry = IdleTimeEntry::create([
            'user_id' => $user->id,
            'started_at_utc' => Carbon::parse('2026-03-06T19:10:00Z'),
            'ended_at_utc' => Carbon::parse('2026-03-06T19:15:00Z'),
            'elapsed_seconds' => 300,
            'reason' => 'working_to_pause',
        ]);

        $previousLocalDayIdleEntry = IdleTimeEntry::create([
            'user_id' => $user->id,
            'started_at_utc' => Carbon::parse('2026-03-05T18:10:00Z'),
            'ended_at_utc' => Carbon::parse('2026-03-05T18:15:00Z'),
            'elapsed_seconds' => 300,
            'reason' => 'working_to_pause',
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/pause', [
            'expected_version' => 5,
            'event_at_utc' => '2026-03-06T20:05:44.456Z',
            'time_zone_name' => 'America/Lima',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.daily_log_today.date_local', '2026-03-06')
            ->assertJsonPath('data.daily_log_today.time_zone_name', 'America/Lima')
            ->assertJsonPath('data.daily_log_today.tracked_seconds', 464)
            ->assertJsonPath('data.daily_log_today.untracked_seconds', 300)
            ->assertJsonPath('data.daily_log_today.total_seconds', 764);

        $focusEntries = $response->json('data.daily_log_today.focus_time_entries');
        $this->assertIsArray($focusEntries);
        $this->assertCount(2, $focusEntries);

        $focusEntryIds = array_map(static fn (array $entry): string => (string) $entry['id'], $focusEntries);
        $this->assertContains((string) $sameLocalDayEntry->id, $focusEntryIds);
        $this->assertNotContains((string) $previousLocalDayEntry->id, $focusEntryIds);

        $latestFocus = $focusEntries[0];
        $this->assertSame((string) $task->id, $latestFocus['focus_task_id_nullable']);
        $this->assertSame('stopwatch', $latestFocus['mode_snapshot']);
        $this->assertSame('2026-03-06T20:05:44Z', $latestFocus['ended_at_utc']);
        $this->assertSame(344, $latestFocus['elapsed_seconds']);

        $idleEntries = $response->json('data.daily_log_today.idle_time_entries');
        $this->assertIsArray($idleEntries);
        $this->assertCount(2, $idleEntries);

        $idleEntryIds = array_map(static fn (array $entry): string => (string) $entry['id'], $idleEntries);
        $this->assertContains((string) $sameLocalDayIdleEntry->id, $idleEntryIds);
        $this->assertNotContains((string) $previousLocalDayIdleEntry->id, $idleEntryIds);

        $latestIdle = $idleEntries[0];
        $this->assertSame('2026-03-06T20:05:44Z', $latestIdle['started_at_utc']);
        $this->assertNull($latestIdle['ended_at_utc']);
        $this->assertSame(0, $latestIdle['elapsed_seconds']);
        $this->assertSame('working_to_pause', $latestIdle['reason']);
    }

    public function test_daily_log_endpoint_returns_entries_for_requested_local_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T20:05:44Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'stopwatch',
            'state' => 'idle',
            'version' => 5,
        ]);

        $sameLocalDayEntry = FocusTimeEntry::create([
            'user_id' => $user->id,
            'focus_task_id_nullable' => $task->id,
            'task_title_snapshot' => 'Session today',
            'task_icon_snapshot' => 'code',
            'task_color_snapshot' => '#0F9D58',
            'timer_target_snapshot_seconds' => null,
            'mode_snapshot' => 'stopwatch',
            'started_at_utc' => Carbon::parse('2026-03-06T17:58:00Z'),
            'ended_at_utc' => Carbon::parse('2026-03-06T18:00:00Z'),
            'elapsed_seconds' => 120,
            'stop_reason' => 'working_to_pause',
        ]);

        $previousLocalDayEntry = FocusTimeEntry::create([
            'user_id' => $user->id,
            'focus_task_id_nullable' => $task->id,
            'task_title_snapshot' => 'Session yesterday',
            'task_icon_snapshot' => 'code',
            'task_color_snapshot' => '#0F9D58',
            'timer_target_snapshot_seconds' => null,
            'mode_snapshot' => 'stopwatch',
            'started_at_utc' => Carbon::parse('2026-03-05T22:50:00Z'),
            'ended_at_utc' => Carbon::parse('2026-03-05T23:00:00Z'),
            'elapsed_seconds' => 600,
            'stop_reason' => 'working_to_pause',
        ]);

        $sameLocalDayIdleEntry = IdleTimeEntry::create([
            'user_id' => $user->id,
            'started_at_utc' => Carbon::parse('2026-03-06T19:10:00Z'),
            'ended_at_utc' => Carbon::parse('2026-03-06T19:15:00Z'),
            'elapsed_seconds' => 300,
            'reason' => 'working_to_pause',
        ]);

        $previousLocalDayIdleEntry = IdleTimeEntry::create([
            'user_id' => $user->id,
            'started_at_utc' => Carbon::parse('2026-03-05T18:10:00Z'),
            'ended_at_utc' => Carbon::parse('2026-03-05T18:15:00Z'),
            'elapsed_seconds' => 300,
            'reason' => 'working_to_pause',
        ]);

        $response = $this->withToken($accessToken)->getJson('/api/v1/focus/daily-log?date=2026-03-06&time_zone_name=America/Lima');

        $response->assertOk()
            ->assertJsonPath('data.date_local', '2026-03-06')
            ->assertJsonPath('data.time_zone_name', 'America/Lima')
            ->assertJsonPath('data.tracked_seconds', 120)
            ->assertJsonPath('data.untracked_seconds', 300)
            ->assertJsonPath('data.total_seconds', 420);

        $focusEntries = $response->json('data.focus_time_entries');
        $this->assertIsArray($focusEntries);
        $this->assertCount(1, $focusEntries);
        $this->assertSame((string) $sameLocalDayEntry->id, (string) $focusEntries[0]['id']);
        $this->assertNotSame((string) $previousLocalDayEntry->id, (string) $focusEntries[0]['id']);

        $idleEntries = $response->json('data.idle_time_entries');
        $this->assertIsArray($idleEntries);
        $this->assertCount(1, $idleEntries);
        $this->assertSame((string) $sameLocalDayIdleEntry->id, (string) $idleEntries[0]['id']);
        $this->assertNotSame((string) $previousLocalDayIdleEntry->id, (string) $idleEntries[0]['id']);
    }

    public function test_resume_from_paused_returns_to_working_with_new_started_at(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'stopwatch',
            'state' => 'paused',
            'version' => 6,
            'stopwatch_elapsed_seconds' => 50,
            'stopwatch_ended_at_utc' => Carbon::parse('2026-03-06T11:59:40Z'),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-03-06T12:01:00Z'));

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/resume', [
            'task_id' => (string) $task->id,
            'expected_version' => 6,
            'event_at_utc' => '2026-03-06T12:01:00.231Z',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.active_focus_session.task_id', (string) $task->id)
            ->assertJsonPath('data.active_focus_session.session_state', 'working')
            ->assertJsonPath('data.active_focus_session.timer_mode', 'stopwatch')
            ->assertJsonPath('data.active_focus_session.target_seconds', null)
            ->assertJsonPath('data.active_focus_session.version', 7)
            ->assertJsonPath('data.active_focus_session.elapsed_seconds_total', 50)
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:01:00Z');

        $task->refresh();
        $this->assertSame('working', $task->state);
        $this->assertSame('stopwatch', $task->active_mode);
        $this->assertSame(50, $task->stopwatch_elapsed_seconds);
        $this->assertSame('2026-03-06T12:01:00Z', $task->stopwatch_started_at_utc?->toIso8601ZuluString());
        $this->assertNull($task->stopwatch_ended_at_utc);
    }

    public function test_resume_from_paused_in_timer_mode_returns_to_working_and_keeps_remaining(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'timer',
            'state' => 'paused',
            'version' => 22,
            'timer_initial_seconds' => 1500,
            'timer_remaining_seconds' => 1183,
            'timer_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
            'timer_ended_at_utc' => Carbon::parse('2026-03-06T12:05:17Z'),
            'total_tracked_seconds' => 317,
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/resume', [
            'task_id' => (string) $task->id,
            'expected_version' => 22,
            'event_at_utc' => '2026-03-06T12:18:09.231Z',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.active_focus_session.task_id', (string) $task->id)
            ->assertJsonPath('data.active_focus_session.session_state', 'working')
            ->assertJsonPath('data.active_focus_session.timer_mode', 'timer')
            ->assertJsonPath('data.active_focus_session.target_seconds', 1500)
            ->assertJsonPath('data.active_focus_session.last_resumed_at_utc', '2026-03-06T12:18:09Z')
            ->assertJsonPath('data.active_focus_session.elapsed_seconds_total', 317)
            ->assertJsonPath('data.active_focus_session.version', 23)
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:18:09Z');

        $task->refresh();
        $this->assertSame('working', $task->state);
        $this->assertSame('timer', $task->active_mode);
        $this->assertSame('2026-03-06T12:18:09Z', $task->timer_started_at_utc?->toIso8601ZuluString());
        $this->assertNull($task->timer_ended_at_utc);
        $this->assertSame(1183, $task->timer_remaining_seconds);
        $this->assertSame(317, $task->total_tracked_seconds);
        $this->assertSame(23, $task->version);
    }

    public function test_resume_in_timer_mode_fails_when_remaining_is_zero(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'timer',
            'state' => 'paused',
            'version' => 10,
            'timer_initial_seconds' => 1500,
            'timer_remaining_seconds' => 0,
            'timer_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
            'timer_ended_at_utc' => Carbon::parse('2026-03-06T12:05:17Z'),
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/resume', [
            'task_id' => (string) $task->id,
            'expected_version' => 10,
            'event_at_utc' => '2026-03-06T12:18:09.231Z',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'FOCUS_RUNTIME_CONFLICT')
            ->assertJsonPath('data.current.id', (string) $task->id);
    }

    public function test_resume_in_timer_mode_fails_when_another_task_is_working(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'timer',
            'state' => 'paused',
            'version' => 10,
            'timer_initial_seconds' => 1500,
            'timer_remaining_seconds' => 1000,
            'timer_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
            'timer_ended_at_utc' => Carbon::parse('2026-03-06T12:05:17Z'),
        ]);
        $workingTask = $this->seedTask($user, [
            'sort_order' => 2,
            'active_mode' => 'stopwatch',
            'state' => 'working',
            'version' => 2,
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T12:10:00Z'),
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/resume', [
            'task_id' => (string) $task->id,
            'expected_version' => 10,
            'event_at_utc' => '2026-03-06T12:18:09.231Z',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'ACTIVE_SESSION_CONFLICT')
            ->assertJsonPath('data.current.id', (string) $workingTask->id);
    }

    public function test_resume_closes_open_idle_entry_with_paused_to_working_reason(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'active_mode' => 'stopwatch',
            'state' => 'paused',
            'version' => 4,
            'stopwatch_elapsed_seconds' => 30,
            'stopwatch_ended_at_utc' => Carbon::parse('2026-03-06T11:59:30Z'),
        ]);

        IdleTimeEntry::create([
            'user_id' => $user->id,
            'started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
            'ended_at_utc' => null,
            'elapsed_seconds' => 0,
            'reason' => 'working_to_pause',
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/resume', [
            'task_id' => (string) $task->id,
            'expected_version' => 4,
            'event_at_utc' => '2026-03-06T12:00:10.999Z',
        ]);

        $response->assertOk();

        $idle = IdleTimeEntry::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($idle);
        $this->assertSame('2026-03-06T12:00:10Z', $idle->ended_at_utc?->toIso8601ZuluString());
        $this->assertSame(11, $idle->elapsed_seconds);
        $this->assertSame('paused_to_working', $idle->reason);
    }

    public function test_stop_fails_when_task_is_not_paused_stopwatch(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'working',
            'version' => 3,
            'active_mode' => 'stopwatch',
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/stop', [
            'task_id' => (string) $task->id,
            'expected_version' => 3,
            'event_at_utc' => '2026-03-06T12:00:20.001Z',
            'stop_reason' => 'stopped_from_paused',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'FOCUS_RUNTIME_CONFLICT')
            ->assertJsonPath('data.current.id', (string) $task->id);
    }

    public function test_start_fails_if_another_task_is_working(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $workingTask = $this->seedTask($user, [
            'state' => 'working',
            'version' => 2,
            'active_mode' => 'stopwatch',
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
        ]);
        $idleTask = $this->seedTask($user, ['sort_order' => 2, 'state' => 'idle']);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/start', [
            'task_id' => (string) $idleTask->id,
            'timer_mode' => 'stopwatch',
            'event_at_utc' => '2026-03-06T12:00:00.123Z',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'ACTIVE_SESSION_CONFLICT')
            ->assertJsonPath('data.current.id', (string) $workingTask->id);
    }

    public function test_start_in_timer_mode_fails_when_task_has_no_duration_configured(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'idle',
            'active_mode' => 'timer',
            'timer_initial_seconds' => 0,
            'timer_remaining_seconds' => 0,
            'version' => 8,
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/start', [
            'task_id' => (string) $task->id,
            'timer_mode' => 'timer',
            'event_at_utc' => '2026-03-06T12:00:00.001Z',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'FOCUS_RUNTIME_CONFLICT')
            ->assertJsonPath('data.current.id', (string) $task->id);
    }

    public function test_pause_with_stale_version_returns_task_version_conflict(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'working',
            'version' => 9,
            'active_mode' => 'stopwatch',
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/pause', [
            'expected_version' => 8,
            'event_at_utc' => '2026-03-06T12:00:12.456Z',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'TASK_VERSION_CONFLICT')
            ->assertJsonPath('data.current.version', 9);
    }

    public function test_pause_fails_when_timer_session_is_missing_timer_started_at(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'working',
            'active_mode' => 'timer',
            'version' => 2,
            'timer_started_at_utc' => null,
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/pause', [
            'expected_version' => 2,
            'event_at_utc' => '2026-03-06T12:00:10.000Z',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'FOCUS_RUNTIME_CONFLICT')
            ->assertJsonPath('data.current.id', (string) $task->id);
    }

    public function test_start_requires_event_at_utc_in_iso_utc_format(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, ['state' => 'idle']);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/start', [
            'task_id' => (string) $task->id,
            'timer_mode' => 'stopwatch',
            'event_at_utc' => '2026-03-06 12:00:00',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure([
                'errors' => ['event_at_utc'],
            ]);
    }

    public function test_stop_from_paused_stopwatch_resets_task_creates_snapshot_and_opens_idle_entry(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'paused',
            'version' => 14,
            'active_mode' => 'stopwatch',
            'stopwatch_elapsed_seconds' => 1543,
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
            'stopwatch_ended_at_utc' => Carbon::parse('2026-03-06T12:25:43Z'),
            'total_tracked_seconds' => 1543,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-03-06T12:01:00Z'));

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/stop', [
            'task_id' => (string) $task->id,
            'expected_version' => 14,
            'event_at_utc' => '2026-03-06T12:30:10.456Z',
            'stop_reason' => 'stopped_from_paused',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:30:10Z')
            ->assertJsonPath('data.active_focus_session', null)
            ->assertJsonPath('data.stopped_session_summary.task_id', (string) $task->id)
            ->assertJsonPath('data.stopped_session_summary.timer_mode', 'stopwatch')
            ->assertJsonPath('data.stopped_session_summary.elapsed_seconds_final', 1543)
            ->assertJsonPath('data.stopped_session_summary.stop_reason', 'stopped_from_paused')
            ->assertJsonStructure([
                'data' => ['created_time_entry_id'],
            ]);

        $task->refresh();
        $this->assertSame('idle', $task->state);
        $this->assertSame('stopwatch', $task->active_mode);
        $this->assertSame(0, $task->stopwatch_elapsed_seconds);
        $this->assertNull($task->stopwatch_started_at_utc);
        $this->assertNull($task->stopwatch_ended_at_utc);
        $this->assertSame(1543, $task->total_tracked_seconds);
        $this->assertSame(15, $task->version);

        $snapshot = FocusTimeEntry::query()->where('focus_task_id_nullable', $task->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame('stopwatch', $snapshot->mode_snapshot);
        $this->assertNull($snapshot->timer_target_snapshot_seconds);
        $this->assertSame(1543, $snapshot->elapsed_seconds);
        $this->assertSame('stopped_from_paused', $snapshot->stop_reason);
        $this->assertSame('2026-03-06T12:30:10Z', $snapshot->ended_at_utc?->toIso8601ZuluString());

        $idleEntry = IdleTimeEntry::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($idleEntry);
        $this->assertSame('2026-03-06T12:30:10Z', $idleEntry->started_at_utc?->toIso8601ZuluString());
        $this->assertNull($idleEntry->ended_at_utc);
        $this->assertSame('stopped_from_paused', $idleEntry->reason);
    }

    public function test_stop_from_paused_timer_resets_timer_to_initial_and_closes_then_reopens_idle(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'paused',
            'version' => 23,
            'active_mode' => 'timer',
            'timer_initial_seconds' => 1500,
            'timer_remaining_seconds' => 1260,
            'timer_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
            'timer_ended_at_utc' => Carbon::parse('2026-03-06T12:04:00Z'),
            'total_tracked_seconds' => 240,
        ]);

        IdleTimeEntry::create([
            'user_id' => $user->id,
            'started_at_utc' => Carbon::parse('2026-03-06T12:20:00Z'),
            'ended_at_utc' => null,
            'elapsed_seconds' => 0,
            'reason' => 'working_to_pause',
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/stop', [
            'task_id' => (string) $task->id,
            'expected_version' => 23,
            'event_at_utc' => '2026-03-06T12:33:10.456Z',
            'stop_reason' => 'stopped_from_paused',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:33:10Z')
            ->assertJsonPath('data.active_focus_session', null)
            ->assertJsonPath('data.stopped_session_summary.task_id', (string) $task->id)
            ->assertJsonPath('data.stopped_session_summary.timer_mode', 'timer')
            ->assertJsonPath('data.stopped_session_summary.elapsed_seconds_final', 240)
            ->assertJsonPath('data.stopped_session_summary.stop_reason', 'stopped_from_paused')
            ->assertJsonStructure([
                'data' => ['created_time_entry_id'],
            ]);

        $task->refresh();
        $this->assertSame('idle', $task->state);
        $this->assertSame('timer', $task->active_mode);
        $this->assertNull($task->timer_started_at_utc);
        $this->assertNull($task->timer_ended_at_utc);
        $this->assertSame(1500, $task->timer_remaining_seconds);
        $this->assertSame(240, $task->total_tracked_seconds);
        $this->assertSame(24, $task->version);

        $snapshot = FocusTimeEntry::query()->where('focus_task_id_nullable', $task->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame('timer', $snapshot->mode_snapshot);
        $this->assertSame(1500, $snapshot->timer_target_snapshot_seconds);
        $this->assertSame(240, $snapshot->elapsed_seconds);
        $this->assertSame('stopped_from_paused', $snapshot->stop_reason);
        $this->assertSame('2026-03-06T12:33:10Z', $snapshot->ended_at_utc?->toIso8601ZuluString());

        $idleEntries = IdleTimeEntry::query()
            ->where('user_id', $user->id)
            ->orderBy('started_at_utc')
            ->get();

        $this->assertCount(2, $idleEntries);
        $closedIdle = $idleEntries->first();
        $openIdle = $idleEntries->last();

        $this->assertSame('2026-03-06T12:33:10Z', $closedIdle->ended_at_utc?->toIso8601ZuluString());
        $this->assertSame(790, $closedIdle->elapsed_seconds);
        $this->assertSame('stopped_from_paused', $closedIdle->reason);
        $this->assertSame('2026-03-06T12:33:10Z', $openIdle->started_at_utc?->toIso8601ZuluString());
        $this->assertNull($openIdle->ended_at_utc);
        $this->assertSame('stopped_from_paused', $openIdle->reason);
    }

    public function test_stop_from_working_timer_creates_snapshot_resets_timer_and_accumulates_segment(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'working',
            'version' => 24,
            'active_mode' => 'timer',
            'timer_initial_seconds' => 1500,
            'timer_remaining_seconds' => 1500,
            'timer_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
            'timer_ended_at_utc' => null,
            'total_tracked_seconds' => 0,
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/stop', [
            'task_id' => (string) $task->id,
            'expected_version' => 24,
            'event_at_utc' => '2026-03-06T12:05:17.456Z',
            'stop_reason' => 'stopped',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-06T12:05:17Z')
            ->assertJsonPath('data.active_focus_session', null)
            ->assertJsonPath('data.stopped_session_summary.task_id', (string) $task->id)
            ->assertJsonPath('data.stopped_session_summary.timer_mode', 'timer')
            ->assertJsonPath('data.stopped_session_summary.elapsed_seconds_final', 317)
            ->assertJsonPath('data.stopped_session_summary.stop_reason', 'stopped')
            ->assertJsonStructure([
                'data' => ['created_time_entry_id'],
            ]);

        $task->refresh();
        $this->assertSame('idle', $task->state);
        $this->assertSame('timer', $task->active_mode);
        $this->assertNull($task->timer_started_at_utc);
        $this->assertNull($task->timer_ended_at_utc);
        $this->assertSame(1500, $task->timer_remaining_seconds);
        $this->assertSame(317, $task->total_tracked_seconds);
        $this->assertSame(25, $task->version);

        $snapshot = FocusTimeEntry::query()->where('focus_task_id_nullable', $task->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame('timer', $snapshot->mode_snapshot);
        $this->assertSame(1500, $snapshot->timer_target_snapshot_seconds);
        $this->assertSame(317, $snapshot->elapsed_seconds);
        $this->assertSame('stopped', $snapshot->stop_reason);
        $this->assertSame('2026-03-06T12:00:00Z', $snapshot->started_at_utc?->toIso8601ZuluString());
        $this->assertSame('2026-03-06T12:05:17Z', $snapshot->ended_at_utc?->toIso8601ZuluString());

        $idleEntry = IdleTimeEntry::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($idleEntry);
        $this->assertSame('2026-03-06T12:05:17Z', $idleEntry->started_at_utc?->toIso8601ZuluString());
        $this->assertNull($idleEntry->ended_at_utc);
        $this->assertSame('stopped', $idleEntry->reason);
    }

    public function test_stop_from_working_timer_caps_elapsed_final_to_remaining_seconds(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'working',
            'version' => 24,
            'active_mode' => 'timer',
            'timer_initial_seconds' => 1500,
            'timer_remaining_seconds' => 2,
            'timer_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
            'timer_ended_at_utc' => null,
            'total_tracked_seconds' => 0,
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/stop', [
            'task_id' => (string) $task->id,
            'expected_version' => 24,
            'event_at_utc' => '2026-03-06T12:00:03.780Z',
            'stop_reason' => 'stopped',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.stopped_session_summary.elapsed_seconds_final', 2);

        $task->refresh();
        $this->assertSame(1500, $task->timer_remaining_seconds);
        $this->assertSame(2, $task->total_tracked_seconds);

        $snapshot = FocusTimeEntry::query()->where('focus_task_id_nullable', $task->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertSame(2, $snapshot->elapsed_seconds);
    }

    public function test_stop_direct_from_working_stopwatch_creates_single_snapshot_and_resets_runtime(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-08T02:11:44Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'working',
            'version' => 37,
            'active_mode' => 'stopwatch',
            'stopwatch_elapsed_seconds' => 30,
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-08T02:11:40.000Z'),
            'stopwatch_ended_at_utc' => null,
            'total_tracked_seconds' => 100,
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/stop', [
            'task_id' => (string) $task->id,
            'expected_version' => 37,
            'event_at_utc' => '2026-03-08T02:11:44.780Z',
            'stop_reason' => 'stopped',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.effective_event_at_utc', '2026-03-08T02:11:44Z')
            ->assertJsonPath('data.active_focus_session', null)
            ->assertJsonPath('data.stopped_session_summary.task_id', (string) $task->id)
            ->assertJsonPath('data.stopped_session_summary.timer_mode', 'stopwatch')
            ->assertJsonPath('data.stopped_session_summary.elapsed_seconds_final', 5)
            ->assertJsonPath('data.stopped_session_summary.stop_reason', 'stopped')
            ->assertJsonStructure([
                'data' => ['created_time_entry_id'],
            ]);

        $task->refresh();
        $this->assertSame('idle', $task->state);
        $this->assertSame('stopwatch', $task->active_mode);
        $this->assertSame(0, $task->stopwatch_elapsed_seconds);
        $this->assertNull($task->stopwatch_started_at_utc);
        $this->assertNull($task->stopwatch_ended_at_utc);
        $this->assertSame(105, $task->total_tracked_seconds);
        $this->assertSame(38, $task->version);

        $snapshots = FocusTimeEntry::query()
            ->where('focus_task_id_nullable', $task->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(1, $snapshots);
        $snapshot = $snapshots->first();
        $this->assertNotNull($snapshot);
        $this->assertSame('stopwatch', $snapshot->mode_snapshot);
        $this->assertNull($snapshot->timer_target_snapshot_seconds);
        $this->assertSame(5, $snapshot->elapsed_seconds);
        $this->assertSame('stopped', $snapshot->stop_reason);
        $this->assertSame('2026-03-08T02:11:40Z', $snapshot->started_at_utc?->toIso8601ZuluString());
        $this->assertSame('2026-03-08T02:11:44Z', $snapshot->ended_at_utc?->toIso8601ZuluString());

        $idleEntry = IdleTimeEntry::query()->where('user_id', $user->id)->first();
        $this->assertNotNull($idleEntry);
        $this->assertSame('2026-03-08T02:11:44Z', $idleEntry->started_at_utc?->toIso8601ZuluString());
        $this->assertNull($idleEntry->ended_at_utc);
        $this->assertSame('stopped', $idleEntry->reason);
    }

    public function test_stop_fails_if_another_task_is_working(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $pausedTask = $this->seedTask($user, [
            'state' => 'paused',
            'version' => 7,
            'active_mode' => 'stopwatch',
            'stopwatch_elapsed_seconds' => 100,
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T11:58:20Z'),
            'stopwatch_ended_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
        ]);
        $workingTask = $this->seedTask($user, [
            'sort_order' => 2,
            'state' => 'working',
            'version' => 3,
            'active_mode' => 'stopwatch',
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/stop', [
            'task_id' => (string) $pausedTask->id,
            'expected_version' => 7,
            'event_at_utc' => '2026-03-06T12:00:05.100Z',
            'stop_reason' => 'stopped_from_paused',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'ACTIVE_SESSION_CONFLICT')
            ->assertJsonPath('data.current.id', (string) $workingTask->id);
    }

    public function test_stop_with_stale_version_returns_task_version_conflict(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'paused',
            'version' => 6,
            'active_mode' => 'stopwatch',
            'stopwatch_elapsed_seconds' => 80,
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T11:58:40Z'),
            'stopwatch_ended_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/stop', [
            'task_id' => (string) $task->id,
            'expected_version' => 5,
            'event_at_utc' => '2026-03-06T12:00:10.000Z',
            'stop_reason' => 'stopped_from_paused',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('code', 'TASK_VERSION_CONFLICT')
            ->assertJsonPath('data.current.version', 6);
    }

    public function test_stop_requires_event_at_utc_in_iso_utc_format(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-06T12:00:00Z'));

        [$user, $accessToken] = $this->createAuthenticatedUser();
        $task = $this->seedTask($user, [
            'state' => 'paused',
            'version' => 6,
            'active_mode' => 'stopwatch',
            'stopwatch_elapsed_seconds' => 80,
            'stopwatch_started_at_utc' => Carbon::parse('2026-03-06T11:58:40Z'),
            'stopwatch_ended_at_utc' => Carbon::parse('2026-03-06T12:00:00Z'),
        ]);

        $response = $this->withToken($accessToken)->postJson('/api/v1/focus-sessions/stop', [
            'task_id' => (string) $task->id,
            'expected_version' => 6,
            'event_at_utc' => '2026-03-06 12:00:10',
            'stop_reason' => 'stopped_from_paused',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonStructure([
                'errors' => ['event_at_utc'],
            ]);
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function createAuthenticatedUser(): array
    {
        $user = User::create([
            'display_name' => 'Anton Rivera',
            'email' => 'anton@velor.app',
            'password_hash' => Hash::make('secret12345'),
            'locale' => 'es',
        ]);

        $user->settings()->create([
            'locale' => 'es',
            'time_zone_name' => 'America/Lima',
        ]);

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'secret12345',
        ])->assertOk();

        return [$user, (string) $loginResponse->json('data.access_token')];
    }

    private function seedTask(User $user, array $overrides = []): FocusTask
    {
        return FocusTask::create(array_merge([
            'user_id' => $user->id,
            'sort_order' => 1,
            'name' => 'Task runtime',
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
        ], $overrides));
    }
}

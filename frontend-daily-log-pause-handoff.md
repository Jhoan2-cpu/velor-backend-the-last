# Handoff Frontend - Daily Log en Pause (Condicion 01)

Fecha: 2026-03-07  
Alcance: `POST /api/v1/focus-sessions/pause` retorna runtime + `daily_log_today` (trackeado y no trackeado) en la misma respuesta.

## 1) Cuando usarlo

Cuando el usuario hace click en **Pause** sobre la task activa en `working`.

## 2) Endpoint

`POST /api/v1/focus-sessions/pause`

Headers:
1. `Authorization: Bearer <access_token>`
2. `Content-Type: application/json`
3. `Accept: application/json`

## 3) Request

```json
{
  "expected_version": 21,
  "event_at_utc": "2026-03-07T20:05:44.456Z",
  "time_zone_name": "America/Lima"
}
```

Reglas:
1. `expected_version` obligatorio.
2. `event_at_utc` obligatorio (ISO-8601 UTC con `Z`).
3. `time_zone_name` opcional recomendado.
4. Si no se envia `time_zone_name`, backend usa `user.settings.time_zone_name`; fallback `America/Lima`.

## 4) Respuesta de exito

Status `200`:

```json
{
  "data": {
    "server_now_utc": "2026-03-07T20:05:44Z",
    "effective_event_at_utc": "2026-03-07T20:05:44Z",
    "active_focus_session": {
      "task_id": "12",
      "timer_mode": "timer",
      "session_state": "paused",
      "target_seconds": 1500,
      "last_paused_at_utc": "2026-03-07T20:05:44Z",
      "elapsed_seconds_total": 317,
      "version": 22
    },
    "daily_log_today": {
      "date_local": "2026-03-07",
      "time_zone_name": "America/Lima",
      "focus_time_entries": [
        {
          "id": "955",
          "focus_task_id_nullable": "12",
          "task_title_snapshot": "ESTUDIAR PROGRAMACION",
          "task_icon_snapshot": "code",
          "task_color_snapshot": "#0F9D58",
          "mode_snapshot": "timer",
          "started_at_utc": "2026-03-07T19:58:12Z",
          "ended_at_utc": "2026-03-07T20:05:44Z",
          "elapsed_seconds": 452
        }
      ],
      "idle_time_entries": [
        {
          "id": "442",
          "started_at_utc": "2026-03-07T18:10:00Z",
          "ended_at_utc": "2026-03-07T18:15:30Z",
          "elapsed_seconds": 330,
          "reason": "working_to_pause"
        }
      ],
      "tracked_seconds": 452,
      "untracked_seconds": 330,
      "total_seconds": 782
    }
  }
}
```

## 5) Que incluye `daily_log_today`

1. Solo registros del dia local actual calculado con timezone efectiva.
2. `focus_time_entries` contiene tiempo trackeado.
3. `idle_time_entries` contiene tiempo no trackeado.
4. Ambos arreglos ordenados por `started_at_utc` descendente.
5. Incluye la entrada recien creada por el pause (si aplica).

## 6) Mapeo de campos

`focus_time_entries`:
1. `id` <= `focus_time_entries.id`
2. `focus_task_id_nullable` <= `focus_task_id_nullable`
3. `task_title_snapshot` <= `task_title_snapshot`
4. `task_icon_snapshot` <= `task_icon_snapshot`
5. `task_color_snapshot` <= `task_color_snapshot`
6. `mode_snapshot` <= `mode_snapshot`
7. `started_at_utc` <= `started_at_utc`
8. `ended_at_utc` <= `ended_at_utc`
9. `elapsed_seconds` <= `elapsed_seconds`

`idle_time_entries`:
1. `id` <= `idle_time_entries.id`
2. `started_at_utc` <= `started_at_utc`
3. `ended_at_utc` <= `ended_at_utc`
4. `elapsed_seconds` <= `elapsed_seconds`
5. `reason` <= `reason`

Totales:
1. `tracked_seconds` = suma de `focus_time_entries.elapsed_seconds`
2. `untracked_seconds` = suma de `idle_time_entries.elapsed_seconds`
3. `total_seconds` = `tracked_seconds + untracked_seconds`

## 7) Errores a manejar

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`
2. `409 FOCUS_RUNTIME_CONFLICT`
3. `409 TASK_VERSION_CONFLICT`
4. `422 VALIDATION_ERROR` (`event_at_utc` o `time_zone_name` invalido)
5. `500` error interno

## 8) Recomendacion frontend

1. En Pause, generar `event_at_utc = new Date().toISOString()`.
2. Enviar `time_zone_name` del usuario.
3. Esperar la respuesta de `pause` y pintar `Daily Log` usando `data.daily_log_today` sin llamada adicional.
4. Si falla, revertir estado optimista y mostrar error segun `code`.

# Handoff Frontend - Condicion 03 (Play desde paused en Timer)

Fecha: 2026-03-07  
Alcance: solo `POST /api/v1/focus-sessions/resume` para task en `paused + timer`.

## 1) Cuando llamar este endpoint

Llamar cuando el usuario presiona **Play** para reanudar y:
1. la task objetivo esta en `state = paused`
2. la task esta en `active_mode = timer`
3. no hay otra task en `state = working`

## 2) Endpoint

`POST /api/v1/focus-sessions/resume`

Headers:
1. `Authorization: Bearer <access_token>`
2. `Content-Type: application/json`
3. `Accept: application/json`

## 3) Request obligatorio

```json
{
  "task_id": "12",
  "expected_version": 22,
  "event_at_utc": "2026-03-07T20:18:09.231Z"
}
```

Reglas:
1. `task_id` obligatorio y debe pertenecer al usuario autenticado.
2. `expected_version` obligatorio.
3. `event_at_utc` obligatorio, ISO-8601 UTC con `Z`.
4. Para reanudar en timer, `timer_remaining_seconds` debe ser mayor a `0`.

## 4) Respuesta de exito esperada

Status `200`:

```json
{
  "data": {
    "server_now_utc": "2026-03-07T20:18:09Z",
    "effective_event_at_utc": "2026-03-07T20:18:09Z",
    "active_focus_session": {
      "task_id": "12",
      "timer_mode": "timer",
      "session_state": "working",
      "target_seconds": 1500,
      "last_resumed_at_utc": "2026-03-07T20:18:09Z",
      "elapsed_seconds_total": 317,
      "version": 23
    }
  }
}
```

Notas:
1. `effective_event_at_utc` refleja el tiempo enviado por frontend (normalizado a segundos).
2. `elapsed_seconds_total` en timer se calcula como `max(0, timer_initial_seconds - timer_remaining_seconds)`.

## 5) Errores a manejar

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`
2. `404` si `task_id` no existe o no pertenece al usuario
3. `409 ACTIVE_SESSION_CONFLICT` si existe otra task en `working`
4. `409 FOCUS_RUNTIME_CONFLICT` si:
   - la task no esta en `paused`, o
   - no esta en modo `timer`, o
   - `timer_remaining_seconds <= 0`
5. `409 TASK_VERSION_CONFLICT` si `expected_version` no coincide
6. `422 VALIDATION_ERROR` si request invalido (`event_at_utc`, etc.)

## 6) Efectos backend (referencia)

1. `focus_tasks.state` pasa `paused -> working`.
2. `focus_tasks.active_mode` se mantiene en `timer`.
3. `focus_tasks.timer_started_at_utc = event_at_utc`.
4. `focus_tasks.timer_ended_at_utc = null`.
5. `focus_tasks.timer_remaining_seconds` se mantiene (no se recalcula en resume).
6. `focus_tasks.version` incrementa `+1`.
7. Se cierra `idle_time_entries` abierto con `ended_at_utc = event_at_utc` y `reason = paused_to_working`.

## 7) Recomendacion de implementacion frontend

1. Al click en Play (desde paused timer), generar `event_at_utc = new Date().toISOString()`.
2. Enviar request inmediato con `task_id`, `expected_version`, `event_at_utc`.
3. Si `200`, actualizar estado local a `working` usando `active_focus_session`.
4. Si error, revertir estado optimista y mostrar mensaje segun `code`.

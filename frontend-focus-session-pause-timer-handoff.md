# Handoff Frontend - Condicion 02 (Pause desde working en Timer)

Fecha: 2026-03-07  
Alcance: solo `POST /api/v1/focus-sessions/pause` para sesion activa en `working + timer`.

## 1) Cuando llamar este endpoint

Llamar cuando el usuario presiona **Pause** y la sesion activa esta en:
1. `state = working`
2. `active_mode = timer`

## 2) Endpoint

`POST /api/v1/focus-sessions/pause`

Headers:
1. `Authorization: Bearer <access_token>`
2. `Content-Type: application/json`
3. `Accept: application/json`

## 3) Request obligatorio

```json
{
  "expected_version": 21,
  "event_at_utc": "2026-03-07T20:05:44.456Z"
}
```

Reglas:
1. `expected_version` obligatorio.
2. `event_at_utc` obligatorio, ISO-8601 UTC con `Z`.
3. No enviar `task_id` en esta condicion.

## 4) Respuesta de exito esperada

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
    }
  }
}
```

Notas:
1. `effective_event_at_utc` es el tiempo de negocio recibido desde frontend (normalizado a segundos).
2. `elapsed_seconds_total` para timer se calcula como `target_seconds - timer_remaining_seconds`.

## 5) Errores a manejar

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`
2. `409 FOCUS_RUNTIME_CONFLICT` si:
   - no existe task en `working`, o
   - falta `timer_started_at_utc` en sesion timer activa
3. `409 TASK_VERSION_CONFLICT` si `expected_version` no coincide
4. `422 VALIDATION_ERROR` si `event_at_utc` es invalido/faltante

## 6) Efectos backend (referencia)

1. `focus_tasks.state` pasa `working -> paused`.
2. `focus_tasks.active_mode` se mantiene en `timer`.
3. `focus_tasks.timer_ended_at_utc = event_at_utc`.
4. `focus_tasks.timer_remaining_seconds` se calcula desde `timer_initial_seconds`:
   - `elapsed_segment = floor(event_at_utc - timer_started_at_utc)`
   - `elapsed_total = (timer_initial_seconds - timer_remaining_seconds_actual) + elapsed_segment`
   - `nuevo_remaining = max(0, timer_initial_seconds - elapsed_total)`
5. `focus_tasks.timer_started_at_utc` se mantiene como ancla del tramo pausado.
6. `focus_tasks.total_tracked_seconds` incrementa con el tramo consumido.
7. `focus_tasks.version` incrementa `+1`.
8. Se crea snapshot en `focus_time_entries` con:
   - `mode_snapshot = timer`
   - `timer_target_snapshot_seconds = timer_initial_seconds`
   - `started_at_utc = timer_started_at_utc`
   - `ended_at_utc = event_at_utc`
   - `elapsed_seconds = tramo consumido`
   - `stop_reason = working_to_pause`
9. Se abre `idle_time_entries` con `started_at_utc = event_at_utc` y `reason = working_to_pause`.

## 7) Recomendacion de implementacion frontend

1. Al click en Pause, generar `event_at_utc = new Date().toISOString()`.
2. Enviar request inmediato con `expected_version` vigente.
3. Si `200`, usar payload para pintar estado `paused`, `elapsed_seconds_total` y `version`.
4. Si error, revertir estado optimista y mostrar mensaje segun `code`.

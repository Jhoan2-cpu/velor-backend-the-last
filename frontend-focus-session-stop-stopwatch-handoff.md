# Handoff Frontend - Condicion 04 (Stop desde paused en Stopwatch)

Fecha: 2026-03-07  
Alcance: solo `POST /api/v1/focus-sessions/stop` para task en `paused + stopwatch`.

## 1) Cuando llamar este endpoint

Llamar cuando el usuario presiona **Stop** (icono cuadrado) sobre una task que esta en:
1. `state = paused`
2. `active_mode = stopwatch`

## 2) Endpoint

`POST /api/v1/focus-sessions/stop`

Headers:
1. `Authorization: Bearer <access_token>`
2. `Content-Type: application/json`
3. `Accept: application/json`

## 3) Request obligatorio

```json
{
  "task_id": "12",
  "expected_version": 14,
  "event_at_utc": "2026-03-07T19:22:10.456Z",
  "stop_reason": "stopped_from_paused"
}
```

Reglas:
1. `task_id` obligatorio (string).
2. `expected_version` obligatorio (control de concurrencia).
3. `event_at_utc` obligatorio, ISO-8601 UTC con `Z`.
4. `stop_reason` obligatorio y en esta condicion debe ser exactamente `stopped_from_paused`.

## 4) Respuesta de exito esperada

Status `200`:

```json
{
  "data": {
    "server_now_utc": "2026-03-07T19:22:10Z",
    "effective_event_at_utc": "2026-03-07T19:22:10Z",
    "active_focus_session": null,
    "stopped_session_summary": {
      "task_id": "12",
      "timer_mode": "stopwatch",
      "elapsed_seconds_final": 1543,
      "stop_reason": "stopped_from_paused"
    },
    "created_time_entry_id": "901"
  }
}
```

Notas:
1. Backend usa `event_at_utc` como tiempo efectivo de cierre.
2. Timestamps de salida se normalizan a precision de segundos.

## 5) Errores a manejar

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`
2. `404` si `task_id` no existe o no pertenece al usuario
3. `409 ACTIVE_SESSION_CONFLICT` si existe otra task en `working`
4. `409 FOCUS_RUNTIME_CONFLICT` si la task no esta en `paused + stopwatch`
5. `409 TASK_VERSION_CONFLICT` si `expected_version` no coincide
6. `422 VALIDATION_ERROR` si `event_at_utc` es invalido o si falta algun campo obligatorio

## 6) Efectos backend (referencia)

1. `focus_tasks.state` pasa `paused -> idle`.
2. `focus_tasks.active_mode` se mantiene en `stopwatch`.
3. `focus_tasks.stopwatch_elapsed_seconds` se resetea a `0`.
4. `focus_tasks.stopwatch_started_at_utc` y `focus_tasks.stopwatch_ended_at_utc` quedan `null`.
5. `focus_tasks.version` incrementa `+1`.
6. Se crea snapshot en `focus_time_entries` con:
   - `mode_snapshot = stopwatch`
   - `timer_target_snapshot_seconds = null`
   - `ended_at_utc = event_at_utc`
   - `elapsed_seconds = acumulado final`
   - `stop_reason = stopped_from_paused`
7. Se abre registro en `idle_time_entries` con `started_at_utc = event_at_utc` y `reason = stopped_from_paused`.

## 7) Recomendacion de implementacion frontend

1. Al click en Stop, generar `event_at_utc = new Date().toISOString()`.
2. Enviar request inmediato con `task_id`, `expected_version` y `stop_reason = "stopped_from_paused"`.
3. Si `200`, actualizar UI local: task en `idle`, contador en `00:00:00`, `version` nueva.
4. Si error, revertir estado optimista y mostrar mensaje segun `code`.

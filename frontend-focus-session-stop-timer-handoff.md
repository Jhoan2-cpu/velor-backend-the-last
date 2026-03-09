# Handoff Frontend - Condicion 04 (Stop desde paused en Timer)

Fecha: 2026-03-07  
Alcance: solo `POST /api/v1/focus-sessions/stop` para task en `paused + timer`.

## 1) Cuando llamar este endpoint

Llamar cuando el usuario presiona **Stop** (icono cuadrado) sobre una task que esta en:
1. `state = paused`
2. `active_mode = timer`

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
  "expected_version": 23,
  "event_at_utc": "2026-03-07T20:33:10.456Z",
  "stop_reason": "stopped_from_paused"
}
```

Reglas:
1. `task_id` obligatorio.
2. `expected_version` obligatorio (control de concurrencia).
3. `event_at_utc` obligatorio, ISO-8601 UTC con `Z`.
4. `stop_reason` obligatorio y debe ser `stopped_from_paused`.

## 4) Respuesta de exito esperada

Status `200`:

```json
{
  "data": {
    "server_now_utc": "2026-03-07T20:33:10Z",
    "effective_event_at_utc": "2026-03-07T20:33:10Z",
    "active_focus_session": null,
    "stopped_session_summary": {
      "task_id": "12",
      "timer_mode": "timer",
      "elapsed_seconds_final": 240,
      "stop_reason": "stopped_from_paused"
    },
    "created_time_entry_id": "940"
  }
}
```

Notas:
1. `effective_event_at_utc` es el tiempo de negocio enviado por frontend (normalizado a segundos).
2. `elapsed_seconds_final` en timer se calcula como `max(0, timer_initial_seconds - timer_remaining_seconds)` al momento del stop.

## 5) Errores a manejar

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`
2. `404` si `task_id` no existe o no pertenece al usuario
3. `409 ACTIVE_SESSION_CONFLICT` si existe otra task en `working`
4. `409 FOCUS_RUNTIME_CONFLICT` si la task no esta en `paused + timer`
5. `409 TASK_VERSION_CONFLICT` si `expected_version` no coincide
6. `422 VALIDATION_ERROR` si request invalido (`event_at_utc`, etc.)

## 6) Efectos backend (referencia)

1. `focus_tasks.state` pasa `paused -> idle`.
2. `focus_tasks.active_mode` se mantiene en `timer`.
3. `focus_tasks.timer_started_at_utc = null`.
4. `focus_tasks.timer_ended_at_utc = null`.
5. `focus_tasks.timer_remaining_seconds` se resetea a `timer_initial_seconds`.
6. `focus_tasks.timer_initial_seconds` se mantiene.
7. `focus_tasks.total_tracked_seconds` se mantiene monotono y sin doble conteo.
8. `focus_tasks.version` incrementa `+1`.
9. Se crea snapshot en `focus_time_entries` con:
   - `mode_snapshot = timer`
   - `timer_target_snapshot_seconds = timer_initial_seconds`
   - `ended_at_utc = event_at_utc`
   - `stop_reason = stopped_from_paused`
10. Manejo de idle:
   - si hay `idle_time_entries` abierto (por pause), se cierra con `ended_at_utc = event_at_utc`,
   - luego se abre nuevo idle en `event_at_utc` con `reason = stopped_from_paused`.

## 7) Recomendacion de implementacion frontend

1. Al click en Stop, generar `event_at_utc = new Date().toISOString()`.
2. Enviar request inmediato con `task_id`, `expected_version`, `event_at_utc`, `stop_reason`.
3. Si `200`, actualizar UI local:
   - task en `idle`
   - timer visual reseteado a valor inicial
   - `version` nueva
4. Si error, revertir estado optimista y mostrar mensaje segun `code`.

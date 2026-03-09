# Handoff Frontend - Condicion 03 (Play desde paused en Stopwatch)

Fecha: 2026-03-07  
Alcance: solo `POST /api/v1/focus-sessions/resume` para `paused + stopwatch`.

## 1) Cuando llamar este endpoint

Llamar cuando el usuario presiona **Play/Reanudar** y:
1. La task objetivo esta en `state = paused`.
2. La task esta en `active_mode = stopwatch`.
3. No existe otra task del mismo usuario en `state = working`.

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
  "expected_version": 13,
  "event_at_utc": "2026-03-07T19:05:44.231Z"
}
```

Reglas:
1. `task_id` obligatorio.
2. `expected_version` obligatorio.
3. `event_at_utc` obligatorio, formato ISO-8601 UTC con `Z`.
4. En esta condicion no enviar `timer_mode`.

## 4) Respuesta de exito esperada

Status `200`:

```json
{
  "data": {
    "server_now_utc": "2026-03-07T19:05:44Z",
    "effective_event_at_utc": "2026-03-07T19:05:44Z",
    "active_focus_session": {
      "task_id": "12",
      "timer_mode": "stopwatch",
      "session_state": "working",
      "last_resumed_at_utc": "2026-03-07T19:05:44Z",
      "elapsed_seconds_total": 1543,
      "version": 14
    }
  }
}
```

Notas:
1. `elapsed_seconds_total` conserva el acumulado previo (no se resetea en resume).
2. Backend normaliza timestamps de salida a precision de segundos.

## 5) Errores a manejar

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`
2. `404` task no existe/no pertenece al usuario
3. `409 ACTIVE_SESSION_CONFLICT` si hay otra task en `working`
4. `409 FOCUS_RUNTIME_CONFLICT` si la task no esta en `paused` o no esta en `stopwatch`
5. `409 TASK_VERSION_CONFLICT` si `expected_version` no coincide
6. `422 VALIDATION_ERROR` si `event_at_utc` es invalido/faltante

## 6) Efectos backend (referencia)

1. `focus_tasks.state`: `paused -> working`.
2. `focus_tasks.stopwatch_started_at_utc = event_at_utc`.
3. `focus_tasks.stopwatch_ended_at_utc = null`.
4. `focus_tasks.stopwatch_elapsed_seconds` se mantiene.
5. `focus_tasks.version` incrementa `+1`.
6. Se cierra `idle_time_entries` abierto con:
   - `ended_at_utc = event_at_utc`
   - `reason = paused_to_working`
   - `elapsed_seconds` calculado por backend.

## 7) Recomendacion frontend

1. Al click en Reanudar, generar `event_at_utc = new Date().toISOString()`.
2. Enviar request inmediatamente con `task_id` y `expected_version`.
3. Si `200`, actualizar store local con `active_focus_session`.
4. Si error, revertir estado optimista y mostrar mensaje segun `code`.

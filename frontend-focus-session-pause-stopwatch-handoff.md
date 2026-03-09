# Handoff Frontend - Condicion 02 (Pause desde working en Stopwatch)

Fecha: 2026-03-07  
Alcance: solo `POST /api/v1/focus-sessions/pause` para sesion activa en `working + stopwatch`.

## 1) Cuando llamar este endpoint

Llamar cuando el usuario presiona **Pause** y existe una sesion activa en:
1. `state = working`
2. `active_mode = stopwatch`

## 2) Endpoint

`POST /api/v1/focus-sessions/pause`

Headers:
1. `Authorization: Bearer <access_token>`
2. `Content-Type: application/json`
3. `Accept: application/json`

## 3) Request obligatorio

```json
{
  "expected_version": 12,
  "event_at_utc": "2026-03-07T18:42:10.456Z"
}
```

Reglas:
1. `expected_version` obligatorio.
2. `event_at_utc` obligatorio, ISO-8601 UTC con `Z`.
3. En esta condicion no enviar `task_id` (backend resuelve la task `working` del usuario).

## 4) Respuesta de exito esperada

Status `200`:

```json
{
  "data": {
    "server_now_utc": "2026-03-07T18:42:10Z",
    "effective_event_at_utc": "2026-03-07T18:42:10Z",
    "active_focus_session": {
      "task_id": "12",
      "timer_mode": "stopwatch",
      "session_state": "paused",
      "last_paused_at_utc": "2026-03-07T18:42:10Z",
      "elapsed_seconds_total": 1543,
      "version": 13
    }
  }
}
```

Nota:
1. Backend normaliza timestamps de salida a precision de segundos.

## 5) Errores a manejar

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`
2. `409 FOCUS_RUNTIME_CONFLICT`
   - no hay task en `working`, o
   - la task activa no esta en modo `stopwatch`.
3. `409 TASK_VERSION_CONFLICT`
4. `422 VALIDATION_ERROR` (por ejemplo `event_at_utc` faltante o invalido)

Ejemplo `422`:

```json
{
  "message": "The given data was invalid.",
  "code": "VALIDATION_ERROR",
  "errors": {
    "event_at_utc": [
      "The event_at_utc field must be an ISO-8601 UTC timestamp ending in Z."
    ]
  }
}
```

## 6) Efectos backend (referencia)

1. `focus_tasks.state` pasa `working -> paused`.
2. Se actualiza `stopwatch_ended_at_utc` con `event_at_utc`.
3. Se incrementa `stopwatch_elapsed_seconds` y `total_tracked_seconds`.
4. Se incrementa `version`.
5. Se inserta snapshot en `focus_time_entries` (`stop_reason = "working_to_pause"`).
6. Se abre `idle_time_entries` con `started_at_utc = event_at_utc`.

## 7) Recomendacion de implementacion frontend

1. Al click en Pause, generar `event_at_utc = new Date().toISOString()`.
2. Enviar request inmediatamente con `expected_version` vigente.
3. Si `200`, actualizar estado local con la respuesta (`paused`, `version`, `elapsed_seconds_total`).
4. Si error, revertir estado optimista local y mostrar mensaje segun `code`.

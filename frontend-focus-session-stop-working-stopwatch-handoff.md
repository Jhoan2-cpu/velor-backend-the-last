# Handoff Frontend - Condicion 05 (Stop directo desde working en Stopwatch)

Fecha: 2026-03-08  
Alcance: solo `POST /api/v1/focus-sessions/stop` para task en `working + stopwatch`.

## 1) Cuando llamar este endpoint

Llamar cuando el usuario presiona **Stop** (icono cuadrado) sobre una task que esta en:
1. `state = working`
2. `active_mode = stopwatch`

No hacer flujo `pause -> stop` para este caso.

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
  "expected_version": 37,
  "event_at_utc": "2026-03-08T02:11:44.456Z",
  "stop_reason": "stopped"
}
```

Reglas:
1. `task_id` obligatorio.
2. `expected_version` obligatorio (control de concurrencia).
3. `event_at_utc` obligatorio, ISO-8601 UTC con `Z`.
4. `stop_reason` obligatorio y para esta condicion debe ser `stopped`.

## 4) Respuesta de exito esperada

Status `200`:

```json
{
  "data": {
    "server_now_utc": "2026-03-08T02:11:44Z",
    "effective_event_at_utc": "2026-03-08T02:11:44Z",
    "active_focus_session": null,
    "stopped_session_summary": {
      "task_id": "12",
      "timer_mode": "stopwatch",
      "elapsed_seconds_final": 1543,
      "stop_reason": "stopped"
    },
    "created_time_entry_id": "1102"
  }
}
```

Notas:
1. `timer_mode` vendra como `stopwatch`.
2. `elapsed_seconds_final` usa regla global de redondeo `780ms`:
   - `< 780ms` mantiene segundo
   - `>= 780ms` sube 1 segundo

## 5) Errores a manejar

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`
2. `404` si `task_id` no existe o no pertenece al usuario
3. `409 FOCUS_RUNTIME_CONFLICT` si la task no esta en `working + stopwatch`
4. `409 TASK_VERSION_CONFLICT` si `expected_version` no coincide
5. `422 VALIDATION_ERROR` si request invalido (`event_at_utc`, `stop_reason`, etc.)

## 6) Efectos backend (referencia)

1. `focus_tasks.state` pasa `working -> idle`.
2. `focus_tasks.active_mode` se mantiene en `stopwatch`.
3. Se crea **1 solo** snapshot en `focus_time_entries` con:
   - `mode_snapshot = stopwatch`
   - `started_at_utc = stopwatch_started_at_utc` del tramo activo
   - `ended_at_utc = event_at_utc`
   - `elapsed_seconds` segun redondeo `780ms`
   - `stop_reason = stopped`
4. Luego se limpia runtime stopwatch:
   - `stopwatch_elapsed_seconds = 0`
   - `stopwatch_started_at_utc = null`
   - `stopwatch_ended_at_utc = null`
5. `total_tracked_seconds` incrementa una sola vez (sin doble conteo).
6. `version` incrementa `+1`.
7. Manejo de idle:
   - se cierra idle abierto (si existe) con `ended_at_utc = event_at_utc` y `reason = stopped`,
   - se abre nuevo idle desde `event_at_utc` con `reason = stopped`.

## 7) Recomendacion de implementacion frontend

1. Al click en Stop (stopwatch en `working`), generar `event_at_utc = new Date().toISOString()`.
2. Enviar una sola request a `/focus-sessions/stop` con `stop_reason: "stopped"`.
3. Si `200`, actualizar UI local:
   - task en `idle`
   - cronometro visual en `00:00:00`
   - limpiar sesion activa
   - version nueva
4. Si error, revertir estado optimista y mostrar mensaje segun `code`.

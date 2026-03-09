# Handoff Frontend - Condicion 05 (Stop desde working en Timer)

Fecha: 2026-03-07  
Alcance: solo `POST /api/v1/focus-sessions/stop` para task en `working + timer`.

## 1) Cuando llamar este endpoint

Llamar cuando el usuario presiona **Stop** (icono cuadrado) sobre una task que esta en:
1. `state = working`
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
  "expected_version": 24,
  "event_at_utc": "2026-03-07T20:58:10.456Z",
  "stop_reason": "stopped"
}
```

Reglas:
1. `task_id` obligatorio y debe pertenecer al usuario autenticado.
2. `expected_version` obligatorio (control de concurrencia).
3. `event_at_utc` obligatorio, ISO-8601 UTC con `Z`.
4. `stop_reason` obligatorio y para esta condición debe ser `stopped`.

## 4) Respuesta de exito esperada

Status `200`:

```json
{
  "data": {
    "server_now_utc": "2026-03-07T20:58:10Z",
    "effective_event_at_utc": "2026-03-07T20:58:10Z",
    "active_focus_session": null,
    "stopped_session_summary": {
      "task_id": "12",
      "timer_mode": "timer",
      "elapsed_seconds_final": 317,
      "stop_reason": "stopped"
    },
    "created_time_entry_id": "955"
  }
}
```

Notas:
1. `effective_event_at_utc` es el tiempo enviado por frontend (normalizado a segundos).
2. `elapsed_seconds_final` en esta condición representa el tramo corrido: `floor(event_at_utc - timer_started_at_utc)`.

## 5) Errores a manejar

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`
2. `404` si `task_id` no existe o no pertenece al usuario
3. `409 FOCUS_RUNTIME_CONFLICT` si la task no esta en `working + timer` o falta `timer_started_at_utc`
4. `409 TASK_VERSION_CONFLICT` si `expected_version` no coincide
5. `422 VALIDATION_ERROR` si request invalido (`event_at_utc`, `stop_reason`, etc.)

## 6) Efectos backend (referencia)

1. `focus_tasks.state` pasa `working -> idle`.
2. `focus_tasks.active_mode` se mantiene en `timer`.
3. Se registra snapshot en `focus_time_entries` con:
4. `mode_snapshot = timer`.
5. `timer_target_snapshot_seconds = timer_initial_seconds`.
6. `started_at_utc = timer_started_at_utc` del tramo activo.
7. `ended_at_utc = event_at_utc`.
8. `elapsed_seconds = floor(event_at_utc - timer_started_at_utc)`.
9. `stop_reason = stopped`.
10. Luego se limpia runtime timer:
11. `timer_started_at_utc = null`.
12. `timer_ended_at_utc = null`.
13. `timer_remaining_seconds = timer_initial_seconds`.
14. `total_tracked_seconds` incrementa solo por ese tramo (sin doble conteo).
15. `version` incrementa `+1`.
16. Manejo de idle:
17. se cierra idle abierto (si existe) en `event_at_utc` con reason `stopped`.
18. se abre nuevo idle desde `event_at_utc` con reason `stopped`.

## 7) Recomendacion de implementacion frontend

1. Al click en Stop (timer en working), generar `event_at_utc = new Date().toISOString()`.
2. Enviar request inmediato con `task_id`, `expected_version`, `event_at_utc`, `stop_reason: "stopped"`.
3. Si `200`, actualizar UI local:
4. task en `idle`
5. timer visual reseteado al valor inicial
6. `version` nueva
7. Si error, revertir estado optimista y mostrar mensaje según `code`.

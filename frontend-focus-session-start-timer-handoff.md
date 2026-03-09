# Handoff Frontend - Condicion 01 (Play desde idle en Timer)

Fecha: 2026-03-07  
Alcance: solo `POST /api/v1/focus-sessions/start` para `idle -> working` en modo `timer`.

## 1) Cuando llamar este endpoint

Llamar cuando el usuario presiona **Play** y:
1. la task objetivo esta en `state = idle`
2. no hay otra task en `state = working`
3. el modo seleccionado es `timer`

## 2) Endpoint

`POST /api/v1/focus-sessions/start`

Headers:
1. `Authorization: Bearer <access_token>`
2. `Content-Type: application/json`
3. `Accept: application/json`

## 3) Request obligatorio

```json
{
  "task_id": "12",
  "timer_mode": "timer",
  "event_at_utc": "2026-03-07T19:40:15.123Z"
}
```

Reglas:
1. `task_id` obligatorio y debe pertenecer al usuario autenticado.
2. `timer_mode` obligatorio y debe ser `timer`.
3. `event_at_utc` obligatorio, ISO-8601 UTC con `Z`.
4. No enviar `target_seconds`; backend toma la duracion de la task (`timer_initial_seconds`).

## 4) Respuesta de exito esperada

Status `200`:

```json
{
  "data": {
    "server_now_utc": "2026-03-07T19:40:15Z",
    "effective_event_at_utc": "2026-03-07T19:40:15Z",
    "active_focus_session": {
      "task_id": "12",
      "timer_mode": "timer",
      "session_state": "working",
      "target_seconds": 1500,
      "last_resumed_at_utc": "2026-03-07T19:40:15Z",
      "elapsed_seconds_total": 0,
      "version": 21
    }
  }
}
```

Notas:
1. `effective_event_at_utc` es el tiempo de negocio enviado por frontend (normalizado a segundos).
2. `server_now_utc` es solo referencia/diagnostico.

## 5) Errores a manejar

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`
2. `404` si `task_id` no existe o no pertenece al usuario
3. `409 ACTIVE_SESSION_CONFLICT` si ya existe otra task en `working`
4. `409 FOCUS_RUNTIME_CONFLICT` si:
   - la task no esta en `idle`, o
   - `timer_initial_seconds <= 0` para iniciar en timer
5. `422 VALIDATION_ERROR` para request invalido (`event_at_utc`, `timer_mode`, etc.)

## 6) Efectos backend (referencia)

1. `focus_tasks.state` pasa `idle -> working`.
2. `focus_tasks.active_mode` pasa a `timer`.
3. `focus_tasks.timer_started_at_utc = event_at_utc`.
4. `focus_tasks.timer_ended_at_utc = null`.
5. `focus_tasks.timer_remaining_seconds` se inicializa con `timer_initial_seconds`.
6. `focus_tasks.version` incrementa `+1`.
7. Se cierra idle abierto (si existe) con `ended_at_utc = event_at_utc`.

## 7) Recomendacion de implementacion frontend

1. Al click en Play (timer), generar `event_at_utc = new Date().toISOString()`.
2. Enviar request inmediato con `task_id`, `timer_mode: "timer"`, `event_at_utc`.
3. Si `200`, actualizar estado local a `working` con `target_seconds` y `version` de respuesta.
4. Si error, revertir estado optimista y mostrar mensaje segun `code`.

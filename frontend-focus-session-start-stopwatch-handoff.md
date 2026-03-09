# Handoff Frontend - Condicion 01 (Play desde idle en Stopwatch)

Fecha: 2026-03-06  
Alcance: solo `POST /api/v1/focus-sessions/start` para `timer_mode=stopwatch`.

## 1) Cuándo llamar este endpoint

Llamar cuando el usuario presiona **Play** y:
1. La task seleccionada está en `state = idle`.
2. El modo activo en UI es `stopwatch`.
3. Se quiere iniciar sesión de foco usando el timestamp exacto del click en frontend.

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
  "timer_mode": "stopwatch",
  "event_at_utc": "2026-03-07T18:25:31.123Z"
}
```

Reglas:
1. `task_id` obligatorio.
2. `timer_mode` obligatorio y debe ser `stopwatch` (en esta condición).
3. `event_at_utc` obligatorio, formato ISO-8601 UTC con `Z`.
4. En `start` no se envía `expected_version`.

## 4) Respuesta de éxito esperada

Status `200`:

```json
{
  "data": {
    "server_now_utc": "2026-03-07T18:25:31Z",
    "effective_event_at_utc": "2026-03-07T18:25:31Z",
    "active_focus_session": {
      "task_id": "12",
      "timer_mode": "stopwatch",
      "session_state": "working",
      "last_resumed_at_utc": "2026-03-07T18:25:31Z",
      "version": 9
    }
  }
}
```

Notas:
1. Backend persiste el inicio con `event_at_utc`.
2. El backend normaliza timestamps de salida a precisión de segundos.

## 5) Errores a manejar en frontend

1. `401 TOKEN_INVALID` o `401 SESSION_REVOKED`:
   - intentar refresh una vez; si falla, logout local.
2. `409 ACTIVE_SESSION_CONFLICT`:
   - ya existe otra task en `working`.
3. `404`:
   - task no existe o no pertenece al usuario.
4. `422 VALIDATION_ERROR`:
   - payload inválido (por ejemplo `event_at_utc` ausente o mal formato).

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

## 6) Recomendación de implementación frontend

1. Al click en Play, generar `event_at_utc` con `new Date().toISOString()`.
2. Enviar request inmediatamente.
3. Si `200`, usar `active_focus_session.version` como versión actual.
4. Si error, revertir estado local optimista y mostrar mensaje según código.

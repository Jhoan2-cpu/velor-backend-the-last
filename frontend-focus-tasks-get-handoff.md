# Handoff Frontend - GET /api/v1/focus/tasks

Fecha: 2026-03-06  
Estado: endpoint actualizado para devolver todos los campos de `focus_tasks`.

## Endpoint

`GET /api/v1/focus/tasks`

Headers:
1. `Authorization: Bearer <access_token>`
2. `Accept: application/json`

Response `200`:

```json
{
  "data": [
    {
      "id": "12",
      "user_id": "1",
      "sort_order": 1,
      "name": "Programar la alarma para manana",
      "icon_tag": "briefcase",
      "color_tag": "#F9AB00",
      "alarm_time_local": "07:00",
      "active_mode": "timer",
      "state": "idle",
      "timer_initial_seconds": 4200,
      "timer_remaining_seconds": 4200,
      "timer_started_at_utc": null,
      "timer_ended_at_utc": null,
      "stopwatch_elapsed_seconds": 0,
      "stopwatch_started_at_utc": null,
      "stopwatch_ended_at_utc": null,
      "total_tracked_seconds": 0,
      "target_duration_seconds": 4200,
      "version": 1,
      "created_at": "2026-03-06T12:00:00Z",
      "updated_at": "2026-03-06T12:00:00Z"
    }
  ]
}
```

## Notas de tipos

1. IDs (`id`, `user_id`) llegan como `string`.
2. `sort_order`, segundos y `version` llegan como `number`.
3. Timestamps `*_at_utc`, `created_at`, `updated_at` llegan en ISO UTC o `null`.
4. `target_duration_seconds` es alias de `timer_initial_seconds` para compatibilidad frontend.

# Handoff Frontend - Timezone LATAM (America/Lima)

Fecha: 2026-03-07  
Alcance: estandar de zona horaria para frontend + contrato esperado con backend.

## 1) Objetivo

Unificar el calculo de "hoy" y la visualizacion de tiempos usando zona horaria LATAM.

Zona por defecto del producto:
1. `America/Lima`

## 2) Regla general

Frontend debe trabajar con estas reglas:
1. Generar timestamps de eventos en UTC con `new Date().toISOString()`.
2. Enviar `time_zone_name` cuando el endpoint lo soporte (ejemplo: `pause`).
3. Usar `America/Lima` como valor por defecto si no hay preferencia del usuario.

## 3) Contrato backend vigente

Backend ahora resuelve timezone efectiva asi:
1. `time_zone_name` del request (si viene).
2. `user.settings.time_zone_name` (si existe).
3. fallback final: `America/Lima`.

Aplica para:
1. `POST /api/v1/focus-sessions/pause` (bloque `daily_log_today`).
2. `GET /api/v1/app/bootstrap?include=daily_log` (bloque `daily_log`).

## 4) Payload recomendado desde frontend

### 4.1 Pause

`POST /api/v1/focus-sessions/pause`

```json
{
  "expected_version": 21,
  "event_at_utc": "2026-03-07T20:05:44.456Z",
  "time_zone_name": "America/Lima"
}
```

### 4.2 Register

`POST /api/v1/auth/register`

```json
{
  "display_name": "Usuario",
  "email": "usuario@correo.com",
  "password": "secret12345",
  "password_confirmation": "secret12345",
  "locale": "es",
  "time_zone_name": "America/Lima"
}
```

## 5) Como pintar fechas en frontend

Para "hoy" y cortes diarios:
1. Priorizar `date_local` y `time_zone_name` que devuelve backend.
2. No recalcular el dia local solo con UTC en frontend para evitar desfases.

Para mostrar hora local:
1. Convertir `started_at_utc` y `ended_at_utc` con `time_zone_name` de respuesta.

## 6) Checklist de implementacion frontend

1. Definir constante de fallback: `const DEFAULT_TIME_ZONE = "America/Lima"`.
2. En auth/register persistir preferencia de timezone del usuario.
3. En pause enviar siempre `time_zone_name`.
4. En bootstrap leer `data.daily_log.time_zone_name` y usarla para render.
5. Si backend responde otro timezone, usar ese valor en la UI de Daily Log.

## 7) Resultado esperado

1. Daily Log deja de "mover" entradas al dia anterior/siguiente por desfase.
2. Frontend y backend quedan alineados en el mismo corte diario.
3. La experiencia queda consistente para usuarios de LATAM.

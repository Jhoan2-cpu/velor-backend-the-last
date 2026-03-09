# Handoff Frontend - Modulo de Autenticacion Completo (JWT + Google OAuth)

Fecha: 2026-03-06  
Estado backend: implementado en Laravel, listo para integracion frontend.

## 1) Base de integracion

1. Base URL local backend: `http://localhost:8001`
2. Prefijo auth API: `/api/v1/auth`
3. Auth privada: `Authorization: Bearer <access_token>`
4. IDs en JSON: siempre `string`
5. Fechas: ISO-8601 UTC
6. CSRF: no requerido para este frontend (JWT-only)

## 2) Endpoints disponibles

1. `POST /api/v1/auth/register`
2. `POST /api/v1/auth/login` (rate limit: 10/min por IP+email)
3. `POST /api/v1/auth/refresh` (rate limit: 30/min por IP+refresh token)
4. `POST /api/v1/auth/logout` (privado)
5. `GET /api/v1/auth/me` (privado)
6. `GET /api/v1/auth/google/redirect?intent=login|register`
7. `GET /api/v1/auth/google/callback` (backend hace redirect al frontend)

## 3) Contratos API (request/response)

## 3.1 Register

`POST /api/v1/auth/register`

Request:

```json
{
  "display_name": "Anton Rivera",
  "email": "anton@velor.app",
  "password": "secret12345",
  "password_confirmation": "secret12345",
  "locale": "es",
  "time_zone_name": "America/Lima"
}
```

Response `201`:

```json
{
  "data": {
    "access_token": "jwt_access_token",
    "refresh_token": "jwt_refresh_token",
    "token_type": "Bearer",
    "expires_in": 900,
    "user": {
      "id": "12",
      "display_name": "Anton Rivera",
      "email": "anton@velor.app",
      "locale": "es"
    },
    "settings": {
      "locale": "es",
      "time_zone_name": "America/Lima"
    }
  }
}
```

## 3.2 Login

`POST /api/v1/auth/login`

Request:

```json
{
  "email": "anton@velor.app",
  "password": "secret12345"
}
```

Response `200`: misma estructura de `register`.

Error de negocio:
1. `401` + `code: "INVALID_CREDENTIALS"`

## 3.3 Refresh

`POST /api/v1/auth/refresh`

Request:

```json
{
  "refresh_token": "jwt_refresh_token"
}
```

Response `200`:

```json
{
  "data": {
    "access_token": "new_jwt_access_token",
    "refresh_token": "new_jwt_refresh_token",
    "token_type": "Bearer",
    "expires_in": 900
  }
}
```

Errores:
1. `401` + `code: "TOKEN_INVALID"`
2. `401` + `code: "SESSION_REVOKED"`

Nota: el refresh token rota. El anterior queda inválido.

## 3.4 Logout

`POST /api/v1/auth/logout`

Headers:
1. `Authorization: Bearer <access_token>`

Request opcional:

```json
{
  "refresh_token": "jwt_refresh_token"
}
```

Response `200`:

```json
{
  "message": "Logged out."
}
```

## 3.5 Me

`GET /api/v1/auth/me`

Headers:
1. `Authorization: Bearer <access_token>`

Response `200`:

```json
{
  "data": {
    "id": "12",
    "display_name": "Anton Rivera",
    "email": "anton@velor.app",
    "locale": "es",
    "settings": {
      "locale": "es",
      "time_zone_name": "America/Lima"
    }
  }
}
```

## 3.6 Google OAuth

Inicio:
1. `GET /api/v1/auth/google/redirect?intent=login`
2. `GET /api/v1/auth/google/redirect?intent=register`

Comportamiento:
1. Backend responde `302` a Google.
2. Google vuelve a `GET /api/v1/auth/google/callback`.
3. Backend redirige al frontend:
   - éxito: `FRONTEND_URL/auth/callback#access_token=...&refresh_token=...&token_type=Bearer&expires_in=900`
   - error: `FRONTEND_URL/login?auth_error=google`

Error backend posible si está mal configurado Google:
1. `500` + `code: "GOOGLE_OAUTH_NOT_CONFIGURED"` (en endpoint `google/redirect`)

## 4) Formato de errores

## 4.1 Validación (`422`)

```json
{
  "message": "The given data was invalid.",
  "code": "VALIDATION_ERROR",
  "errors": {
    "field_name": ["Validation message"]
  }
}
```

## 4.2 Auth/comando (`401`, `409`, etc.)

```json
{
  "message": "Human readable message",
  "code": "MACHINE_READABLE_CODE"
}
```

Codes principales de auth:
1. `VALIDATION_ERROR`
2. `INVALID_CREDENTIALS`
3. `TOKEN_INVALID`
4. `SESSION_REVOKED`
5. `GOOGLE_OAUTH_NOT_CONFIGURED`

## 5) Reglas funcionales importantes para frontend

1. El backend aplica **sesión única por usuario**.
2. Si otra sesión desplaza la actual, cualquier request privada puede devolver `401 SESSION_REVOKED`.
3. Debes intentar `refresh` solo una vez por request fallido (`401`).
4. Si refresh falla, limpiar sesión local y redirigir a login.
5. `logout` debe limpiar estado local siempre, incluso si la API falla.

## 6) Normalización obligatoria en frontend

## 6.1 Locale

Regla:
1. Si empieza con `es` -> `es`
2. Si empieza con `en` -> `en`
3. Otro -> `es`

Ejemplo:

```ts
export function normalizeLocale(): 'es' | 'en' {
  const lang = (navigator.languages?.[0] || navigator.language || '').toLowerCase();
  if (lang.startsWith('es')) return 'es';
  if (lang.startsWith('en')) return 'en';
  return 'es';
}
```

## 6.2 Time zone

```ts
export function detectTimeZone(): string {
  return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
}
```

## 7) Flujo recomendado de cliente

## 7.1 Arranque de app

1. Si hay tokens guardados, llamar `GET /auth/me`.
2. Si `me` da `401`, intentar `POST /auth/refresh`.
3. Si refresh da `200`, actualizar tokens y repetir `me`.
4. Si refresh falla, limpiar sesión y enviar a login.

## 7.2 Login/Register

1. Guardar `access_token` y `refresh_token`.
2. Cargar usuario actual desde respuesta o con `me`.

## 7.3 Interceptor HTTP

1. Adjuntar `Authorization: Bearer <access_token>` en rutas privadas.
2. Ante `401`, intentar refresh una sola vez y reintentar la request original.
3. Evitar loops infinitos de refresh.

## 8) Google OAuth en frontend

## 8.1 Botón “Continuar con Google”

1. Redirigir navegador a:
   - `/api/v1/auth/google/redirect?intent=login` o
   - `/api/v1/auth/google/redirect?intent=register`

## 8.2 Pantalla `/auth/callback`

1. Leer fragment (`window.location.hash`) y extraer:
   - `access_token`
   - `refresh_token`
   - `token_type`
   - `expires_in`
2. Guardar tokens.
3. Limpiar hash de URL.
4. Llamar `me` y redirigir a app.

## 8.3 Error OAuth

1. Si llegas a `/login?auth_error=google`, mostrar mensaje amigable y opción de reintento.

## 9) Checklist QA frontend

1. Register exitoso crea sesión y navega al home.
2. Login inválido muestra mensaje claro.
3. Access vencido + refresh válido recupera sesión automáticamente.
4. Refresh viejo (rotado) provoca logout.
5. `SESSION_REVOKED` obliga relogin.
6. Google OAuth éxito aterriza en `/auth/callback` y autentica.
7. Google OAuth error aterriza en `/login?auth_error=google`.

## 10) Variables frontend sugeridas

1. `VITE_API_BASE_URL=http://localhost:8001`
2. `VITE_APP_ENV=local`

Si cambian host/puerto, ajustar también backend (`APP_URL`, `FRONTEND_URL`, `GOOGLE_REDIRECT_URI`).

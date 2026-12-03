# Checklist de validación en staging — ola de remediación 2026-12-03

**Rama:** `main` (commits locales desde `c5e6b9e`; ver `git log --oneline c5e6b9e..HEAD`).  
**Alcance:** OIDC ES384/Logto, CSRF cross-site, cookies híbridas, KYC, rate limits, auditoría, roles PostgreSQL y CI.  
**Regla:** nada de esto se ejecuta en producción hasta que todas las casillas críticas estén en ✅ y exista rollback probado. La línea base de controles ya validada está en `docs/runbooks/staging-validation-checklist-2026-11-12.md`.

## 0. Precondiciones (antes de desplegar)

- [ ] Staging aislado con BD propia, cuentas de prueba, Logto tenant de prueba y directorio KYC privado distinto a producción.
- [ ] Backup consistente de PostgreSQL y del volumen `sederg_private_data` **restaurado con éxito** en entorno temporal.
- [ ] SHA/commit actual y copia cifrada del `.env` guardados sin exponer valores en logs ni tickets.
- [ ] `SEDERG_AUTH_MODE=hybrid`, `SEDERG_PUBLIC_DEPLOYMENT=1`, `SEDERG_DEBUG=0`.
- [ ] `SEDERG_ALLOW_DEV_HEADER_AUTH` ausente o `0`; `SEDERG_COOKIE_KEY` fuerte y distinta a `local-development-only`.
- [ ] `SEDERG_TRUSTED_PROXIES` con el CIDR real del proxy/Caddy (no `0.0.0.0/0`).
- [ ] `SEDERG_OIDC_ISSUER`, `SEDERG_OIDC_AUDIENCE`, `SEDERG_OIDC_CLIENT_ID`, `SEDERG_OIDC_CLIENT_SECRET`, `SEDERG_OIDC_JWKS_URI`, `SEDERG_OIDC_REDIRECT_URI` correctos para el tenant de staging.
- [ ] `SEDERG_CORS_ORIGINS` solo con el origen exacto del frontend staging; `Access-Control-Allow-Origin` nunca `*`.
- [ ] `SEDERG_REDIS_HOST` configurado si se quiere probar rate limit distribuido; si no, documentar que se usa FileCache.
- [ ] `SEDERG_CLAMD_HOST` apuntando a ClamAV de staging; `YOOKASSA_ENVIRONMENT=sandbox`.
- [ ] Secretos compartidos por texto rotados fuera del repo (cliente OIDC y contraseña admin de evaluación).

**Comandos de puerta previa (todos deben pasar):**

```bash
bash scripts/check-deploy-security.sh
cd backend && composer audit --no-interaction && php vendor/bin/phpunit -c phpunit.xml
cd ../../frontend && npm audit --omit=dev && npm test && npm run build
```

## 1. Orden de despliegue

1. [ ] Desplegar **API** primero (mantiene compatibilidad: `/api/v1/auth/csrf` ya existe en la versión anterior).
2. [ ] Verificar `/health` y smoke de API antes de tocar el frontend.
3. [ ] Desplegar **frontend** con `VITE_API_BASE_URL=<API staging>` y `VITE_AUTH_MODE=hybrid` (OAuth/Google como segundo método; login tradicional visible).
4. [ ] Confirmar que el build nuevo trae `GET /api/v1/auth/csrf` en el bundle (no lectura de `document.cookie`).

## 2. Salud, discovery y configuración

| Verificación | Esperado |
|---|---|
| `GET /health` | `200`, `{"status":"ok"}` |
| `GET <issuer>/.well-known/openid-configuration` | `id_token_signing_alg_values_supported` contiene `ES384` |
| `GET <jwks>` | clave `EC`/`P-384`, `use=sig`, `kid` presente |
| `GET /api/v1/auth/oidc/start` desde navegador | `302` a Logto con `response_type=code`, `code_challenge_method=S256`, `state`, `nonce`, `redirect_uri` exacto |
| Replay del mismo `state` en `/callback` | redirección a `?auth_error=oidc_state`, nunca segunda sesión |
| `X-User-Public-Id` en público | `403` |
| CORS preflight con `X-CSRF-Token` | `Access-Control-Allow-Credentials: true`, origen exacto reflejado, `Vary: Origin` |
| Origen no permitido | sin `Access-Control-Allow-Origin` |

**Smoke automatizado de solo lectura** (no inicia sesión ni envía mutaciones):

```bash
API_BASE=https://<api-staging> \
FRONTEND_ORIGIN=https://<frontend-staging> \
ISSUER=https://<tenant-oidc>/oidc \
bash scripts/staging-smoke.sh
```

Debe terminar con `0 FAIL`. Valida health, `/auth/csrf`, CORS/preflight, discovery ES384, `/oidc/start` con PKCE y rechazo de `X-User-Public-Id`.

## 3. Autenticación híbrida

### Login tradicional
- [ ] Desde el origen del frontend staging, login con usuario de prueba activo/verificado → `200`.
- [ ] Respuesta incluye `Set-Cookie` para `sederg_local_session` con `HttpOnly; Secure; SameSite=None` (cross-site) y `sederg_csrf` con `Secure; SameSite=None`.
- [ ] `GET /api/v1/auth/me` con cookies → `200` con el `public_id` correcto.
- [ ] `POST /api/v1/auth/logout` → `200` y cookies expiradas (`Max-Age=0`).
- [ ] Tras logout, `/me` → `401/403`.

### Logto / Google (OIDC BFF)
- [ ] Usuario administrador vinculado (`oidc_subject` mapeado) completa login → dashboard admin, rol correcto.
- [ ] Usuario cliente vinculado completa login → datos propios, sin acceso a endpoints admin.
- [ ] Usuario no provisionado → redirección a `?auth_error=oidc_not_provisioned`, sin crear usuario ni elevar rol.
- [ ] El conector Google de Logto (si habilitado en staging) redirige y mantiene el mismo `sub` de Logto; **no** se infiere identidad ni rol desde el correo.
- [ ] Token ES384 válido → callback crea sesión; token con firma alterada, `iss`/`aud`/`nonce`/`kid` incorrectos o expirado → rechazo (`403` o `auth_error`), sin 5xx.

### 2FA y recuperación
- [ ] Challenge 2FA se consume una sola vez; replay → `403`.
- [ ] Código de recuperación nuevo (16 hex, formato `XXXX-XXXX-XXXX-XXXX`) funciona y se elimina del listado tras uso.
- [ ] Código legacy de 10 caracteres (si existe en staging) sigue funcionando.
- [ ] Dos solicitudes concurrentes con el mismo challenge → solo una crea sesión.

## 4. CSRF cross-site (bloqueante para escrituras)

- [ ] `GET /api/v1/auth/csrf` con `credentials: include` desde el SPA staging → `200` y `csrf_token` de 64 hex.
- [ ] Mutación autenticada (perfil, beneficiario, remesa sandbox, KYC upload, logout) con `X-CSRF-Token` válido → éxito.
- [ ] Misma mutación sin token → `403`.
- [ ] Misma mutación con token de otra sesión → `403`.
- [ ] Misma mutación con `Origin` no permitido → `403`, aunque el token sea válido.
- [ ] El SPA no intenta leer `sederg_csrf` desde `document.cookie` del dominio API.
- [ ] Con cookies de terceros bloqueadas, documentar el comportamiento real (redirect/error controlado, no pérdida de integridad).

## 5. Rate limiting y confianza de proxy

- [ ] Repetir login, OIDC start, OIDC callback y verificación 2FA por encima del umbral → `429` con `Retry-After`.
- [ ] Verificar que la IP usada por `Yii::$app->request->userIP` es la del cliente de prueba, no la de Caddy (confirmar `SEDERG_TRUSTED_PROXIES`).
- [ ] Con Redis configurado, reiniciar/recrear backend y comprobar que los contadores persisten (almacén compartido).
- [ ] Sin Redis, confirmar que se usa FileCache y documentar la limitación multi-réplica.

## 6. KYC, pagos y auditoría

- [ ] Imagen PNG con dimensión manipulada >10000px o >25MP → `422` antes de GD decode (sin consumo excesivo de memoria).
- [ ] Imagen válida JPEG/PNG → saneada (EXIF eliminado) y aceptada.
- [ ] PDF con `/JavaScript`, `/Launch`, `/EmbeddedFiles` → saneado; archivo marcado malware por ClamAV → rechazado.
- [ ] Cotización/remesa/fondeo solo sandbox; ningún pago real.
- [ ] Nuevas entradas en `audit_logs` tienen `previous_hash` y `hash_chain`; `(new AuditLog($db))->verifyIntegrity()` → `true` con datos nuevos.
- [ ] Inserciones concurrentes de auditoría no rompen la cadena.
- [ ] Filas históricas anteriores a la hash-chain: documentar si se hará backfill o se aceptarán como excepción (no bloquear el deploy por ellas si están fuera del alcance).

## 7. PostgreSQL least privilege (si se ensaya en staging)

- [ ] Aplicar `deploy/postgres-least-privilege.sql` en staging con backup previo.
- [ ] `SELECT rolname, rolsuper, rolcreatedb, rolcreaterole FROM pg_roles WHERE rolname='sederg_runtime';` → todo `false`.
- [ ] Migraciones ejecutadas con rol migrador; app/workers con rol runtime.
- [ ] Registro, login, KYC, remesa sandbox y callbacks funcionan con el rol runtime.
- [ ] Rollback probado: volver al usuario anterior sin pérdida de datos.

## 8. Matriz de navegadores

- [ ] Chromium, Firefox y WebKit: login tradicional, login Logto/Google, `/me`, perfil, beneficiarios, remesa sandbox, KYC, logout.
- [ ] Petición CSRF inválida rechazada en los tres navegadores.
- [ ] Sin redirecciones de error, pantallas en blanco ni 5xx.

## 9. Criterios de no-regresión / rollback

Detener y revertir (commit/env anteriores; restaurar backup si hubo cambio de datos incompatible) si ocurre cualquiera de:

- [ ] OIDC ES384 real falla o produce 5xx.
- [ ] Login tradicional, `/me` o logout dejan de funcionar.
- [ ] Mutaciones con CSRF válido devuelven `403`.
- [ ] Pagos sandbox, KYC o roles admin dejan de funcionar.
- [ ] `429` global por IP de proxy mal configurada.
- [ ] Cadena de auditoría rota por las escrituras nuevas.

**No** desactivar CSRF, ampliar CORS a `*` ni habilitar `SEDERG_ALLOW_DEV_HEADER_AUTH` para sostener el servicio.

## 10. Firmado

- [ ] Staging aprobado por: ____________________  Fecha: __________
- [ ] Responsable de seguridad: ____________________  Fecha: __________
- [ ] Ventana de producción propuesta: ____________________  Rollback verificado: [ ]

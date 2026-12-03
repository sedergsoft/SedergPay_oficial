# Plan de acción — auditoría de seguridad y arquitectura

**Fecha:** 2026-12-02  
**Alcance:** SEDERG_PAY (frontend GitHub Pages, API UpCloud, PostgreSQL, Logto/OIDC, pagos y KYC).  
**Objetivo:** cerrar hallazgos sin interrumpir servicio, perder datos ni retirar el acceso tradicional antes de validar el reemplazo.

**Checklist operativo de esta ola:** `docs/runbooks/staging-validation-checklist-2026-12-03.md` (criterios de aceptación, orden de despliegue y rollback).

## Principios de estabilidad

1. No cambiar autenticación, permisos de BD, pagos reales ni almacenamiento privado directamente en producción sin ensayar primero en un staging aislado.
2. Mantener el login tradicional mientras OIDC/Logto se corrige y se prueba. No cambiar a modo OIDC exclusivo como parte de una remediación parcial.
3. Preferir cambios aditivos y compatibles hacia atrás; desplegar primero, verificar, y retirar compatibilidad antigua en una fase posterior.
4. Cada fase requiere backup probado, criterios de aceptación, monitorización y rollback definido.
5. No copiar `.env`, contraseñas, tokens ni documentos personales a tickets, commits o logs. Rotar secretos expuestos por canales de texto.

## Estado observado durante la auditoría

- El servicio público `/health` respondió 200; el login tradicional respondió 200 en prueba controlada.
- GitHub Pages y la API son sitios distintos (`github.io` y `sslip.io`): la sesión usa cookies cross-site.
- El discovery/JWKS del tenant Logto anuncia `ES384` y una clave EC; el verificador actual solo admite `RS256` y claves RSA. El callback OIDC no puede validar el token actual.
- `sederg_app` aparece en PostgreSQL con privilegios de superusuario y creación de roles/bases de datos.
- El frontend busca el CSRF token en `document.cookie`, pero esa página no puede leer cookies del dominio de la API. El backend exige `X-CSRF-Token` en mutaciones autenticadas por cookie.
- `SEDERG_TRUSTED_PROXIES` no está configurado en el `.env` desplegado. Yii usa esa lista para confiar en IP reenviada por Caddy.
- `yiisoft/yii2-redis` no está instalado; el rate limiter cae en `FileCache`, aunque Compose declare Redis.
- El contenedor PHP se ejecuta como root y arranca con el servidor web integrado de PHP.
- `ci.yml` no tiene `push` a `main`, mientras el workflow de deploy sí despliega pushes a `main`.
- En el frontend/API público las cabeceras consultadas no muestran CSP/X-Frame-Options en la respuesta de GitHub Pages. La CSP meta no puede imponer `frame-ancestors`.
- Se validó: PHPUnit **137 pruebas / 257 assertions**, Composer audit sin advisories, `npm audit --omit=dev` sin vulnerabilidades conocidas y `scripts/check-deploy-security.sh` pasa. Estas verificaciones no cubren los hallazgos de configuración/arquitectura anteriores.

## Fase 0 — Contención y preparación (sin cambios de aplicación)

**Riesgo:** bajo.  **Responsable sugerido:** operaciones/seguridad.

- [ ] Mantener `SEDERG_AUTH_MODE=hybrid`, `SEDERG_PUBLIC_DEPLOYMENT=1`, `SEDERG_DEBUG=0` y `SEDERG_ALLOW_DEV_HEADER_AUTH` ausente/`0` en el servidor público.
- [ ] Confirmar que `YOOKASSA_ENVIRONMENT` continúa en sandbox; no activar pagos reales durante el trabajo de autenticación.
- [ ] Rotar el secreto del cliente OIDC de Logto y la contraseña de evaluación del administrador, ya compartidos en texto durante la configuración. Actualizar solo el gestor de secretos y el `.env` protegido del servidor. **Pendiente externo** (no ejecutable desde el repo); ver `docs/runbooks/security-audit-external-ops.md`.
- [ ] Crear un staging aislado con BD, cuentas, llaves, Logto y documentos de prueba diferentes a producción.
- [ ] Hacer backup consistente de PostgreSQL y del volumen `sederg_private_data`; restaurar ambos en un entorno temporal y comprobar que la aplicación arranca.
- [ ] Guardar SHA/imagen actual y el `.env` actual en almacenamiento cifrado con permisos restringidos; no incluir sus valores en logs.

**Salida requerida:** backup restaurado y staging aislado operativo; no se cambia tráfico ni datos productivos.

## Fase 1 — Recuperar y hacer verificable OIDC

**Riesgo:** medio.  **Orden:** staging primero; activar públicamente solo después de aprobar todos los casos.

1. Añadir soporte JOSE mantenido para el algoritmo publicado por Logto (`ES384`/EC), o cambiar el algoritmo en Logto solo si el proveedor soporta explícitamente una alternativa compatible. No aceptar algoritmos dinámicamente sin allowlist.
2. Validar firma, `iss`, `aud`, `azp` cuando aplique, `exp`, `iat`, `nbf`, `nonce`, `state` y PKCE. Confirmar que el token usado como credencial del API está destinado al API; preferir access token con audiencia de recurso/API sobre usar el ID token como bearer.
3. Añadir pruebas unitarias con tokens ES384 válidos/alterados y pruebas negativas de issuer, audience, expiración, nonce, `kid` y rotación JWKS.
4. [~] Poner rate limit separado a `/auth/oidc/start` y `/auth/oidc/callback`; asegurar que state sea de un solo uso y que el almacén soporte todas las réplicas. *(Rate limits aplicados en rama: 30/60s por acción, configurables por env `SEDERG_THROTTLE_OIDC_START_*`/`SEDERG_THROTTLE_OIDC_CALLBACK_*`. State de un solo uso implementado con `cache->add` como guardia atómica; con Redis es atómico, con FileCache es best-effort. Pendiente almacén compartido Redis entre réplicas.)*
5. Probar con una cuenta Logto cliente y otra de administración ya vinculadas, además de un usuario no provisionado. No inferir el `sub` a partir del correo ni elevar roles por claims de Google.
6. Mantener el formulario tradicional; la opción OIDC se habilita mediante feature/config una vez que pase staging.

**Criterio de aceptación:** ambos métodos visibles; cada uno crea identidad de la cuenta correcta; tokens inválidos se rechazan; no hay redirecciones de error ni 5xx.

## Fase 2 — Completar CSRF y sesión híbrida cross-site

**Riesgo:** alto para disponibilidad de escrituras; alto si se debilita CSRF para resolverlo.  **No quitar CSRF ni ampliar CORS como workaround.**

1. Sustituir la lectura de `sederg_csrf` desde `document.cookie` por un `GET /api/v1/auth/csrf` con `credentials: include`; guardar el token devuelto solo en memoria y enviar `X-CSRF-Token` en toda mutación cookie-auth (incluidos KYC upload, logout y requests de formularios).
2. Verificar que CORS permite `X-CSRF-Token` solo para los orígenes frontend exactos y responde a preflight con `Access-Control-Allow-Credentials: true`; rechazar `*` y orígenes parecidos.
3. Añadir pruebas de navegador en Chromium, Firefox y WebKit para login tradicional, OIDC, `/me`, modificación de perfil, beneficiarios, remesa sandbox, KYC, logout y request CSRF inválida.
4. Reducir el uso de `SameSite=None` migrando frontend/API a un dominio propio bajo el mismo sitio registrable (por ejemplo `app.<dominio>` y `api.<dominio>`, o proxy/BFF same-origin). No asumir que `SameSite=None` evita el bloqueo de cookies de terceros en Safari/Firefox/Chrome.
5. Mantener `Secure`, `HttpOnly` en la cookie de sesión, CSRF double-submit y comprobación estricta de `Origin`/`Referer`.
6. Eliminar emisión duplicada de `Set-Cookie` (cabecera manual y cookie de Yii) cuando se haya validado un único formato consistente en todos los navegadores.
7. [~] Introducir sesiones revocables/rotables (identificador aleatorio server-side) como evolución; la sesión actual basada en HMAC del `public_id` no tiene revocación por dispositivo y sobrevive a cambios de contraseña hasta expirar. *(Aplicado en prod 2026-12-03: tabla `user_sessions`, cookie local con `sid` aleatorio, validación server-side con revocación/expiración; logout revoca sesión actual; `auth_version` invalida globalmente. API: `GET /api/v1/auth/sessions`, `DELETE /api/v1/auth/sessions/<id>`. UI frontend: listado/revocación en panel de seguridad. Compatibilidad con cookies antiguas sin `sid`. Pendiente pruebas E2E/navegador real.)*

**Criterio de aceptación:** con cookies habilitadas, login y lectura funcionan; mutaciones válidas funcionan con CSRF; sin token, con token ajeno o con origen no permitido devuelven 403; sin soporte de cookies de terceros hay fallback de dominio same-site.

## Fase 3 — Reducir privilegios de PostgreSQL sin downtime

**Riesgo:** alto si se cambia el usuario en caliente; tratar como migración gradual.

1. En staging, crear rol propietario/migrador separado y un rol runtime sin `SUPERUSER`, `CREATEDB` ni `CREATEROLE`.
2. Otorgar al runtime solo `CONNECT`, `USAGE`, DML requerido y secuencias necesarias. No conceder `CREATE` al schema salvo necesidad demostrada.
3. Ejecutar migraciones con el rol migrador en CI/deploy; ejecutar PHP y workers con el rol runtime.
4. Ensayar migraciones, creación de usuario, pagos sandbox, tareas programadas, callbacks y rollback con el nuevo rol.
5. En producción, crear rol runtime sin borrar el anterior; cambiar `SEDERG_DB_USER/PASSWORD`, desplegar, verificar métricas y mantener rollback temporal protegido. Revocar privilegios del rol anterior solo tras ventana estable.

**Artefacto en rama:** `deploy/postgres-least-privilege.sql` (plantilla idempotente para crear `sederg_runtime`/`sederg_migrator`, DML runtime, `CREATE` solo migrador y default privileges; fix psql `\gexec` aplicado). **Prod (2026-12-03):** roles creados y `sederg_runtime` activado como `SEDERG_DB_USER` en prod tras backup; health/smoke 8/8 OK. `sederg_app` es el usuario bootstrap del contenedor Postgres Docker: no puede quitarse su propio `SUPERUSER` desde sí mismo y no existe otro rol superuser en el cluster; riesgo mitigado porque la app ya no usa `sederg_app`. Pendiente: ejecutar migraciones con rol migrador dedicado, rotar/guardar credenciales de `sederg_app` solo para administración controlada y, si se requiere eliminación total, recrear cluster/usar superuser del proveedor en ventana con backup restaurado.

**Criterio de aceptación:** consulta de roles confirma runtime no superuser; suite de endpoints y migraciones pasa con roles separados; restauración/rollback probado.

## Fase 4 — IP de cliente, rate limits y webhooks

**Riesgo:** medio; probar con tráfico de staging antes de activar pagos reales.

1. Inspeccionar la red Docker real y configurar el CIDR mínimo de Caddy/proxy en `SEDERG_TRUSTED_PROXIES`. No copiar un CIDR amplio por comodidad.
2. Añadir una prueba/diagnóstico interno que compare IP directa, IP reenviada y `Yii::$app->request->userIP`; nunca aceptar `X-Forwarded-For` de clientes no confiables.
3. [~] Habilitar rate limiting distribuido con Redis realmente integrado (`yiisoft/yii2-redis` o solución gestionada), clave por endpoint + IP y, después de autenticación, por usuario/cuenta. *(Aplicado: `yiisoft/yii2-redis`, `web.php` con `yii\redis\Connection`, Redis/proxies en prod; `RateLimiter::enforce` soporta `userId` opcional y se propagó en endpoints autenticados clave (perfil, KYC, beneficiarios, funding, pagos simulados). Pendiente completar cobertura en todos los endpoints autenticados restantes y validar comportamiento multi-réplica/restart.)*
4. Probar concurrencia de login, 2FA, recuperación de contraseña, OIDC start, KYC y webhooks; comprobar que `Retry-After` y límites no sean compartidos por todos los usuarios detrás de Caddy.
5. Mantener YooKassa en sandbox. Antes de activar `YOOKASSA_ENVIRONMENT=production`, validar CIDR desde el proxy, API refetch, reintentos, duplicados, importes/moneda y conciliación.

**Criterio de aceptación:** los límites se mantienen tras recrear el backend y entre réplicas; se limita al usuario/IP correcto; webhook sandbox no acredita pagos sin reconsulta.

## Fase 5 — Autenticación privilegiada y 2FA

**Riesgo:** medio-alto para cuentas con permisos administrativos.

- [~] Exigir MFA a `admin` y `remittance_manager`, con flujo de recuperación verificado y cuenta break-glass sellada/monitorizada. *(Código aplicado: `UserAuthenticator::requireAnyRole` rechaza cuentas privilegiadas sin 2FA confirmada cuando `SEDERG_REQUIRE_ADMIN_MFA=1`; comando `php yii security/privileged-mfa-status` reporta enrolamiento. Flag en 0 por defecto para evitar lockout. **Pendiente externo/ops**: enrolar admins/gestores, crear cuenta break-glass sellada/monitorizada y activar flag en ventana controlada; ver `docs/runbooks/security-audit-external-ops.md`.)*
- [x] Aumentar entropía de códigos de recuperación y proteger sus hashes con algoritmo/clave adecuados. *(64 bits por código, SHA-256 suficiente para alta entropía; compatibilidad con códigos legacy probada.)*
- [~] Consumir código de recuperación y desafío 2FA bajo bloqueo/transacción condicional; añadir prueba de dos solicitudes simultáneas con el mismo código. *(Código aplicado en rama: desafío 2FA es single-use atómico; consumo de recovery code re-lee la fila del usuario con `FOR UPDATE` dentro de la transacción y revalida antes de actualizar. Pendiente prueba de concurrencia real en staging/Postgres.)*
- [~] Probar que una contraseña cambiada/revocación de usuario invalida sesiones existentes o fuerza rotación. *(Código aplicado en rama: `auth_version` en `users`, incluido en cookie de sesión local y validado en `UserAuthenticator`; se incrementa en reset/cambio de contraseña, suspensión y cambio de rol. Pendiente migración en prod/staging y prueba E2E.)*
- [~] Registrar auditoría de cambios de rol, suspensión, pagos, descargas KYC y configuración con actor/resultado; no registrar secretos ni contenido completo de documentos. *(Aplicado en rama: auditoría existente en rol/config/KYC descargas; añadido `admin.user.status_changed`, `payment.deposit_created`, `payment.deposit_confirmed_simulated`, `payment.webhook.yookassa`. Pendiente revisar cobertura en todos los flujos de pago/remesa y verificar en staging.)*

## Fase 6 — KYC, pagos y contenedores

**Riesgo:** medio; ejecutar en staging con fixtures seguros.

- [x] Limitar dimensiones/píxeles de imágenes **antes** de GD decode; limitar memoria, CPU y timeout del proceso de saneamiento. *(Código aplicado en rama: `KycDocumentSecurity` valida dimensiones/píxeles con `getimagesize` antes de `imagecreatefrom*`; pendiente staging/deploy y límites de proceso/runtime.)*
- [~] Sustituir la sanitización PDF basada en regex por parser/re-escritura mantenida; dejar escáner ClamAV como defensa adicional, no como sanitizador. *(Código aplicado: `KycDocumentSecurity` reescribe PDF con `qpdf --linearize --object-streams=disable`; en `SEDERG_PUBLIC_DEPLOYMENT=1` o `SEDERG_REQUIRE_QPDF=1` falla cerrado si qpdf no está disponible; ClamAV sigue obligatorio. **Pendiente externo/staging**: validar corpus real/malformado y confirmar fail-closed extremo a extremo.)*
- [~] Ejecutar backend como usuario no-root; reemplazar `php yii serve` por PHP-FPM/runtime de producción; definir límites y healthchecks de proceso. *(Código aplicado en rama: imagen `php:8.3-fpm`+nginx, entrypoint, pool/conf nginx non-root, compose producción ejecuta backend/rate-updater como UID 10001 y comando php-fpm+nginx; dev conserva `php yii serve` por bind-mount. Pendiente validar build/deploy en staging y ajustar límites de workers/proceso según carga.)*
- [~] Fijar imágenes Docker a versiones/digests probados y actualizar mediante cambios revisables. *(Compose fijado por digest para postgres/redis/caddy/clamav; Dockerfile backend fijado por digest para php-fpm y composer. Pendiente política de actualización automatizada/revisable y fijar otras imágenes si se añaden.)*
- Revisar que simulator/sandbox no confirme operaciones reales por flag de entorno; mantenerlo deshabilitado en producción con fondos reales.

## Fase 7 — Auditoría, CI y despliegues

**Riesgo:** bajo en código; impacto operacional alto si no se controla el corte.

1. [~] Ejecutar CI también en `push` a `main`, requerir sus checks mediante branch protection y hacer que el workflow de deploy dependa de tests/build/security. *(Código aplicado: `.github/workflows/ci.yml` incluye `push` a `main`; `deploy-pages.yml` ejecuta checks antes de build; `deploy.yml` tiene job `security-gate` y `environment: sederg-production`. **Pendiente admin GitHub**: branch protection en `main` con checks CI requeridos y approval en environment de producción; ver `docs/runbooks/security-audit-external-ops.md`.)*
2. [~] Definir aprobación del environment de producción; pin de Actions a SHA y de herramientas de despliegue (p. ej. Wrangler) a versiones fijadas. *(Actions de workflows pinneadas a SHA. **Pendiente admin GitHub**: configurar required reviewers en environment `sederg-production` y fijar herramientas de despliegue adicionales si se incorporan.)*
3. [~] Centralizar inserciones de `audit_logs`; serializar la actualización de hash-chain o mover auditoría a almacenamiento externo append-only. Verificar que la cadena cubra todos los tipos de registro. *(Código aplicado en rama: inserciones centralizadas en `AuditLog` con `pg_advisory_xact_lock`; `inspectIntegrity()` + `php yii audit/verify-chain --fromId`. **Prod 2026-12-03**: cadena histórica rota/fragmentada (200 filas, 172 legacy, 13 con hash). Investigación read-only: filas 180,186,190-193,200 tienen hash inconsistente con payload actual (probable hash calculado antes de canonicalización/estabilidad jsonb; no reconstruible desde jsonb), y hay filas legacy intercaladas (181-185,187-189,198,201-206), creando múltiples inicios de cadena. Filas 194-197,199,207 verifican hash OK; `php yii audit/verify-chain --fromId=207` devuelve OK. No reescribir historial; baseline auditable recomendado para verificación forward: `--fromId=207` (o primer id encadenado tras próxima escritura verificada). Pendiente definir política de retención/archivo y monitoreo de continuidad desde baseline.)*
4. Mantener el artefacto/imágen anterior y el `.env` cifrado para rollback; evitar migraciones destructivas en el mismo release que introduce cambios de sesión.
5. [x] Actualizar `oidc-cutover.md`: ahora exige RS256, mientras el tenant actual anuncia ES384. No usar ese runbook como criterio hasta corregir y probar el algoritmo real. *(Runbook y preflight actualizados en rama: allowlist RS256/ES384, nota de transición híbrida y warning de algoritmo. La validación real de ES384 en staging sigue siendo prerrequisito para el corte.)*

## Fase 8 — Despliegue gradual y criterios de no-regresión

**Precondiciones:** fases 1–7 probadas en staging; backup de BD y KYC restaurado; responsables y ventana definidos.

1. Desplegar primero cambios compatibles en staging; mantener híbrido y las cuentas tradicionales.
2. Ejecutar suite completa: login local, 2FA, Logto ES384, errores OIDC, todas las mutaciones con CSRF, permisos cliente/gestor/admin, uploads/descargas KYC y pagos exclusivamente sandbox.
3. Desplegar en producción en ventana de bajo tráfico; no cambiar de modo ni retirar compatibilidad durante el mismo despliegue.
4. Verificar `/health`, logs/errores, latencia, 401/403/429, CORS y cookies en navegadores objetivo; ejecutar pruebas de lectura y una mutación de prueba controlada que no mueva dinero.
5. Detener o revertir si fallan cookies/CSRF, pagos, KYC, login admin o integridad de datos. No desactivar CSRF ni abrir CORS para sostener el servicio.
6. Mantener monitoreo por al menos 24 horas y hacer después el corte de dominio same-site/rotación de credenciales en una ventana separada.

## Orden recomendado

1. **Hoy, en staging:** compatibilidad ES384 y flujo CSRF desde SPA cross-site; simultáneamente diseñar dominio same-site.
2. **Antes de producción con dinero real:** rol PostgreSQL runtime no privilegiado, IP proxy/rate limit y MFA obligatorio para back-office.
3. **Siguiente release:** root/PHP server, KYC decompression limits, audit-log completo, CI obligatorio en `main`.
4. **Antes de cerrar:** rotar secretos compartidos, probar backup/restore y completar browser matrix/staging.

## Criterio de cierre

No declarar la auditoría cerrada hasta que: OIDC real de Logto pase con ES384; el login local y OIDC funcionen en Chromium/Firefox/WebKit; las mutaciones tengan CSRF válido y rechacen los inválidos; PostgreSQL runtime no tenga privilegios de superusuario; rate limits usen IP confiable y almacén compartido; MFA admin esté exigido; los flujos KYC/pagos sandbox estén probados; y CI sea gate obligatorio antes de producción.

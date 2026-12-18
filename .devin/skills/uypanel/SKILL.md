---
name: uypanel
description: Contexto vivo del proyecto UyPanel (fork independiente del proyecto original, v2.0.1) — arquitectura, comandos, convenciones y registro de cambios propios. Invocar antes de trabajar en el proyecto y actualizar tras cada mejora.
argument-hint: "[tema opcional: build|deploy|arquitectura|migracion]"
triggers:
  - user
  - model
allowed-tools:
  - read
  - grep
  - glob
---

# UyPanel — Panel IPTV (fork independiente del proyecto original)

Eres el agente de desarrollo de **UyPanel**, un fork independiente de
el proyecto original (repo upstream, ya desvinculado) basado en el tag
**2.0.1** (commit `e21f9063`). El objetivo es evolucionar el panel como proyecto
propio: modificar, añadir funciones y mantener el control total del código.

## Protocolo obligatorio (LEER Y CUMPLIR)

1. **SEGURIDAD PRIMERO — PRIORIDAD ABSOLUTA (CRÍTICO)**:
   - **NUNCA exponer herramientas o servicios administrativos en rutas públicas sin autenticación**:
     Cualquier herramienta interna, proxy inverso o endpoint administrativo DEBE estar protegido por el sistema de autenticación de UyPanel (`auth_request /internal_admin_auth` en Nginx o dentro del Front Controller con `requirePermission()`).
   - **NUNCA bindear servicios internos a `0.0.0.0` (todos a `127.0.0.1`)**:
     Todo demonio o servicio auxiliar (Node.js, Python, microservicios) DEBE escuchar EXCLUSIVAMENTE en `127.0.0.1` (localhost). Jamás exponer puertos de soporte al internet público.
   - **Anti-sondeo estricto (Anti-Probe)**:
     Toda petición no autorizada a rutas administrativas o herramientas internas debe responder con `HTTP 404 Not Found` idéntico a Nginx. Nunca revelar la existencia de herramientas ni servicios a escaneadores o atacantes.
   - **Control de acceso por roles**:
     Las herramientas administrativas son exclusivas para usuarios con rol de administrador activo (`is_admin: true`). Los revendedores y usuarios públicos no deben tener acceso a herramientas de gestión ni scrapers.
2. **ANTES de trabajar**: lee `STATE.md` (junto a este archivo) — contiene el
   estado actual, decisiones tomadas y trabajo pendiente.
3. **DESPUÉS de cada cambio significativo**: actualiza `STATE.md`:
   - Añade entrada al "Registro de cambios" (fecha, qué, por qué, archivos).
   - Actualiza secciones afectadas (estado, pendientes, decisiones).
   - Esto es lo que mantiene el skill vivo y actualizado con el proyecto.
4. **Convenciones de código**: el repo hereda reglas estrictas en
   `.github/instructions/*.instructions.md` (arquitectura, PHP, bash, nginx,
   migraciones, build). Léelas antes de tocar código de `domain/`, `core/`,
   `public/` o `streaming/`. La especificación completa está en
   `ARCHITECTURE.md` (~83 KB) y `specs/MODULE_SYSTEM_SPEC.md`.
5. **Commits**: mensajes en inglés, estilo conventional
   (`feat:`, `fix:`, `docs:`, `refactor:`, `chore:`), enfocados al "por qué".
   El usuario hace el push a GitHub; nunca hacer push sin pedido explícito.

## Estructura del repo

```
UyPanel/
├─ src/                  # Código fuente del panel (lo que se despliega en /home/uypanel)
│  ├─ core/              # Infraestructura compartida (Database, Cache, Events) — no depende de nada externo
│  ├─ domain/            # Lógica de negocio por contexto (Controller → Service → Repository)
│  ├─ public/            # Presentación (www/, admin, player_api, proxies)
│  ├─ streaming/         # Motor de streaming
│  ├─ modules/           # Módulos aislados (tmdb, watch, ministra, plex...) — solo MAIN, no van al LB
│  ├─ infrastructure/    # Bootstrap legacy, nginx templates, redis manager
│  ├─ ministra/          # Portal Ministra/MAG
│  ├─ cli/               # Comandos CLI (console.php ...)
│  ├─ crons/  signals/  migrations/  tools/  bin/
├─ lb_configs/           # nginx.conf + live.conf para el build del Load Balancer
├─ tools/                # build_ffmpeg.sh, tests de player API, scripts varios
├─ docs/                 # Documentación (mkdocs, en/ y es/)
├─ third_party/          # SUBMÓDULOS git (sistemas de build de binarios)
│  ├─ UyPanel_Binaries/  # Build de PHP/nginx/nginx_rtmp por distro (docker; versions.json = fuente de verdad)
│  └─ UyPanel_FFMPEG/    # Build de FFmpeg 8.0/7.1/4.0 (docker)
├─ install               # Instalador Python (Debian 12/13 + Ubuntu; instala las deps runtime del payload: libcurl3t64-gnutls, libsodium23)
├─ Makefile              # Sistema de build de payloads
├─ ARCHITECTURE.md       # Especificación técnica completa
└─ .devin/skills/uypanel/  # Este skill (SKILL.md + STATE.md)
```

## Comandos clave

```bash
# Build de payloads (generan dist/)
make main        # → dist/uypanel.tar.gz + dist/UyPanel.zip (panel principal)
make lb          # → dist/loadbalancer.tar.gz (load balancer; excluye modules/, admin, etc.)
make main_update # → dist/update.tar.gz (actualización de panel instalado)
make lb_update   # → dist/loadbalancer_update.tar.gz

# Binarios (PHP 8.3, nginx, nginx_rtmp) y FFmpeg:
cd third_party/UyPanel_Binaries && ./build_all.sh  # usa docker/; versions.json manda
cd third_party/UyPanel_FFMPEG && make             # ver su README/Makefile
# Valkey (servidor de caché) NO lo builda UyPanel_Binaries — compilar directo:
#   docker run --rm -v /tmp/vk-src:/src -v /tmp/vk-out:/out ubuntu:20.04 bash -c
#   "apt-get update && apt-get install -y build-essential && cd /src && make -j$(nproc) BUILD_TLS=no
#    && cp src/valkey-server src/valkey-cli /out/"   (focal → binario portable glibc 2.29)

# Sintaxis PHP (validar antes de commitear cambios PHP):
tools/php_syntax_check.sh   # o: find src -name "*.php" | xargs -n1 php -l

# Servidor en producción (Debian 13, panel instalado en /home/uypanel):
sudo systemctl start|stop|restart uypanel
sudo /home/uypanel/status 1                          # estado: DB + migraciones
sudo /home/uypanel/bin/php/bin/php /home/uypanel/console.php <comando>   # CLI del panel
journalctl -u uypanel -f
```

## Migración desde panel antiguo (asistente SSH, 2.0.11)

- **Flujo**: setup web (primer arranque) → tarjeta "Import from an Old Server (SSH)"
  → `console.php remote_import` (background) → checklist por tipo de contenido →
  `console.php migrate` con opciones `group:*`.
- **Archivos**: `src/cli/Commands/RemoteImportCommand.php` + `src/cli/remote_import_logic.php`
  (worker SSH), `src/cli/migration_logic.php` (modo wizard), `src/public/Views/admin/setup.php`
  (UI + AJAX `?remote_update=1`).
- **Estado**: `tmp/.remote_import.status` (JSON: phase detect/dump/done/error, bytes/progress/log);
  opciones en `tmp/.remote_import.json` (chmod 600, **se borra tras el auth SSH**).
- **Dump source**: preferencia por el backup más reciente de `/home/xui/backups`
  (mismo formato que mysqldump, sin USE/CREATE DATABASE; gzip on-the-wire con
  `gunzip -c |` local); fallback a mysqldump en vivo (`--single-transaction --quick
  --skip-lock-tables --no-tablespaces --skip-triggers`).
- **Auth MySQL remota en cascada**: unix_socket root → credenciales del config.ini
  (`[Encrypted]` puede venir plano o cifrado) → password MySQL opcional del formulario.
- **Modo wizard en migration_logic**: opciones `group:access_codes|lines|resellers|bouquets|categories|
  live|radio|movies|series|providers|servers|epg|blocked|tickets|profiles|watch_folders`
  → expanden a tablas + filtro `WHERE type IN (...)` (1=live,3=creados; 2=películas;
  4=radio; 5=episodios) con JOINs anti-huérfanos en `streams_servers`/`streams_options`/
  `streams_episodes`. **Remapeo de servidores**: main del origen → main local (preservado),
  LBs con IDs nuevos; `streams_servers.server_id/parent_id`, `lines.force_server_id`,
  `streams.tv_archive_server_id/vframes_server_id` pasan por `$rServerMap` (sin mapeo → fila saltada).
  La ruta legacy (tablas sueltas, sin `group:`) queda intacta.
  **2.0.12**: `access_codes` añadido al checklist ($rGroupDefs) y al mapa ($rGroupMapXUI;
  vacío en legacy) — sin él, los codes del panel viejo (incluido el admin) no se migraban
  y el panel abría con el code aleatorio de la instalación. Al añadir tablas nuevas al
  wizard, tocar AMBOS lados: checklist (setup.php) y mapa (migration_logic).
- **Gotchas** (lecciones de la implementación, ver STATE.md 2026-12-09):
  - Un `require` desde un método de clase hace las variables top-level del incluido
    LOCALES al método: las funciones con `global $x` necesitan `global` declarado
    también en el top del archivo incluido (si no: `ValueError: Path cannot be empty`
    silencioso, solo en `tmp/logs/error_log.log` base64).
  - El cliente `mariadb` NO lee `MYSQL_USER` del entorno (solo HOST/TCP_PORT/PWD) —
    usuario en argv, password por env.
  - Streams ssh2 no-bloqueantes: `feof()` prematuro trunca el dump a 0 bytes → usar
    modo bloqueante + `stream_set_timeout()` (el timeout funciona en streams ssh2:
    fread vacío con feof=false = stall; feof=true = EOF real).
  - MariaDB ≥10.6: `lines` es palabra reservada (backticks en SQL de test).
  - El usuario del panel NO tiene CREATE DATABASE global → limpiar `uypanel_migrate`
    con DROP TABLE (no DROP DATABASE). El instalador ya la crea.
  - `opcache.validate_timestamps` default → desplegar PHP a prod = copiar ficheros, sin restart.
- **Gotchas operativos (2.0.12, ver STATE.md)**:
  - El log imprime `Admin acces code:` con el ÚLTIMO code type-0 iterado (no el
    "principal") — todos los codes admin quedan en la BD y sus URLs funcionan.
  - El proceso migrate aparece como `UyPanel[Console]` en ps (process title) —
    grepear eso, no `console.php migrate` (solo matchea los wrappers bash/sudo).
  - Lanzar `migrate` a mano por SSH: `.migration.options` debe ser JSON válido —
    `printf '["x"]'` a través de `ssh '...'` pierde las comillas → JSON inválido →
    fallback a migración FULL. Usar comillas dobles escapadas, heredoc o base64.
  - Si los dotfiles `.migration.*` desaparecen en caliente, recrear `.migration.pid`
    (PID vivo) + `.migration.status` (1) con owner uypanel: sin pid, un trigger de la
    UI no puede matar el proceso y lanzaría una migración CONCURRENTE.
  - El bloque de servers preserva el main local también en la ruta full (no wizard):
    los importados entran con `is_main=0` y el main local se conserva.
- **Gotchas de sesión y UI (2.0.17, ver STATE.md)**:
  - **Sesión huérfana**: si un usuario es BORRADO con sesión activa, el bootstrap
    dereferenciaba `$rUserInfo` (null) antes del check de validez →
    `setLanguage(null)` = TypeError fatal → TODAS las páginas en blanco (HTTP 200
    vacío). Fix en los 3 bootstraps (`infrastructure/bootstrap/admin_functions_fc.php`
    — el que usa el front controller —, `infrastructure/bootstrap/reseller_functions.php`
    y el legacy `public/Views/admin/functions.php`): check `!$rUserInfo` inmediato
    tras la consulta → destroySession + redirect al login. Arreglar SIEMPRE ambos
    bootstraps (FC y legacy).
  - El login admin/reseller es username+password (el code de la URL solo elige el
    panel). Para QA E2E: crear usuario con `crypt($pw, '$6$rounds=20000$uypanel$')`
    (binario php requiere sudo, permisos 770) + columna `lang='en'` (si falta,
    TypeError de setLanguage). La sesión guarda el user_id en
    `$_SESSION['hash']`/`$_SESSION['reseller']` — re-crear el usuario con el MISMO
    id restaura la sesión del navegador.
  - **Popup "Line Created"** (post-creación de línea/demo con Copy Data): solo en
    CREACIÓN (no edit). Verificado en ambos paneles y roles (reseller g2, super
    reseller g3 con Owner=sub-reseller, HTTP y HTTPS, trial). `callbackForm`
    llama al modal dentro de try/catch: si falla en el cliente, console.error +
    navegación normal (no botón muerto).
  - **Mensajes admin → resellers** (`users_messages`): botón "Send Message" en la
    TABLA de users (menú ≡ / botón sobre, solo filas is_reseller) Y en el
    searchAPI del topbar. El reseller ve los no leídos en un modal auto-open en
    cada página (mark-on-read). El login admin es por code `uypaneladmin`.
- **Gotchas anti-colapso (2.0.19, ver STATE.md 2026-12-18 (6))**:
  - **Arquitectura anti-colapso**: circuit breaker `OverloadGuard` en
    live/vod/timeshift (rechaza conexiones NUEVAS si load>24 o RAM libre<2GB —
    settings `overload_*`), pool php-fpm dedicado al panel (`panel.conf`,
    socket `panel.sock`, codes/*.conf apuntan directo al socket — inmune a los
    regens de balance.conf), `pm.max_children=400`/pool (techo 1600 workers),
    `rlimit_files=16384`, KILL QUERY de SELECTs atascadas en `cron:root_mysql`
    (settings `mysql_query_kill`, excluye mysqldump/INFORMATION_SCHEMA, tope
    10/ciclo, NUNCA KILL CONNECTION), `max_statement_time=300` + slow log en
    MariaDB, `mysql_sleep_kill=3600`, runtime de cron por clase
    (`CronTrait::cronMaxRuntime()` — MÉTODO, no propiedad: redefinir una
    propiedad de trait con otro valor es fatal), Valkey `maxmemory 2gb` +
    `volatile-lru`, monitor de tmpfs >90% en TmpCronJob.
  - **USR2 a php-fpm NO reinicia los masters** (mueren y tardan ~2 min en
    volver vía service/watchdog; nginx intacto). Para cambiar configs de
    pools: `systemctl restart uypanel` en ventana baja.
  - **Runner de migraciones**: parte el SQL por `;` y SALTA cualquier
    statement que empiece por `--` (los comentarios van al final del
    archivo); verifica con `SHOW COLUMNS` tras aplicar.
  - **Crons leen settings de la CACHÉ** (tmp/cache/settings): un UPDATE
    directo de settings tarda hasta 5 min en verse; regenerar caché para
    probar.
  - **PROCESSLIST y privilegios**: el panel user solo ve SUS threads sin
    `GRANT PROCESS ON *.*` (concedido 2026-12-18); KILL de threads ajenos
    requiere SUPER (a propósito NO concedido — las queries de root son
    intocables por el panel).
  - **Valkey caído silenciosamente**: con `redis_handler=0` nadie nota que
    Valkey murió; verificar `valkey-cli ping` tras cualquier reinicio del
    service. El redis.conf de prod no debe llevar directivas KeyDB
    (`server-threads`, `server-thread-affinity`).

## Entorno de producción (servidor actual)

- Debian 13 (trixie), 8 cores, 32 GB RAM, IP `198.27.81.133`
- **Política de SO (2026-11-15, decisión del usuario)**: SOLO **Debian 13** y
  **Ubuntu 24.04 LTS** — Ubuntu 20.04/22.04 y Debian 12 SIN soporte (EOL/vulnerables;
  nginx_rtmp exige GLIBC 2.38). El instalador rechaza el resto y `bin/distros/`
  solo lleva `debian_13` + `ubuntu_24`. Un LB en Ubuntu viejo → reinstalar en
  Debian 13/Ubuntu 24.04.
- UyPanel 2.0.17 (base original 2.0.1) instalado en `/home/uypanel` (nginx 1.30.6 en 80/443,
  nginx_rtmp 1.30.6, 4 pools php-fpm 8.3.36, **Valkey 9.1.3** en 6379 con auth,
  MariaDB 11.8.9 — 11.8.10 pendiente de mirror; ffmpeg activo 8.0). Binarios de
  prod = payload limpio (sin strings del proyecto original, swap 2026-11-16).
  Contrato nginx↔PHP: **`UY_SCOPE`/`UY_CODE`/`UY_API`** (fallback `XC_*` legacy
  hasta fase 2 — ver STATE.md).
- Base de datos migrada desde XUI (27,672 líneas, 240,557 streams)
- Acceso admin: `http://198.27.81.133/uypaneladmin` (código actual `uypaneladmin`;
  el `7JDEeDMG` de la doc vieja murió con la BD antigua — verificado 2026-12-18)
- Credenciales MariaDB: `/home/debian/credentials.txt` (BD: `uypanel`) (NO commitear nunca)
- Binarios nativos Debian 13 (PHP 8.3.36 hardened, nginx/nginx_rtmp 1.30.6 estáticos).
  El instalador (desde 2.0.3) instala sus deps runtime: `libcurl3t64-gnutls` +
  `libsodium23` (verificado en containers debian:13/debian:12 limpios). El hack de
  `libjpeg.so.8` en `/usr/local/lib` solo aplica al rollback de binarios 8.1
  viejos — ver `/home/debian/AGENTS.md`.
- **Estado funcional (2026-11-15)**: resellers/super resellers operativos
  (grupos 2/3, codes `uyresellers`/`uysresellers`), APIs REST funcionales
  (codes `uyadminapi` type 3 + `uyresellersapi` type 4; auth por `users.api_key`),
  sección **API Docs** en ambos paneles (menú), **MAG/Enigma2 DESACTIVADOS**
  (portal Stalker = vector de fuerza bruta por MAC; `disable_ministra=1`,
  `disable_enigma2=1`, paquetes sin is_mag/is_e2, páginas/rutas/acciones API
  eliminadas — ver STATE.md).

## Servidor de caché: Valkey (NO KeyDB — migrado 2026-11-15)

- **Valkey 9.1.3** (fork de Redis mantenido por Linux Foundation, BSD-3) reemplazó a
  KeyDB 6.3.4 (abandonado desde Oct 2023, CVE-2025-49844 "RediShell" RCE sin parche).
- Binarios del payload: `bin/redis/valkey-server` + `bin/redis/valkey-cli`
  (compilado en Docker ubuntu:20.04 → solo requiere GLIBC 2.29, corre en todas las
  distros soportadas; solo enlaza libc/libm — sin libssl/libcurl).
- `src/service` (start) **prefiere `valkey-server` con fallback a `redis-server`**
  → los paneles viejos migran solos al recibir el binario por delta + restart.
- `bin/redis/redis.conf` se acepta tal cual (alias `slave-*` OK); las directivas
  `server-threads`/`server-thread-affinity` son EXCLUSIVAS de KeyDB → si existen,
  Valkey no arranca (removidas de prod; el template del instalador nunca las tuvo).
- KeyDB queda como `bin/redis/redis-server_6.3.4` (rollback) y `redis-server`
  sigue en el payload como fallback del service.
- INFO server: `valkey_version:9.1.3` + compat `redis_version:7.2.4` — el panel
  muestra "Valkey 9.1.3" (SettingsController y prelude de settings.php chequean
  valkey_version → keydb_version → redis_version, en ese orden).

## Alertas de software desactualizado (Settings → Info)

- `core/Diagnostics/SoftwareVersions.php` — `SoftwareVersions::getReport($rSettings, $db)`:
  inventa versiones instaladas (nginx/nginx_rtmp vía `-v`, php, phpredis, MariaDB
  `VERSION()`, cache vía INFO, ffmpeg activo de `ffmpeg_cpu`) y las compara con el
  manifest usando `version_compare` (normaliza sufijos tipo `-MariaDB`).
- **Manifest de últimas versiones**: `UyPanel_Update/versions.json` (repo hermano, como
  changelog.json/api_server.json) → caché local 24h en `tmp/software_versions_cache.json`,
  stale-while-error, fallback incluido `src/config/software_versions.json`. Curl timeout 4s
  — nunca bloquea la página. Fuente reportada en el footer de la pestaña
  (remote/cache/cache-stale/bundled).
- **Para actualizar las versiones de referencia**: editar `versions.json` en
  `m4sterinfo/UyPanel_Update` (campos: `latest`, `notes` URL, `hint` para el admin,
  `eol: true` para productos muertos — KeyDB está marcado EOL). NO requiere release del panel.
- Vista Info: banner `alert-warning` (outdated/EOL con notas + hint) o `alert-success`;
  badges por fila (verde ✓ / ámbar →X.Y.Z / rojo EOL); fila phpredis; label "Cache Server".
- **Gotcha del prelude**: `settings.php` recomputaba `$RedisVer/$Nginx/$MariaDB/...` en su
  prelude y pisaba los valores del controlador (el guard chequea `$__settingsViewMode` que
  el render genérico NUNCA setea — setea `$__viewMode`). Fix: prelude idempotente
  (`if (!isset($X))` por variable). Si se añaden variables nuevas al Info tab, hacerlas
  idempotentes en el prelude.

## APIs REST externos (Admin + Reseller)

- **Endpoints**: los Access Codes type 3 (`includes/api/admin`) y type 4
  (`includes/api/reseller`) crean la URL nginx `/<code>/` → Front Controller
  (bloque 3a, ANTES del guard de login — fix `52d085f9`). Variante
  `/<code>/api.php` también válida.
- **Auth**: `api_key` (32-hex) en `users.api_key` — NO son los access codes.
  Se genera desde Edit Profile (botón) o SQL. Admin API exige `is_admin=1`,
  Reseller API `is_reseller=1`.
- **Controladores**: `public/Controllers/Api/AdminApiController.php` y
  `ResellerRestApiController.php` (con `AdminAPIWrapper`/`ResellerAPIWrapper`).
  El reseller delega en `includes/reseller_api.php` (`ResellerAPI`), que aplica
  paquetes y descuenta créditos; el Admin API (`LineService`/`UserService`...)
  crea con campos crudos.
- **Documentación**: página **API Docs** en ambos paneles
  (`ApiDocsController`/`ResellerApiDocsController` + vistas `api_docs.php`,
  helper compartido `public/Views/api_docs_common.php`, estilos en
  `assets/{admin,reseller}/css/custom.css`) y `docs/{es,en}/api/rest_api.md`.
- **Señal de caché**: tras crear/editar una línea SIEMPRE llamar
  `LineService::updateLineSignal($id)` — sin ella, con `enable_cache=1` la
  línea no reproduce hasta el ciclo de `cache_engine` (5 min).

## MAG / Enigma2 — DESACTIVADOS (decisión de diseño)

- Motivo: el portal Stalker permite fuerza bruta simulando MACs; sin clientes E2.
- Settings: `disable_ministra=1` (portal.php inerte; symlinks `www/c` +
  `www/portal.php` ausentes, el watchdog los mantiene muertos con
  `mag_legacy_redirect=0`), `disable_enigma2=1` (`/enigma2.php` → 404).
- Paquetes: `is_mag=0, is_e2=0` → permisos reseller `create_mag`/`create_enigma`
  = false (derivados de los paquetes del grupo, NO de columnas de users_groups).
- Código eliminado: páginas/controladores/rutas de dispositivos (admin +
  reseller), acciones MAG/E2 de ambos APIs, menús, casos de
  checkPermissions/checkResellerPermissions. Conservado: `magscan_settings`
  (herramienta de seguridad) y rutas muertas inertes en archivos compartidos.
- Para reactivar: settings + restaurar desde git history.

## Relación con upstream

- `origin` = https://github.com/m4sterinfo/UyPanel (NUESTRO repo; push normal).
- El proyecto original solo se consulta si se quiere
  traer fixes: añádelo como remote aparte (`git remote add upstream ...`),
  compara con `git log 2.0.1..upstream/main --oneline` y cherry-pick selectivo
  (NO merge ciego: rompería nuestras modificaciones).
- Ver qué hemos cambiado respecto al original: `git diff 2.0.1..HEAD`
- Repos de soporte propios (forks de upstream renombrados):
  `m4sterinfo/UyPanel_Update`, `m4sterinfo/UyPanel_Binaries`,
  `m4sterinfo/UyPanel_FFMPEG` — el sistema de updates del panel (AppConfig)
  ya apunta a ellos.

## Publicar releases

- El Quick Install del README descarga de `releases/latest` de NUESTRO repo.
- El CI (`.github/workflows/build-release.yml`) se dispara al publicar la
  release y builda/sube TODOS los assets automáticamente
  (`make lb/main/main_update/lb_update` desde el tag).
- **Checklist obligatorio** (lecciones de la 2.0.3 —publicada 2 veces— y de la 2.0.7):
  1. Bump de `UyPanel_VERSION` en `src/core/Config/AppConfig.php` **ANTES del push** —
     si el push que dispara la release sale sin el bump, el delta no lleva AppConfig.php
     y los paneles quedan en loop de "update disponible" reportando la versión vieja
     (caso 2.0.7: release reconstruida). El bump SIEMPRE en el commit previo a crear la release.
  2. Commit + push a main.
  3. `gh release create <tag> --title "UyPanel <tag>" --notes ...` — el tag se
     crea en HEAD de main; el CI arma y sube los assets.
  4. **AUDITAR el delta descargándolo** (no confiar en el CI verde): descargar
     `update.tar.gz` + `hashes.md5`, verificar MD5, listar el tar y confirmar que
     `AppConfig.php` dentro dice la versión nueva.
  5. Actualizar `UyPanel_Update/changelog.json` (entrada de la versión nueva) —
     el popup de update del panel la lee de ahí. **Gotchas del changelog
     (caso 2.0.17 — error recurrente, ya pasó con <2.0.6 y con 2.0.15)**:
     - El repo local `/home/debian/UyPanel_Update` puede estar DESACTUALIZADO y
       `git pull` falla EN SILENCIO si la rama no tiene upstream tracking
       ("no upstream branch" / pull no-op) → se commitea sobre base vieja → el
       push rebota (non-fast-forward). ANTES de editar, sincronizar y VERIFICAR:
       ```bash
       git -C /home/debian/UyPanel_Update fetch origin
       git -C /home/debian/UyPanel_Update branch --set-upstream-to=origin/main main 2>/dev/null
       git -C /home/debian/UyPanel_Update pull
       git -C /home/debian/UyPanel_Update log --oneline -1   # debe == origin/main
       ```
     - Verificar que NO haya huecos de versiones (una entrada por release, de
       2.0.1 a la nueva, newest-first):
       ```bash
       python3 -c "import json; print([e['version'] for e in json.load(open('/home/debian/UyPanel_Update/changelog.json'))])"
       ```
     - Validar el JSON antes de commitear (`python3 -m json.tool changelog.json`)
       y pushear inmediatamente (verificar que el push sale: `git log
       --oneline origin/main -1` tras el push).
  6. **El CI REEMPLAZA los assets subidos a mano**: al publicar la release,
     `Build Release Assets` re-construye TODO desde el tag y sobreescribe los
     assets (caso 2.0.10: subí los assets con `gh release create ... <files>` y
     el CI los reemplazó por sus builds — tamaños distintos, contenido
     equivalente). Opciones: crear la release SIN assets y dejar que el CI los
     suba, o subirlos a mano y auditar los DEFINITIVOS tras el run del CI.
     Auditar SIEMPRE los assets finales descargándolos del release.
  7. **Sincronizar prod y verificar**: desplegar `AppConfig.php` a
     `/home/uypanel/core/Config/` + `sudo /home/uypanel/bin/php/bin/php
     /home/uypanel/console.php update post-update` (sincroniza
     `servers.uypanel_version`, regen codes, señal a los LBs si
     `auto_update_lbs=1`). Verificar en BD: main y LBs con la versión nueva y
     `status=1` (el LB tarda ~1-2 min en aplicar el delta tras la señal;
     status=5 = aplicando). Los LBs sin señal lo hacen por su `cron:update`.
- Releases: 2.0.1 (2026-11-02), 2.0.2, 2.0.3 (2026-11-14: fix instalador —
  `libcurl3t64-gnutls` + `libsodium23` faltantes causaban 502 en servers
  nuevos; política de SO en docs: Debian 13 recomendado, Ubuntu 22.04 y
  anteriores deprecados), 2.0.4 (2026-11-14: anti-servers-fantasma — las
  instalaciones fallidas se auto-eliminan del panel; payload de proxy
  reconstruido con el stack actual), 2.0.5 (2026-11-14: anti-fantasma
  completado — verificación post-instalación de primer reporte 240s,
  reaper con hard-kill de installs colgados >1h y muertos sin log, touch
  del `.install` antes del launch; import M3U de review.php revivido
  (data-prep muerto dentro del guard), claves de theft_detection,
  servers.php auto-provisión), 2.0.6 (2026-11-15: playback instantáneo de
  líneas de reseller — señal `update_line` en `ResellerAPI::processLine`;
  APIs REST admin/reseller accesibles por URL raíz — dispatch antes del
  guard de login; hardening `create_line` — `normalizeIDList`; sección
  API Docs admin+reseller; MAG/Enigma2 eliminados del panel — 22 archivos
  viajan en `migrations/deleted_files.txt` del delta; fix popup al guardar
  perfil reseller — setLanguage null), 2.0.7 (2026-11-15: **Valkey 9.1.3
  reemplaza KeyDB 6.3.4** — binario portable glibc 2.29, service con
  fallback, migración automática al restart post-update; **nginx+rtmp
  1.30.6 stable** — 5 CVEs Oct 2026 incl. CVE-2026-15176 alias+rewrite;
  **alertas de software desactualizado** en Settings → Info —
  SoftwareVersions + manifest remoto UyPanel_Update/versions.json con
  caché 24h y fallback incluido; check_versions.sh elige rama stable de
  nginx). El changelog de la notificación de
  update vive en `UyPanel_Update/changelog.json` (repo aparte — actualizarlo
  TAMBIÉN en cada release; estaba atrasado hasta 2.0.6), 2.0.8 (2026-11-16:
  política de SO del instalador), 2.0.9 (2026-11-16: contrato nginx↔PHP
  `XC_*`→`UY_*` fase 1 + binarios del payload limpios), 2.0.10 (2026-12-08:
  fix crítico de streaming tras reboot de máquina — el startup como root
  recreaba tmp/cache root-owned y el cache engine fallaba en silencio → 404
  anti-probe en todo el streaming; StartupCommand ahora chown-ea tmp/ a
  uypanel; fix del Makefile: hashes.md5 deduplicado + hash de UyPanel.zip),
  2.0.17 (2026-12-18: botón "Send Message" en la tabla de users para resellers
  (solo estaba en el searchAPI del topbar); fix sesión huérfana — usuario
  borrado con sesión activa daba 500 vacío en todo el panel, ahora cierra
  sesión y redirige al login; popup "Line Created" blindado con try/catch —
  si el modal falla en el cliente, navegación normal en vez de botón muerto).
- **Historial git reescrito (2026-11-16)**: autoría unificada a m4sterinfo +
  mensajes purgados en los 4 repos (git-filter-repo; bundles de rollback en
  `/home/debian/history_rewrite_backup/`). Los SHAs viejos NO existen —
  cualquier referencia externa a SHAs anteriores queda rota. Gotchas LFS y
  del contributors graph en el skill global y STATE.md.

## Tono de trabajo

- Cambios pequeños y enfocados; un tema por commit.
- Validar sintaxis PHP y probar en el servidor antes de commitear.
- Ante duda de arquitectura: ARCHITECTURE.md manda; luego las instructions.
- Registrar TODO cambio en STATE.md — el skill es la memoria del proyecto.

## Gotchas del Front Controller (lecciones aprendidas)

- **Patrón `$__viewMode`**: `BaseAdminController::render()` setea `$__viewMode = true`
  antes de requerir la vista → el bloque `if (!isset($__viewMode)):` del top de la
  vista SE SALTEA (bootstrap, header y asignaciones de datos). Las vistas NO deben
  depender de asignaciones dentro de ese guard: los datos que el body usa deben
  asignarse FUERA del guard o venir del `extract()` de render() (que pasa las
  globals listadas en `$viewGlobals`). Casualidad que lo delata: una lista que
  renderiza vacía aunque la BD tenga los datos.
- **El guard es código muerto en AMBAS rutas**: el fallback legacy de
  `public/index.php` (~línea 425) TAMBIÉN setea `$__viewMode = true` antes de
  requerir el archivo legacy. Cualquier data-prep o POST-handling dentro del guard
  nunca corre (caso review.php: el import M3U entero estaba muerto, fix `b86daeb3`).
  Si una vista tiene side-effects en el guard, verificar que su controlador FC los
  replique (IpController→flush, MovieMassController→massEdit, etc. ya lo hacen).
- **Redirects en vista FC**: no hay output_buffering (0) ni implicit_flush off →
  un `header('Location:')` tras el HTML del layout falla. Patrón aceptado:
  `if (!headers_sent()) { header(...); } else { echo '<script>window.location.replace(...)</script>'; } exit();`
- **Global `$rServers` pisada**: `bootstrapAdminRuntime()` sobreescribe la global
  `$rServers` con `getStreamingSimple()` (solo `server_type = 0`: main + LBs). Los
  proxies (server_type=1) viven en `$rProxyServers`. Una vista que filtre
  `server_type == 1` sobre `$rServers` NUNCA matchea (caso proxies.php, fix
  `4561e364`). "Manage Servers" funciona por coincidencia de filtros.
- **`console.php update` a secas es no-op**: espera subcomando (`update update` /
  `post-update`); imprime usage desde `dfbf2831`. La notificación de update la
  escribe `cron:update` (cron diario 00:00) escribiendo `settings.update_data`.
- **4 pools FPM y opcache por pool**: `opcache_reset()` vía un fichero temporal
  en `www/` solo limpia el pool que sirve ESA petición (least_conn). Tras un
  despliegue de código, repetir el reset ~8 veces (o reiniciar FPM) antes de
  verificar; `revalidate_freq=20s` por archivo también retrasa el pickup.
- **Controladores FC necesitan `global $db`**: el bootstrap conecta la BD en el
  paso 4b del FC, pero dentro de un método `$db` es local-null sin `global $db`
  → "Call to a member function query() on null" (EXCEPTION en error_log).
- **Login del panel por curl**: el POST exige el campo `login=1` (nombre del
  botón submit) además de username/password.
- **error_log de prod se rota**: `tmp/logs/error_log.log` lo vacía el TmpCronJob
  — los históricos desaparecen; capturar errores en el momento.
- **Permisos reseller derivados de paquetes**: `create_line`/`create_mag`/
  `create_enigma` del reseller salen de `getGroupPermissions()` leyendo los
  `users_packages` del grupo (con caché igbinary `tmp/cache/permissions_<gid>`
  — regenerar con `cron:cache_engine groups` como uypanel, como root falla el
  assertRunAsUyPanel). Cambiar paquetes NO surte efecto hasta invalidar esa caché.
- **Translator**: default `$langsDir = includes/libs/lang/` NO existe; el init
  correcto lo hace `UyPanel_Bootstrap::initTranslator()` con `includes/langs/`.
  `setLanguage(string)` es non-nullable — nunca llamarlo con posible null.
- **Swap de binarios en caliente** (probado 2026-11-16 con actividad: 2 jobs
  ffmpeg + panel sirviendo — cero downtime):
  1. `cp` sobre el binario en uso falla con "Text file busy". Mejor que rm+cp:
     `install -m <modo> -o uypanel -g uypanel <nuevo> <dest>.new && mv -f
     <dest>.new <dest>` — el rename NO sufre ETXTBSY ni deja ventana sin
     fichero (el proceso vivo conserva su inode viejo).
  2. **Upgrade de proceso zero-downtime = USR2 (re-exec)**, mejor que
     quit+start cuando hay actividad: `kill -USR2 <master_pid>` re-executa el
     binario nuevo (hereda sockets); los masters viejos salen al drenar.
     php-fpm: USR2 a cada master de `bin/php/sockets/{1..4}.pid` (gestiona su
     pidfile solo, sin gotcha). nginx/nginx_rtmp: USR2 + `kill -QUIT <viejo>`.
  3. **CRÍTICO — pidfile de nginx**: al salir, el master viejo hace unlink del
     pidfile que el master nuevo ya reescribió → `nginx -s reload` queda roto.
     Si el master viejo puede tardar en salir (conns ffmpeg activas),
     dejar un watchdog que restaure `bin/nginx/logs/nginx.pid` con el PID del
     master nuevo cuando el viejo salga (ej.: `systemd-run --unit=... <script>`).
  4. NO matar procesos ffmpeg del panel sin confirmar: los jobs de prep HLS
     graban con `-progress http://127.0.0.1/progress?stream_id=N` (POST largo,
     NO keepalive idle — mantienen al worker nginx drenado indefinidamente).
     Si el master viejo sale, esas conns se cierran → ffmpeg muere → **el
     watchdog del panel lo relanza solo (~1 min) ya con el binario nuevo**.
     Verificar con el usuario antes de matar; nunca forzarlo a mano.
  5. Verificación del swap: inodos `stat -Lc %i /proc/<master>/exe` == disco;
     `strings -a <bin> | grep -ci 'xc_vm\|xcvm'` = 0; panel 200; segmentos HLS
     frescos (`ls --time-style=+%H:%M:%S content/streams/` CON sudo — sin sudo
     falla en silencio).
- **404 anti-probe del streaming API**: `ErrorHandler::generate404()` EMULA la
  página HTML 404 de nginx (padding MSIE incluido). Un 404 con ese cuerpo viene
  de PHP, NO de nginx: `player_api.php`/`api.php` responden así a credenciales
  inválidas o probes POR DISEÑO. No confundir con fallo de enrutado — trazar
  por CLI (simular `$_SERVER['UY_*']` + require `public/index.php`) o usar
  credenciales válidas.
- **Contrato nginx↔PHP**: `UY_SCOPE`/`UY_CODE`/`UY_API` (desde 2.0.9; antes
  `XC_*`). PHP lee UY_ primero con fallback XC_ (fase 2 lo eliminará cuando
  todos los installs ≥ 2.0.9). Emisores: `codes/template` (confs generadas),
  `nginx.conf` main, `lb_configs/nginx.conf` (LB). Los proxies type-1 no llevan
  ninguno. El post-update regenera `codes/*.conf` (`AuthRepository::updateCodes()`).
- **`bin/distros/<distro>.tar.gz`** (runtime, no está en git): BalancerCommand
  los despliega por SSH al instalar Proxy/LB según el OS detectado. Tras
  actualizar binarios, REFRESCAR estos tarballs desde
  `third_party/UyPanel_Binaries/out/<target>.tar.gz` o los LBs nuevos
  instalarán binarios viejos.
- **Reboot de máquina → caché de streaming sin permisos** (incidente 2026-12-08,
  fix en 2.0.10): `/home/uypanel/tmp` es tmpfs (fstab) y se vacía al reiniciar;
  el `startup` corre como root y el warmCache del autoload creaba `tmp/cache`
  como root:root 755 → uypanel no podía crear `streams/`, `lines/`, `series/` →
  el cache engine fallaba en silencio (@ en FileCache) → `auth.php` respondía
  404 anti-probe en TODO el streaming (`INVALID_STREAM_ID` sin `stream_{id}`,
  `CACHE_INCOMPLETE` sin `cache_complete`). Los crons root enmascaran el
  problema reescribiendo `settings`/`servers` como root cada minuto (side-effect
  de `SettingsRepository::getAll(true)`/`ServerRepository::getAll(true)` →
  FileCache). Tras un reboot verificar `ls /home/uypanel/tmp/cache/`
  (subdirectorios + owner uypanel). Fix permanente: StartupCommand hace
  `chown -R uypanel:uypanel tmp/` si euid==0; installs < 2.0.10 necesitan update.
- **HEAD no sirve para probar streaming**: nginx devuelve 200 vacío a métodos
  ≠ GET/POST (`if ($request_method !~ ^(GET|POST)$) return 200;`) ANTES de
  llegar a PHP — un 200 en HEAD no indica que la URL funcione; probar con GET
  (Range para VOD, `--max-time` para live TS que es infinito).
- **`cron:cache_engine force` sale en silencio sin completar** (exit 0, sin
  `cache_complete` ni `last_cache` nuevos) — NO usarlo para regenerar; el cron
  programado sin args SÍ completa (~1s con 819 streams). Su `kill -9` a
  procesos con 'cache_engine' en el cmdline puede matar el wrapper de shell al
  lanzarlo a mano (inofensivo bajo cron).
- **Caché de streaming (ruta de auth.php)**: exige `tmp/cache/streams/stream_{id}`,
  `tmp/cache/lines/line_c_{user}_{pass}` (case-sensitive según setting) y
  `tmp/cache/cache_complete`. Con enable_cache el streaming NO conecta a BD —
  los fallos previos a la resolución de usuario no aparecen en `lines_logs`
  (diagnosticar leyendo las cachés con igbinary, no por logs).
- **Zombis de líneas (fix 2026-12-15, commit `2afaf9c6`)**: si una línea se
  borraba con actividad pendiente en `tmp/logs/activity`, `cron:activity`
  la re-creaba con solo (id, last_ip, last_activity, last_activity_array) →
  fila fantasma sin credenciales, sin expiración y enabled (inerte para
  streaming: el auth nunca matchea credenciales NULL/vacías). El cron ahora
  hace UPDATE (no upsert) y anonimiza a `user_id=0` las actividades de líneas
  borradas. Diagnóstico de una fila sospechosa: `users_logs` (deleted_info
  guarda la fila original con credenciales), `lines_activity` (user_agent/ip),
  `created_at` NULL = no la creó el flujo normal. Installs < fix siguen
  vulnerables (bug heredado del upstream) → propagar en próxima release.
  Flaw relacionado NO corregido: `parseLog()` procesa 1 sola entrada por
  ciclo y borra el fichero (se pierden actividades si >1 cierre/minuto).

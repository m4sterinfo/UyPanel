# UyPanel — Estado del proyecto (documento vivo)

> Este archivo lo mantiene el agente (vía skill `uypanel`). Se actualiza tras
> cada cambio significativo. Última actualización: 2026-12-18 (6: **límites anti-colapso** — circuit breaker de overload, pool php-fpm dedicado al panel, max_children 400, KILL QUERY de SQL atascadas, runtime por cron, Valkey maxmemory; desplegado y validado E2E).

## 🆕 2026-12-18 (6) — Límites anti-colapso: tormentas de reconexión, crons atascados y SQL atascadas

**Motivo**: escenario del usuario — 15k clientes viendo un evento deportivo, cae la señal, todos reconectan a la vez → sin límites se agotan RAM/CPU (OOM) y el panel colapsa. Análisis previo encontró: `pm.max_children=4000` × 4-20 pools sin techo de RAM real, `live.php` = worker php-fpm LARGO por espectador, `redis_handler=0` (cada conexión = 4 queries a `lines_live`), `player_api` con `memory_limit=-1`, MariaDB `max_statement_time=0` + `slow_query_log=OFF` + `mysql_sleep_kill=21600`, crons con lock de 30 min único (mataba EPG/backups legítimos), Valkey sin `maxmemory` y **CAÍDO desde el 8-dic** (nadie lo notó: `redis_handler=0`), tmpfs sin monitor. Inspirado en el CollapseGuard/LoadGuard del panel de seguridad de XUI (repo `db_mass_edit_xui/seguridad`).

**Implementado** (decisiones del usuario: 400/pool, pool panel SÍ, breaker load>24/RAM<2GB, SQL todo):

1. **Circuit breaker** `streaming/Protection/OverloadGuard.php` (nuevo): en `live.php`/`vod.php`/`timeshift.php` tras decrypt del token — si `sys_getloadavg()[0] > overload_load_threshold` (24) o `MemAvailable < overload_mem_threshold` (2048 MB) → `generateError('SERVER_OVERLOADED')` (404 anti-probe). Rechaza SOLO conexiones nuevas; las existentes no se tocan; los players reintentan solos. Coste µs (loadavg + /proc/meminfo). Settings nuevas en `settings` (migración 006): `overload_protection=1`, `overload_load_threshold=24`, `overload_mem_threshold=2048`, `mysql_query_kill=120`.
2. **php-fpm con techo**: template + pools 1-4 → `pm.max_children 4000→400` (1600 total ≈ techo RAM seguro; el cap efectivo de streams sigue siendo `servers.total_clients`=1000 main / 250 LB) y `rlimit_files 4000→16384` (con 4000, "Too many open files" a ~4k workers). **Pool dedicado al panel** `bin/php/etc/panel.conf` (nuevo): max_children=50, `request_terminate_timeout=600`, `request_slowlog_timeout=30` + slowlog, max_requests=1000, idle 60s. Los `codes/*.conf` ahora apuntan a `unix:.../sockets/panel.sock` (directo, sin upstream — inmune a los regens de balance.conf). El panel admin/reseller/ministra SIEMPRE tiene workers aunque el streaming sature los otros 4 pools. `daemons.sh` lleva el arranque del pool panel tras un `if [ -f panel.conf ]` (no-op en LBs) y los 3 generadores de pools (StartupCommand corrupción, RootSignalsCronJob `set_services`, BalancerCommand) añaden la línea vía `ProcessManager::panelPoolScriptLine()` (sin eso, un set_services posterior dejaría el panel en 502).
3. **SQL**: MariaDB `max_statement_time=300` + `slow_query_log=ON` + `long_query_time=5` + slow log en `/var/log/mysql/uypanel-slow.log` (SET GLOBAL en caliente + persistido en `/etc/mysql/mariadb.cnf`; backup del cnf en `/home/debian/mariadb.cnf.bak_20261218`). `mysql_sleep_kill 21600→3600` (conexiones muertas se limpian en 1h; 3600 es seguro: los daemons queryean cada <60s). **KILL QUERY en `cron:root_mysql`**: SELECTs > `mysql_query_kill` (120s) → `KILL QUERY` (NUNCA KILL CONNECTION — lección del panel XUI: no tocar pools de LBs), excluye mysqldump (`SQL_NO_CACHE`), INFORMATION_SCHEMA y la propia; tope 10/ciclo. **Requirió `GRANT PROCESS ON *.*` al usuario del panel** (sin él, PROCESSLIST solo muestra sus propios threads — el KILL queda limitado a su propio usuario: seguro por diseño, las queries de root no las toca). Validado E2E: query `SELECT SLEEP(600)` del panel user detectada y muerta por el cron.
4. **Crons**: `CronTrait` ahora tiene `cronMaxRuntime()` (método, NO propiedad — redefinir una propiedad de trait con otro valor es FATAL "definition differs") y pasa el runtime a `ProcessManager::acquireCronLock()` (que ya mataba stuck >30 min por filemtime). EPG/Backups/Update/CacheEngine/Providers → 21600 (6h) para no matar import/dump/payload legítimos.
5. **player_api**: `memory_limit -1 → 1024M` (un request monstruo muere solo; `get_live_streams` serializa el bouquet completo).
6. **Valkey**: `maxmemory 2gb` + `maxmemory-policy volatile-lru` (CONFIG SET + persistido en redis.conf; las señales sin TTL no se evictan). **DESCUBIERTO CAÍDO desde el 8-dic 22:12** (SIGTERM; con `redis_handler=0` nadie lo notó) y el redis.conf de prod aún tenía `server-threads`/`server-thread-affinity` de KeyDB (impedían arrancar Valkey; el fallback del service a redis-server tampoco corría). Limpiado + arrancado: PONG ✓. Backup del conf en `/home/debian/redis.conf.bak_20261218`.
7. **TmpCronJob**: aviso al log del panel si el tmpfs de `tmp/` pasa del 90% (la caché de streaming deja de escribirse → 404 CACHE_INCOMPLETE masivo).
8. **Migración 006** + columnas nuevas en `database.sql` (INSERT posicional no las lista → toman DEFAULT). `MigrationRunner` hace `SET SESSION max_statement_time=0` (los ALTER de tablas grandes no mueren por el límite global). Instalador: template MariaDB con max_statement_time+slow log (+mkdir /var/log/mysql), redis.conf con maxmemory.

**Despliegue a prod** (07:00-07:07): ficheros con `install`+chown; migración vía `status 1`; pool panel arrancado; pools 1-4 recargados; `tools access` regeneró codes/*.conf → panel.sock; nginx -t + reload; MariaDB/Valkey en caliente. Verificado: panel 200 (10ms vía pool panel), player_api/auth/vauth 404 anti-probe, 5 masters php-fpm (4×400 + panel×50) con `Max open files 16384`, caché de streaming con las settings nuevas, OverloadGuard unit-testeado (tripped/no-tripped/disabled), KILL QUERY E2E.

**Gotchas de esta sesión**:
- **USR2 a php-fpm NO reinicia los masters aquí**: mueren y no vuelven solos (~2 min después los rearrancó la cadena del service/watchdog; nginx no se tocó). Para cambios de pools en el futuro: editar confs + `systemctl restart uypanel` en ventana, o aceptar el hueco de ~2 min.
- El runner de migraciones parte por `;` y salta cualquier statement que empiece por `--` → los comentarios van AL FINAL o en otro statement; un ALTER tras comentarios se pierde silenciosamente (006 se marcó aplicada con solo 1 de 5 statements; el resto se aplicó a mano — para fresh installs el 006 ya está corregido).
- `SettingsManager::getAll()` en crons lee la caché (tmp/cache/settings, regenerada por cache_engine/CacheHandler) — un UPDATE directo de settings tarda hasta 5 min en verse en los crons; para probar, regenerar caché después del UPDATE.
- El panel user NO ve los threads de otros usuarios en PROCESSLIST sin `GRANT PROCESS ON *.*` (concedido). KILL de threads ajenos sigue requiriendo SUPER (no concedido — a propósito).
- `mysqldump` no tiene `--max-statement-time` → con `max_statement_time=300` global, el dump por tabla (streams 240k / episodes 220k) va sobrado; el KILL QUERY además excluye `SQL_NO_CACHE`.
- `/play/<32-hex>` (sin extensión) responde 200 vacío — comportamiento PREEXISTENTE de auth.php (ruta MAG token), no tocado en esta sesión.

**Pendiente**: los 20 pools del LB (EU-LB-01) siguen con `max_children=4000` — el cap efectivo es su `total_clients=250`; el template nuevo llega con el delta 2.0.19 y aplicará 400 en el próximo regen (reinstalación LB o set_services). No se reiniciaron pools del LB en caliente para no cortar viewers. El `cronMaxRuntime` del LB llega con el delta (sus crons usan el CronTrait del payload).

## 🆕 2026-12-18 (7) — LB EU-LB-01: pools regenerados a 400 + 3 gaps de payload LB arreglados + /dev/null roto reparado

**Contexto**: tras publicar 2.0.19, el LB aplicó el delta solo (señal del post-update ✓). Aprovechando que estaba idle (0 conexiones), se regeneraron sus 20 pools desde el template nuevo (400/16384) y se rearrancaron los masters. En el proceso aparecieron 3 problemas:

1. **Gaps del payload LB (preexistentes, no de esta sesión)**: `Makefile LB_DIRS_TO_REMOVE` excluía `domain/User`, `domain/Auth` y `domain/Device`, pero el front controller del LB los necesita: `player_api` → `UserRepository` (por eso el player_api del LB devolvía **200 vacío** — fatal silencioso "Class not found" — nunca funcionó; los players usan el player_api del main), `auth.php` HMAC → `AuthService`, `enigma2.php`/MAG → `EnigmaService`/`MagService`. **Fix**: desplegados los 3 directorios al LB a mano + `domain/User|Auth|Device` eliminados de `LB_DIRS_TO_REMOVE` (commit 2.0.20). Verificado: player_api/enigma2/auth/playlist ahora 404 anti-probe correcto en el LB.
2. **`/dev/null` del LB era un FICHERO DE TEXTO** (65 bytes — captura de stderr del checker de update: "cat: .update.status: No such file or directory"): nginx no podía arrancar (`open() "/dev/null" failed (13: Permission denied)`, master sin workers, todo el LB en 000). Roto durante la ventana del update+mis reinicios de pools (culpable exacto indeterminado — carrera entre el auto-update del LB y la intervención manual). **Fix**: `rm + mknod /dev/null c 1 3 + chmod 666` + restart del service → LB 100% operativo. **Lección**: tras cualquier intervención en el LB, verificar `ls -la /dev/null` (device c 1,3) — un /dev/null-fichero rompe nginx en silencio.
3. **Carrera update↔intervención manual**: mientras el LB aplicaba el delta (stop → tar → chown → post-update → start), mis reinicios de pools chocaron con el proceso (masters viejos mezclados con nuevos, service reiniciado a mitad). **Lección**: NO intervenir a mano en un LB mientras está aplicando un update (señal reciente del main = update en marcha; esperar a que `servers.uypanel_version` del LB coincida y el service esté estable >2 min).

**Estado final del LB**: 20 pools × max_children=400 (regenerados desde el template 2.0.19), 20 masters + sockets OK, nginx OK, player_api/enigma2/auth/playlist 404 ✓, domain/User+Auth+Device presentes, /dev/null device OK, uypanel_version **2.0.20** (delta aplicado solo vía señal).

**Gotcha nuevo (LB, cierre de sesión)**: el update del LB tardó en aplicar 2.0.20 porque el **caché de releases de GitHub del LB** (`tmp/gitapi_UyPanel_stable`) estaba rancio → `update update` re-descargaba y re-aplicaba el delta 2.0.19 (ya aplicado, no-op visible) en vez del 2.0.20. Tras refrescar el caché ("Retrieved 20 releases"), el delta 2.0.20 se aplicó bien. Si un LB "no actualiza": mirar qué versión dice `Retrieved MD5 ... in version X` — si X no es la siguiente a la suya, el caché está rancio (se refresca solo al expirar o forzando otra pasada). Verificado cierre: main y LB en 2.0.20, status=1, endpoints 404 anti-probe OK, StatusCommand del LB = repo (fix incluido).

## 🆕 2026-12-18 (5) — Exceso de IPs: ahora BLOQUEA (disable + rotación de password + mensaje al reseller)

**Reporte del usuario**: la línea 45 (`CkXKqWkn2j`) reprodujo desde >5 IPs distintas y no se bloqueó ni salió la nota en Notas. **Diagnóstico**: (1) la feature de 2026-12-15 era SOLO aviso (nunca bloquea); (2) el umbral era estrictamente >5 y la línea tenía exactamente 5 IPs en `lines_activity` (la 6ª, `149.102.247.132`, solo existía en `lines_logs` como IP_MISMATCH rechazado, que el contador ignora); (3) carrera temporal: el cron de actividad importa con retraso y el cache_engine corrió a las 04:30 con solo 3 IPs importadas.

**Decisión del usuario**: deshabilitar la línea + cambiar password + nota al reseller dueño, SOLO líneas normales (restreamer exento — ya cubierto por el filtro `is_restreamer=0` del SQL de lines_per_ip), umbral **5 o más** IPs en 24h.

**Implementación** (commit `66e02c77`, desplegado a prod a mano, 1 fichero `cli/CronJobs/CacheEngineCronJob.php`): `warnExcessIPs` ahora —al disparar (dedup 24h por marcador se mantiene)— si `admin_enabled=1`: rota la password (charset del panel `generateString`, 10 chars, `random_int`), `UPDATE lines SET admin_enabled=0, password=?`, `LineService::updateLineSignal` (regen caché inmediata) y `closeLineConnections` (kill de conexiones activas: `lines_live` por user_id en modo DB / `getRedisConnections` en modo redis — mismo patrón que el purge del api.php). Nota en `admin_notes` con el marcador `[AUTO-IP ...]` + "Line disabled and password rotated." y `notifyResellerOwner`: mensaje en `users_messages` al dueño SOLO si es reseller real (`users_groups.is_reseller=1`; admins dueños no reciben) con credenciales nuevas. Si la línea ya estaba disabled: solo nota (sin rotar password ni mensaje).

**Validación E2E en prod con la línea 45** (5 IPs en 24h, dueño `jsreseller` id=5): disable ✓, password `ezJTDw7apX`→`9AWwTWe2vb` ✓, nota `[AUTO-IP 2026-12-18 04:38] IP WARNING: 5 distinct IPs... Line disabled and password rotated.` ✓, mensaje al reseller con credenciales nuevas ✓, señal `update_line` consumida por CacheHandler y caché `line_c_CkXKqWkn2j_9AWwTWe2vb` regenerada al instante ✓, streaming rechaza password vieja Y nueva (404 anti-probe, línea disabled) ✓, 2ª ejecución del cron = no-op (dedup) ✓.

**Gotchas**: (1) `lines` es palabra reservada en MariaDB 11.8 — backticks en SQL a mano; (2) el contador sigue basado en `lines_activity` (reproducciones exitosas): los intentos rechazados de `lines_logs` NO cuentan (decisión: si el usuario los quiere contar, extender la query); (3) la caché vieja `line_c_{user}_{oldpass}` se limpia por el `delete_c` del ciclo completo (≤5 min); (4) el mensaje al reseller va en inglés (convención del panel; pedirlo en español si el usuario lo quiere).

## 🆕 2026-12-18 (4) — Release 2.0.17 publicada

**Contenido** (3 commits de código): `7f549490` (Send Message en la tabla de users), `b4d587e7` (fix sesión huérfana — 3 bootstraps), `517d1e57` (popup Line Created con try/catch). Skill/AGENTS.md/STATE.md actualizados; código de acceso admin corregido en SKILL.md (`uypaneladmin`, el `7JDEeDMG` de la doc vieja da 404).

**Protocolo ejecutado**: bump `AppConfig` 2.0.17 antes del push ✓ → push main ✓ → `gh release create 2.0.17` sin assets (CI arma y sube los 5) ✓ → CI verde ✓ → delta main y LB auditados (md5 -c hashes.md5, versión interna 2.0.17, ficheros del fix presentes) ✓ → changelog.json en UyPanel_Update ✓ → AppConfig desplegado a prod + `console.php update post-update` (sincroniza `servers.uypanel_version`, regen codes, señal al LB si auto_update_lbs) ✓. Los demás servidores clonados (LBs) reciben el delta por su `cron:update` + señal.

**Lección del changelog (blinda el checklist del SKILL.md, paso 5)**: el changelog estaba atrasado (2.0.15 se saltó en su día) Y el repo local de UyPanel_Update estaba desactualizado — el `git pull` inicial fue un no-op silencioso (rama sin upstream tracking) → commiteé sobre base vieja → push rebotó (non-fast-forward) → reset + upstream + pull + re-aplicar solo lo faltante. En el futuro: fetch + set-upstream + pull + verificar `git log origin/main -1` == HEAD ANTES de editar, verificar que no haya huecos de versiones, y pushear inmediatamente.

## 🆕 2026-12-18 (3) — Popup "Line Created": verificado en reseller Y super reseller (wizard completo) + blindaje (commit `517d1e57`, desplegado)

**Reporte del usuario**: con resellers y super resellers, al dar "Purchase" no aparece popup, "se queda como si no hiciera nada", pero las líneas SÍ se crean.

**Verificación exhaustiva en navegador real** (QA `qa_popup_res` g2 / `qa_super_res` g3 + `qa_sub_res`, todos borrados con sus 5 líneas):
1. Reseller g2 wizard completo (Details→Next→Restrictions→Next→Review→Purchase) HTTP → **modal ✓**, 0 errores JS.
2. Super reseller g3 (con campo Owner por tener sub-resellers) wizard completo HTTP → **modal ✓**.
3. Super reseller por **HTTPS panel.orbeplay.store** wizard completo → **modal ✓**.
4. Super reseller asignando Owner = sub-reseller → **modal ✓**.
5. Trial/demo (`line?trial=1`) → **modal ✓**. Copy Data → clipboard + toast ✓.
6. Backend curl: JSON con `line` en ambos paneles ✓. Ficheros prod = repo ✓.
7. **Handlers de submit en el form: 2** (Parsley `onSubmitValidate` + el propio de la app) — benigno, 1 solo POST por clic (verificado: 1 línea por clic).

**Causa del síntoma del usuario acotada a su navegador**: el POST crea la línea y la respuesta llega, pero el modal no se muestra en SU entorno (extensión, viewport, etc.). La caché HTTP es improbable (el panel manda `Cache-Control: no-store, no-cache, must-revalidate`).

**Blindaje aplicado** (commit `517d1e57`, admin `post.php` + reseller `post.scripts.php`): `callbackForm` ahora llama a `showLineCredentialsModal` dentro de try/catch — si el modal falla en el cliente, `console.error` + `navigate(rData.location)` (flujo normal visible) en vez de botón muerto. Regression test: modal sigue apareciendo ✓.

**Pendiente**: que el usuario pruebe con recarga forzada / ventana incógnito; si falla, F12 → Console al dar Purchase y mandar el error en rojo (con el blindaje, además, verá la navegación normal aunque el modal falle).

## 🆕 2026-12-18 (2) — Popup "Line Created": funciona en ambos paneles (verificado en navegador real) + fix sesión huérfana (commit `b4d587e7`, desplegado)

**Reporte del usuario**: "el popup con el botón de copiar los datos de nuevas líneas o demos no aparece".

**Verificación E2E en navegador REAL** (usuarios QA `qa_popup_admin` id34 / `qa_popup_res` id33, borrados con sus 5 líneas de prueba):
1. **Admin** (`/uypaneladmin/line`): crear línea → modal "Line Created" con plantilla española (Bienvenido/Usuario/Contraseña/Servidor/M3U/Vencimiento) ✓ → **Copy Data** → clipboard + toast "Line data copied to clipboard." ✓
2. **Reseller** (`/uyresellers/line`): crear línea → modal ✓ (mismo contenido)
3. **Reseller DEMO/trial** (`/uyresellers/line?trial=1`): crear demo → modal ✓
4. Backend curl: ambos POST (`post.php?action=line`) devuelven `{"result":true,...,"line":{username,password,exp_date}}` ✓. Los ficheros prod = repo (diff limpio).

**Causas probables de que el usuario no lo vea** (a confirmar con él):
- **Caché del navegador**: el JS del popup va inline en el HTML de la página `line`; una copia cacheada previa al despliegue (2026-12-15) no lo tiene → pedir Ctrl+Shift+R.
- **Está EDITANDO en vez de CREAR**: el popup es SOLO en creación (por diseño, `!isset($rData['edit'])`); editar/reactivar una línea existente nunca lo muestra.
- El formulario admin no usa package (setea exp_date directo); el reseller sí (package + créditos).

**Bug REAL encontrado y arreglado de paso — sesión huérfana**: si un usuario era BORRADO con sesión activa, `getRegisteredUserById()` devolvía null y el bootstrap dereferenciaba `$rUserInfo` antes del check de validez → `Translator::setLanguage(null)` = TypeError fatal → **TODAS las páginas del panel en blanco (HTTP 200 vacío)**, sin redirect al login. Reproducido (fue lo que rompió mi primera pasada de pruebas al borrar el QA user con sesión viva). Fix (commit `b4d587e7`): check `!$rUserInfo` inmediato tras la consulta en los 3 bootstraps (`infrastructure/bootstrap/admin_functions_fc.php` — el que usa el front controller, `infrastructure/bootstrap/reseller_functions.php`, y el legacy `public/Views/admin/functions.php`) → destroySession + redirect al login. Verificado: sesión huérfana admin y reseller ahora 302 → /index.

**Gotchas nuevos**:
- El front controller carga `infrastructure/bootstrap/admin_functions_fc.php`, NO `public/Views/admin/functions.php` (ese es legacy para invocación directa); arreglar siempre AMBOS.
- Opcache revalida cada 2s: un test inmediato tras `install` puede servir el fichero viejo (retry tras 3s).
- La sesión PHP guarda el user_id en `$_SESSION['hash']` (admin) / `$_SESSION['reseller']` (reseller) — re-crear el usuario con el MISMO id restaura la sesión del navegador (útil para pruebas).
- El login admin/reseller es username+password; el code de la URL solo elige el panel. Para QA: `crypt($pw, '$6$rounds=20000$uypanel$')` + columna `lang='en'` (si falta, TypeError de setLanguage — el bug de arriba).

## 🆕 2026-12-18 — Mensajes admin → resellers: verificación E2E + fix visibilidad del botón (commit `7f549490`, desplegado a prod)

**Reporte del usuario**: "no encuentro ninguna sección de mensajes para poder enviarle a los resellers".

**Diagnóstico**: la feature de 2.0.14 SÍ funciona (verificada E2E de punta a punta) pero el botón "Send Message" SOLO existía en el **searchAPI del topbar** (`api.php` case 'search' → cards de usuarios) — NO en la tabla de la página Users (`table.php` case `reg_users`), que es donde el usuario buscaba. Problema de descubribilidad, no de implementación.

**Verificación E2E completa** (usuario QA temporal `qa_msg_admin` id31 + `qa_pkg_test` id17, borrados después):
1. Login admin por code `uypaneladmin` (URL `/uypaneladmin`; el `7JDEeDMG` de la doc vieja da 404) → POST `login` con username+password.
2. `api?action=reg_user&sub=message&user_id=N&message=...` → `{"result":true}` + INSERT en `users_messages` (tabla existe, migración 003 aplicada; estaba vacía: 0 mensajes — nunca se usó).
3. Dashboard reseller → modal `adminMessagesModal` con el mensaje + sender, flag `rUnreadAdminMessages = 1`, auto-open por el JS del footer reseller.
4. `post?action=mark_messages_read` → `read_at` seteado (no re-aparece). ✓
5. **Fix** (commit `7f549490`): `table.php` reg_users — ítem "Send Message" en el dropdown (group_buttons=1) y botón sobre mdi-email-outline (individual), solo para filas `is_reseller`, llamando a la MISMA `sendMessage()` del footer admin (ya definida, disponible en todas las páginas). Desplegado a prod (`install` a /home/uypanel + chown uypanel).
6. **Verificado en navegador real** (login QA admin): tabla Users → menú ≡ de la fila `jreseller` → "Send Message" visible entre "Adjust Credits" y "Edit" → modal "Send message to jreseller" abre con textarea + Cancel/Send. Filas NO-reseller NO muestran el ítem. No se envió mensaje real a resellers de prod (side-effect evitado; Cancel).

**Gotchas de la sesión**:
- El login admin es username+password (no solo el code de la URL); para pruebas E2E crear usuario QA en grupo 1 con `crypt($pw, '$6$rounds=20000$uypanel$')` (binario php requiere sudo, permisos 770).
- `/table` exige header `X-Requested-With` + params DataTable (`draw`, `start`, `length`, `search[value]`) — sin ellos responde vacío.
- QA leftovers de sesiones anteriores borrados: `qa_pkg_test` (17), `qa_res_g4` (19), `qa_admin_test` (18) — sin líneas ni sub-usuarios asociados (verificado antes de borrar). Quedan solo usuarios reales (jadmin4407, jreseller, jsreseller, jsubreseller, amecatest2026).
- El estilo de botones individual (group_buttons=0) no se probó en navegador (requeriría togglear el setting en prod); el código es simétrico al dropdown verificado y pasa php -l.

**Pendiente**: entra en la próxima release (bump cuando el usuario decida); el delta debe llevar `table.php`.

## 🆕 2026-12-15 (noche 5b) — Release 2.0.16 publicada (la garantía para futuros LBs)

**Motivo**: los LBs (type 2) descargan el payload de la ÚLTIMA RELEASE de GitHub (BalancerCommand → getUpdateFile("lb", ...)) — sin una release nueva, los futuros LBs instalarían el payload 2.0.15 SIN las clases CLI y reproducirían el bug. Los proxies (type 1) usan el proxy.tar.gz local del repo y NO están afectados (payload minimalista sin console.php; crontab root propio).

**Release 2.0.16** (bump `AppConfig`, CI `49664233184` verde, 5 assets): payload LB y delta LB **auditados** — las 8 clases presentes (ENSURE funcionó), md5 OK, versión interna 2.0.16 ✓. changelog.json en UyPanel_Update (`8e1ea3e`). **Main y LB en 2.0.16** (AppConfig desplegado a prod + post-update con señal; ambos status=1).

**Mejoras incluidas** (commit `1a350b6a`): BalancerCommand instala la clave pública SSH del main en cada LB/proxy al registrarlos; Makefile con `LB_CRON_CLASSES` + ENSURE (payload y delta LB siempre llevan las clases del crontab).

## 🆕 2026-12-15 (noche 5) — Mejoras: SSH key del main en LBs + payload LB con clases del crontab (commit `1a350b6a`)

1. **SSH key automática**: BalancerCommand instala la clave pública SSH del main (`/home/uypanel/.ssh/id_ed25519.pub`, keypair ed25519 sin passphrase, copia también en /home/debian/.ssh para el agente) en authorized_keys del LB/proxy tras instalarlo → debugueo por SSH sin password. Retroactivo: ya instalada en EU-LB-01 (server 8, password root dado por el usuario; sshpass disponible en el main). Desplegado a prod.
2. **Fix estructural del empaquetado LB** (Makefile): `LB_FILES_TO_REMOVE` ya NO excluye las clases CLI que el crontab llama (CacheEngineCronJob, SeriesCronJob, BackupsCronJob, EpgCronJob, ProvidersCronJob, UpdateCronJob, CacheHandlerCommand, domain/Epg/EPG.php) — el CronGenerator genera el MISMO crontab para main y LB (tabla `crontab` compartida) así que el payload LB las necesita. Solo quedan excluidas las main-only reales (MigrateCommand, BalancerCommand, RootMysqlCronJob, gzip.conf). Nuevo `LB_CRON_CLASSES` + paso ENSURE en `lb_copy_files` y `lb_update_copy_files`: el delta LB incluye SIEMPRE esas clases (aunque no cambien entre tags) → los LBs ya instalados nunca más quedan con "Unknown command" y sin caché de streaming. **Pendiente: la próxima release (2.0.16) llevará el delta LB corregido; los LBs existentes ya tienen las clases desplegadas a mano.**

## 🆕 2026-12-15 (noche 4) — Diagnóstico streaming: "transmitiendo pero no reproduce" en el LB — 3 bugs encontrados y arreglados

**Reporte**: los 2 canales live (Bein Xtra, RT France) en EU-LB-01 aparecían como transmitiendo pero no reproducían (ni el player HLS ni el .ts), "se trancan a cada rato". Empezó tras las actualizaciones del LB (2.0.14+2.0.15 por señales).

**Investigación** (SSH al LB habilitado con sshpass — password root dado por el usuario):
1. **`-re` en los ffmpegs HLS (read_native_hls=1)**: el ffmpeg pace la lectura a 1x y **se PAUSA cuando el live edge del CDN tiene jitter** (log: "Resumed reading at pts ... after a lag of 7.468s"; pausas de 7.5s medidas) → producción a 0.67x (2 seg/30s) → el player se tranca. **Experimento decisivo en el LB**: mismo ffmpeg CON -re = 4 seg/65s; SIN -re = 7 seg/65s. **FIX: `settings.read_native_hls=0`** → producción 1.0x (3 seg/30s) en ambos streams. Relanzar monitores+ffmpeg tras el cambio (los monitores UyPanel[{stream_id}] reconstruyen el comando al arrancar; matar monitor+ffmpeg y dejar relanzar).
2. **`read_buffer_size=8192` (insano; el dump decía 256000)**: el bucle de entrega de live.php lee read_buffer_size bytes por iteración + sleep(1s) upstream → entrega .ts a ~350 KB/s (menos que el bitrate de 522 KB/s) → buffering en apps IPTV. **FIX: `settings.read_buffer_size=2000000`** → entrega .ts 637 KB/s (localhost LB verificado).
3. **El payload LB NO incluye clases CLI que el crontab del LB llama** (el CronGenerator lee la tabla `crontab` de la BD COMPARTIDA → mismo crontab para main y LB, pero el empaquetado LB excluye "main-only"): faltaban CacheEngineCronJob, SeriesCronJob, BackupsCronJob, EpgCronJob, ProvidersCronJob, UpdateCronJob (¡¡el LB no podía auto-actualizarse por cron!!) y CacheHandlerCommand → "Unknown command" silencioso cada minuto → **la caché de streaming del LB (tmp/cache/streams, cache_complete) NUNCA se generó desde la reinstalación del 9-Dec** → auth en fallback BD remota. **FIX: desplegadas a mano al LB** (scp desde el repo) → cache_engine OK (819 streams + cache_complete). **⏭️ ESTRUCTURAL: el empaquetado LB debe incluir TODAS las clases que el crontab llama** (revisar el Makefile/CI del payload LB y el delta LB).

**Verificación final**: producción 1.0x ambos streams ✓; entrega .ts 637 KB/s ✓; entrega HLS (segment.php) 2 MB/s ✓; caché del LB completa ✓. El player HLS del admin usa `/admin/live?uitoken=...` (ruta que en el main da 404 por puerto 80/443 — el player del panel merece revisión aparte; el usuario prueba con /play/{token}/m3u8 que SÍ funciona).

**Gotchas nuevos**:
- Los procesos `UyPanel[N]` del LB son los MONITORES PHP por stream (N = stream_id), NO el cache_handler.
- El ffmpeg con `-re` + HLS live + jitter del CDN = pausas "after a lag of Xs" (ffmpeg 8.0) → stalling del player. read_native_hls=0 lo evita.
- `ss -tn` Recv-Q megabytes en sockets CDN del ffmpeg = el proceso dejó de leer (congelado).
- strace instalado en el LB (apt).
- El settings `read_buffer_size` controla el chunk del bucle de entrega .ts (live.php) — con el sleep(1s) upstream, el throughput ≈ read_buffer_size por segundo.

**Pendiente**: fix estructural del empaquetado LB (clases CLI) + release; mejora SSH keys al registrar LBs (pedida por el usuario); revisar la ruta /admin/live del player admin.

## 🆕 2026-12-15 (noche 3) — Release 2.0.15 publicada + main y LB actualizados

**Motivo**: el delta 2.0.14 (que el update diario de medianoche aplicaría al main) contenía `ResellerPostController.php` y `footer.php` reseller con el contenido PREVIO a los fixes de hoy → los habría revertido. Se publicó 2.0.15 (commit bump `a7963ab4`, release sin assets, CI `49652102753` verde con 5 assets).

**Delta 2.0.15 auditado**: md5 OK; contiene EXACTAMENTE los 7 ficheros del día (AppConfig bump 2.0.15, reseller_api_actions, ResellerPostController, admin post.php, admin users.php, footer reseller, post.scripts.php) con los fixes dentro (grep rPayload/rBlockJBox/block_message ✓).

**Flujo de update REAL (descubierto, corregir la nota vieja)**:
- `cron:update` (DIARIO 00:00, `0 0 * * *`) NO aplica nada: solo detecta y guarda `settings.update_data` (banner de la UI).
- Quien aplica es `console.php update update`: descarga el delta de la versión SIGUIENTE (`getNextVersion` = paso a paso, NUNCA salta versiones), verifica md5, status=5 y lanza el updater python (`/home/uypanel/update`) en background; el updater llama `update post-update` (migraciones + updateCodes + `servers.uypanel_version` + **señal de update a los LBs si `auto_update_lbs`=1**).
- **Main 2.0.13→2.0.15**: no necesitó delta (ya tenía todo desplegado a mano) → bastó desplegar `AppConfig.php` (bump) + `console.php update post-update` (sincroniza `servers.uypanel_version`, regen codes, y mandó señal al LB). Los errores sudo del post-update manual (sysctl/daemon-reload) son inofensivos (pasos ya aplicados).
- **LB 2.0.13→2.0.15**: el post-update del main le mandó señal → el LB aplicó solo el delta 2.0.14 (lo que le faltaba: auto-reinicio etc.); segunda señal → delta 2.0.15. Ambos pasos automáticos vía señal, sin SSH.
- **Estado final**: main 2.0.15 ✓, EU-LB-01 2.0.15 ✓ (ambos status=1, LB HTTP 200, footer del panel v2.0.15 verificado en navegador con QA temporal borrado).
- **Pendiente**: mañana verificar `SELECT * FROM streams_logs WHERE action='AUTO_RESTART'` (los 2 canales live corren en el LB, ya con el fix) y que Bein Xtra/RT France reinicien a las 12h de `stream_started`.

## 🆕 2026-12-15 (noche 2) — Fix: prompt de motivo de bloqueo faltaba en las TABLAS de users + auditoría de las 5 mejoras

**Reporte del usuario**: deshabilitó un reseller y NO apareció el prompt del motivo. **Causa**: el prompt (jBox "Block user") solo estaba en `searchAPI` (búsqueda rápida del topbar, footer admin); los botones Disable de la tabla de users llamaban `api(id,'disable')` directo (sin prompt, sin `message`). **Fix** (commit `19c489c2`, desplegado a prod): la `api()` local de `users.php` (admin) y la del bloque users del footer reseller ahora abren el mismo jBox y pasan `&message=`; `reseller_api_actions.php` (disable del API reseller) acepta `message` y el `enable` limpia `block_message` (paridad con admin api.php). El usuario debe re-hacer el disable para dejar el motivo (o setearlo por BD).

**Auditoría E2E de las 5 mejoras** (usuarios QA temporales `qa_block_parent`/`qa_block_child`/`qa_popup_admin` + línea `qa_ip_test`, TODOS borrados):
1. **Mensaje de bloqueo** ✓: disable con mensaje vía API admin Y reseller → BD `block_message` seteado; login reseller del bloqueado muestra el motivo (probado con 2 mensajes distintos); enable limpia el mensaje. Prompt ahora en tabla admin + tabla reseller + topbar search.
2. **Mensajes directos** ✓: `api?action=reg_user&sub=message` inserta en `users_messages`; el dashboard del reseller muestra `adminMessagesModal` con el texto (auto-open + mark-on-show validado en 2.0.14).
3. **Exceso de IPs** ✓ E2E real: línea con 6 IPs distintas en 24h (rows sintéticas en `lines_activity.user_ip`) + `console.php cron:cache_engine` → `admin_notes` recibió `[AUTO-IP ...] IP WARNING: 6 distinct IPs...`. NOTA: el cron manual imprime `kill: Operation not permitted` (inofensivo, gotcha conocido) y completa ("Cache updated!").
4. **Copiar datos** ✓: botones Copy Data en prod (tablas admin+reseller), plantilla `line_copy_template`=NULL → default español; popup post-creación validado E2E en navegador (sesión anterior del mismo día).
5. **Auto-reinicio 12h** ✓ parcial: settings ON/12h ✓, StreamsCronJob con AUTO_RESTART desplegado en el main ✓. **El LB (EU-LB-01, donde corren los 2 canales live) sigue en 2.0.13**: el `cron:update` corre DIARIO a las 00:00 (`0 0 * * *`, NO cada minuto como decía la nota anterior) → el LB aplicará 2.0.14 a medianoche y el auto-reinicio arrancará entonces. Verificar mañana: `SELECT * FROM streams_logs WHERE action='AUTO_RESTART'` (columna `date`, no `time`) + `uypanel_version` del server 8.
- **Gotcha nuevo**: los endpoints `/api` y `/table` de AMBOS paneles exigen header `X-Requested-With: XMLHttpRequest` (curl sin él → 200 vacío); jQuery siempre lo manda.

## 🆕 2026-12-15 (tarde) — Popup post-creación de línea con credenciales + botón copiar

**Pedido por el usuario**: al crear una línea/demo quería un popup con las credenciales y botón de copiar para enviárselas al cliente (en la sesión 2.0.14 se implementó el botón "Copy Data" en las TABLAS, no un popup tras crear — aclarado al usuario). Decisión: ambos paneles, solo al CREAR (no al editar).

**Implementación** (commit `61a8f425`, desplegado a prod a mano, 3 ficheros):
- Backend: `ResellerPostController` (case 'line') y `Views/admin/post.php` (case 'line') devuelven en el JSON de éxito —solo si NO viene `edit`— `line: {username, password, exp_date}` leído de la línea recién insertada (`UserRepository::getLineById(insert_id)`).
- Frontend: `callbackForm()` (reseller `layouts/reseller/post.scripts.php`, admin `post.php` modo JS) intercepta `rData.line` → modal Bootstrap "Line Created" con el texto generado desde `line_copy_template` (misma lógica que el botón Copy Data de la tabla: `buildLineCopyText` + placeholders + M3U; URL reseller honra `reseller_dns`). Botón "Copy Data" (Clipboard API + fallback execCommand + toast) y "Close" → navega a `rData.location` (en `hidden.bs.modal`). Modal `data-backdrop="static"`, se auto-destruye al cerrar. Vars de plantilla/URL solo emitidas en `$_PAGE == 'line'` (evita coste en otras páginas).
- **Validación E2E real** (usuarios QA temporales `qa_popup_test` id24 grupo2 / `qa_popup_admin` id25 grupo1, BORRADOS junto con sus líneas 23-26 y logs): curl → JSON con `line` en create y SIN `line` en edit (ambos paneles) ✓; navegador real reseller: crear demo → modal con texto de plantilla ✓ → Copy Data → clipboard + toast ✓ → Close → tabla con banner ✓; navegador real admin (bouquet requerido: el flujo admin exige `bouquets_selected` no vacío, a diferencia del reseller que cae a los del paquete) → modal ✓ → Close → tabla ✓.
- **Gotchas**: (1) el flujo admin `LineService::process` devuelve STATUS_INVALID_INPUT si `bouquets_selected` está vacío — el formulario admin requiere seleccionar bouquets a mano; (2) el POST admin de prueba necesita login por code `uypaneladmin` + usuario del grupo 1; (3) `lines` es palabra reservada en MariaDB 11.8 (backticks en SQL a mano).
- **Pendiente**: entra en la próxima release (bump 2.0.15 cuando el usuario decida); el delta debe llevar los 3 ficheros.

## 🆕 2026-12-15 (noche) — 5 mejoras de administración (pedidas por el usuario)

**Desplegadas a prod a mano (18 ficheros + 4 migraciones aplicadas y registradas). Commits: `256c683d` (1+2), `5cfdd460` (3), `64df33ba` (4+5).**

1. **Mensaje personalizado al bloquear** (`users.block_message`, migración 002): el disable de un user (fila o API) acepta un motivo opcional (prompt jBox en `searchAPI` del footer admin); se muestra en el login admin Y reseller bajo el aviso genérico de cuenta deshabilitada. Enable lo limpia; re-bloquear sin mensaje lo reemplaza. La barra multi-select de users.php es código muerto (no existe el HTML) — el handler multi de api.php soporta `message` igualmente.
2. **Mensajes directos admin → resellers** (`users_messages`, migración 003): acción "Send Message" en la fila del reseller (api.php rButtons + `sendMessage()` en footer.php). El panel reseller muestra un modal con los mensajes no leídos en CADA página (`layouts/reseller/modals.php` consulta + flag JS `rUnreadAdminMessages`; `layouts/reseller/footer.php` auto-abre y POSTea `post?action=mark_messages_read` → `ResellerPostController` marca `read_at`). Mark-on-show (no re-aparece).
3. **Advertencia automática por exceso de IPs** (`CacheEngineCronJob::warnExcessIPs`): si una línea usa >5 IPs distintas en 24h (ventana del reporte lines_per_ip), se añade a `admin_notes`: `[AUTO-IP fecha] IP WARNING: N distinct IPs...` con dedup 24h por marcador. Decisión del usuario: IPs distintas 24h (no simultáneas estrictas). **SUPERSEDIDO 2026-12-18 (5)**: ahora bloquea (disable + rotación de password + mensaje al reseller), umbral ≥5 — ver entrada al inicio.
4. **Copiar datos de línea (WhatsApp-ready)** (`settings.line_copy_template`, migración 004): botón "Copy Data" en las tablas de líneas admin (table.php, ambas variantes de botones) y reseller (includes/api/reseller/table.php). Texto generado en JS desde la plantilla configurable en Settings (General, junto a Message of the Day) con placeholders `{USERNAME} {PASSWORD} {SERVER_URL} {M3U_URL} {EXPDATE}`; vacío → default español en `AppConfig::LINE_COPY_TEMPLATE_DEFAULT`. URL del reseller honra `reseller_dns` (misma lógica que el modal de descarga). Clipboard API con fallback execCommand.
5. **Auto-reinicio de streams** (`settings.auto_restart_streams`=1 default ON + `auto_restart_streams_hours`=12, migración 005): `StreamsCronJob` reinicia streams live cuyo `stream_started` supere las horas configuradas, con `StreamProcess::startMonitor($id, true)` (el MISMO camino que el botón Restart — el monitor mata el ffmpeg viejo y arranca fresco, `stream_started` se refresca solo), **lote máx 10/ciclo** (el cron corre cada minuto), saltando on-demand sin clientes. Guard anti-loop: exige pid vivo (`isStreamRunning`). Log `AUTO_RESTART` en streams_logs (si save_restart_logs). Switch + horas en Settings (sección streaming); el boolean está en la lista de normalización de `SettingsService::edit` (sin eso, unchecked guardaría 'on'→0 y nunca se podría apagar).

**DESCUBRIMIENTO CLAVE del diagnóstico de #5**: los 2 canales live del panel (Bein Xtra id=1, RT France id=2) corren en el **EU-LB-01 (server_id=8, 164.37.105.75)**, NO en el main. Bein Xtra llevaba >24h encendido. El `cron:streams` del main no los ve (filtra server_id=SERVER_ID) — el fix debe llegar AL LB: **el LB auto-actualiza por su cron:update (reporta 2.0.12, vivo, chequea cada minuto)** → al publicar la release con el fix, el LB lo aplica solo. Alternativa: SSH manual al LB (sin creds almacenadas en bin/install/ para el server 8; solo quedan jsons de servers viejos 2/3/5). Los 816 rows con pid en server 1 son VOD (películas/series) con pids stale — NO canales live.

**Validación en prod** (usuarios QA temporales `qa_admin_feat`/`qa_reseller_feat`, borrados): bloqueo con mensaje visible en ambos logins ✓; modal de mensaje + mark-as-read ✓; advertencia IP añadida y dedup ✓; botón copiar + plantilla + URL (`https://panel.orbeplay.store:443/`) en el navegador real ✓; guardado de settings con los campos nuevos sin tocar otros booleans ✓. Gotcha de prueba: el endpoint `/table` exige header `X-Requested-With: XMLHttpRequest` (jQuery lo manda; curl sin él devuelve vacío).

**Pendiente**:
- ✅ **Release 2.0.14 publicada** (2026-12-15 noche): bump `9033b3c3` antes del push ✓, release sin assets (CI `49642542863` verde, 5 assets) ✓, delta main+LB auditado (md5, versión 2.0.14, migraciones + fix presentes; el delta LB lleva StreamsCronJob/SettingsService/migraciones) ✓, changelog.json en UyPanel_Update (`38c2e04`) ✓.
- ⏭️ Tras el update del LB (su cron:update, ~24 h): verificar `SELECT * FROM streams_logs WHERE action='AUTO_RESTART'` y que Bein Xtra/RT France reinicien (stream_started fresco).
- ⏭️ Actualizar AGENTS.md/credenciales: el código admin actual es `uypaneladmin` (el `7JDEeDMG` de la doc murió con la BD vieja) — ya corregido en AGENTS.md/STATE.md.

## 🆕 2026-12-15 — Bug: "líneas sin credenciales con expiración ilimitada" (zombis del cron de actividad) — fix desplegado

**Reporte del usuario**: dos líneas sin credenciales que él no creó; expiración ilimitada; borró una y dejó la otra (id 15) para investigar.

**Causa raíz (carrera delete vs cron:activity, heredada del upstream)**: `ActivityCronJob` importaba la actividad pendiente de `tmp/logs/activity` con `INSERT INTO lines(id,last_ip,last_activity,last_activity_array) ... ON DUPLICATE KEY UPDATE` — si la línea fue borrada mientras su actividad seguía sin importar (ventana ≤ 60s, el cron corre cada minuto), el INSERT **re-creaba la fila** solo con esos 4 campos: username/password/member_id/exp_date/created_at NULL → línea fantasma **enabled, sin credenciales y expiración ilimitada**. `deleteLine()` (admin.php) anonimiza actividades YA importadas (`UPDATE lines_activity SET user_id=0`) pero no puede alcanzar las pendientes en el fichero.

**Reconstrucción forense de la zombi 15** (todo verificado en BD):
- 22:24:38 — `jreseller` (reseller de prueba de la sesión 2.0.6 del 2026-11-15) crea la línea 15 por el API reseller (`users_logs` id=16: `XKdCj8sUkz`/`AYmxy6f2Cb`, +30 días, package 2).
- 22:24:43-54 — playback de prueba con curl desde el propio server (activity 29, stream 1, 11s).
- ~22:24:55-22:25:01 — prueba `delete_line` del API → `DELETE FROM lines WHERE id=15`.
- 22:25:02 — `cron:activity` importa la actividad pendiente → **zombi 15** (created_at NULL prueba que no fue el flujo normal de creación; `updated`=22:25:02 = momento del INSERT del cron).
- La zombi 16 (idem: creada 22:49:46, playback 22:50:00 = activity 32, borrada ~22:50) también se resucitó → **las 2 líneas sin credenciales que vio el usuario eran zombis 15 y 16**; él borró la 16 (su activity 32 quedó `user_id=0` por el anonimizado de `deleteLine`; la 29 de la zombi 15 conserva `user_id=15` — prueba cerrada).
- La limpieza de fin de sesión ("líneas de prueba 11-15 eliminadas" en STATE.md 2.0.6) no las vio porque filtra por username/member_id y las zombis tienen esos campos NULL.
- La zombi se propaga a la caché: `line_c__` (clave con credenciales vacías) + `line_i_15` — **inerte** (el guard de `getUserInfo` bloquea credenciales vacías antes de mirar la caché; la ruta SQL `username=? AND password=?` nunca matchea NULL). No es explotable para streaming; es corrupción de datos + alarma en el panel.

**Fix** (`src/cli/CronJobs/ActivityCronJob.php`, commit `2afaf9c6`, desplegado a prod a mano):
1. El upsert se sustituye por `UPDATE lines SET last_ip/last_activity/last_activity_array WHERE id=?` por entrada — una fila inexistente no tiene nada que actualizar → **imposible resucitar** (cierra la carrera por completo, sin TOCTOU).
2. `parseLog()` comprueba existencia de la línea antes de importar: si fue borrada, la actividad se registra con `user_id=0` (misma convención que `deleteLine`) y no entra en el update.

**Validación en prod** (con el fichero ya desplegado): Test A — línea 18 creada + activity file + DELETE + `cron:activity` manual → 0 filas resucitadas, activity con `user_id=0` ✓. Test B — línea 19 existente → `last_ip/last_activity/last_activity_array` actualizados + activity con su user_id ✓. Datos de prueba eliminados.

**Pendiente**:
- ✅ Zombi 15 borrada (2026-12-15, con confirmación del usuario); activity 29 anonimizada a `user_id=0`; `cron:cache_engine` limpió `line_c__` y `line_i_15` al ciclo siguiente. `lines` queda con las 5 líneas reales (1, 8, 9, 10, 17).
- ✅ **Release 2.0.13 publicada** (2026-12-15): bump `0772d051` antes del push ✓, push a main ✓, `gh release create 2.0.13` SIN assets (el CI los sube: run `49635673524` verde, 3m07s, 5 assets) ✓, changelog.json en UyPanel_Update actualizado y pusheado (`61b76f4`) ✓. **Delta auditado**: md5 == hashes.md5 ✓, AppConfig `2.0.13` ✓, fix presente (0 upserts, UPDATE + check existencia + user_id=0) ✓. NOTA: `update.tar.gz` y `loadbalancer_update.tar.gz` son byte-idénticos en esta release — LEGÍTIMO (el delta lleva solo 2 ficheros presentes en ambos payloads; ya pasaba igual en 2.0.12).
- ⏭️ Flaw upstream relacionado NO tocado (decisión de mantener el cambio enfocado): `parseLog()` procesa solo la PRIMERA entrada del fichero por ciclo y hace `unlink` del resto → se pierden actividades cuando >1 conexión cierra en el mismo minuto (afecta a stats de lines_activity, no a la integridad de lines). Decidir si se cambia el comportamiento.

## 🆕 2026-12-10 — Fix: access codes no se migraban con el asistente SSH (release 2.0.12)

**Reporte del usuario**: clonó el repo en un server nuevo (178.104.8.224, payload 2.0.11), corrió el wizard SSH (XUI.ONE, BD `xui`, 66 tablas/622 MB) e importó todo — pero el panel abrió con el código aleatorio de la instalación (`wVKVqyga`) en vez de los codes del panel viejo.

**Causa raíz**: el checklist por grupos del wizard (2.0.11) no ofrecía `access_codes` — ni en `$rGroupDefs` (setup.php) ni en `$rGroupMapXUI`/`$rGroupMapLegacy` (migration_logic.php). En modo wizard las opciones son `group:*` → expandidas a tablas; sin grupo, `access_codes` nunca entraba en `$rMigrateOptions` y el bloque de migración de codes (`if (in_array('access_codes', ...))`) no se ejecutaba. La ruta legacy (checklist por tabla) sí lo tenía — regresión del wizard.

**Fix** (3 ficheros, commit `71e63b2e`, release 2.0.12):
- `src/public/Views/admin/setup.php`: grupo `'access_codes' => array('Access Codes (Panel Login)', ...)` al inicio de `$rGroupDefs` (aparece marcado por defecto cuando la BD migrate tiene codes; en fuentes legacy XC-VM la tabla no existe → count 0 → no se muestra).
- `src/cli/migration_logic.php`: `'access_codes' => array('access_codes')` en `$rGroupMapXUI`; `'access_codes' => array()` en `$rGroupMapLegacy`.
- `src/core/Config/AppConfig.php`: bump 2.0.12.

**Despliegue**:
- GitHub: release 2.0.12 publicado (UyPanel.zip + update.tar.gz + LB payloads + hashes.md5, verificados con `md5sum -c`); delta auditado (3 ficheros, versión interna 2.0.12). Changelog.json actualizado en UyPanel_Update.
- Prod (198.27.81.133): los 3 ficheros copiados a mano (2.0.11 → 2.0.12), permisos 644 uypanel:uypanel.
- Server clonado (178.104.8.224): hotfix de los 3 ficheros + migración de access codes ejecutada. **Gotcha de quoting SSH**: `printf '["access_codes"]'` a través de `ssh '...'` pierde las comillas → el options file quedó `[access_codes]` (JSON inválido) → `json_decode` = null → `?: array()` → count 0 → **fallback a migración FULL** (`$rXUITableList`). No destructivo (re-import idempotente desde `uypanel_migrate`), pero NO es lo que se pidió — al lanzar `console.php migrate` a mano por SSH, escribir el options file con comillas escapadas dobles o base64.

**Resultado en el clon (verificado)**: `uypanel.access_codes` = 5 codes XUI (`fk9BQ46WZ1c71HVo` admin type 0, `C9Rd8EzRS6KEO4L5` reseller, `NyOoQLqxTechSup`, `x9access9x`, `99access99`); `codes/*.conf` regenerados por `updateCodes()` (wVKVqyga.conf eliminado); nginx recargado vía signal `reload_nginx` (cron root_signals); GET externo `http://178.104.8.224/fk9BQ46WZ1c71HVo` → **302 → /login**; code viejo → 404. La migración full quedó corriendo como remedio (re-importa todo + codes).

**Lección para el wizard**: al añadir tablas nuevas al flujo de migración, recordar AMBOS lados — el checklist (setup.php `$rGroupDefs`) y el mapa (migration_logic `$rGroupMap*`). El grupo solo se muestra si count > 0 en la BD `uypanel_migrate`.

**Cierre de la sesión (migración full en el clon)**: la migración full accidental (remedio) **completó limpia** ("Migration has been completed!", status=2): 1.976 users (incl. qa_admin), 236.095 streams, 234.668 streams_servers, 47.928 lines, 5 access codes, 18 servers, 31 watch folders. Ambos URLs admin (fk9BQ46WZ1c71HVo y x9access9x) responden 302 → login. El bloque de servers **preserva el main local incluso en la ruta full** (líneas 1313/1344: `is_main=0` a los importados, main local conservado) — verificado: `servers.server_ip` = 178.104.8.224 tras la migración.

**Gotchas nuevos (2026-12-10)**:
- **`Admin acces code:` del log imprime el ÚLTIMO code type-0 iterado** (x9access9x, id 18), no el "principal" — la variable `$AdminAccesCode` se sobreescribe en el loop. Los 3 codes admin quedan en la BD igualmente; cualquiera de sus URLs funciona.
- **El proceso migrate se ve como `UyPanel[Console]` en ps** (cli_set_process_title) — grepear `"console.php migrate"` solo encuentra los wrappers bash/sudo. Buscar `UyPanel\[Console\]`.
- **Lanzar `console.php migrate` a mano por SSH**: el options file debe ser JSON válido. `printf '["access_codes"]'` a través de `ssh '...'` pierde las comillas → `[access_codes]` → json_decode null → count 0 → **fallback a migración FULL** ($rXUITableList). Usar comillas escapadas dobles, heredoc o base64.
- **Dotfiles `.migration.*`/`.remote_import.*` borrados en caliente** (~02:48, causa no determinada; patrón consistente con unlink desde proceso no-root: el `.migration.log` root-owned sobrevivió por el sticky bit de tmpfs 1777). La migración no se afectó, pero sin `.migration.pid` la UI no puede matar el proceso y un trigger nuevo lanzaría una migración CONCURRENTE → recrear a mano: `printf "PID" > tmp/.migration.pid; printf "1" > tmp/.migration.status; chown uypanel:uypanel ambos`.
- **QA admin en el clon**: `qa_admin` (id 3996, grupo 1 Administrators, password qa_password) creado vía script PHP efímero con el bootstrap del panel (`UyPanel_Bootstrap::boot(CONTEXT_CLI)` + `includes/admin.php` → verifyPostTable + cryptPassword + prepareArray — mismo camino que setup.php). Login verificado por HTTP. **El POST de login requiere el campo `login`** (el botón submit) — sin él la página solo re-renderiza sin error.
- **Probar URLs con GET, no HEAD** (nginx responde 200 vacío a métodos ≠ GET/POST antes de llegar a PHP) — re-aplicado en la verificación externa del code admin.

## 🆕 2026-12-10 — Fix: resellers no veían los packages del admin (release 2.0.11)

**Reporte del usuario**: panel clonado en server nuevo (204.168.220.115, Debian 13, 2.0.10) — los resellers no veían NINGÚN package al agregar una línea (dropdown vacío), aunque el admin los había creado y asignado a los grupos.

**Causa raíz** (confirmada en el server del usuario vía SSH + reproducción en navegador):
- Los 2 packages tenían `is_trial=0` **Y** `is_official=0` (los switches "Enabled" del formulario apagados; el admin cargó créditos/duración pero no activó el tipo).
- El formulario de package deja Trial y Standard **desmarcados por defecto** → el panel permitía guardar un package "sin tipo".
- Ese package **otorga el permiso `create_line`** (`getGroupPermissions` cuenta cualquier `is_line=1`) → el reseller SÍ abre Add Line, pero el dropdown filtra `is_trial && trial || is_official && !trial` → **lista vacía, sin aviso en ningún lado**. El admin lo veía normal en su listado (puntos Trial/Official en gris, fácil de pasar por alto).
- Los grupos SÍ estaban bien asignados (`groups=[2,3]`) — no era un problema de asignación.

**Fixes en código** (5 ficheros):
- `src/domain/Line/PackageService.php`: validación al guardar — package sin `is_trial` ni `is_official` (y no addon) → `STATUS_INVALID_TYPE` (constante ya existía, 39). Aplica a UI y REST API.
- `src/public/Views/admin/post.php`: mensaje de error claro en el formulario: "The package needs at least one type enabled: Trial or Standard...".
- `src/public/Views/admin/packages.php`: badge rojo "disabled" con tooltip en el listado para packages sin tipo (visibles para el admin).
- `src/domain/User/GroupService.php::deleteById()`: **bug de precedencia real** — `if ($rKey = array_search(...) !== false)` asignaba `true` a $rKey y hacía `unset($groups[1])` (borraba el índice 1, NO el grupo indicado) → al borrar un grupo podía quitar de los packages el grupo EQUIVOCADO (p. ej. `groups=[3,2]`, borrar 3 → quedaba `[3]` perdiendo el 2). Corregido con búsqueda normalizada + unset del key correcto + guard `is_array` para groups NULL.
- `src/includes/admin.php::getPackages()`: guard contra `groups` NULL/inválido (json_decode → null → TypeError fatal de PHP 8 en in_array) — un package con groups NULL rompía TODO el dropdown del reseller.

**Validación**: `php -l` en los 5 ficheros + test CLI (4 casos: inválido→39, válido→SUCCESS+insert, getPackages con groups NULL sin fatal, deleteById `[5,2]`→borrar 5→`[2]`) — todos PASS. Registros QA borrados.

**Remedio inmediato en el server del usuario** (204.168.220.115): `UPDATE users_packages SET is_official=1 WHERE id=1` ("1 Mes 3 conex": 1 crédito/1 mes) y `SET is_trial=1 WHERE id=2` ("Demo dia": 1 día). Verificado en navegador: reseller (grupo 2) ve "1 Mes 3 conex" en Add Line y "Demo dia" en el modo trial. Usuario QA `qa_fix_test` borrado tras la prueba.

**Nota**: el server del usuario corre 2.0.10; el fix de código llega con 2.0.11 (junto con el asistente de migración SSH). Este server (198.27.81.133, 2.0.9) recibió los 5 ficheros corregidos copiados a mano (opcache revalida solo).

## 🆕 2026-12-09 — Asistente de importación desde servidor antiguo por SSH (primer arranque)

**Qué es**: paso nuevo en la página de setup (primer arranque post-instalación) que conecta por SSH root al server viejo (XUI.ONE/UyPanel/XC-VM), detecta el panel, lee su config y vuelca la BD remota en streaming a `uypanel_migrate` — sin dump manual. Después el checklist existente de `console.php migrate` importa lo seleccionado.

**Archivos** (4, en el repo, pendiente de release 2.0.11):
- `src/cli/Commands/RemoteImportCommand.php` (NUEVO): comando CLI `remote_import` (auto-registrado por CommandRegistry).
- `src/cli/remote_import_logic.php` (NUEVO): worker SSH — detecta panel (`/home/xui/config/config.ini` → XUI.ONE, `/home/uypanel/config/config.ini` → UyPanel, `/home/xtreamcodes/iptv_xtream_codes/config.ini` → XC-VM), parsea `database=` + credenciales `[Encrypted]`, auth MySQL en cascada (unix_socket root → creds del config → password MySQL opcional del formulario), limpia `uypanel_migrate` (DROP TABLE, el usuario del panel no tiene CREATE DATABASE), y streama el dump. Estado en `tmp/.remote_import.status` (JSON: phase detect/dump/done/error + bytes/progress/log); opciones en `tmp/.remote_import.json` (chmod 600, **se borra justo tras el auth SSH** — las credenciales nunca persisten).
- `src/cli/migration_logic.php` (MODIFICADO): modo wizard con claves `group:*` en `.migration.options` → expande a tablas + **filtro por tipo de stream** (1=live,3=creados / 2=películas / 4=radio / 5=series) con JOINs en `streams_servers`/`streams_options`/`streams_episodes` (excluye huérfanos); `providers` añadido a `$rXUITableList` por defecto; **remapeo de servidores** en modo wizard: el main del origen mapea al main local (preservado), los LB se importan con IDs nuevos y `streams_servers.server_id`/`parent_id`/`lines.force_server_id`/`streams.tv_archive_server_id`/`vframes_server_id` se remapean vía `$rServerMap` (sin mapeo → fila saltada). La ruta legacy (tablas sueltas, sin `group:`) queda intacta.
- `src/public/Views/admin/setup.php` (MODIFICADO): endpoint AJAX `?remote_update=1` (status JSON), POST `remote_import` (escribe opciones + lanza `console.php remote_import` en background), tarjeta "Import from an Old Server (SSH)" (host, puerto, password root, password MySQL opcional, checkbox "usar backup existente"), vista de progreso con polling (fase + MB + barra; done → reload; error → mensaje + botón volver), y **checklist por tipo de contenido** (grupos con counts reales: Líneas, Resellers, Bouquets, Categorías, Live, Radio, Películas, Series+Episodios, MAG, E2, Proveedores, LBs, EPG, Blocked, Tickets, Perfiles, Watch Folders → checkboxes `migrate#group:X`). La rama legacy (sin `access_codes`) sigue con el checklist por tabla.

**Dump source (decisión del usuario)**: XUI.ONE guarda dumps en `/home/xui/backups` (mismo formato que mysqldump de la BD `xui`, sin USE/CREATE DATABASE) → si `prefer_backup` está activo (default ON en la UI) se usa el más reciente (`ls -1t *.sql.gz *.sql`); transferencia gzip comprimida con `gunzip -c |` local en el pipe; fallback automático a mysqldump en vivo (`--single-transaction --quick --skip-lock-tables --no-tablespaces --skip-triggers`).

**Gotchas descubiertos en la implementación** (lecciones):
- Un `require` desde un **método de clase** (CommandInterface::execute) hace que las variables top-level del incluido sean **locales al método** — las funciones del archivo con `global $x` resuelven al scope global real (vacío). Solución: `global $rStatus, $rStatusFile, $rOptionsFile;` al inicio del archivo incluido. (Causó `ValueError: Path cannot be empty` silencioso — solo visible en `tmp/logs/error_log.log` base64).
- El cliente `mariadb`/`mysql` **NO lee `MYSQL_USER` del entorno** (solo MYSQL_HOST/MYSQL_TCP_PORT/MYSQL_PWD) → el usuario va en argv (no es secreto), el password por env.
- Streams ssh2 **no-bloqueantes**: `feof()` devuelve true prematuramente → dump truncado a 0 bytes. Usar **modo bloqueante + `stream_set_timeout()`** (funciona en streams ssh2): fread vacío con feof=false = stall (300s), feof=true = EOF real.
- MariaDB ≥10.6: `lines` es palabra reservada (backticks obligatorios en tests).
- El header `/*M!999999\- enable the sandbox mode */` de dumps MariaDB ≥10.11 es inofensivo restaurando en 11.8.
- `opcache.validate_timestamps` default (1) → desplegar PHP a prod = copiar archivos, sin restart.

**Validación E2E** (entorno de prueba `/home/debian/uypanel_test/` = copia de src con config propio → BD `uypanel_test`; harness recreable, ver abajo):
- Motor wizard: dump XUI sintético (24 tablas) → grupos live/movies/series sin radio, huérfanos de `streams_servers` excluidos por JOIN, main local preservado, LB importado con ID nuevo, `force_server_id` remapeado, `streams_options` filtrado por JOIN (2 de 4).
- Ruta legacy intacta: opciones por tabla → 6 streams (radio incluida), sin remapeo.
- SSH real vía Docker (contenedor debian:12 + sshd root + MariaDB + `/home/xui/config/config.ini`): detección XUI.ONE, unix_socket auth, mysqldump en vivo (41.9 MB / 300k filas en 7.3s) y **ruta backup** (`.sql.gz` 8.4 MB streamado y restaurado con la BD origen BORRADA). Rutas de error: host inaccesible, SSH auth fail, MySQL auth fail → status JSON con mensaje claro + opciones borradas.
- Vista: render first-run HTTP 200 con tarjeta SSH + checklist de 16 grupos (`migrate#group:*`).

**Pendiente**:
- ⏭️ Release 2.0.11 (commit + push + payload + changelog.json en UyPanel_Update) — el usuario decide cuándo.
- ⏭️ Desplegar a prod (copiar 4 ficheros a `/home/uypanel/`; opcache revalida solo).
- ⏭️ El usuario aportará MÁS ejemplos de dumps de otros paneles → ampliar el detector (registry de paneles: rutas de config + parser + mapa de grupos). El sistema ya está preparado (arrays `$rPanels` en remote_import_logic, `$rGroupMapXUI`/`$rGroupMapLegacy` en migration_logic).
- ⏭️ Rama legacy de XC v2 original: el checklist por grupos usa tablas XUI; para fuentes legacy el checklist sigue siendo por tabla (los grupos legacy están mapeados en migration_logic pero la UI no los genera aún).

**Harness de prueba** (si se necesita re-crear): copiar `src/` → `/home/debian/uypanel_test/`, `config/config.ini` con BD `uypanel_test` + usuario con grants en `uypanel_test.*` y `uypanel_migrate.*` (localhost Y 127.0.0.1), `mkdir tmp`; dump XUI sintético = extraer CREATE TABLE del dump real (regex `^CREATE TABLE \`name\` \(` hasta `^\) ENGINE`) + INSERTs sintéticos; contenedor SSH fake: `docker run -d --name oldpanel -p 127.0.0.1:2222:22 debian:12 sleep infinity` + openssh-server/mariadb-server + PermitRootLogin yes + config XUI + BD `xui`.

## 🆕 2026-12-08 (noche) — Release 2.0.10: fix de streaming post-reboot propagado

Tras el incidente de arriba (VOD 404 por tmp/cache root-owned tras reboot), el usuario pidió propagar el fix a otros servidores → **push + release completa**:
- **Commits en main** (pusheados a GitHub): `db6769a0` (fix StartupCommand chown tmp), `86b7a403` (bump 2.0.10), `5502f6b4` (fix Makefile hashes.md5).
- **Fix de build descubierto al auditar**: `dist/hashes.md5` acumulaba entradas obsoletas entre builds (los targets añaden con `>>` sin deduplicar) y `make main` NUNCA registraba el hash de `UyPanel.zip` → `md5sum -c` fallaba. Makefile corregido: cada paso purga la entrada previa del mismo nombre antes de añadir + el instalador también se registra.
- **Release 2.0.10** en GitHub con los 5 assets estándar (UyPanel.zip 496MB, loadbalancer.tar.gz 341MB, update.tar.gz, loadbalancer_update.tar.gz, hashes.md5). Auditoría del delta: los 4 payloads contienen el fix (grep chown) y versión interna 2.0.10.
- **changelog.json** en UyPanel_Update actualizado + pusheado (5130ad4) — los paneles existentes lo verán vía cron:update.

## 🆕 2026-12-08 (noche) — Tras el reboot: VOD 404 anti-probe (tmp/cache creado como root por warmCache)

**Síntomas**: tras reiniciar el servidor (el reboot pendiente de la entrada anterior — `who -b` 22:53:59), la URL VOD `/movie/{user}/{pass}/{id}.mp4` daba 404 con cuerpo de nginx aunque el panel mostraba la película encodeada y lista. `player_api.php` con las mismas credenciales respondía 200 auth=1.

**Cadena de causa raíz** (4 eslabones):
1. `/home/uypanel/tmp` es **tmpfs** (fstab, 6 GB) → se vacía en cada reboot de máquina.
2. `service start` hace `chown -R uypanel:uypanel /home/uypanel/tmp` cuando tmp AÚN está vacío; luego `startup` corre **como root** y `UyPanel_Autoloader::warmCache()` (línea 19 de StartupCommand) crea `tmp/cache/` + `autoload_map` como **root:root 755**.
3. `cron:cache` (uypanel, cada minuto) no puede crear dentro los subdirectorios `streams/`, `lines/`, `series/` (mkdir silencioso con @) ni sobrescribir los ficheros root-owned → **subdirectorios inexistentes**.
4. `cron:cache_engine` (uypanel, cada 5 min) escribe vía `file_put_contents` a rutas inexistentes → falla en silencio; los crons root (root_signals/root_mysql) SÍ reescriben `settings`/`servers` cada minuto (efecto secundario de `SettingsRepository::getAll(true)`/`ServerRepository::getAll(true)` → FileCache::setCache) enmascarando el problema. Resultado: sin `stream_{id}` ni `line_c_*` → `auth.php` → `INVALID_STREAM_ID`; y sin `cache_complete` → `CACHE_INCOMPLETE` → **404 anti-probe** (emula nginx por diseño).

**Diagnóstico rápido que funcionó**: `ls tmp/cache/` (faltaban streams/lines/series) → `stat` (root:root 755) → HEAD daba 200 vacío porque nginx devuelve 200 a métodos ≠ GET/POST (`if ($request_method !~ ^(GET|POST)$) return 200;` en nginx.conf — no confundir con un 200 real).

**Fix inmediato**: `sudo chown -R uypanel:uypanel /home/uypanel/tmp/cache` → el siguiente `cron:cache_engine` programado (23:15) completó el ciclo entero (820 streams + 13 lines + series, `cache_complete` escrito, `last_cache_taken=1s`) → VOD 302 → /vauth/{token} → 206 video/mp4 ✓.

**Fix permanente** (commit en StartupCommand, repo + prod): tras `warmCache()`, si euid==0 → `exec('chown -R uypanel:uypanel '.escapeshellarg(TMP_PATH))`. Verificado ejecutando `startup 1` como root: autoload_map/cache/logs quedan uypanel-owned.

**Gotchas/lecciones**:
- `cron:cache_engine force` (padre) sale en silencio con exit 0 sin completar — NO usarlo para regenerar; el cron programado sin args SÍ completa (el `shell_exec("kill -9 ...")` de la rama sin-args mata wrappers cuyo cmdline contiene 'cache_engine' — al lanzar a mano desde shell, el propio wrapper puede morir con "Killed"/"Operation not permitted"; bajo cron es inofensivo).
- Los crons root reescriben `settings`/`servers` como root cada minuto (side-effect de getAll(true)) — tras el chown del directorio, uypanel los reemplaza vía rename sin problema (rename solo exige permiso de escritura del directorio).
- `lines_logs` no registra fallos previos a la resolución de usuario (INVALID_STREAM_ID/CACHE_INCOMPLETE no loguean; con enable_cache el streaming ni conecta a BD para loguear).
- Tras un reboot de máquina hay que verificar `ls /home/uypanel/tmp/cache/` (streams/lines/series presentes + owner uypanel) además del estado del servicio.

## 🆕 2026-12-08 — Incidente: panel caído (nginx/valkey/nginx_rtmp muertos por limpieza de scope de sesión) + scripts contentDownload2 sin +x

**Síntomas**: panel `http://198.27.81.133/7JDEeDMG` sin respuesta (conexión rechazada); `stop.sh`/`restart.sh` de `/opt/contentDownload2` daban "Permission denied" incluso como root. El usuario lo atribuyó al reinicio pendiente por actualización de kernel — **no fue eso** (uptime intacto, 22 días; el kernel 6.12.121 se instaló a las 06:42 por unattended-upgrades y el reboot sigue pendiente).

**Causa raíz 1 (panel)**: valkey, nginx y nginx_rtmp vivían en `session-32.scope` (scope de una sesión SSH vieja de debian, de la era del swap de binarios del 16/11), NO en el cgroup de `uypanel.service`. A las 21:03:32 un `systemctl daemon-reexec` lanzado desde la sesión SSH del usuario + restart de dbus/logind → logind limpió la sesión 32 muerta → **SIGTERM a todo el scope** → los 3 demonios murieron limpios (valkey shutdown OK; nginx/nginx_rtmp unlink de pidfiles). php-fpm ×4, demonios PHP y 2 jobs ffmpeg sobrevivieron (sí están en uypanel.service). El self-heal no reaccionó: RootSignalsCronJob solo reinicia ante 500/502 de `/init`, no ante conexión rechazada.

**Causa raíz 2 (scripts)**: el usuario ejecutó `chmod -x start.sh restart.sh stop.sh` (con MENOS) al clonar el repo → sin bit de ejecución → "Permission denied" incluso como root. Fix: `chmod +x` (aplicado).

**Restauración** (elección del usuario: sin tocar ffmpeg/php-fpm):
- **Valkey**: `systemd-run --system --unit=uypanel-valkey --property=User=uypanel --property=Type=forking --property=PIDFile=/home/uypanel/bin/redis/redis-server.pid …` → **falló**: el redis.conf de prod tenía `server-threads 4` + `server-thread-affinity true` (líneas 59-60, KeyDB-only — el gotcha del skill RESUCITADO: el conf se editó el 16/11 01:08 DESPUÉS de arrancar valkey, que no se reiniciaba desde entonces). Comentadas ambas líneas (backup `redis.conf.bak-keydb-20261208`) → OK.
- **nginx**: con `User=uypanel` + Type=forking → EACCES escribiendo su pidfile (misterio del sandbox de la unidad sin resolver: `touch` como uypanel DENTRO de la unidad sí funciona). Funcionó replicando la invocación del script del servicio: `systemd-run --property=Type=forking --property=PIDFile=/home/uypanel/bin/nginx/logs/nginx.pid sudo -u uypanel nginx` (unit `uypanel-nginx`).
- **nginx_rtmp**: EACCES igual dentro de la unidad (con User= y con sudo-wrapped); **fuera de la unidad funciona** → arrancado a mano y reubicado con `systemd-run --system --scope --unit=uypanel-nginx-rtmp sudo -u uypanel nginx_rtmp` (scope duradero en system.slice).
- **Estado final**: 80/443 (nginx), 6379 (valkey, PONG con auth), 31210 (nginx_rtmp), 1950 (contentDownload2, intacto), ffmpeg ×2 y php-fpm intactos. Panel: 302 → /login → 200 ✓.

**Pendiente/lecciones**:
- Las unidades transitorias NO sobreviven al reboot (correcto: uypanel.service arranca todo en su cgroup al boot). El próximo `systemctl restart uypanel` normaliza todo (mata ffmpeg → hacer en ventana).
- Tras el reboot pendiente, **contentDownload2 NO auto-arranca** (no tiene unit systemd; RESTART.md menciona `iptv-content-download.service` que no existe) → `sudo /opt/contentDownload2/start.sh`.
- **Seguridad**: valkey en `bind *` (0.0.0.0:6379) recibe escaneo constante (log lleno de "SECURITY ATTACK" cross-protocol y clientes cerrados por output buffer); contentDownload2 corre como ROOT en 0.0.0.0:1950 con users.json generado del ejemplo (admin/admin123 por defecto) — cambiar contraseña y considerar firewall/binding a localhost.

## 🆕 2026-11-16 — Reescritura de historial git: autoría unificada + mensajes purgados (los 4 repos)

**Pedido del usuario**: en GitHub aparecían ~11 colaboradores (los devs del proyecto original) y solo deben estar él y Devin. Elegidos vía pregunta: **autoría + mensajes** (purga total), **los 4 repos**, identidad destino **m4sterinfo <jferreira@masterinfo.org>**.

**Diagnóstico previo**: el "colaboradores" que veía el usuario = el **contributors graph** (derivado de la autoría de los commits del historial heredado), NO accesos reales (collaborators API: solo m4sterinfo en los 4 ✓). Autores upstream a mapear: Divarion-D (3 variantes de nombre, 2513 commits), obscuremind (3 emails), Claude <noreply@anthropic.com> (218), babasado, root de 2 servidores viejos, IPTVEX, dependabot, github-actions, copilot-swe-agent, + ~10 más. **Detalle clave (descubierto después)**: el email git del usuario tenía un TYPO (`jferrjferreira@`) — por eso sus commits salían "SIN-VINCULAR" y él no aparecía ni en su propio repo; el email real `jferreira@masterinfo.org` SÍ está vinculado a su cuenta.

**Aplicado** (git-filter-repo, instalado vía apt):
- **Backups previos**: bundles completos de los 4 repos en `/home/debian/history_rewrite_backup/` (UyPanel 426MB, Update 135MB, Binaries 38MB, FFMPEG 66KB) + `mailmap.txt` + `replacements.txt` reutilizables.
- **Mailmap**: TODAS las identidades (humanos + Claude + copilot + dependabot + github-actions + root + GitHub web-merge) → m4sterinfo. Conservados: m4sterinfo y el bot Devin (via trailers Co-Authored-By — intactos tras la reescritura, verificado).
- **Purga de mensajes** (420 mensajes afectados): URLs `github.com/Vateron-Media/XC_VM*` → repos m4sterinfo; `Vateron-Media/XC_VM/XCVM/xc_vm/...` → UyPanel/uypanel; reglas ESPECÍFICAS para los ~6 commits meta del fork (describían la purga con los nombres viejos — sin reglas específicas quedarían sin sentido: "rename xc_vm -> uypanel" → "rename uypanel -> uypanel"); `XUI`/`Xtream` SE CONSERVAN (protocolo estándar IPTV + importador desde otros paneles — uso legítimo en código y docs).
- **Orden**: submódulos primero (Binaries: 3 ramas + 7 tags; FFMPEG: main + 1.0.0) → commit-maps → **commit de gitlinks en el parent** (`e9502bc7`→`442a3fde`: punteros a los SHAs reescritos eadd40a8/4e3dd67) → Update → parent (4337 commits, 2 pasadas por 3 menciones residuales de identificadores `Xcvm*` en mensajes).
- **Push**: force de main + super_admin + tags 2.0.0-2.0.9 (los ~70 tags upstream SOLO locales: reescritos localmente, el remoto nunca los tuvo). Ramas remotas huérfanas de la era upstream en Binaries (claude/*, perf/build-speed era local) — claude/* BORRADA del remoto.
- **Resultado**: 0 menciones en los 4 repos, autor único m4sterinfo (+ bot Devin en Update).

**Gotchas de la operación** (para futuras reescrituras):
- filter-repo **elimina el remote origin en CADA pasada** — re-añadir tras cada una.
- **Git LFS**: el force-push re-introduce TODO el historial como commits nuevos → el pre-receive de GitHub re-valida TODOS los punteros LFS → **rechaza (GH008) si hay objetos unknown**. En este repo había **32 punteros huérfanos** (versiones viejas de database.sql/ffmpeg/redis/maxmind: 404 en el servidor LFS, no locales — quedaron colgados desde el push standalone del desacople, que no re-validó porque fueron commits incrementales). Fix: `--blob-callback` que reemplaza los punteros con OID faltante por un stub de texto → historial auto-consistente → push aceptado (LFS 28/28, 926MB re-subidos). Los stubs solo afectan checkouts de commits viejos (esos objetos no existían ya en ningún sitio).
- El tag 2.0.9 **nunca existió localmente** (lo creó `gh release create` solo en el remoto) → recrearlo apuntando al equivalente reescrito antes del push.
- `kill -0` sin sudo da falso "exited" (EPERM) — verificar con sudo.
- El **contributors graph está cacheado** en GitHub: tras el force-push sigue mostrando los autores viejos (lectura de la API hecha minutos después); se regenera de forma diferida (horas). El historial REAL ya está limpio (verificado por API de commits: todos los commits, incluidos los de la era upstream profunda, con email m4sterinfo y mensajes purgados).

**Verificado**: releases 2.0.1-2.0.9 intactas con assets ✓; clon fresco `--recurse-submodules` resuelve los gitlinks reescritos ✓; LFS smudge OK en el clon ✓; Pages rebuilt ✓; Security Scan ✓; workflows sin triggers en tags (sin tormentas de CI) ✓; **stats/contributors recomputado en los 4 repos: solo m4sterinfo + devin bot** (Update: 79+7, Binaries: 69, FFMPEG: 20+3, main: 554+103) — el email `jferreira@masterinfo.org` ya está vinculado a la cuenta (login resuelto en las stats), cero acción pendiente del usuario salvo esperar el refresco visual de las páginas (caché, horas).

**Corrección de email (misma sesión)**: la identidad usaba un TYPO (`jferrjferreira@` — por eso el usuario nunca aparecía como contributor ni de sus propios commits). El email real es **`jferreira@masterinfo.org`**. Segunda pasada de filter-repo (mailmap `jferrjferreira@→jferreira@`) en los 4 repos + force-push de nuevo; git config global y del repo corregidos (el global quedó corrupto un momento por un comando mal formado del agente — restaurado a `m4sterinfo <jferreira@masterinfo.org>`). Verificado por API: TODOS los commits (incluida la era upstream profunda) con `jferreira@masterinfo.org` en los 4 repos.

**Cierre del contributors graph (misma sesión)**: quedaban 2 fuentes de contribuidores ajenos: (1) **538 trailers `Co-Authored-By`** de Claude/Copilot/dependabot/sourcery/@Blaspt en los mensajes (el regex del purge borró también los de Devin por el lookahead case-sensitive `(?!devin)` — corregido a `(?![Dd]evin)` y restaurados 108/109 vía regla sobre la firma "Generated with [Devin]"); (2) **`CONTRIBUTORS.md`** (fichero del árbol con el equipo original — el desacople rebrandeó las URLs pero conservó los nombres): reescrito con solo m4sterinfo + Devin. **Resultado verificado** (`stats/contributors` recomputado): **m4sterinfo 554 + devin-ai-integration[bot] 103 — claude y Divarion-D DESAPARECIDOS**. El graph web puede tardar horas en refrescar la caché visual, pero los datos ya son definitivos.

**Pendiente para próxima sesión**: confirmar el contributors graph refrescado en las 4 páginas web (darle horas — los datos ya son definitivos); FASE 2 del contrato (eliminar fallback `XC_*` cuando todos los installs ≥ 2.0.9); panel del usuario (178.156.194.122) updates secuenciales 2.0.4→2.0.9; MariaDB 11.8.10 cuando el mirror la tenga; monitoreo del ingest de amagi (stalls de la fuente, no del binario — A/B test hecho; opción: fuente backup para stream 1); stream 2 (rt-fra) con 2 conns CLOSE-WAIT atascadas (no urgente — sigue escribiendo por conn nueva); LB futuro → Debian 13/Ubuntu 24.04; reaper vs proxy #4; borrar `/home/debian/XC_VM.zip` + `xc_vm.tar.gz` (~895MB, decisión del usuario); opcional: aplicar el rename completo del desacople a prod (requiere stop/start — mataría ffmpeg activos, hacer en ventana sin streams).

## 🆕 2026-11-16 — Swap de binarios en prod (zero-downtime) + migración contrato nginx↔PHP `XC_*`→`UY_*` (release 2.0.9)

**Pedido del usuario**: continuar los pendientes del panel — swap de binarios en prod (cosmético) y migración coordinada de los fastcgi_params para eliminar el prefijo `XC_`. Elegidos vía pregunta: prefijo **`UY_`**, swap manual zero-downtime AHORA, release **2.0.9** con la migración.

### Swap de binarios en prod (198.27.81.133) — COMPLETADO
- **29 ficheros** del commit `205a16d9` desplegados: php/php-fpm/phpdbg + 5 extensiones `.so` (igbinary, maxminddb, opcache, redis, ssh2) + nginx + nginx_rtmp + ffmpeg 8.0 (ffmpeg/ffprobe) + `network` + cosméticos (phar.phar, php-config, headers, .reg PEAR). Backup rollback: `/home/debian/bin_backup_2026-11-16/bin_swap_backup.tar.gz` (106MB, perms/owner preservados).
- **Swap atómico en disco**: `install` a `<file>.new` + `mv` (rename) — NO sufre ETXTBSY ni deja ventana sin fichero (mejor que rm+cp). Modos capturados del fichero en prod antes del swap.
- **Procesos vía USR2 (re-exec, zero-downtime)**: 4 pools php-fpm (`kill -USR2` a los masters de `bin/php/sockets/{1..4}.pid`; php-fpm gestiona su pidfile sin el gotcha de nginx; masters viejos salieron limpios), nginx (USR2 → master nuevo 1465382 + QUIT al viejo) y nginx_rtmp (USR2 + QUIT, salió inmediato con 0 conns).
- **Verificado**: inodos de `/proc/<master>/exe` == binarios nuevos en disco; strings `xc_vm|xcvm` = **0** en los 6 binarios clave; panel 200 (80/443); segmentos HLS escribiéndose frescos; los 2 jobs ffmpeg activos NO se tocaron.
- **Cadena auto-resuelta del master viejo**: el master nginx viejo (257723) drenaba atascado en el worker que sostenía los 2 conns `-progress` de los ffmpeg (POST largo, no keepalive idle). Al salir el master viejo (~01:45) se cerraron esas conns → ffmpeg murió → **el watchdog del panel los relanzó solos ~1 min después YA CON EL BINARIO NUEVO** (etime ~1min, sin intervención). El pidfile quedó correcto (1465382); watchdog systemd `uypanel-pidfile-restore` (transient unit) terminó inactivo sin necesidad de restaurar.
- **Lección de diagnóstico**: `kill -0 <pid-ajeno>` sin sudo devuelve EPERM → falso "exited". Verificar siempre con sudo. Y el 404 de player_api NO era nginx: ver lección generate404 abajo.

### Migración del contrato nginx↔PHP `XC_*` → `UY_*` — FASE 1 (release 2.0.9)
- **Emisores** (nginx): `src/bin/nginx/conf/codes/template` (→ `codes/*.conf` de todos los paneles vía `AuthRepository::updateCodes()`), `src/bin/nginx/conf/nginx.conf` (locations player_api/api.php), `lb_configs/nginx.conf` (nginx.conf del LB, viaja en `lb_update`). Los **proxies type-1 NO llevan ninguno** (su nginx.conf solo proxyea; verificado en `bin/install/proxy.tar.gz`).
- **Lectores** (PHP, dual-read UY_ primero + fallback XC_): `src/public/index.php` (Modo A + dispatch API), `src/domain/Auth/AuthRepository.php::getCurrentCode()`, `src/infrastructure/bootstrap/player_session.php`, `player_functions.php`. Los LBs reciben los mismos ficheros PHP (dual-read) pero NO `domain/Auth` (excluido del payload LB — el hook post-update está guardado por `is_main`).
- **Hook post-update** (`UpdateCommand`): `AuthRepository::updateCodes()` tras `MigrationRunner::run()` (solo main) — regenera `codes/*.conf` con UY_ durante el post-update (servicios parados); el start posterior carga todo consistente. Idempotente, corre en cada update.
- **Orden garantizado por diseño**: el pipeline (`update`: stop → extraer → post-update → start) aplica PHP dual-read y confs juntas; PHP acepta ambos contratos → sin ventana de ruptura ni entre panel y LBs (cada nginx habla con su propio PHP).
- **Commit `98471386`** (12 ficheros) + fix colateral: referencias `XC_Autoloader` residuales en `docs/en/development/autoloader.md` (se habían pasado en el desacople).
- **Release 2.0.9**: bump AppConfig ANTES del push ✓, CI run `43787402525` verde (3m14s), 5 assets. **Delta auditado** (lección 2.0.7): md5 == hashes.md5 ✓, AppConfig `2.0.9` ✓, UY_ en los 7 ficheros ✓, 5 `.so` ✓, sin deleted_files ✓. **Delta LB auditado**: nginx.conf con UY_ ✓, sin `domain/Auth` ✓, binarios ✓. El delta 2.0.9 lleva TAMBIÉN los 29 binarios limpios (commits posteriores al tag 2.0.8) → los paneles instalados se ponen al día de binarios + contrato en un solo update.
- **Fase 2 (pendiente, futura release)**: eliminar el fallback `XC_*` del PHP cuando todos los installs sean ≥ 2.0.9 (el panel del usuario va 2.0.4 → updates secuenciales primero).

### Deploy 2.0.9 en prod (manual, zero-downtime) — COMPLETADO
- Prod estaba EXACTO al payload 2.0.8 (verificado contra `7a3c61cc`; solo el string de versión difería: 2.0.7). Copiados a mano los 8 ficheros (6 PHP + `nginx.conf` + `template`, modos 644/550, uypanel:uypanel).
- `codes/*.conf` regenerados con script CLI (bootstrap `CONTEXT_CLI` + `AuthRepository::updateCodes()`) — **ojo: en prod la clase sigue siendo `XC_Bootstrap`** (el payload 2.0.8 es anterior al desacople de nombres; el rename completo llega a prod solo con un delta futuro aplicado con stop/start).
- `nginx -t` OK en ambos → reload de nginx + nginx_rtmp (zero-downtime) → workers nuevos con confs UY_.
- **Verificado end-to-end**: panel 200; `player_api` con credenciales falsas → 404 (correcto, ver abajo); versión de prod = **2.0.9** (el cron de updates no re-descargará). Traza CLI con checkpoints: init.php OK → `$db` OK → `PlayerApiController` instanciado → 404 = `generateError('INVALID_CREDENTIALS')` con debug off.
- **Lección clave (anti-probe)**: `ErrorHandler::generate404()` EMULA la página HTML 404 de nginx (con el padding MSIE) — un 404 con ese cuerpo viene de PHP, no de nginx. `player_api.php`/`api.php` responden 404-nginx-mimic a credenciales inválidas o probes POR DISEÑO. No confundir con fallos de enrutado: para probar el dispatch usar credenciales válidas o trazar por CLI.
- El update estándar en prod NO se usó a propósito: `systemctl stop uypanel` hace `killall -u uypanel` y habría matado los 2 ffmpeg activos.

**Pendiente para próxima sesión**: FASE 2 del contrato (eliminar fallback `XC_*` cuando todos los installs ≥ 2.0.9); panel del usuario (178.156.194.122) updates secuenciales 2.0.4→…→2.0.9 (su delta lleva binarios limpios + contrato UY_); MariaDB 11.8.10 cuando el mirror la tenga; LB futuro → Debian 13/Ubuntu 24.04; reaper vs proxy #4; borrar `/home/debian/XC_VM.zip` + `xc_vm.tar.gz` (~895MB, decisión del usuario); opcional: aplicar el rename completo del desacople a prod (requiere stop/start — mataría ffmpeg activos, hacer en ventana sin streams).

## 🆕 2026-11-16 — Desacople total del proyecto original (sin forks, sin menciones, binarios purgados)

**Pedido del usuario**: que UyPanel_Update y UyPanel_Binaries "ya no tengan nada que ver" con Vateron-Media/XC_VM_Binaries y que no quede NINGUNA mención en los proyectos del panel y relacionados. Elegidos vía pregunta: recrear repos standalone, rebuild de binarios AHORA, reescribir también registros históricos.

**Inventario previo**: 3 repos de soporte eran forks de Vateron-Media/XC_VM_{Update,Binaries,FFMPEG} (0 stars/issues/releases); remotes locales apuntando a Vateron; config stale de submódulos; menciones en docs/scripts/versions.json de los 3 repos de soporte, docblocks VateronMedia_* en 3 libs del panel, skills internos, AGENTS.md; strings embebidas en binarios (`/tmp/xc_vm_build`, `PHP_FPM_USER "xc_vm"`, ffmpeg 8.0 con prefix `/home/xc_vm` + `--extra-version=XCVM` — los ffmpeg 4.0–7.1 del payload son builds XUI, SIN strings xc_vm).

**Aplicado**:
- **Repos recreados standalone** (borrar fork + crear repo nuevo + push historial completo): UyPanel_Update, UyPanel_Binaries (5 ramas + 5 tags), UyPanel_FFMPEG — verificados `fork: false`, sin parent. Descripciones GitHub rebrandeadas. El scope `delete_repo` se autorizó vía device-flow (código EF26-D8BC).
- **Remotes/config**: `upstream` (Vateron) eliminado de UyPanel_Update; submódulos con `origin` → m4sterinfo; entradas stale `submodule.third_party/XC_VM_*` unset; **`.git/modules/third_party/XC_VM_{Binaries,FFMPEG}` renombrados a UyPanel_*** + gitfile pointers actualizados.
- **UyPanel_Binaries**: docs rebrandeados; workflow `sync-xcvm-core.yml` ELIMINADO y `bin/xcvm_extention/` borrado (la extensión Rust NO se usa — verificado: no está en php -m de prod ni en el payload); versions.json sin la entrada xcvm_extention y network.py ahora se descarga del repo UyPanel propio; build scripts con `UYPANEL_DIR`, `/tmp/uypanel_build`, `--with-fpm-user/group=uypanel`, imágenes `uypanel-builder`, volúmenes `uypanel-ccache` (contenido del ccache viejo COPIADO a los nuevos — 137/139MB preservados).
- **UyPanel_FFMPEG**: docs/scripts rebrandeados; imagen `uypanel-ffmpeg`; marker `/etc/uypanel-build-tools`; binarios nuevos con `--extra-version=UyPanel` y banner "UyPanel FFmpeg static builder"; `xtream-codes-4.0-reference.diff` → `legacy-4.0-reference.diff` con headers neutralizados (sin XUI/Xtream Codes); **matriz corregida: label 8.0 → FFmpeg 8.0.3 real** (el 8.1 no matcheaba el bucket 8.0 del panel).
- **UyPanel main**: `XC_Bootstrap`→`UyPanel_Bootstrap`, `XC_Autoloader`→`UyPanel_Autoloader`, `assertRunAsXcVm`→`assertRunAsUyPanel` (39 archivos PHP, lint OK); docblocks de libs; skills y docs es/en reescritos; tools/ (build_ffmpeg, test-install) limpios.
- **AGENTS.md** (local): 11 menciones reescritas.
- **Sistema**: `/etc/ld.so.conf.d/99-xc_vm-local.conf` → `99-uypanel-local.conf` (+ldconfig); crontab huérfano `/var/spool/cron/crontabs/xc_vm` eliminado (usuario inexistente, rutas muertas — cron lo ignoraba).
- **Rebuild binarios** (Docker): debian_13 + ubuntu_24 (tests 25/25 ✓) y **ffmpeg 8.0.3 debian_13** (tests ✓, muxers HLS/segment/TTS, DTS decode, RTMP, TLS). Verificado con strings: **0 menciones** en php/php-fpm/phpdbg/nginx/nginx_rtmp/opcache/ssh2/network/ffmpeg/ffprobe; `PHP_FPM_USER "uypanel"`.
- **Payload actualizado** (commit `205a16d9`): 29 archivos binarios reemplazados en `src/bin/` (503 copiados, el resto byte-idéntico); `bin/distros/{debian_13,ubuntu_24}.tar.gz` refrescados en prod (uypanel-owned).

**Decisiones documentadas**:
- **fastcgi_params `XC_SCOPE`/`XC_CODE`/`XC_API` se CONSERVAN**: son el contrato interno nginx↔PHP presente en las confs generadas (`codes/*.conf`) de TODOS los paneles y LBs instalados; renombrarlos exige migración coordinada en el pipeline de updates (regenerar confs + reload en panel y LBs, orden estricto). No contienen el literal "XC_VM". Cambio futuro posible con hook `AuthRepository::updateCodes()` + reload en el post-update.
- **Historial git SIN reescribir**: commits viejos mencionan el proyecto original; reescribir rompería tags/releases y los gitlinks de submódulos.
- **Prefix de ffmpeg `/opt/ffmpeg_build`**: el binario busca datos ahí (no existe en installs); el upstream tenía `/home/xc_vm/...` (también inexistente) — sin regresión; ajustar a `/home/uypanel/bin/ffmpeg_bin` en un futuro rebuild si algún filtro llegara a necesitar data files.
- **Binarios de prod NO swappeados**: los que corren mantienen las strings viejas (cosmético, funcionalmente idénticos); el swap de php/nginx en prod es el procedimiento delicado del 2.0.7 — decidir por separado.

**Pendiente para próxima sesión**: panel del usuario (178.156.194.122) updates secuenciales; MariaDB 11.8.10 cuando el mirror la tenga; LB futuro → Debian 13/Ubuntu 24.04; reaper vs proxy #4; decidir swap de binarios en prod (opcional, cosmético); borrar `/home/debian/XC_VM.zip` + `xc_vm.tar.gz` (~895MB, artefactos originales — decisión del usuario).

## 🆕 2026-11-16 — Release 2.0.8 publicada: política de SO del instalador llega a los paneles instalados

**Pedido del usuario**: "podríamos hacer el Release 2.0.8 (opcional, para distribuir el cambio de política del instalador)".

**Checklist ejecutado**:
1. Estado del repo: main en sync con origin, 2 commits desde 2.0.7 (`85d22965` política de SO + `cac7c5ed` docs). Único cambio sin commitear: STATE.md (commiteado antes del bump, `fc021c1c`).
2. Bump `UyPanel_VERSION` 2.0.7 → 2.0.8 en `AppConfig.php` (commit `0673b7d1`, `php -l` OK) — ANTES del push, según lección de la 2.0.7.
3. Push a main + `gh release create 2.0.8 --target main` con notas en español.
4. CI Build Release Assets (run `43779737771`) verde en 3m3s — 5 assets: UyPanel.zip (482MB), loadbalancer.tar.gz (326MB), update.tar.gz (6.9KB), loadbalancer_update.tar.gz (663B), hashes.md5.
5. **Auditoría del delta** (descargado, MD5 `ff26588a…` = hashes.md5): contiene `cli/Commands/BalancerCommand.php` (política "Unsupported OS", lint OK) + `core/Config/AppConfig.php` con `2.0.8`. El delta LB (663B) lleva lo mismo (BalancerCommand + AppConfig). Sin `deleted_files.txt` (no se borró nada bajo src/).
6. **Auditoría del zip completo**: `UyPanel.zip` = `install` (24.9KB, con rVersions `{"24.04": "noble"}` y mensajes "Unsupported Operating System") + `uypanel.tar.gz` (AppConfig 2.0.8 + BalancerCommand con política). Tag 2.0.8 → commit `0673b7d1` (el del bump).
7. `UyPanel_Update/changelog.json`: entrada 2.0.8 añadida al inicio (newest-first; el local estaba 2 commits atrás — pull previo) y pusheado (`e2d3fba`).

**Mecánica confirmada**: el CI ancla el prev tag en el tag actual (`awk` sobre `git tag --sort=-v:refname`) → para 2.0.8 el prev es 2.0.7 aunque existan tags viejos del upstream (2.7.x) arriba. El delta solo lleva archivos bajo `src/` (el script `install` de la raíz va en el zip, no en el delta — los paneles instalados no lo re-ejecutan; installs frescos lo descargan del zip de la release).

**Pendiente para próxima sesión**: panel del usuario (178.156.194.122) updates secuenciales (ahora 2.0.4→…→2.0.8); MariaDB 11.8.10 cuando el mirror la tenga; LB futuro → Debian 13/Ubuntu 24.04; verificar que el reaper ampliado no interfiera con el proxy #4.

## 🆕 2026-11-15 — Política de SO: solo Debian 13 + Ubuntu 24.04 (fuera Ubuntu 20.04/22.04 y Debian 12)

**Pedido del usuario**: "ya no quiero darle soporte a las versiones viejas de ubuntu que son vulnerables".

**Aplicado**:
- **Instalador** (`install`): `rVersions` reducido a `{"24.04": "noble"}`; Debian solo acepta `"13"`; mensajes de rechazo claros ("Unsupported Operating System (solo Ubuntu 24.04 LTS / Debian 13 — ver docs)"). Eliminadas las ramas muertas pre-t64 (Debian 12/Ubuntu 20.04/22.04 ya no son alcanzables) y el hack wget de libssl3 para focal (era para el binario KeyDB viejo).
- **`bin/distros/`** (runtime, BalancerCommand): quedó con `debian_13.tar.gz` + `ubuntu_24.tar.gz`, ambos con nginx 1.30.6 + PHP 8.3.36 (rebuilds de hoy). Eliminados ubuntu_20/22.
- **Build system**: targets ubuntu_20/22/24 reconstruidos con nginx 1.30.6 (ccache); en `out/` se conservan SOLO `debian_13` + `ubuntu_24` (los de 20/22 y sus .bak eliminados — sin soporte). Los targets siguen buildables en build_all.sh (capacidad intacta, solo no se distribuyen).
- **Docs**: README (tabla de SO + nota de política), docs/es + docs/en README. Skills (global + proyecto) y AGENTS.md actualizados.
- **Motivo técnico adicional**: el nginx_rtmp actual exige GLIBC 2.38 (ya así con el 1.29.6 anterior) → Ubuntu 20.04 (2.31), 22.04 (2.35) y Debian 12 (2.36) no pueden ejecutarlo — el soporte era de facto roto.
- **Valkey**: el binario focal (GLIBC 2.29) se CONSERVA — más portable no hace daño y cubre Debian 13/Ubuntu 24.04 de sobra.
- **FFmpeg**: con el LB ubuntu20 fuera de la BD, el motivo del `ffmpeg_cpu=4.0` temporal desapareció — el admin puede cambiar a 8.0 desde Settings → Streaming (la alerta del Info tab lo recuerda: ffmpeg 4.0 → 8.0 disponible). NO cambiado por el agente (decisión del admin, afecta transcodificación). **2026-11-16: CONFIRMADO en 8.0** — `ffmpeg_cpu=8.0` en BD, los procesos activos corren con `bin/ffmpeg_bin/8.0/ffmpeg` y la alerta Info queda verde (manifest latest=8.0). Pendiente cerrado.

**Pendiente para próxima sesión**: ~~verificar assets de 2.0.7~~ (✅ 2026-11-16: los 5 assets publicados, no draft); panel del usuario (178.156.194.122) updates secuenciales; MariaDB 11.8.10 cuando el mirror la tenga; LB futuro → instalar en Debian 13/Ubuntu 24.04 (SSH cerrado hacia los LB viejos); decidir release 2.0.8 con el cambio de política del instalador (o incluirlo en la próxima).

## 🆕 2026-11-15 — Release 2.0.7: KeyDB→Valkey 9.1.3, nginx 1.30.6 y alertas de software desactualizado

**Pedido del usuario**: "el panel está usando una versión desactualizada de redis; revisar a fondo y actualizar todo lo desactualizado manteniendo compatibilidad, y que en Settings → Info haya alertas de software desactualizado para que el admin pueda actualizarlo".

**Inventario vs últimas versiones (2026-11-15)**:
| Componente | Instalado | Último | Acción |
|---|---|---|---|
| Cache server | KeyDB 6.3.4 (Oct 2023) | Valkey 9.1.3 / Redis 8.10.3 | ✅ migrado a Valkey 9.1.3 |
| Nginx (público) | 1.29.6 | 1.30.6 stable | ✅ actualizado |
| Nginx RTMP | 1.29.6 | 1.30.6 | ✅ actualizado |
| MariaDB | 11.8.9 | 11.8.10 (13 Nov) | ⚠️ mirror deb.mariadb.org aún no lo tiene — pendiente, la alerta lo recordará |
| PHP | 8.3.36 (parcheado PHP2Shell) | 8.3.36 | ✅ al día |
| phpredis | 6.3.0 | 6.3.0 | ✅ al día |
| FFmpeg | 4.0–8.0 incluidos | 8.0.x | ✅ (activo configurable en Streaming) |

**Por qué Valkey y no Redis 8**: KeyDB está abandonado (Snap, último release Oct 2023, su autor John Sully dejó la empresa en 2025 y recomienda Valkey) y arrastra **CVE-2025-49844 "RediShell" (CVSS 9.9, RCE post-auth vía Lua) SIN parche** — el PR del fix lleva abierto desde Oct 2025. Redis 8.10.3 es oficial pero AGPL/RSAL/SSPL (redistribuir el binario en el payload comercial de UyPanel genera obligaciones); Valkey es BSD-3, mantenido por Linux Foundation (AWS/Google), drop-in compatible y el sucesor que recomienda el propio autor de KeyDB. Elección del usuario vía pregunta (Valkey 9.1.3 + nginx 1.30.6 stable).

**Migración KeyDB→Valkey en prod (198.27.81.133)**:
1. Compilado Valkey 9.1.3 en Docker **debian:12** y **ubuntu:20.04** (este último es el del payload: solo requiere GLIBC 2.29 → corre en TODAS las distros soportadas; solo enlaza libc/libm — el KeyDB viejo necesitaba libssl3/libcurl/libstdc++ y el instalador tenía un hack wget de libssl3 para focal que ya no hace falta). `make BUILD_TLS=no`, jemalloc incluido.
2. Config probada en puerto 6380 antes del swap: Valkey acepta el redis.conf del panel (incluye alias `slave-*`) salvo `server-threads`/`server-thread-affinity` (exclusivas de KeyDB) → eliminadas de prod con sed. El template del instalador NUNCA tuvo esas líneas → los demás paneles no necesitan cambio de config.
3. Swap: `kill` limpio del KeyDB (dbsize=0, caché file-based — cero pérdida), binario nuevo en `bin/redis/valkey-server` (+`valkey-cli`), KeyDB conservado como `redis-server_6.3.4` (convención existente con el 6.2.2). `service` actualizado: prefiere `valkey-server`, fallback `redis-server` (compatible adelante y atrás — los paneles que reciban el delta migran solos al reiniciar).
4. **Verificado en prod**: INFO `valkey_version:9.1.3` (compat `redis_version:7.2.4`), phpredis setex/get/del/exists OK, login 200, dashboard/lines/servers/settings 200, **playback HTTP 200 video/mp2t**.

**Alerta de incidente (transparencia)**: durante el swap de nginx maté 2 procesos ffmpeg creyendo que estaban colgados (conexiones CLOSE-WAIT + mi `ls` de segmentos falló en silencio por permisos → asumí "sin output"). El usuario aclaró que eran 2 canales activos de hace ~29 min. Eran jobs de prep HLS en background (el serving es proxy directo de nginx — el playback siguió 200 en todo momento, cero impacto en viewers), pero igualmente fueron terminados por error. El panel los relanza solo por on-demand/watchdog cuando hay clientes. **Lección**: verificar permisos antes de concluir "sin output" y confirmar con el usuario antes de matar procesos del panel.

**nginx 1.30.6 en prod**: build vía `third_party/UyPanel_Binaries` (`versions.json` nginx→1.30.6, `sudo ./build_all.sh debian13`, 25/25 tests). Binarios **estáticos** (nginx) → portable a todas las distros; nginx_rtmp dinámico pero exige el MISMO glibc 2.38 que el actual (sin regresión). Swap con `-s quit` (0 streams activos) + arranque nuevo. **Gotcha crítico**: al salir, el master viejo hace unlink del pidfile que ya pertenece al master nuevo → `nginx -s reload` roto hasta restaurar `logs/nginx.pid` a mano (hecho). Si se repite el procedimiento, restaurar el pidfile SIEMPRE tras la salida del master viejo.

**Feature: alertas de software desactualizado (Settings → Info)** (commit `821b63a2`):
- `src/core/Diagnostics/SoftwareVersions.php`: `getReport($rSettings, $db)` — inventa versiones instaladas (nginx/rtmp vía `-v`, php, phpredis, MariaDB `VERSION()`, cache vía INFO `valkey_version|keydb_version|redis_version`, ffmpeg activo de `ffmpeg_cpu`) y las compara con el manifest (`version_compare` tras normalizar sufijos).
- Manifest: `UyPanel_Update/versions.json` (commit `21d300b`) con caché local 24h (`tmp/software_versions_cache.json`), stale-while-error y fallback incluido `src/config/software_versions.json`. Timeout curl 4s — nunca bloquea la página.
- Estados: `ok` / `outdated` / `eol` (KeyDB marcado EOL en el manifest: alerta aunque esté en su última versión) / `unknown` (sin datos).
- Vista Info: banner `alert-warning` con lista (instalada → disponible, link a notas, hint para el admin) o `alert-success` si todo al día; badges por fila (verde ✓ / ámbar →X.Y.Z / rojo EOL); fila nueva phpredis; label "KeyDB / Redis" → "Cache Server"; footer con fuente del manifest (remote/cache/cache-stale/bundled).
- **Gotcha del prelude legacy**: `settings.php` recomputaba `$RedisVer/$Nginx/$MariaDB/...` en su prelude (`if (!isset($__settingsViewMode))` — el render genérico setea `$__viewMode`, NUNCA `$__settingsViewMode`) y pisaba los valores del controlador → el botón mostraba "Redis 7.2.4" (compat) en vez de "Valkey 9.1.3". Fix: prelude idempotente (`if (!isset($X))` por variable) con lógica valkey-first para el modo legacy.
- El controlador ya no duplica shell_exec de nginx/rtmp (el reporte es fuente única).

**Release 2.0.7**: bump `UyPanel_VERSION` en AppConfig, push main (`821b63a2`), `gh release create 2.0.7` (run `43776369205`), changelog.json con entrada 2.0.7 (commit `70b7bbb` en UyPanel_Update). El delta update.tar.gz incluye los binarios (valkey-server+cli ~40MB, nginx+rtmp ~30MB) → **los paneles instalados migran a Valkey 9.1.3 + nginx 1.30.6 automáticamente** con el update + restart (post-update hace `systemctl restart uypanel` → service start prefiere valkey-server). Los redis.conf de otros paneles no llevan `server-threads` → migración sin fricción. Prod ya desplegado a mano (quedará con versión reportada 2.0.7).

**Gotcha de release detectado y corregido**: la PRIMERA 2.0.7 se publicó con el bump de `UyPanel_VERSION` aún SIN commitear (lo edité después del push de `821b63a2`) → el delta salió sin AppConfig y con versión interna 2.0.6 → los paneles quedarían reportando 2.0.6 y el cron re-descargaría el mismo delta en loop. Detectado al auditar el contenido del delta (faltaba AppConfig.php). Fix: commit del bump (`05595be0`), `gh release delete 2.0.7 --cleanup-tag` + recreate → CI (run `43776369205`... el segundo, 2m48s) verde, delta verificado: 27 entradas, AppConfig con `2.0.7`, MD5 = hashes.md5. **Lección**: el bump de versión SIEMPRE antes del push que dispara la release, y auditar el delta descargándolo antes de dar la release por buena.

**Pendiente para próxima sesión**: MariaDB 11.8.10 cuando el mirror la tenga (la alerta del panel lo indicará); verificar assets de la release 2.0.7 (CI); pendientes arrastrados: panel del usuario (178.156.194.122) en 2.0.4→2.0.5→2.0.6→2.0.7 secuenciales; verificar que el reaper ampliado no interfiera con el proxy #4 en producción.

## 🆕 2026-11-15 — Release 2.0.6 publicada: fixes de hoy llegan a los paneles instalados

**Pedido del usuario**: continuar con los releases para que los fixes se envíen a los paneles instalados.

**Publicada** (checklist del SKILL.md completo):
1. Bump `UyPanel_VERSION` 2.0.5 → 2.0.6 (`src/core/Config/AppConfig.php`, commit `88ab6059`).
2. Push a main.
3. `gh release create 2.0.6` — CI Build Release Assets (run `43772316742`) verde en 3m2s, 5 assets: UyPanel.zip (470MB), loadbalancer.tar.gz (326MB), update.tar.gz (62KB), loadbalancer_update.tar.gz (42KB), hashes.md5.
4. **Verificación**: MD5 de update.tar.gz y lb_update coinciden con hashes.md5; delta contiene TODOS los fixes de hoy (LineService, reseller_api, ResellerPostController, public/index.php, api_docs ×5, headers, routes, custom.css, admin.php) + `migrations/deleted_files.txt` con los 22 archivos MAG/Enigma2 (el `post-update` los borra automáticamente en cada panel instalado vía `MigrationRunner::runFileCleanup`); `UyPanel_VERSION = '2.0.6'` dentro del zip y del delta; payload completo SIN controladores MAG/E2 (solo queda `MagscanSettingsController`, conservado a propósito).

**Changelog de la notificación de update** (`m4sterinfo/UyPanel_Update/changelog.json`): estaba ATRASADO (solo 2.0.1 y 2.0.2 — las releases 2.0.3–2.0.5 no mostraban changelog en el popup de update del panel). Añadidas entradas 2.0.3, 2.0.4, 2.0.5 y 2.0.6 en español (commit `6d76991` en ese repo). **Lección**: actualizar `UyPanel_Update/changelog.json` es parte del checklist de release (el `getUpdate()` lo filtra por versiones válidas y el UI muestra las entries entre la versión actual y la target).

**Mecánica de distribución confirmada** (revisada antes de publicar): `cron:update` → `GitHubReleases::getUpdate(UyPanel_VERSION)` → `getNextVersion` (la release siguiente en la lista de GitHub, NO la "latest" — publicar 2.0.6 es seguro aunque el Makefile del CI consulte latest; el CI usa `git tag --sort=-v:refname` para el prev tag) → `settings.update_data` → el admin lanza la actualización desde la UI → descarga `update.tar.gz` + MD5 → `src/update` (python) extrae + `console.php update post-update` → migraciones SQL + limpieza de archivos borrados + señales de update a LBs si `auto_update_lbs` + `systemctl restart uypanel` (el restart limpia opcache — no hace falta reset manual tras update).

**Ruta de update del panel del usuario (178.156.194.122)**: está en 2.0.4 → recibirá 2.0.5 primero (cron diario o `console.php update update` manual) y luego 2.0.6 (los deltas son secuenciales por diseño de `getNextVersion`). El panel de prod (198.27.81.133) ya tiene todos los fixes desplegados a mano; puede tomar el update 2.0.6 desde la UI sin riesgo (idempotente — mismos archivos, y `runFileCleanup` comprueba `file_exists` antes de unlink) y así queda con la versión reportada correcta.

**Pendiente para próxima sesión**: verificar que el panel del usuario quedó en 2.0.6 tras los dos updates secuenciales; verificar que el reaper ampliado no interfiera con el proxy #4 en producción.

## 🆕 2026-11-15 — Fix: popup "An error occured" al guardar perfil de reseller (el tema SÍ se aplicaba)

**Reporte del usuario**: en el perfil de un super reseller nuevo, cambiar el tema a dark y Save → popup "An error occured while processing your request."; tras refresh el tema SÍ estaba aplicado.

**Causa raíz (2 bugs encadenados)**:
1. **Fatal después del UPDATE**: el formulario del perfil reseller NO tiene campo `lang`, pero `ResellerPostController::edit_profile` llama `$language::setLanguage($rData['lang'])` con clave inexistente → null → `Translator::setLanguage(string $lang)` es non-nullable → **TypeError fatal** en PHP 8.3 → respuesta vacía → el catch del JS (`post.scripts.php` submitForm) hace parseJSON('') → `{"status":0,"result":false}` → `callbackForm` sin location → `showError("An error occured...")`. El UPDATE ya había corrido dentro de `editResellerProfile` → el tema se aplicaba igual. (El form del ADMIN sí tiene lang → por eso el flujo admin nunca falló.)
2. **lang siempre reseteado a 'en'**: además, la whitelist de `ResellerAPI::processData('profile')` no incluía 'lang' → el campo se eliminaba del POST → el UPDATE de `editResellerProfile` guardaba lang='en' siempre (la validación `in_array(lang, $allowedLangs)` con clave indefinida → null → no match → 'en').

**Fix** (commit `b70e80f6`): (1) `ResellerPostController` — si no viene lang, usar el actual del usuario (`$rUserInfo['lang'] ?? 'en'`); setcookie de hue/theme con `?? ''`; (2) whitelist 'profile' + 'lang' en `reseller_api.php`; (3) selector Language añadido al form del perfil reseller (paridad con admin, markup idéntico).

**Gotchas de depuración**: (a) el error_log de prod se rota/vacía (TmpCronJob) — los históricos desaparecen; (b) hay **4 pools FPM** y `opcache_reset()` vía web solo limpia el pool que sirve la petición — repetir el reset ~8 veces (least_conn) o reiniciar FPM tras desplegar; (c) `Translator` default `$langsDir = libs/lang/` NO existe — el init correcto lo hace `XC_Bootstrap::initTranslator()` con `includes/langs/` (admin_runtime.php:123 solo en la rama de bootstrap fallido).

**Verificación en prod** (super reseller temporal, grupo 3): POST sin lang → JSON válido + lang conservado; POST con lang=es → persistido; theme aplicado sin popup; selector lang renderiza. Usuario temporal eliminado.

## 🆕 2026-11-15 — MAG y Enigma2 DESACTIVADOS en todo el panel (seguridad)

**Pedido del usuario**: los portales MAG son un vector de fuerza bruta (scripts que simulan MACs de dispositivos) y no tiene clientes Enigma2 — desactivar todo lo relacionado, incluida la documentación del API.

**Mecanismo del portal MAG (Stalker)**: se sirve vía symlinks `www/c` → `ministra/` y `www/portal.php` → `ministra/portal.php`, creados/borrados por la señal `enable_ministra`/`disable_ministra` del RootSignalsCronJob según el setting `mag_legacy_redirect`. portal.php además respeta el setting `disable_ministra`. Enigma2: endpoint `/enigma2.php` → FC → Enigma2ApiController, bloqueado por el setting `disable_enigma2`.

**Aplicado (commit `07ea35c2`)**:
- **Datos prod**: `settings.disable_ministra=1`, `settings.disable_enigma2=1`; `users_packages.is_mag=0, is_e2=0` en TODOS los paquetes (los permisos reseller `create_mag`/`create_enigma` derivan de los paquetes del grupo vía getGroupPermissions → con 0 paquetes MAG/E2 quedan false). Caché de permisos regenerada (`cron:cache_engine groups` como uypanel — como root falla el assertRunAsUyPanel). Verificado vía API: create_mag/create_enigma=false para grupos 2 y 3.
- **Código eliminado** (22 archivos, -4669 líneas): controladores+ vistas de mag/mags/mag_mass/mag_events/enigma/enigmas/enigma_mass (admin) y mag/mags/enigma/enigmas (reseller); rutas correspondientes; acciones y métodos wrapper MAG/Enigma de AdminApiController y ResellerRestApiController; casos 'mag'/'enigma' de ResellerPostController; casos mag/enigma de checkPermissions/checkResellerPermissions; submenús MAG/Enigma de ambos headers; mag_events de la lista de logs admin; secciones MAG/Enigma2 de la documentación del API.
- **Conservado**: `magscan_settings` (herramienta de SEGURIDAD anti-clonado MAG); rutas muertas en archivos compartidos (table.php secciones mags/enigmas, api.php acciones mag, footer JS case "enigma", formatos de playlist Enigma en el selector de descargas, dashboard reseller links condicionados a is_mag) — inertes sin las páginas; `MagService::syncLineDevices` en el flujo de líneas (no-op sin dispositivos).
- **Estado del portal**: symlinks `www/c` y `www/portal.php` YA estaban ausentes (mag_legacy_redirect=0); con disable_ministra=1 portal.php sería inerte aunque existieran. Verificado: `/portal.php` y `/c/portal.php` → 404; `/enigma2.php` → 404 (E2_DISABLED).
- **Gotcha opcache**: tras desplegar, FPM sirvió versiones viejas (revalidate_freq=20s por archivo) — reset quirúrgico con `opcache_reset()` vía fichero temporal en www/ (crear, curl, borrar). Considerar `opcache_reset` tras despliegues grandes.

**Verificación en prod**: rutas mag/mags/enigma/enigmas/mag_events → 404; acciones create_mag/create_enigma en ambos APIs → "Invalid action"; doc admin y reseller con 0 menciones MAG/Enigma (solo quedan 2 strings inertes del footer compartido); menús sin MAG/Enigma; regresión OK (dashboard/lines admin+reseller 200, create_line por API → playback 200 → delete OK). Usuarios temporales de prueba eliminados.

**Pendiente para próxima sesión**: desplegar 2.0.5 al panel del usuario (178.156.194.122) — el update llega solo por el cron diario o manual via `console.php update update`; verificar que el reaper ampliado no interfiera con el proxy #4 en producción. Los cambios de hoy (fixes API + api_docs + desactivación MAG/E2) irán en la próxima release.

## 🆕 2026-11-15 — Ajuste visual de API Docs (ancho completo + tipografía)

**Feedback del usuario**: la fuente se veía muy pequeña y la página no usaba todo el ancho.

**Causas**: (1) la vista usaba `wrapper boxed-layout` → `.boxed-layout .container-fluid { max-width: 840px }` (app.css:480); (2) tablas con `table-sm` + `code { font-size: 87.5% }` del bootstrap → ~13px.

**Fix** (commit `f50c8456`): wrapper → `wrapper docs-page` (ancho completo) en ambas vistas; estilos `.docs-*` añadidos a `public/assets/{admin,reseller}/css/custom.css` (estaban vacíos, lo cargan ambos layouts; en el repo son hardlink — una escritura cubre los dos): texto 15px (base del panel, app.css:148), código 14/14.5px, bloques `.docs-curl` con fondo rgba neutro (válido en claro y oscuro — el dark usa CSS files separados, no body class), tablas con padding .6rem y headers uppercase 13.5px. `table-sm` eliminado de las tablas docs. Verificado con sesión temporal: ambas páginas a ancho completo, custom.css servido por nginx vía los codes (`/CODE/assets/css/custom.css` → alias por panel). Usuarios temporales eliminados.

## 🆕 2026-11-15 — Sección "API Docs" en el panel (admin + reseller)

**Pedido del usuario**: documentación del API dentro del panel, con ejemplos para admin y reseller (crear demos, renovar líneas, crear líneas, todas las acciones funcionando) y explicación de cómo generar la propia api_key.

**Implementado** (commit posterior a `52d085f9`):
- **Controladores**: `public/Controllers/Admin/ApiDocsController.php` y `public/Controllers/Reseller/ResellerApiDocsController.php` — preparan endpoint(s) dinámicos (codes type 3/4 habilitados → `site_url + code + '/'`), la api_key del usuario logueado, paquetes (`users_packages` / `getPackages()` del grupo), outputs, y la referencia de acciones como arrays de datos. El reseller ve solo las acciones de SU API y las recetas condicionadas a permisos (`create_sub_resellers`, trials, bouquets, restrictions).
- **Vistas**: `public/Views/admin/api_docs.php` (estilo legacy self-contained: guard `$__viewMode` + footer + `<script id="scripts">` inline, patrón codes.php) y `public/Views/reseller/api_docs.php` + `api_docs.scripts.php` (contenido puro + JS separado, patrón lines.scripts.php). Helper compartido `public/Views/api_docs_common.php` (tabla STATUS_*, botones copiar, bloque curl).
- **Contenido** (español): autenticación (api_key por usuario + paso a paso para generarla en Edit Profile + regeneración), formato JSON de respuesta, tabla de errores STATUS_*, referencia completa de acciones por categorías (Admin: ~120 acciones en 9 categorías; Reseller: líneas/MAG/E2/sub-resellers/logs), recetas curl con botón copiar (demo trial=1, crear línea con package, renovar = edit_line con package, editar sin coste, disable/enable/delete, MAG, líneas para sub-resellers con member_id, crear sub-reseller, adjust_credits), endpoints de reproducción para clientes (get.php m3u_plus, player_api, live TS/HLS), notas de seguridad y problemas frecuentes.
- **Rutas**: `api_docs` en `public/routes/admin.php` y `reseller.php` (GET).
- **Menús**: item "API Docs" (icono fa-book) al final del menú admin (`Views/admin/header.php`, tras Suppliers) y en el menú reseller (`Views/layouts/reseller/header.php`, tras Logs).
- **Gotchas encontrados**: (1) los controladores necesitan `global $db` ANTES de consultar (el bootstrap conecta en el FC 4b, pero sin `global` la var local es null → EXCEPTION query-on-null); (2) `getPermissions()['subresellers']` ya viene decodificado a array (no re-hacer json_decode); (3) opcache `revalidate_freq=20s` — tras desplegar, esperar ~20s antes de verificar; (4) el login del panel exige el campo `login=1` en el POST (botón submit).

**Verificación en prod**: páginas renderizadas con sesión real creada vía usuarios temporales (testdocs/testdocsres/testdocssres, grupo 1/2/3, login por curl) — admin 141KB con ambos endpoints; reseller grupo 2 sin secciones sub-reseller; grupo 3 con ellas; menú presente en las 3. Usuarios temporales ELIMINADOS (BD con los 4 users reales). Regresión: APIs user_info OK ×3, playback línea 8 HTTP 200, panels 302→login OK.

**Pendiente para próxima sesión**: desplegar 2.0.5 al panel del usuario (178.156.194.122) — el update llega solo por el cron diario o manual via `console.php update update`; verificar que el reaper ampliado no interfiera con el proxy #4 en producción. Los fixes de hoy (señal update_line, dispatch API, api_docs) irán en la próxima release.

## 🆕 2026-11-15 — Líneas de reseller sin playback + APIs REST (admin/reseller) arreglados

**Pedido del usuario**: los resellers y super resellers loguean y crean líneas, pero las líneas creadas por un reseller NORMAL no reproducen nada (las del super reseller sí). Además pidió dejar funcionales el API de admin y el de resellers (había creado access codes type 3/4 para ellos).

**Diagnóstico (3 causas independientes)**:
1. **Señal `update_line` faltante en `ResellerAPI::processLine`** (`src/includes/reseller_api.php`): el flujo admin (`LineService::process`) llama `LineService::updateLineSignal()` tras el REPLACE, y `processMAG`/`processEnigma` insertan la señal a mano — pero `processLine` no. Con `enable_cache=1` el streaming solo ve la línea vía los ficheros `tmp/cache/lines/line_i_<id>` + `line_c_<user>_<pass>`; sin señal, esos ficheros no existen hasta que `cache_engine` corre (cron cada 5 min, `getChangedLines()` detecta el fichero faltante). Ventana muerta de hasta 5 min tras cada línea de reseller → «no reproduce nada» si se prueba enseguida. El super reseller "funcionaba" por timing (probado tras un ciclo de caché). **Fix**: `LineService::updateLineSignal($rInsertID)` tras el REPLACE en `processLine` (misma llamada que el admin). Verificado: línea creada por API de reseller tiene caché en ~2s (SignalsCommand daemon) y reproduce inmediato (HTTP 200 MPEG-TS).
2. **FC: guard «raíz del code → /login» antes del dispatch REST API** (`src/public/index.php`): para codes type 3/4 (API), la URL raíz `/CODE?action=...` resolvía `pageName='index'` + `scope='admin'` (scopeMap) → el guard GET redirigía 302 a `/CODE/login` ANTES de llegar al bloque 3a → el API era inaccesible por su URL raíz (la que anuncia la UI en Edit Profile como "API URL"). **Fix**: bloque 3a (dispatch `AdminApiController`/`ResellerRestApiController`) movido ANTES del guard. Los codes de PANEL (type 0/1) siguen redirigiendo a login (regresión verificada: 7JDEeDMG, uyresellers, uysresellers → 302 login OK). `/CODE/api.php?action=...` ya funcionaba (pageName='api').
3. **APIs autentican por `users.api_key`, NO por access codes**: los codes type 3 (`uyadminapi`) y 4 (`uyresellersapi`) solo crean el endpoint nginx (alias → `includes/api/admin|reseller` → FC). La sesión del API sale de `AdminAPIWrapper::createSession()` / `ResellerAPIWrapper::createSession()` → `WHERE api_key = ? AND LENGTH(api_key) > 0 AND is_admin/is_reseller = 1`. Todos los usuarios tenían `api_key` vacío → «Invalid API key». **Fix (datos)**: api_key 32-hex generada para jadmin4407 (id 1), jreseller (id 4), jsreseller (id 5). El sub-reseller jsubreseller (id 6) queda sin key (su owner puede generársela desde su perfil). NOTA: el campo `api_key` de Edit Profile (botón generate/clear) es la vía UI.

**Hardening adicional del Admin API `create_line`** (`src/domain/Line/LineService.php`): `LineService::process` es un creador de líneas CRUDO (no aplica el paquete, a diferencia del flujo reseller) y fatalizaba en silencio (HTTP 200 vacío, TypeError `array_values(null)` en línea 182) si faltaba `bouquets_selected`, y creaba líneas inertes (`allowed_outputs='[]'` → USER_DISALLOW_EXT → 404) si faltaba `access_output`. **Fix**: nuevo helper público `LineService::normalizeIDList()` (acepta array PHP | JSON `"[1,2]"` | lista por comas `"1,2"`); `bouquets_selected` vacío → `STATUS_INVALID_INPUT` JSON claro; `access_output` ausente → TODOS los outputs (paridad con el formulario del panel, todo checked por defecto). El mismo `normalizeIDList` se aplicó a las 3 ocurrencias de `bouquets_selected` en `reseller_api.php` (line/MAG/E2) — protege grupos con `allow_change_bouquets=1` del TypeError con strings.

**Verificación end-to-end (prod 198.27.81.133)**: admin API `user_info` OK; reseller API `user_info` OK (jreseller y jsreseller); `create_line` reseller → línea reproduce inmediato; `delete_line` OK en ambos APIs; líneas de prueba 11-15 eliminadas (BD restaurada a 4 líneas originales). Desplegado a mano a `/home/uypanel` (public/index.php, includes/reseller_api.php, domain/Line/LineService.php, chown uypanel).

**URLs del API (para el usuario)**:
- Admin API: `http://198.27.81.133/uyadminapi?api_key=<key de jadmin4407>&action=...` (también `/uyadminapi/api.php?...`)
- Reseller API: `http://198.27.81.133/uyresellersapi?api_key=<key del reseller>&action=...`
- `create_line` (reseller): `&package=<id>` basta (aplica paquete). `create_line` (admin): exige `bouquets_selected` (JSON o comas) y opcional `access_output` (default: todos), `exp_date`, `max_connections`, `member_id`.
- Las api_keys actuales están en la BD (`users.api_key`); el usuario puede regenerarlas desde Edit Profile en cada panel.

**Pendiente para próxima sesión**: desplegar 2.0.5 al panel del usuario (178.156.194.122) — el update llega solo por el cron diario o manual via `console.php update update`; verificar que el reaper ampliado no interfiera con el proxy #4 en producción. Estos 3 fixes irán en la próxima release (los paneles instalados los reciben vía update).

## 🆕 2026-11-14 — Release 2.0.5: huecos anti-fantasma cerrados + auditoría $__viewMode completa

**Pedido del usuario**: continuar los pendientes; garantizar que una instalación fallida de LB/proxy NUNCA deje servers fantasma en la BD.

**Auditoría del código anti-fantasma existente (commit `79560b8d`, 2.0.4)** — 3 huecos encontrados y cerrados (commit `b86daeb3`):
1. **Instalación "termina OK" pero el server nunca reporta** (caso 502 Bad Gateway de la sesión anterior): la fila quedaba `status=1` con "Down since: Always" para siempre — el reaper no toca status=1. **Fix**: `BalancerCommand` tras el install hace poll de `last_check_ago` hasta 240s (señal universal: WatchdogCommand la actualiza en LBs, `proxy_api` en proxies; `DatabaseHandler::query()` tiene auto-reconnect para el poll largo). Si nunca reporta → `failInstall` (fila eliminada, feedback inmediato). `$rInstallStart` capturado al inicio de execute() para el caso re-instalación.
2. **Proceso de install vivo pero colgado** (SSH trabado, DROP de firewall): `pgrep` lo encuentra → el reaper lo saltaba para siempre. **Fix**: reaper con hard-kill — `status=3` + log `.install` sin writes > 3600s (1h) → kill -9 del proceso + deleteById. Un install activo escribe output constantemente (echo por paquete); el único tramo mudo largo es el SCP del payload (~65MB, <30min incluso en links malos).
3. **Proceso muerto antes de crear el log**: el reaper exigía `file_exists(log)` → fila `status=3` eterna. **Fix**: `ServerService::install()` hace `touch()` del `.install` antes del `shell_exec` (ambas rutas: nuevo y edit) → el log siempre existe desde la creación de la fila y el mtime da la ventana de gracia (300s). Además el reaper ahora elimina `status=3` sin proceso + sin log + `last_check_ago=0` (nunca reportó).

**Reaper reescrito** (`ServersCronJob.php:193-224`): tabla de decisión — `status=4` → reap (kill si vivo); `!alive && logAge>300` → reap; `!alive && sin log && last_check_ago=0` → reap; `alive && logAge>3600` → reap+kill. El log `.install` se CONSERVA (debug, como en failInstall). Verificado contra prod: solo main #1 online, nada que tocar.

**deleteById ya cubre lo crítico** (streams_servers, lines_live, lines_activity, servers_stats, signals, parent_id de proxies). Huérfanos menores aceptados (mysql_syslog, panel_logs, streams_errors — filtrados por subquery `IN (SELECT id FROM servers)` en la UI). `grantPrivileges` es un GRANT local (sin riesgo de hang entre INSERT y launch).

**Auditoría $__viewMode (pendiente de la sesión anterior) — completada** con scripts desechables (/tmp/viewmode_audit.py + /tmp/view_audit2.py, no commiteados):
- 60 vistas usan el guard; ~55 asignan datos dentro (patrón legacy normal). Cruce vista↔controlador (render() $data): **2 bugs reales + 1 hardening + 2 falsos positivos**.
- **review.php (import M3U) — página MUERTA en FC**: el data-prep completo (~160 líneas: submit post_data → StreamService/MovieService::process, upload m3u_file → M3UParser + dedup + $rImport) estaba DENTRO del guard. Tanto `render()` como el fallback legacy de `index.php:425` setean `$__viewMode=true` → el guard es código muerto en AMBAS rutas → el import no hacía nada en el panel. **Fix**: data-prep movido fuera del guard (patrón proxies.php), layout header en segundo guard propio (preserva el orden legacy: redirect antes de output), redirects con fallback JS `headers_sent()` (no hay output_buffering en el runtime, implicit_flush=On). ReviewController sigue siendo stub deliberado.
- **theft_detection.php**: el controlador pasaba claves `theftDetection`/`range` pero la vista lee `$rTheftDetection`/`$rRange` → página rota en FC. Claves corregidas en `TheftDetectionController`.
- **servers.php**: `$rServers = getAll(true)` movido fuera del guard (funcionaba por coincidencia de filtros type=0, igual que proxies.php antes del fix).
- **Falsos positivos descartados**: dashboard.php `$i` (reasignado en body línea 393); line_activity.php `rSearchStream/rSearchUser` (uso con `isset()` — FC es incluso más seguro).
- **Side-effects en guard (scan adicional)**: 7 vistas con `header('Location')` dentro del guard (epg_view, ips, line, movie_mass, process_monitor, record, stream_review) — TODAS replicadas en sus controladores FC (IpController→flush, MovieMassController→massEdit, ProcessMonitor→clear/clear_s, StreamReview→submit, EpgView→mobile, Line→mag/e2, Record→validación). Migración FC completa, sin acción.
- **Deuda conocida (no urgente)**: RecordController:45 `header('Location: record')` sin exit (Location+200, browsers redirigen igual); data-prep en vistas viola Controller→Service (deuda del patrón legacy, revisar en futura migración MVC).

**Release 2.0.5 publicada**: bump en `AppConfig.php`, commit `b86daeb3`, tag 2.0.5, CI Build Release Assets (run 43563483851). Acumula: fix proxies.php (`4561e364`), usage update (`dfbf2831`), ExecRestart (`9d87ce41`) + todo lo de arriba.

**Pendiente para próxima sesión**: desplegar 2.0.5 al panel del usuario (178.156.194.122) — el update llega solo por el cron diario o manual via `console.php update update`; verificar que el reaper ampliado no interfiera con el proxy #4 en producción.

## 2026-11-14 — Lista de proxies vacía en el WebUI: bug de migración al Front Controller

**Problema del usuario**: el proxy instalado (Debian 13, funcionando y reportando) no aparecía en "Manage Proxies" — la tabla renderizaba tbody vacío.

**Diagnóstico (con SSH al panel del usuario, 178.156.194.122)**: la BD tenía el proxy con `server_type=1, status=1, enabled=1` y reportando (`last_check_ago` fresco); la cache de servers también lo tenía. El dato estaba — el render no.

**Causa raíz** (migración FC): `bootstrapAdminRuntime()` (`includes/bootstrap/admin_runtime.php:142`) pisa la **global** `$rServers` con `getStreamingSimple()` = `WHERE server_type = 0` (solo main+LBs; los proxies van en `$rProxyServers` aparte). La vista `proxies.php` tenía su propio `$rServers = ServerRepository::getAll(true)` pero DENTRO del guard `if (!isset($__viewMode))` — y `BaseAdminController::render()` setea `$__viewMode = true` antes de requerir la vista → la asignación se salteaba → el foreach iteraba la global pisada (solo type=0) → el filtro `server_type == 1` nunca matcheaba → lista siempre vacía. "Manage Servers" funcionaba de casualidad (su filtro type=0 coincide con la global pisada).

**Fix** (commit `4561e364`): en `proxies.php`, la asignación `$rServers = ServerRepository::getAll(true);` movida FUERA del guard `$__viewMode` — la vista se auto-provee la lista completa y fresca en ambos modos (FC y legacy). Verificado que el body solo usa variables cubiertas ($rUserInfo/$rSettings via extract del render, resto computado en el loop). `php -l` OK.

**Despliegue inmediato**: el proxies.php corregido se copió via SSH al panel del usuario (`/home/uypanel/public/Views/admin/proxies.php`, chown uypanel). Además se eliminó el fantasma #3 (PRX01_GE, `last_check_ago=0`, fila del primer intento con payload viejo) con backup en `/root/ghost_proxy_3_backup.sql` del panel; cache servers/proxy_servers limpiada. Estado final del panel del usuario: #1 main, #2 LB01_US, #4 PRX_de (proxy reportando).

**Nota de patrón**: otras vistas que asignen datos en el guard `$__viewMode` y los usen en el body heredan la global del bootstrap — revisar si alguna más quedó desincronizada (servers.php funciona por coincidencia de filtros).

## 2026-11-14 — Infraestructura del usuario (segundo panel) + cierre de sesión

- **Nuevo panel del usuario**: `178.156.194.122` (debian-2gb-ash-1, 2GB, Debian 13) — instalado fresco con 2.0.3, actualizado a 2.0.4. Acceso web con código propio (NO es el de prod). SSH: credenciales provistas ad-hoc por el usuario en el chat — NO registrarlas aquí ni en el repo.
- **Infra del nuevo panel**: MAIN (178.156.194.122, id 1) + LB01_US (5.161.219.208, id 2, Debian 13, instalado OK) + PRX_de (2.31.115.247, id 4, Debian 13, proxy instalado OK y reportando). El fantasma #3 (PRX01_GE, primer intento con payload viejo) fue eliminado con backup en `/root/ghost_proxy_3_backup.sql` del panel.
- **Verificación del proxy en vivo** (script de diagnóstico pasado al usuario): nginx escuchando 80/443 como uypanel, PHP 8.3.36, crontab del callback instalado, POST a `/admin/proxy_api` del main → HTTP 200 + [] (gate anti-probe pasado).
- **Docs**: FAQ (es + en) con nueva entrada "El servidor desapareció de la lista tras una instalación fallida" (comportamiento anti-fantasma 2.0.4 + log en `bin/install/<id>.install`).
- **SKILL.md**: releases actualizadas (2.0.4) + nueva sección "Gotchas del Front Controller" (patrón `$__viewMode`, global `$rServers` pisada, `console.php update` no-op).
- **Pendiente para próxima sesión**: revisar preventivamente otras vistas con asignaciones dentro del guard `$__viewMode` (el patrón roto de proxies.php); la release 2.0.5 acumulará: fix proxies.php (`4561e364`), usage de update (`dfbf2831`), ExecRestart (`9d87ce41`) — el fix de la vista ya está desplegado a mano en el panel del usuario.

## 🆕 2026-11-14 — Proxy (type 1): payload reconstruido — el viejo era upstream roto (PHP 8.1.33, prefix antiguo)

**Problema del usuario**: en su panel nuevo (2.0.3, Debian 13), agregar LB (type 2) funcionó pero agregar un PROXY (type 1) en Debian 13 falló.

**Causa raíz**: `src/bin/install/proxy.tar.gz` era un asset ESTÁTICO del repo (no lo rebuilda el Makefile) con contenido upstream de **octubre 2025**: binarios PHP **8.1.33** (EOL, sin parches) y nginx 1.28 con el prefix antiguo compilado, `nginx.conf` con el usuario del payload original (inexistente en instalación fresca → nginx ni arranca), `service` apuntando a `includes/startup.php` con rutas antiguas, y en Debian 13 el PHP viejo muere por `libjpeg.so.8` (ABI 8 no existe en trixie). Verificado empíricamente en container debian:13 con la lista de paquetes type-1.

**Fixes** (commit `b017b028`):
- **proxy.tar.gz reconstruido desde el stack actual** (65.5MB): bin/php completo (PHP 8.3.36 hardened, prefix uypanel, etc/1-4.conf), bin/nginx 1.29.6 + conf mínima de proxy (nginx.conf proxy con `user uypanel`/`pool_uypanel`, options.conf del payload viejo, ssl.conf, certs, mime.types, dirs logs/temp), `service`/`includes/startup.php`/`crons/callback.php` uypanel-izados (el callback reporta stats al main vía `/admin/proxy_api` y recibe señales: restart, block_ip, reload_nginx...). Modos estilo Makefile (binarios 0551, dirs 750). Probado en container: php -v OK, lint OK, nginx -t OK, nginx arranca como uypanel y proxyea al main OK.
- **BalancerCommand type-1**: lista de paquetes + `libfreetype6` + `libmaxminddb0` (deps de GD compilado y de la extensión maxminddb — antes las traía `libharfbuzz-dev` que el proxy no instala); chequeo de extracción ahora REMOTO (`test -x bin/nginx/sbin/nginx` — el viejo chequeaba un archivo LOCAL del main y nunca podía fallar); type-1 ahora despliega binarios nativos por distro desde `bin/distros/` (igual que type 2 — necesario para proxies Ubuntu); bootstrap del proxy llama `includes/startup.php` como root (instala el crontab del callback) en vez del inexistente `console.php startup`.
- **Nota**: el endpoint `/admin/proxy_api` del main responde 404 a IPs no-proxy por diseño (anti-probe, `BlocklistService::isProxy`); el callback del proxy registrado pasa el gate. Arquitectura de proxies intacta.
- **Pendiente**: publicar release 2.0.4 para que los paneles instalados reciban el BalancerCommand nuevo + el proxy.tar.gz nuevo (viaja dentro del payload main en `bin/install/`). El panel del usuario puede también recibir el proxy.tar.gz a mano (scp a `/home/uypanel/bin/install/`) mientras sale la release.
- **Resuelto (mismo día)**: release **2.0.4** publicada (bump `ffdbca57`, CI run 43559600772 OK, 5 assets). Verificado el zip de la release: `UyPanel_VERSION = '2.0.4'` ✓, `bin/install/proxy.tar.gz` nuevo (65.5MB) dentro del payload ✓, callback.php sin referencias al proyecto original ✓. El delta `update.tar.gz` (64.9MB) incluye el proxy.tar.gz nuevo. El usuario puede actualizar su panel nuevo a 2.0.4 (manual o esperando el cron diario de updates) y reintentar el proxy.
- **Proxy del usuario VERIFICADO FUNCIONANDO (mismo día)**: diagnóstico remoto (script pasado al usuario) sobre su proxy Debian 13 (2.31.115.247, panel en 178.156.194.122): servicio active, nginx como uypanel escuchando 80/443, PHP 8.3.36, nginx -t OK, crontab del callback instalado, y el POST a `/admin/proxy_api` del main responde **HTTP 200 + []** (gate anti-probe pasado, señales vacías). El journal distinguió los intentos: 03:55 = payload viejo (banner antiguo, 2.0.3), 05:15 = payload nuevo ("Starting UyPanel...", 2.0.4) — el segundo funciona. Lección: el comando `console.php update` a secas es no-op silencioso (espera subcomando `update update`); fix de usage message en `dfbf2831`. Limpieza cosmética: `ExecRestart` (directiva systemd inexistente, warning en cada daemon-reload) eliminada de los units generados por `install` y `BalancerCommand` (commit `9d87ce41`).

## 🆕 2026-11-14 — Anti-servers-fantasma: instalaciones fallidas se auto-eliminan del panel

**Problema del usuario**: servers LB con instalación fallida quedaban para siempre en la lista como fantasmas ("Down since: Always") — rows con `status=4` (fallo explícito) o `status=3` trabado (proceso de install muerto a mitad).

**Causa**: `BalancerCommand` en sus 7 rutas de fallo hacía `UPDATE servers SET status = 4` y `return 1` — la fila quedaba huérfana para siempre. Y si el proceso background moría sin llegar a ningún `return`, la fila quedaba en `status=3` ("Installing...") eternamente.

**Fixes**:
- `cli/Commands/BalancerCommand.php`: nuevo helper privado `failInstall($rServerID, $rMessage)` — borra el `.json` de credenciales SSH, llama `ServerRepository::deleteById()` (elimina la fila + datos relacionados) y devuelve 1. Las 7 rutas de fallo (tipo inválido, SSH connect, SSH auth, extract x2, MD5 x2) ahora usan el helper → el server desaparece de la lista al fallar. El log de instalación queda en `bin/install/<id>.install` para debug.
- `cli/CronJobs/ServersCronJob.php`: reaper en el bloque `is_main` — servers no-main con `status=4` (legacy) o `status=3` sin proceso `UyPanel Install[<id>]` vivo Y log `.install` con mtime > 300s → `deleteById`. Auto-sanativo de fantasmas existentes en otros paneles.
- `domain/Server/ServerRepository.php`: `deleteById()` ahora también hace `DELETE FROM signals WHERE server_id = ?` (higiene, aplica al borrado manual de la UI también).
- **Limpieza manual en prod**: eliminados servers fantasma #2 (LB01), #3 (PRX01) — ambos 208.110.84.125 — y #5 (EU-LB, 64.37.105.75), todos `status=4`/`last_check_ago=0` de instalaciones SSH-bloqueadas (firewall). Cero datos relacionados (streams_servers/lines_live/lines_activity/servers_stats = 0; 25 signals huérfanas eliminadas). Backup: `/home/debian/backups/ghost_servers_20261114.sql`. `sudo /home/uypanel/status` → "All servers are Online".
- **Verificación**: `php -l` OK en los 3 archivos; `console.php cron:servers` corre limpio con el reaper; expresión `pgrep -f 'UyPanel Install\[<id>\]'` validada (el título de proceso reemplaza el cmdline, pgrep -f lo encuentra).

## 🆕 2026-11-14 — Fix instalador: PHP sin `libcurl-gnutls`/`libsodium` en servers nuevos (502 Bad Gateway)

**Síntoma**: Instalación en server nuevo (Debian 13) terminaba con `php: error while loading shared libraries: libcurl-gnutls.so.4` y el panel devolvía **502 Bad Gateway** (php-fpm muere al arrancar).

**Causa raíz**: El binario PHP del payload (y php-fpm/phpdbg) está enlazado contra `libcurl-gnutls.so.4` porque el entorno de build instala `libcurl4-gnutls-dev` (`third_party/UyPanel_Binaries/build/deps_debian.sh:18`). El instalador principal (`install`) solo instalaba `libcurl4(t64)` (variante OpenSSL, NO provee esa lib). En producción funcionaba de casualidad: `git` está instalado y arrastra `libcurl3t64-gnutls` como dependencia.

**Diagnóstico sistemático**: Container Docker `debian:13` limpio + lista exacta de paquetes del instalador + `ldd` de los 20 ELF del payload → faltantes: `libcurl-gnutls.so.4` (paquete `libcurl3t64-gnutls`) y `libsodium.so.23` (paquete `libsodium23`), solo en php/php-fpm/phpdbg. El payload del LB (loadbalancer.tar.gz) tenía el mismo faltante de libsodium (el BalancerCommand ya agregaba libcurl3t64-gnutls desde un fix anterior, pero no libsodium23).

**Fixes aplicados** (sin commitear aún):
- `install`: añadidos `libcurl3-gnutls` + `libsodium23` a `rPackages`; lógica t64 condicionada correctamente (nombres t64 solo en Debian 13/Ubuntu 24.x; Debian 12 usa `libcurl4`/`libcurl3-gnutls`/`libssh2-1` — antes el instalador forzaba `libcurl4t64`/`libssh2-1t64` también en bookworm, donde no existen).
- `src/cli/Commands/BalancerCommand.php`: añadido `libsodium23` en las 3 ramas de distro; Debian 12 ahora usa `libcurl3-gnutls` en vez del t64 inexistente en bookworm.
- **Verificación**: container debian:13 fresco con la lista corregida → 0 libs faltantes en ambos payloads y `php -v` ejecuta (PHP 8.3.36). Container debian:12 → confirmado que `libcurl4t64`/`libcurl3t64-gnutls`/`libssh2-1t64` no existen y `libcurl4`/`libcurl3-gnutls`/`libsodium23`/`libssh2-1` sí. `php -l` OK en BalancerCommand; `py_compile` OK en install.
- **Pendiente**: rebuild del payload (`make main`) para que el fix llegue al `UyPanel.zip` de releases; commitear cambios. Quick-fix para el server afectado: `apt-get install -y libcurl3t64-gnutls libsodium23 && sudo /home/uypanel/bin/php/bin/php /home/uypanel/console.php startup && sudo systemctl restart uypanel`.
- **Resuelto (mismo día)**: commit `a9da3cff` pusheado a main; release **2.0.3** publicada (CI `Build Release Assets` OK en 2m56s, 5 assets: UyPanel.zip, loadbalancer.tar.gz, loadbalancer_update.tar.gz, update.tar.gz, hashes.md5). Verificado descargando el `UyPanel.zip` y `update.tar.gz` de la release: ambos contienen los fixes (libcurl3-gnutls/libsodium23 en install; libsodium23 en BalancerCommand). El server afectado fue formateado por el usuario; reinstalar desde la release 2.0.3.
- **Release 2.0.3 REHECHA (mismo día)**: la primera publicación salió sin el bump de `UyPanel_VERSION` (payload se autoreportaba 2.0.2 → los paneles quedarían en loop de "update disponible" porque el delta 2.0.2→2.0.3 no lleva AppConfig.php; detectado al revisar el SKILL.md, que documenta el bump como paso del proceso). Fix: bump a 2.0.3 (commit `7003911d`), release+tag viejos borrados (con OK del usuario), release recreada en HEAD → CI verde (run 43550007690). Verificado descargando el zip de la release final: `UyPanel_VERSION = '2.0.3'` dentro del payload.
- **SKILL.md actualizado (mismo día)**: código de acceso admin corregido (`x9access9x` → `7JDEeDMG`, vigente tras reinstalación 2026-11-04), versión del entorno 2.0.1 → 2.0.3, `docs/` en/ y es/ (ru/ eliminado), sección "Publicar releases" reescrita con el checklist obligatorio del bump + CI automático de assets, nota de deps runtime del instalador (libcurl3t64-gnutls + libsodium23).

## 2026-11-14 — Política de SO en docs: Debian 13 recomendado, versiones viejas deprecadas

A pedido del usuario (razón: vulnerabilidades/librerías viejas), se actualizó la documentación:
- `README.md`: sección renombrada a "Supported Operating Systems" — **Debian 13 (Trixie) = recomendado**, Ubuntu 24.04 LTS = soportado, Debian 12 = compatible (LTS), Ubuntu 22.04 y anteriores = *Legacy/Outdated — Not Recommended*, con sección "Why older releases are discouraged" (librerías del sistema desactualizadas + fin de parches; el PHP 8.3.36 hardened del payload no cubre el resto del stack). Quick Install ahora dice "Debian 13 (recommended) or Ubuntu 24.04".
- `docs/es/README.md` y `docs/en/README.md`: misma política en las guías publicadas.
- Limpieza: `python3-pip` quitado de las dependencias de instalación (el instalador solo usa stdlib de Python). Tabla de Technology Stack corregida a las versiones reales del payload (PHP 8.3.36 hardened, Nginx 1.29.6+RTMP, MariaDB 11.8).
- Commit `6ea2d6c8` pusheado a main (el sitio de docs se redespliega solo vía pages-build-deployment). El instalador sigue aceptando las versiones viejas (no se bloquean en el script); si el usuario quiere enforcement duro en el instalador, queda como pendiente opcional.



## 🆕 2026-11-14 — Eliminación completa del Stream Extractor

A petición del usuario (no quedó satisfecho con el resultado), se desactivó y eliminó por completo la aplicación de extracción de streams (`/stream_extractor`), tanto del servidor en producción como del repo fuente:

- **Servicio systemd**: `uypanel-extractor.service` detenido, deshabilitado, unit eliminado y `daemon-reload`. Puerto 3200 liberado.
- **App Node.js**: directorio `/home/uypanel/extractor/` eliminado (no formaba parte del payload del build; se había desplegado a mano).
- **Nginx**: bloque `location ^~ /stream_extractor/`, `@extractor_denied` y redirect 301 eliminados de `custom.conf` (prod y `src/infrastructure/nginx/custom.conf`). También se quitó `location = /internal_admin_auth` (solo lo usaba el extractor). `custom.conf` queda vacío con comentario; el `include` en `nginx.conf` se conserva. `nginx -t` OK + reload sin downtime.
- **Panel PHP** (prod `/home/uypanel` y repo `src/`): ruta en `public/routes/admin.php`, controlador `StreamExtractorController.php`, vista `stream_extractor.php`, entrada de menú en `Views/admin/header.php` y clave `stream_extractor` en los 7 idiomas (`includes/langs/*.ini`) eliminados.
- **Verificación**: `php -l` OK en todos los archivos editados; `http://198.27.81.133/stream_extractor/` → 404; `/7JDEeDMG/stream_extractor` → 302 (ruta inexistente, redirect home); login del panel intacto; `systemctl is-active uypanel-extractor` → not-found.
- **Backup rollback**: `/home/debian/backups/stream_extractor_removed_20261114.tar.gz` (código del extractor sin node_modules + unit + custom.conf + archivos del panel afectados).

## 2026-11-12 — Blindaje Crítico de Seguridad y Fix de Copiado de URLs

Tras la integración inicial, se detectaron y corrigieron de inmediato dos incidencias críticas reportadas por el usuario:

### 1. Blindaje de Seguridad Integral (Acceso No Autenticado Bloqueado):
- **Problema**: El proxy inverso `/stream_extractor/` permitía que cualquier visitante en internet accediera directamente sin pasar por el login del panel ni el código de acceso. Además, Node.js escuchaba en `0.0.0.0:3200` exponiendo el puerto en la interfaz pública.
- **Solución implementada (Defensa en Profundidad)**:
  1. **Binding Exclusivo a Localhost**: Se configuró `server.js` y el servicio systemd (`uypanel-extractor.service`) con `HOST=127.0.0.1`, asegurando que el puerto 3200 escuche única y exclusivamente en la interfaz de bucle invertido local (inacesible desde fuera).
  2. **Gate de Autenticación en Nginx (`auth_request`)**: Se añadió `auth_request /internal_admin_auth;` al bloque `location ^~ /stream_extractor/` en `custom.conf`. Toda petición HTTP entrante es interceptada y verificada mediante un subrequest FastCGI antes de permitir el proxy.
  3. **Script de Verificación de Sesión (`public/auth_check.php`)**: Valida la existencia de la cookie `PHPSESSID`, timeout de sesión, coincidencia de hash `verify` y que el usuario pertenezca al grupo de administradores (`is_admin: true`). Si no hay sesión o no es admin, devuelve HTTP 403 en microsegundos sin carga a la BD.
  4. **Anti-sondeo (Anti-Probe)**: Nginx intercepta cualquier 401/403 de `/stream_extractor/` y devuelve un **HTTP 404 Not Found** nativo idéntico al de Nginx (`error_page 401 403 =404 @extractor_denied;`). Un atacante o escaneador no autenticado no recibe ni el portal ni indicaciones de que la herramienta existe.
  5. **Verificación QA**:
     - Petición sin cookies a `http://127.0.0.1/stream_extractor/`: **HTTP 404 Not Found**.
     - Petición con sesión de Reseller (grupo 2): **HTTP 404 Not Found**.
     - Petición con sesión de Administrador (grupo 1): **HTTP 200 OK**.

### 2. Fix de Copiado de URLs al Portapapeles (Universal Clipboard Fallback):
- **Problema**: `navigator.clipboard.writeText` solo está disponible en contextos seguros (HTTPS o localhost). Al acceder al panel vía HTTP (`http://198.27.81.133/...`) o dentro de un `iframe`, `navigator.clipboard` es `undefined`, lo que provocaba que los botones "Copiar" fallaran en silencio con un error de JS.
- **Solución implementada**:
  - Implementada función universal `copyToClipboard(text, msg)` en `public/app.js` con:
    1. Verificación segura de `navigator.clipboard` si `window.isSecureContext`.
    2. Fallback mediante elemento `<textarea>` temporal con `document.execCommand('copy')` que funciona en el 100% de los navegadores en HTTP y dentro de iframes.
    3. Fallback interactivo con `window.prompt` en caso de restricción extrema del navegador.
  - Añadido `clipboard-read; clipboard-write` al atributo `allow` del `<iframe>` en `src/public/Views/admin/stream_extractor.php`.
  - Corregido `fullStreamUrl` en caso de URLs relativas del proxy para incluir `${API_BASE}`.

### 3. Actualización de Reglas de Seguridad en Skills (Prioridad Absoluta):
- Actualizados `/home/debian/.gemini/config/skills/uypanel/SKILL.md` y `.devin/skills/uypanel/SKILL.md` estableciendo la **Seguridad como Regla de Oro #1 Obligatoria**:
  - Prohibido exponer herramientas o proxies sin autenticación gate (`auth_request` / `requirePermission`).
  - Prohibido bindear servicios a `0.0.0.0` (estrictamente `127.0.0.1`).
  - Obligatorio responder con `404 Not Found` ante peticiones no autenticadas (anti-sondeo).
  - Control estricto de roles: herramientas administrativas restringidas a `is_admin: true`.

## 2026-11-12 — Integración de Radio & Stream Extractor en Gestión / Herramientas

Se integró exitosamente la aplicación [radio-stream-extractor](https://github.com/m4sterinfo/radio-stream-extractor) como una herramienta nativa accesible desde el menú del panel de administración (`Gestión` -> `Herramientas` -> `Extractor de Streams`).

### Componentes y Configuración Desplegados:
1. **Node.js LTS en Debian 13**:
   - Instalado Node.js 20.19.2 LTS y npm.
2. **Servicio y Demonio (`uypanel-extractor.service`)**:
   - Código desplegado en `/home/uypanel/extractor` (propiedad `uypanel:uypanel`).
   - Dependencias de producción instaladas con npm.
   - Demonio systemd `/etc/systemd/system/uypanel-extractor.service` corriendo en puerto 3200 con reinicio automático.
   - Soporte de subruta `/stream_extractor/` implementado en `server.js`, `lib/upstream.js` (`X-Forwarded-Prefix`) y `public/app.js` (`API_BASE`).
3. **Nginx Reverse Proxy**:
   - Bloque `location ^~ /stream_extractor/` configurado en `/home/uypanel/bin/nginx/conf/custom.conf` con soporte WebSocket, SSE y streaming directo.
   - Nginx recargado limpiamente sin downtime.
4. **Integración en Panel Admin UyPanel**:
   - **Ruta**: Registrada `$router->get('stream_extractor', [StreamExtractorController::class, 'index'])` en `src/public/routes/admin.php`.
   - **Controlador**: Creado `StreamExtractorController` en `src/public/Controllers/Admin/StreamExtractorController.php`.
   - **Vista**: Creada `src/public/Views/admin/stream_extractor.php` con contenedor responsivo iframe, botones de refresco y apertura en ventana completa.
   - **Menú**: Agregado enlace "Extractor de Streams" bajo el menú desplegable `Herramientas` en `src/public/Views/admin/header.php`.
   - **Traducciones**: Agregado `stream_extractor` a los diccionarios (`es.ini`, `en.ini`, `pt.ini`, `ru.ini`, `fr.ini`, `de.ini`, `bg.ini`).
5. **Verificación y QA**:
   - Sintaxis PHP validada con `tools/php_syntax_check.sh`: 627 archivos verificados, 0 errores.
   - Servicio Node.js verificado activo vía systemctl.
   - Endpoints `/stream_extractor/api/status` y extracción directa de streams verificados con HTTP 200 a través de Nginx y del Front Controller admin.

## 2026-11-12 — REVERT: vuelta a main + BD al estado del 2026-11-11

**Decisión del usuario**: el modelo multi-tenant (Super Admin / admins
scoped / Super Resellers) no convencía; se vuelve al modelo simple de main
(admins + resellers) y la BD queda como estaba.

### Qué se hizo
- **Repo**: `main` es la rama activa. La rama `super_admin` (6 commits:
  multi-tenant scoping, super admin, super resellers, access codes por
  categoría, fixes) queda PRESERVADA en git por si se quiere retomar.
- **Fix del loading CONSERVADO en main** (commit `273e5c26`): bug real del
  upstream 2.0.1 — las vistas reseller no llaman al footer y el controlador
  no lo renderizaba → páginas del panel reseller sin JS, colgadas
  "loading". Fix: `BaseAdminController::render` renderiza el footer en
  scope reseller y pasa los datos de la vista vía `$vars`;
  `layouts/footer.php` exporta las `$vars` al scope del footer.
- **Producción** (`/home/uypanel`): restaurados los 39 archivos modificados
  por la rama `super_admin` desde main + borradas las migraciones
  002/003 del directorio `migrations/` (si quedaran, el MigrationRunner las
  re-aplicaría). Verificado: los 39 archivos idénticos a main.
- **BD revert quirúrgico** (estado = backup `backup_2026-11-11_01:46:01.sql`):
  - Borrados usuarios 4,5,6,7,10,11 (QA multi-tenant), 12 (jferreira) y
    16 (yybTQKuDXd) — creados hoy; el usuario prefirió borrarlos.
  - Borradas líneas 8, 9, 12 (QA de hoy).
  - Borrados grupos 3 (QA Admins) y 4 (Super Resellers).
  - `ALTER TABLE users_groups DROP COLUMN is_super_admin`.
  - `access_codes`: borrado `nybPU7Cw` (id 5); `resellers` groups
    restaurado a `[2]` (hoy había quedado `[2,4]`).
  - `users_packages` groups restaurado a `[2]`.
  - `migrations`: borradas filas 002/003 (solo queda 001).
  - AUTO_INCREMENT reseteados (users=4, lines=8, groups=3, codes=5).
  - `users_logs` de los usuarios borrados, limpiados.
- **Nginx**: borrado `codes/nybPU7Cw.conf` + reload OK.
- **Backup de seguridad ANTES del revert**:
  `/home/debian/pre_revert_super_admin_2026-11-12.sql` (49 MB, estado con
  el experimento completo, por si se quiere rescatar algo).

### QA del estado revertido (curl, sesiones reales)
- Admin (grupo 1 temporal): login OK; dashboard/users/lines/settings/
  servers/groups 200 completos. (stream_providers 404 = normal en main,
  era página de la rama revertida.)
- Reseller (grupo 2 temporal): login OK vía código `resellers`; TODAS las
  páginas renderizan completas (42-43 scripts, `</body>`) gracias al fix
  del loading conservado; creación de línea E2E OK (crédito descontado).
- BD final = 3 usuarios (jadmin4407, qa_admin, qa_reseller), 7 líneas
  (1-7), 2 grupos (Administrators, Resellers), 4 access codes, 1 migración.
- Usuarios temporales de QA borrados tras la prueba.

### Nota para el futuro
- El modelo "cualquier reseller crea resellers y líneas" en main = activar
  `create_sub_resellers=1` + `subresellers='[2]'` en el grupo Resellers
  (decisión del usuario: por ahora NO — Resellers solo crea líneas, como
  estaba).
- El grupo Resellers (2) ya podía verse afectado por el bug del loading:
  con el fix conservado, el panel reseller funciona completo.

## ⏭️ CONTINUAR AQUÍ (próxima sesión)

1. **REINSTALACIÓN / ACTUALIZACIÓN DEL LOAD BALANCER POR EL USUARIO**:
   - El usuario actualizará el nodo LB (actualmente Ubuntu 20.04 con GLIBC 2.31) a una distribución moderna (Debian 12/13 o Ubuntu 22.04/24.04).
   - **Requisitos previos**: Verificar que el puerto SSH 22 del nodo LB esté abierto y accesible hacia el panel principal (`198.27.81.133`).
   - **Instalación del LB**: Desde la interfaz del panel (`Servers -> Add Server`) o ejecutando el comando CLI correspondiente.
   - **Despliegue automático verificado**: `BalancerCommand.php` ya está preparado para:
     1. Detectar automáticamente la distro del LB (`lsb_release -is` y `-rs`).
     2. Adaptar la lista de paquetes apt (librerías t64 para Debian 12/13 y Ubuntu 24.04, dependencias `libnuma1`, `libgomp1`, `libexpat1`, `librtmp1`, `libcurl3t64-gnutls`).
     3. Desplegar los binarios nativos compilados (PHP 8.3.36 + Nginx 1.29.6 con prefijo `/home/uypanel`) correspondientes desde `/home/uypanel/bin/distros/{debian_13|ubuntu_20|ubuntu_22|ubuntu_24}.tar.gz`.
   - **Prueba de FFmpeg moderno**: Una vez el LB esté en una distro moderna (Debian 12/13 o Ubuntu 24.04 con GLIBC >= 2.35), se puede cambiar `ffmpeg_cpu` a `v8.0` en Settings (`Streaming -> Preferences -> FFMPEG Version`) y verificar que los streams inicien y reproduzcan correctamente sin error de GLIBC.

2. **GIT & REPO STATUS**:
   - Hay 3 commits locales en `main` listos para push:
     - `4229374e`: docs(skill): record MariaDB 11.8.9 security upgrade and system packages update
     - `ac9802a7`: feat(settings): display MariaDB, Redis, FFmpeg and RTMP versions in info tab
     - `be3fe64a`: feat(installer): add multi-distro MariaDB 11.8 and native binary deployment for LBs
   - *Nota de protocolo*: NO pushear a `origin/main` sin instrucción explícita del usuario.

3. **SERVICIOS Y ESTADO ACTUAL EN SERVIDOR PRINCIPAL**:
   - MariaDB 11.8.9 LTS corriendo y asegurada (`max_connections = 400`).
   - Todos los paquetes vulnerables del sistema actualizados (`apt list --upgradable` = 0).
   - Pestaña Info en Settings muestra versiones activas de MariaDB, Redis, PHP, Nginx, Nginx RTMP y FFmpeg.
   - Binarios nativos multi-distro colocados en `/home/uypanel/bin/distros/`.
   - Payload LB (`dist/loadbalancer.tar.gz`) reconstruido y al día.

4. **Limpieza de artefactos QA** (confirmar con el usuario): usuarios
   `qa_admin`/`qa_reseller`, línea `lbtest1` (creada para la prueba del LB),
   access codes `qaResT3st` (tipo 1) y `qaApiT3st` (tipo 3 — expone la REST
   API, borrar antes de producción). Tras borrar códigos: `console.php tools
   access` + verificar.
5. **QA de playback VOD** (la biblioteca YA existe: 678 películas + 123
   episodios vía Watch Folder): reproducir una película y un episodio desde
   el panel/admin y con una línea real (vauth + symlink directo).
6. **QA pendiente** (mismo método: setup + REST API + panel + playback):
   MAG/enigma2, trials (el grupo 2 tiene total_allowed_gen_trials=0 —
   habilitar para probar), sub-resellers, bouquets múltiples, EPG
   (re-importar: BD fresca sin URLs de EPG).
7. **Panel (lado del usuario)**: revisar Settings (defaults del seed),
   re-importar EPG.
8. **Limpieza pendiente**: borrar `/home/uypanel.pre_reinstall` (rollback de
   la instalación anterior) cuando el usuario confirme; payloads viejos de
   /home/debian (~895 MB) si quiere.


## Identidad

- **Nombre**: UyPanel
- **Base**: fork del proyecto original, tag `2.0.1` (commit `e21f9063`), historial git completo conservado
- **Rama de trabajo**: `main` (nuestra)
- **Repo propio (origin)**: https://github.com/m4sterinfo/UyPanel (público, AGPL-3.0)
- **Último commit pusheado**: `4b861388` (docs: translate Russian documentation to Spanish)
- **Upstream original**: desvinculado — SIN remote configurado;
  añadir como `upstream` solo si se quiere mirar fixes (`git remote add upstream ...`)
- **Auth GitHub**: gh CLI autenticado como `m4sterinfo` (credenciales de git vía gh)
- **Identidad git (config local del repo)**: m4sterinfo <jferreira@masterinfo.org>
- **Licencia**: AGPL-3.0 (heredada, mantener — NO cambiar a GPL-3.0)

## Entorno

- Servidor: Debian 13 (trixie), 8 cores, 32 GB RAM, 1.7 TB disco, IP `198.27.81.133`
- Panel instalado en `/home/uypanel` (renombrado desde la ruta original), servicio
  systemd `uypanel.service`, usuario/grupo sistema `uypanel` (uid 105)
- BDs MariaDB: `uypanel` + `uypanel_migrate` (renombradas por RENAME TABLE)
- BD migrada desde XUI el 2026-11-02 (27,672 líneas, 240,557 streams, 2,087 users)
- MariaDB 11.8.9 (actualizado 2026-11-07; repo oficial MariaDB Foundation trixie),
  `max_connections = 400` en /etc/mysql/mariadb.cnf
- Acceso admin: `http://198.27.81.133/x9access9x` (código migrado del panel antiguo)
- Credenciales MariaDB: `/home/debian/credentials.txt` (NO commitear nunca)
- Backups: `/home/debian/pre_rename_backup/dbs_pre_rename.sql.gz` (147 MB, pre-rename)
  y `/home/debian/backup_2026-11-02_15_16_01.sql` (1.2 GB, XUI original)
- **Binarios propios (2026-11-03)**: PHP 8.3.36 + nginx/nginx_rtmp 1.29.6 con
  prefix `/home/uypanel` compilado — NO requieren symlink. Rama de build:
  `build/debian13-php83-uypanel` en third_party/UyPanel_Binaries (`b224e4b`).
  Docker necesario para recompilar (`sudo ./build_all.sh debian13`; borrar
  out/debian_13.tar.gz para forzar rebuild).

## Decisiones tomadas

| Fecha | Decisión | Motivo |
|-------|----------|--------|
| 2026-11-02 | Base del fork = tag 2.0.1 (no main) | Coincide con el panel en producción y la DB migrada |
| 2026-11-02 | Conservar historial git upstream | Permite diff/cherry-pick de fixes del original |
| 2026-11-02 | Binarios/FFmpeg como submódulos en `third_party/` | Repo ligero, actualizables, sin vendor de binarios |
| 2026-11-02 | Instalador con soporte Debian 12/13 | El original 2.0.1 solo soportaba Ubuntu |
| 2026-11-02 | Identificadores técnicos en minúsculas (`uypanel`) | Convención Linux (el original usaba minúsculas para lo técnico) |
| 2026-11-02 | Copyrights del original conservados | Obligación legal AGPL al hacer fork |
| 2026-11-02 | Telemetría al original desactivada | Separación total; los logs quedan locales |
| 2026-11-03 | Packs de idioma ru/bg conservados | Son traducciones runtime para usuarios finales, no docs |

## Registro de cambios (nuestros)

### 2026-11-02 — Instalación y migración de datos
- Panel original 2.0.1 instalado en Debian 13 con instalador parcheado (soporte Debian
  12/13: detección de distro, paquetes t64, MariaDB/MaxMind del sistema,
  libcap2-bin). Librerías del PHP incluido resueltas: `libcurl3t64-gnutls` +
  `libjpeg.so.8` ABI 8 (de .deb Ubuntu) en `/usr/local/lib`.
- redis.conf: eliminada `lazyfree-lazy-server-delay` (KeyDB 6.3.4 no la soporta).
- BD XUI (1.2 GB, 66 tablas) restaurada en la BD de migración y migrada con
  `console.php migrate`: 27,672 lines, 2,087 users, 240,557 streams,
  239,594 streams_servers, 5,062 series, 220,005 episodes, 57 bouquets,
  219 categorías, 18 servers, 22 EPG URLs, 62 packages, 12 groups.
- Optimización usada durante la migración: `SET GLOBAL
  innodb_flush_log_at_trx_commit=2` (13.5x más rápido); revertido a 1 al terminar.

### 2026-11-02 — Creación del fork UyPanel
- Fork desde tag `2.0.1` con historial completo; rama `main` propia.
- Submódulos: `third_party/UyPanel_Binaries` (@ `ff034e5`),
  `third_party/UyPanel_FFMPEG` (@ `43b01ca`) — forks propios de upstream renombrados.
- Skill `.devin/skills/uypanel/` creado (SKILL.md + STATE.md).
- Repo GitHub creado (se creó con errata "UyPnel" → renombrado a UyPanel) y
  pusheado. Initial commit de GitHub (LICENSE GPL-3.0 incorrecta) reemplazado
  por force push con el historial del fork (AGPL-3.0 correcta).

### 2026-11-02 — Rebranding completo y separación total del original
- Barrido de rebranding en 176 archivos (branding del proyecto original → UyPanel/m4sterinfo)
  (README, docs, UI, langs, CLI, Makefile, instalador, workflows, test_installer).
- Repos de soporte propios (forks renombrados): `m4sterinfo/UyPanel_Update`
  (changelog, GeoLite lists, api_server), `UyPanel_Binaries`, `UyPanel_FFMPEG`.
- Git LFS: 20 archivos (~665 MB) — objetos descargados del LFS del original;
  al pushear se suben al LFS propio. Añadidos GeoLite2-City/Country (extraídos
  del payload oficial 2.0.1) — eran los únicos archivos del payload no trackeados.
- Telemetría desactivada: `CertbotCronJob` ya no llama a
  `DiagnosticsService::submitPanelLogs()`.
- Constantes de update (`src/core/Config/AppConfig.php`): `GIT_OWNER=m4sterinfo`,
  `GIT_REPO_MAIN=UyPanel`, `GIT_REPO_UPDATE=UyPanel_Update`.
- Release 2.0.1 publicado: https://github.com/m4sterinfo/UyPanel/releases/tag/2.0.1
  (UyPanel.zip 435 MB + loadbalancer.tar.gz 292 MB + hashes.md5). El workflow
  build-release se disparó solo y subió un zip del código original —
  eliminado del release; assets re-subidos a mano.

### 2026-11-02 — Renombrado técnico en producción (ruta original → uypanel)
- Repo: renombradas rutas con el nombre antiguo (ministra/template/uypanel,
  nginx realip_uypanel.conf) y barrido de identificadores técnicos en 143
  archivos: `/home/uypanel`, servicio `uypanel`, BDs `uypanel`/`uypanel_migrate`,
  usuario/grupo `uypanel`, tarball `uypanel.tar.gz`.
- Servidor migrado: BDs por RENAME TABLE + grants nuevos + drop viejas; usuario/
  grupo renombrados; directorio movido; payload rebrandeado desplegado;
  config.ini (database=uypanel); redis.conf rutas nuevas; crontabs root y
  uypanel actualizados (el del root tiene chattr +i — quitar/poner para editar);
  fstab tmpfs rutas nuevas; unidad `uypanel.service`; setcap nginx;
  message_of_day "Welcome to UyPanel".
- Logo propio: `docs/_media/UyPanel_logo.jpg` (de uy.v2apk.com/logos/
  UyPanel_logo.jpg), referenciado en los 3 READMEs.
- Logos del panel reemplazados (admin + player, logo.png y logo-topbar.png):
  procesados desde el logo propio (recorte 650x640 + fondo oscuro a
  transparencia vía GD). Desplegado en el servidor.
- Favicon regenerado (ICO 32x32+16x16 desde el icono "U") — la primera versión
  tenía offsets mal (22 en vez de 38) y el navegador la ignoraba; corregido.
- Donaciones (Settings > Info, `src/public/Views/admin/settings.php`):
  BTC `bc1qsgsmx8nv03elxypklj4zw5rtaxd9707a0ne0zf`, ETH
  `0x1cc44467FC38aF023463CA71AA9F26A7Bc771872`, USDT **TRC-20**
  `TEVJABnsenDEDVba5teFJdVksppmrc3dVg`; fila Litecoin eliminada. QR dinámico.
- Eliminado `login-bg.webm` (branding original) y su referencia en la vista.

### 2026-11-03 — Seed database.sql rebrandeado + release actualizado
- `database.sql` es LFS: al hacer los barridos era un puntero (grep lo saltó).
  Corregido: placeholder antiguo → `{UyPanel_ID}` (el código de
  PlaylistGenerator ya esperaba el nuevo — sin este fix la generación de
  playlists en instalaciones nuevas mostraba el literal), `server_name` y
  `Welcome to UyPanel`.
- BD de producción: escaneo de 322 columnas de texto — única referencia
  residual en `output_devices` (plantilla M3U Plus: atributo id con nombre antiguo → placeholder nuevo),
  corregida en caliente. Playlists funcionando en producción.

### 2026-11-03 — Documentación traducida al español
- Traducidos: `MIGRATION.md`, `ARCHITECTURE.md`, `specs/MODULE_SYSTEM_SPEC.md`
  (en ruso) y el sitio `docs/ru/` (18 archivos) → nuevo sitio `docs/es/`;
  `docs/ru/` eliminado.
- Docsify: `index.html` con ruta `/es-es/`, redirect raíz → guía española,
  `_navbar.md` con switcher Español/English.
- README: enlaces de docs a `m4sterinfo.github.io/UyPanel` (español primero).
- `tools/run_scan.sh`: quitada la ruta hardcodeada del disco del autor original.

### 2026-11-03 — Comentarios en ruso traducidos al español
- Barrido completo: 1.574 líneas en 179 archivos PHP + archivos no-PHP
  (lb_configs/nginx.conf, src/bin/nginx/conf/nginx.conf, test_installer,
  .github/workflows/release-notifier.yml, tools/test-install/*,
  tools/install_xdebug.sh, tools/test_player_api.sh,
  tools/update_top_contributors.py, tools/test-install/README.md).
- Método: inventario por archivo:línea → dicts de traducción (Python) →
  aplicador que preserva la indentación; php -l OK en los 179 archivos.
- Incluye los 6 strings rusos: mensajes de excepción de ServiceContainer y
  un console.error en stream_categories.php.
- Conservados a propósito (datos funcionales, no comentarios): packs de
  idioma ru/bg (src/includes/langs/*.ini), mapa de transliteración y teclado
  cirílico del portal MAG (ministra/global.js, layer.search_box.js), nombres
  nativos de idiomas (ministra/external/settings/g_play.html).
- Commit: `037f50f6` (196 archivos, 3926 líneas cambiadas 1:1). Pusheado.

### 2026-11-03 — Push + GitHub Pages activados
- Push de `689474bd..3cb56994` a origin/main (traducción de comentarios + STATE.md).
- GitHub Pages activado vía API (source: rama `main`, carpeta `/docs`).
  Sitio: https://m4sterinfo.github.io/UyPanel/ — verificado: raíz 200
  (redirect a guía española), ruta `#/es-es/` 200, `es/README.md` 200.

### 2026-11-03 — Binarios reconstruidos con prefix uypanel + PHP 8.3.36 (fix PHP2Shell)
- **Symlink de la ruta original ELIMINADO** — los binarios nuevos tienen el prefix
  `/home/uypanel` compilado dentro (php ini path/extension_dir, nginx prefix).
- Build 1 (generación de la época): submódulo pineado a `42d5096` (PHP 8.1.34)
  + parche prefix → rama `build/debian13-uypanel-prefix` (83fdff6, luego 9014732
  con pin nginx 1.29.6 + flv 1.2.13 tras fallar nginx 1.31.8 contra flv 1.2.14:
  `NGX_USE_IOCP_EVENT` undeclared). Desplegado y verificado.
- Build 2 (generación nueva): submódulo `ff034e5` (PHP 8.3.36, pecl pins,
  la extensión Rust ya sincronizada en el fork) + prefix + mismo pin
  nginx → rama `build/debian13-php83-uypanel` (`b224e4b`). Desplegado.
- **Motivo del salto a 8.3: PHP2Shell** (CVE-2026-109618/109619, RCE crítico
  no autenticado, explotado activamente; parcheado 21-oct-2026 en 8.2–8.5).
  PHP 8.1 EOL desde dic-2025 → sin parche posible. 8.3.36 = parcheado.
- Hardening añadido a php.ini: `session.upload_progress.enabled = Off`
  (vector del PoC público; el panel no usa barras de progreso).
- Compatibilidad 2.0.1 con 8.3 verificada: console.php status OK, lint de
  todo src OK (único fallo: doc de igbinary, no ejecutable), login 200 sin
  warnings, 4 pools + nginx 80/443 OK, DB OK, JPEG OK (WebP FAIL = igual que antes).
- `utf8_decode()` (deprecado en 8.2) reemplazado por `mb_convert_encoding()`
  en api.php (commit `db5763a6`).
- Docker instalado en el host (docker.io 26.1.5 de Debian 13) para los builds.
- Backups: `/home/debian/bin_backup_2026-11-03/` (php/nginx/nginx_rtmp 8.1.33
  originales + `php_8.1.34/` intermedio). Rollback = parar panel, restaurar
  bin/, arrancar (requiere recrear el symlink de la ruta original si se vuelve a 8.1.33).
- Nota: el nuevo PHP enlaza contra libjpeg.so.62 NATIVA de Debian 13 — el hack
  de libjpeg.so.8 en /usr/local/lib ya no es necesario para los binarios nuevos
  (se conserva por si se hace rollback a los binarios viejos).
- Nota: el puerto 80 lo bindea uypanel vía sysctl
  `net.ipv4.ip_unprivileged_port_start=0` (/etc/sysctl.d/50-allports-nonroot.conf),
  NO vía setcap.
- Submódulo repuntado a `b224e4b` en el repo principal.

### 2026-11-04 — FIX CRÍTICO: demonios duplicados agotaban MariaDB (199 CacheHandler)
- **Síntoma**: `Too many connections` en todo el panel; 200/200 conexiones
  MariaDB en `Sleep`, `Aborted_connects` 16k+. Signals/Watchdog/Queue/Network
  a 0 procesos (morían al no conseguir conexión); admin y player API degradados.
- **Causa raíz (bug heredado del upstream 2.0.1)**: `cli_set_process_title()`
  REEMPLAZA el cmdline en `ps` → los greps del cmdline nunca encuentran los
  demonios ya titulados:
  1. `ServersCronJob` (cada minuto): `grep cache_handler` cuenta 0 aunque haya
     199 vivos → lanza OTRO cada minuto.
  2. `DaemonTrait::killStaleProcesses('console.php cache_handler')` no matchea
     el título `UyPanel[CacheHandler]` → las instancias viejas nunca mueren.
  3. Bonus: la lista de PIDs de awk va separada por `\n` → `kill -9 123\n456`
     solo ejecuta el primero (sh trata el resto como comandos).
- CacheHandler es el único demonio de bucle infinito real (Watchdog y Queue
  tienen `break` incondicional tras 1 iteración y se relanzan solos — diseño
  upstream, no leak). Signals lo mata cada minuto RootSignalsCronJob
  (`pgrep -f 'UyPanel\[Signals\]'`) y hace el trabajo él mismo.
- **Fix** (commit `32c6707e`, desplegado a /home/uypanel): títulos en
  minúscula `UyPanel[cache_handler|watchdog|queue|scanner]` (los greps
  existentes en ServersCronJob/api.php siguen funcionando sin tocarlos),
  `killStaleProcesses('cache_handler')` (matchea título Y cmdline) y kill en
  una sola línea. Signals SIN tocar (interplay con el cron de root).
- **Mitigación**: `pkill -9 -f 'UyPanel\[CacheHandler\]'` (los 199) +
  `SET GLOBAL max_connections=400` + persistido en /etc/mysql/mariadb.cnf.
- **Verificado**: 1 solo `UyPanel[cache_handler]` estable (>7 min), watchdog
  ciclando por diseño, Threads_connected 5/400, `status 1` OK (DB +
  migraciones), admin 200/302, player API 200 con credenciales reales
  (`"auth":1` — los 404 con credenciales falsas son anti-probe por diseño;
  verificado con usuario real: `"message":"Welcome to UyPanel"`).
- Lección: al tocar títulos de proceso, TODOS los greps de detección
  (ServersCronJob, api.php, process_monitor) deben matchear el título real.

### 2026-11-04 — Reinstalación limpia validada desde el repo (tras BD vaciada)
- El usuario restauró a mano un backup antiguo sobre la BD `uypanel` y quedó
  VACÍA (0 tablas) — sin datos importantes dentro (confirmado por él; nos
  separamos del proyecto original). Decisión: **reinstalación limpia desde
  NUESTRO repo** para validar el camino de despliegue completo.
- Build fresco: `make main` → `dist/UyPanel.zip` 451 MB desde HEAD (incluye
  video login, comentarios ES, todos los fixes). Instalador del repo
  (`install`) + payload a `/home/debian/reinstall/` (borrado tras instalar).
- Limpieza previa: stop uypanel, umount tmpfs (content/streams, tmp),
  `/home/uypanel` → `/home/uypanel.pre_reinstall` (rollback; borrar cuando se
  confirme). Crontabs se reinstalan solos vía `console.php startup` ✓.
- **GAP de despliegue #1 (FIX en instalador, commit aparte)**: el instalador
  escribía redis.conf con `requirepass #PASSWORD#` LITERAL (nunca reemplazado)
  y el seed trae `redis_password=''` → Redis roto de fábrica. Ahora el
  instalador genera password de 64 chars, lo escribe en redis.conf Y hace
  UPDATE settings.redis_password. Verificado: auth+ping true vía extensión
  redis del panel.
- **GAP de despliegue #2 (conocido, workaround aplicado)**: el payload trae los
  binarios ORIGINALES de upstream (PHP 8.1.33) con el prefix antiguo
  compilado → en nuestro fork (instala en /home/uypanel, SIN symlink) el PHP
  no encuentra php.ini ni configs → sin extensiones (fatal igbinary en
  autoload) y pools caídos. El upstream no lo sufre porque instala en
  la ruta antigua. Solución aplicada: desplegar `out/debian_13.tar.gz` (PHP
  8.3.36 + nginx 1.29.6, prefix uypanel) sobre bin/ + `chown -R uypanel:uypanel
  /home/uypanel/bin` (el tar restaura owner interno del build — hacer chown
  SIEMPRE tras extraer binarios). **PENDIENTE DE DECISIÓN**: reemplazar los
  LFS de src/bin/{php,nginx,nginx_rtmp} por nuestros builds para que el
  payload instale correcto de fábrica (afecta release assets; trade-off Ubuntu).
- **GAP #3 (menor)**: `tar -tvf` del payload confirma que php.ini SÍ va en
  `bin/php/lib/php.ini` (no en etc/) — el binario lo busca ahí.
- Resultado: panel fresco operativo — código de acceso NUEVO generado e
  insertado por el instalador: **`7JDEeDMG`** → `http://198.27.81.133/7JDEeDMG`
  (el anterior `x9access9x` quedó en el backup movido; la BD es nueva). Tabla
  `users` vacía → el primer acceso muestra el flujo setup (SetupController)
  para crear el admin. Credenciales MariaDB nuevas en
  `/home/debian/credentials.txt` (600). BDs recreadas de cero por el
  instalador (uypanel + uypanel_migrate vacía — el origen XUI sigue en
  `/home/debian/backup_2026-11-02_15_16_01.sql` por si hiciera falta).
- Verificación completa: 4 pools, status 1 OK (DB + migraciones), admin 302→
  login 200 (41 KB), redis auth OK, video login desplegado (1,432,592 B),
  crontabs root 2 + uypanel 23, demonios singleton (1 cache_handler, 1 queue,
  1 watchdog — el fix del ciclo de vida se valida en instalación fresca ✓).

### 2026-11-04 — Bugs del panel fresco: idioma bg + bouquet NULL + release 2.0.2
- **Bug #1 — menú en búlgaro al guardar perfil** (reportado por el usuario:
  "cambié el tema y el menú quedó en ruso"): `verifyPostTable()` persistía
  verbatim los `column_default` de information_schema — MariaDB ≥ 10.2
  devuelve los defaults de string ENTRECOMILLADOS (`'en'`) → el admin creado
  por setup quedó con `lang = 'en'` (con comillas) → el select de idioma del
  perfil no matcheaba → select2 caía al primero alfabético (`bg`) → al guardar
  el perfil (para el tema) se escribió `lang='bg'` → menú en cirílico. Fix:
  normalizar defaults entrecomillados en `verifyPostTable` (commit `eac4a201`,
  desplegado). Fila del admin sanada a `lang='es'`.
- **Bug #2 — panel en blanco tras crear un bouquet vacío** ("todo empezó a
  fallar al crear el bouquet test"): el bouquet se crea con
  bouquet_channels/movies/radios/series = NULL (nullable sin default) y
  `BouquetService::getAll():197` hacía `array_merge(json_decode(NULL)...)` →
  TypeError → el boot del contexto admin fallaba en CADA petición (catch →
  camino legacy) y el legacy moría después → páginas admin en blanco (200 con
  0 bytes). Fix: cast `(array)` en los 5 json_decode (commit `bac2def5`,
  desplegado) + fila del bouquet sanada a `'[]'`. Login verificado: 200 con
  8,848 bytes y HTML correcto.
- **Falso positivo — mapa mundial**: la consola del navegador spameaba
  `scale(NaN)` de jvectormap; el `world-mill-en.js` SIEMPRE estuvo en repo y
  payload (un `find` truncado me confundió). Es ruido cosmético del widget
  cuando el contenedor mide 0 (típico del preview del IDE). Sin cambio.
- **Release 2.0.2 publicado**: https://github.com/m4sterinfo/UyPanel/releases/tag/2.0.2
  - Payload con NUESTROS binarios (PHP 8.3.36 + nginx 1.29.6, prefix uypanel)
    — commit `6225c356` (317 archivos: binarios reemplazados, extensiones 8.1
    fuera, headers mbstring 8.3 dentro, ioncube 8.3, php.ini con hardening
    session.upload_progress Off — antes solo vivía en el desplegado).
  - CI: `build-release.yml` ahora hace fetch LFS (commit `a88e3069`) — sin eso
    los assets salían con punteros rotos.
  - **18 objetos LFS nunca se subieron al repo** (solo 4 el Nov 2) — el primer
    run del workflow falló con 404 del LFS; subidos con `git lfs push origin
    2.0.2` (el `--all` falla: el historial referencia versiones viejas sin
    objetos locales — usar push por ref).
  - Tag movido a `bac2def5` (force) para que los assets incluyan el fix del
    bouquet; workflow re-lanzado.
  - `release-notifier.yml` ELIMINADO (commit `1ff29b33`): notificaba al canal
    de Telegram del original y el fork no tiene esos secrets (fallaba siempre).
  - Versión: `UyPanel_VERSION` 2.0.1 → 2.0.2 (commit `308d5f20`).
- Estado del servidor tras todo: panel operativo (login OK, admin `jadmin4407`
  lang es), demonios singleton, BD sana. Pendiente del usuario: revisar Settings
  (defaults del seed), EPG, crear users/streams si quiere.

### 2026-11-04 — Incidente: `chmod -R 777 /home` externo + restauración de permisos
- A las 01:19:47 alguien ejecutó `sudo chmod -R 777 /home` desde una TTY
  interactiva (pts/1, PWD=/home/debian) — NO fue el agente (journalctl lo
  registra: `sudo[2819115]: root : TTY=pts/1 ; COMMAND=/usr/bin/chmod -R 777 /home`).
  **CONFIRMADO por el usuario (2026-11-04): fue él, modificando permisos de
  carpetas vía SSH.** Efectos:
  todo /home a 777 → git veía ~6,000 archivos "modificados" (exec bit),
  `~/.ssh` con perms abiertos (sshd rechaza claves así), credentials.txt,
  server.key de nginx y sockets php-fpm expuestos a cualquier usuario local.
- **Restaurado**:
  - `~/.ssh` → 700, contenido 600, dueño debian (CRÍTICO para SSH).
  - `credentials.txt` → 600.
  - Repo git + submódulos: modos restaurados desde el índice
    (`git ls-files -s`: 100644→644, 100755→755, dirs 755) → `git status` limpio.
  - `/home/uypanel`: modos canónicos aplicados desde los tarballs REALES del
    payload (`dist/UyPanel.zip → uypanel.tar.gz`, 6,321 entradas) y de
    binarios (`third_party/UyPanel_Binaries/out/debian_13.tar.gz`, 597) —
    p. ej. `status/update/service/tools` 770, binarios nginx 550, dirs
    bin 750. Runtime no cubierto por tarballs: dirs 755, files 644
    (309,487 en content/streams tmpfs incluido), sockets 660 (= listen.mode
    de los pools; se recrearán solos igual al reiniciar php-fpm).
- **Verificado tras restaurar**: uypanel active, 4 pools, admin 302, player
  API 200 con credenciales reales, `status 1` OK, `daemons.sh` 770 OK.
  Únicos ELF sin exec: respaldos inofensivos (redis-server_6.2.2 viejo,
  ioncube_loader_lin_8.1.so no cargado — las .so no necesitan exec).
- **Lección**: NUNCA `chmod -R 777 /home` — rompe SSH y expone secretos; para
  poder editar archivos concretos usar `chown debian:debian <archivo>` (como
  ya se hizo con login-bg.mp4). Los modos canónicos del desplegado viven en
  los tarballs del payload, no en el índice git (los entry scripts son 644 en
  git pero 770 desplegados).

### 2026-11-04 — Fix: la notificación de updates nunca aparecía (cron:update roto en CLI)
- **Síntoma** (usuario): panel en 2.0.1 sin aviso del release 2.0.2 publicado.
- **Causa raíz (heredada del upstream 2.0.1)**: `cron:update` (único escritor de
  `settings.update_data`, de donde sale el icono del header y la tarjeta de
  Settings) lee la global `$gitRelease`, que SOLO se inicializaba en el bootstrap
  web (`src/www/init.php:45`). En CLI era siempre null → el cron salía en
  silencio con "GitRelease service not initialized" (exit 1; visible en
  tmp/logs/error_log.log, entradas base64). Además el cron corre `0 0 * * *`
  (medianoche) y los crontabs se instalaron ~02:20 → jamás había corrido.
- **Fix**: `XC_Bootstrap::boot(CONTEXT_CLI)` ahora crea `$gitRelease` global
  tras initCoreUtilities (commit `646d63fa`, desplegado a /home/uypanel/bootstrap.php).
- **Verificado**: `console.php cron:update` → "Update is available!",
  caché `tmp/gitapi_UyPanel_stable` creada, `settings.update_data` =
  `{"version":"2.0.2","changelog":[],"url":".../releases/tag/2.0.2"}` → icono
  de update visible en el header (version_compare 2.0.2 >= 2.0.1 ✓).
- **changelog.json**: `m4sterinfo/UyPanel_Update` NO tenía changelog.json
  (404; el repo de updates original tampoco — changelog vacío era lo normal).
  Creado en el clone local `/home/debian/UyPanel_Update` (commit `dc04e3e`,
  SIN pushear aún): entradas 2.0.1 y 2.0.2 en español, orden ASCENDENTE
  (obligatorio: el filtro del cron recorre el array invertido y corta al
  llegar a la versión actual). Formato: `[{"version","changes":[...]}]`.
- **Flujo de update completo verificado**: release 2.0.2 estable con assets
  `update.tar.gz` + `hashes.md5` (md5 de update.tar.gz incluido) → el botón
  "Update Server" de Settings puede aplicar la 2.0.2 al panel 2.0.1.

### 2026-11-04 — QA: líneas/resellers/playback + 3 bugs corregidos
- **Setup de QA** (artifacts en BD, borrar cuando el usuario decida): admin de
  prueba `qa_admin` (grupo 1, api_key 32-hex), reseller `qa_reseller` (grupo 2,
  10 créditos, creado vía REST API `create_user`), líneas `qa_line1..4`
  (reseller) + `qa_adminline` (REST `create_line`). Access codes de prueba:
  `qaResT3st` (tipo 1) y `qaApiT3st` (tipo 3, REST API) — PENDIENTE borrar.
  El usuario ya tenía: código reseller `resellers` (tipo 1), package "test"
  (users_packages id 1: is_line, 1 crédito/30 días, groups [2], bouquets [1]),
  bouquet "test" (canal 1), canales Bein Xtra (id 1) + RT France (id 2),
  línea `josematest` (admin).
- **Resultados**: login reseller ✓, dashboard ✓, creación de líneas por
  reseller ✓ (créditos 10→9→8..., users_logs correctos), playback TS y HLS
  ✓ para TODAS las líneas (qa_line1/2, josematest, qa_adminline — 200
  video/mp2t ~4 Mbps / playlist HLS válida), lines_live tracking ✓ y reap
  automático al desconectar ✓. `api?action=connections` del reseller da
  result:false — CORRECTO (grupo 2 tiene reseller_client_connection_logs=0).
- **Bug #4 — assets del panel reseller fuera del payload** (commit `86dacde6`):
  `src/public/assets/reseller` era symlink ABSOLUTO a la ruta antigua (upstream) →
  roto en nuestro prefix; el cp del Makefile lo saltaba → el panel reseller
  salía sin CSS/JS. Fix: symlink relativo `admin` + Makefile cp -P (preserva
  symlinks; el loop de update acepta -L). Desplegado a mano en el server.
- **Bug #5 — login reseller HTTP 500** (commit `baa567ad`): las páginas login
  son noBootstrapPages (el FC no carga bootstrap) y el ResellerLoginController
  migrado no se auto-bootstrappeaba → $db/$language null → fatal tras <title>.
  Fix: require includes/admin.php al inicio de index(). Desplegado.
- **Bug #6 — verifyPostTable inlineaba defaults de función** (commit `c5448d21`):
  information_schema devuelve `current_timestamp()` como string; se insertaba
  como literal → zero date (0000-00-00) en lines.updated y streams.updated de
  filas NUEVAS → rompe la detección de cambios del cache_engine (getChanged-
  Lines/Streams compara mtime vs updated). Fix: defaults con forma de función
  se OMITEN (la BD aplica el suyo). Desplegado + filas dañadas reparadas
  (lines.updated=FROM_UNIXTIME(created_at), streams.updated=FROM_UNIXTIME(added)).
  OJO: opcache revalidate_freq=20s — un test inmediato tras desplegar puede
  usar el código viejo (pasó con qa_line3).
- **Notas del flujo**: la player API imita la página 404 de nginx a propósito
  (generateError/generate404, anti-probe) — un 404 "de nginx" en /live o
  player_api suele ser INVALID_CREDENTIALS u otro deny del panel. Las líneas
  nuevas tardan ≤5 min en entrar a la caché de streaming (cache_engine */5) —
  reproducir inmediatamente tras crear da 404 INVALID_CREDENTIALS: normal.
  REST create_line NO aplica la duración del package (exp_date null salvo que
  se envíe exp_date) — el UI la calcula y la envía; comportamiento upstream.
- **Debug temporal usado y revertido**: debug_show_errors 1→0 (revertido),
  access_log qa_fmt en nginx (quitado). `tools access` regenera confs de
  códigos + reload nginx (útil para códigos nuevos).

### 2026-11-04 — Update 2.0.1→2.0.2 vía UI + incidente de arranque (resuelto)
- El usuario aplicó el update desde la UI (botón "Update Server" → señal
  `{"action":"update"}` → RootSignalsCronJob → `console.php update update` →
  `sudo python3 update` → tar + post-update). **Panel ahora en 2.0.2**
  (`servers.uypanel_version=2.0.2`, AppConfig desplegado 2.0.2, status 1,
  sin migraciones, update_data=NULL — correcto: 2.0.2 es la última).
- **El update SOBRESCRIBIÓ bootstrap.php** con la versión del tag 2.0.2
  (anterior al fix `646d63fa`) → re-desplegado a mano tras el update.
  LECCIÓN: cada update desde un tag anterior al fix revierte bootstrap.php;
  a partir del próximo release (2.0.3+) el fix va incluido y esto deja de pasar.
- **Incidente**: el usuario generó DOS señales de update → dos
  `console.php update` en paralelo → dos `python3 update` compitiendo. El
  `service start` arrancó ANTES de que el update aplicara los chmod →
  `daemons.sh: Permission denied` (pools php-fpm nunca arrancaron) y un
  `nginx.pid` huérfano root-owned en bin/nginx/logs/ bloqueó el arranque de
  nginx como uypanel (Permission denied silencioso: stderr→/dev/null en el
  script service). nginx_rtmp y redis sí arrancaron; panel DOWN (HTTP 000)
  ~4 minutos.
- **Recuperación**: rm del nginx.pid huérfano + chmod 0771 daemons.sh +
  `systemctl restart uypanel` → nginx 80/443 ✓, 4 pools ✓, sockets ✓,
  admin 302→login 200 (8,848 B) ✓, video login intacto ✓, demonios
  singleton ✓ (1 cache_handler, 1 watchdog).
- **Notas del flujo de update**: la señal `update_binaries` que emite
  `status` tras cada update lanza `console.php binaries` (root) — SOLO
  sincroniza GeoLite mmdb desde releases de UyPanel_Update; sin releases
  devuelve null y es no-op silencioso (los mmdb vienen en el payload).
  El `nginx -s reload` de cron:servers corre como root cada minuto.
- Pendiente opcional: publicar release GeoLite en UyPanel_Update para que
  `binaries` pueda restaurar mmdb borrados (requiere refresco manual igual).

### 2026-11-04 — Limpieza de duplicados + lock de escaneo exclusivo (force incluido)
- **Duplicados**: la carrera de los dos escaneos simultáneos dejó 141 películas
  duplicadas (819 streams type=2 para 678 fuentes únicas). Episodios OK
  (123=123 — la serie se escaneó una sola vez).
- **Limpieza** (BD + shell): conservado el id más antiguo de cada
  `stream_source`; borrados dup streams + streams_servers + queue;
  `watch_logs.stream_id` repuntado al stream conservado; 142 symlinks
  huérfanos de content/vod borrados (141 dups + el `31.mp4` del experimento
  S05E01). Estado final: **678 películas + 123 episodios = 801 streams = 801
  symlinks 1:1**; `to_analyze` 0 (las 138 ya analizadas).
- **Aclaración clave**: con `movie_symlink=1` NUNCA se transcodifica —
  `StreamProcess::startMovie` hace `ln -sfn original content/vod/{id}.mp4`
  (los 943 "archivos" eran symlinks, 0 CPU). El `auto_encode` solo encola ese
  paso. El CPU 100% fue SOLO el doble escaneo. Los mp4 h264+aac se sirven
  directos — config óptima tal cual.
- **Fix anti-duplicados** (commit `5e59a45d`, desplegado):
  - `CronTrait::acquirePidLock()`: lock atómico O_EXCL (fopen 'x') con
    limpieza de holder muerto y release en shutdown — sustituye el patrón
    check-then-write que tenía ventana de carrera durante el boot (~1-2s).
  - `WatchCronJob`/`PlexCronJob`: el check "already running" aplica TAMBIÉN
    con force (antes se saltaba con arg).
  - `WatchController::apiFolder`/`PlexController::apiLibrary` (force):
    devuelven `result:false` si ya hay escaneo → la UI muestra toast de error
    en vez de no-op silencioso.
- **Verificado**: test determinista del lock (holder 6s → concurrente
  rechazado; stale → limpiado y adquirido; pidfile borrado al terminar) +
  escaneo real post-limpieza sin nuevos duplicados (678=678).
- Comportamiento nuevo a documentar para el usuario: si pulsa force mientras
  corre un escaneo, verá toast de error — reintentar cuando termine (el cron
  de 5 min cubre los folders activos igualmente).

### 2026-11-04 — Incidente CPU 100%: doble escaneo + encode queue (resuelto)
- **Síntoma** (usuario): escaneo del folder de películas (`/mnt/vod/Peliculas/`,
  684 archivos, folder 2 con auto_encode=1, movie_symlink=1, ffprobe_input=1,
  ignore_no_match=1) → load average 45-68 (8 cores), swap lleno, 33 zombies.
- **Causa**: DOS escaneos concurrentes (el botón force NO tiene lock exclusivo
  — el check "already running" solo aplica al cron programado) × thread_count
  50 → ~100 watch_item concurrentes (cada uno: boot PHP + guessit + ffprobe +
  TMDb) + 2×50 sh wrappers.
- **Resolución**: pkill de los 2 padres + watch_item + guess. Datos intactos
  (636/684 películas ya creadas; 0 filas parciales — verificado streams sin
  servers = 0). Load de vuelta a 10 en ~3 min; zombies reabsorbidos.
- **Prevención aplicada (settings, vía BD + clearSettingsCache)**:
  `thread_count` 50 → **8** (8 cores) y `max_encode_movies` 10 → **2** (decisión
  del usuario: la cola de 138 películas a encode drenará lento pero sin
  saturar; el análisis to_analyze es ffprobe secuencial del cron:vod, ligero).
- **Lecciones**: (1) force de Watch/Plex es acumulativo — no pulsarlo mientras
  corre un escaneo; (2) thread_count alto solo tiene sentido en máquinas
  grandes; (3) el swap 1.5GB se llena en bursts — drena solo, no crítico con
  23 GB RAM disponibles.

### 2026-11-04 — FIX: Watch Folder/Plex nunca escaneaban (globals huérfanos + paths fantasma)
- **Síntoma** (usuario): creó un Watch Folder (series, `/mnt/vod/Series/`) y lo
  forzó — `last_run` seguía en 0, nada se importaba.
- **Causa raíz (upstream 2.0.1, migración de módulos incompleta — verificado
  contra el payload original: idéntico)**:
  1. `WatchCron::run()`/`PlexCron::run()` leen como globales `$rForce`,
     `$rScanOffset`, `$rThreadCount`, `$rMaxItems` (`$F7fa29461a8a5ee2`
     ofuscado) — definidos en NINGÚN sitio del código. La query programada
     compara `UNIX_TIMESTAMP()-last_run > NULL` → nunca matchea (y
     `last_run` default 0, no NULL); el force pierde el arg CLI.
  2. `WatchItemCommand`/`PlexItemCommand` ponen `$rThreadData` (y
     `$rTimeout`/`$rStreamDatabase`) en scope LOCAL; `WatchItem::run()`/
     `PlexItem::run()` los leen como globales → cada item moriría con null.
  3. Los spawns apuntan a `includes/cli/{watch_item,plex_item,record,certbot}.php`
     — archivos que NO existen (ni en el payload upstream). Los entry points
     reales son comandos de `console.php`: `watch_item`, `plex_item`,
     `certbot`, `record`. Sitios: WatchCron:227, PlexCron:332/334,
     MovieService:648, SeriesService:290, RootSignalsCronJob:502,
     VodCronJob:58.
- **Fix** (commit `acbe002f`, 10 archivos, desplegado): los CronJob publican
  los globals (`$GLOBALS['rForce'/'rScanOffset'/'rThreadCount'/'rMaxItems']`
  desde settings `scan_seconds`/`thread_count`/`max_items`), los ItemCommand
  globalizan sus datos, y TODOS los spawns van vía `console.php <comando>`.
  Renombrado `$F7fa29461a8a5ee2` → `$rMaxItems`.
- **Verificado end-to-end** (folder 1, series, `/mnt/vod/Series/`, 123 archivos):
  3 escaneos → 4 series (El Equipo A 94 eps, Ana 10, Almost Human 13,
  After Life 6), 123 episodios, metadatos TMDb en español + covers descargados
  localmente, `last_run` actualizado, watch_logs 108×status1.
- **Parser**: `settings.parse_type` cambiado `ptn` → `guessit` (PTN no
  reconoce rangos multi-ep `S03E02-03` → título basura → no-match; guessit
  sí: `episode:[2,3]` → importa E02 con display "S03E02-03"). Cambiado por BD
  (UI: Settings → VOD Parser).
- **`fallback_title` activado en el folder 1** (UI: editar folder → "Fallback
  to Folder Name"): archivos `01x01.mp4` (nombre solo en la CARPETA — After
  Life, Almost Human) matchean por nombre de carpeta; S/E persisten del parse
  del filename. Sin esto: 19/123 no-match.
- **Quirk menor observado**: en el primer escaneo con 50 threads paralelos,
  16/123 items crearon su episodio pero no escribieron el log status-1 en
  watch_logs (fallo transitorio bajo burst; datos completos; en re-escaneo el
  log se escribe bien). Cosmético — vigilar si recurrence con bibliotecas grandes.
- Nota: el 404 de `POST /api` con password incorrecta es el anti-probe de
  InternalApiController (imita la página 404 de nginx) — la API interna
  FUNCIONA con el password real (`live_streaming_pass`); `/api` llega a
  `/api.php` vía el fallback `@extensionless-php` de nginx.
- El usuario corrigió a mano el match de "Ana" (PTN la había matcheado a una
  serie vieja; la real es tmdb 102625, 2020).

### 2026-11-04 — Fix: páginas watch/plex del panel en blanco ("congeladas")
- **Síntoma** (usuario): `http://198.27.81.133/7JDEeDMG/watch` se queda
  congelada/en blanco. El menú enlaza `watch` (Watch Folder, bajo Contenido).
- **Causa raíz (bug upstream, commit `23070985` del 15-mar-2026)**: para resolver
  conflictos de autoloader renombraron `Admin/WatchController` →
  `AdminWatchController` y `Admin/PlexController` → `AdminPlexController`, pero
  SOLO actualizaron la ruta de `logout`. Las rutas `watch`/`plex` siguieron
  apuntando a los controladores del MÓDULO (`modules/watch/WatchController`,
  `modules/plex/PlexController`), cuyo `index()` incluye únicamente la vista
  desnuda — sin `renderUnifiedLayoutHeader`, sin footer, sin CSS/JS → página
  sin estilos ni scripts (el usuario la percibe como "congelada").
- Los wrappers correctos (`AdminWatchController`, `AdminPlexController`,
  `BaseAdminController::render()`) existían pero estaban huérfanos (0
  referencias). `watch_add`/`watch_output`/`settings_watch` SÍ usaban wrappers
  correctos — solo `watch` y `plex` estaban rotas.
- **Fix** (commit `131e3c54`): `routes/admin.php` → `watch` →
  `AdminWatchController::index`, `plex` → `AdminPlexController::index`.
  Desplegado a `/home/uypanel/public/routes/admin.php` (chown uypanel).
- **Verificado**: sin sesión ambas rutas 302 → login (gate OK, sin fatal);
  login 200. Verificación con sesión pendiente del usuario (render completo:
  header + tabla + scripts del módulo vía wrapper legacy `Views/admin/watch.php`,
  que en modo `$__viewMode` gestiona footer+scripts él mismo).
- Lección: al renombrar controladores, grep de TODAS las referencias
  `[XxxController::class` en routes/*.php; los módulos y los wrappers pueden
  compartir nombre de clase base.

### 2026-11-07 — Load Balancer: diagnóstico, builds ubuntu20/22/24 y fix del instalador
- **Contexto**: el usuario está añadiendo LBs al panel. Estados previos: LB01/
  PRX01 (208.110.84.125) y EU-LB (64.37.105.75) status 4 — los 3 murieron en
  "Failed to connect" (SSH 22 cerrado hacia el panel; verificado con /dev/tcp:
  sigue cerrado). 164.37.105.75 sí conecta (Ubuntu 20.04).
- **Instalación id=7 (EU-LB, 164.37.105.75)**: completó en ~90 s (status 3→1,
  log en `/home/uypanel/bin/install/7.install`; el instalador corre EN EL PANEL
  como `UyPanel Install[<id>]` con salida a `bin/install/<id>.install`; el
  `<id>.json` de credenciales se borra al terminar OK). nginx arriba (200 en
  80/443) pero **PHP 100% muerto**: `/progress` → 502, 0 procesos php-fpm,
  sockets vacíos, sin crontabs, sin redis, sin phone home
  (`uypanel_version=NULL`, `last_check_ago=0`).
- **Causa raíz (verificada por SSH con el PHP del panel + ssh2)**: el payload
  LB (release 2.0.2, binarios NUESTROS) trae PHP/nginx compilados para
  **Debian 13** → en Ubuntu 20.04 (glibc 2.31) el binario ni carga:
  `GLIBC_2.32/2.33/2.34/2.38 not found` + `libjpeg.so.62 not found`
  (Debian 13 = glibc 2.38/libjpeg62; focal = glibc 2.31/libjpeg-turbo8).
  El GAP #2 del panel (binarios upstream con prefix antiguo) ya no existe en el
  payload 2.0.2 — ahora el gap es el INVERSO: binarios Debian en LBs Ubuntu.
- **Filas duplicadas borradas**: ids 4 y 6 eran el MISMO servidor físico
  (164.37.105.75) que el id 7 (instalado 3 veces). DELETE + cache
  `tmp/cache/servers` refrescado. Quedan: 1 main, 2 LB01(fallo SSH), 3
  PRX01(fallo SSH), 5 EU-LB(fallo SSH), 7 EU-LB.
- **Builds ubuntu20/22/24 COMPLETADOS Y VERIFICADOS** (`sudo ./build_all.sh
  ubuntu20|ubuntu22|ubuntu24` en third_party/UyPanel_Binaries, rama b224e4b
  con prefix uypanel + PHP 8.3.36; docker en el host; ccache por target).
  Salida: `out/ubuntu_{20,22,24}.tar.gz` (~80-90 MB c/u) + hashes.md5
  actualizado. Verificados en contenedores reales de cada distro (ldd sin
  "not found" tras instalar el set runtime: libxml2 libcurl3-gnutls[t64 en
  24] libpng16-16 libjpeg-turbo8 libfreetype6 libonig5 libsodium23
  libxslt1.1 libmaxminddb0 libssh2-1 libzip4[t64 en 24] libargon2-1
  libedit2; php -m con el php.ini del payload carga redis/igbinary/ssh2/
  maxminddb/opcache ✓).
- **Despliegue al LB id=7 HECHO y VERIFICADO end-to-end**: scp del tarball
  (md5 ok) → extract sobre /home/uypanel (el tarball NO pisa php/etc/*.conf
  ni php.ini) → chown bin → fstab dedupe → restart → PHP 8.3.36 arriba,
  pools ondemand OK, phone home OK (`uypanel_version=2.0.2`,
  `last_check_ago` avanzando), player_api del LB responde (404 anti-probe
  sin creds), **playback real verificado**: main `302 → /auth/{token}` en el
  LB → `HTTP 200 video/mp2t` sostenido (~4-6 Mbps).
- **Cadena de arranque de streams en un LB (arquitectura 2.0.x, verificada)**:
  el panel arranca streams posteando a la API interna del server
  (`api_url = http://ip:port/api?password=live_streaming_pass` →
  `public/index.php` FC, InternalApiController). El LB solo sirve URLs con
  TOKEN (`/auth/{token}` etc. — lb_configs/nginx.conf no tiene rewrites
  `/live/`; el main redirige 302 al token del LB). El auth de streaming
  fuerza `enable_cache=false` (www/stream/init.php:86) → BD directa → el LB
  NO necesita CacheEngineCronJob (por eso upstream lo excluye del payload).
- **GAP del payload LB (upstream, heredado)**: el payload no trae `public/`
  → la API interna y player_api del LB dan "File not found" → las órdenes
  de arranque del panel se pierden en silencio. FIX: `public/` añadido a
  `LB_DIRS` (commit `51128e28`); en el LB actual se desplegó a mano
  (/tmp/public_lb.tgz, md5 verificado).
- **Stream 2 (RT France) en el LB**: la fuente
  `rt-fra.rttv.com/dvr/rtfrance` desde la red del LB es POCO FIABLE: probe
  23-40s variable, primer segmento a veces >30s, conexiones al edge
  (178.176.128.128) con Send-Q atascado (~2.5 MB sin ACK). Dos fixes
  aplicados: (1) settings `probe_extra_wait` 10→30 (timeout de probe
  15→35s; para fuentes normales no cambia nada) y (2) MonitorCommand:
  paciencia de arranque cap 30→90 chequeos (commit `31824c6f`, desplegado
  en main y LB). Con ello el stream 1 (amagi, fuente rápida) arranca y
  emite ✓; el stream 2 (RT France) tras varios reintentos del monitor
  (con la paciencia nueva) **LEVANTÓ al cierre de la sesión**: pid estable,
  compatible=1, playback 200 video/mp2t ~4.6 Mbps sostenido ✓. La fuente
  sigue siendo lenta/variable desde esa red (probe ~24s) — los fixes dan
  margen suficiente; vigilar si el CDN vuelve a estancarse.
- **Fix BalancerCommand** (commit `3d4ed485`): tras detectar la distro
  remota (`lsb_release -rs`), Debian 12/13 → quita mcrypt/php-ssh2/
  software-properties-common/libgeoip-dev/python/cpufrequtils y añade
  `libcurl3t64-gnutls`; resto (Ubuntu) → añade `libcurl3-gnutls`.
  Desplegado a `/home/uypanel/cli/Commands/BalancerCommand.php`.
- **Fix fstab duplicado** (commit `23b40642`): `stripos(...) !== true`
  siempre verdadero → las líneas tmpfs se añadían en CADA instalación
  (encontrado triplicado en el LB; dedupe aplicado in situ).
- **Pendiente**: rebuild del payload LB (`make lb`) con binarios ubuntu20 +
  release nuevo para que futuras instalaciones de LB en Ubuntu funcionen de
  fábrica (el payload actual lleva binarios Debian 13 como fallback + el
  instalador aún no descarga binaries_<distro>; diseño distro-aware
  propuesto: assets `binaries_<distro>.tar.gz` en el release + el
  instalador/BalancerCommand descargan el de la distro detectada).
- Monitor en vivo usado: `/tmp/lb_monitor.sh` (log tail + estados BD +
  proceso instalador); scripts SSH de diagnóstico/despliegue en /tmp
  (lb_*.php — BORRADOS al cerrar la sesión; contenían credenciales del LB).

### 2026-11-03 — Video del login reemplazado por el del usuario
- El usuario subió su video personal (temático IPTV: pantallas de fútbol con
  neón) a `/home/debian/login-bg.mp4` — no pudo escribir en el proyecto porque
  el archivo `login-bg.mp4` desplegado era propiedad de `uypanel:uypanel`
  (el directorio sí era de debian; sobrescribir un archivo ajeno falla).
- Video del usuario: H.264/yuv420p 864x480 24fps, 3.75s, AAC, 1.4 MB —
  compatible con navegadores. Remux sin pérdida con `-movflags +faststart`
  (moov al inicio; el original lo tenía tras el mdat, problemático en Safari).
- Desplegado en `/home/uypanel/public/assets/admin/videos/login-bg.mp4`
  (ahora propiedad `debian:debian` 644 para que futuros reemplazos no
  necesiten sudo) y en el repo `src/public/assets/admin/videos/`.
- Verificado por HTTP: `GET /x9access9x/assets/videos/login-bg.mp4` → 200,
  1,432,592 bytes, Accept-Ranges OK, md5 idéntico al remux.
- Commit `f1a3bf51` (LFS 1.4 MB) pusheado a origin/main.
- Nota: las peticiones HEAD a ese URL devuelven Content-Length: 0 (quirk de
  nginx alias+try_files); los GET y Range requests funcionan bien — no afecta
  a los navegadores, que usan GET.

### 2026-11-07 — Actualización de seguridad: MariaDB 11.8.9 y paquetes del sistema
- Backup completo pre-actualización: `/home/debian/backup_pre_upgrade_2026-11-07.sql.gz` (3.9 MB).
- Repositorio oficial MariaDB Foundation para Debian 13 (trixie) configurado en
  `/etc/apt/sources.list.d/mariadb.sources` con keyring GPG oficial.
- MariaDB actualizado de 11.8.6 a 11.8.9+maria~deb13 (corrige CVE-2026-85746,
  CVE-2026-92262, CVE-2026-49261, CVE-2026-107814, etc.).
- `galera-4` actualizado a 26.4.27.
- Actualizados paquetes vulnerables pendientes del sistema: `zlib1g` y `zlib1g-dev`
  (1:1.3.dfsg+really1.3.1-1+deb13u1).
- Parámetro `max_connections = 400` restablecido y verificado en `/etc/mysql/mariadb.cnf`.
- Verificación post-actualización: MariaDB 11.8.9 active, UyPanel status 1 OK,
  demonios singleton OK, login web 200 OK, player_api 200 OK (`auth:1`).

### 2026-11-07 — Instalador y BalancerCommand multi-distro: MariaDB 11.8 oficial + binarios nativos automáticos para LBs
- `install`:
  - Repositorio oficial de MariaDB Foundation integrado con `--mariadb-server-version="mariadb-11.8"`.
  - Configuración MySQL `max_connections` ajustada a 400 (antes 200 en servers >= 8GB).
  - Soporte multi-distro mejorado: Debian 12/13 y Ubuntu 24.04 usan librerías t64 (`libcurl4t64`, `libssh2-1t64`) y omiten paquetes obsoletos/inexistentes (`software-properties-common`, `mcrypt`, `python`, `cpufrequtils`).
  - Sincronizado en `/home/debian/install`.
- `src/cli/Commands/BalancerCommand.php`:
  - Detección precisa de distro en nodo remoto vía `lsb_release -is` y `lsb_release -rs`.
  - Paquetes de streaming y runtime adaptados por distro (Debian 12/13, Ubuntu 20.04/22.04/24.04), agregando dependencias de FFmpeg/Nginx (`libnuma1`, `libgomp1`, `libexpat1`, `librtmp1`, `libcurl3t64-gnutls`).
  - Despliegue automático de binarios nativos: busca en `/home/uypanel/bin/distros/<distro>.tar.gz` (debian_13, ubuntu_20, ubuntu_22, ubuntu_24) y los extrae en el LB remoto, fijando permisos `uypanel:uypanel`.
  - Sincronizado en `/home/uypanel/cli/Commands/BalancerCommand.php`.
- Preparado `/home/uypanel/bin/distros/` con los 4 tarballs de binarios nativos compilados (PHP 8.3.36 + Nginx 1.29.6).
- Sintaxis PHP validada con `tools/php_syntax_check.sh` (625 archivos, 0 errores).

### 2026-11-07 — Ajustes: versiones de MariaDB, KeyDB/Redis, Nginx RTMP y FFmpeg añadidas a Info
- `src/public/Controllers/Admin/SettingsController.php` y `src/public/Views/admin/settings.php`:
  se agregaron a la tarjeta "Versions" de la pestaña Info (Settings) las versiones de
  MariaDB (`SELECT VERSION()`), KeyDB/Redis (vía extensión PHP Redis sobre 127.0.0.1:6379),
  FFmpeg activo (según `settings.ffmpeg_cpu`) y Nginx RTMP (`nginx_rtmp -v`).
- Sintaxis PHP validada con `tools/php_syntax_check.sh` (625 archivos, 0 errores).
- Cambios desplegados en `/home/uypanel` con propiedad `uypanel:uypanel`.

## Trabajo pendiente / Roadmap

- [x] **Comentarios en ruso en ~200 archivos PHP** — traducidos al español
      (2026-11-03, commit 037f50f6; datos funcionales MAG/langs conservados)
- [x] **Video del login**: video personal del usuario desplegado en servidor +
      repo, commit `f1a3bf51` pusheado (2026-11-03)
- [x] **GitHub Pages** — activado (main, /docs); sitio verificado en línea
- [x] **Reconstruir binarios con prefix /home/uypanel** — HECHO (2026-11-03,
      PHP 8.3.36 + nginx 1.29.6, symlink de la ruta original eliminado)
- [x] **Binarios propios DENTRO del payload** — HECHO (2026-11-04, commit
      6225c356; instalación fresca funcional de fábrica en Debian 12/13)
- [x] **Release 2.0.2** — publicado con assets del workflow (CI con fetch LFS;
      18 objetos LFS que faltaban subidos)
- [x] **Fix idioma admin (verifyPostTable quoting MariaDB)** — commit eac4a201
- [x] **Fix bouquet NULL (panel en blanco)** — commit bac2def5
- [ ] Personalizar READMEs/branding de los forks de soporte cuando se toque
- [ ] Re-importar EPG (BD fresca: sin URLs de EPG; las 22 del panel antiguo
      están en los backups de /home/debian si se quieren recuperar)
- [ ] Revisar página de Settings del panel (defaults del seed)
- [ ] Borrar `/home/uypanel.pre_reinstall` cuando el usuario confirme el nuevo
      estado; también los payloads viejos de /home/debian (~895 MB) si quiere
- [ ] Nota: si se reconstruyen binarios Debian, las librerías adaptadas
      (`libcurl3t64-gnutls`, `libjpeg.so.8`) dejan de ser necesarias

## Notas técnicas importantes

- El Makefile construye payloads: `make main` (panel → dist/uypanel.tar.gz +
  dist/UyPanel.zip), `make lb` (load balancer → dist/loadbalancer.tar.gz,
  excluye `modules/` y código admin), `make main_update`/`lb_update`.
- Arquitectura obligatoria: Controller → Service → Repository → Database;
  reglas en `.github/instructions/` y `ARCHITECTURE.md` (ya en español).
- Los módulos (`src/modules/`) son solo del panel principal; el LB no los lleva.
- KeyDB 6.3.4 (= Redis 6.2): no soporta directivas de Redis 7+ como
  `lazyfree-lazy-server-delay` (eliminada del redis.conf y del instalador).
- MariaDB 11.8 en el servidor; el instalador escribe `/etc/mysql/my.cnf` propio.
- LFS: los archivos grandes (binarios, mmdb, database.sql, videos) son LFS —
  al hacer grep/sed de barridos masivos, EXCLUIR o verificar primero que no
  sean punteros LFS (lección aprendida: database.sql escapó a dos barridos).
- El workflow `build-release.yml` se dispara al publicar un release y sube
  assets construidos desde el tag — para releases propios funciona bien, pero
  el tag 2.0.1 apunta al commit del original (los assets se subieron a mano).
- Submódulos pineados a builds más nuevos que el 2.0.1 (PHP 8.3 + extensión
  la extensión en Rust): al reconstruir binarios, decidir si se pinean commits
  de la época (~marzo 2026) o se adopta la generación nueva.

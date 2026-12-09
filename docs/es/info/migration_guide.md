<h1 align="center">🧭 Guía de migración de UyPanel</h1>

<p align="center">
  Migración segura desde sistemas IPTV compatibles usando las herramientas de migración integradas de UyPanel.
</p>

---

## 📚 Navegación

* [⚠️ Aviso crítico de migración](#️-aviso-crítico-de-migración)
* [⚙️ Antes de empezar](#️-antes-de-empezar)
* [🪄 Método 1 — Asistente SSH (recomendado)](#-método-1--asistente-ssh-recomendado)
* [🚀 Método 2 — Dump manual](#-método-2--dump-manual)
* [📦 Qué se importa (checklist por tipo de contenido)](#-qué-se-importa-checklist-por-tipo-de-contenido)
* [🔑 Recuperación del acceso tras la migración](#-recuperación-del-acceso-tras-la-migración)
* [🖥️ Preparación de los balanceadores de carga](#️-preparación-de-los-balanceadores-de-carga)
* [🧩 Acciones post-migración (obligatorias)](#-acciones-post-migración-obligatorias)
* [❗ Problemas frecuentes tras la migración](#-problemas-frecuentes-tras-la-migración)
* [✅ Resumen](#-resumen)

---

## ⚠️ Aviso crítico de migración

> **Léelo obligatoriamente antes de empezar la migración.**

La migración de UyPanel traslada **solo los datos**.
**Toda la configuración se excluye deliberadamente del proceso de migración.**

Esto incluye (sin limitarse a):

* Claves de API (p. ej. **TMDb**)
* Credenciales de servicios externos
* Ajustes dependientes del entorno
* Configuración del panel y del sistema
* Estado de ejecución y estado de los streams

Todos estos valores **hay que configurarlos a mano tras la migración**.

Es una **decisión arquitectónica deliberada**, no una limitación ni un error.
Saltarse la reconfiguración **provocará que la obtención de metadatos, la actualización de nombres de streams y otras funciones relacionadas no funcionen**.

---

## ⚙️ Antes de empezar

> 💡 **Recomendación:**
> Ejecuta la migración sobre una **instalación limpia de UyPanel**.

> ⚠️ **Importante:**
> Los ajustes del sistema y del panel **NO se trasladan**.
> Solo se trasladan los datos de la BD soportados por el mecanismo de migración.

Si ejecutas la migración sobre una **instalación existente**, ten en cuenta:

* UyPanel **eliminará todas las tablas** de la base de datos principal que coincidan con los datos de la base de migración.
* **Las copias de seguridad son obligatorias.** No hay rollback automático.

---

## 🪄 Método 1 — Asistente SSH (recomendado)

Disponible en la **página de setup** (el enlace `http://TU-IP/CODIGO` que muestra el instalador al terminar). No requiere bajar ni subir ningún dump: UyPanel llega solo al server viejo.

### Cómo funciona

1. En la página de setup, rellena la tarjeta **"Import from an Old Server (SSH)"**:
   * **IP/hostname** del server viejo
   * **Puerto SSH** (22 por defecto)
   * **Password root** del server viejo
   * **Password MySQL root** (opcional — solo si el MySQL remoto no acepta root por unix socket y el config del panel no es legible)
   * **Dump Source**: con el checkbox activado (recomendado) se usa el **backup más reciente** del server viejo (p. ej. `/home/xui/backups/*.sql.gz` en XUI.ONE); si no hay ninguno, se genera un dump en vivo con `mysqldump`.
2. **Connect & Detect** → UyPanel se conecta por SSH y:
   * Detecta el panel (XUI.ONE, UyPanel, XC-VM) leyendo su `config.ini`
   * Autentica al MySQL remoto en cascada: unix socket (root) → credenciales del config → password MySQL opcional
   * Limpia `uypanel_migrate` y **streama el dump** hacia ella (comprimido en gzip en la red si es backup)
3. Al terminar verás el **checklist por tipo de contenido** (ver abajo) → elige qué importar → **Migrate**.

### Seguridad y garantías

* El server viejo **solo se lee**, nunca se modifica.
* Las credenciales SSH se borran del disco **inmediatamente después de la autenticación**; el password MySQL viaja por entorno (nunca en la lista de procesos).
* El progreso se muestra en vivo (fase, MB transferidos, barra); si falla, verás el error exacto y podrás reintentar.

### Requisitos

* Acceso SSH root por password al server viejo (puerto alcanzable desde el server UyPanel).
* MariaDB/MySQL instalado en el server viejo (lo está si el panel funciona).

> 💡 **Consejo:** si el server viejo ya tiene un backup reciente en su carpeta de backups, el asistente lo usará y ni siquiera tocará su MySQL.

---

## 🚀 Método 2 — Dump manual

Alternativa clásica: útil si no tienes acceso SSH root al server viejo.

### 1. Subir el backup

Sube la copia de seguridad de la base de datos existente al servidor UyPanel vía **SFTP**.

Ruta de ejemplo:

```text
/tmp/backup.sql
```

---

### 2. Restaurar el backup en la base de migración

Limpia la base de migración y restaura el backup:

```bash
sudo /home/uypanel/bin/php/bin/php /home/uypanel/console.php tools migration "/tmp/backup.sql"
```

Antes de continuar, asegúrate de que la restauración terminó **sin errores**.

---

### 3. Lanzar la migración

Tras una restauración exitosa, lanza la migración de una de estas formas.

#### 🧩 Opción 1 — Línea de comandos (recomendada)

```bash
/home/uypanel/bin/php/bin/php /home/uypanel/console.php migrate
```

#### 🌐 Opción 2 — Instalador web

* Vuelve al **instalador web** (el enlace se muestra al configurar el panel)
* Elige la opción **Migration**
* Sigue las instrucciones en pantalla

Verás el progreso de la migración en tiempo real.
Al terminar, el sistema quedará disponible.

---

## 📦 Qué se importa (checklist por tipo de contenido)

Cuando la base `uypanel_migrate` contiene un dump de la familia XUI (XUI.ONE, ZapX, etc.), el checklist agrupa por **tipo de contenido** con contadores reales de tu server viejo:

| Grupo | Contenido |
|---|---|
| **Lines (Clients)** | Líneas de clientes (usuarios/password, expiración, conexiones) |
| **Users & Resellers** | Revendedores, administradores, grupos y packages |
| **Bouquets** | Bouquets con sus canales/películas/series/radios |
| **Stream Categories** | Categorías de streams |
| **Live Channels** | Canales en directo (incluye canales creados) |
| **Radio Stations** | Emisoras de radio |
| **Movies (VOD)** | Películas con sus propiedades |
| **TV Series (+ Episodes)** | Series, temporadas y episodios |
| **MAG / Enigma2 Devices** | Dispositivos vinculados a líneas |
| **Streaming Providers** | Proveedores de streaming (upstreams) |
| **Servers - Load Balancers** | Balanceadores (el main local **se preserva**) |
| Resto | EPG (URLs), IPs/UAs/ISPs bloqueadas, tickets, perfiles de transcode, watch folders |

Detalles del comportamiento:

* **Selección granular**: puedes importar solo películas, o solo líneas, o cualquier combinación — cada grupo es independiente.
* **Servidores**: al importar desde una instalación nueva, el **main server local se conserva** (IP, puertos); los balanceadores del server viejo se importan con IDs nuevos y todas las referencias (`streams_servers`, `force_server_id`, servidores de archivo) se remapean automáticamente.
* **Sin huérfanos**: las asignaciones stream→servidor y opciones solo se importan de los streams seleccionados.
* La ruta clásica (checklist por tabla física) sigue disponible para dumps del XC v2 original.

---

## 🔑 Recuperación del acceso tras la migración

Si no puedes entrar por faltar credenciales o código de acceso, usa las herramientas de rescate.

### Crear un código de acceso de respaldo

```bash
/home/uypanel/tools access
```

### Crear un administrador

```bash
/home/uypanel/tools user
```

> ⚠️ Tras recuperar el acceso, **cambia de inmediato** el código de acceso y las credenciales del administrador.

---

## 🖥️ Preparación de los balanceadores de carga

Los balanceadores de carga **no se trasladan**.

* Si hace falta, reinstala el sistema operativo
* Reconfigura la red y el enrutado
* Conéctalos de nuevo al servidor principal

---

## 🧩 Acciones post-migración (obligatorias)

Tras la migración, el sistema **no está listo para producción** hasta completar estos pasos.

Saltárselos provocará un **comportamiento esperado pero no funcional**.

---

### 1. Inicialización del estado de ejecución

* Arranca todos los streams a mano
* Asegúrate de que los streams están disponibles y funcionan con estabilidad

> El estado de ejecución de los streams **nunca se guarda** en la migración.

---

### 2. Reconfiguración del sistema

Revisa y restaura todos los ajustes dependientes del entorno:

* Rutas de archivos
* Límites y cuotas
* Configuración de red y reverse proxy
* Parámetros de rendimiento

> **No se asume** que los valores por defecto coincidan con tu configuración anterior.
> Los valores por defecto se aplican deliberadamente.

---

### 3. Restauración de claves de API y providers

#### Las claves de API nunca se trasladan

Lo siguiente **hay que configurarlo a mano**:

* **TMDb API key**

Es un **comportamiento esperado**.

> Si tras la migración no se cargan los metadatos,
> comprueba que la clave de API se añadió de nuevo y el provider está activado.
> **No es un error de la migración.**

---

## ❗ Problemas frecuentes tras la migración

### Los metadatos no se cargan (TMDb)

**Causa:**
La clave de API de TMDb y la configuración del provider no se restauraron.

**Solución:**
Vuelve a añadir la clave de API de TMDb y activa el provider en los ajustes del servidor principal.

---

## ✅ Resumen

* La migración traslada **solo los datos principales de la aplicación**
* La configuración **se excluye deliberadamente**
* Las claves de API y los ajustes de entorno **deben restaurarse a mano**
* La falta de funcionalidad tras la migración **es esperada hasta completar la reconfiguración**

---

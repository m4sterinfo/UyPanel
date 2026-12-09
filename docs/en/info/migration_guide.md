<h1 align="center">🧭 UyPanel Migration Guide</h1>

<p align="center">
  Safely migrate from compatible IPTV systems using the built-in UyPanel migration tools.
</p>

---

## 📚 Navigation

* [⚠️ Critical Migration Notice](#️-critical-migration-notice)
* [⚙️ Before You Start](#️-before-you-start)
* [🪄 Method 1 — SSH Wizard (Recommended)](#-method-1--ssh-wizard-recommended)
* [🚀 Method 2 — Manual Dump](#-method-2--manual-dump)
* [📦 What Gets Imported (Content-Type Checklist)](#-what-gets-imported-content-type-checklist)
* [🔑 Restoring Access After Migration](#-restoring-access-after-migration)
* [🖥️ Load Balancer Preparation](#️-load-balancer-preparation)
* [🧩 Post-Migration (Required)](#-post-migration-required)
* [❗ Common Post-Migration Issues](#-common-post-migration-issues)
* [✅ Summary](#-summary)

---

## ⚠️ Critical Migration Notice

> **Read this before starting the migration.**

UyPanel migration transfers **data only**.
**All configuration is intentionally excluded from migration.**

This includes (but is not limited to):

* API keys (e.g. **TMDb**)
* External service credentials
* Environment-specific settings
* Panel and system configuration
* Runtime and stream state

These values **must be reconfigured manually after migration**.

This is a **design decision**, not a limitation or a bug.
Skipping reconfiguration will **break metadata fetching, stream title updates, and related features**.

---

## ⚙️ Before You Start

> 💡 **Recommendation:**
> Perform migration on a **fresh UyPanel installation**.

> ⚠️ **Important:**
> System and panel settings are **NOT migrated**.
> Only database data supported by the migration process is transferred.

If you choose to migrate into an **existing installation**, be aware:

* UyPanel will **delete all tables** in the main database that match data from the migration database.
* **Backups are mandatory.** No automatic rollback is provided.

---

## 🪄 Method 1 — SSH Wizard (Recommended)

Available on the **setup page** (the `http://YOUR-IP/CODE` link shown by the installer when it finishes). No dump needs to be downloaded or uploaded — UyPanel reaches the old server by itself.

### How it works

1. On the setup page, fill in the **"Import from an Old Server (SSH)"** card:
   * **IP/hostname** of the old server
   * **SSH port** (22 by default)
   * **Root password** of the old server
   * **MySQL root password** (optional — only needed if the remote MySQL does not accept root via unix socket and the panel config is not readable)
   * **Dump Source**: with the checkbox enabled (recommended) the **most recent backup** from the old server is used (e.g. `/home/xui/backups/*.sql.gz` on XUI.ONE); if none exists, a live `mysqldump` is generated.
2. **Connect & Detect** → UyPanel connects over SSH and:
   * Detects the panel (XUI.ONE, UyPanel, XC-VM) by reading its `config.ini`
   * Authenticates to the remote MySQL in cascade: unix socket (root) → panel config credentials → optional MySQL password
   * Clears `uypanel_migrate` and **streams the dump** into it (gzipped on the wire when using a backup)
3. When it finishes you will see the **content-type checklist** (see below) → pick what to import → **Migrate**.

### Security and guarantees

* The old server is **only read**, never modified.
* SSH credentials are deleted from disk **immediately after authentication**; the MySQL password travels via environment (never in the process list).
* Progress is shown live (phase, MB transferred, progress bar); on failure you get the exact error and can retry.

### Requirements

* Password-based SSH root access to the old server (port reachable from the UyPanel server).
* MariaDB/MySQL installed on the old server (it is, if the panel runs).

> 💡 **Tip:** if the old server already has a recent backup in its backups folder, the wizard will use it and won't even touch its MySQL.

---

## 🚀 Method 2 — Manual Dump

The classic alternative: useful when you don't have SSH root access to the old server.

### 1. Upload Backup

Upload your existing database backup to the UyPanel server using **SFTP**.

Example location:

```text
/tmp/backup.sql
```

---

### 2. Restore Backup into Migration Database

Clear the migration database and restore the backup:

```bash
sudo /home/uypanel/bin/php/bin/php /home/uypanel/console.php tools migration "/tmp/backup.sql"
```

Ensure the restore completes **without errors** before proceeding.

---

### 3. Start Migration

Once the backup is restored, start the migration using one of the following methods.

#### 🧩 Option 1 — Command Line (Recommended)

```bash
/home/uypanel/bin/php/bin/php /home/uypanel/console.php migrate
```

#### 🌐 Option 2 — Web Installer

* Return to the **web installer** (link shown during panel setup)
* Select **Migration**
* Follow the on-screen instructions

You will see real-time progress updates.
Once completed, the system will be accessible.

---

## 📦 What Gets Imported (Content-Type Checklist)

When the `uypanel_migrate` database contains a dump from the XUI family (XUI.ONE, ZapX, etc.), the checklist is grouped by **content type** with real counters from your old server:

| Group | Content |
|---|---|
| **Lines (Clients)** | Client lines (username/password, expiry, connections) |
| **Users & Resellers** | Resellers, admins, groups and packages |
| **Bouquets** | Bouquets with their channels/movies/series/radios |
| **Stream Categories** | Stream categories |
| **Live Channels** | Live channels (including created channels) |
| **Radio Stations** | Radio stations |
| **Movies (VOD)** | Movies with their properties |
| **TV Series (+ Episodes)** | Series, seasons and episodes |
| **MAG / Enigma2 Devices** | Devices linked to lines |
| **Streaming Providers** | Streaming providers (upstreams) |
| **Servers - Load Balancers** | Load balancers (the local main **is preserved**) |
| Rest | EPG (URLs), blocked IPs/UAs/ISPs, tickets, transcoding profiles, watch folders |

Behavior details:

* **Granular selection**: import only movies, only lines, or any combination — each group is independent.
* **Servers**: when importing into a fresh installation, the **local main server is preserved** (IP, ports); load balancers from the old server are imported with new IDs and every reference (`streams_servers`, `force_server_id`, archive servers) is remapped automatically.
* **No orphans**: stream→server assignments and options are only imported for the selected streams.
* The classic route (physical-table checklist) remains available for original XC v2 dumps.

---

## 🔑 Restoring Access After Migration

If login fails due to missing credentials or access code, use the rescue tools.

### Create a Rescue Access Code

```bash
/home/uypanel/tools access
```

### Create an Administrator Account

```bash
/home/uypanel/tools user
```

> ⚠️ After regaining access, **immediately change** the access code and administrator credentials.

---

## 🖥️ Load Balancer Preparation

Load balancers are **not migrated**.

* Reinstall the operating system if required
* Reconfigure networking and routing
* Reconnect them to the main server

---

## 🧩 Post-Migration (Required)

After migration, the system is **not production-ready** until these steps are completed.

Skipping them will result in **expected but broken behavior**.

---

### 1. Reinitialize Runtime State

* Start all streams manually
* Verify streams are accessible and stable

> Stream runtime state is **never preserved** during migration.

---

### 2. Reconfigure System Settings

Review and restore all environment-specific configuration:

* File paths
* Limits and quotas
* Networking and reverse proxy settings
* Performance tuning

> Do **not** assume default values match your previous setup.
> Defaults are applied intentionally.

---

### 3. Restore API Keys and Providers

#### API Keys Are Never Migrated

The following **must be reconfigured manually**:

* **TMDb API key**

This is **expected behavior**.

> If metadata fetching does not work after migration,
> verify that the API key has been re-added and the provider is enabled.
> This does **not** indicate a migration bug.

---

## ❗ Common Post-Migration Issues

### Metadata Is Not Fetching (TMDb)

**Cause:**
TMDb API key and provider configuration were not restored.

**Resolution:**
Re-add the TMDb API key and enable the provider in main server settings.

---

## ✅ Summary

* Migration transfers **core application data only**
* Configuration is **excluded by design**
* API keys and environment-specific settings **must be restored manually**
* Missing functionality after migration is **expected until reconfiguration is complete**

---
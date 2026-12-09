<?php
// Remote import logic — SSH dump from the old panel server into uypanel_migrate
// Loaded from RemoteImportCommand (requires admin.php already loaded, $db available)
//
// Options: TMP_PATH . '.remote_import.json' (chmod 600): {host, port, password, mysql_password}
// Status:  TMP_PATH . '.remote_import.status' (JSON): {result, phase, panel, database, bytes, total, progress, error, pid, log[]}
//
// Phases: detect → dump → done | error
// The options file is deleted right after SSH authentication so credentials never persist.

set_time_limit(0);
ini_set('memory_limit', -1);

// This file is included from RemoteImportCommand::execute() (method scope),
// so the state shared with the helpers below must live in the true global
// scope — hence the explicit global declarations here.
global $rStatus, $rStatusFile, $rOptionsFile;

$rOptionsFile = TMP_PATH . '.remote_import.json';
$rStatusFile = TMP_PATH . '.remote_import.status';

$rStatus = array(
    'result' => true,
    'phase' => 'detect',
    'panel' => '',
    'database' => '',
    'bytes' => 0,
    'total' => 0,
    'progress' => 0,
    'error' => '',
    'pid' => getmypid(),
    'log' => array()
);

function riWriteStatus() {
    global $rStatus, $rStatusFile;
    file_put_contents($rStatusFile, json_encode($rStatus));
}

function riLog($rMessage) {
    global $rStatus;
    $rStatus['log'][] = $rMessage;
    if (count($rStatus['log']) > 200) {
        $rStatus['log'] = array_slice($rStatus['log'], -200);
    }
    echo $rMessage . "\n";
    riWriteStatus();
}

function riFail($rError) {
    global $rStatus, $rOptionsFile;
    $rStatus['phase'] = 'error';
    $rStatus['error'] = $rError;
    riLog('ERROR: ' . $rError);
    @unlink($rOptionsFile);
    exit();
}

// Run a command on the remote server, return array(stdout, stderr)
function riSshRun($rSession, $rCommand) {
    $rStream = ssh2_exec($rSession, $rCommand);
    if (!$rStream) {
        return array(false, false);
    }
    $rErr = ssh2_fetch_stream($rStream, SSH2_STREAM_STDERR);
    stream_set_blocking($rStream, true);
    stream_set_blocking($rErr, true);
    $rOut = stream_get_contents($rStream);
    $rErrOut = stream_get_contents($rErr);
    fclose($rStream);
    fclose($rErr);
    return array(trim($rOut), trim($rErrOut));
}

// ─── Load options ────────────────────────────────────────────────

if (!file_exists($rOptionsFile)) {
    riFail('No remote import options found.');
}
$rOptions = json_decode(file_get_contents($rOptionsFile), true);
if (!is_array($rOptions) || empty($rOptions['host']) || !isset($rOptions['password'])) {
    @unlink($rOptionsFile);
    riFail('Invalid remote import options.');
}
$rHost = trim(strval($rOptions['host']));
$rPort = intval($rOptions['port'] ?? 22);
if ($rPort <= 0 || $rPort > 65535) {
    $rPort = 22;
}
$rSSHCreds = array('username' => 'root', 'password' => strval($rOptions['password']));
$rMySQLRootPassword = strval($rOptions['mysql_password'] ?? '');

riLog('Connecting to ' . $rHost . ':' . $rPort . ' via SSH...');

// ─── SSH connect ─────────────────────────────────────────────────

$rSession = @ssh2_connect($rHost, $rPort);
if (!$rSession) {
    riFail('Could not establish an SSH connection to ' . $rHost . ':' . $rPort . '. Check the host and that port ' . $rPort . ' is reachable.');
}
if (!@ssh2_auth_password($rSession, $rSSHCreds['username'], $rSSHCreds['password'])) {
    @unlink($rOptionsFile);
    riFail('SSH authentication failed for root@' . $rHost . '. Check the root password.');
}

// Credentials are no longer needed — delete them immediately
@unlink($rOptionsFile);
riLog('SSH connection established.');

// ─── Detect panel type + database ────────────────────────────────

$rPanels = array(
    'XUI.ONE' => '/home/xui/config/config.ini',
    'UyPanel' => '/home/uypanel/config/config.ini',
    'XC-VM' => '/home/xtreamcodes/iptv_xtream_codes/config.ini'
);
$rPanel = '';
$rDatabase = '';
$rConfigUser = '';
$rConfigPassword = '';
foreach ($rPanels as $rName => $rPath) {
    list($rOut, ) = riSshRun($rSession, 'cat ' . escapeshellarg($rPath) . ' 2>/dev/null');
    if ($rOut !== false && $rOut !== '' && preg_match('/^\s*database\s*=\s*"([^"]+)"/m', $rOut, $rMatch)) {
        $rPanel = $rName;
        $rDatabase = $rMatch[1];
        if (preg_match('/^\s*username\s*=\s*"([^"]*)"/m', $rOut, $rMatch)) {
            $rConfigUser = $rMatch[1];
        }
        if (preg_match('/^\s*password\s*=\s*"([^"]*)"/m', $rOut, $rMatch)) {
            $rConfigPassword = $rMatch[1];
        }
        break;
    }
}

// Locate the mysql/mysqldump clients on the remote server
list($rOut, ) = riSshRun($rSession, 'command -v mysqldump || command -v mariadb-dump');
$rRemoteDumpBin = ($rOut !== false && $rOut !== '') ? trim(explode("\n", $rOut)[0]) : '';
list($rOut, ) = riSshRun($rSession, 'command -v mysql || command -v mariadb');
$rRemoteMySQLBin = ($rOut !== false && $rOut !== '') ? trim(explode("\n", $rOut)[0]) : '';
if ($rRemoteDumpBin == '' || $rRemoteMySQLBin == '') {
    riFail('mysqldump/mysql not found on the remote server. Is MariaDB installed there?');
}

// ─── MySQL authentication on the remote server ───────────────────
// Try in order: unix_socket root → panel config credentials → provided MySQL root password
// $rMySQLAuth: null = not found yet, '' = unix socket (no extra args), ' -u ... -p...' = credentials

$rMySQLAuth = null;
$rAuthMethods = array(
    array('label' => 'unix socket (root)', 'user' => '', 'password' => ''),
    array('label' => 'panel config credentials', 'user' => $rConfigUser, 'password' => $rConfigPassword),
    array('label' => 'provided MySQL password', 'user' => 'root', 'password' => $rMySQLRootPassword)
);
foreach ($rAuthMethods as $rMethod) {
    if ($rMethod['label'] != 'unix socket (root)' && ($rMethod['user'] == '' || $rMethod['password'] == '')) {
        continue;
    }
    $rAuthSuffix = '';
    if ($rMethod['user'] != '') {
        $rAuthSuffix = ' -u ' . escapeshellarg($rMethod['user']) . ' -p' . escapeshellarg($rMethod['password']);
    }
    list($rOut, ) = riSshRun($rSession, $rRemoteMySQLBin . $rAuthSuffix . ' -N -e "SELECT 1;" >/dev/null 2>&1 && echo OK || echo FAIL');
    if ($rOut == 'OK') {
        $rMySQLAuth = $rAuthSuffix;
        riLog('MySQL authentication OK (' . $rMethod['label'] . ').');
        break;
    }
}
if ($rMySQLAuth === null) {
    if ($rMySQLRootPassword == '') {
        riFail('Could not authenticate to MySQL on the remote server. Enable SSH root access with a valid password, or fill in the optional MySQL root password.');
    }
    riFail('Could not authenticate to MySQL on the remote server with any available method.');
}

// ─── Resolve database (fallback: scan remote databases) ──────────

if ($rDatabase == '') {
    list($rOut, ) = riSshRun($rSession, $rRemoteMySQLBin . $rMySQLAuth . ' -N -e "SHOW DATABASES;"');
    foreach (array('xui', 'uypanel', 'xc_vm', 'xtream_iptvpanel', 'panel') as $rCandidate) {
        if ($rOut !== false && in_array($rCandidate, explode("\n", $rOut))) {
            $rDatabase = $rCandidate;
            break;
        }
    }
}
if ($rDatabase == '' || !preg_match('/^[A-Za-z0-9_]+$/', $rDatabase)) {
    riFail('Could not detect the panel database on the remote server.');
}

// ─── Dump source: existing backup or live mysqldump ──────────────
// XUI-ONE stores panel dumps in /home/xui/backups (same format as a live
// mysqldump of the panel database). When one exists we stream that file
// instead — no extra load on the old server's MySQL and the transfer stays
// gzipped on the wire.

$rBackupFile = '';
if (!empty($rOptions['prefer_backup'])) {
    $rBackupDirs = array(
        '/home/xui/backups',
        '/home/uypanel/backups',
        '/home/xtreamcodes/iptv_xtream_codes/backups'
    );
    foreach ($rBackupDirs as $rDir) {
        list($rOut, ) = riSshRun($rSession, 'ls -1t ' . escapeshellarg($rDir) . '/*.sql.gz ' . escapeshellarg($rDir) . '/*.sql 2>/dev/null | head -1');
        if ($rOut !== false && $rOut !== '') {
            $rCandidate = trim(explode("\n", $rOut)[0]);
            if (preg_match('#^' . preg_quote($rDir, '#') . '/[A-Za-z0-9._-]+\.(sql|sql\.gz)$#', $rCandidate)) {
                $rBackupFile = $rCandidate;
                break;
            }
        }
    }
}

$rIsGzip = false;
if ($rBackupFile != '') {
    list($rOut, ) = riSshRun($rSession, 'stat -c %s ' . escapeshellarg($rBackupFile) . ' 2>/dev/null');
    $rBackupSize = intval($rOut);
    $rIsGzip = (substr($rBackupFile, -3) == '.gz');
    $rStatus['total'] = $rBackupSize;
    riLog('Using existing backup: ' . $rBackupFile . ($rBackupSize > 0 ? ' (~' . round($rBackupSize / 1048576, 1) . ' MB)' : ''));
} else {
    if (!empty($rOptions['prefer_backup'])) {
        riLog('No usable backup found in the old server, falling back to a live mysqldump...');
    }
    // Estimate dump size for progress reporting
    list($rOut, ) = riSshRun($rSession, $rRemoteMySQLBin . $rMySQLAuth . ' -N -e "SELECT ROUND(SUM(data_length+index_length)/1024/1024) FROM information_schema.tables WHERE table_schema=' . escapeshellarg($rDatabase) . ';"');
    $rTotalMB = intval($rOut);
    $rStatus['total'] = $rTotalMB * 1048576;
}
$rStatus['panel'] = $rPanel != '' ? $rPanel : 'Unknown';
$rStatus['database'] = $rDatabase;
riLog('Detected panel: ' . $rStatus['panel'] . ' — database: ' . $rDatabase . (($rStatus['total'] > 0 && $rBackupFile == '') ? ' (~' . round($rStatus['total'] / 1048576, 1) . ' MB)' : ''));

// ─── Clean local uypanel_migrate ─────────────────────────────────

$rStatus['phase'] = 'dump';
riWriteStatus();
riLog('Preparing the local uypanel_migrate database...');
$db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = 'uypanel_migrate';");
$rDropped = 0;
foreach ($db->get_rows() as $rRow) {
    $rTable = str_replace('`', '', $rRow['table_name']);
    if ($db->query('DROP TABLE `uypanel_migrate`.`' . $rTable . '`;')) {
        $rDropped++;
    }
}
if ($rDropped > 0) {
    riLog('Dropped ' . $rDropped . ' existing table(s) from uypanel_migrate.');
}

// ─── Stream remote dump into local uypanel_migrate ───────────────

if ($rBackupFile != '') {
    riLog('Streaming the backup file from the remote server (this may take a while)...');
    $rDumpCmd = 'cat ' . escapeshellarg($rBackupFile);
} else {
    riLog('Streaming mysqldump from the remote server (this may take a while)...');
    $rDumpCmd = $rRemoteDumpBin . $rMySQLAuth . ' --single-transaction --quick --skip-lock-tables --no-tablespaces --skip-triggers ' . escapeshellarg($rDatabase) . ' 2>/tmp/.uypanel_remote_dump.err';
}
$rDumpStream = ssh2_exec($rSession, $rDumpCmd);
if (!$rDumpStream) {
    riFail('Could not start the dump on the remote server.');
}
// Blocking reads: non-blocking ssh2 streams report feof() prematurely and
// would truncate the dump. stream_set_timeout acts as the stall guard — a
// blocking fread returns empty (feof still false) if no data arrives in time.
stream_set_blocking($rDumpStream, true);
stream_set_timeout($rDumpStream, 300);
$rDumpErr = ssh2_fetch_stream($rDumpStream, SSH2_STREAM_STDERR);
stream_set_blocking($rDumpErr, false);

// Restore locally via the mariadb client — the username goes in argv (not
// sensitive) while the password is passed through the environment (MYSQL_PWD)
// so it never shows up in the process list.
// Note: the mysql/mariadb client does NOT read MYSQL_USER from the environment.
// Gzip backups are decompressed on the fly by a local gunzip stage.
$rRestoreEnv = array_merge($_ENV, array(
    'MYSQL_HOST' => $_INFO['hostname'],
    'MYSQL_TCP_PORT' => strval($_INFO['port']),
    'MYSQL_PWD' => $_INFO['password']
));
if ($rIsGzip) {
    $rRestoreSpec = array('sh', '-c', 'gunzip -c | mariadb --force -u ' . escapeshellarg($_INFO['username']) . ' uypanel_migrate');
} else {
    $rRestoreSpec = array('mariadb', '--force', '-u', $_INFO['username'], 'uypanel_migrate');
}
$rRestoreProc = proc_open($rRestoreSpec, array(
    0 => array('pipe', 'r'),
    1 => array('file', '/dev/null', 'w'),
    2 => array('file', TMP_PATH . '.remote_import.restore_err', 'w')
), $rRestorePipes, null, $rRestoreEnv);
if (!is_resource($rRestoreProc)) {
    riFail('Could not start the local mariadb restore client.');
}

$rBytes = 0;
$rErrTail = '';
$rLastStatus = 0;
$rStalled = false;
while (true) {
    $rChunk = @fread($rDumpStream, 262144);
    if ($rChunk === false) {
        break;
    }
    if (strlen($rChunk) > 0) {
        fwrite($rRestorePipes[0], $rChunk);
        $rBytes += strlen($rChunk);
        if (time() - $rLastStatus >= 1) {
            $rStatus['bytes'] = $rBytes;
            $rStatus['progress'] = ($rStatus['total'] > 0) ? min(99, round($rBytes / $rStatus['total'] * 100, 1)) : 0;
            riWriteStatus();
            $rLastStatus = time();
        }
    } else {
        // Empty read in blocking mode: read timeout (stall) or channel EOF
        if (feof($rDumpStream)) {
            break;
        }
        $rStalled = true;
        break;
    }
    $rErrChunk = fread($rDumpErr, 8192);
    if ($rErrChunk !== false && strlen($rErrChunk) > 0) {
        $rErrTail = substr($rErrTail . $rErrChunk, -2048);
    }
}
// Drain any remaining stderr after the channel closes
stream_set_blocking($rDumpErr, true);
$rErrTail = substr($rErrTail . stream_get_contents($rDumpErr), -2048);
fclose($rRestorePipes[0]);
$rRestoreExit = proc_close($rRestoreProc);
fclose($rDumpStream);
fclose($rDumpErr);

$rStatus['bytes'] = $rBytes;
if ($rStatus['total'] > 0) {
    $rStatus['progress'] = min(99, round($rBytes / $rStatus['total'] * 100, 1));
}
riWriteStatus();

if ($rStalled) {
    riFail('The dump stalled (no data received for 300 seconds). Check the connection between both servers.');
}
if ($rRestoreExit != 0 || $rErrTail != '') {
    $rReason = $rErrTail != '' ? $rErrTail : 'restore client exited with code ' . $rRestoreExit;
    riFail('Dump/restore failed: ' . $rReason);
}

// ─── Verify the restore ──────────────────────────────────────────

$db->query("SELECT COUNT(*) AS `count` FROM information_schema.tables WHERE table_schema = 'uypanel_migrate';");
$rTables = intval($db->get_row()['count']);
if ($rTables == 0) {
    // The live mysqldump redirects its stderr to a remote file — fetch it
    // for diagnostics when the restore came out empty.
    $rReason = '';
    if ($rBackupFile == '') {
        list($rOut, ) = riSshRun($rSession, 'cat /tmp/.uypanel_remote_dump.err 2>/dev/null | tail -5');
        if ($rOut !== false && $rOut !== '') {
            $rReason = ' — mysqldump: ' . $rOut;
        }
    }
    riFail('The restore completed but produced no tables in uypanel_migrate.' . $rReason);
}

$rStatus['progress'] = 100;
$rStatus['phase'] = 'done';
riLog('Restore complete: ' . $rTables . ' table(s) imported into uypanel_migrate (' . number_format(round($rBytes / 1048576, 1), 1) . ' MB).');
riLog('You can now select what you want to import.');
riWriteStatus();

if (is_resource($rSession)) {
    ssh2_disconnect($rSession);
}

<?php

include 'functions.php';
if (isset(RequestManager::getAll()['remote_update'])) {
    header('Content-Type: application/json');
    if (file_exists(TMP_PATH . '.remote_import.status')) {
        echo file_get_contents(TMP_PATH . '.remote_import.status');
    } else {
        echo json_encode(array('result' => false));
    }
    exit();
}
if (!isset(RequestManager::getAll()['update'])):
    $rFirstRun = true;
    $db->query('SELECT COUNT(`id`) AS `count` FROM `users` LEFT JOIN `users_groups` ON `users_groups`.`group_id` = `users`.`member_group_id` WHERE `users_groups`.`is_admin` = 1;');

    if ($db->get_row()['count'] > 0) {
        $rFirstRun = false;
        include 'session.php';

        if (!checkPermissions()) {
            goHome();
        }
    }

    $rMigrating = false;

    if (file_exists(TMP_PATH . '.migration.status') && file_exists(TMP_PATH . '.migration.pid')) {
        $rPID = file_get_contents(TMP_PATH . '.migration.pid');

        if (file_exists('/proc/' . $rPID)) {
            $rMigrating = true;
        }
    }

    // Remote import (SSH wizard) state
    $rRemoteImporting = false;
    $rRemoteStatus = false;
    if (file_exists(TMP_PATH . '.remote_import.status')) {
        $rRemoteStatus = json_decode(file_get_contents(TMP_PATH . '.remote_import.status'), true);
        if (is_array($rRemoteStatus) && isset($rRemoteStatus['pid']) && in_array($rRemoteStatus['phase'] ?? '', array('detect', 'dump'))) {
            if (file_exists('/proc/' . intval($rRemoteStatus['pid']))) {
                $rRemoteImporting = true;
            }
        }
    }

    if (isset(RequestManager::getAll()['remote_import'])) {
        if ($rRemoteImporting) {
            header('Location: ./setup?remote=1');
            exit();
        }
        $rRemoteHost = trim(strval(RequestManager::getAll()['host'] ?? ''));
        $rRemotePort = intval(RequestManager::getAll()['port'] ?? 22);
        $rRemotePassword = strval(RequestManager::getAll()['password'] ?? '');
        $rMySQLPassword = strval(RequestManager::getAll()['mysql_password'] ?? '');
        $rPreferBackup = !empty(RequestManager::getAll()['prefer_backup']);
        if ($rRemoteHost == '' || $rRemotePassword == '') {
            RequestManager::update('remote_error', 1);
            $_STATUS = STATUS_FAILURE;
        } else {
            file_put_contents(TMP_PATH . '.remote_import.json', json_encode(array('host' => $rRemoteHost, 'port' => ($rRemotePort > 0 ? $rRemotePort : 22), 'password' => $rRemotePassword, 'mysql_password' => $rMySQLPassword, 'prefer_backup' => $rPreferBackup)));
            chmod(TMP_PATH . '.remote_import.json', 0600);
            @unlink(TMP_PATH . '.remote_import.status');
            @unlink(TMP_PATH . '.remote_import.restore_err');
            shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php remote_import > ' . TMP_PATH . '.remote_import.log 2>&1 &');
            header('Location: ./setup?remote=1');
            exit();
        }
    }

    $rShowRemoteProgress = false;
    if (is_array($rRemoteStatus) && isset($rRemoteStatus['phase'])) {
        if (in_array($rRemoteStatus['phase'], array('detect', 'dump')) && $rRemoteImporting) {
            $rShowRemoteProgress = true;
        } else if ($rRemoteStatus['phase'] == 'error' && isset(RequestManager::getAll()['remote'])) {
            $rShowRemoteProgress = true;
        }
    }

    if (isset(RequestManager::getAll()['migrate'])) {
        $rMigrateOptions = array();

        foreach (RequestManager::getAll() as $rKey => $rValue) {
            if (substr($rKey, 0, 8) == 'migrate#') {
                list(, $rMigrateOptions[]) = explode('#', $rKey);
            }
        }

        if (count($rMigrateOptions) != 0) {
            if (file_exists(TMP_PATH . '.migration.pid')) {
                $rPID = intval(file_get_contents(TMP_PATH . '.migration.pid'));
                exec('kill -9 ' . $rPID);
            }

            file_put_contents(TMP_PATH . '.migration.options', json_encode($rMigrateOptions));
            unlink(TMP_PATH . '.migration.status');
            unlink(TMP_PATH . '.migration.pid');
            unlink(TMP_PATH . '.migration.log');
            shell_exec(PHP_BIN . ' ' . MAIN_HOME . 'console.php migrate > ' . TMP_PATH . '.migration.log 2>&1 &');
            $rMigrating = true;
        } else {
            header('Location: ./setup');
            exit();
        }
    } else {
        if (isset(RequestManager::getAll()['new_user']) && $rFirstRun) {
            if (strlen(RequestManager::getAll()['password']) < 8 || strlen(RequestManager::getAll()['username']) < 8) {
                RequestManager::update('new', 1);
                $_STATUS = STATUS_FAILURE;
            } else {
                $rArray = verifyPostTable('users');
                $rArray['username'] = RequestManager::getAll()['username'];
                $rArray['password'] = cryptPassword(RequestManager::getAll()['password']);
                $rArray['email'] = RequestManager::getAll()['email'];
                $rArray['last_login'] = time();
                $rArray['date_registered'] = $rArray['last_login'];
                $rArray['member_group_id'] = 1;
                $rArray['ip'] = NetworkUtils::getUserIP();
                $rArray['last_login'] = time();
                $rPrepare = prepareArray($rArray);
                $rQuery = 'INSERT INTO `users`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';

                if ($db->query($rQuery, ...$rPrepare['data'])) {
                    $_SESSION['hash'] = $db->last_insert_id();
                    $_SESSION['ip'] = NetworkUtils::getUserIP();
                    $_SESSION['code'] = AuthRepository::getCurrentCode();
                    $_SESSION['verify'] = md5($rArray['username'] . '||' . $rArray['password']);
                    $db->query('UPDATE `servers` SET `server_ip` = ? WHERE `is_main` = 1 AND `server_type` = 0 LIMIT 1;', $_SERVER['SERVER_ADDR']);
                    $db->query('UPDATE `settings` SET `live_streaming_pass` = ? WHERE `id` = 1', generateString(25));

                    if ($_SESSION['code'] == 'setup') {
                        header('Location: ./codes');

                        exit();
                    }

                    header('Location: ./dashboard');
                    exit();
                }

                RequestManager::update('new', 1);
                $_STATUS = STATUS_FAILURE;
            }
        }
    }

    if (!$rMigrating) {
        $rMigrateConnection = false;
        $odb = new DatabaseHandler($_INFO['username'], $_INFO['password'], "uypanel_migrate", $_INFO['hostname'], $_INFO['port'], true);

        if ($odb->connected) {
            $rMigrateConnection = true;
        }

        $odb->query("SHOW TABLES LIKE 'access_codes';");

        if ($odb->num_rows() > 0) {
            $rIsXUI = true;
            $rCount = array('access_codes' => array('Access Codes', 0), 'users' => array('Users & Resellers', 0), 'blocked_ips' => array('Blocked IP Addresses', 0), 'blocked_uas' => array('Blocked User-Agents', 0), 'blocked_isps' => array("Blocked ISP's", 0), 'bouquets' => array('Bouquets', 0), 'enigma2_devices' => array('Device Info - Engima2', 0), 'mag_devices' => array('Device Info - MAG', 0), 'epg' => array('EPG Providers ', 0), 'users_groups' => array('User Groups', 0), 'users_packages' => array('User Packages', 0), 'rtmp_ips' => array("RTMP IP's", 0), 'streams_series' => array('TV Series', 0), 'streams_episodes' => array('TV Episodes', 0), 'servers' => array('Servers - Load Balancers', 0), 'streams' => array('Streams - Live, Radio, Created & VOD', 0), 'streams_options' => array('Stream Options', 0), 'streams_servers' => array('Stream Servers', 0), 'streams_categories' => array('Stream Categories', 0), 'tickets' => array('Tickets', 0), 'tickets_replies' => array('Ticket Replies', 0), 'profiles' => array('Transcoding Profile', 0), 'providers' => array('Streaming Providers', 0), 'lines' => array('Lines - Standard, MAG & Enigma2 Devices', 0), 'watch_folders' => array('Watch Folders', 0));
        } else {
            $rIsXUI = false;
            $rCount = array('reg_users' => array('Users & Resellers', 0), 'users' => array('Lines - Standard, MAG & Enigma2 Devices', 0), 'enigma2_devices' => array('Device Info - Engima2', 0), 'mag_devices' => array('Device Info - MAG', 0), 'user_output' => array('Line Output - HLS, MPEG-TS & RTMP', 0), 'streaming_servers' => array('Servers - Load Balancers', 0), 'series' => array('TV Series', 0), 'series_episodes' => array('TV Episodes', 0), 'streams' => array('Streams - Live, Radio, Created & VOD', 0), 'streams_sys' => array('Stream Servers', 0), 'streams_options' => array('Stream Options', 0), 'stream_categories' => array('Stream Categories', 0), 'bouquets' => array('Bouquets', 0), 'member_groups' => array('Member Groups', 0), 'packages' => array('Reseller Packages', 0), 'rtmp_ips' => array("RTMP IP's", 0), 'epg' => array('EPG Providers ', 0), 'blocked_ips' => array('Blocked IP Addresses', 0), 'blocked_user_agents' => array('Blocked User-Agents', 0), 'isp_addon' => array("Blocked ISP's", 0), 'tickets' => array('Tickets', 0), 'tickets_replies' => array('Ticket Replies', 0), 'transcoding_profiles' => array('Transcoding Profile', 0), 'watch_folders' => array('Watch Folders', 0), 'members' => array('Users & Resellers', 0), 'epg_sources' => array('EPG Providers', 0), 'blocked_isps' => array("Blocked ISP's", 0), 'categories' => array('Stream Categories', 0), 'groups' => array('Member Groups', 0), 'servers' => array('Servers - Load Balancers', 0), 'stream_servers' => array('Stream Servers', 0));
        }

        foreach (array_keys($rCount) as $rTable) {
            try {
                $odb->query("SHOW TABLES LIKE '" . $rTable . "';");

                if ($odb->num_rows() > 0) {
                    $odb->query('SELECT COUNT(*) AS `count` FROM `' . $rTable . '`;');
                    $rCount[$rTable][1] = $odb->get_row()['count'];
                }
            } catch (Exception $e) {
            }
        }
        $rTotalCount = 0;

        foreach ($rCount as $rTable => $rItemCount) {
            $rTotalCount += $rItemCount[1];
        }
        ksort($rCount);

        // Content-type groups (XUI-family sources): live/radio/movies/series are
        // split out of `streams` so the wizard can import them independently.
        $rGroups = array();
        if ($rIsXUI) {
            $rGroupDefs = array(
                'access_codes' => array('Access Codes (Panel Login)', 'SELECT COUNT(*) AS `count` FROM `access_codes`;'),
                'lines' => array('Lines (Clients)', 'SELECT COUNT(*) AS `count` FROM `lines`;'),
                'resellers' => array('Users & Resellers', 'SELECT COUNT(*) AS `count` FROM `users`;'),
                'bouquets' => array('Bouquets', 'SELECT COUNT(*) AS `count` FROM `bouquets`;'),
                'categories' => array('Stream Categories', 'SELECT COUNT(*) AS `count` FROM `streams_categories`;'),
                'live' => array('Live Channels', 'SELECT COUNT(*) AS `count` FROM `streams` WHERE `type` IN (1, 3);'),
                'radio' => array('Radio Stations', 'SELECT COUNT(*) AS `count` FROM `streams` WHERE `type` = 4;'),
                'movies' => array('Movies (VOD)', 'SELECT COUNT(*) AS `count` FROM `streams` WHERE `type` = 2;'),
                'series' => array('TV Series (+ Episodes)', 'SELECT COUNT(*) AS `count` FROM `streams_series`;'),
                'mag_devices' => array('MAG Devices', 'SELECT COUNT(*) AS `count` FROM `mag_devices`;'),
                'enigma2_devices' => array('Enigma2 Devices', 'SELECT COUNT(*) AS `count` FROM `enigma2_devices`;'),
                'providers' => array('Streaming Providers', 'SELECT COUNT(*) AS `count` FROM `providers`;'),
                'servers' => array('Servers - Load Balancers', 'SELECT COUNT(*) AS `count` FROM `servers` WHERE `is_main` = 0;'),
                'epg' => array('EPG Providers', 'SELECT COUNT(*) AS `count` FROM `epg`;'),
                'blocked' => array('Blocked IPs / UAs / ISPs / RTMP', 'SELECT (SELECT COUNT(*) FROM `blocked_ips`) + (SELECT COUNT(*) FROM `blocked_uas`) + (SELECT COUNT(*) FROM `blocked_isps`) + (SELECT COUNT(*) FROM `rtmp_ips`) AS `count`;'),
                'tickets' => array('Tickets', 'SELECT COUNT(*) AS `count` FROM `tickets`;'),
                'profiles' => array('Transcoding Profiles', 'SELECT COUNT(*) AS `count` FROM `profiles`;'),
                'watch_folders' => array('Watch Folders', 'SELECT COUNT(*) AS `count` FROM `watch_folders`;')
            );
            foreach ($rGroupDefs as $rGroupKey => $rGroupDef) {
                try {
                    $odb->query($rGroupDef[1]);
                    $rGroupCount = intval($odb->get_row()['count']);
                } catch (Exception $e) {
                    $rGroupCount = 0;
                }
                if ($rGroupCount > 0) {
                    $rGroups['group:' . $rGroupKey] = array($rGroupDef[0], $rGroupCount);
                }
            }
        }
    }

    if (!($rFirstRun || checkPermissions())) {
        goHome();
    }

    $_TITLE = 'Database Migration';
    $_SETUP = true;
    $GLOBALS['_SETUP'] = true;
    require_once __DIR__ . '/../layouts/admin.php';
    renderUnifiedLayoutHeader('admin', ['_SETUP' => true]);
?>
    <div class="wrapper boxed-layout" <?php if (empty($_SERVER['HTTP_X_REQUESTED_WITH']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) != 'xmlhttprequest') {
                                        } else {
                                        ?> style="display: none;" <?php
                                                                } ?>>
        <div class="container-fluid">
            <div class="row">
                <div class="col-12">
                    <div class="page-title-box">
                        <h4 class="page-title">Database Migration</h4>
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="col-xl-12">
                    <div class="card-box">
                        <?php if ($rShowRemoteProgress) { ?>
                            <div class="col-md-12 align-self-center">
                                <div class="text-center" style="padding-top: 15px;">
                                    <i class="mdi mdi-server-network avatar-title font-24 text-info"></i><br />
                                    <h4 class="header-title text-info" id="remote_phase">Connecting to the old server...</h4>
                                    <div class="progress mb-3" style="height: 6px;">
                                        <div class="progress-bar bg-info progress-bar-striped progress-bar-animated"
                                            id="remote_bar" role="progressbar" style="width: 0%;"></div>
                                    </div>
                                    <textarea readonly
                                        style="padding: 15px; margin-top: 20px; background: #56c2d6; color: #fff; border: 0; width: 100%; height: 300px; scroll-y: auto;"
                                        id="remote_progress"></textarea>
                                    <div class="alert alert-danger mb-4 mt-3" role="alert" id="remote_error"
                                        style="display: none;"></div>
                                    <ul class="list-inline wizard mb-4">
                                        <li class="float-right">
                                            <a href="./setup"><button class="btn btn-info" id="remote_retry"
                                                    style="display: none;">Back to Setup</button></a>
                                        </li>
                                    </ul>
                                </div>
                            </div>
                            <?php } elseif ($rMigrating) { ?>
                            <div class="col-md-12 align-self-center">
                                <div class="text-center" style="padding-top: 15px;">
                                    <i class="mdi mdi-creation avatar-title font-24 text-info"></i><br />
                                    <h4 class="header-title text-info">Migrating...</h4>
                                    <textarea readonly
                                        style="padding: 15px; margin-top: 20px; background: #56c2d6; color: #fff; border: 0; width: 100%; height: 300px; scroll-y: auto;"
                                        id="migration_progress"></textarea>
                                    <ul class="list-inline wizard mb-4">
                                        <li class="float-right">
                                            <button disabled onClick="migrateServer();" class="btn btn-info"
                                                id="migrate_button">Try Again</button>
                                        </li>
                                    </ul>
                                </div>
                            </div>
                            <?php } else {
                            if (isset(RequestManager::getAll()['new']) && $rFirstRun) { ?>
                                <form action="./setup" method="POST" data-parsley-validate="">
                                    <div class="row">
                                        <div class="col-12">
                                            <?php
                                            if (isset($_STATUS) && $_STATUS == STATUS_FAILURE) { ?>
                                                <div class="alert alert-danger mb-4" role="alert">
                                                    Please ensure your username and password are at least 8 characters long.
                                                </div>
                                            <?php } else { ?>
                                                <div class="alert alert-info mb-4" role="alert">
                                                    As you've decided not to migrate a previous database, you need to create an admin
                                                    account below.<br />Choose a strong username and password or you may be susceptible
                                                    to attacks.
                                                </div>
                                            <?php } ?>
                                            <div class="form-group row mb-4">
                                                <label class="col-md-4 col-form-label" for="username">Admin Username</label>
                                                <div class="col-md-8">
                                                    <input type="text" class="form-control" id="username" name="username" value=""
                                                        required data-parsley-trigger="change">
                                                </div>
                                            </div>
                                            <div class="form-group row mb-4">
                                                <label class="col-md-4 col-form-label" for="password">Admin Password</label>
                                                <div class="col-md-8">
                                                    <input type="password" class="form-control" id="password" name="password"
                                                        value="" required data-parsley-trigger="change">
                                                </div>
                                            </div>
                                            <div class="form-group row mb-4">
                                                <label class="col-md-4 col-form-label" for="email">Email Address</label>
                                                <div class="col-md-8">
                                                    <input type="text" class="form-control" id="email" name="email" value="">
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <ul class="list-inline wizard mb-4">
                                        <li class="list-inline-item float-right">
                                            <input name="new_user" type="submit" class="btn btn-primary" value="Create" />
                                        </li>
                                    </ul>
                                </form>
                            <?php } else { ?>
                                <form action="./setup" method="POST" data-parsley-validate="">
                                    <div class="row">
                                        <div class="col-12">
                                            <div class="alert alert-secondary mb-4" role="alert">
                                                In order to migrate your database from a previous installation of Xtream UI, XUI, ZapX
                                                (original and NXT), StreamCreed or generic Xtream Codes v2 installation, you will
                                                need to restore your migration database to the <strong>uypanel_migrate</strong> database
                                                as UyPanel will have access to it.<br /><br />The script will then loop through all of
                                                your previously existing data and alter it to work with UyPanel. No logs will be
                                                migrated and some clean up may need to be done post-migration but this tool should
                                                help significantly in carrying over your data to your new panel.<br /><br /><br />Once you're done, refresh the page.
                                            </div>
                                            <?php if (!$rMigrateConnection): ?>
                                                <div class="alert alert-danger mb-4" role="alert">
                                                    A connection to the uypanel_migrate database could not be made. Please ensure the
                                                    database exists, if it does not, create it.
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <?php
                                    if ($rMigrateConnection && $rTotalCount > 0 && count($rGroups) == 0): ?>
                                        <div class="row">
                                            <div class="col-12">
                                                <div class="alert alert-secondary mb-4" role="alert">
                                                    Below is a list of records found in the migration database. Please check this over
                                                    and click Migrate when you're ready to begin. You can also uncheck tables you don't
                                                    want to migrate.
                                                </div>
                                                <table class="table table-striped table-borderless mb-4">
                                                    <thead>
                                                        <tr>
                                                            <th>Description</th>
                                                            <th>Table Name</th>
                                                            <th class="text-center">Records</th>
                                                            <th class="text-center">Migrate</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($rCount as $rTable => $rItem) {
                                                            if ($rItem[1] != 0) { ?>
                                                                <tr>
                                                                    <td><?php echo htmlspecialchars($rItem[0]); ?></td>
                                                                    <td><?php echo htmlspecialchars($rTable); ?></td>
                                                                    <td class="text-center"><button type="button"
                                                                            class="btn btn-<?php echo (0 < $rItem[1] ? 'info' : 'secondary'); ?> btn-xs waves-effect waves-light"><?php echo $rItem[1]; ?></button>
                                                                    </td>
                                                                    <td class="text-center">
                                                                        <div class="checkbox checkbox-single checkbox-info">
                                                                            <input name="migrate#<?php echo htmlspecialchars($rTable); ?>"
                                                                                <?php echo (0 < $rItem[1] ? 'checked' : 'disabled'); ?>
                                                                                type="checkbox" class="activate">
                                                                            <label></label>
                                                                        </div>
                                                                    </td>
                                                                </tr>
                                                        <?php }
                                                        } ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    <?php
                                    if ($rMigrateConnection && count($rGroups) > 0): ?>
                                        <div class="row">
                                            <div class="col-12">
                                                <div class="alert alert-secondary mb-4" role="alert">
                                                    Below is everything found on your previous server, grouped by content type.
                                                    Choose what you want to import and click Migrate when you're ready to begin.
                                                </div>
                                                <table class="table table-striped table-borderless mb-4">
                                                    <thead>
                                                        <tr>
                                                            <th>Content Type</th>
                                                            <th class="text-center">Records</th>
                                                            <th class="text-center">Import</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($rGroups as $rGroupKey => $rItem) { ?>
                                                            <tr>
                                                                <td><?php echo htmlspecialchars($rItem[0]); ?></td>
                                                                <td class="text-center"><button type="button"
                                                                        class="btn btn-info btn-xs waves-effect waves-light"><?php echo $rItem[1]; ?></button>
                                                                </td>
                                                                <td class="text-center">
                                                                    <div class="checkbox checkbox-single checkbox-info">
                                                                        <input name="migrate#<?php echo htmlspecialchars($rGroupKey); ?>"
                                                                            checked type="checkbox" class="activate">
                                                                        <label></label>
                                                                    </div>
                                                                </td>
                                                            </tr>
                                                        <?php } ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    <div class="row">
                                        <div class="col-12">
                                            <ul class="list-inline wizard">
                                                <?php if ($rFirstRun) { ?>
                                                    <li class="list-inline-item">
                                                        <a href="./setup?new"><button name="dont_migrate" class="btn btn-danger"
                                                                type="button">Don't Migrate</button></a>
                                                    </li>
                                                <?php }
                                                if ($rMigrateConnection && ($rTotalCount > 0 || count($rGroups) > 0)) { ?>
                                                    <li class="list-inline-item float-right">
                                                        <input name="migrate" type="submit" class="btn btn-primary" value="Migrate" />
                                                    </li>
                                                <?php } ?>
                                            </ul>
                                        </div>
                                    </div>
                                </form>
                        <?php }
                        } ?>
                    </div>
                </div>
            </div>
            <?php if (!$rShowRemoteProgress && !$rMigrating && !(isset(RequestManager::getAll()['new']) && $rFirstRun)) { ?>
                <div class="row">
                    <div class="col-xl-12">
                        <div class="card-box">
                            <div class="row">
                                <div class="col-12">
                                    <h4 class="header-title mb-3">Import from an Old Server (SSH)</h4>
                                    <div class="alert alert-info mb-4" role="alert">
                                        Connect directly to your previous panel server (XUI.ONE, UyPanel, XC-VM) over SSH:
                                        UyPanel will detect the panel, read its database configuration and stream a dump of
                                        the old database into <strong>uypanel_migrate</strong> automatically — no manual dump
                                        needed. The old server is only read, never modified.
                                    </div>
                                    <?php if (isset($_STATUS) && $_STATUS == STATUS_FAILURE && isset(RequestManager::getAll()['remote_error'])) { ?>
                                        <div class="alert alert-danger mb-4" role="alert">
                                            Please provide both the server IP/hostname and the root password.
                                        </div>
                                    <?php } ?>
                                    <form action="./setup" method="POST" data-parsley-validate="">
                                        <div class="form-group row mb-4">
                                            <label class="col-md-4 col-form-label" for="host">Old Server IP / Hostname</label>
                                            <div class="col-md-8">
                                                <input type="text" class="form-control" id="host" name="host" value=""
                                                    placeholder="e.g. 192.168.1.100" required data-parsley-trigger="change">
                                            </div>
                                        </div>
                                        <div class="form-group row mb-4">
                                            <label class="col-md-4 col-form-label" for="port">SSH Port</label>
                                            <div class="col-md-8">
                                                <input type="number" class="form-control" id="port" name="port" value="22">
                                            </div>
                                        </div>
                                        <div class="form-group row mb-4">
                                            <label class="col-md-4 col-form-label" for="password">Root SSH Password</label>
                                            <div class="col-md-8">
                                                <input type="password" class="form-control" id="password" name="password"
                                                    value="" required>
                                            </div>
                                        </div>
                                        <div class="form-group row mb-4">
                                            <label class="col-md-4 col-form-label">Dump Source</label>
                                            <div class="col-md-8">
                                                <div class="checkbox checkbox-info">
                                                    <input type="checkbox" id="prefer_backup" name="prefer_backup"
                                                        value="1" checked>
                                                    <label for="prefer_backup">Use the latest backup from the old server
                                                        (e.g. /home/xui/backups) when available — otherwise dump live</label>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="form-group row mb-4">
                                            <label class="col-md-4 col-form-label" for="mysql_password">MySQL Root Password
                                                (optional)</label>
                                            <div class="col-md-8">
                                                <input type="password" class="form-control" id="mysql_password"
                                                    name="mysql_password" value="">
                                                <span class="help-block font-13 text-muted">Only needed if the old server's MySQL
                                                    does not accept root via unix socket and its panel config is not readable.</span>
                                            </div>
                                        </div>
                                        <ul class="list-inline wizard mb-0">
                                            <li class="list-inline-item float-right">
                                                <input name="remote_import" type="submit" class="btn btn-primary"
                                                    value="Connect & Detect" />
                                            </li>
                                        </ul>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php } ?>
        </div>
    </div>
    <?php
    require_once __DIR__ . '/../layouts/footer.php';
    renderUnifiedLayoutFooter('admin', ['_SETUP' => true]);
    ?>
    <?php if ($rMigrating): ?>
        <script>
            function getMigrationStatus() {
                $.getJSON("./setup?update=1", function(data) {
                    if (data.result === true) {
                        $("#migration_progress").html(data.data);
                        if (data.status == 1) {
                            setTimeout(getMigrationStatus, 1000);
                        } else if (data.status == 2) {
                            window.location.href = 'dashboard';
                        } else if (data.status == 3) {
                            $("#migrate_button").prop("disabled", false);
                        }
                    } else {
                        $("#migration_progress").html("No progress available...");
                        setTimeout(getMigrationStatus, 1000);
                    }
                    if ($("#migration_progress").length) {
                        $("#migration_progress").scrollTop($("#migration_progress")[0].scrollHeight - $("#migration_progress").height());
                    }
                });
            }

            function migrateServer() {
                window.location.href = 'setup?migrate=1';
            }

            $(document).ready(function() {
                $(window).keypress(function(event) {
                    if (event.which == 13 && event.target.nodeName != "TEXTAREA") return false;
                });
                getMigrationStatus();
            });
        </script>
    <?php endif; ?>
    <?php if ($rShowRemoteProgress): ?>
        <script>
            function formatMB(bytes) {
                return (bytes / 1048576).toFixed(1) + " MB";
            }

            function getRemoteStatus() {
                $.getJSON("./setup?remote_update=1", function(data) {
                    if (data.result === true) {
                        $("#remote_progress").html((data.log || []).join("\n"));
                        var rPhase = data.phase || "";
                        var rBar = 0;
                        var rText = "Connecting to the old server...";
                        if (rPhase == "detect") {
                            rText = "Detecting panel on the remote server...";
                        } else if (rPhase == "dump") {
                            rBar = data.progress || 0;
                            rText = "Downloading database dump... " + rBar + "%" + (data.bytes ? " (" + formatMB(data.bytes) + ")" : "");
                        } else if (rPhase == "done") {
                            $("#remote_bar").css("width", "100%");
                            window.location.href = './setup';
                            return;
                        } else if (rPhase == "error") {
                            $("#remote_phase").html("Import failed");
                            $("#remote_error").html(data.error || "Unknown error").show();
                            $("#remote_retry").show();
                            $("#remote_bar").removeClass("progress-bar-animated");
                            return;
                        }
                        $("#remote_phase").html(rText);
                        $("#remote_bar").css("width", rBar + "%");
                        setTimeout(getRemoteStatus, 1000);
                    } else {
                        setTimeout(getRemoteStatus, 1000);
                    }
                    if ($("#remote_progress").length) {
                        $("#remote_progress").scrollTop($("#remote_progress")[0].scrollHeight - $("#remote_progress").height());
                    }
                });
            }

            $(document).ready(function() {
                $(window).keypress(function(event) {
                    if (event.which == 13 && event.target.nodeName != "TEXTAREA") return false;
                });
                getRemoteStatus();
            });
        </script>
    <?php endif; ?>
<?php
else:
    if (file_exists(TMP_PATH . '.migration.log')) {
        $rLog = file_get_contents(TMP_PATH . '.migration.log');
        $rStatus = intval(file_get_contents(TMP_PATH . '.migration.status'));

        if (!$rStatus) {
            $rStatus = 1;
        }

        if ($rStatus == 2) {
            unlink(TMP_PATH . '.migration.options');
            unlink(TMP_PATH . '.migration.status');
            unlink(TMP_PATH . '.migration.pid');
            unlink(TMP_PATH . '.migration.log');
        }

        echo json_encode(array('result' => true, 'status' => $rStatus, 'data' =>
        $rLog));
    } else {
        echo json_encode(array('result' => false));
    }

    exit();
endif;
?>
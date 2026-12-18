<?php
/**
 * Admin functions bootstrap (Front Controller path).
 *
 * Extracted from admin/functions.php for FC use.
 * Loads includes/admin.php (full bootstrap), then sets up $rUserInfo,
 * $rPermissions, validates session integrity, load user preferences.
 *
 * @see admin/functions.php — original (para acceso nginx directo)
 * @since Phase 10.5
 */

if (!defined('MAIN_HOME')) {
	define('MAIN_HOME', '/home/uypanel/');
}

// Importa las variables globales del bootstrap.
// bootstrapAdminRuntime() usa `global` para escribir las variables.
// Cuando este archivo se incluye desde el FC (4b bootstrap en el scope de index.php),
// las variables están disponibles sin global. Pero al incluirse desde un método del controlador —
// hace falta un global explícito.
global $db, $rSettings, $rMobile, $rServers, $rProxyServers, $rDetect,
       $rTimeout, $rProtocol, $allServers, $rPermissions, $language, $allowedLangs,
       $rServerError, $allServersHealthy, $updateRequired, $rUserInfo, $_INFO;

require_once MAIN_HOME . 'includes/admin.php';

if ($rMobile) {
	$rSettings['js_navigate'] = 0;
}

if (isset($_SESSION['hash'])) {
	$rUserInfo = UserRepository::getRegisteredUserById($_SESSION['hash']);

	// Sesión huérfana (usuario borrado con sesión activa): cerrar sesión
	// ANTES de dereferenciar $rUserInfo (setLanguage(null) = TypeError fatal).
	if (!$rUserInfo) {
		destroySession();
		header('Location: index');

		exit();
	}

	if (!empty($rUserInfo['timezone'])) {
		date_default_timezone_set($rUserInfo['timezone']);
	}

	if (!empty($rUserInfo['hue']) && (!isset($_COOKIE['hue']) || $_COOKIE['hue'] != $rUserInfo['hue'])) {
		setcookie('hue', $rUserInfo['hue'], time() + 604800);
	}

	if (!isset($_COOKIE['theme']) || $_COOKIE['theme'] != $rUserInfo['theme']) {
		setcookie('theme', $rUserInfo['theme'], time() + 604800);
	}

	if (!isset($_COOKIE['lang']) || $_COOKIE['lang'] != $rUserInfo['lang']) {
		$language::setLanguage($rUserInfo['lang']);
	}

	$rPermissions = getPermissions($rUserInfo['member_group_id']);
	$rPermissions['advanced'] = json_decode($rPermissions['allowed_pages'], true);
	$rIP = NetworkUtils::getUserIP();
	$rIPMatch = ($rSettings['ip_subnet_match'] ? implode('.', array_slice(explode('.', $_SESSION['ip']), 0, -1)) == implode('.', array_slice(explode('.', $rIP), 0, -1)) : $_SESSION['ip'] == $rIP);

	if (!$rUserInfo || !$rPermissions || !$rPermissions['is_admin'] || !$rIPMatch && $rSettings['ip_logout'] || $_SESSION['verify'] != md5($rUserInfo['username'] . '||' . $rUserInfo['password'])) {
		unset($rUserInfo, $rPermissions);

		destroySession();
		header('Location: index');

		exit();
	}

	if ($_SESSION['ip'] == $rIP || $rSettings['ip_logout']) {
	} else {
		$_SESSION['ip'] = $rIP;
	}

	$rServerError = false;

	foreach ($rServers as $rServer) {
		if (!$rServer['server_online'] && $rServer['enabled'] && $rServer['status'] != 3 && $rServer['status'] != 5) {
			$rServerError = true;
		}
	}
	$allServersHealthy = false;

	foreach ($rProxyServers as $rServer) {
		if (!$rServer['server_online'] && $rServer['enabled'] && $rServer['status'] != 3 && $rServer['status'] != 5) {
			$allServersHealthy = true;
		}
	}
	$updateRequired = false;

	if (!version_compare($rServers[SERVER_ID]['uypanel_version'], SettingsManager::getAll()['update_version'], '>=')) {
		$updateRequired = true;
	}
}

if (isset(RequestManager::getAll()['status'])) {
	$_STATUS = intval(RequestManager::getAll()['status']);
	$rArgs = RequestManager::getAll();
	unset($rArgs['status']);
	$customScript = setArgs($rArgs);
}

if (getPageName() != 'setup') {
	$db->query('SELECT COUNT(`id`) AS `count` FROM `users` LEFT JOIN `users_groups` ON `users_groups`.`group_id` = `users`.`member_group_id` WHERE `users_groups`.`is_admin` = 1;');

	if ($db->get_row()['count'] == 0) {
		header('Location: ./setup');
		exit();
	}
}

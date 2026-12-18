<?php

/**
 * Circuit breaker anti-colapso (overload guard)
 *
 * Bajo una tormenta de reconexiones (ej. 15k clientes reintentando a la vez
 * tras una caída de señal), cada nueva conexión consume un worker php-fpm de
 * larga duración + RAM. Sin freno, el servidor entra en OOM/thrash y muere
 * también el panel admin y MariaDB.
 *
 * Este guard rechaza las conexiones NUEVAS con error controlado (404
 * anti-probe) cuando el servidor está saturado; las conexiones ya
 * establecidas no se tocan. Los players reintentan con su propio backoff y
 * vuelven a entrar cuando la carga baja.
 *
 * Umbrales (settings):
 *   overload_protection       1 = activado (default)
 *   overload_load_threshold   load 1min máximo (default 24; 8 vCPU = 3x)
 *   overload_mem_threshold    MemAvailable mínimo en MB (default 2048)
 *
 * Coste por request: sys_getloadavg() + lectura de /proc/meminfo (µs).
 */
class OverloadGuard {

	/**
	 * ¿El servidor está saturado y hay que rechazar conexiones nuevas?
	 *
	 * @param array $rSettings Settings globales (cache de streaming)
	 * @return bool
	 */
	public static function tripped($rSettings) {
		if (empty($rSettings['overload_protection'])) {
			return false;
		}

		$rLoad = sys_getloadavg();
		if (is_array($rLoad) && isset($rSettings['overload_load_threshold']) && 0 < intval($rSettings['overload_load_threshold'])) {
			if (floatval($rLoad[0]) > floatval($rSettings['overload_load_threshold'])) {
				return true;
			}
		}

		$rMemAvailable = self::memAvailableMB();
		if (0 <= $rMemAvailable && isset($rSettings['overload_mem_threshold']) && 0 < intval($rSettings['overload_mem_threshold'])) {
			if ($rMemAvailable < floatval($rSettings['overload_mem_threshold'])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Memoria disponible (MemAvailable) en MB; -1 si no se puede leer.
	 *
	 * @return float
	 */
	private static function memAvailableMB() {
		$rMemInfo = @file('/proc/meminfo', FILE_IGNORE_NEW_LINES);

		if (!is_array($rMemInfo)) {
			return -1;
		}

		foreach ($rMemInfo as $rLine) {
			if (strpos($rLine, 'MemAvailable:') === 0) {
				return intval(preg_replace('/[^0-9]/', '', $rLine)) / 1024;
			}
		}

		return -1;
	}
}

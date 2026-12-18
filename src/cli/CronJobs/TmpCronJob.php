<?php

require_once __DIR__ . '/../CronTrait.php';

class TmpCronJob implements CommandInterface {
    use CronTrait;

    public function getName(): string {
        return 'cron:tmp';
    }

    public function getDescription(): string {
        return 'Cron: cleanup temporary files and stale playlists';
    }

    public function execute(array $rArgs): int {
        if (!$this->assertRunAsUyPanel()) {
            return 1;
        }

        global $db;
        $db->close_mysql();

        $this->setProcessTitle('UyPanel[TMP]');
        $this->acquireCronLock();

        $rTmpPaths = array(
            TMP_PATH, CRONS_TMP_PATH, DIVERGENCE_TMP_PATH,
            FLOOD_TMP_PATH, MINISTRA_TMP_PATH, SIGNALS_TMP_PATH, LOGS_TMP_PATH
        );

        foreach ($rTmpPaths as $rTmpPath) {
            if (!is_dir($rTmpPath)) {
                @mkdir($rTmpPath, 0775, true);
                continue;
            }
            foreach (scandir($rTmpPath) as $rFile) {
                $fullPath = $rTmpPath . '/' . $rFile;
                if ($rFile === '.' || $rFile === '..') {
                    continue;
                }
                if (is_file($fullPath) && time() - filemtime($fullPath) >= 600 && stripos($rFile, 'ministra_') === false) {
                    unlink($fullPath);
                }
            }
        }

        foreach (scandir(PLAYLIST_PATH) as $rFile) {
            $fullPath = rtrim(PLAYLIST_PATH, '/') . '/' . $rFile;
            if ($rFile === '.' || $rFile === '..') {
                continue;
            }
            if (is_file($fullPath)) {
                if (SettingsManager::getAll()['cache_playlists'] <= time() - filemtime($fullPath)) {
                    unlink($fullPath);
                }
            }
        }

        // Guard anti-colapso: si el tmpfs de /home/uypanel/tmp se queda sin
        // espacio, la caché de streaming y los logs dejan de escribirse
        // (404 CACHE_INCOMPLETE masivo). Aviso temprano al log del panel.
        $rTmpFree = @disk_free_space(TMP_PATH);
        $rTmpTotal = @disk_total_space(TMP_PATH);
        if ($rTmpFree !== false && $rTmpTotal !== false && $rTmpTotal > 0) {
            $rTmpUsedPerc = round((1 - ($rTmpFree / $rTmpTotal)) * 100, 1);
            if ($rTmpUsedPerc >= 90) {
                FileLogger::log('tmpfs', 'TMP filesystem is ' . $rTmpUsedPerc . '% full (' . round($rTmpFree / 1048576) . ' MB free) — streaming cache writes may fail', 'tmpfs_usage', 0);
                echo 'WARNING: TMP filesystem ' . $rTmpUsedPerc . "% full\n";
            }
        }

        clearstatcache();
        @unlink($this->rIdentifier);

        return 0;
    }
}

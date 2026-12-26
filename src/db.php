<?php

declare(strict_types=1);

/**
 * Couche d'accès et de gestion de la base de données SQLite 3 embarquée.
 *
 * - Mode WAL (Write-Ahead Logging) pour supporter les lectures et écritures concurrentes sans blocage.
 * - Initialisation automatique du schéma (`readings`, `daily_stats`, `meta`).
 * - Migration transparente d'éventuels anciens fichiers JSONL si présents lors de la mise à jour.
 * - Fonctions utilitaires de recalcul des agrégats journaliers après restauration d'une sauvegarde.
 */

require_once __DIR__ . '/config.php';

/**
 * Ouvre (et initialise si nécessaire) la connexion PDO vers la base SQLite principale.
 */
function ouvrirBaseDeDonnees(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (!is_dir(DATA_DIR) && !@mkdir(DATA_DIR, 0775, true) && !is_dir(DATA_DIR)) {
        throw new RuntimeException('Impossible de créer le répertoire de données SQLite.');
    }

    $isNewDb = !is_file(DB_FILE) || filesize(DB_FILE) === 0;

    $pdo = new PDO('sqlite:' . DB_FILE, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    // Paramètres optimaux pour un serveur météo embarqué (ACID, rapide et résilient aux accès concurrents)
    $pdo->exec('PRAGMA busy_timeout = 5000;');
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA synchronous = NORMAL;');
    $pdo->exec('PRAGMA temp_store = MEMORY;');
    $pdo->exec('PRAGMA foreign_keys = ON;');

    initialiserSchemaSqlite($pdo);

    if ($isNewDb) {
        migrerAnciensFichiersJsonl($pdo);
    }

    return $pdo;
}

/**
 * Crée les tables et index SQLite s'ils n'existent pas encore.
 */
function initialiserSchemaSqlite(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS readings (
            timestamp   INTEGER PRIMARY KEY,
            date_local  TEXT    NOT NULL,
            station_id  TEXT,
            temp        REAL,
            hum         REAL,
            pres        REAL,
            wind        REAL,
            gust        REAL,
            dir         INTEGER,
            rain_daily  REAL,
            rain_rate   REAL,
            dew         REAL,
            chill       REAL,
            heat        REAL,
            indoor_temp REAL,
            indoor_hum  REAL,
            indoor_dew  REAL,
            indoor_heat REAL,
            uv          REAL,
            solar       REAL,
            et          REAL
        );

        CREATE INDEX IF NOT EXISTS idx_readings_date ON readings(date_local);

        CREATE TABLE IF NOT EXISTS daily_stats (
            date_local    TEXT PRIMARY KEY,
            temp_min      REAL,
            temp_min_time TEXT,
            temp_max      REAL,
            temp_max_time TEXT,
            temp_sum      REAL    NOT NULL DEFAULT 0,
            temp_cnt      INTEGER NOT NULL DEFAULT 0,
            hum_min       REAL,
            hum_max       REAL,
            hum_sum       REAL    NOT NULL DEFAULT 0,
            hum_cnt       INTEGER NOT NULL DEFAULT 0,
            pres_min      REAL,
            pres_max      REAL,
            pres_sum      REAL    NOT NULL DEFAULT 0,
            pres_cnt      INTEGER NOT NULL DEFAULT 0,
            dew_min       REAL,
            dew_max       REAL,
            chill_min     REAL,
            chill_max     REAL,
            heat_min      REAL,
            heat_max      REAL,
            wind_max      REAL,
            wind_avg_max  REAL,
            wind_sum      REAL    NOT NULL DEFAULT 0,
            wind_cnt      INTEGER NOT NULL DEFAULT 0,
            gust_max      REAL,
            gust_max_time TEXT,
            rain_total    REAL    NOT NULL DEFAULT 0,
            rain_rate_max REAL    NOT NULL DEFAULT 0,
            solar_max     REAL,
            sun_hours     REAL    NOT NULL DEFAULT 0,
            uv_max        REAL,
            et_total      REAL,
            in_temp_min   REAL,
            in_temp_max   REAL,
            in_hum_min    REAL,
            in_hum_max    REAL,
            in_dew_min    REAL,
            in_dew_max    REAL,
            in_heat_min   REAL,
            in_heat_max   REAL,
            samples_count INTEGER NOT NULL DEFAULT 0,
            updated_at    INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS meta (
            key   TEXT PRIMARY KEY,
            value TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS forecasts (
            date_local     TEXT PRIMARY KEY,
            weather_code   INTEGER,
            temp_min       REAL,
            temp_max       REAL,
            precip_mm      REAL,
            precip_prob    INTEGER,
            wind_max       REAL,
            gust_max       REAL,
            wind_dir       INTEGER,
            sunshine_hours REAL,
            uv_max         REAL,
            captured_date  TEXT    NOT NULL,
            updated_at     INTEGER NOT NULL
        );
    SQL);
}

/**
 * Lit une entrée de la table clé/valeur `meta`.
 */
function lireMeta(PDO $pdo, string $key): ?string
{
    $stmt = $pdo->prepare('SELECT value FROM meta WHERE key = :k LIMIT 1');
    $stmt->execute([':k' => $key]);
    $val = $stmt->fetchColumn();
    return is_string($val) ? $val : null;
}

/**
 * Enregistre ou met à jour une entrée dans la table `meta`.
 */
function ecrireMeta(PDO $pdo, string $key, string $value): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO meta (key, value) VALUES (:k, :v)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value'
    );
    $stmt->execute([':k' => $key, ':v' => $value]);
}

/**
 * Recalcule intégralement la table `daily_stats` à partir des lignes de `readings`.
 * Utilisé lors d'une restauration/fusion de sauvegarde ou d'une migration initiale.
 *
 * @param list<string>|null $onlyDates Si fourni, ne recalcule que ces dates précises (YYYY-MM-DD).
 */
function reconstruireResumesJournaliers(PDO $pdo, ?array $onlyDates = null): void
{
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        if ($onlyDates === null) {
            $pdo->exec('DELETE FROM daily_stats');
            $datesStmt = $pdo->query('SELECT DISTINCT date_local FROM readings ORDER BY date_local ASC');
            $dates = $datesStmt ? $datesStmt->fetchAll(PDO::FETCH_COLUMN) : [];
        } else {
            $dates = array_values(array_unique($onlyDates));
            $delStmt = $pdo->prepare('DELETE FROM daily_stats WHERE date_local = :d');
            foreach ($dates as $d) {
                $delStmt->execute([':d' => $d]);
            }
        }

        $selStmt = $pdo->prepare('SELECT * FROM readings WHERE date_local = :d ORDER BY timestamp ASC');
        $insStmt = $pdo->prepare(<<<'SQL'
            INSERT INTO daily_stats (
                date_local, temp_min, temp_min_time, temp_max, temp_max_time, temp_sum, temp_cnt,
                hum_min, hum_max, hum_sum, hum_cnt, pres_min, pres_max, pres_sum, pres_cnt,
                dew_min, dew_max, chill_min, chill_max, heat_min, heat_max,
                wind_max, wind_avg_max, wind_sum, wind_cnt, gust_max, gust_max_time,
                rain_total, rain_rate_max, solar_max, sun_hours, uv_max, et_total,
                in_temp_min, in_temp_max, in_hum_min, in_hum_max, in_dew_min, in_dew_max,
                in_heat_min, in_heat_max, samples_count, updated_at
            ) VALUES (
                :date_local, :temp_min, :temp_min_time, :temp_max, :temp_max_time, :temp_sum, :temp_cnt,
                :hum_min, :hum_max, :hum_sum, :hum_cnt, :pres_min, :pres_max, :pres_sum, :pres_cnt,
                :dew_min, :dew_max, :chill_min, :chill_max, :heat_min, :heat_max,
                :wind_max, :wind_avg_max, :wind_sum, :wind_cnt, :gust_max, :gust_max_time,
                :rain_total, :rain_rate_max, :solar_max, :sun_hours, :uv_max, :et_total,
                :in_temp_min, :in_temp_max, :in_hum_min, :in_hum_max, :in_dew_min, :in_dew_max,
                :in_heat_min, :in_heat_max, :samples_count, :updated_at
            )
        SQL);

        foreach ($dates as $dateStr) {
            if (!is_string($dateStr) || $dateStr === '') {
                continue;
            }
            $selStmt->execute([':d' => $dateStr]);
            $rows = $selStmt->fetchAll();
            if ($rows === []) {
                continue;
            }

            $s = [
                'date_local'    => $dateStr,
                'temp_min'      => null,
                'temp_min_time' => null,
                'temp_max'      => null,
                'temp_max_time' => null,
                'temp_sum'      => 0.0,
                'temp_cnt'      => 0,
                'hum_min'       => null,
                'hum_max'       => null,
                'hum_sum'       => 0.0,
                'hum_cnt'       => 0,
                'pres_min'      => null,
                'pres_max'      => null,
                'pres_sum'      => 0.0,
                'pres_cnt'      => 0,
                'dew_min'       => null,
                'dew_max'       => null,
                'chill_min'     => null,
                'chill_max'     => null,
                'heat_min'      => null,
                'heat_max'      => null,
                'wind_max'      => null,
                'wind_avg_max'  => null,
                'wind_sum'      => 0.0,
                'wind_cnt'      => 0,
                'gust_max'      => null,
                'gust_max_time' => null,
                'rain_total'    => 0.0,
                'rain_rate_max' => 0.0,
                'solar_max'     => null,
                'sun_hours'     => 0.0,
                'uv_max'        => null,
                'et_total'      => null,
                'in_temp_min'   => null,
                'in_temp_max'   => null,
                'in_hum_min'    => null,
                'in_hum_max'    => null,
                'in_dew_min'    => null,
                'in_dew_max'    => null,
                'in_heat_min'   => null,
                'in_heat_max'   => null,
                'samples_count' => count($rows),
                'updated_at'    => 0,
            ];

            $prevTs = null;
            foreach ($rows as $r) {
                $ts = (int) $r['timestamp'];
                $hm = date('H:i', $ts);
                $s['updated_at'] = $ts;

                if ($r['temp'] !== null) {
                    $v = (float) $r['temp'];
                    if ($s['temp_min'] === null || $v < $s['temp_min']) {
                        $s['temp_min'] = $v;
                        $s['temp_min_time'] = $hm;
                    }
                    if ($s['temp_max'] === null || $v > $s['temp_max']) {
                        $s['temp_max'] = $v;
                        $s['temp_max_time'] = $hm;
                    }
                    $s['temp_sum'] += $v;
                    $s['temp_cnt']++;
                }

                if ($r['hum'] !== null) {
                    $v = (float) $r['hum'];
                    $s['hum_min'] = $s['hum_min'] === null ? $v : min($s['hum_min'], $v);
                    $s['hum_max'] = $s['hum_max'] === null ? $v : max($s['hum_max'], $v);
                    $s['hum_sum'] += $v;
                    $s['hum_cnt']++;
                }

                if ($r['pres'] !== null) {
                    $v = (float) $r['pres'];
                    $s['pres_min'] = $s['pres_min'] === null ? $v : min($s['pres_min'], $v);
                    $s['pres_max'] = $s['pres_max'] === null ? $v : max($s['pres_max'], $v);
                    $s['pres_sum'] += $v;
                    $s['pres_cnt']++;
                }

                foreach (['dew' => 'dew', 'chill' => 'chill', 'heat' => 'heat', 'indoor_temp' => 'in_temp', 'indoor_hum' => 'in_hum', 'indoor_dew' => 'in_dew', 'indoor_heat' => 'in_heat'] as $col => $pref) {
                    if ($r[$col] !== null) {
                        $v = (float) $r[$col];
                        $s[$pref . '_min'] = $s[$pref . '_min'] === null ? $v : min($s[$pref . '_min'], $v);
                        $s[$pref . '_max'] = $s[$pref . '_max'] === null ? $v : max($s[$pref . '_max'], $v);
                    }
                }

                if ($r['wind'] !== null) {
                    $v = (float) $r['wind'];
                    $s['wind_max'] = $s['wind_max'] === null ? $v : max($s['wind_max'], $v);
                    $s['wind_sum'] += $v;
                    $s['wind_cnt']++;
                }

                $g = $r['gust'] !== null ? (float) $r['gust'] : ($r['wind'] !== null ? (float) $r['wind'] : null);
                if ($g !== null && ($s['gust_max'] === null || $g > $s['gust_max'])) {
                    $s['gust_max'] = $g;
                    $s['gust_max_time'] = $hm;
                }

                if ($r['rain_daily'] !== null) {
                    $s['rain_total'] = round(max($s['rain_total'], (float) $r['rain_daily']), 2);
                }
                if ($r['rain_rate'] !== null) {
                    $s['rain_rate_max'] = round(max($s['rain_rate_max'], (float) $r['rain_rate']), 2);
                }

                if ($r['solar'] !== null) {
                    $sol = (float) $r['solar'];
                    $s['solar_max'] = $s['solar_max'] === null ? $sol : max($s['solar_max'], $sol);
                    if ($sol >= 120.0 && $prevTs !== null) {
                        $dt = max(0, min(900, $ts - $prevTs));
                        $s['sun_hours'] = round($s['sun_hours'] + ($dt / 3600.0), 2);
                    }
                }

                if ($r['uv'] !== null) {
                    $uv = (float) $r['uv'];
                    $s['uv_max'] = $s['uv_max'] === null ? $uv : max($s['uv_max'], $uv);
                }
                if ($r['et'] !== null) {
                    $et = (float) $r['et'];
                    $s['et_total'] = $s['et_total'] === null ? $et : round(max($s['et_total'], $et), 2);
                }

                $prevTs = $ts;
            }

            $s['wind_avg_max'] = $s['wind_max'];

            $params = [];
            foreach ($s as $k => $v) {
                $params[':' . $k] = $v;
            }
            $insStmt->execute($params);
        }

        $selStmt = null;
        $insStmt = null;

        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Migre automatiquement d'éventuels anciens fichiers JSONL (`src/data/history/*.jsonl`)
 * lors de la toute première création de la base SQLite.
 */
function migrerAnciensFichiersJsonl(PDO $pdo): void
{
    $legacyDir = DATA_DIR . '/history';
    if (!is_dir($legacyDir)) {
        return;
    }

    $files = glob($legacyDir . '/*.jsonl');
    if (!is_array($files) || $files === []) {
        return;
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(<<<'SQL'
            INSERT OR IGNORE INTO readings (
                timestamp, date_local, temp, hum, pres, wind, gust, dir,
                rain_daily, rain_rate, dew, chill, indoor_temp, indoor_hum, uv, solar
            ) VALUES (
                :ts, :date_local, :temp, :hum, :pres, :wind, :gust, :dir,
                :rain_daily, :rain_rate, :dew, :chill, :in_t, :in_h, :uv, :sol
            )
        SQL);

        $importedAny = false;
        foreach ($files as $file) {
            $fp = @fopen($file, 'rb');
            if ($fp === false) {
                continue;
            }
            while (($line = fgets($fp)) !== false) {
                $row = json_decode(trim($line), true);
                if (!is_array($row) || !isset($row['t']) || !is_numeric($row['t'])) {
                    continue;
                }
                $ts = (int) $row['t'];
                $temp = isset($row['temp']) && is_numeric($row['temp']) ? (float) $row['temp'] : null;
                $stmt->execute([
                    ':ts'         => $ts,
                    ':date_local' => date('Y-m-d', $ts),
                    ':temp'       => $temp,
                    ':hum'        => isset($row['hum']) && is_numeric($row['hum']) ? (float) $row['hum'] : null,
                    ':pres'       => isset($row['pres']) && is_numeric($row['pres']) ? (float) $row['pres'] : null,
                    ':wind'       => isset($row['wind']) && is_numeric($row['wind']) ? (float) $row['wind'] : null,
                    ':gust'       => isset($row['gust']) && is_numeric($row['gust']) ? (float) $row['gust'] : null,
                    ':dir'        => isset($row['dir']) && is_numeric($row['dir']) ? (int) $row['dir'] : null,
                    ':rain_daily' => isset($row['rain']) && is_numeric($row['rain']) ? (float) $row['rain'] : null,
                    ':rain_rate'  => isset($row['rr']) && is_numeric($row['rr']) ? (float) $row['rr'] : null,
                    ':dew'        => isset($row['dew']) && is_numeric($row['dew']) ? (float) $row['dew'] : null,
                    ':chill'      => $temp,
                    ':in_t'       => isset($row['in_t']) && is_numeric($row['in_t']) ? (float) $row['in_t'] : null,
                    ':in_h'       => isset($row['in_h']) && is_numeric($row['in_h']) ? (float) $row['in_h'] : null,
                    ':uv'         => isset($row['uv']) && is_numeric($row['uv']) ? (float) $row['uv'] : null,
                    ':sol'        => isset($row['sol']) && is_numeric($row['sol']) ? (float) $row['sol'] : null,
                ]);
                $importedAny = true;
            }
            fclose($fp);
        }

        if ($importedAny) {
            reconstruireResumesJournaliers($pdo);
        }

        $pdo->commit();

        // Archiver l'ancien dossier history pour ne plus le relire
        @rename($legacyDir, DATA_DIR . '/history_migrated');
        @unlink(DATA_DIR . '/current.json');
        @unlink(DATA_DIR . '/daily_summary.json');
        @unlink(DATA_DIR . '/last_diagnostic.json');
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

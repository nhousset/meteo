<?php

declare(strict_types=1);

/**
 * Endpoint de sauvegarde (Download) et de restauration (Upload) de la base SQLite 3.
 *
 * Actions supportées :
 * - GET  ?action=info            : Statistiques de la base SQLite (taille, nombre de relevés, plage de dates, copie de sécurité).
 * - GET  ?action=download        : Génère une copie atomique et compacte à chaud (`VACUUM INTO`) et télécharge le fichier `.sqlite`.
 * - POST ?action=upload          : Vérifie l'intégrité d'un fichier `.sqlite` téléversé et fusionne (`merge`) ou remplace (`replace`) les données.
 * - POST ?action=restore_safety  : Restaure la copie de sécurité automatique `meteo.sqlite.bak` créée avant la dernière restauration.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../db.php';

$action = isset($_GET['action']) && is_string($_GET['action'])
    ? strtolower(trim($_GET['action']))
    : (isset($_POST['action']) && is_string($_POST['action']) ? strtolower(trim($_POST['action'])) : 'info');

/**
 * Envoie une réponse JSON et termine le script.
 *
 * @param array<string, mixed> $data
 */
function repondreJsonBackup(int $statusCode, array $data): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Calcule la taille totale occupée sur le disque par la base SQLite (fichier principal + WAL éventuel).
 */
function calculerTailleDisqueSqlite(): int
{
    clearstatcache();
    $total = 0;
    foreach ([DB_FILE, DB_FILE . '-wal', DB_FILE . '-shm'] as $f) {
        if (is_file($f)) {
            $sz = @filesize($f);
            if (is_int($sz)) {
                $total += $sz;
            }
        }
    }
    return $total;
}

/**
 * Vérifie qu'un fichier sur disque est bien une base SQLite 3 intègre contenant une table `readings` exploitable.
 *
 * @return list<string> Liste des colonnes valides communes avec la table `readings`.
 */
function validerFichierSqliteImport(string $filePath): array
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        throw new RuntimeException('Fichier de sauvegarde introuvable ou illisible.');
    }

    $size = @filesize($filePath);
    if (!is_int($size) || $size < 100) {
        throw new RuntimeException('Le fichier fourni est vide ou trop petit pour être une base SQLite.');
    }

    // Vérification de la signature binaire SQLite 3 (16 premiers octets : "SQLite format 3\0")
    $fp = @fopen($filePath, 'rb');
    if ($fp === false) {
        throw new RuntimeException('Impossible de lire l\'en-tête du fichier téléversé.');
    }
    $magic = fread($fp, 16);
    fclose($fp);

    if ($magic !== "SQLite format 3\000") {
        throw new RuntimeException('Format invalide : ce fichier n\'est pas une base de données SQLite 3.');
    }

    $testPdo = new PDO('sqlite:' . $filePath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $integrity = $testPdo->query('PRAGMA integrity_check(1)')->fetchColumn();
    if (!is_string($integrity) || strtolower(trim($integrity)) !== 'ok') {
        throw new RuntimeException('La vérification d\'intégrité SQLite a échoué : fichier corrompu.');
    }

    $hasTable = $testPdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'readings'")->fetchColumn();
    if ($hasTable !== 'readings') {
        throw new RuntimeException('Table "readings" absente : ce fichier SQLite ne provient pas du serveur météo Bresser.');
    }

    $colsInfo = $testPdo->query('PRAGMA table_info(readings)')->fetchAll();
    $testPdo = null;

    $foundCols = [];
    foreach ($colsInfo as $c) {
        if (isset($c['name']) && is_string($c['name'])) {
            $foundCols[] = $c['name'];
        }
    }

    if (!in_array('timestamp', $foundCols, true) || !in_array('date_local', $foundCols, true)) {
        throw new RuntimeException('Schéma incompatible : colonnes obligatoires (timestamp, date_local) manquantes.');
    }

    $allowedColumns = [
        'timestamp', 'date_local', 'station_id', 'temp', 'hum', 'pres',
        'wind', 'gust', 'dir', 'rain_daily', 'rain_rate', 'dew', 'chill', 'heat',
        'indoor_temp', 'indoor_hum', 'indoor_dew', 'indoor_heat', 'uv', 'solar', 'et',
    ];

    return array_values(array_intersect($allowedColumns, $foundCols));
}

/**
 * Importe les relevés d'un fichier SQLite validé dans la base principale (en mode fusion ou remplacement complet).
 *
 * @param list<string> $columns
 * @return array{before_count: int, after_count: int, days_count: int}
 */
function importerDepuisFichierSqlite(PDO $pdo, string $sourceFile, array $columns, string $mode): array
{
    $cntStmt = $pdo->query('SELECT COUNT(*) FROM readings');
    $beforeCount = $cntStmt ? (int) $cntStmt->fetchColumn() : 0;
    if ($cntStmt) {
        $cntStmt->closeCursor();
    }
    unset($cntStmt);

    // Créer systématiquement une copie de sécurité `meteo.sqlite.bak` à chaud si la base actuelle contient des données
    if ($beforeCount > 0 && $sourceFile !== DB_BACKUP_SAFETY_FILE) {
        @unlink(DB_BACKUP_SAFETY_FILE);
        $pdo->exec('VACUUM INTO ' . $pdo->quote(DB_BACKUP_SAFETY_FILE));
    }

    $colsSql = implode(', ', $columns);
    $pdo->exec('ATTACH DATABASE ' . $pdo->quote($sourceFile) . ' AS imported_db');

    try {
        $pdo->beginTransaction();

        if ($mode === 'replace') {
            $pdo->exec('DELETE FROM main.readings');
            $pdo->exec('DELETE FROM main.daily_stats');
            $pdo->exec('DELETE FROM main.forecasts');
        }

        $pdo->exec("INSERT OR IGNORE INTO main.readings ({$colsSql}) SELECT {$colsSql} FROM imported_db.readings");

        // Importer également l'historique des prévisions météo quotidiennes s'il est présent dans la sauvegarde
        $hasFcStmt = $pdo->query("SELECT name FROM imported_db.sqlite_master WHERE type = 'table' AND name = 'forecasts'");
        $hasForecasts = $hasFcStmt && $hasFcStmt->fetchColumn() === 'forecasts';
        if ($hasFcStmt) {
            $hasFcStmt->closeCursor();
        }
        unset($hasFcStmt);

        if ($hasForecasts) {
            $fcInfoStmt = $pdo->query('PRAGMA imported_db.table_info(forecasts)');
            $fcRows = $fcInfoStmt ? $fcInfoStmt->fetchAll() : [];
            if ($fcInfoStmt) {
                $fcInfoStmt->closeCursor();
            }
            unset($fcInfoStmt);

            $foundFcCols = [];
            foreach ($fcRows as $fcCol) {
                if (isset($fcCol['name']) && is_string($fcCol['name'])) {
                    $foundFcCols[] = $fcCol['name'];
                }
            }
            $allowedFcCols = [
                'date_local', 'weather_code', 'temp_min', 'temp_max', 'precip_mm', 'precip_prob',
                'wind_max', 'gust_max', 'wind_dir', 'sunshine_hours', 'uv_max', 'captured_date', 'updated_at',
            ];
            $validFcCols = array_values(array_intersect($allowedFcCols, $foundFcCols));
            if (in_array('date_local', $validFcCols, true) && in_array('captured_date', $validFcCols, true) && in_array('updated_at', $validFcCols, true)) {
                $fcColsSql = implode(', ', $validFcCols);
                $pdo->exec("INSERT OR IGNORE INTO main.forecasts ({$fcColsSql}) SELECT {$fcColsSql} FROM imported_db.forecasts");
            }
        }

        reconstruireResumesJournaliers($pdo);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        try {
            $pdo->exec('DETACH DATABASE imported_db');
        } catch (Throwable) {
        }
        throw $e;
    }

    $pdo->exec('DETACH DATABASE imported_db');
    $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE);');

    $afterStmt = $pdo->query('SELECT COUNT(*) FROM readings');
    $afterCount = $afterStmt ? (int) $afterStmt->fetchColumn() : 0;
    if ($afterStmt) {
        $afterStmt->closeCursor();
    }

    $daysStmt = $pdo->query('SELECT COUNT(*) FROM daily_stats');
    $daysCount = $daysStmt ? (int) $daysStmt->fetchColumn() : 0;
    if ($daysStmt) {
        $daysStmt->closeCursor();
    }

    return [
        'before_count' => $beforeCount,
        'after_count'  => $afterCount,
        'days_count'   => $daysCount,
    ];
}

try {
    $pdo = ouvrirBaseDeDonnees();
} catch (Throwable $e) {
    repondreJsonBackup(500, [
        'ok'    => false,
        'error' => 'Erreur d\'ouverture SQLite : ' . $e->getMessage(),
    ]);
}

// --- ACTION 1 : Informations sur la base de données ---
if ($action === 'info') {
    $version = (string) $pdo->query('SELECT sqlite_version()')->fetchColumn();
    $journal = strtoupper((string) $pdo->query('PRAGMA journal_mode')->fetchColumn());
    $readingsCount = (int) $pdo->query('SELECT COUNT(*) FROM readings')->fetchColumn();
    $daysCount = (int) $pdo->query('SELECT COUNT(*) FROM daily_stats')->fetchColumn();
    $bounds = $pdo->query('SELECT MIN(timestamp) AS min_ts, MAX(timestamp) AS max_ts FROM readings')->fetch();

    $minTs = isset($bounds['min_ts']) && $bounds['min_ts'] !== null ? (int) $bounds['min_ts'] : null;
    $maxTs = isset($bounds['max_ts']) && $bounds['max_ts'] !== null ? (int) $bounds['max_ts'] : null;

    clearstatcache();
    $hasSafety = is_file(DB_BACKUP_SAFETY_FILE);
    $safetyMtime = $hasSafety ? (@filemtime(DB_BACKUP_SAFETY_FILE) ?: null) : null;
    $safetySize = $hasSafety ? (@filesize(DB_BACKUP_SAFETY_FILE) ?: 0) : 0;

    repondreJsonBackup(200, [
        'ok'             => true,
        'sqlite_version' => $version,
        'journal_mode'   => $journal,
        'db_size_bytes'  => calculerTailleDisqueSqlite(),
        'readings_count' => $readingsCount,
        'days_count'     => $daysCount,
        'first_reading'  => $minTs !== null ? ['timestamp' => $minTs, 'label' => date('d/m/Y à H:i', $minTs)] : null,
        'last_reading'   => $maxTs !== null ? ['timestamp' => $maxTs, 'label' => date('d/m/Y à H:i', $maxTs)] : null,
        'safety_backup'  => [
            'exists'     => $hasSafety,
            'size_bytes' => $safetySize,
            'label'      => $safetyMtime !== null ? date('d/m/Y à H:i:s', $safetyMtime) : null,
        ],
    ]);
}

// --- ACTION 2 : Téléchargement à chaud d'une sauvegarde SQLite propre (VACUUM INTO) ---
if ($action === 'download') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        repondreJsonBackup(405, ['ok' => false, 'error' => 'Méthode GET requise.']);
    }

    $providedKey = isset($_GET['secret_key']) && is_scalar($_GET['secret_key']) ? (string) $_GET['secret_key'] : '';
    if ($providedKey === '' || !hash_equals((string) SECRET_KEY, $providedKey)) {
        repondreJsonBackup(403, ['ok' => false, 'error' => 'Clé secrète invalide pour le téléchargement de la sauvegarde.']);
    }

    $tmpExport = sys_get_temp_dir() . '/meteo_export_' . bin2hex(random_bytes(8)) . '.sqlite';
    register_shutdown_function(static function () use ($tmpExport): void {
        if (is_file($tmpExport)) {
            @unlink($tmpExport);
        }
    });

    try {
        $pdo->exec('VACUUM INTO ' . $pdo->quote($tmpExport));
    } catch (Throwable $e) {
        @unlink($tmpExport);
        repondreJsonBackup(500, ['ok' => false, 'error' => 'Impossible de générer l\'archive SQLite : ' . $e->getMessage()]);
    }

    $fileSize = @filesize($tmpExport);
    $downloadName = 'meteo-bresser-' . date('Y-m-d-Hi') . '.sqlite';

    header('Content-Type: application/vnd.sqlite3');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    if (is_int($fileSize)) {
        header('Content-Length: ' . $fileSize);
    }

    readfile($tmpExport);
    @unlink($tmpExport);
    exit;
}

// --- ACTION 3 : Restauration par téléversement (Upload) d'un fichier .sqlite ---
if ($action === 'upload') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        repondreJsonBackup(405, ['ok' => false, 'error' => 'Méthode POST requise.']);
    }

    $providedKey = isset($_POST['secret_key']) && is_scalar($_POST['secret_key']) ? (string) $_POST['secret_key'] : '';
    if ($providedKey === '' || !hash_equals((string) SECRET_KEY, $providedKey)) {
        repondreJsonBackup(403, ['ok' => false, 'error' => 'Clé secrète incorrecte. Vérifiez votre Touche de station.']);
    }

    $mode = isset($_POST['mode']) && $_POST['mode'] === 'replace' ? 'replace' : 'merge';

    if (!isset($_FILES['backup_file']) || !is_array($_FILES['backup_file'])) {
        repondreJsonBackup(400, ['ok' => false, 'error' => 'Aucun fichier de sauvegarde reçu.']);
    }

    $errCode = (int) ($_FILES['backup_file']['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errCode !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE   => 'Le fichier dépasse la taille maximale autorisée par le serveur (128 Mo).',
            UPLOAD_ERR_FORM_SIZE  => 'Le fichier dépasse la taille maximale du formulaire.',
            UPLOAD_ERR_PARTIAL    => 'Le téléversement a été interrompu avant la fin.',
            UPLOAD_ERR_NO_FILE    => 'Veuillez sélectionner un fichier .sqlite à restaurer.',
        ];
        repondreJsonBackup(400, ['ok' => false, 'error' => $messages[$errCode] ?? 'Erreur lors du téléversement du fichier.']);
    }

    $tmpUpload = (string) ($_FILES['backup_file']['tmp_name'] ?? '');
    if ($tmpUpload === '' || !is_uploaded_file($tmpUpload)) {
        repondreJsonBackup(400, ['ok' => false, 'error' => 'Fichier temporaire invalide.']);
    }

    try {
        $validColumns = validerFichierSqliteImport($tmpUpload);
        $result = importerDepuisFichierSqlite($pdo, $tmpUpload, $validColumns, $mode);
    } catch (Throwable $e) {
        repondreJsonBackup(400, ['ok' => false, 'error' => $e->getMessage()]);
    }

    $msg = $mode === 'replace'
        ? sprintf('Base remplacée avec succès : %d relevé(s) sur %d jour(s) restaurés.', $result['after_count'], $result['days_count'])
        : sprintf(
            'Sauvegarde fusionnée avec succès : +%d nouveau(x) relevé(s) ajouté(s) (total : %d relevés sur %d jours).',
            max(0, $result['after_count'] - $result['before_count']),
            $result['after_count'],
            $result['days_count']
        );

    repondreJsonBackup(200, [
        'ok'             => true,
        'mode'           => $mode,
        'readings_count' => $result['after_count'],
        'days_count'     => $result['days_count'],
        'message'        => $msg,
    ]);
}

// --- ACTION 4 : Restaurer la copie de sécurité locale meteo.sqlite.bak ---
if ($action === 'restore_safety') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        repondreJsonBackup(405, ['ok' => false, 'error' => 'Méthode POST requise.']);
    }

    $providedKey = isset($_POST['secret_key']) && is_scalar($_POST['secret_key']) ? (string) $_POST['secret_key'] : '';
    if ($providedKey === '' || !hash_equals((string) SECRET_KEY, $providedKey)) {
        repondreJsonBackup(403, ['ok' => false, 'error' => 'Clé secrète incorrecte.']);
    }

    if (!is_file(DB_BACKUP_SAFETY_FILE)) {
        repondreJsonBackup(404, ['ok' => false, 'error' => 'Aucune copie de sécurité locale disponible.']);
    }

    try {
        $validColumns = validerFichierSqliteImport(DB_BACKUP_SAFETY_FILE);
        $result = importerDepuisFichierSqlite($pdo, DB_BACKUP_SAFETY_FILE, $validColumns, 'replace');
    } catch (Throwable $e) {
        repondreJsonBackup(400, ['ok' => false, 'error' => $e->getMessage()]);
    }

    repondreJsonBackup(200, [
        'ok'             => true,
        'readings_count' => $result['after_count'],
        'days_count'     => $result['days_count'],
        'message'        => sprintf('Copie de sécurité restaurée : %d relevé(s) sur %d jour(s).', $result['after_count'], $result['days_count']),
    ]);
}

repondreJsonBackup(400, ['ok' => false, 'error' => 'Action inconnue.']);

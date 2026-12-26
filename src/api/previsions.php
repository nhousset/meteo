<?php

declare(strict_types=1);

/**
 * Endpoint JSON des prévisions météo à 14 jours pour Champagne-sur-Seine (77430, France)
 * et du bilan de comparaison historique « Prévision vs Réel ».
 *
 * Paramètres GET :
 * - `?refresh=1` : force une synchronisation immédiate auprès d'Open-Meteo (les jours déjà commencés restent figés).
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../forecast.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$MOIS_COURTS_FR = [
    '01' => 'janv.',
    '02' => 'févr.',
    '03' => 'mars',
    '04' => 'avr.',
    '05' => 'mai',
    '06' => 'juin',
    '07' => 'juil.',
    '08' => 'août',
    '09' => 'sept.',
    '10' => 'oct.',
    '11' => 'nov.',
    '12' => 'déc.',
];

$JOURS_SEMAINE_FR = [
    1 => 'Lundi',
    2 => 'Mardi',
    3 => 'Mercredi',
    4 => 'Jeudi',
    5 => 'Vendredi',
    6 => 'Samedi',
    7 => 'Dimanche',
];

$JOURS_COURTS_FR = [
    1 => 'Lun.',
    2 => 'Mar.',
    3 => 'Mer.',
    4 => 'Jeu.',
    5 => 'Ven.',
    6 => 'Sam.',
    7 => 'Dim.',
];

try {
    $pdo = ouvrirBaseDeDonnees();
} catch (Throwable) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Impossible d\'ouvrir la base SQLite.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$forceRefresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';
$syncStatus = synchroniserPrevisions14Jours($pdo, $forceRefresh, 6);

$now = time();
$todayDate = date('Y-m-d', $now);
$tomorrowDate = date('Y-m-d', strtotime($todayDate . ' +1 day'));
$end14Date = date('Y-m-d', strtotime($todayDate . ' +' . (FORECAST_DAYS - 1) . ' days'));

// Relevés réels du jour en cours (pour comparaison temps réel sur la carte "Aujourd'hui")
$todayStatStmt = $pdo->prepare('SELECT * FROM daily_stats WHERE date_local = :d LIMIT 1');
$todayStatStmt->execute([':d' => $todayDate]);
$todayActualRow = $todayStatStmt->fetch() ?: null;

// Lecture des 14 jours de prévisions à partir d'aujourd'hui
$fcStmt = $pdo->prepare(
    'SELECT * FROM forecasts WHERE date_local >= :d1 AND date_local <= :d2 ORDER BY date_local ASC'
);
$fcStmt->execute([':d1' => $todayDate, ':d2' => $end14Date]);
$fcRows = $fcStmt->fetchAll();

$days14 = [];
foreach ($fcRows as $row) {
    $item = formaterLignePrevision($row);
    $dIso = $item['date'];
    $tsMid = (int) strtotime($dIso . ' 12:00:00');
    $wIdx = (int) date('N', $tsMid);
    $dNum = (int) substr($dIso, 8, 2);
    $mCode = substr($dIso, 5, 2);
    $mShort = $MOIS_COURTS_FR[$mCode] ?? $mCode;

    if ($dIso === $todayDate) {
        $dayTitle = 'Aujourd\'hui';
        $daySub = ($JOURS_COURTS_FR[$wIdx] ?? '') . ' ' . $dNum . ' ' . $mShort;
    } elseif ($dIso === $tomorrowDate) {
        $dayTitle = 'Demain';
        $daySub = ($JOURS_COURTS_FR[$wIdx] ?? '') . ' ' . $dNum . ' ' . $mShort;
    } else {
        $dayTitle = ($JOURS_SEMAINE_FR[$wIdx] ?? '') . ' ' . $dNum;
        $daySub = $mShort;
    }

    $item['title_fr'] = $dayTitle;
    $item['sub_fr'] = $daySub;
    $item['chart_label'] = ($JOURS_COURTS_FR[$wIdx] ?? '') . ' ' . $dNum;
    $item['is_today'] = ($dIso === $todayDate);
    $item['is_frozen'] = ($dIso <= $todayDate);

    if ($dIso === $todayDate && is_array($todayActualRow)) {
        $item['actual'] = [
            'temp_min'   => $todayActualRow['temp_min'] !== null ? round((float) $todayActualRow['temp_min'], 1) : null,
            'temp_max'   => $todayActualRow['temp_max'] !== null ? round((float) $todayActualRow['temp_max'], 1) : null,
            'rain_total' => $todayActualRow['rain_total'] !== null ? round((float) $todayActualRow['rain_total'], 1) : null,
            'gust_max'   => $todayActualRow['gust_max'] !== null ? round((float) $todayActualRow['gust_max'], 1) : null,
            'sun_hours'  => $todayActualRow['solar_max'] !== null ? round((float) $todayActualRow['sun_hours'], 1) : null,
        ];
    } else {
        $item['actual'] = null;
    }

    $days14[] = $item;
}

// Historique récent des comparaisons Prévision vs Réel (30 derniers jours archivés)
$compStmt = $pdo->prepare(<<<'SQL'
    SELECT
        f.*,
        s.temp_min AS real_tn,
        s.temp_max AS real_tx,
        s.rain_total AS real_rain,
        s.gust_max AS real_gust,
        s.sun_hours AS real_sun,
        s.solar_max AS real_solar_max,
        s.samples_count AS real_samples
    FROM forecasts f
    LEFT JOIN daily_stats s ON s.date_local = f.date_local
    WHERE f.date_local <= :today
    ORDER BY f.date_local DESC
    LIMIT 30
SQL);
$compStmt->execute([':today' => $todayDate]);

$comparisons = [];
$errTnSum = 0.0;
$errTnCnt = 0;
$errTxSum = 0.0;
$errTxCnt = 0;

foreach ($compStmt->fetchAll() as $cr) {
    $fc = formaterLignePrevision($cr);
    $dIso = $fc['date'];
    $tsMid = (int) strtotime($dIso . ' 12:00:00');
    $wIdx = (int) date('N', $tsMid);
    $dNum = (int) substr($dIso, 8, 2);
    $mCode = substr($dIso, 5, 2);

    $hasReal = isset($cr['real_samples']) && (int) $cr['real_samples'] > 0;
    $realTn = $hasReal && $cr['real_tn'] !== null ? round((float) $cr['real_tn'], 1) : null;
    $realTx = $hasReal && $cr['real_tx'] !== null ? round((float) $cr['real_tx'], 1) : null;
    $realRain = $hasReal && $cr['real_rain'] !== null ? round((float) $cr['real_rain'], 1) : null;
    $realGust = $hasReal && $cr['real_gust'] !== null ? round((float) $cr['real_gust'], 1) : null;
    $realSun = $hasReal && $cr['real_solar_max'] !== null ? round((float) $cr['real_sun'], 1) : null;

    if ($realTn !== null && $fc['temp_min'] !== null) {
        $errTnSum += abs($realTn - $fc['temp_min']);
        $errTnCnt++;
    }
    if ($realTx !== null && $fc['temp_max'] !== null) {
        $errTxSum += abs($realTx - $fc['temp_max']);
        $errTxCnt++;
    }

    $comparisons[] = [
        'date'     => $dIso,
        'label_fr' => ($JOURS_COURTS_FR[$wIdx] ?? '') . ' ' . $dNum . ' ' . ($MOIS_COURTS_FR[$mCode] ?? $mCode),
        'is_today' => ($dIso === $todayDate),
        'has_real' => $hasReal,
        'forecast' => $fc,
        'real'     => [
            'temp_min'   => $realTn,
            'temp_max'   => $realTx,
            'rain_total' => $realRain,
            'gust_max'   => $realGust,
            'sun_hours'  => $realSun,
        ],
    ];
}

$lastSyncTs = $syncStatus['last_sync_ts'];

echo json_encode([
    'ok'            => true,
    'location'      => [
        'name'        => FORECAST_LOCATION_NAME,
        'latitude'    => FORECAST_LATITUDE,
        'longitude'   => FORECAST_LONGITUDE,
        'elevation_m' => FORECAST_ELEVATION_M,
    ],
    'sync'          => [
        'synced_now'   => $syncStatus['synced'],
        'last_sync_ts' => $lastSyncTs,
        'last_sync_fr' => $lastSyncTs !== null ? date('d/m/Y à H:i', $lastSyncTs) : null,
        'error'        => $syncStatus['error'],
    ],
    'forecast_days' => $days14,
    'comparisons'   => $comparisons,
    'accuracy'      => [
        'compared_days' => max($errTnCnt, $errTxCnt),
        'mae_tn'        => $errTnCnt > 0 ? round($errTnSum / $errTnCnt, 1) : null,
        'mae_tx'        => $errTxCnt > 0 ? round($errTxSum / $errTxCnt, 1) : null,
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

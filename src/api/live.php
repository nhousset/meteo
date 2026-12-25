<?php

declare(strict_types=1);

/**
 * Endpoint public local d'exposition des mesures météo (`/api/live.php` ou `/api/live`).
 *
 * Conçu pour l'intégration simple dans une autre application locale (Home Assistant, Jeedom,
 * Domoticz, Node-RED, dashboard personnel, script Python / JS, ESP32...).
 *
 * Paramètres GET optionnels :
 * - `?fields=temperature,humidity,pressure` : ne retourne que les capteurs demandés (accepte aussi les alias courts `temp,hum,pres,wind,gust,dir,rain,dew,in_temp,in_hum,uv,solar`).
 * - `?flat=1`     : retourne un objet JSON plat à un seul niveau (idéal pour les parseurs simples).
 * - `?history=N`  : inclut les N derniers relevés chronologiques (`1` à `1440`).
 * - `?pretty=1`   : formate le JSON avec indentation pour une lecture humaine.
 * - `?token=...`  : requis uniquement si `API_READ_TOKEN` est défini dans `src/config.php` (accepte aussi l'en-tête `X-API-Key` ou `Authorization: Bearer ...`).
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../db.php';

// En-têtes CORS permissifs pour autoriser les appels fetch() depuis n'importe quelle webapp locale
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
if (isset($_GET['pretty']) && $_GET['pretty'] !== '0' && $_GET['pretty'] !== 'false') {
    $jsonFlags |= JSON_PRETTY_PRINT;
}

/**
 * Envoie la réponse JSON et termine immédiatement l'exécution.
 *
 * @param array<string, mixed> $payload
 */
function repondreJsonLive(int $status, array $payload, int $flags): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, $flags);
    exit;
}

if ($method !== 'GET' && $method !== 'HEAD') {
    repondreJsonLive(405, [
        'ok'    => false,
        'error' => 'Méthode non autorisée. Utilisez HTTP GET.',
    ], $jsonFlags);
}

// Vérification optionnelle d'un jeton de lecture si API_READ_TOKEN est configuré
$expectedToken = (string) API_READ_TOKEN;
if ($expectedToken !== '') {
    $providedToken = '';
    if (isset($_GET['token']) && is_scalar($_GET['token'])) {
        $providedToken = (string) $_GET['token'];
    } elseif (!empty($_SERVER['HTTP_X_API_KEY'])) {
        $providedToken = trim((string) $_SERVER['HTTP_X_API_KEY']);
    } elseif (!empty($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/^Bearer\s+(.+)$/i', (string) $_SERVER['HTTP_AUTHORIZATION'], $m) === 1) {
        $providedToken = trim($m[1]);
    }

    if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        repondreJsonLive(401, [
            'ok'    => false,
            'error' => 'Jeton de lecture manquant ou invalide.',
        ], $jsonFlags);
    }
}

/**
 * Convertit un angle en degrés (0–360) en point cardinal français sur 16 secteurs.
 */
function degresVersCardinalFr(?int $deg): ?string
{
    if ($deg === null) {
        return null;
    }
    $secteurs = ['N', 'NNE', 'NE', 'ENE', 'E', 'ESE', 'SE', 'SSE', 'S', 'SSO', 'SO', 'OSO', 'O', 'ONO', 'NO', 'NNO'];
    $norm = fmod(((float) $deg) + 360.0, 360.0);
    $idx = ((int) round($norm / 22.5)) % 16;
    return $secteurs[$idx];
}

try {
    $pdo = ouvrirBaseDeDonnees();
} catch (Throwable) {
    repondreJsonLive(500, [
        'ok'    => false,
        'error' => 'Impossible d\'accéder à la base SQLite.',
    ], $jsonFlags);
}

$now = time();
$todayDate = date('Y-m-d', $now);

$lastStmt = $pdo->query('SELECT * FROM readings ORDER BY timestamp DESC LIMIT 1');
$lastRow = $lastStmt ? $lastStmt->fetch() : false;

if (!is_array($lastRow)) {
    repondreJsonLive(200, [
        'ok'      => true,
        'has_data'=> false,
        'station' => [
            'id'          => (string) STATION_ID,
            'name'        => STATION_NAME,
            'timezone'    => TIMEZONE,
            'online'      => false,
            'age_seconds' => null,
            'updated_at'  => null,
            'updated_iso' => null,
        ],
        'values'  => null,
        'daily'   => null,
        'units'   => [
            'temperature'     => '°C',
            'humidity'        => '%',
            'pressure'        => 'hPa',
            'wind'            => 'km/h',
            'wind_dir'        => '°',
            'rain'            => 'mm',
            'rain_rate'       => 'mm/h',
            'solar_radiation' => 'W/m²',
        ],
    ], $jsonFlags);
}

$lastTs = (int) $lastRow['timestamp'];
$ageSec = max(0, $now - $lastTs);
$isOnline = $ageSec <= STALE_THRESHOLD_SECONDS;

// Moyenne glissante du vent sur 10 minutes
$avgStmt = $pdo->prepare('SELECT AVG(wind) FROM readings WHERE timestamp >= :cutoff AND wind IS NOT NULL');
$avgStmt->execute([':cutoff' => $lastTs - 600]);
$avgWindRaw = $avgStmt->fetchColumn();
$windAvg10m = ($avgWindRaw !== false && $avgWindRaw !== null)
    ? round((float) $avgWindRaw, 1)
    : ($lastRow['wind'] !== null ? (float) $lastRow['wind'] : null);

$temp = $lastRow['temp'] !== null ? (float) $lastRow['temp'] : null;
$chill = $lastRow['chill'] !== null ? (float) $lastRow['chill'] : null;
$heat = $lastRow['heat'] !== null ? (float) $lastRow['heat'] : null;
$feelsLike = ($temp !== null && $temp >= 26.7 && $heat !== null)
    ? $heat
    : ($chill ?? $temp);
$windDir = $lastRow['dir'] !== null ? (int) $lastRow['dir'] : null;

$allValues = [
    'temperature'        => $temp,
    'feels_like'         => $feelsLike,
    'dew_point'          => $lastRow['dew'] !== null ? (float) $lastRow['dew'] : null,
    'heat_index'         => $heat,
    'humidity'           => $lastRow['hum'] !== null ? (float) $lastRow['hum'] : null,
    'pressure'           => $lastRow['pres'] !== null ? (float) $lastRow['pres'] : null,
    'wind_speed'         => $lastRow['wind'] !== null ? (float) $lastRow['wind'] : null,
    'wind_avg_10m'       => $windAvg10m,
    'wind_gust'          => $lastRow['gust'] !== null ? (float) $lastRow['gust'] : null,
    'wind_dir'           => $windDir,
    'wind_cardinal'      => degresVersCardinalFr($windDir),
    'rain_rate'          => $lastRow['rain_rate'] !== null ? (float) $lastRow['rain_rate'] : null,
    'rain_daily'         => $lastRow['rain_daily'] !== null ? (float) $lastRow['rain_daily'] : null,
    'indoor_temperature' => $lastRow['indoor_temp'] !== null ? (float) $lastRow['indoor_temp'] : null,
    'indoor_humidity'    => $lastRow['indoor_hum'] !== null ? (float) $lastRow['indoor_hum'] : null,
    'indoor_dew_point'   => $lastRow['indoor_dew'] !== null ? (float) $lastRow['indoor_dew'] : null,
    'uv_index'           => $lastRow['uv'] !== null ? (float) $lastRow['uv'] : null,
    'solar_radiation'    => $lastRow['solar'] !== null ? (float) $lastRow['solar'] : null,
    'evapotranspiration' => $lastRow['et'] !== null ? (float) $lastRow['et'] : null,
];

// Filtrage optionnel des champs via ?fields=temperature,humidity,...
$fieldAliases = [
    'temp'        => 'temperature',
    'feels'       => 'feels_like',
    'chill'       => 'feels_like',
    'dew'         => 'dew_point',
    'heat'        => 'heat_index',
    'hum'         => 'humidity',
    'pres'        => 'pressure',
    'wind'        => 'wind_speed',
    'wind_avg'    => 'wind_avg_10m',
    'gust'        => 'wind_gust',
    'dir'         => 'wind_dir',
    'cardinal'    => 'wind_cardinal',
    'rain'        => 'rain_daily',
    'rate'        => 'rain_rate',
    'in_temp'     => 'indoor_temperature',
    'indoor_temp' => 'indoor_temperature',
    'in_hum'      => 'indoor_humidity',
    'indoor_hum'  => 'indoor_humidity',
    'in_dew'      => 'indoor_dew_point',
    'uv'          => 'uv_index',
    'solar'       => 'solar_radiation',
    'et'          => 'evapotranspiration',
];

$selectedValues = $allValues;
if (isset($_GET['fields']) && is_string($_GET['fields']) && trim($_GET['fields']) !== '') {
    $requestedFields = array_filter(array_map('trim', explode(',', strtolower($_GET['fields']))));
    $filtered = [];
    foreach ($requestedFields as $rf) {
        $canonical = $fieldAliases[$rf] ?? $rf;
        if (array_key_exists($canonical, $allValues)) {
            $filtered[$canonical] = $allValues[$canonical];
        }
    }
    $selectedValues = $filtered;
}

// Extrêmes du jour en cours depuis `daily_stats`
$dayStmt = $pdo->prepare('SELECT * FROM daily_stats WHERE date_local = :d LIMIT 1');
$dayStmt->execute([':d' => $todayDate]);
$dayRow = $dayStmt->fetch();

$daily = is_array($dayRow) ? [
    'date'          => $todayDate,
    'temp_min'      => $dayRow['temp_min'] !== null ? (float) $dayRow['temp_min'] : null,
    'temp_min_time' => $dayRow['temp_min_time'],
    'temp_max'      => $dayRow['temp_max'] !== null ? (float) $dayRow['temp_max'] : null,
    'temp_max_time' => $dayRow['temp_max_time'],
    'hum_min'       => $dayRow['hum_min'] !== null ? (float) $dayRow['hum_min'] : null,
    'hum_max'       => $dayRow['hum_max'] !== null ? (float) $dayRow['hum_max'] : null,
    'pres_min'      => $dayRow['pres_min'] !== null ? (float) $dayRow['pres_min'] : null,
    'pres_max'      => $dayRow['pres_max'] !== null ? (float) $dayRow['pres_max'] : null,
    'wind_max'      => $dayRow['wind_max'] !== null ? (float) $dayRow['wind_max'] : null,
    'gust_max'      => $dayRow['gust_max'] !== null ? (float) $dayRow['gust_max'] : null,
    'gust_max_time' => $dayRow['gust_max_time'],
    'rain_total'    => $dayRow['rain_total'] !== null ? (float) $dayRow['rain_total'] : null,
    'uv_max'        => $dayRow['uv_max'] !== null ? (float) $dayRow['uv_max'] : null,
    'solar_max'     => $dayRow['solar_max'] !== null ? (float) $dayRow['solar_max'] : null,
] : null;

// Mode plat (?flat=1) : objet JSON à un seul niveau pour intégrations domotiques/IoT simplifiées
$isFlat = isset($_GET['flat']) && $_GET['flat'] !== '0' && $_GET['flat'] !== 'false';
if ($isFlat) {
    $flatPayload = array_merge(
        ['ok' => true, 'online' => $isOnline, 'age_seconds' => $ageSec, 'updated_at' => $lastTs, 'updated_iso' => date('c', $lastTs)],
        $selectedValues
    );
    if (!isset($_GET['fields']) && $daily !== null) {
        $flatPayload['temp_min_today'] = $daily['temp_min'];
        $flatPayload['temp_max_today'] = $daily['temp_max'];
    }
    repondreJsonLive(200, $flatPayload, $jsonFlags);
}

$response = [
    'ok'       => true,
    'has_data' => true,
    'station'  => [
        'id'          => (string) ($lastRow['station_id'] ?? STATION_ID),
        'name'        => STATION_NAME,
        'timezone'    => TIMEZONE,
        'online'      => $isOnline,
        'age_seconds' => $ageSec,
        'updated_at'  => $lastTs,
        'updated_iso' => date('c', $lastTs),
    ],
    'values'   => $selectedValues,
    'daily'    => $daily,
    'units'    => [
        'temperature'     => '°C',
        'humidity'        => '%',
        'pressure'        => 'hPa',
        'wind'            => 'km/h',
        'wind_dir'        => '°',
        'rain'            => 'mm',
        'rain_rate'       => 'mm/h',
        'solar_radiation' => 'W/m²',
    ],
];

// Historique récent optionnel (?history=N)
if (isset($_GET['history']) && is_numeric($_GET['history'])) {
    $limit = max(1, min(1440, (int) $_GET['history']));
    $histStmt = $pdo->prepare(
        'SELECT timestamp, temp AS temperature, hum AS humidity, pres AS pressure,
                wind AS wind_speed, gust AS wind_gust, dir AS wind_dir,
                rain_daily, dew AS dew_point, indoor_temp AS indoor_temperature,
                indoor_hum AS indoor_humidity, uv AS uv_index, solar AS solar_radiation
         FROM readings
         ORDER BY timestamp DESC
         LIMIT :lim'
    );
    $histStmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $histStmt->execute();
    $histRows = array_reverse($histStmt->fetchAll());

    $historyOut = [];
    foreach ($histRows as $hr) {
        $ts = (int) $hr['timestamp'];
        $historyOut[] = [
            'timestamp'          => $ts,
            'iso_time'           => date('c', $ts),
            'temperature'        => $hr['temperature'] !== null ? (float) $hr['temperature'] : null,
            'humidity'           => $hr['humidity'] !== null ? (float) $hr['humidity'] : null,
            'pressure'           => $hr['pressure'] !== null ? (float) $hr['pressure'] : null,
            'wind_speed'         => $hr['wind_speed'] !== null ? (float) $hr['wind_speed'] : null,
            'wind_gust'          => $hr['wind_gust'] !== null ? (float) $hr['wind_gust'] : null,
            'wind_dir'           => $hr['wind_dir'] !== null ? (int) $hr['wind_dir'] : null,
            'rain_daily'         => $hr['rain_daily'] !== null ? (float) $hr['rain_daily'] : null,
            'dew_point'          => $hr['dew_point'] !== null ? (float) $hr['dew_point'] : null,
            'indoor_temperature' => $hr['indoor_temperature'] !== null ? (float) $hr['indoor_temperature'] : null,
            'indoor_humidity'    => $hr['indoor_humidity'] !== null ? (float) $hr['indoor_humidity'] : null,
            'uv_index'           => $hr['uv_index'] !== null ? (float) $hr['uv_index'] : null,
            'solar_radiation'    => $hr['solar_radiation'] !== null ? (float) $hr['solar_radiation'] : null,
        ];
    }
    $response['history'] = $historyOut;
}

repondreJsonLive(200, $response, $jsonFlags);

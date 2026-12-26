<?php

declare(strict_types=1);

/**
 * Endpoint d'ingestion météo pour station Bresser via WSLink (protocoles WSLink natif & Wunderground GET/POST)
 * et compatibilité optionnelle Ecowitt (POST), avec stockage transactionnel dans SQLite 3.
 *
 * Répond systématiquement HTTP 200 avec le corps exact "success" en cas de requête valide.
 */

// Continuer l'exécution même si la station Bresser ferme la socket TCP immédiatement après l'envoi
ignore_user_abort(true);

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../db.php';

/**
 * Enregistre dans la table SQLite `meta` le diagnostic de la dernière requête reçue (sans aucun secret).
 *
 * @param array<string, mixed> $payload
 */
function enregistrerDiagnosticSqlite(?PDO $pdo, int $httpCode, string $message, array $payload): void
{
    try {
        $db = $pdo ?? ouvrirBaseDeDonnees();
    } catch (Throwable) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    $protocolDetected = 'Inconnu';
    if (isset($payload['wsid']) || isset($payload['t1tem']) || isset($payload['rbar'])) {
        $protocolDetected = 'WSLink natif';
    } elseif (isset($payload['tempf']) || isset($payload['baromin']) || isset($payload['ID'])) {
        $protocolDetected = 'Wunderground / PWS';
    } elseif (isset($payload['PASSKEY']) || isset($payload['baromrelin'])) {
        $protocolDetected = 'Ecowitt';
    }

    $keys = array_slice(
        array_map(static fn($k): string => substr((string) $k, 0, 32), array_keys($payload)),
        0,
        45
    );

    $now = time();
    $diag = [
        'timestamp'     => $now,
        'date'          => date('Y-m-d', $now),
        'time'          => date('H:i:s', $now),
        'method'        => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'scheme'        => $isHttps ? 'HTTPS' : 'HTTP',
        'uri_path'      => (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/api/meteo.php', PHP_URL_PATH) ?: '/api/meteo.php'),
        'remote_ip'     => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''),
        'http_code'     => $httpCode,
        'status'        => $message,
        'protocol'      => $protocolDetected,
        'received_keys' => $keys,
    ];

    try {
        ecrireMeta($db, 'last_diagnostic', (string) json_encode($diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    } catch (Throwable) {
        // Ne jamais interrompre la réponse en cas d'erreur annexe de diagnostic
    }
}

// Vérification de la méthode HTTP
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    enregistrerDiagnosticSqlite(null, 405, 'Méthode HTTP non autorisée : ' . $method, []);
    http_response_code(405);
    header('Allow: GET, POST');
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Méthode non autorisée';
    exit;
}

// Fusion des paramètres GET, POST et éventuel corps brut
$jsonBody = [];
if ($method === 'POST' && $_POST === []) {
    $rawInput = @file_get_contents('php://input');
    if (is_string($rawInput) && $rawInput !== '') {
        $decodedInput = json_decode($rawInput, true);
        if (is_array($decodedInput)) {
            $jsonBody = $decodedInput;
        } else {
            parse_str($rawInput, $parsedForm);
            if (is_array($parsedForm)) {
                $jsonBody = $parsedForm;
            }
        }
    }
}
$payload = array_merge($jsonBody, $_POST, $_GET);

// Extraction du jeton d'authentification ("Touche de station" : PASSWORD, wspw, token ou PASSKEY)
$providedToken = '';
foreach (['PASSWORD', 'wspw', 'token', 'password', 'PASSKEY', 'passkey'] as $authKey) {
    if (isset($payload[$authKey]) && is_scalar($payload[$authKey]) && (string) $payload[$authKey] !== '') {
        $providedToken = (string) $payload[$authKey];
        break;
    }
}

// Extraction de l'identifiant de station s'il est transmis (ID Wunderground ou wsid WSLink)
$providedStationId = null;
foreach (['ID', 'wsid'] as $idKey) {
    if (isset($payload[$idKey]) && is_scalar($payload[$idKey]) && (string) $payload[$idKey] !== '') {
        $providedStationId = (string) $payload[$idKey];
        break;
    }
}

// Validation de l'identifiant de station s'il est présent dans la requête
if (
    defined('STATION_ID')
    && (string) STATION_ID !== ''
    && $providedStationId !== null
    && !hash_equals((string) STATION_ID, $providedStationId)
) {
    enregistrerDiagnosticSqlite(
        null,
        403,
        'Refusé : ID de la station incorrect (reçu "' . substr($providedStationId, 0, 16) . '", attendu "' . STATION_ID . '")',
        $payload
    );
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Accès refusé';
    exit;
}

// Validation en temps constant de la clé secrète contre les attaques temporelles
if ($providedToken === '' || !hash_equals((string) SECRET_KEY, $providedToken)) {
    enregistrerDiagnosticSqlite(
        null,
        403,
        $providedToken === '' ? 'Refusé : Touche de station (clé) absente' : 'Refusé : Touche de station (clé) incorrecte',
        $payload
    );
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Accès refusé';
    exit;
}

/**
 * Extrait une valeur numérique flottante valide parmi une liste de clés possibles.
 *
 * @param array<string, mixed> $source
 * @param list<string>         $keys
 */
function extraireFlottant(array $source, array $keys, float $min = -500.0, float $max = 10000.0): ?float
{
    foreach ($keys as $key) {
        if (!isset($source[$key]) || !is_scalar($source[$key])) {
            continue;
        }
        $raw = trim((string) $source[$key]);
        if ($raw === '' || !is_numeric($raw)) {
            continue;
        }
        $value = (float) $raw;
        if (!is_finite($value) || $value < $min || $value > $max) {
            continue;
        }
        return $value;
    }
    return null;
}

function fahrenheitVersCelsius(float $fahrenheit): float
{
    return round(($fahrenheit - 32.0) * 5.0 / 9.0, 1);
}

function inHgVersHpa(float $inHg): float
{
    return round($inHg * 33.8638866667, 1);
}

function mphVersKmh(float $mph): float
{
    return round($mph * 1.609344, 1);
}

function poucesVersMm(float $inches): float
{
    return round($inches * 25.4, 2);
}

function calculerPointDeRosee(?float $tempC, ?float $humidity): ?float
{
    if ($tempC === null || $humidity === null || $humidity <= 0.0) {
        return null;
    }
    $alpha = ((17.27 * $tempC) / (237.7 + $tempC)) + log($humidity / 100.0);
    return round((237.7 * $alpha) / (17.27 - $alpha), 1);
}

function calculerRefroidissementEolien(?float $tempC, ?float $windKmh): ?float
{
    if ($tempC === null) {
        return null;
    }
    if ($tempC > 10.0 || $windKmh === null || $windKmh <= 4.8) {
        return $tempC;
    }
    $v16 = pow($windKmh, 0.16);
    return round(13.12 + (0.6215 * $tempC) - (11.37 * $v16) + (0.3965 * $tempC * $v16), 1);
}

function calculerIndiceChaleur(?float $tempC, ?float $humidity): ?float
{
    if ($tempC === null || $humidity === null || $tempC < 26.7 || $humidity < 40.0) {
        return null;
    }
    $tF = ($tempC * 9.0 / 5.0) + 32.0;
    $rh = $humidity;
    $hiF = -42.379
        + (2.04901523 * $tF)
        + (10.14333127 * $rh)
        - (0.22475541 * $tF * $rh)
        - (0.00683783 * $tF * $tF)
        - (0.05481717 * $rh * $rh)
        + (0.00122874 * $tF * $tF * $rh)
        + (0.00085282 * $tF * $rh * $rh)
        - (0.00000199 * $tF * $tF * $rh * $rh);

    return fahrenheitVersCelsius($hiF);
}

/**
 * Met à jour les bornes min / max d'une métrique dans le tableau journalier.
 *
 * @param array<string, mixed> $stats
 */
function majMinMax(array &$stats, string $prefix, ?float $val, ?string $hm = null): void
{
    if ($val === null) {
        return;
    }
    $minKey = $prefix . '_min';
    $maxKey = $prefix . '_max';
    if (!isset($stats[$minKey]) || $stats[$minKey] === null || $val < (float) $stats[$minKey]) {
        $stats[$minKey] = $val;
        if ($hm !== null && array_key_exists($prefix . '_min_time', $stats)) {
            $stats[$prefix . '_min_time'] = $hm;
        }
    }
    if (!isset($stats[$maxKey]) || $stats[$maxKey] === null || $val > (float) $stats[$maxKey]) {
        $stats[$maxKey] = $val;
        if ($hm !== null && array_key_exists($prefix . '_max_time', $stats)) {
            $stats[$prefix . '_max_time'] = $hm;
        }
    }
}

try {
    $pdo = ouvrirBaseDeDonnees();
} catch (Throwable) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Erreur base de données';
    exit;
}

// --- Extraction et conversion des mesures en unités métriques ---
$wslinkOutdoorConnected = !isset($payload['t1cn']) || (string) $payload['t1cn'] === '1';

$tempF = extraireFlottant($payload, ['tempf'], -130.0, 160.0);
if ($tempF !== null) {
    $tempC = fahrenheitVersCelsius($tempF);
} elseif (($rawTempC = extraireFlottant($payload, $wslinkOutdoorConnected ? ['tempc', 't1tem'] : ['tempc'], -90.0, 70.0)) !== null) {
    $tempC = round($rawTempC, 1);
} else {
    $tempC = null;
}

$humRaw = extraireFlottant($payload, $wslinkOutdoorConnected ? ['humidity', 't1hum'] : ['humidity'], 0.0, 100.0);
$humidity = $humRaw !== null ? round($humRaw, 1) : null;

$dewF = extraireFlottant($payload, ['dewptf'], -130.0, 160.0);
if ($dewF !== null) {
    $dewC = fahrenheitVersCelsius($dewF);
} elseif (($rawDewC = extraireFlottant($payload, $wslinkOutdoorConnected ? ['dewptc', 't1dew'] : ['dewptc'], -90.0, 70.0)) !== null) {
    $dewC = round($rawDewC, 1);
} else {
    $dewC = calculerPointDeRosee($tempC, $humidity);
}

$baroIn = extraireFlottant($payload, ['baromin', 'baromrelin', 'baromabsin'], 15.0, 36.0);
$pressureHpa = $baroIn !== null
    ? inHgVersHpa($baroIn)
    : (($rawHpa = extraireFlottant($payload, ['baromhpa', 'rbar'], 500.0, 1150.0)) !== null ? round($rawHpa, 1) : null);

$windMph = extraireFlottant($payload, ['windspeedmph'], 0.0, 300.0);
if ($windMph !== null) {
    $windKmh = mphVersKmh($windMph);
} elseif ($wslinkOutdoorConnected && ($windMs = extraireFlottant($payload, ['t1ws'], 0.0, 150.0)) !== null) {
    $windKmh = round($windMs * 3.6, 1);
} elseif (($rawWindKmh = extraireFlottant($payload, ['windspeedkmh'], 0.0, 500.0)) !== null) {
    $windKmh = round($rawWindKmh, 1);
} else {
    $windKmh = null;
}

$gustMph = extraireFlottant($payload, ['windgustmph'], 0.0, 350.0);
if ($gustMph !== null) {
    $gustKmh = mphVersKmh($gustMph);
} elseif ($wslinkOutdoorConnected && ($gustMs = extraireFlottant($payload, ['t1wgust'], 0.0, 180.0)) !== null) {
    $gustKmh = round($gustMs * 3.6, 1);
} elseif (($rawGustKmh = extraireFlottant($payload, ['windgustkmh'], 0.0, 550.0)) !== null) {
    $gustKmh = round($rawGustKmh, 1);
} else {
    $gustKmh = null;
}

$dirRaw = extraireFlottant($payload, $wslinkOutdoorConnected ? ['winddir', 't1wdir'] : ['winddir'], 0.0, 360.0);
$windDir = $dirRaw !== null ? (((int) round($dirRaw)) % 360) : null;

$chillF = extraireFlottant($payload, ['windchillf'], -130.0, 160.0);
if ($chillF !== null) {
    $chillC = fahrenheitVersCelsius($chillF);
} elseif ($wslinkOutdoorConnected && ($rawChillC = extraireFlottant($payload, ['t1chill'], -90.0, 70.0)) !== null) {
    $chillC = round($rawChillC, 1);
} else {
    $chillC = calculerRefroidissementEolien($tempC, $windKmh);
}

$heatC = null;
if ($tempC !== null && $tempC >= 26.7) {
    if ($wslinkOutdoorConnected && ($rawHeatC = extraireFlottant($payload, ['t1heat'], 20.0, 90.0)) !== null) {
        $heatC = round($rawHeatC, 1);
    } else {
        $heatC = calculerIndiceChaleur($tempC, $humidity);
    }
}

$dailyRainIn = extraireFlottant($payload, ['dailyrainin'], 0.0, 200.0);
$dailyRainMm = $dailyRainIn !== null
    ? poucesVersMm($dailyRainIn)
    : (($rawDailyMm = extraireFlottant($payload, $wslinkOutdoorConnected ? ['dailyrainmm', 't1raindy'] : ['dailyrainmm'], 0.0, 5000.0)) !== null ? round($rawDailyMm, 2) : null);

$rainRateIn = extraireFlottant($payload, ['rainin', 'rainratein', 'hourlyrainin'], 0.0, 100.0);
$rainRateMm = $rainRateIn !== null
    ? poucesVersMm($rainRateIn)
    : (($rawRateMm = extraireFlottant($payload, $wslinkOutdoorConnected ? ['rainmm', 't1rainra'] : ['rainmm'], 0.0, 2500.0)) !== null ? round($rawRateMm, 2) : null);

$inTempF = extraireFlottant($payload, ['indoortempf', 'tempinf'], -50.0, 150.0);
$indoorTempC = $inTempF !== null
    ? fahrenheitVersCelsius($inTempF)
    : (($rawInTempC = extraireFlottant($payload, ['intem'], -50.0, 70.0)) !== null ? round($rawInTempC, 1) : null);

$inHumRaw = extraireFlottant($payload, ['indoorhumidity', 'humidityin', 'inhum'], 0.0, 100.0);
$indoorHumidity = $inHumRaw !== null ? round($inHumRaw, 1) : null;

$indoorDewC = calculerPointDeRosee($indoorTempC, $indoorHumidity);
$indoorHeatC = calculerIndiceChaleur($indoorTempC, $indoorHumidity);

$uvRaw = extraireFlottant($payload, $wslinkOutdoorConnected ? ['UV', 'uv', 't1uvi'] : ['UV', 'uv'], 0.0, 25.0);
$uvIndex = $uvRaw !== null ? round($uvRaw, 1) : null;

$solarRaw = extraireFlottant($payload, $wslinkOutdoorConnected ? ['solarradiation', 'solar_radiation', 't1solrad'] : ['solarradiation', 'solar_radiation'], 0.0, 2500.0);
$solarWm2 = $solarRaw !== null ? round($solarRaw, 1) : null;

$etIn = extraireFlottant($payload, ['dailyetin', 'etin'], 0.0, 50.0);
$etMm = $etIn !== null
    ? poucesVersMm($etIn)
    : (($rawEtMm = extraireFlottant($payload, ['et', 'etmm'], 0.0, 500.0)) !== null ? round($rawEtMm, 2) : null);

$stationId = null;
if ($providedStationId !== null) {
    $stationId = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $providedStationId) ?? '', 0, 64);
}

try {
    // Transaction immédiate SQLite garantissant le throttling atomique et la cohérence des tables
    $pdo->exec('BEGIN IMMEDIATE');

    $now = time();
    $lastTsRaw = $pdo->query('SELECT timestamp FROM readings ORDER BY timestamp DESC LIMIT 1')->fetchColumn();
    $previousTimestamp = $lastTsRaw !== false ? (int) $lastTsRaw : null;

    // Throttling minimal si deux requêtes arrivent dans la même seconde
    if ($previousTimestamp !== null && ($now - $previousTimestamp) < THROTTLE_SECONDS) {
        $pdo->exec('ROLLBACK');
        http_response_code(200);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'success';
        exit;
    }

    $dateStr = date('Y-m-d', $now);
    $hmStr = date('H:i', $now);

    // 1. Insertion du relevé dans la table `readings`
    $insReading = $pdo->prepare(<<<'SQL'
        INSERT OR REPLACE INTO readings (
            timestamp, date_local, station_id, temp, hum, pres,
            wind, gust, dir, rain_daily, rain_rate, dew, chill, heat,
            indoor_temp, indoor_hum, indoor_dew, indoor_heat, uv, solar, et
        ) VALUES (
            :timestamp, :date_local, :station_id, :temp, :hum, :pres,
            :wind, :gust, :dir, :rain_daily, :rain_rate, :dew, :chill, :heat,
            :indoor_temp, :indoor_hum, :indoor_dew, :indoor_heat, :uv, :solar, :et
        )
    SQL);

    $insReading->execute([
        ':timestamp'   => $now,
        ':date_local'  => $dateStr,
        ':station_id'  => $stationId,
        ':temp'        => $tempC,
        ':hum'         => $humidity,
        ':pres'        => $pressureHpa,
        ':wind'        => $windKmh,
        ':gust'        => $gustKmh,
        ':dir'         => $windDir,
        ':rain_daily'  => $dailyRainMm,
        ':rain_rate'   => $rainRateMm,
        ':dew'         => $dewC,
        ':chill'       => $chillC,
        ':heat'        => $heatC,
        ':indoor_temp' => $indoorTempC,
        ':indoor_hum'  => $indoorHumidity,
        ':indoor_dew'  => $indoorDewC,
        ':indoor_heat' => $indoorHeatC,
        ':uv'          => $uvIndex,
        ':solar'       => $solarWm2,
        ':et'          => $etMm,
    ]);

    // Moyenne glissante du vent sur 10 minutes directement depuis SQLite
    $avgStmt = $pdo->prepare('SELECT AVG(wind) FROM readings WHERE timestamp >= :cutoff AND wind IS NOT NULL');
    $avgStmt->execute([':cutoff' => $now - 600]);
    $avgVal = $avgStmt->fetchColumn();
    $windAvgKmh = ($avgVal !== false && $avgVal !== null) ? round((float) $avgVal, 1) : $windKmh;

    // 2. Mise à jour incrémentale de `daily_stats` pour la journée en cours
    $statStmt = $pdo->prepare('SELECT * FROM daily_stats WHERE date_local = :d LIMIT 1');
    $statStmt->execute([':d' => $dateStr]);
    $existingDay = $statStmt->fetch();

    $dayStats = is_array($existingDay) ? $existingDay : [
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
        'samples_count' => 0,
        'updated_at'    => $now,
    ];

    majMinMax($dayStats, 'temp', $tempC, $hmStr);
    if ($tempC !== null) {
        $dayStats['temp_sum'] = round(((float) $dayStats['temp_sum']) + $tempC, 2);
        $dayStats['temp_cnt'] = ((int) $dayStats['temp_cnt']) + 1;
    }

    majMinMax($dayStats, 'hum', $humidity);
    if ($humidity !== null) {
        $dayStats['hum_sum'] = round(((float) $dayStats['hum_sum']) + $humidity, 2);
        $dayStats['hum_cnt'] = ((int) $dayStats['hum_cnt']) + 1;
    }

    majMinMax($dayStats, 'pres', $pressureHpa);
    if ($pressureHpa !== null) {
        $dayStats['pres_sum'] = round(((float) $dayStats['pres_sum']) + $pressureHpa, 2);
        $dayStats['pres_cnt'] = ((int) $dayStats['pres_cnt']) + 1;
    }

    majMinMax($dayStats, 'dew', $dewC);
    majMinMax($dayStats, 'chill', $chillC);
    majMinMax($dayStats, 'heat', $heatC);
    majMinMax($dayStats, 'in_temp', $indoorTempC);
    majMinMax($dayStats, 'in_hum', $indoorHumidity);
    majMinMax($dayStats, 'in_dew', $indoorDewC);
    majMinMax($dayStats, 'in_heat', $indoorHeatC);

    if ($windKmh !== null) {
        if ($dayStats['wind_max'] === null || $windKmh > (float) $dayStats['wind_max']) {
            $dayStats['wind_max'] = $windKmh;
        }
        $dayStats['wind_sum'] = round(((float) $dayStats['wind_sum']) + $windKmh, 2);
        $dayStats['wind_cnt'] = ((int) $dayStats['wind_cnt']) + 1;
    }

    if ($windAvgKmh !== null && ($dayStats['wind_avg_max'] === null || $windAvgKmh > (float) $dayStats['wind_avg_max'])) {
        $dayStats['wind_avg_max'] = $windAvgKmh;
    }

    $effectiveGust = $gustKmh ?? $windKmh;
    if ($effectiveGust !== null && ($dayStats['gust_max'] === null || $effectiveGust > (float) $dayStats['gust_max'])) {
        $dayStats['gust_max'] = $effectiveGust;
        $dayStats['gust_max_time'] = $hmStr;
    }

    if ($dailyRainMm !== null) {
        $dayStats['rain_total'] = round(max((float) $dayStats['rain_total'], $dailyRainMm), 2);
    }

    if ($rainRateMm !== null) {
        $dayStats['rain_rate_max'] = round(max((float) $dayStats['rain_rate_max'], $rainRateMm), 2);
    }

    if ($solarWm2 !== null) {
        if ($dayStats['solar_max'] === null || $solarWm2 > (float) $dayStats['solar_max']) {
            $dayStats['solar_max'] = $solarWm2;
        }
        if ($solarWm2 >= 120.0 && $previousTimestamp !== null && date('Y-m-d', $previousTimestamp) === $dateStr) {
            $dtSec = max(0, min(900, $now - $previousTimestamp));
            $dayStats['sun_hours'] = round(((float) $dayStats['sun_hours']) + ($dtSec / 3600.0), 2);
        }
    }

    if ($uvIndex !== null && ($dayStats['uv_max'] === null || $uvIndex > (float) $dayStats['uv_max'])) {
        $dayStats['uv_max'] = $uvIndex;
    }

    if ($etMm !== null) {
        $prevEt = $dayStats['et_total'] !== null ? (float) $dayStats['et_total'] : 0.0;
        $dayStats['et_total'] = round(max($prevEt, $etMm), 2);
    }

    $dayStats['samples_count'] = ((int) $dayStats['samples_count']) + 1;
    $dayStats['updated_at'] = $now;

    $upsertDay = $pdo->prepare(<<<'SQL'
        INSERT OR REPLACE INTO daily_stats (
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

    $params = [];
    foreach ($dayStats as $k => $v) {
        $params[':' . $k] = $v;
    }
    $upsertDay->execute($params);

    // 3. Purge périodique de rétention (une seule fois par jour)
    if (RETENTION_DAYS > 0 && lireMeta($pdo, 'last_purge_date') !== $dateStr) {
        $cutoffDate = (new DateTimeImmutable('today'))
            ->sub(new DateInterval('P' . RETENTION_DAYS . 'D'))
            ->format('Y-m-d');
        $delReadings = $pdo->prepare('DELETE FROM readings WHERE date_local < :c');
        $delReadings->execute([':c' => $cutoffDate]);
        $delDaily = $pdo->prepare('DELETE FROM daily_stats WHERE date_local < :c');
        $delDaily->execute([':c' => $cutoffDate]);
        ecrireMeta($pdo, 'last_purge_date', $dateStr);
    }

    $pdo->exec('COMMIT');
    enregistrerDiagnosticSqlite($pdo, 200, 'Relevé reçu et enregistré dans SQLite avec succès', $payload);
} catch (Throwable $e) {
    try {
        $pdo->exec('ROLLBACK');
    } catch (Throwable) {
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Erreur interne';
    exit;
}

http_response_code(200);
header('Content-Type: text/plain; charset=UTF-8');
header('Content-Length: 7');
header('Connection: close');
echo 'success';
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    @ob_end_flush();
    @flush();
}

// Sauvegarde automatique quotidienne en arrière-plan des prévisions à 14 jours (Champagne-sur-Seine, 77430)
try {
    require_once __DIR__ . '/../forecast.php';
    synchroniserPrevisions14Jours($pdo, false, 4);
} catch (Throwable) {
}


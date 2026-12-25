<?php

declare(strict_types=1);

/**
 * Endpoint d'ingestion météo pour station Bresser via WSLink (protocole Wunderground GET)
 * et compatibilité optionnelle Ecowitt (POST).
 *
 * Répond systématiquement HTTP 200 avec le corps exact "success" en cas de requête valide.
 */

// Les stations Bresser ferment souvent la connexion TCP dès l'envoi de la requête sans attendre la réponse :
// continuer l'exécution jusqu'au bout pour ne jamais interrompre l'écriture des fichiers JSON.
ignore_user_abort(true);

// Désactiver tout affichage d'erreur dans la réponse HTTP afin de ne jamais polluer la sortie
ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../config.php';

/**
 * Enregistre une trace légère de la dernière requête reçue (sans jamais stocker les mots de passe)
 * afin d'afficher un diagnostic en direct dans l'onglet Aide du dashboard.
 *
 * @param array<string, mixed> $payload
 */
function enregistrerDiagnostic(int $httpCode, string $message, array $payload): void
{
    if (!is_dir(DATA_DIR) && !@mkdir(DATA_DIR, 0775, true) && !is_dir(DATA_DIR)) {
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
        40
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

    @file_put_contents(
        DIAGNOSTIC_FILE,
        json_encode($diag, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        LOCK_EX
    );
}

// Vérification de la méthode HTTP (GET pour Wunderground/WSLink, POST pour WSLink/Ecowitt)
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    enregistrerDiagnostic(405, 'Méthode HTTP non autorisée : ' . $method, []);
    http_response_code(405);
    header('Allow: GET, POST');
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Méthode non autorisée';
    exit;
}

// Fusion des paramètres GET, POST et éventuel corps JSON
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

// Extraction du jeton d'authentification ("Touche de station" : PASSWORD Wunderground, wspw WSLink, token ou PASSKEY Ecowitt)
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
    enregistrerDiagnostic(403, 'Refusé : ID de la station incorrect (reçu "' . substr($providedStationId, 0, 16) . '", attendu "' . STATION_ID . '")', $payload);
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Accès refusé';
    exit;
}

// Validation en temps constant de la clé secrète contre les attaques temporelles
if ($providedToken === '' || !hash_equals((string) SECRET_KEY, $providedToken)) {
    enregistrerDiagnostic(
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
 * Ignore les valeurs absentes, vides, non numériques ou hors bornes physiques (ex: sentinelles -9999).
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

/**
 * Convertit des degrés Fahrenheit en degrés Celsius (arrondi à 1 décimale).
 */
function fahrenheitVersCelsius(float $fahrenheit): float
{
    return round(($fahrenheit - 32.0) * 5.0 / 9.0, 1);
}

/**
 * Convertit des pouces de mercure (inHg) en hectopascals (hPa, arrondi à 1 décimale).
 */
function inHgVersHpa(float $inHg): float
{
    return round($inHg * 33.8638866667, 1);
}

/**
 * Convertit des miles par heure (mph) en kilomètres par heure (km/h, arrondi à 1 décimale).
 */
function mphVersKmh(float $mph): float
{
    return round($mph * 1.609344, 1);
}

/**
 * Convertit des pouces de pluie (in) en millimètres (mm, arrondi à 2 décimales).
 */
function poucesVersMm(float $inches): float
{
    return round($inches * 25.4, 2);
}

/**
 * Nettoie les fichiers historiques journaliers et entrées de résumé dépassant RETENTION_DAYS.
 *
 * @param array<string, array<string, mixed>> $daysSummary
 * @return array<string, array<string, mixed>>
 */
function purgerAnciennesDonnees(array $daysSummary, int $retentionDays): array
{
    if ($retentionDays <= 0) {
        return $daysSummary;
    }

    $cutoffDate = (new DateTimeImmutable('today'))
        ->sub(new DateInterval('P' . $retentionDays . 'D'))
        ->format('Y-m-d');

    // Suppression des fichiers .jsonl trop anciens
    $files = glob(HISTORY_DIR . '/*.jsonl');
    if (is_array($files)) {
        foreach ($files as $filePath) {
            $baseName = basename($filePath, '.jsonl');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $baseName) === 1 && $baseName < $cutoffDate) {
                @unlink($filePath);
            }
        }
    }

    // Purge des anciens résumés journaliers en mémoire
    foreach (array_keys($daysSummary) as $dayKey) {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $dayKey) === 1 && (string) $dayKey < $cutoffDate) {
            unset($daysSummary[$dayKey]);
        }
    }

    return $daysSummary;
}

// Préparation des répertoires de stockage
if (!is_dir(HISTORY_DIR) && !@mkdir(HISTORY_DIR, 0775, true) && !is_dir(HISTORY_DIR)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Erreur de stockage';
    exit;
}

// Verrou global d'ingestion pour garantir l'atomicité du throttling et des mises à jour JSON
$lockHandle = @fopen(INGEST_LOCK_FILE, 'c+');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Erreur de verrouillage';
    exit;
}

try {
    $now = time();

    // Throttling minimal : ignorer proprement si un relevé a déjà été enregistré dans la même seconde
    if (is_file(CURRENT_FILE)) {
        $existingRaw = @file_get_contents(CURRENT_FILE);
        if (is_string($existingRaw) && $existingRaw !== '') {
            $existingCurrent = json_decode($existingRaw, true);
            if (
                is_array($existingCurrent)
                && isset($existingCurrent['timestamp'])
                && is_numeric($existingCurrent['timestamp'])
                && ($now - (int) $existingCurrent['timestamp']) < THROTTLE_SECONDS
            ) {
                http_response_code(200);
                header('Content-Type: text/plain; charset=UTF-8');
                echo 'success';
                exit;
            }
        }
    }

    // --- Extraction et conversion des mesures en unités métriques ---
    // En protocole natif WSLink, t1cn=0 indique que le capteur extérieur (Type 1) est déconnecté
    $wslinkOutdoorConnected = !isset($payload['t1cn']) || (string) $payload['t1cn'] === '1';

    // Température extérieure (°C)
    $tempF = extraireFlottant($payload, ['tempf'], -130.0, 160.0);
    if ($tempF !== null) {
        $tempC = fahrenheitVersCelsius($tempF);
    } elseif (($rawTempC = extraireFlottant($payload, $wslinkOutdoorConnected ? ['tempc', 't1tem'] : ['tempc'], -90.0, 70.0)) !== null) {
        $tempC = round($rawTempC, 1);
    } else {
        $tempC = null;
    }

    // Humidité relative extérieure (%)
    $humRaw = extraireFlottant($payload, $wslinkOutdoorConnected ? ['humidity', 't1hum'] : ['humidity'], 0.0, 100.0);
    $humidity = $humRaw !== null ? round($humRaw, 1) : null;

    // Point de rosée (°C) - utilise dewptf / t1dew si fourni, sinon calcul Magnus-Tetens si temp & hum disponibles
    $dewF = extraireFlottant($payload, ['dewptf'], -130.0, 160.0);
    if ($dewF !== null) {
        $dewC = fahrenheitVersCelsius($dewF);
    } elseif (($rawDewC = extraireFlottant($payload, $wslinkOutdoorConnected ? ['dewptc', 't1dew'] : ['dewptc'], -90.0, 70.0)) !== null) {
        $dewC = round($rawDewC, 1);
    } elseif ($tempC !== null && $humidity !== null && $humidity > 0.0) {
        $alpha = ((17.27 * $tempC) / (237.7 + $tempC)) + log($humidity / 100.0);
        $dewC = round((237.7 * $alpha) / (17.27 - $alpha), 1);
    } else {
        $dewC = null;
    }

    // Pression atmosphérique relative (hPa)
    $baroIn = extraireFlottant($payload, ['baromin', 'baromrelin', 'baromabsin'], 15.0, 36.0);
    $pressureHpa = $baroIn !== null
        ? inHgVersHpa($baroIn)
        : (($rawHpa = extraireFlottant($payload, ['baromhpa', 'rbar'], 500.0, 1150.0)) !== null ? round($rawHpa, 1) : null);

    // Vitesse moyenne du vent (km/h) : mph (Wunderground) ou m/s (t1ws WSLink -> * 3.6)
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

    // Rafales de vent (km/h) : mph (Wunderground) ou m/s (t1wgust WSLink -> * 3.6)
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

    // Direction du vent (0 à 359°)
    $dirRaw = extraireFlottant($payload, $wslinkOutdoorConnected ? ['winddir', 't1wdir'] : ['winddir'], 0.0, 360.0);
    $windDir = $dirRaw !== null ? (((int) round($dirRaw)) % 360) : null;

    // Précipitations cumulées du jour (mm) et taux horaire (mm/h)
    $dailyRainIn = extraireFlottant($payload, ['dailyrainin'], 0.0, 200.0);
    $dailyRainMm = $dailyRainIn !== null
        ? poucesVersMm($dailyRainIn)
        : (($rawDailyMm = extraireFlottant($payload, $wslinkOutdoorConnected ? ['dailyrainmm', 't1raindy'] : ['dailyrainmm'], 0.0, 5000.0)) !== null ? round($rawDailyMm, 2) : null);

    $rainRateIn = extraireFlottant($payload, ['rainin', 'rainratein', 'hourlyrainin'], 0.0, 100.0);
    $rainRateMm = $rainRateIn !== null
        ? poucesVersMm($rainRateIn)
        : (($rawRateMm = extraireFlottant($payload, $wslinkOutdoorConnected ? ['rainmm', 't1rainra'] : ['rainmm'], 0.0, 2500.0)) !== null ? round($rawRateMm, 2) : null);

    // Capteurs complémentaires optionnels (intérieur, UV, rayonnement solaire)
    $inTempF = extraireFlottant($payload, ['indoortempf', 'tempinf'], -50.0, 150.0);
    $indoorTempC = $inTempF !== null
        ? fahrenheitVersCelsius($inTempF)
        : (($rawInTempC = extraireFlottant($payload, ['intem'], -50.0, 70.0)) !== null ? round($rawInTempC, 1) : null);

    $inHumRaw = extraireFlottant($payload, ['indoorhumidity', 'humidityin', 'inhum'], 0.0, 100.0);
    $indoorHumidity = $inHumRaw !== null ? round($inHumRaw, 1) : null;

    $uvRaw = extraireFlottant($payload, $wslinkOutdoorConnected ? ['UV', 'uv', 't1uvi'] : ['UV', 'uv'], 0.0, 25.0);
    $uvIndex = $uvRaw !== null ? round($uvRaw, 1) : null;

    $solarRaw = extraireFlottant($payload, $wslinkOutdoorConnected ? ['solarradiation', 'solar_radiation', 't1solrad'] : ['solarradiation', 'solar_radiation'], 0.0, 2500.0);
    $solarWm2 = $solarRaw !== null ? round($solarRaw, 1) : null;

    // Identifiant station optionnel (sans caractères spéciaux)
    $stationId = null;
    if ($providedStationId !== null) {
        $stationId = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $providedStationId) ?? '', 0, 64);
    }

    $dateStr = date('Y-m-d', $now);
    $timeStr = date('H:i:s', $now);
    $hmStr = date('H:i', $now);
    $isoStr = date('c', $now);

    // Cumul pluie retenu pour l'historique compact (cumul du jour prioritaire, sinon pluie horaire)
    $rainHistoryValue = $dailyRainMm ?? $rainRateMm;

    // --- 1. Écriture de src/data/current.json ---
    $currentData = [
        'timestamp'   => $now,
        'iso_time'    => $isoStr,
        'date'        => $dateStr,
        'time'        => $timeStr,
        'station_id'  => $stationId,
        'temp'        => $tempC,
        'hum'         => $humidity,
        'pres'        => $pressureHpa,
        'wind'        => $windKmh,
        'gust'        => $gustKmh,
        'dir'         => $windDir,
        'rain_daily'  => $dailyRainMm,
        'rain_rate'   => $rainRateMm,
        'dew'         => $dewC,
        'indoor_temp' => $indoorTempC,
        'indoor_hum'  => $indoorHumidity,
        'uv'          => $uvIndex,
        'solar'       => $solarWm2,
    ];

    file_put_contents(
        CURRENT_FILE,
        json_encode($currentData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        LOCK_EX
    );

    // --- 2. Ajout d'une ligne compacte dans src/data/history/YYYY-MM-DD.jsonl ---
    $historyEntry = [
        't'    => $now,
        'temp' => $tempC,
        'hum'  => $humidity,
        'pres' => $pressureHpa,
        'wind' => $windKmh,
        'gust' => $gustKmh,
        'dir'  => $windDir,
        'rain' => $rainHistoryValue,
        'dew'  => $dewC,
    ];

    $historyFile = HISTORY_DIR . '/' . $dateStr . '.jsonl';
    file_put_contents(
        $historyFile,
        json_encode($historyEntry, JSON_UNESCAPED_SLASHES) . "\n",
        FILE_APPEND | LOCK_EX
    );

    // --- 3. Mise à jour de src/data/daily_summary.json ---
    $summaryStore = [];
    if (is_file(DAILY_SUMMARY_FILE)) {
        $rawSummary = @file_get_contents(DAILY_SUMMARY_FILE);
        if (is_string($rawSummary) && $rawSummary !== '') {
            $decodedSummary = json_decode($rawSummary, true);
            if (is_array($decodedSummary)) {
                $summaryStore = $decodedSummary;
            }
        }
    }

    $previousTopDate = isset($summaryStore['date']) && is_string($summaryStore['date'])
        ? $summaryStore['date']
        : null;

    /** @var array<string, array<string, mixed>> $daysMap */
    $daysMap = isset($summaryStore['days']) && is_array($summaryStore['days'])
        ? $summaryStore['days']
        : [];

    $dayStats = isset($daysMap[$dateStr]) && is_array($daysMap[$dateStr])
        ? $daysMap[$dateStr]
        : [
            'date'          => $dateStr,
            'temp_min'      => null,
            'temp_min_time' => null,
            'temp_max'      => null,
            'temp_max_time' => null,
            'hum_min'       => null,
            'hum_max'       => null,
            'pres_min'      => null,
            'pres_max'      => null,
            'wind_max'      => null,
            'gust_max'      => null,
            'gust_max_time' => null,
            'rain_total'    => 0.0,
            'samples_count' => 0,
            'updated_at'    => $now,
        ];

    // Température min / max
    if ($tempC !== null) {
        if ($dayStats['temp_min'] === null || $tempC < (float) $dayStats['temp_min']) {
            $dayStats['temp_min'] = $tempC;
            $dayStats['temp_min_time'] = $hmStr;
        }
        if ($dayStats['temp_max'] === null || $tempC > (float) $dayStats['temp_max']) {
            $dayStats['temp_max'] = $tempC;
            $dayStats['temp_max_time'] = $hmStr;
        }
    }

    // Humidité min / max
    if ($humidity !== null) {
        if ($dayStats['hum_min'] === null || $humidity < (float) $dayStats['hum_min']) {
            $dayStats['hum_min'] = $humidity;
        }
        if ($dayStats['hum_max'] === null || $humidity > (float) $dayStats['hum_max']) {
            $dayStats['hum_max'] = $humidity;
        }
    }

    // Pression min / max
    if ($pressureHpa !== null) {
        if ($dayStats['pres_min'] === null || $pressureHpa < (float) $dayStats['pres_min']) {
            $dayStats['pres_min'] = $pressureHpa;
        }
        if ($dayStats['pres_max'] === null || $pressureHpa > (float) $dayStats['pres_max']) {
            $dayStats['pres_max'] = $pressureHpa;
        }
    }

    // Vent moyen max & rafale max
    if ($windKmh !== null && ($dayStats['wind_max'] === null || $windKmh > (float) $dayStats['wind_max'])) {
        $dayStats['wind_max'] = $windKmh;
    }

    $effectiveGust = $gustKmh ?? $windKmh;
    if ($effectiveGust !== null && ($dayStats['gust_max'] === null || $effectiveGust > (float) $dayStats['gust_max'])) {
        $dayStats['gust_max'] = $effectiveGust;
        $dayStats['gust_max_time'] = $hmStr;
    }

    // Cumul pluie du jour (on conserve le maximum observé sur la journée en cas de remise à zéro capteur)
    if ($dailyRainMm !== null) {
        $previousRain = isset($dayStats['rain_total']) && is_numeric($dayStats['rain_total'])
            ? (float) $dayStats['rain_total']
            : 0.0;
        $dayStats['rain_total'] = round(max($previousRain, $dailyRainMm), 2);
    }

    $dayStats['samples_count'] = ((int) ($dayStats['samples_count'] ?? 0)) + 1;
    $dayStats['updated_at'] = $now;

    $daysMap[$dateStr] = $dayStats;

    // Exécuter la purge de rétention une seule fois par changement de jour
    if ($previousTopDate !== $dateStr) {
        $daysMap = purgerAnciennesDonnees($daysMap, RETENTION_DAYS);
    }

    ksort($daysMap);

    // Exposer les statistiques du jour courant à la racine ET conserver l'historique indexé dans "days"
    $newSummaryPayload = array_merge($dayStats, [
        'days' => $daysMap,
    ]);

    file_put_contents(
        DAILY_SUMMARY_FILE,
        json_encode($newSummaryPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        LOCK_EX
    );

    enregistrerDiagnostic(200, 'Relevé reçu et enregistré avec succès', $payload);
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}

http_response_code(200);
header('Content-Type: text/plain; charset=UTF-8');
echo 'success';

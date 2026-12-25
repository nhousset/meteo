<?php

declare(strict_types=1);

/**
 * Endpoint d'ingestion météo pour station Bresser via WSLink (protocoles WSLink natif & Wunderground GET/POST)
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
    enregistrerDiagnostic(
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

/**
 * Calcule le point de rosée (°C) par la formule de Magnus-Tetens.
 */
function calculerPointDeRosee(?float $tempC, ?float $humidity): ?float
{
    if ($tempC === null || $humidity === null || $humidity <= 0.0) {
        return null;
    }
    $alpha = ((17.27 * $tempC) / (237.7 + $tempC)) + log($humidity / 100.0);
    return round((237.7 * $alpha) / (17.27 - $alpha), 1);
}

/**
 * Calcule le refroidissement éolien (Wind Chill en °C).
 * Défini pour T <= 10 °C et vent > 4,8 km/h ; égal à la température ambiante sinon.
 */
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

/**
 * Calcule l'indice de chaleur (Heat Index NWS Rothfusz en °C).
 * Comme sur Weathercloud, n'est actif qu'à partir de 26,7 °C (80 °F) et humidité >= 40 %.
 */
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
 * Calcule la vitesse moyenne et la direction vectorielle moyenne du vent sur les 10 dernières minutes.
 *
 * @return array{wind_avg: ?float, dir_avg: ?int}
 */
function calculerMoyenneVent10Min(string $historyFile, int $now, ?float $currentWind, ?int $currentDir): array
{
    $winds = [];
    $sinSum = 0.0;
    $cosSum = 0.0;
    $dirCount = 0;

    if ($currentWind !== null) {
        $winds[] = $currentWind;
    }
    if ($currentDir !== null && ($currentWind === null || $currentWind > 0.0)) {
        $rad = deg2rad((float) $currentDir);
        $sinSum += sin($rad);
        $cosSum += cos($rad);
        $dirCount++;
    }

    if (is_file($historyFile)) {
        $fp = @fopen($historyFile, 'rb');
        if ($fp !== false) {
            if (flock($fp, LOCK_SH)) {
                $size = fstat($fp)['size'] ?? 0;
                $offset = max(0, $size - 8192);
                fseek($fp, $offset);
                if ($offset > 0) {
                    fgets($fp); // Ignorer la première ligne potentiellement tronquée
                }
                $cutoff = $now - 600;
                while (($line = fgets($fp)) !== false) {
                    $row = json_decode(trim($line), true);
                    if (!is_array($row) || !isset($row['t']) || (int) $row['t'] < $cutoff) {
                        continue;
                    }
                    $w = isset($row['wind']) && is_numeric($row['wind']) ? (float) $row['wind'] : null;
                    if ($w !== null) {
                        $winds[] = $w;
                    }
                    if (isset($row['dir']) && is_numeric($row['dir']) && ($w === null || $w > 0.0)) {
                        $rad = deg2rad((float) $row['dir']);
                        $sinSum += sin($rad);
                        $cosSum += cos($rad);
                        $dirCount++;
                    }
                }
                flock($fp, LOCK_UN);
            }
            fclose($fp);
        }
    }

    $windAvg = $winds !== [] ? round(array_sum($winds) / count($winds), 1) : null;
    $dirAvg = null;
    if ($dirCount > 0 && (abs($sinSum) > 1e-6 || abs($cosSum) > 1e-6)) {
        $deg = rad2deg(atan2($sinSum / $dirCount, $cosSum / $dirCount));
        $dirAvg = (((int) round($deg)) % 360 + 360) % 360;
    } elseif ($currentDir !== null) {
        $dirAvg = $currentDir;
    }

    return [
        'wind_avg' => $windAvg,
        'dir_avg'  => $dirAvg,
    ];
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

    $files = glob(HISTORY_DIR . '/*.jsonl');
    if (is_array($files)) {
        foreach ($files as $filePath) {
            $baseName = basename($filePath, '.jsonl');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $baseName) === 1 && $baseName < $cutoffDate) {
                @unlink($filePath);
            }
        }
    }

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
    $previousTimestamp = null;

    // Throttling minimal : ignorer proprement si un relevé a déjà été enregistré dans la même seconde
    if (is_file(CURRENT_FILE)) {
        $existingRaw = @file_get_contents(CURRENT_FILE);
        if (is_string($existingRaw) && $existingRaw !== '') {
            $existingCurrent = json_decode($existingRaw, true);
            if (is_array($existingCurrent) && isset($existingCurrent['timestamp']) && is_numeric($existingCurrent['timestamp'])) {
                $previousTimestamp = (int) $existingCurrent['timestamp'];
                if (($now - $previousTimestamp) < THROTTLE_SECONDS) {
                    http_response_code(200);
                    header('Content-Type: text/plain; charset=UTF-8');
                    echo 'success';
                    exit;
                }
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

    // Point de rosée extérieur (°C)
    $dewF = extraireFlottant($payload, ['dewptf'], -130.0, 160.0);
    if ($dewF !== null) {
        $dewC = fahrenheitVersCelsius($dewF);
    } elseif (($rawDewC = extraireFlottant($payload, $wslinkOutdoorConnected ? ['dewptc', 't1dew'] : ['dewptc'], -90.0, 70.0)) !== null) {
        $dewC = round($rawDewC, 1);
    } else {
        $dewC = calculerPointDeRosee($tempC, $humidity);
    }

    // Pression atmosphérique relative (hPa)
    $baroIn = extraireFlottant($payload, ['baromin', 'baromrelin', 'baromabsin'], 15.0, 36.0);
    $pressureHpa = $baroIn !== null
        ? inHgVersHpa($baroIn)
        : (($rawHpa = extraireFlottant($payload, ['baromhpa', 'rbar'], 500.0, 1150.0)) !== null ? round($rawHpa, 1) : null);

    // Vitesse du vent (km/h)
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

    // Rafales de vent (km/h)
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

    // Refroidissement éolien (°C)
    $chillF = extraireFlottant($payload, ['windchillf'], -130.0, 160.0);
    if ($chillF !== null) {
        $chillC = fahrenheitVersCelsius($chillF);
    } elseif ($wslinkOutdoorConnected && ($rawChillC = extraireFlottant($payload, ['t1chill'], -90.0, 70.0)) !== null) {
        $chillC = round($rawChillC, 1);
    } else {
        $chillC = calculerRefroidissementEolien($tempC, $windKmh);
    }

    // Indice de chaleur extérieur (°C, actif uniquement si T >= 26,7 °C)
    $heatC = null;
    if ($tempC !== null && $tempC >= 26.7) {
        if ($wslinkOutdoorConnected && ($rawHeatC = extraireFlottant($payload, ['t1heat'], 20.0, 90.0)) !== null) {
            $heatC = round($rawHeatC, 1);
        } else {
            $heatC = calculerIndiceChaleur($tempC, $humidity);
        }
    }

    // Précipitations cumulées du jour (mm) et intensité horaire (mm/h)
    $dailyRainIn = extraireFlottant($payload, ['dailyrainin'], 0.0, 200.0);
    $dailyRainMm = $dailyRainIn !== null
        ? poucesVersMm($dailyRainIn)
        : (($rawDailyMm = extraireFlottant($payload, $wslinkOutdoorConnected ? ['dailyrainmm', 't1raindy'] : ['dailyrainmm'], 0.0, 5000.0)) !== null ? round($rawDailyMm, 2) : null);

    $rainRateIn = extraireFlottant($payload, ['rainin', 'rainratein', 'hourlyrainin'], 0.0, 100.0);
    $rainRateMm = $rainRateIn !== null
        ? poucesVersMm($rainRateIn)
        : (($rawRateMm = extraireFlottant($payload, $wslinkOutdoorConnected ? ['rainmm', 't1rainra'] : ['rainmm'], 0.0, 2500.0)) !== null ? round($rawRateMm, 2) : null);

    // Capteurs intérieurs (Température, Humidité, Point de rosée intérieur, Indice de chaleur intérieur)
    $inTempF = extraireFlottant($payload, ['indoortempf', 'tempinf'], -50.0, 150.0);
    $indoorTempC = $inTempF !== null
        ? fahrenheitVersCelsius($inTempF)
        : (($rawInTempC = extraireFlottant($payload, ['intem'], -50.0, 70.0)) !== null ? round($rawInTempC, 1) : null);

    $inHumRaw = extraireFlottant($payload, ['indoorhumidity', 'humidityin', 'inhum'], 0.0, 100.0);
    $indoorHumidity = $inHumRaw !== null ? round($inHumRaw, 1) : null;

    $indoorDewC = calculerPointDeRosee($indoorTempC, $indoorHumidity);
    $indoorHeatC = calculerIndiceChaleur($indoorTempC, $indoorHumidity);

    // UV, Rayonnement solaire et Évapotranspiration éventuelle
    $uvRaw = extraireFlottant($payload, $wslinkOutdoorConnected ? ['UV', 'uv', 't1uvi'] : ['UV', 'uv'], 0.0, 25.0);
    $uvIndex = $uvRaw !== null ? round($uvRaw, 1) : null;

    $solarRaw = extraireFlottant($payload, $wslinkOutdoorConnected ? ['solarradiation', 'solar_radiation', 't1solrad'] : ['solarradiation', 'solar_radiation'], 0.0, 2500.0);
    $solarWm2 = $solarRaw !== null ? round($solarRaw, 1) : null;

    $etIn = extraireFlottant($payload, ['dailyetin', 'etin'], 0.0, 50.0);
    $etMm = $etIn !== null
        ? poucesVersMm($etIn)
        : (($rawEtMm = extraireFlottant($payload, ['et', 'etmm'], 0.0, 500.0)) !== null ? round($rawEtMm, 2) : null);

    // Identifiant station optionnel (sans caractères spéciaux)
    $stationId = null;
    if ($providedStationId !== null) {
        $stationId = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $providedStationId) ?? '', 0, 64);
    }

    $dateStr = date('Y-m-d', $now);
    $timeStr = date('H:i:s', $now);
    $hmStr = date('H:i', $now);
    $isoStr = date('c', $now);
    $historyFile = HISTORY_DIR . '/' . $dateStr . '.jsonl';

    // Calcul de la vitesse moyenne et direction moyenne du vent sur 10 minutes
    $windAverages = calculerMoyenneVent10Min($historyFile, $now, $windKmh, $windDir);
    $windAvgKmh = $windAverages['wind_avg'];
    $windDirAvg = $windAverages['dir_avg'];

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
        'wind_avg'    => $windAvgKmh,
        'gust'        => $gustKmh,
        'dir'         => $windDir,
        'dir_avg'     => $windDirAvg,
        'rain_daily'  => $dailyRainMm,
        'rain_rate'   => $rainRateMm,
        'dew'         => $dewC,
        'chill'       => $chillC,
        'heat'        => $heatC,
        'indoor_temp' => $indoorTempC,
        'indoor_hum'  => $indoorHumidity,
        'indoor_dew'  => $indoorDewC,
        'indoor_heat' => $indoorHeatC,
        'uv'          => $uvIndex,
        'solar'       => $solarWm2,
        'et'          => $etMm,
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
    // Ajout conditionnel des capteurs additionnels (0 octet superflu s'ils sont absents)
    if ($indoorTempC !== null) {
        $historyEntry['in_t'] = $indoorTempC;
    }
    if ($indoorHumidity !== null) {
        $historyEntry['in_h'] = $indoorHumidity;
    }
    if ($solarWm2 !== null) {
        $historyEntry['sol'] = $solarWm2;
    }
    if ($uvIndex !== null) {
        $historyEntry['uv'] = $uvIndex;
    }
    if ($rainRateMm !== null && $rainRateMm > 0.0) {
        $historyEntry['rr'] = $rainRateMm;
    }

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

    $defaultDayStats = [
        'date'          => $dateStr,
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

    $dayStats = isset($daysMap[$dateStr]) && is_array($daysMap[$dateStr])
        ? array_merge($defaultDayStats, $daysMap[$dateStr])
        : $defaultDayStats;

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
        $previousRain = is_numeric($dayStats['rain_total']) ? (float) $dayStats['rain_total'] : 0.0;
        $dayStats['rain_total'] = round(max($previousRain, $dailyRainMm), 2);
    }

    if ($rainRateMm !== null) {
        $prevRate = is_numeric($dayStats['rain_rate_max']) ? (float) $dayStats['rain_rate_max'] : 0.0;
        $dayStats['rain_rate_max'] = round(max($prevRate, $rainRateMm), 2);
    }

    if ($solarWm2 !== null) {
        if ($dayStats['solar_max'] === null || $solarWm2 > (float) $dayStats['solar_max']) {
            $dayStats['solar_max'] = $solarWm2;
        }
        // Cumul d'ensoleillement (seuil OMM : >= 120 W/m²)
        if ($solarWm2 >= 120.0 && $previousTimestamp !== null && date('Y-m-d', $previousTimestamp) === $dateStr) {
            $dtSec = max(0, min(900, $now - $previousTimestamp));
            $dayStats['sun_hours'] = round(((float) $dayStats['sun_hours']) + ($dtSec / 3600.0), 2);
        }
    }

    if ($uvIndex !== null && ($dayStats['uv_max'] === null || $uvIndex > (float) $dayStats['uv_max'])) {
        $dayStats['uv_max'] = $uvIndex;
    }

    if ($etMm !== null) {
        $prevEt = is_numeric($dayStats['et_total']) ? (float) $dayStats['et_total'] : 0.0;
        $dayStats['et_total'] = round(max($prevEt, $etMm), 2);
    }

    $dayStats['samples_count'] = ((int) ($dayStats['samples_count'] ?? 0)) + 1;
    $dayStats['updated_at'] = $now;

    $daysMap[$dateStr] = $dayStats;

    if ($previousTopDate !== $dateStr) {
        $daysMap = purgerAnciennesDonnees($daysMap, RETENTION_DAYS);
    }

    ksort($daysMap);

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

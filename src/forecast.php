<?php

declare(strict_types=1);

/**
 * Moteur d'acquisition et d'archivage quotidien des prévisions météo à 14 jours
 * pour Champagne-sur-Seine (77430, France) via Open-Meteo (sans clé API).
 *
 * Principe d'historisation « Prévision vs Réel » :
 * - Les prévisions des jours futurs (`date_local > aujourd'hui`) sont mises à jour régulièrement (toutes les 3 h).
 * - Dès qu'une journée commence (`date_local <= aujourd'hui`), sa prévision enregistrée est **figée** dans SQLite
 *   afin de ne jamais être écrasée a posteriori par les observations de fin de journée.
 * - Chaque ligne du tableau quotidien conserve ainsi la vraie prévision du jour (soleil, pluie, Tn, Tx, rafales, ciel)
 *   en regard des mesures réelles de la station Bresser.
 */

require_once __DIR__ . '/db.php';

/**
 * Traduit un code météo OMM (WMO weather_code 0..99) en libellé français, icône et catégorie.
 *
 * @return array{code: int|null, label: string, icon: string, category: string}
 */
function decrireCodeMeteoWmo(?int $code): array
{
    if ($code === null) {
        return ['code' => null, 'label' => 'Indisponible', 'icon' => '—', 'category' => 'unknown'];
    }

    return match ($code) {
        0          => ['code' => $code, 'label' => 'Ensoleillé',           'icon' => '☀️', 'category' => 'sun'],
        1          => ['code' => $code, 'label' => 'Peu nuageux',          'icon' => '🌤️', 'category' => 'sun'],
        2          => ['code' => $code, 'label' => 'Éclaircies',           'icon' => '⛅', 'category' => 'cloudy_part'],
        3          => ['code' => $code, 'label' => 'Couvert',              'icon' => '☁️', 'category' => 'cloudy'],
        45, 48     => ['code' => $code, 'label' => 'Brouillard',           'icon' => '🌫️', 'category' => 'fog'],
        51, 53, 55 => ['code' => $code, 'label' => 'Bruine',               'icon' => '🌦️', 'category' => 'rain'],
        56, 57     => ['code' => $code, 'label' => 'Bruine verglaçante',   'icon' => '🌧️', 'category' => 'snow'],
        61         => ['code' => $code, 'label' => 'Pluie faible',         'icon' => '🌦️', 'category' => 'rain'],
        63         => ['code' => $code, 'label' => 'Pluie modérée',        'icon' => '🌧️', 'category' => 'rain'],
        65         => ['code' => $code, 'label' => 'Pluie forte',          'icon' => '🌧️', 'category' => 'rain'],
        66, 67     => ['code' => $code, 'label' => 'Pluie verglaçante',    'icon' => '🌧️', 'category' => 'snow'],
        71, 73, 75,
        77, 85, 86 => ['code' => $code, 'label' => 'Neige',                'icon' => '❄️', 'category' => 'snow'],
        80         => ['code' => $code, 'label' => 'Averses faibles',      'icon' => '🌦️', 'category' => 'rain'],
        81, 82     => ['code' => $code, 'label' => 'Averses soutenues',    'icon' => '🌧️', 'category' => 'rain'],
        95, 96, 99 => ['code' => $code, 'label' => 'Orage',                'icon' => '⛈️', 'category' => 'storm'],
        default    => ['code' => $code, 'label' => 'Variable',             'icon' => '⛅', 'category' => 'cloudy_part'],
    };
}

/**
 * Convertit un angle en degrés (0–360) en étiquette cardinale française (16 secteurs).
 */
function directionCardinalePrevision(?int $deg): ?string
{
    if ($deg === null) {
        return null;
    }
    $secteurs = ['N', 'NNE', 'NE', 'ENE', 'E', 'ESE', 'SE', 'SSE', 'S', 'SSO', 'SO', 'OSO', 'O', 'ONO', 'NO', 'NNO'];
    $norm = fmod(((float) $deg) + 360.0, 360.0);
    return $secteurs[((int) round($norm / 22.5)) % 16];
}

/**
 * Formate une ligne brute de la table `forecasts` pour l'API JSON.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function formaterLignePrevision(array $row): array
{
    $code = $row['weather_code'] !== null ? (int) $row['weather_code'] : null;
    $wmo = decrireCodeMeteoWmo($code);
    $dir = $row['wind_dir'] !== null ? (int) $row['wind_dir'] : null;
    $tn = $row['temp_min'] !== null ? round((float) $row['temp_min'], 1) : null;
    $tx = $row['temp_max'] !== null ? round((float) $row['temp_max'], 1) : null;
    $tAvg = ($tn !== null && $tx !== null) ? round(($tn + $tx) / 2.0, 1) : null;

    return [
        'date'           => (string) $row['date_local'],
        'weather_code'   => $code,
        'weather_label'  => $wmo['label'],
        'weather_icon'   => $wmo['icon'],
        'weather_cat'    => $wmo['category'],
        'temp_min'       => $tn,
        'temp_max'       => $tx,
        'temp_avg'       => $tAvg,
        'precip_mm'      => $row['precip_mm'] !== null ? round((float) $row['precip_mm'], 1) : null,
        'precip_prob'    => $row['precip_prob'] !== null ? (int) $row['precip_prob'] : null,
        'wind_max'       => $row['wind_max'] !== null ? round((float) $row['wind_max'], 1) : null,
        'gust_max'       => $row['gust_max'] !== null ? round((float) $row['gust_max'], 1) : null,
        'wind_dir'       => $dir,
        'wind_cardinal'  => directionCardinalePrevision($dir),
        'sunshine_hours' => $row['sunshine_hours'] !== null ? round((float) $row['sunshine_hours'], 1) : null,
        'uv_max'         => $row['uv_max'] !== null ? round((float) $row['uv_max'], 1) : null,
        'captured_date'  => (string) ($row['captured_date'] ?? ''),
        'updated_at'     => isset($row['updated_at']) ? (int) $row['updated_at'] : null,
    ];
}

/**
 * Synchronise les prévisions météo à 14 jours depuis Open-Meteo vers la table SQLite `forecasts`,
 * en respectant l'intervalle de cache et le verrouillage automatique des jours passés / en cours.
 *
 * @return array{synced: bool, last_sync_ts: int|null, error: string|null}
 */
function synchroniserPrevisions14Jours(PDO $pdo, bool $force = false, int $timeoutSec = 5): array
{
    $now = time();
    $todayDate = date('Y-m-d', $now);

    $lastSyncRaw = lireMeta($pdo, 'forecast_last_sync_ts');
    $lastSyncTs = ($lastSyncRaw !== null && is_numeric($lastSyncRaw)) ? (int) $lastSyncRaw : null;
    $lastSyncDate = lireMeta($pdo, 'forecast_last_sync_date');
    $lastAttemptRaw = lireMeta($pdo, 'forecast_last_attempt_ts');
    $lastAttemptTs = ($lastAttemptRaw !== null && is_numeric($lastAttemptRaw)) ? (int) $lastAttemptRaw : null;

    if (!$force) {
        // Déjà synchronisé récemment sur la même journée
        if (
            $lastSyncTs !== null
            && $lastSyncDate === $todayDate
            && ($now - $lastSyncTs) < FORECAST_SYNC_INTERVAL_SEC
        ) {
            return ['synced' => false, 'last_sync_ts' => $lastSyncTs, 'error' => null];
        }

        // Anti-martelage si la connexion Internet est temporairement coupée (attendre 15 min)
        if ($lastAttemptTs !== null && ($now - $lastAttemptTs) < 900 && ($lastSyncTs === null || $lastAttemptTs > $lastSyncTs)) {
            return ['synced' => false, 'last_sync_ts' => $lastSyncTs, 'error' => lireMeta($pdo, 'forecast_last_error')];
        }
    }

    ecrireMeta($pdo, 'forecast_last_attempt_ts', (string) $now);

    $queryParams = http_build_query([
        'latitude'      => FORECAST_LATITUDE,
        'longitude'     => FORECAST_LONGITUDE,
        'daily'         => implode(',', [
            'weather_code',
            'temperature_2m_min',
            'temperature_2m_max',
            'precipitation_sum',
            'precipitation_probability_max',
            'wind_speed_10m_max',
            'wind_gusts_10m_max',
            'wind_direction_10m_dominant',
            'sunshine_duration',
            'uv_index_max',
        ]),
        'timezone'      => TIMEZONE,
        'forecast_days' => FORECAST_DAYS,
    ]);

    $apiUrl = 'https://api.open-meteo.com/v1/forecast?' . $queryParams;
    $rawBody = false;
    $errMsg = null;

    if (function_exists('curl_init')) {
        $ch = curl_init($apiUrl);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => max(2, min(5, $timeoutSec)),
                CURLOPT_TIMEOUT        => max(3, $timeoutSec),
                CURLOPT_USERAGENT      => 'MeteoBresser-SQLite/1.0 (Champagne-sur-Seine 77430)',
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            ]);
            $res = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (is_string($res) && $httpCode === 200) {
                $rawBody = $res;
            } else {
                $errMsg = 'HTTP ' . $httpCode . ' (' . curl_error($ch) . ')';
            }
            curl_close($ch);
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'GET',
                'timeout' => max(3, $timeoutSec),
                'header'  => "User-Agent: MeteoBresser-SQLite/1.0\r\nAccept: application/json\r\n",
            ],
        ]);
        $res = @file_get_contents($apiUrl, false, $ctx);
        if (is_string($res)) {
            $rawBody = $res;
        } else {
            $errMsg = 'Échec de connexion à Open-Meteo.';
        }
    }

    if (!is_string($rawBody) || $rawBody === '') {
        $errFinal = $errMsg ?? 'Réponse vide du service de prévisions.';
        ecrireMeta($pdo, 'forecast_last_error', $errFinal);
        return ['synced' => false, 'last_sync_ts' => $lastSyncTs, 'error' => $errFinal];
    }

    $decoded = json_decode($rawBody, true);
    if (!is_array($decoded) || !isset($decoded['daily']['time']) || !is_array($decoded['daily']['time'])) {
        $errFinal = 'Format JSON Open-Meteo inattendu.';
        ecrireMeta($pdo, 'forecast_last_error', $errFinal);
        return ['synced' => false, 'last_sync_ts' => $lastSyncTs, 'error' => $errFinal];
    }

    $daily = $decoded['daily'];
    $dates = $daily['time'];

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        // Insertion des nouveaux jours + mise à jour uniquement des jours STRICTEMENT futurs (> aujourd'hui)
        // afin de figer définitivement la prévision de chaque journée dès qu'elle débute !
        $upsert = $pdo->prepare(<<<'SQL'
            INSERT INTO forecasts (
                date_local, weather_code, temp_min, temp_max, precip_mm, precip_prob,
                wind_max, gust_max, wind_dir, sunshine_hours, uv_max, captured_date, updated_at
            ) VALUES (
                :date_local, :weather_code, :temp_min, :temp_max, :precip_mm, :precip_prob,
                :wind_max, :gust_max, :wind_dir, :sunshine_hours, :uv_max, :captured_date, :updated_at
            )
            ON CONFLICT(date_local) DO UPDATE SET
                weather_code   = excluded.weather_code,
                temp_min       = excluded.temp_min,
                temp_max       = excluded.temp_max,
                precip_mm      = excluded.precip_mm,
                precip_prob    = excluded.precip_prob,
                wind_max       = excluded.wind_max,
                gust_max       = excluded.gust_max,
                wind_dir       = excluded.wind_dir,
                sunshine_hours = excluded.sunshine_hours,
                uv_max         = excluded.uv_max,
                captured_date  = excluded.captured_date,
                updated_at     = excluded.updated_at
            WHERE forecasts.date_local > :today_freeze
        SQL);

        foreach ($dates as $i => $dStr) {
            if (!is_string($dStr) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $dStr) !== 1) {
                continue;
            }

            $sunSec = isset($daily['sunshine_duration'][$i]) && is_numeric($daily['sunshine_duration'][$i])
                ? (float) $daily['sunshine_duration'][$i]
                : null;
            $sunHours = $sunSec !== null ? round(max(0.0, $sunSec / 3600.0), 1) : null;

            $upsert->execute([
                ':date_local'     => $dStr,
                ':weather_code'   => isset($daily['weather_code'][$i]) && is_numeric($daily['weather_code'][$i]) ? (int) $daily['weather_code'][$i] : null,
                ':temp_min'       => isset($daily['temperature_2m_min'][$i]) && is_numeric($daily['temperature_2m_min'][$i]) ? round((float) $daily['temperature_2m_min'][$i], 1) : null,
                ':temp_max'       => isset($daily['temperature_2m_max'][$i]) && is_numeric($daily['temperature_2m_max'][$i]) ? round((float) $daily['temperature_2m_max'][$i], 1) : null,
                ':precip_mm'      => isset($daily['precipitation_sum'][$i]) && is_numeric($daily['precipitation_sum'][$i]) ? round((float) $daily['precipitation_sum'][$i], 1) : null,
                ':precip_prob'    => isset($daily['precipitation_probability_max'][$i]) && is_numeric($daily['precipitation_probability_max'][$i]) ? (int) round((float) $daily['precipitation_probability_max'][$i]) : null,
                ':wind_max'       => isset($daily['wind_speed_10m_max'][$i]) && is_numeric($daily['wind_speed_10m_max'][$i]) ? round((float) $daily['wind_speed_10m_max'][$i], 1) : null,
                ':gust_max'       => isset($daily['wind_gusts_10m_max'][$i]) && is_numeric($daily['wind_gusts_10m_max'][$i]) ? round((float) $daily['wind_gusts_10m_max'][$i], 1) : null,
                ':wind_dir'       => isset($daily['wind_direction_10m_dominant'][$i]) && is_numeric($daily['wind_direction_10m_dominant'][$i]) ? (((int) round((float) $daily['wind_direction_10m_dominant'][$i])) % 360) : null,
                ':sunshine_hours' => $sunHours,
                ':uv_max'         => isset($daily['uv_index_max'][$i]) && is_numeric($daily['uv_index_max'][$i]) ? round((float) $daily['uv_index_max'][$i], 1) : null,
                ':captured_date'  => $todayDate,
                ':updated_at'     => $now,
                ':today_freeze'   => $todayDate,
            ]);
        }

        ecrireMeta($pdo, 'forecast_last_sync_ts', (string) $now);
        ecrireMeta($pdo, 'forecast_last_sync_date', $todayDate);
        ecrireMeta($pdo, 'forecast_last_error', '');

        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['synced' => false, 'last_sync_ts' => $lastSyncTs, 'error' => $e->getMessage()];
    }

    return ['synced' => true, 'last_sync_ts' => $now, 'error' => null];
}

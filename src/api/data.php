<?php

declare(strict_types=1);

/**
 * Endpoint JSON de lecture pour le tableau de bord météo.
 *
 * Retourne :
 * - le dernier relevé connu (`current.json`)
 * - le résumé journalier (`daily_summary.json`) du jour courant et de la date sélectionnée
 * - l'historique complet d'une date (`?date=YYYY-MM-DD`, par défaut aujourd'hui)
 * - la liste des dates disponibles dans `src/data/history/`
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../config.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$now = time();
$todayDate = date('Y-m-d', $now);

// Validation stricte du paramètre ?date=YYYY-MM-DD
$requestedDate = isset($_GET['date']) && is_string($_GET['date']) ? trim($_GET['date']) : $todayDate;
if ($requestedDate === '') {
    $requestedDate = $todayDate;
}

$parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $requestedDate);
if (
    $parsedDate === false
    || $parsedDate->format('Y-m-d') !== $requestedDate
    || preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDate) !== 1
) {
    http_response_code(400);
    echo json_encode([
        'ok'    => false,
        'error' => 'Format de date invalide. Utilisez YYYY-MM-DD.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// 1. Lecture de current.json
$current = null;
if (is_file(CURRENT_FILE)) {
    $rawCurrent = @file_get_contents(CURRENT_FILE);
    if (is_string($rawCurrent) && $rawCurrent !== '') {
        $decoded = json_decode($rawCurrent, true);
        if (is_array($decoded)) {
            $current = $decoded;
        }
    }
}

// 2. Lecture de l'historique journalier src/data/history/YYYY-MM-DD.jsonl
$history = [];
$historyFile = HISTORY_DIR . '/' . $requestedDate . '.jsonl';
if (is_file($historyFile)) {
    $handle = @fopen($historyFile, 'rb');
    if ($handle !== false) {
        if (flock($handle, LOCK_SH)) {
            while (($line = fgets($handle)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }
                $row = json_decode($trimmed, true);
                if (is_array($row) && isset($row['t'])) {
                    $history[] = $row;
                }
            }
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
}

/**
 * Recalcule un résumé journalier à partir des lignes d'historique JSONL si besoin.
 *
 * @param list<array<string, mixed>> $rows
 * @return array<string, mixed>|null
 */
function calculerResumeDepuisHistorique(string $date, array $rows): ?array
{
    if ($rows === []) {
        return null;
    }

    $stats = [
        'date'          => $date,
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
        'samples_count' => count($rows),
        'updated_at'    => null,
    ];

    foreach ($rows as $row) {
        $ts = isset($row['t']) && is_numeric($row['t']) ? (int) $row['t'] : null;
        $hm = $ts !== null ? date('H:i', $ts) : null;
        if ($ts !== null) {
            $stats['updated_at'] = $ts;
        }

        if (isset($row['temp']) && is_numeric($row['temp'])) {
            $temp = (float) $row['temp'];
            if ($stats['temp_min'] === null || $temp < $stats['temp_min']) {
                $stats['temp_min'] = $temp;
                $stats['temp_min_time'] = $hm;
            }
            if ($stats['temp_max'] === null || $temp > $stats['temp_max']) {
                $stats['temp_max'] = $temp;
                $stats['temp_max_time'] = $hm;
            }
        }

        if (isset($row['hum']) && is_numeric($row['hum'])) {
            $hum = (float) $row['hum'];
            if ($stats['hum_min'] === null || $hum < $stats['hum_min']) {
                $stats['hum_min'] = $hum;
            }
            if ($stats['hum_max'] === null || $hum > $stats['hum_max']) {
                $stats['hum_max'] = $hum;
            }
        }

        if (isset($row['pres']) && is_numeric($row['pres'])) {
            $pres = (float) $row['pres'];
            if ($stats['pres_min'] === null || $pres < $stats['pres_min']) {
                $stats['pres_min'] = $pres;
            }
            if ($stats['pres_max'] === null || $pres > $stats['pres_max']) {
                $stats['pres_max'] = $pres;
            }
        }

        if (isset($row['wind']) && is_numeric($row['wind'])) {
            $wind = (float) $row['wind'];
            if ($stats['wind_max'] === null || $wind > $stats['wind_max']) {
                $stats['wind_max'] = $wind;
            }
        }

        $gustCandidate = isset($row['gust']) && is_numeric($row['gust'])
            ? (float) $row['gust']
            : (isset($row['wind']) && is_numeric($row['wind']) ? (float) $row['wind'] : null);
        if ($gustCandidate !== null && ($stats['gust_max'] === null || $gustCandidate > $stats['gust_max'])) {
            $stats['gust_max'] = $gustCandidate;
            $stats['gust_max_time'] = $hm;
        }

        if (isset($row['rain']) && is_numeric($row['rain'])) {
            $rain = (float) $row['rain'];
            if ($rain > $stats['rain_total']) {
                $stats['rain_total'] = round($rain, 2);
            }
        }
    }

    return $stats;
}

// 3. Lecture de daily_summary.json
$todaySummary = null;
$selectedSummary = null;

if (is_file(DAILY_SUMMARY_FILE)) {
    $rawSummary = @file_get_contents(DAILY_SUMMARY_FILE);
    if (is_string($rawSummary) && $rawSummary !== '') {
        $decodedSummary = json_decode($rawSummary, true);
        if (is_array($decodedSummary)) {
            $daysMap = isset($decodedSummary['days']) && is_array($decodedSummary['days'])
                ? $decodedSummary['days']
                : [];

            if (isset($daysMap[$todayDate]) && is_array($daysMap[$todayDate])) {
                $todaySummary = $daysMap[$todayDate];
            } elseif (($decodedSummary['date'] ?? null) === $todayDate) {
                $copy = $decodedSummary;
                unset($copy['days']);
                $todaySummary = $copy;
            }

            if (isset($daysMap[$requestedDate]) && is_array($daysMap[$requestedDate])) {
                $selectedSummary = $daysMap[$requestedDate];
            } elseif (($decodedSummary['date'] ?? null) === $requestedDate) {
                $copy = $decodedSummary;
                unset($copy['days']);
                $selectedSummary = $copy;
            }
        }
    }
}

// Fallback : calculer le résumé de la date sélectionnée depuis son fichier JSONL s'il n'était pas en cache
if ($selectedSummary === null && $history !== []) {
    $selectedSummary = calculerResumeDepuisHistorique($requestedDate, $history);
    if ($requestedDate === $todayDate && $todaySummary === null) {
        $todaySummary = $selectedSummary;
    }
}

// 4. Liste des dates disponibles dans history/
$availableDates = [];
if (is_dir(HISTORY_DIR)) {
    $files = glob(HISTORY_DIR . '/*.jsonl');
    if (is_array($files)) {
        foreach ($files as $file) {
            $name = basename($file, '.jsonl');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $name) === 1) {
                $availableDates[] = $name;
            }
        }
        sort($availableDates);
    }
}

// 5. Lecture du dernier diagnostic de réception (si disponible)
$lastDiagnostic = null;
if (defined('DIAGNOSTIC_FILE') && is_file(DIAGNOSTIC_FILE)) {
    $rawDiag = @file_get_contents(DIAGNOSTIC_FILE);
    if (is_string($rawDiag) && $rawDiag !== '') {
        $decodedDiag = json_decode($rawDiag, true);
        if (is_array($decodedDiag)) {
            $lastDiagnostic = $decodedDiag;
        }
    }
}

echo json_encode([
    'ok'                  => true,
    'station_name'        => STATION_NAME,
    'timezone'            => TIMEZONE,
    'server_time'         => $now,
    'stale_threshold_sec' => STALE_THRESHOLD_SECONDS,
    'today_date'          => $todayDate,
    'selected_date'       => $requestedDate,
    'available_dates'     => $availableDates,
    'current'             => $current,
    'daily_summary'       => $todaySummary,
    'selected_summary'    => $selectedSummary,
    'last_diagnostic'     => $lastDiagnostic,
    'history'             => $history,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

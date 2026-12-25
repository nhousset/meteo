<?php

declare(strict_types=1);

/**
 * Endpoint JSON de lecture pour le tableau de bord météo.
 *
 * Retourne :
 * - le dernier relevé connu (`current.json`)
 * - les agrégats Jour / Mois / Année (`periods.daily`, `periods.monthly`, `periods.yearly`)
 * - la rose des vents à 16 secteurs (`wind_rose`) pour la date sélectionnée
 * - les séries d'évolution (`evolution`) selon `?period=day|week|month` et `?date=YYYY-MM-DD`
 * - le dernier diagnostic de réception (`last_diagnostic.json`)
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

// Validation du paramètre ?period=day|week|month
$period = isset($_GET['period']) && is_string($_GET['period']) ? strtolower(trim($_GET['period'])) : 'day';
if (!in_array($period, ['day', 'week', 'month'], true)) {
    $period = 'day';
}

/**
 * Lit un fichier d'historique journalier .jsonl et retourne la liste des relevés décodés.
 *
 * @return list<array<string, mixed>>
 */
function lireFichierHistorique(string $dateIso): array
{
    $rows = [];
    $file = HISTORY_DIR . '/' . $dateIso . '.jsonl';
    if (!is_file($file)) {
        return [];
    }
    $handle = @fopen($file, 'rb');
    if ($handle === false) {
        return [];
    }
    if (flock($handle, LOCK_SH)) {
        while (($line = fgets($handle)) !== false) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            $row = json_decode($trimmed, true);
            if (is_array($row) && isset($row['t'])) {
                $rows[] = $row;
            }
        }
        flock($handle, LOCK_UN);
    }
    fclose($handle);
    return $rows;
}

/**
 * Recalcule un résumé journalier complet à partir des lignes d'historique JSONL si besoin.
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
            $stats['temp_sum'] += $temp;
            $stats['temp_cnt']++;
        }

        if (isset($row['hum']) && is_numeric($row['hum'])) {
            $hum = (float) $row['hum'];
            if ($stats['hum_min'] === null || $hum < $stats['hum_min']) {
                $stats['hum_min'] = $hum;
            }
            if ($stats['hum_max'] === null || $hum > $stats['hum_max']) {
                $stats['hum_max'] = $hum;
            }
            $stats['hum_sum'] += $hum;
            $stats['hum_cnt']++;
        }

        if (isset($row['pres']) && is_numeric($row['pres'])) {
            $pres = (float) $row['pres'];
            if ($stats['pres_min'] === null || $pres < $stats['pres_min']) {
                $stats['pres_min'] = $pres;
            }
            if ($stats['pres_max'] === null || $pres > $stats['pres_max']) {
                $stats['pres_max'] = $pres;
            }
            $stats['pres_sum'] += $pres;
            $stats['pres_cnt']++;
        }

        if (isset($row['dew']) && is_numeric($row['dew'])) {
            $dew = (float) $row['dew'];
            $stats['dew_min'] = $stats['dew_min'] === null ? $dew : min($stats['dew_min'], $dew);
            $stats['dew_max'] = $stats['dew_max'] === null ? $dew : max($stats['dew_max'], $dew);
        }

        if (isset($row['wind']) && is_numeric($row['wind'])) {
            $wind = (float) $row['wind'];
            $stats['wind_max'] = $stats['wind_max'] === null ? $wind : max($stats['wind_max'], $wind);
            $stats['wind_sum'] += $wind;
            $stats['wind_cnt']++;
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

        if (isset($row['rr']) && is_numeric($row['rr'])) {
            $rr = (float) $row['rr'];
            if ($rr > $stats['rain_rate_max']) {
                $stats['rain_rate_max'] = round($rr, 2);
            }
        }

        if (isset($row['sol']) && is_numeric($row['sol'])) {
            $sol = (float) $row['sol'];
            $stats['solar_max'] = $stats['solar_max'] === null ? $sol : max($stats['solar_max'], $sol);
        }

        if (isset($row['uv']) && is_numeric($row['uv'])) {
            $uv = (float) $row['uv'];
            $stats['uv_max'] = $stats['uv_max'] === null ? $uv : max($stats['uv_max'], $uv);
        }

        if (isset($row['in_t']) && is_numeric($row['in_t'])) {
            $inT = (float) $row['in_t'];
            $stats['in_temp_min'] = $stats['in_temp_min'] === null ? $inT : min($stats['in_temp_min'], $inT);
            $stats['in_temp_max'] = $stats['in_temp_max'] === null ? $inT : max($stats['in_temp_max'], $inT);
        }

        if (isset($row['in_h']) && is_numeric($row['in_h'])) {
            $inH = (float) $row['in_h'];
            $stats['in_hum_min'] = $stats['in_hum_min'] === null ? $inH : min($stats['in_hum_min'], $inH);
            $stats['in_hum_max'] = $stats['in_hum_max'] === null ? $inH : max($stats['in_hum_max'], $inH);
        }
    }

    if ($stats['chill_min'] === null && $stats['temp_min'] !== null) {
        $stats['chill_min'] = $stats['temp_min'];
        $stats['chill_max'] = $stats['temp_max'];
    }

    return $stats;
}

/**
 * Agrège une liste de résumés journaliers pour obtenir les extrêmes et cumuls (Jour / Mois / Année).
 *
 * @param list<array<string, mixed>> $dayEntries
 * @return array<string, mixed>
 */
function agregerPeriode(array $dayEntries): array
{
    $agg = [
        'temp_min'      => null,
        'temp_max'      => null,
        'hum_min'       => null,
        'hum_max'       => null,
        'pres_min'      => null,
        'pres_max'      => null,
        'dew_min'       => null,
        'dew_max'       => null,
        'chill_min'     => null,
        'chill_max'     => null,
        'heat_min'      => null,
        'heat_max'      => null,
        'rain_total'    => 0.0,
        'rain_day_max'  => null,
        'rain_rate_max' => null,
        'solar_max'     => null,
        'sun_hours'     => 0.0,
        'et_total'      => null,
        'et_day_max'    => null,
        'uv_max'        => null,
        'wind_max'      => null,
        'wind_avg_max'  => null,
        'gust_max'      => null,
        'in_temp_min'   => null,
        'in_temp_max'   => null,
        'in_hum_min'    => null,
        'in_hum_max'    => null,
        'in_dew_min'    => null,
        'in_dew_max'    => null,
        'in_heat_min'   => null,
        'in_heat_max'   => null,
        'days_count'    => count($dayEntries),
    ];

    if ($dayEntries === []) {
        $agg['rain_total'] = null;
        $agg['sun_hours'] = null;
        return $agg;
    }

    $minMaxPairs = [
        'temp', 'hum', 'pres', 'dew', 'chill', 'heat',
        'in_temp', 'in_hum', 'in_dew', 'in_heat',
    ];

    $hasSolar = false;
    $hasEt = false;

    foreach ($dayEntries as $d) {
        foreach ($minMaxPairs as $p) {
            $minVal = isset($d[$p . '_min']) && is_numeric($d[$p . '_min']) ? (float) $d[$p . '_min'] : null;
            $maxVal = isset($d[$p . '_max']) && is_numeric($d[$p . '_max']) ? (float) $d[$p . '_max'] : null;
            if ($minVal !== null) {
                $agg[$p . '_min'] = $agg[$p . '_min'] === null ? $minVal : min($agg[$p . '_min'], $minVal);
            }
            if ($maxVal !== null) {
                $agg[$p . '_max'] = $agg[$p . '_max'] === null ? $maxVal : max($agg[$p . '_max'], $maxVal);
            }
        }

        if (isset($d['rain_total']) && is_numeric($d['rain_total'])) {
            $r = (float) $d['rain_total'];
            $agg['rain_total'] = round(((float) $agg['rain_total']) + $r, 2);
            $agg['rain_day_max'] = $agg['rain_day_max'] === null ? $r : max($agg['rain_day_max'], $r);
        }

        $rateVal = isset($d['rain_rate_max']) && is_numeric($d['rain_rate_max']) ? (float) $d['rain_rate_max'] : 0.0;
        $agg['rain_rate_max'] = $agg['rain_rate_max'] === null ? $rateVal : max($agg['rain_rate_max'], $rateVal);

        if (isset($d['solar_max']) && is_numeric($d['solar_max'])) {
            $hasSolar = true;
            $s = (float) $d['solar_max'];
            $agg['solar_max'] = $agg['solar_max'] === null ? $s : max($agg['solar_max'], $s);
        }
        if (isset($d['sun_hours']) && is_numeric($d['sun_hours'])) {
            $agg['sun_hours'] = round(((float) $agg['sun_hours']) + (float) $d['sun_hours'], 1);
        }

        if (isset($d['et_total']) && is_numeric($d['et_total'])) {
            $hasEt = true;
            $et = (float) $d['et_total'];
            $agg['et_total'] = round(((float) ($agg['et_total'] ?? 0.0)) + $et, 2);
            $agg['et_day_max'] = $agg['et_day_max'] === null ? $et : max($agg['et_day_max'], $et);
        }

        if (isset($d['uv_max']) && is_numeric($d['uv_max'])) {
            $u = (float) $d['uv_max'];
            $agg['uv_max'] = $agg['uv_max'] === null ? $u : max($agg['uv_max'], $u);
        }

        if (isset($d['wind_max']) && is_numeric($d['wind_max'])) {
            $w = (float) $d['wind_max'];
            $agg['wind_max'] = $agg['wind_max'] === null ? $w : max($agg['wind_max'], $w);
        }

        $wAvg = isset($d['wind_avg_max']) && is_numeric($d['wind_avg_max'])
            ? (float) $d['wind_avg_max']
            : (isset($d['wind_max']) && is_numeric($d['wind_max']) ? (float) $d['wind_max'] : null);
        if ($wAvg !== null) {
            $agg['wind_avg_max'] = $agg['wind_avg_max'] === null ? $wAvg : max($agg['wind_avg_max'], $wAvg);
        }

        if (isset($d['gust_max']) && is_numeric($d['gust_max'])) {
            $g = (float) $d['gust_max'];
            $agg['gust_max'] = $agg['gust_max'] === null ? $g : max($agg['gust_max'], $g);
        }
    }

    if (!$hasSolar) {
        $agg['sun_hours'] = null;
    }
    if (!$hasEt) {
        $agg['et_total'] = null;
        $agg['et_day_max'] = null;
    }

    return $agg;
}

/**
 * Calcule la rose des vents sur 16 secteurs cardinaux à partir d'une liste de relevés.
 *
 * @param list<array<string, mixed>> $rows
 * @return array{distribution_pct: list<float>, avg_speed_kmh: list<float>, samples: int}
 */
function calculerRoseDesVents(array $rows): array
{
    $counts = array_fill(0, 16, 0);
    $speedSums = array_fill(0, 16, 0.0);
    $speedCounts = array_fill(0, 16, 0);
    $totalDirectional = 0;

    foreach ($rows as $row) {
        if (!isset($row['dir']) || !is_numeric($row['dir'])) {
            continue;
        }
        $deg = fmod(((float) $row['dir']) + 360.0, 360.0);
        $sector = ((int) round($deg / 22.5)) % 16;
        $wind = isset($row['wind']) && is_numeric($row['wind']) ? (float) $row['wind'] : 0.0;

        $counts[$sector]++;
        $totalDirectional++;
        $speedSums[$sector] += $wind;
        $speedCounts[$sector]++;
    }

    $distPct = [];
    $avgSpeed = [];
    for ($i = 0; $i < 16; $i++) {
        $distPct[$i] = $totalDirectional > 0 ? round(($counts[$i] / $totalDirectional) * 100.0, 1) : 0.0;
        $avgSpeed[$i] = $speedCounts[$i] > 0 ? round($speedSums[$i] / $speedCounts[$i], 1) : 0.0;
    }

    return [
        'distribution_pct' => $distPct,
        'avg_speed_kmh'    => $avgSpeed,
        'samples'          => $totalDirectional,
    ];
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

// 2. Lecture de l'historique journalier de la date demandée
$history = lireFichierHistorique($requestedDate);

// 3. Lecture de daily_summary.json et construction de la carte des jours connus
/** @var array<string, array<string, mixed>> $daysMap */
$daysMap = [];
if (is_file(DAILY_SUMMARY_FILE)) {
    $rawSummary = @file_get_contents(DAILY_SUMMARY_FILE);
    if (is_string($rawSummary) && $rawSummary !== '') {
        $decodedSummary = json_decode($rawSummary, true);
        if (is_array($decodedSummary)) {
            if (isset($decodedSummary['days']) && is_array($decodedSummary['days'])) {
                $daysMap = $decodedSummary['days'];
            } elseif (isset($decodedSummary['date']) && is_string($decodedSummary['date'])) {
                $copy = $decodedSummary;
                unset($copy['days']);
                $daysMap[$decodedSummary['date']] = $copy;
            }
        }
    }
}

if (!isset($daysMap[$requestedDate]) && $history !== []) {
    $computed = calculerResumeDepuisHistorique($requestedDate, $history);
    if ($computed !== null) {
        $daysMap[$requestedDate] = $computed;
    }
}

$todaySummary = $daysMap[$todayDate] ?? null;
$selectedSummary = $daysMap[$requestedDate] ?? null;

// 4. Calcul des agrégats Jour / Mois / Année pour la date du jour (utilisés par les jauges Actuel, Vent, Intérieur)
$currentYearMonth = substr($todayDate, 0, 7);
$currentYear = substr($todayDate, 0, 4);

$todayList = $todaySummary !== null ? [$todaySummary] : [];
$monthList = [];
$yearList = [];
foreach ($daysMap as $dKey => $dVal) {
    if (!is_array($dVal)) {
        continue;
    }
    if (str_starts_with((string) $dKey, $currentYear)) {
        $yearList[] = $dVal;
    }
    if (str_starts_with((string) $dKey, $currentYearMonth)) {
        $monthList[] = $dVal;
    }
}

$periods = [
    'daily'   => agregerPeriode($todayList),
    'monthly' => agregerPeriode($monthList),
    'yearly'  => agregerPeriode($yearList),
];

// 5. Rose des vents (sur la journée sélectionnée)
$windRose = calculerRoseDesVents($history);

// 6. Construction des séries pour l'onglet Évolution (day / week / month)
$evolutionSeries = [];
if ($period === 'day') {
    // Regroupement horaire 00h..23h (ou points fins s'il n'y a qu'une seule heure enregistrée)
    $buckets = [];
    foreach ($history as $row) {
        $ts = (int) $row['t'];
        $hourKey = date('H:00', $ts);
        if (!isset($buckets[$hourKey])) {
            $buckets[$hourKey] = [
                'label' => $hourKey,
                'temps' => [],
                'hums'  => [],
                'press' => [],
                'winds' => [],
                'gusts' => [],
                'rain'  => null,
            ];
        }
        if (isset($row['temp']) && is_numeric($row['temp'])) {
            $buckets[$hourKey]['temps'][] = (float) $row['temp'];
        }
        if (isset($row['hum']) && is_numeric($row['hum'])) {
            $buckets[$hourKey]['hums'][] = (float) $row['hum'];
        }
        if (isset($row['pres']) && is_numeric($row['pres'])) {
            $buckets[$hourKey]['press'][] = (float) $row['pres'];
        }
        if (isset($row['wind']) && is_numeric($row['wind'])) {
            $buckets[$hourKey]['winds'][] = (float) $row['wind'];
        }
        if (isset($row['gust']) && is_numeric($row['gust'])) {
            $buckets[$hourKey]['gusts'][] = (float) $row['gust'];
        }
        if (isset($row['rain']) && is_numeric($row['rain'])) {
            $r = (float) $row['rain'];
            $buckets[$hourKey]['rain'] = $buckets[$hourKey]['rain'] === null ? $r : max($buckets[$hourKey]['rain'], $r);
        }
    }

    // Si tous les relevés sont concentrés dans moins de 3 heures, utiliser des tranches fines (5 min puis 1 min) pour tracer la courbe dès les premières minutes
    if (count($buckets) <= 2 && count($history) > 1) {
        foreach ([5, 1, 0] as $granularityMin) {
            $buckets = [];
            foreach ($history as $row) {
                $ts = (int) $row['t'];
                if ($granularityMin > 0) {
                    $slotMin = (int) (floor(((int) date('i', $ts)) / $granularityMin) * $granularityMin);
                    $slotKey = date('H:', $ts) . str_pad((string) $slotMin, 2, '0', STR_PAD_LEFT);
                } else {
                    $slotKey = date('H:i:s', $ts);
                }
                if (!isset($buckets[$slotKey])) {
                    $buckets[$slotKey] = [
                        'label' => $slotKey,
                        'temps' => [],
                        'hums'  => [],
                        'press' => [],
                        'winds' => [],
                        'gusts' => [],
                        'rain'  => null,
                    ];
                }
                if (isset($row['temp']) && is_numeric($row['temp'])) {
                    $buckets[$slotKey]['temps'][] = (float) $row['temp'];
                }
                if (isset($row['hum']) && is_numeric($row['hum'])) {
                    $buckets[$slotKey]['hums'][] = (float) $row['hum'];
                }
                if (isset($row['pres']) && is_numeric($row['pres'])) {
                    $buckets[$slotKey]['press'][] = (float) $row['pres'];
                }
                if (isset($row['wind']) && is_numeric($row['wind'])) {
                    $buckets[$slotKey]['winds'][] = (float) $row['wind'];
                }
                if (isset($row['gust']) && is_numeric($row['gust'])) {
                    $buckets[$slotKey]['gusts'][] = (float) $row['gust'];
                }
                if (isset($row['rain']) && is_numeric($row['rain'])) {
                    $r = (float) $row['rain'];
                    $buckets[$slotKey]['rain'] = $buckets[$slotKey]['rain'] === null ? $r : max($buckets[$slotKey]['rain'], $r);
                }
            }
            if (count($buckets) >= 3) {
                break;
            }
        }
    }

    $prevRainCumul = 0.0;
    foreach ($buckets as $b) {
        $rainDelta = 0.0;
        if ($b['rain'] !== null) {
            $rainDelta = max(0.0, round($b['rain'] - $prevRainCumul, 2));
            $prevRainCumul = max($prevRainCumul, $b['rain']);
        }
        $evolutionSeries[] = [
            'label'    => $b['label'],
            'temp_min' => $b['temps'] !== [] ? round(min($b['temps']), 1) : null,
            'temp_avg' => $b['temps'] !== [] ? round(array_sum($b['temps']) / count($b['temps']), 1) : null,
            'temp_max' => $b['temps'] !== [] ? round(max($b['temps']), 1) : null,
            'hum_min'  => $b['hums'] !== [] ? round(min($b['hums']), 1) : null,
            'hum_avg'  => $b['hums'] !== [] ? round(array_sum($b['hums']) / count($b['hums']), 1) : null,
            'hum_max'  => $b['hums'] !== [] ? round(max($b['hums']), 1) : null,
            'pres_min' => $b['press'] !== [] ? round(min($b['press']), 1) : null,
            'pres_avg' => $b['press'] !== [] ? round(array_sum($b['press']) / count($b['press']), 1) : null,
            'pres_max' => $b['press'] !== [] ? round(max($b['press']), 1) : null,
            'wind_avg' => $b['winds'] !== [] ? round(array_sum($b['winds']) / count($b['winds']), 1) : null,
            'gust_max' => $b['gusts'] !== [] ? round(max($b['gusts']), 1) : null,
            'rain'     => $rainDelta,
        ];
    }
} else {
    // Semaine (7 jours glissants jusqu'à $requestedDate) ou Mois (tous les jours du mois de $requestedDate)
    $targetDates = [];
    if ($period === 'week') {
        for ($i = 6; $i >= 0; $i--) {
            $targetDates[] = $parsedDate->sub(new DateInterval('P' . $i . 'D'))->format('Y-m-d');
        }
    } else {
        $ym = $parsedDate->format('Y-m');
        $daysInMonth = (int) $parsedDate->format('t');
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $candidate = $ym . '-' . str_pad((string) $d, 2, '0', STR_PAD_LEFT);
            if ($candidate <= $todayDate) {
                $targetDates[] = $candidate;
            }
        }
    }

    foreach ($targetDates as $dIso) {
        $dStat = $daysMap[$dIso] ?? null;
        if ($dStat === null) {
            $dRows = lireFichierHistorique($dIso);
            if ($dRows !== []) {
                $dStat = calculerResumeDepuisHistorique($dIso, $dRows);
            }
        }

        $shortLabel = substr($dIso, 8, 2) . '/' . substr($dIso, 5, 2);
        if ($dStat === null) {
            $evolutionSeries[] = [
                'label'    => $shortLabel,
                'temp_min' => null,
                'temp_avg' => null,
                'temp_max' => null,
                'hum_min'  => null,
                'hum_avg'  => null,
                'hum_max'  => null,
                'pres_min' => null,
                'pres_avg' => null,
                'pres_max' => null,
                'wind_avg' => null,
                'gust_max' => null,
                'rain'     => null,
            ];
            continue;
        }

        $tMin = isset($dStat['temp_min']) && is_numeric($dStat['temp_min']) ? (float) $dStat['temp_min'] : null;
        $tMax = isset($dStat['temp_max']) && is_numeric($dStat['temp_max']) ? (float) $dStat['temp_max'] : null;
        $tAvg = (!empty($dStat['temp_cnt']) && isset($dStat['temp_sum']))
            ? round(((float) $dStat['temp_sum']) / ((int) $dStat['temp_cnt']), 1)
            : (($tMin !== null && $tMax !== null) ? round(($tMin + $tMax) / 2.0, 1) : null);

        $hMin = isset($dStat['hum_min']) && is_numeric($dStat['hum_min']) ? (float) $dStat['hum_min'] : null;
        $hMax = isset($dStat['hum_max']) && is_numeric($dStat['hum_max']) ? (float) $dStat['hum_max'] : null;
        $hAvg = (!empty($dStat['hum_cnt']) && isset($dStat['hum_sum']))
            ? round(((float) $dStat['hum_sum']) / ((int) $dStat['hum_cnt']), 1)
            : (($hMin !== null && $hMax !== null) ? round(($hMin + $hMax) / 2.0, 1) : null);

        $pMin = isset($dStat['pres_min']) && is_numeric($dStat['pres_min']) ? (float) $dStat['pres_min'] : null;
        $pMax = isset($dStat['pres_max']) && is_numeric($dStat['pres_max']) ? (float) $dStat['pres_max'] : null;
        $pAvg = (!empty($dStat['pres_cnt']) && isset($dStat['pres_sum']))
            ? round(((float) $dStat['pres_sum']) / ((int) $dStat['pres_cnt']), 1)
            : (($pMin !== null && $pMax !== null) ? round(($pMin + $pMax) / 2.0, 1) : null);

        $wAvg = (!empty($dStat['wind_cnt']) && isset($dStat['wind_sum']))
            ? round(((float) $dStat['wind_sum']) / ((int) $dStat['wind_cnt']), 1)
            : (isset($dStat['wind_max']) && is_numeric($dStat['wind_max']) ? (float) $dStat['wind_max'] : null);

        $evolutionSeries[] = [
            'label'    => $shortLabel,
            'temp_min' => $tMin,
            'temp_avg' => $tAvg,
            'temp_max' => $tMax,
            'hum_min'  => $hMin,
            'hum_avg'  => $hAvg,
            'hum_max'  => $hMax,
            'pres_min' => $pMin,
            'pres_avg' => $pAvg,
            'pres_max' => $pMax,
            'wind_avg' => $wAvg,
            'gust_max' => isset($dStat['gust_max']) && is_numeric($dStat['gust_max']) ? (float) $dStat['gust_max'] : null,
            'rain'     => isset($dStat['rain_total']) && is_numeric($dStat['rain_total']) ? (float) $dStat['rain_total'] : 0.0,
        ];
    }
}

// 7. Liste des dates disponibles dans history/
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

// 8. Lecture du dernier diagnostic de réception (si disponible)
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
    'selected_period'     => $period,
    'available_dates'     => $availableDates,
    'current'             => $current,
    'daily_summary'       => $todaySummary,
    'selected_summary'    => $selectedSummary,
    'periods'             => $periods,
    'wind_rose'           => $windRose,
    'evolution_series'    => $evolutionSeries,
    'last_diagnostic'     => $lastDiagnostic,
    'history'             => $history,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

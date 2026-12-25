<?php

declare(strict_types=1);

/**
 * Endpoint JSON de lecture alimentant le tableau de bord météo depuis la base SQLite 3.
 *
 * Retourne :
 * - le dernier relevé connu + moyenne vent/direction sur 10 minutes
 * - les agrégats Jour / Mois / Année (`periods.daily`, `periods.monthly`, `periods.yearly`)
 * - la rose des vents à 16 secteurs (`wind_rose`) pour la date sélectionnée
 * - les séries d'évolution (`evolution_series`) selon `?period=day|week|month` et `?date=YYYY-MM-DD`
 * - le dernier diagnostic de réception (`last_diagnostic`)
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../db.php';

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

try {
    $pdo = ouvrirBaseDeDonnees();
} catch (Throwable) {
    http_response_code(500);
    echo json_encode([
        'ok'    => false,
        'error' => 'Impossible d\'ouvrir la base de données SQLite.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Agrège une liste de lignes `daily_stats` pour obtenir les extrêmes et cumuls (Jour / Mois / Année).
 *
 * @param list<array<string, mixed>> $dayEntries
 * @return array<string, mixed>
 */
function agregerPeriodeSqlite(array $dayEntries): array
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
            $minVal = $d[$p . '_min'] !== null ? (float) $d[$p . '_min'] : null;
            $maxVal = $d[$p . '_max'] !== null ? (float) $d[$p . '_max'] : null;
            if ($minVal !== null) {
                $agg[$p . '_min'] = $agg[$p . '_min'] === null ? $minVal : min($agg[$p . '_min'], $minVal);
            }
            if ($maxVal !== null) {
                $agg[$p . '_max'] = $agg[$p . '_max'] === null ? $maxVal : max($agg[$p . '_max'], $maxVal);
            }
        }

        if ($d['rain_total'] !== null) {
            $r = (float) $d['rain_total'];
            $agg['rain_total'] = round(((float) $agg['rain_total']) + $r, 2);
            $agg['rain_day_max'] = $agg['rain_day_max'] === null ? $r : max($agg['rain_day_max'], $r);
        }

        $rateVal = $d['rain_rate_max'] !== null ? (float) $d['rain_rate_max'] : 0.0;
        $agg['rain_rate_max'] = $agg['rain_rate_max'] === null ? $rateVal : max($agg['rain_rate_max'], $rateVal);

        if ($d['solar_max'] !== null) {
            $hasSolar = true;
            $s = (float) $d['solar_max'];
            $agg['solar_max'] = $agg['solar_max'] === null ? $s : max($agg['solar_max'], $s);
        }
        if ($d['sun_hours'] !== null) {
            $agg['sun_hours'] = round(((float) $agg['sun_hours']) + (float) $d['sun_hours'], 1);
        }

        if ($d['et_total'] !== null) {
            $hasEt = true;
            $et = (float) $d['et_total'];
            $agg['et_total'] = round(((float) ($agg['et_total'] ?? 0.0)) + $et, 2);
            $agg['et_day_max'] = $agg['et_day_max'] === null ? $et : max($agg['et_day_max'], $et);
        }

        if ($d['uv_max'] !== null) {
            $u = (float) $d['uv_max'];
            $agg['uv_max'] = $agg['uv_max'] === null ? $u : max($agg['uv_max'], $u);
        }

        if ($d['wind_max'] !== null) {
            $w = (float) $d['wind_max'];
            $agg['wind_max'] = $agg['wind_max'] === null ? $w : max($agg['wind_max'], $w);
        }

        $wAvg = $d['wind_avg_max'] !== null ? (float) $d['wind_avg_max'] : ($d['wind_max'] !== null ? (float) $d['wind_max'] : null);
        if ($wAvg !== null) {
            $agg['wind_avg_max'] = $agg['wind_avg_max'] === null ? $wAvg : max($agg['wind_avg_max'], $wAvg);
        }

        if ($d['gust_max'] !== null) {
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

// 1. Dernier relevé reçu + calcul de la moyenne vent/direction sur les 10 dernières minutes
$current = null;
$lastRowStmt = $pdo->query('SELECT * FROM readings ORDER BY timestamp DESC LIMIT 1');
$lastRow = $lastRowStmt ? $lastRowStmt->fetch() : false;

if (is_array($lastRow)) {
    $lastTs = (int) $lastRow['timestamp'];

    // Calcul sur 10 minutes glissantes (vitesse moyenne + direction circulaire moyenne)
    $w10Stmt = $pdo->prepare('SELECT wind, dir FROM readings WHERE timestamp >= :cutoff ORDER BY timestamp ASC');
    $w10Stmt->execute([':cutoff' => $lastTs - 600]);
    $w10Rows = $w10Stmt->fetchAll();

    $winds = [];
    $sinSum = 0.0;
    $cosSum = 0.0;
    $dirCount = 0;
    foreach ($w10Rows as $wr) {
        $w = $wr['wind'] !== null ? (float) $wr['wind'] : null;
        if ($w !== null) {
            $winds[] = $w;
        }
        if ($wr['dir'] !== null && ($w === null || $w > 0.0)) {
            $rad = deg2rad((float) $wr['dir']);
            $sinSum += sin($rad);
            $cosSum += cos($rad);
            $dirCount++;
        }
    }

    $windAvg = $winds !== [] ? round(array_sum($winds) / count($winds), 1) : ($lastRow['wind'] !== null ? (float) $lastRow['wind'] : null);
    $dirAvg = $lastRow['dir'] !== null ? (int) $lastRow['dir'] : null;
    if ($dirCount > 0 && (abs($sinSum) > 1e-6 || abs($cosSum) > 1e-6)) {
        $deg = rad2deg(atan2($sinSum / $dirCount, $cosSum / $dirCount));
        $dirAvg = (((int) round($deg)) % 360 + 360) % 360;
    }

    $current = [
        'timestamp'   => $lastTs,
        'iso_time'    => date('c', $lastTs),
        'date'        => (string) $lastRow['date_local'],
        'time'        => date('H:i:s', $lastTs),
        'station_id'  => $lastRow['station_id'],
        'temp'        => $lastRow['temp'] !== null ? (float) $lastRow['temp'] : null,
        'hum'         => $lastRow['hum'] !== null ? (float) $lastRow['hum'] : null,
        'pres'        => $lastRow['pres'] !== null ? (float) $lastRow['pres'] : null,
        'wind'        => $lastRow['wind'] !== null ? (float) $lastRow['wind'] : null,
        'wind_avg'    => $windAvg,
        'gust'        => $lastRow['gust'] !== null ? (float) $lastRow['gust'] : null,
        'dir'         => $lastRow['dir'] !== null ? (int) $lastRow['dir'] : null,
        'dir_avg'     => $dirAvg,
        'rain_daily'  => $lastRow['rain_daily'] !== null ? (float) $lastRow['rain_daily'] : null,
        'rain_rate'   => $lastRow['rain_rate'] !== null ? (float) $lastRow['rain_rate'] : null,
        'dew'         => $lastRow['dew'] !== null ? (float) $lastRow['dew'] : null,
        'chill'       => $lastRow['chill'] !== null ? (float) $lastRow['chill'] : null,
        'heat'        => $lastRow['heat'] !== null ? (float) $lastRow['heat'] : null,
        'indoor_temp' => $lastRow['indoor_temp'] !== null ? (float) $lastRow['indoor_temp'] : null,
        'indoor_hum'  => $lastRow['indoor_hum'] !== null ? (float) $lastRow['indoor_hum'] : null,
        'indoor_dew'  => $lastRow['indoor_dew'] !== null ? (float) $lastRow['indoor_dew'] : null,
        'indoor_heat' => $lastRow['indoor_heat'] !== null ? (float) $lastRow['indoor_heat'] : null,
        'uv'          => $lastRow['uv'] !== null ? (float) $lastRow['uv'] : null,
        'solar'       => $lastRow['solar'] !== null ? (float) $lastRow['solar'] : null,
        'et'          => $lastRow['et'] !== null ? (float) $lastRow['et'] : null,
    ];
}

// 2. Agrégats Jour / Mois / Année depuis la table indexée `daily_stats`
$currentYearMonth = substr($todayDate, 0, 7);
$currentYear = substr($todayDate, 0, 4);

$yearStatsStmt = $pdo->prepare('SELECT * FROM daily_stats WHERE date_local LIKE :y ORDER BY date_local ASC');
$yearStatsStmt->execute([':y' => $currentYear . '-%']);
$yearRows = $yearStatsStmt->fetchAll();

$todayList = [];
$monthList = [];
foreach ($yearRows as $dr) {
    if ($dr['date_local'] === $todayDate) {
        $todayList[] = $dr;
    }
    if (str_starts_with((string) $dr['date_local'], $currentYearMonth)) {
        $monthList[] = $dr;
    }
}

$todaySummary = $todayList[0] ?? null;

$selSumStmt = $pdo->prepare('SELECT * FROM daily_stats WHERE date_local = :d LIMIT 1');
$selSumStmt->execute([':d' => $requestedDate]);
$selectedSummary = $selSumStmt->fetch() ?: null;

$periods = [
    'daily'   => agregerPeriodeSqlite($todayList),
    'monthly' => agregerPeriodeSqlite($monthList),
    'yearly'  => agregerPeriodeSqlite($yearRows),
];

// 3. Relevés de la journée sélectionnée (pour l'historique compact, la rose des vents et l'évolution Jour)
$dayReadingsStmt = $pdo->prepare(
    'SELECT timestamp AS t, temp, hum, pres, wind, gust, dir, rain_daily AS rain, dew
     FROM readings
     WHERE date_local = :d
     ORDER BY timestamp ASC'
);
$dayReadingsStmt->execute([':d' => $requestedDate]);
$rawDayRows = $dayReadingsStmt->fetchAll();

$history = [];
$sectorCounts = array_fill(0, 16, 0);
$sectorSpeedSums = array_fill(0, 16, 0.0);
$sectorSpeedCounts = array_fill(0, 16, 0);
$totalDirectional = 0;

foreach ($rawDayRows as $r) {
    $entry = [
        't'    => (int) $r['t'],
        'temp' => $r['temp'] !== null ? (float) $r['temp'] : null,
        'hum'  => $r['hum'] !== null ? (float) $r['hum'] : null,
        'pres' => $r['pres'] !== null ? (float) $r['pres'] : null,
        'wind' => $r['wind'] !== null ? (float) $r['wind'] : null,
        'gust' => $r['gust'] !== null ? (float) $r['gust'] : null,
        'dir'  => $r['dir'] !== null ? (int) $r['dir'] : null,
        'rain' => $r['rain'] !== null ? (float) $r['rain'] : null,
        'dew'  => $r['dew'] !== null ? (float) $r['dew'] : null,
    ];
    $history[] = $entry;

    if ($entry['dir'] !== null) {
        $deg = fmod(((float) $entry['dir']) + 360.0, 360.0);
        $sec = ((int) round($deg / 22.5)) % 16;
        $w = $entry['wind'] ?? 0.0;
        $sectorCounts[$sec]++;
        $totalDirectional++;
        $sectorSpeedSums[$sec] += $w;
        $sectorSpeedCounts[$sec]++;
    }
}

$distPct = [];
$avgSpeedBySector = [];
for ($i = 0; $i < 16; $i++) {
    $distPct[$i] = $totalDirectional > 0 ? round(($sectorCounts[$i] / $totalDirectional) * 100.0, 1) : 0.0;
    $avgSpeedBySector[$i] = $sectorSpeedCounts[$i] > 0 ? round($sectorSpeedSums[$i] / $sectorSpeedCounts[$i], 1) : 0.0;
}

$windRose = [
    'distribution_pct' => $distPct,
    'avg_speed_kmh'    => $avgSpeedBySector,
    'samples'          => $totalDirectional,
];

// 4. Construction des séries d'évolution (day / week / month)
$evolutionSeries = [];
if ($period === 'day') {
    $buckets = [];
    foreach ($history as $row) {
        $hourKey = date('H:00', $row['t']);
        if (!isset($buckets[$hourKey])) {
            $buckets[$hourKey] = ['label' => $hourKey, 'temps' => [], 'hums' => [], 'press' => [], 'winds' => [], 'gusts' => [], 'rain' => null];
        }
        if ($row['temp'] !== null) {
            $buckets[$hourKey]['temps'][] = $row['temp'];
        }
        if ($row['hum'] !== null) {
            $buckets[$hourKey]['hums'][] = $row['hum'];
        }
        if ($row['pres'] !== null) {
            $buckets[$hourKey]['press'][] = $row['pres'];
        }
        if ($row['wind'] !== null) {
            $buckets[$hourKey]['winds'][] = $row['wind'];
        }
        if ($row['gust'] !== null) {
            $buckets[$hourKey]['gusts'][] = $row['gust'];
        }
        if ($row['rain'] !== null) {
            $buckets[$hourKey]['rain'] = $buckets[$hourKey]['rain'] === null ? $row['rain'] : max($buckets[$hourKey]['rain'], $row['rain']);
        }
    }

    if (count($buckets) <= 2 && count($history) > 1) {
        foreach ([5, 1, 0] as $granularityMin) {
            $buckets = [];
            foreach ($history as $row) {
                $ts = $row['t'];
                if ($granularityMin > 0) {
                    $slotMin = (int) (floor(((int) date('i', $ts)) / $granularityMin) * $granularityMin);
                    $slotKey = date('H:', $ts) . str_pad((string) $slotMin, 2, '0', STR_PAD_LEFT);
                } else {
                    $slotKey = date('H:i:s', $ts);
                }
                if (!isset($buckets[$slotKey])) {
                    $buckets[$slotKey] = ['label' => $slotKey, 'temps' => [], 'hums' => [], 'press' => [], 'winds' => [], 'gusts' => [], 'rain' => null];
                }
                if ($row['temp'] !== null) {
                    $buckets[$slotKey]['temps'][] = $row['temp'];
                }
                if ($row['hum'] !== null) {
                    $buckets[$slotKey]['hums'][] = $row['hum'];
                }
                if ($row['pres'] !== null) {
                    $buckets[$slotKey]['press'][] = $row['pres'];
                }
                if ($row['wind'] !== null) {
                    $buckets[$slotKey]['winds'][] = $row['wind'];
                }
                if ($row['gust'] !== null) {
                    $buckets[$slotKey]['gusts'][] = $row['gust'];
                }
                if ($row['rain'] !== null) {
                    $buckets[$slotKey]['rain'] = $buckets[$slotKey]['rain'] === null ? $row['rain'] : max($buckets[$slotKey]['rain'], $row['rain']);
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

    if ($targetDates !== []) {
        $minDate = min($targetDates);
        $maxDate = max($targetDates);
        $rangeStmt = $pdo->prepare('SELECT * FROM daily_stats WHERE date_local >= :dmin AND date_local <= :dmax');
        $rangeStmt->execute([':dmin' => $minDate, ':dmax' => $maxDate]);
        $rangeMap = [];
        foreach ($rangeStmt->fetchAll() as $sr) {
            $rangeMap[(string) $sr['date_local']] = $sr;
        }

        foreach ($targetDates as $dIso) {
            $shortLabel = substr($dIso, 8, 2) . '/' . substr($dIso, 5, 2);
            $dStat = $rangeMap[$dIso] ?? null;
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

            $tMin = $dStat['temp_min'] !== null ? (float) $dStat['temp_min'] : null;
            $tMax = $dStat['temp_max'] !== null ? (float) $dStat['temp_max'] : null;
            $tAvg = ((int) $dStat['temp_cnt'] > 0)
                ? round(((float) $dStat['temp_sum']) / ((int) $dStat['temp_cnt']), 1)
                : (($tMin !== null && $tMax !== null) ? round(($tMin + $tMax) / 2.0, 1) : null);

            $hMin = $dStat['hum_min'] !== null ? (float) $dStat['hum_min'] : null;
            $hMax = $dStat['hum_max'] !== null ? (float) $dStat['hum_max'] : null;
            $hAvg = ((int) $dStat['hum_cnt'] > 0)
                ? round(((float) $dStat['hum_sum']) / ((int) $dStat['hum_cnt']), 1)
                : (($hMin !== null && $hMax !== null) ? round(($hMin + $hMax) / 2.0, 1) : null);

            $pMin = $dStat['pres_min'] !== null ? (float) $dStat['pres_min'] : null;
            $pMax = $dStat['pres_max'] !== null ? (float) $dStat['pres_max'] : null;
            $pAvg = ((int) $dStat['pres_cnt'] > 0)
                ? round(((float) $dStat['pres_sum']) / ((int) $dStat['pres_cnt']), 1)
                : (($pMin !== null && $pMax !== null) ? round(($pMin + $pMax) / 2.0, 1) : null);

            $wAvg = ((int) $dStat['wind_cnt'] > 0)
                ? round(((float) $dStat['wind_sum']) / ((int) $dStat['wind_cnt']), 1)
                : ($dStat['wind_max'] !== null ? (float) $dStat['wind_max'] : null);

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
                'gust_max' => $dStat['gust_max'] !== null ? (float) $dStat['gust_max'] : null,
                'rain'     => $dStat['rain_total'] !== null ? (float) $dStat['rain_total'] : 0.0,
            ];
        }
    }
}

// 5. Liste des dates disponibles & diagnostic
$availStmt = $pdo->query('SELECT date_local FROM daily_stats ORDER BY date_local ASC');
$availableDates = $availStmt ? $availStmt->fetchAll(PDO::FETCH_COLUMN) : [];

$lastDiagnostic = null;
$rawDiag = lireMeta($pdo, 'last_diagnostic');
if ($rawDiag !== null && $rawDiag !== '') {
    $decodedDiag = json_decode($rawDiag, true);
    if (is_array($decodedDiag)) {
        $lastDiagnostic = $decodedDiag;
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

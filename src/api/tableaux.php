<?php

declare(strict_types=1);

/**
 * Endpoint JSON alimentant l'onglet « Tableaux & Résumé » (inspiré des tableaux climatologiques StatIC / Infoclimat) :
 * - Vue Journalière (« Par heure » : pas de 30 min, 1 h ou relevés bruts) + Résumé climatologique complet
 *   (Tn, Tx, records mensuels, Rafale max, Cumul maxi en 1h, Cumul du jour, DJU Chauffe/Froid base 18 °C,
 *    et graphique de climatologie à barres flottantes Tn–Tx).
 * - Vue Mensuelle (« Par journée » : tous les jours du mois avec Tn, Tx, Précip., Rafale max + secteur directionnel,
 *   icônes horaires du temps observé et bilan mensuel).
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../forecast.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$now = time();
$todayDate = date('Y-m-d', $now);
$currentMonth = substr($todayDate, 0, 7);

$MOIS_FR = [
    '01' => 'janvier',
    '02' => 'février',
    '03' => 'mars',
    '04' => 'avril',
    '05' => 'mai',
    '06' => 'juin',
    '07' => 'juillet',
    '08' => 'août',
    '09' => 'septembre',
    '10' => 'octobre',
    '11' => 'novembre',
    '12' => 'décembre',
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

$CARDINAUX_16 = ['N', 'NNE', 'NE', 'ENE', 'E', 'ESE', 'SE', 'SSE', 'S', 'SSO', 'SO', 'OSO', 'O', 'ONO', 'NO', 'NNO'];

// Validation de ?date=YYYY-MM-DD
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
    echo json_encode(['ok' => false, 'error' => 'Date invalide (attendu YYYY-MM-DD).'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($requestedDate > $todayDate) {
    $requestedDate = $todayDate;
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $todayDate);
}

// Validation de ?month=YYYY-MM
$requestedMonth = isset($_GET['month']) && is_string($_GET['month']) ? trim($_GET['month']) : substr($requestedDate, 0, 7);
if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requestedMonth) !== 1) {
    $requestedMonth = substr($requestedDate, 0, 7);
}
if ($requestedMonth > $currentMonth) {
    $requestedMonth = $currentMonth;
}

// Validation du pas horaire ?step=30|60|raw
$stepParam = isset($_GET['step']) && is_string($_GET['step']) ? strtolower(trim($_GET['step'])) : '30';
if (!in_array($stepParam, ['30', '60', 'raw'], true)) {
    $stepParam = '30';
}

/**
 * Calcule les Degrés Jour Unifiés (DJU) selon la méthode officielle Météo-France / COSTIC
 * (« professionnels de l'énergie », base 18 °C) :
 * - DJC : Degrés-jours de chauffe
 * - DJF : Degrés-jours de froid (climatisation)
 *
 * @return array{djc: float, djf: float}|null
 */
function calculerDjuCostic(?float $tn, ?float $tx, float $base = 18.0): ?array
{
    if ($tn === null || $tx === null) {
        return null;
    }

    $tmoy = ($tn + $tx) / 2.0;

    if ($tx <= $tn) {
        return [
            'djc' => round(max(0.0, $base - $tmoy), 1),
            'djf' => round(max(0.0, $tmoy - $base), 1),
        ];
    }

    // Chauffage (DJC)
    if ($base >= $tx) {
        $djc = $base - $tmoy;
    } elseif ($tn >= $base) {
        $djc = 0.0;
    } else {
        $ratio = ($base - $tn) / ($tx - $tn);
        $djc = ($base - $tn) * (0.08 + 0.42 * $ratio);
    }

    // Refroidissement / Froid (DJF)
    if ($tx <= $base) {
        $djf = 0.0;
    } elseif ($tn >= $base) {
        $djf = $tmoy - $base;
    } else {
        $ratioF = ($tx - $base) / ($tx - $tn);
        $djf = ($tx - $base) * (0.08 + 0.42 * $ratioF);
    }

    return [
        'djc' => round(max(0.0, $djc), 1),
        'djf' => round(max(0.0, $djf), 1),
    ];
}

/**
 * Formate une date ISO `YYYY-MM-DD` en `JJ/MM/AAAA`.
 */
function formaterDateCourteFr(?string $iso): ?string
{
    if ($iso === null || strlen($iso) !== 10) {
        return null;
    }
    return substr($iso, 8, 2) . '/' . substr($iso, 5, 2) . '/' . substr($iso, 0, 4);
}

/**
 * Convertit un angle en degrés (0–360) en secteur `0..15` et étiquette cardinale française.
 *
 * @param list<string> $cardinaux
 * @return array{sector: int|null, cardinal: string|null}
 */
function convertirDirectionSecteur(?int $deg, array $cardinaux): array
{
    if ($deg === null) {
        return ['sector' => null, 'cardinal' => null];
    }
    $norm = fmod(((float) $deg) + 360.0, 360.0);
    $sec = ((int) round($norm / 22.5)) % 16;
    return ['sector' => $sec, 'cardinal' => $cardinaux[$sec]];
}

/**
 * Calcule la pluie tombée sur les 60 minutes précédant `$targetTs` à partir d'une liste triée de relevés.
 * Gère proprement la remise à zéro du cumul journalier `rain_daily` à minuit.
 *
 * @param list<array<string, mixed>> $extRows Relevés triés par timestamp croissant (incluant la fin de J-1)
 */
function calculerPluieGlissante1h(array $extRows, int $endIdx, int $targetTs): ?float
{
    $cutoff = $targetTs - 3600;
    $hasRainData = false;
    $totalDelta = 0.0;
    $prevRain = null;
    $prevDate = null;

    // Trouver le point de départ juste avant ou à $cutoff
    $startIdx = $endIdx;
    while ($startIdx > 0 && (int) $extRows[$startIdx - 1]['timestamp'] >= $cutoff) {
        $startIdx--;
    }
    if ($startIdx > 0 && ($targetTs - (int) $extRows[$startIdx - 1]['timestamp']) <= 5400) {
        $startIdx--;
    }

    for ($i = $startIdx; $i <= $endIdx; $i++) {
        $r = $extRows[$i];
        if ($r['rain_daily'] === null) {
            continue;
        }
        $hasRainData = true;
        $curRain = (float) $r['rain_daily'];
        $curDate = (string) $r['date_local'];

        if ($prevRain !== null) {
            if ($curDate !== $prevDate || $curRain + 0.05 < $prevRain) {
                // Passage de minuit ou remise à zéro du compteur journalier
                $totalDelta += max(0.0, $curRain);
            } else {
                $totalDelta += max(0.0, $curRain - $prevRain);
            }
        }
        $prevRain = $curRain;
        $prevDate = $curDate;
    }

    return $hasRainData ? round($totalDelta, 2) : null;
}

/**
 * Détermine la tendance barométrique (`rising`, `falling`, `steady`) par comparaison avec ~1h à 3h plus tôt.
 *
 * @param list<array<string, mixed>> $extRows
 */
function calculerTendancePression(array $extRows, int $endIdx, int $targetTs, ?float $currentPres): ?string
{
    if ($currentPres === null) {
        return null;
    }

    $refPres = null;
    // Chercher idéalement un relevé vieux de 1h30 à 3h, sinon au moins 30 min
    for ($i = $endIdx - 1; $i >= 0; $i--) {
        $dt = $targetTs - (int) $extRows[$i]['timestamp'];
        if ($dt > 11400) {
            break;
        }
        if ($extRows[$i]['pres'] !== null && $dt >= 1800) {
            $refPres = (float) $extRows[$i]['pres'];
            if ($dt >= 5400) {
                break;
            }
        }
    }

    if ($refPres === null) {
        return 'steady';
    }

    $diff = $currentPres - $refPres;
    if ($diff >= 0.5) {
        return 'rising';
    }
    if ($diff <= -0.5) {
        return 'falling';
    }
    return 'steady';
}

try {
    $pdo = ouvrirBaseDeDonnees();
    synchroniserPrevisions14Jours($pdo, false, 4);
} catch (Throwable) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Impossible d\'ouvrir la base SQLite.'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ==========================================================================
   PARTIE 1 : VUE JOURNALIÈRE (Tableau horaire / demi-horaire + Résumé & DJU)
   ========================================================================== */

$dayNum = (int) substr($requestedDate, 8, 2);
$monthCode = substr($requestedDate, 5, 2);
$yearCode = substr($requestedDate, 0, 4);
$monthNameFr = $MOIS_FR[$monthCode] ?? $monthCode;
$weekdayIdx = (int) date('N', strtotime($requestedDate . ' 12:00:00'));
$weekdayNameFr = $JOURS_SEMAINE_FR[$weekdayIdx] ?? '';
$dayFullLabelFr = trim($weekdayNameFr . ' ' . $dayNum . ' ' . $monthNameFr . ' ' . $yearCode);

// Résumé journalier de la date sélectionnée
$dayStatStmt = $pdo->prepare('SELECT * FROM daily_stats WHERE date_local = :d LIMIT 1');
$dayStatStmt->execute([':d' => $requestedDate]);
$dayStat = $dayStatStmt->fetch() ?: null;

// Relevés de la journée + 3h avant minuit (pour pression et cumul glissant 1h à minuit)
$dayStartTs = (int) strtotime($requestedDate . ' 00:00:00');
$dayEndTs = (int) strtotime($requestedDate . ' 23:59:59');

$extStmt = $pdo->prepare(
    'SELECT timestamp, date_local, temp, hum, pres, wind, gust, dir, rain_daily, rain_rate, dew, chill, heat, solar, uv
     FROM readings
     WHERE timestamp >= :t_from AND timestamp <= :t_to
     ORDER BY timestamp ASC'
);
$extStmt->execute([
    ':t_from' => $dayStartTs - 11400,
    ':t_to'   => $dayEndTs,
]);
$extRows = $extStmt->fetchAll();

// Séparer les indices appartenant exactement à $requestedDate
$dayIndices = [];
$rainMax1h = null;
$peakGustVal = -1.0;
$peakGustDir = null;
$peakGustTime = null;

foreach ($extRows as $idx => $r) {
    if ((string) $r['date_local'] !== $requestedDate) {
        continue;
    }
    $dayIndices[] = $idx;

    $ts = (int) $r['timestamp'];
    $r1h = calculerPluieGlissante1h($extRows, $idx, $ts);
    if ($r1h !== null) {
        $rainMax1h = $rainMax1h === null ? $r1h : max($rainMax1h, $r1h);
    }

    $g = $r['gust'] !== null ? (float) $r['gust'] : ($r['wind'] !== null ? (float) $r['wind'] : null);
    if ($g !== null && $g >= $peakGustVal) {
        $peakGustVal = $g;
        $peakGustDir = $r['dir'] !== null ? (int) $r['dir'] : $peakGustDir;
        $peakGustTime = date('H:i', $ts);
    }
}

// Construction des lignes horaires / demi-horaires / brutes
$hourlyRows = [];

if ($stepParam === 'raw') {
    // Relevés individuels (les plus récents en haut)
    $slicedIndices = count($dayIndices) > 400 ? array_slice($dayIndices, -400) : $dayIndices;
    foreach (array_reverse($slicedIndices) as $idx) {
        $r = $extRows[$idx];
        $ts = (int) $r['timestamp'];
        $temp = $r['temp'] !== null ? round((float) $r['temp'], 1) : null;
        $chill = $r['chill'] !== null ? (float) $r['chill'] : null;
        $heat = $r['heat'] !== null ? (float) $r['heat'] : null;
        $bio = ($temp !== null && $temp >= 26.7 && $heat !== null) ? round($heat, 1) : ($chill !== null ? round($chill, 1) : $temp);
        $pres = $r['pres'] !== null ? round((float) $r['pres'], 1) : null;
        $dir = $r['dir'] !== null ? (int) $r['dir'] : null;
        $dirInfo = convertirDirectionSecteur($dir, $CARDINAUX_16);
        $rain1h = calculerPluieGlissante1h($extRows, $idx, $ts);
        $rainRate = $r['rain_rate'] !== null ? round((float) $r['rain_rate'], 2) : null;
        $solar = $r['solar'] !== null ? round((float) $r['solar'], 1) : null;

        $weatherIcon = null;
        if (($rainRate !== null && $rainRate > 0.0) || ($rain1h !== null && $rain1h > 0.0)) {
            $weatherIcon = 'rain';
        } elseif ($solar !== null && $solar >= 120.0) {
            $weatherIcon = 'sun';
        }

        $hourlyRows[] = [
            'time_label'    => date('H\hi:s', $ts),
            'timestamp'     => $ts,
            'temp'          => $temp,
            'weather_icon'  => $weatherIcon,
            'rain_1h'       => $rain1h,
            'show_rain_1h'  => $rain1h !== null && $rain1h > 0.0,
            'rain_rate'     => $rainRate,
            'wind'          => $r['wind'] !== null ? round((float) $r['wind'], 1) : null,
            'gust'          => $r['gust'] !== null ? round((float) $r['gust'], 1) : null,
            'dir'           => $dir,
            'dir_cardinal'  => $dirInfo['cardinal'],
            'hum'           => $r['hum'] !== null ? (int) round((float) $r['hum']) : null,
            'bio'           => $bio,
            'dew'           => $r['dew'] !== null ? round((float) $r['dew'], 1) : null,
            'pres'          => $pres,
            'pres_trend'    => calculerTendancePression($extRows, $idx, $ts, $pres),
            'solar'         => $solar,
        ];
    }
} else {
    // Regroupement par créneaux de 30 minutes (00h00, 00h30, ..., 23h30) ou 60 minutes (00h00, 01h00, ..., 23h00)
    $stepMin = $stepParam === '60' ? 60 : 30;
    $slots = [];

    foreach ($dayIndices as $idx) {
        $r = $extRows[$idx];
        $ts = (int) $r['timestamp'];
        $h = (int) date('G', $ts);
        $m = (int) date('i', $ts);
        $totalMin = $h * 60 + $m;
        $slotStartMin = (int) (floor($totalMin / $stepMin) * $stepMin);

        if (!isset($slots[$slotStartMin])) {
            $slotH = intdiv($slotStartMin, 60);
            $slotM = $slotStartMin % 60;
            $slots[$slotStartMin] = [
                'slot_min' => $slotStartMin,
                'label'    => sprintf('%02dh%02d', $slotH, $slotM),
                'is_hour'  => ($slotM === 0),
                'indices'  => [],
            ];
        }
        $slots[$slotStartMin]['indices'][] = $idx;
    }

    krsort($slots); // Ordre antéchronologique (comme Infoclimat : heure la plus récente en haut)

    foreach ($slots as $slot) {
        $indices = $slot['indices'];
        $lastIdx = $indices[count($indices) - 1];
        $lastR = $extRows[$lastIdx];
        $lastTs = (int) $lastR['timestamp'];

        $temps = [];
        $hums = [];
        $dews = [];
        $bios = [];
        $press = [];
        $winds = [];
        $maxGust = null;
        $maxSolar = null;
        $maxRainRate = null;
        $sinSum = 0.0;
        $cosSum = 0.0;
        $dirCnt = 0;
        $fallbackDir = null;

        foreach ($indices as $i) {
            $row = $extRows[$i];
            if ($row['temp'] !== null) {
                $tVal = (float) $row['temp'];
                $temps[] = $tVal;
                $cVal = $row['chill'] !== null ? (float) $row['chill'] : null;
                $hVal = $row['heat'] !== null ? (float) $row['heat'] : null;
                $bios[] = ($tVal >= 26.7 && $hVal !== null) ? $hVal : ($cVal ?? $tVal);
            }
            if ($row['hum'] !== null) {
                $hums[] = (float) $row['hum'];
            }
            if ($row['dew'] !== null) {
                $dews[] = (float) $row['dew'];
            }
            if ($row['pres'] !== null) {
                $press[] = (float) $row['pres'];
            }
            if ($row['wind'] !== null) {
                $winds[] = (float) $row['wind'];
            }
            $gVal = $row['gust'] !== null ? (float) $row['gust'] : ($row['wind'] !== null ? (float) $row['wind'] : null);
            if ($gVal !== null) {
                $maxGust = $maxGust === null ? $gVal : max($maxGust, $gVal);
            }
            if ($row['solar'] !== null) {
                $maxSolar = $maxSolar === null ? (float) $row['solar'] : max($maxSolar, (float) $row['solar']);
            }
            if ($row['rain_rate'] !== null) {
                $maxRainRate = $maxRainRate === null ? (float) $row['rain_rate'] : max($maxRainRate, (float) $row['rain_rate']);
            }
            if ($row['dir'] !== null) {
                $fallbackDir = (int) $row['dir'];
                $wWeight = ($row['wind'] !== null && (float) $row['wind'] > 0.0) ? (float) $row['wind'] : 1.0;
                $rad = deg2rad((float) $row['dir']);
                $sinSum += sin($rad) * $wWeight;
                $cosSum += cos($rad) * $wWeight;
                $dirCnt++;
            }
        }

        $avgDir = $fallbackDir;
        if ($dirCnt > 0 && (abs($sinSum) > 1e-6 || abs($cosSum) > 1e-6)) {
            $avgDir = (((int) round(rad2deg(atan2($sinSum, $cosSum)))) % 360 + 360) % 360;
        }
        $dirInfo = convertirDirectionSecteur($avgDir, $CARDINAUX_16);

        $slotPres = $press !== [] ? round(array_sum($press) / count($press), 1) : null;
        $rain1h = calculerPluieGlissante1h($extRows, $lastIdx, $lastTs);

        $weatherIcon = null;
        if (($rain1h !== null && $rain1h > 0.0) || ($maxRainRate !== null && $maxRainRate > 0.0)) {
            $weatherIcon = 'rain';
        } elseif ($maxSolar !== null && $maxSolar >= 120.0) {
            $weatherIcon = 'sun';
        }

        $hourlyRows[] = [
            'time_label'    => $slot['label'],
            'timestamp'     => $lastTs,
            'temp'          => $temps !== [] ? round(array_sum($temps) / count($temps), 1) : null,
            'weather_icon'  => $weatherIcon,
            'rain_1h'       => $rain1h,
            'show_rain_1h'  => $slot['is_hour'] || ($rain1h !== null && $rain1h > 0.0),
            'rain_rate'     => $maxRainRate !== null ? round($maxRainRate, 2) : null,
            'wind'          => $winds !== [] ? round(array_sum($winds) / count($winds), 1) : null,
            'gust'          => $maxGust !== null ? round($maxGust, 1) : null,
            'dir'           => $avgDir,
            'dir_cardinal'  => $dirInfo['cardinal'],
            'hum'           => $hums !== [] ? (int) round(array_sum($hums) / count($hums)) : null,
            'bio'           => $bios !== [] ? round(array_sum($bios) / count($bios), 1) : null,
            'dew'           => $dews !== [] ? round(array_sum($dews) / count($dews), 1) : null,
            'pres'          => $slotPres,
            'pres_trend'    => calculerTendancePression($extRows, $lastIdx, $lastTs, $slotPres),
            'solar'         => $maxSolar !== null ? round($maxSolar, 1) : null,
        ];
    }
}

// Records historiques en SQLite pour ce mois calendaire (ex: tous les mois de décembre)
$recTxMaxStmt = $pdo->prepare(
    'SELECT temp_max AS val, date_local FROM daily_stats WHERE substr(date_local, 6, 2) = :mm AND temp_max IS NOT NULL ORDER BY temp_max DESC, date_local DESC LIMIT 1'
);
$recTxMaxStmt->execute([':mm' => $monthCode]);
$recTxMax = $recTxMaxStmt->fetch() ?: null;

$recTxMinStmt = $pdo->prepare(
    'SELECT temp_max AS val, date_local FROM daily_stats WHERE substr(date_local, 6, 2) = :mm AND temp_max IS NOT NULL ORDER BY temp_max ASC, date_local DESC LIMIT 1'
);
$recTxMinStmt->execute([':mm' => $monthCode]);
$recTxMin = $recTxMinStmt->fetch() ?: null;

$recTnMinStmt = $pdo->prepare(
    'SELECT temp_min AS val, date_local FROM daily_stats WHERE substr(date_local, 6, 2) = :mm AND temp_min IS NOT NULL ORDER BY temp_min ASC, date_local DESC LIMIT 1'
);
$recTnMinStmt->execute([':mm' => $monthCode]);
$recTnMin = $recTnMinStmt->fetch() ?: null;

$recTnMaxStmt = $pdo->prepare(
    'SELECT temp_min AS val, date_local FROM daily_stats WHERE substr(date_local, 6, 2) = :mm AND temp_min IS NOT NULL ORDER BY temp_min DESC, date_local DESC LIMIT 1'
);
$recTnMaxStmt->execute([':mm' => $monthCode]);
$recTnMax = $recTnMaxStmt->fetch() ?: null;

$tnDay = is_array($dayStat) && $dayStat['temp_min'] !== null ? (float) $dayStat['temp_min'] : null;
$txDay = is_array($dayStat) && $dayStat['temp_max'] !== null ? (float) $dayStat['temp_max'] : null;
$djuDay = calculerDjuCostic($tnDay, $txDay, 18.0);
$peakGustDirInfo = convertirDirectionSecteur($peakGustDir, $CARDINAUX_16);

// Prévision sauvegardée pour la date sélectionnée
$dayFcStmt = $pdo->prepare('SELECT * FROM forecasts WHERE date_local = :d LIMIT 1');
$dayFcStmt->execute([':d' => $requestedDate]);
$dayFcRow = $dayFcStmt->fetch();
$dayForecast = is_array($dayFcRow) ? formaterLignePrevision($dayFcRow) : null;

$daySummary = [
    'has_data'      => is_array($dayStat) || $dayIndices !== [],
    'date'          => $requestedDate,
    'label_fr'      => $dayFullLabelFr,
    'month_name_fr' => $monthNameFr,
    'temp_max'      => $txDay,
    'temp_max_time' => is_array($dayStat) ? $dayStat['temp_max_time'] : null,
    'temp_min'      => $tnDay,
    'temp_min_time' => is_array($dayStat) ? $dayStat['temp_min_time'] : null,
    'gust_max'      => is_array($dayStat) && $dayStat['gust_max'] !== null
        ? (float) $dayStat['gust_max']
        : ($peakGustVal >= 0.0 ? round($peakGustVal, 1) : null),
    'gust_max_time' => is_array($dayStat) && $dayStat['gust_max_time'] !== null ? $dayStat['gust_max_time'] : $peakGustTime,
    'gust_dir'      => $peakGustDir,
    'gust_cardinal' => $peakGustDirInfo['cardinal'],
    'rain_max_1h'   => $rainMax1h,
    'rain_total'    => is_array($dayStat) && $dayStat['rain_total'] !== null ? (float) $dayStat['rain_total'] : null,
    'sun_hours'     => is_array($dayStat) && $dayStat['solar_max'] !== null ? round((float) $dayStat['sun_hours'], 1) : null,
    'dju'           => $djuDay,
    'forecast'      => $dayForecast,
    'month_records' => [
        'tx_max' => is_array($recTxMax) ? ['val' => (float) $recTxMax['val'], 'date' => formaterDateCourteFr((string) $recTxMax['date_local'])] : null,
        'tx_min' => is_array($recTxMin) ? ['val' => (float) $recTxMin['val'], 'date' => formaterDateCourteFr((string) $recTxMin['date_local'])] : null,
        'tn_min' => is_array($recTnMin) ? ['val' => (float) $recTnMin['val'], 'date' => formaterDateCourteFr((string) $recTnMin['date_local'])] : null,
        'tn_max' => is_array($recTnMax) ? ['val' => (float) $recTnMax['val'], 'date' => formaterDateCourteFr((string) $recTnMax['date_local'])] : null,
    ],
];

// Données pour le graphique à barres flottantes Tn–Tx (Climatologie du même jour par année + Jours du mois)
$mmdd = substr($requestedDate, 5, 5);
$climYearsStmt = $pdo->prepare(
    'SELECT substr(date_local, 1, 4) AS yr, date_local, temp_min, temp_max
     FROM daily_stats
     WHERE substr(date_local, 6, 5) = :mmdd AND temp_min IS NOT NULL AND temp_max IS NOT NULL
     ORDER BY date_local ASC'
);
$climYearsStmt->execute([':mmdd' => $mmdd]);
$sameDayYears = [];
foreach ($climYearsStmt->fetchAll() as $cy) {
    $sameDayYears[] = [
        'label'    => (string) $cy['yr'],
        'date'     => (string) $cy['date_local'],
        'temp_min' => round((float) $cy['temp_min'], 1),
        'temp_max' => round((float) $cy['temp_max'], 1),
    ];
}

// Plages Tn–Tx des 14 derniers jours jusqu'à la date sélectionnée (toujours riche même la 1re année)
$recentStart = $parsedDate->sub(new DateInterval('P13D'))->format('Y-m-d');
$recentClimStmt = $pdo->prepare(
    'SELECT date_local, temp_min, temp_max
     FROM daily_stats
     WHERE date_local >= :d1 AND date_local <= :d2 AND temp_min IS NOT NULL AND temp_max IS NOT NULL
     ORDER BY date_local ASC'
);
$recentClimStmt->execute([':d1' => $recentStart, ':d2' => $requestedDate]);
$recentDaysClim = [];
foreach ($recentClimStmt->fetchAll() as $rc) {
    $dIso = (string) $rc['date_local'];
    $recentDaysClim[] = [
        'label'    => ((int) substr($dIso, 8, 2)) . '/' . substr($dIso, 5, 2),
        'date'     => $dIso,
        'temp_min' => round((float) $rc['temp_min'], 1),
        'temp_max' => round((float) $rc['temp_max'], 1),
    ];
}

/* ==========================================================================
   PARTIE 2 : VUE MENSUELLE (« Par journée » avec comparaison Prévision / Réel)
   ========================================================================== */

$mYear = substr($requestedMonth, 0, 4);
$mCode = substr($requestedMonth, 5, 2);
$monthLabelFr = ($MOIS_FR[$mCode] ?? $mCode) . ' ' . $mYear;

$monthFirstObj = DateTimeImmutable::createFromFormat('!Y-m-d', $requestedMonth . '-01');
$daysInReqMonth = (int) $monthFirstObj->format('t');
$prevMonth = $monthFirstObj->sub(new DateInterval('P1M'))->format('Y-m');
$nextMonthCandidate = $monthFirstObj->add(new DateInterval('P1M'))->format('Y-m');
$monthStartIso = $requestedMonth . '-01';
$monthEndIso = $requestedMonth . '-' . str_pad((string) $daysInReqMonth, 2, '0', STR_PAD_LEFT);

$mStatsStmt = $pdo->prepare('SELECT * FROM daily_stats WHERE date_local >= :d1 AND date_local <= :d2 ORDER BY date_local ASC');
$mStatsStmt->execute([':d1' => $monthStartIso, ':d2' => $monthEndIso]);
$mStatsMap = [];
foreach ($mStatsStmt->fetchAll() as $ms) {
    $mStatsMap[(string) $ms['date_local']] = $ms;
}

// Prévisions quotidiennes sauvegardées sur ce mois
$mFcStmt = $pdo->prepare('SELECT * FROM forecasts WHERE date_local >= :d1 AND date_local <= :d2 ORDER BY date_local ASC');
$mFcStmt->execute([':d1' => $monthStartIso, ':d2' => $monthEndIso]);
$mForecastMap = [];
foreach ($mFcStmt->fetchAll() as $mfc) {
    $mForecastMap[(string) $mfc['date_local']] = formaterLignePrevision($mfc);
}

// Extraction légère sur `readings` du mois pour la direction de la rafale max et les icônes horaires de temps observé
$mReadStmt = $pdo->prepare(
    'SELECT timestamp, date_local, wind, gust, dir, rain_daily, rain_rate, solar
     FROM readings
     WHERE date_local >= :d1 AND date_local <= :d2
     ORDER BY timestamp ASC'
);
$mReadStmt->execute([':d1' => $monthStartIso, ':d2' => $monthEndIso]);

$dayExtra = [];
$prevRainByDay = [];

while ($mr = $mReadStmt->fetch()) {
    $dIso = (string) $mr['date_local'];
    $ts = (int) $mr['timestamp'];
    $hourTag = date('G', $ts) . 'h';

    if (!isset($dayExtra[$dIso])) {
        $dayExtra[$dIso] = [
            'max_gust'   => -1.0,
            'gust_dir'   => null,
            'rain_hours' => [],
            'sun_hours'  => [],
            'wind_hours' => [],
        ];
    }

    $g = $mr['gust'] !== null ? (float) $mr['gust'] : ($mr['wind'] !== null ? (float) $mr['wind'] : null);
    if ($g !== null && $g >= $dayExtra[$dIso]['max_gust']) {
        $dayExtra[$dIso]['max_gust'] = $g;
        if ($mr['dir'] !== null) {
            $dayExtra[$dIso]['gust_dir'] = (int) $mr['dir'];
        }
    }
    if ($g !== null && $g >= 50.0) {
        $dayExtra[$dIso]['wind_hours'][$hourTag] = true;
    }

    $rainDelta = 0.0;
    if ($mr['rain_daily'] !== null) {
        $curR = (float) $mr['rain_daily'];
        if (isset($prevRainByDay[$dIso]) && $curR > $prevRainByDay[$dIso] + 0.01) {
            $rainDelta = $curR - $prevRainByDay[$dIso];
        } elseif (!isset($prevRainByDay[$dIso]) && $curR > 0.0) {
            $rainDelta = $curR;
        }
        $prevRainByDay[$dIso] = $curR;
    }
    $rRate = $mr['rain_rate'] !== null ? (float) $mr['rain_rate'] : 0.0;
    if ($rainDelta >= 0.1 || $rRate > 0.0) {
        $dayExtra[$dIso]['rain_hours'][$hourTag] = true;
    }

    if ($mr['solar'] !== null && (float) $mr['solar'] >= 180.0) {
        $dayExtra[$dIso]['sun_hours'][$hourTag] = true;
    }
}

$monthDaysOut = [];
$tnSum = 0.0;
$tnCnt = 0;
$txSum = 0.0;
$txCnt = 0;
$tavgSum = 0.0;
$tavgCnt = 0;
$mTnMin = null;
$mTxMax = null;
$mRainTotal = 0.0;
$mRainDays = 0;
$mGustMax = null;
$mSunTotal = 0.0;
$mHasSun = false;
$mDjcTotal = 0.0;
$mDjfTotal = 0.0;

// Agrégats mensuels côté Prévisions (pour les colonnes Prévu et la ligne de bilan)
$fcTnSum = 0.0;
$fcTnCnt = 0;
$fcTxSum = 0.0;
$fcTxCnt = 0;
$fcTavgSum = 0.0;
$fcTavgCnt = 0;
$fcRainTotalAll = 0.0;
$fcHasRainAll = false;
$fcSunTotalAll = 0.0;
$fcHasSunAll = false;
$fcGustMaxAll = null;

// Agrégats de comparaison Prévision vs Réel sur les journées ayant les deux
$cmpDaysCount = 0;
$cmpAbsTempErrSum = 0.0;
$cmpAbsTempErrCnt = 0;
$cmpRealRainSum = 0.0;
$cmpFcRainSum = 0.0;
$cmpFcSunSum = 0.0;
$cmpRealSunSum = 0.0;
$cmpHasRealSun = false;

$lastDayToDisplay = ($requestedMonth === $currentMonth) ? (int) substr($todayDate, 8, 2) : $daysInReqMonth;

for ($d = 1; $d <= $lastDayToDisplay; $d++) {
    $dIso = $requestedMonth . '-' . str_pad((string) $d, 2, '0', STR_PAD_LEFT);
    $wIdx = (int) date('N', strtotime($dIso . ' 12:00:00'));
    $wLabel = ($JOURS_SEMAINE_FR[$wIdx] ?? '') . ' ' . $d;
    $ms = $mStatsMap[$dIso] ?? null;
    $ex = $dayExtra[$dIso] ?? null;
    $fc = $mForecastMap[$dIso] ?? null;

    if (is_array($fc)) {
        if ($fc['temp_min'] !== null) {
            $fcTnSum += (float) $fc['temp_min'];
            $fcTnCnt++;
        }
        if ($fc['temp_max'] !== null) {
            $fcTxSum += (float) $fc['temp_max'];
            $fcTxCnt++;
        }
        if ($fc['temp_avg'] !== null) {
            $fcTavgSum += (float) $fc['temp_avg'];
            $fcTavgCnt++;
        }
        if ($fc['precip_mm'] !== null) {
            $fcRainTotalAll = round($fcRainTotalAll + (float) $fc['precip_mm'], 1);
            $fcHasRainAll = true;
        }
        if ($fc['sunshine_hours'] !== null) {
            $fcSunTotalAll = round($fcSunTotalAll + (float) $fc['sunshine_hours'], 1);
            $fcHasSunAll = true;
        }
        if ($fc['gust_max'] !== null) {
            $fcGustMaxAll = $fcGustMaxAll === null ? (float) $fc['gust_max'] : max($fcGustMaxAll, (float) $fc['gust_max']);
        }
    }

    if (!is_array($ms)) {
        $monthDaysOut[] = [
            'date'          => $dIso,
            'day_num'       => $d,
            'label'         => $wLabel,
            'is_weekend'    => ($wIdx >= 6),
            'has_data'      => false,
            'temp_min'      => null,
            'temp_max'      => null,
            'temp_avg'      => null,
            'rain_total'    => null,
            'sun_hours'     => null,
            'gust_max'      => null,
            'gust_dir'      => null,
            'gust_sector'   => null,
            'gust_cardinal' => null,
            'djc'           => null,
            'events'        => [],
            'forecast'      => $fc,
        ];
        continue;
    }

    $tn = $ms['temp_min'] !== null ? round((float) $ms['temp_min'], 1) : null;
    $tx = $ms['temp_max'] !== null ? round((float) $ms['temp_max'], 1) : null;
    $tAvg = ((int) $ms['temp_cnt'] > 0)
        ? round(((float) $ms['temp_sum']) / ((int) $ms['temp_cnt']), 1)
        : (($tn !== null && $tx !== null) ? round(($tn + $tx) / 2.0, 1) : null);
    $rain = $ms['rain_total'] !== null ? round((float) $ms['rain_total'], 1) : 0.0;
    $sunHoursReal = $ms['solar_max'] !== null ? round((float) $ms['sun_hours'], 1) : null;
    $gust = $ms['gust_max'] !== null ? round((float) $ms['gust_max'], 1) : ($ms['wind_max'] !== null ? round((float) $ms['wind_max'], 1) : null);
    $gDir = is_array($ex) ? $ex['gust_dir'] : null;
    $gDirInfo = convertirDirectionSecteur($gDir, $CARDINAUX_16);
    $dju = calculerDjuCostic($tn, $tx, 18.0);

    if ($tn !== null) {
        $tnSum += $tn;
        $tnCnt++;
        $mTnMin = $mTnMin === null ? $tn : min($mTnMin, $tn);
    }
    if ($tx !== null) {
        $txSum += $tx;
        $txCnt++;
        $mTxMax = $mTxMax === null ? $tx : max($mTxMax, $tx);
    }
    if ($tAvg !== null) {
        $tavgSum += $tAvg;
        $tavgCnt++;
    }
    $mRainTotal = round($mRainTotal + $rain, 1);
    if ($rain >= 1.0) {
        $mRainDays++;
    }
    if ($sunHoursReal !== null) {
        $mHasSun = true;
        $mSunTotal = round($mSunTotal + $sunHoursReal, 1);
    }
    if ($gust !== null) {
        $mGustMax = $mGustMax === null ? $gust : max($mGustMax, $gust);
    }
    if ($dju !== null) {
        $mDjcTotal = round($mDjcTotal + $dju['djc'], 1);
        $mDjfTotal = round($mDjfTotal + $dju['djf'], 1);
    }

    // Statistiques de comparaison Prévision vs Réel sur les journées disposant des deux
    if (is_array($fc)) {
        $cmpDaysCount++;
        if ($tn !== null && $fc['temp_min'] !== null) {
            $cmpAbsTempErrSum += abs($tn - (float) $fc['temp_min']);
            $cmpAbsTempErrCnt++;
        }
        if ($tx !== null && $fc['temp_max'] !== null) {
            $cmpAbsTempErrSum += abs($tx - (float) $fc['temp_max']);
            $cmpAbsTempErrCnt++;
        }
        $cmpRealRainSum += $rain;
        if ($fc['precip_mm'] !== null) {
            $cmpFcRainSum += (float) $fc['precip_mm'];
        }
        if ($fc['sunshine_hours'] !== null) {
            $cmpFcSunSum += (float) $fc['sunshine_hours'];
        }
        if ($sunHoursReal !== null) {
            $cmpHasRealSun = true;
            $cmpRealSunSum += $sunHoursReal;
        }
    }

    // Construction des badges horaires "Temps observé" (pluie, vent fort, soleil)
    $events = [];
    if (is_array($ex)) {
        foreach (array_slice(array_keys($ex['rain_hours']), 0, 6) as $hTag) {
            $events[] = ['type' => 'rain', 'hour' => $hTag];
        }
        foreach (array_slice(array_keys($ex['wind_hours']), 0, 2) as $hTag) {
            $events[] = ['type' => 'wind', 'hour' => $hTag];
        }
        if ($events === [] && count($ex['sun_hours']) >= 2) {
            $events[] = ['type' => 'sun', 'hour' => count($ex['sun_hours']) . 'h☀'];
        }
    }

    $monthDaysOut[] = [
        'date'          => $dIso,
        'day_num'       => $d,
        'label'         => $wLabel,
        'is_weekend'    => ($wIdx >= 6),
        'has_data'      => true,
        'temp_min'      => $tn,
        'temp_min_time' => $ms['temp_min_time'],
        'temp_max'      => $tx,
        'temp_max_time' => $ms['temp_max_time'],
        'temp_avg'      => $tAvg,
        'rain_total'    => $rain,
        'sun_hours'     => $sunHoursReal,
        'gust_max'      => $gust,
        'gust_max_time' => $ms['gust_max_time'],
        'gust_dir'      => $gDir,
        'gust_sector'   => $gDirInfo['sector'],
        'gust_cardinal' => $gDirInfo['cardinal'],
        'djc'           => $dju !== null ? $dju['djc'] : null,
        'events'        => $events,
        'forecast'      => $fc,
    ];
}

// Liste des mois disponibles dans SQLite (incluant ceux avec prévisions archivées)
$monthsStmt = $pdo->query(
    'SELECT DISTINCT ym FROM (
        SELECT substr(date_local, 1, 7) AS ym FROM daily_stats
        UNION
        SELECT substr(date_local, 1, 7) AS ym FROM forecasts WHERE date_local <= ' . $pdo->quote($todayDate) . '
    ) ORDER BY ym DESC'
);
$rawMonths = $monthsStmt ? $monthsStmt->fetchAll(PDO::FETCH_COLUMN) : [];
if (!in_array($currentMonth, $rawMonths, true)) {
    array_unshift($rawMonths, $currentMonth);
}
if (!in_array($requestedMonth, $rawMonths, true)) {
    $rawMonths[] = $requestedMonth;
    rsort($rawMonths);
}
$availableMonths = [];
foreach ($rawMonths as $ym) {
    $mc = substr((string) $ym, 5, 2);
    $yr = substr((string) $ym, 0, 4);
    $availableMonths[] = [
        'value' => (string) $ym,
        'label' => ($MOIS_FR[$mc] ?? $mc) . ' ' . $yr,
    ];
}

$prevMCode = substr($prevMonth, 5, 2);
$nextMCode = substr($nextMonthCandidate, 5, 2);

echo json_encode([
    'ok'                => true,
    'today_date'        => $todayDate,
    'forecast_location' => FORECAST_LOCATION_NAME,
    'day_view'          => [
        'date'        => $requestedDate,
        'step'        => $stepParam,
        'summary'     => $daySummary,
        'climatology' => [
            'day_month_title' => 'Climatologie des ' . $dayNum . ' ' . $monthNameFr,
            'recent_title'    => 'Amplitudes Tn / Tx (14 derniers jours)',
            'same_day_years'  => $sameDayYears,
            'recent_days'     => $recentDaysClim,
        ],
        'rows'        => $hourlyRows,
    ],
    'month_view'        => [
        'month'            => $requestedMonth,
        'month_label'      => $monthLabelFr,
        'prev_month'       => $prevMonth,
        'prev_month_label' => mb_strtoupper(($MOIS_FR[$prevMCode] ?? $prevMCode) . ' ' . substr($prevMonth, 0, 4), 'UTF-8'),
        'next_month'       => $nextMonthCandidate,
        'next_month_label' => mb_strtoupper(($MOIS_FR[$nextMCode] ?? $nextMCode) . ' ' . substr($nextMonthCandidate, 0, 4), 'UTF-8'),
        'can_next'         => ($nextMonthCandidate <= $currentMonth),
        'available_months' => $availableMonths,
        'totals'           => [
            'days_measured'    => count($mStatsMap),
            'tn_avg'           => $tnCnt > 0 ? round($tnSum / $tnCnt, 1) : null,
            'tx_avg'           => $txCnt > 0 ? round($txSum / $txCnt, 1) : null,
            'tavg_avg'         => $tavgCnt > 0 ? round($tavgSum / $tavgCnt, 1) : null,
            'tn_min'           => $mTnMin,
            'tx_max'           => $mTxMax,
            'rain_total'       => $mRainTotal,
            'rain_days'        => $mRainDays,
            'sun_total'        => $mHasSun ? $mSunTotal : null,
            'gust_max'         => $mGustMax,
            'djc_total'        => round($mDjcTotal, 1),
            'djf_total'        => round($mDjfTotal, 1),
            'fc_tn_avg'        => $fcTnCnt > 0 ? round($fcTnSum / $fcTnCnt, 1) : null,
            'fc_tx_avg'        => $fcTxCnt > 0 ? round($fcTxSum / $fcTxCnt, 1) : null,
            'fc_tavg_avg'      => $fcTavgCnt > 0 ? round($fcTavgSum / $fcTavgCnt, 1) : null,
            'fc_rain_total'    => $fcHasRainAll ? $fcRainTotalAll : null,
            'fc_sun_total'     => $fcHasSunAll ? $fcSunTotalAll : null,
            'fc_gust_max'      => $fcGustMaxAll,
            'forecast_compare' => [
                'compared_days' => $cmpDaysCount,
                'mae_temp'      => $cmpAbsTempErrCnt > 0 ? round($cmpAbsTempErrSum / $cmpAbsTempErrCnt, 1) : null,
                'real_rain_mm'  => round($cmpRealRainSum, 1),
                'fc_rain_mm'    => round($cmpFcRainSum, 1),
                'real_sun_h'    => $cmpHasRealSun ? round($cmpRealSunSum, 1) : null,
                'fc_sun_h'      => round($cmpFcSunSum, 1),
            ],
        ],
        'days'             => $monthDaysOut,
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

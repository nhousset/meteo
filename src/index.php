<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';

// Si la station Bresser envoie les données directement sur l'URL racine (ex: http://IP:6584/?ID=1&PASSWORD=1&...),
// déléguer immédiatement le traitement à l'endpoint d'ingestion api/meteo.php.
if (
    isset($_GET['PASSWORD']) || isset($_GET['wspw']) || isset($_GET['PASSKEY'])
    || isset($_POST['PASSWORD']) || isset($_POST['wspw']) || isset($_POST['PASSKEY'])
) {
    require __DIR__ . '/api/meteo.php';
    exit;
}

$todayDate = date('Y-m-d');
$stationTitle = htmlspecialchars(STATION_NAME, ENT_QUOTES, 'UTF-8');
$stationIdVal = htmlspecialchars((string) STATION_ID, ENT_QUOTES, 'UTF-8');
$secretKeyVal = htmlspecialchars((string) SECRET_KEY, ENT_QUOTES, 'UTF-8');

// Détermination automatique de l'adresse serveur pour l'onglet Aide (format HÔTE:PORT sans http://)
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$scheme = $isHttps ? 'https' : 'http';
$rawHttpHost = $_SERVER['HTTP_HOST'] ?? ('localhost:' . HTTP_PORT_DEFAULT);
$parsedHost = parse_url($scheme . '://' . $rawHttpHost);
$hostOnly = $parsedHost['host'] ?? 'localhost';
$wslinkHttpsTarget = $hostOnly . ':' . HTTPS_PORT_DEFAULT;
$wslinkHttpTarget = $hostOnly . ':' . HTTP_PORT_DEFAULT;

$wslinkHttpsTargetSafe = htmlspecialchars($wslinkHttpsTarget, ENT_QUOTES, 'UTF-8');
$wslinkHttpTargetSafe = htmlspecialchars($wslinkHttpTarget, ENT_QUOTES, 'UTF-8');
$curlSampleUrl = 'https://' . $wslinkHttpsTarget . '/data/upload.php'
    . '?wsid=' . rawurlencode((string) STATION_ID)
    . '&wspw=' . rawurlencode((string) SECRET_KEY)
    . '&t1cn=1&t1tem=10.5&t1hum=90&rbar=1012.9&t1dew=9.0&t1ws=2.5&t1wgust=4.2&t1wdir=150&t1rainra=0.0&t1raindy=0.0&intem=16.9&inhum=62&t1solrad=12.2&t1uvi=0.0';
$curlCommandSafe = htmlspecialchars('curl -ki "' . $curlSampleUrl . '"', ENT_QUOTES, 'UTF-8');

$localApiUrl = 'http://' . $wslinkHttpTarget . '/api/live.php';
$localApiUrlSafe = htmlspecialchars($localApiUrl, ENT_QUOTES, 'UTF-8');
$localApiFieldsUrlSafe = htmlspecialchars($localApiUrl . '?fields=temperature,humidity,pressure', ENT_QUOTES, 'UTF-8');
$localApiFlatUrlSafe = htmlspecialchars($localApiUrl . '?flat=1', ENT_QUOTES, 'UTF-8');

// Empreinte MD5 automatique sur style.css pour forcer le rechargement du cache navigateur / Cloudflare à chaque mise à jour
$cssFilePath = __DIR__ . '/assets/style.css';
$cssHash = is_file($cssFilePath) ? md5_file($cssFilePath) : false;
$cssVersion = htmlspecialchars($cssHash !== false ? substr($cssHash, 0, 10) : (string) time(), ENT_QUOTES, 'UTF-8');

header('Cache-Control: no-cache, must-revalidate');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $stationTitle ?> — Tableau de bord météo</title>
    <meta name="description" content="Tableau de bord météorologique en temps réel (Actuel, Vent, Intérieur, Évolution, Tableaux, Prévisions) de la station Bresser (WSLink).">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23099ad9' stroke-width='2'%3E%3Cpath d='M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z'/%3E%3C/svg%3E">
    <link rel="stylesheet" href="assets/style.css?v=<?= $cssVersion ?>">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js" defer></script>
</head>
<body>
    <div class="app-container">
        <!-- En-tête de la station & Onglets -->
        <header class="station-header">
            <div class="station-top-row">
                <div class="station-identity">
                    <h1 id="station-heading"><?= $stationTitle ?></h1>
                    <p class="station-location" id="station-clock-line">
                        <?= htmlspecialchars(TIMEZONE, ENT_QUOTES, 'UTF-8') ?> · <span id="header-local-time"><?= date('H:i') ?></span>
                    </p>
                </div>

                <div class="header-actions">
                    <button type="button" class="btn" id="btn-refresh" title="Rafraîchir les données (auto toutes les 60 s)">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 12a9 9 0 1 1-2.64-6.36"/>
                            <polyline points="21 3 21 9 15 9"/>
                        </svg>
                        <span id="countdown-label">Actualiser</span>
                    </button>
                </div>
            </div>

            <div class="station-nav-row">
                <div class="freshness-line" id="freshness-badge" role="status" aria-live="polite">
                    <span class="fresh-dot" aria-hidden="true"></span>
                    <span id="freshness-text">Chargement des données…</span>
                </div>

                <nav class="nav-tabs" role="tablist" aria-label="Sections météo">
                    <button type="button" class="nav-tab is-active" id="tab-actuel" role="tab" aria-selected="true" data-tab="actuel">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="12" cy="12" r="10"/>
                            <polyline points="12 6 12 12 16 14"/>
                        </svg>
                        <span>Actuel</span>
                    </button>

                    <button type="button" class="nav-tab" id="tab-vent" role="tab" aria-selected="false" data-tab="vent">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/>
                            <line x1="4" y1="22" x2="4" y2="15"/>
                        </svg>
                        <span>Vent</span>
                    </button>

                    <button type="button" class="nav-tab" id="tab-interieur" role="tab" aria-selected="false" data-tab="interieur">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>
                            <polyline points="9 22 9 12 15 12 15 22"/>
                        </svg>
                        <span>Intérieur</span>
                    </button>

                    <button type="button" class="nav-tab" id="tab-evolution" role="tab" aria-selected="false" data-tab="evolution">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <polyline points="3 3 3 21 21 21"/>
                            <polyline points="7 14 12 9 16 13 21 7"/>
                        </svg>
                        <span>Évolution</span>
                    </button>

                    <button type="button" class="nav-tab" id="tab-tableaux" role="tab" aria-selected="false" data-tab="tableaux">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="3" y="3" width="18" height="18" rx="2"/>
                            <line x1="3" y1="9" x2="21" y2="9"/>
                            <line x1="3" y1="15" x2="21" y2="15"/>
                            <line x1="9" y1="3" x2="9" y2="21"/>
                        </svg>
                        <span>Tableaux</span>
                    </button>

                    <button type="button" class="nav-tab" id="tab-previsions" role="tab" aria-selected="false" data-tab="previsions">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>
                            <circle cx="12" cy="12" r="4"/>
                        </svg>
                        <span>Prévisions</span>
                    </button>

                    <button type="button" class="nav-tab" id="tab-sauvegarde" role="tab" aria-selected="false" data-tab="sauvegarde">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <ellipse cx="12" cy="5" rx="9" ry="3"/>
                            <path d="M3 5v14c0 1.66 4.03 3 9 3s9-1.34 9-3V5"/>
                            <path d="M3 12c0 1.66 4.03 3 9 3s9-1.34 9-3"/>
                        </svg>
                        <span>Sauvegarde</span>
                    </button>

                    <button type="button" class="nav-tab" id="tab-aide" role="tab" aria-selected="false" data-tab="aide">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="12" cy="12" r="10"/>
                            <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/>
                            <line x1="12" y1="17" x2="12.01" y2="17"/>
                        </svg>
                        <span>Aide</span>
                    </button>
                </nav>
            </div>
        </header>

        <!-- Bannière d'alerte de fraîcheur (> 10 min) ou d'attente initiale -->
        <div class="alert-banner" id="stale-alert" role="alert" hidden>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/>
                <line x1="12" y1="9" x2="12" y2="13"/>
                <line x1="12" y1="17" x2="12.01" y2="17"/>
            </svg>
            <div id="stale-alert-message">Aucune donnée récente reçue depuis plus de 10 minutes.</div>
        </div>

        <main>
            <!-- ==============================================================
                 ONGLET 1 : ACTUEL (Température, Humidité, Pression, Rosée, Ressenti, Pluie, Solaire, UV)
                 ============================================================== -->
            <div class="tab-view" id="view-actuel" role="tabpanel" aria-labelledby="tab-actuel">
                <!-- Section 1 : Température, Humidité, Pression + Point de rosée, Refroidissement éolien, Indice de chaleur -->
                <section class="instrument-section" aria-label="Température, humidité et pression">
                    <div class="grid-3">
                        <div class="instrument-block" id="inst-temp"></div>
                        <div class="instrument-block" id="inst-hum"></div>
                        <div class="instrument-block" id="inst-pres"></div>

                        <div class="instrument-block" id="inst-dew"></div>
                        <div class="instrument-block" id="inst-chill"></div>
                        <div class="instrument-block" id="inst-heat"></div>
                    </div>
                </section>

                <!-- Section 2 : Pluie & Intensité de pluie -->
                <section class="instrument-section" aria-label="Précipitations">
                    <div class="grid-2">
                        <div class="instrument-block" id="inst-rain"></div>
                        <div class="instrument-block" id="inst-rain-rate"></div>
                    </div>
                </section>

                <!-- Section 3 : Rayonnement solaire, Évapotranspiration, Indice UV -->
                <section class="instrument-section" aria-label="Solaire et UV">
                    <div class="grid-3">
                        <div class="instrument-block" id="inst-solar"></div>
                        <div class="instrument-block" id="inst-et"></div>
                        <div class="instrument-block" id="inst-uv"></div>
                    </div>
                </section>
            </div>

            <!-- ==============================================================
                 ONGLET 2 : VENT (Vitesses, Directions & Roses des vents)
                 ============================================================== -->
            <div class="tab-view" id="view-vent" role="tabpanel" aria-labelledby="tab-vent" hidden>
                <div class="tab-subbar">
                    <div class="segmented-group" role="group" aria-label="Unité de vitesse du vent">
                        <button type="button" class="seg-btn is-active" id="unit-kmh" data-wind-unit="kmh">km/h</button>
                        <button type="button" class="seg-btn" id="unit-ms" data-wind-unit="ms">m/s</button>
                    </div>
                </div>

                <section class="instrument-section" aria-label="Vitesse et direction du vent">
                    <div class="grid-3">
                        <div class="instrument-block" id="inst-wind-speed"></div>
                        <div class="instrument-block" id="inst-wind-avg"></div>
                        <div class="instrument-block" id="inst-wind-gust"></div>

                        <div class="instrument-block" id="inst-wind-dir"></div>
                        <div class="instrument-block" id="inst-wind-dir-avg"></div>
                    </div>
                </section>

                <section class="instrument-section" aria-label="Roses des vents journalières">
                    <div class="grid-2">
                        <div class="instrument-block windrose-block" id="inst-wind-dist"></div>
                        <div class="instrument-block windrose-block" id="inst-wind-rose-speed"></div>
                    </div>
                </section>
            </div>

            <!-- ==============================================================
                 ONGLET 3 : INTÉRIEUR (Température, Rosée, Chaleur, Humidité & Confort thermique)
                 ============================================================== -->
            <div class="tab-view" id="view-interieur" role="tabpanel" aria-labelledby="tab-interieur" hidden>
                <section class="instrument-section" aria-label="Conditions intérieures">
                    <div class="grid-4">
                        <div class="instrument-block" id="inst-in-temp"></div>
                        <div class="instrument-block" id="inst-in-dew"></div>
                        <div class="instrument-block" id="inst-in-heat"></div>
                        <div class="instrument-block" id="inst-in-hum"></div>
                    </div>

                    <!-- Indice de confort thermique -->
                    <div class="comfort-widget" id="comfort-widget" style="margin-top: 2.5rem;">
                        <h3 class="instrument-title">Indice de confort thermique</h3>
                        <div class="comfort-bar-labels">
                            <span>0 %</span>
                            <span id="comfort-score-label" style="color: var(--text-muted); font-size: 0.85rem;">—</span>
                            <span>100 %</span>
                        </div>
                        <div class="comfort-capsule" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="comfort-progressbar">
                            <div class="comfort-capsule-inner">
                                <div class="comfort-fill" id="comfort-fill"></div>
                            </div>
                        </div>

                        <div class="comfort-icons-row">
                            <!-- 1. Chaud -->
                            <div class="comfort-badge" id="badge-hot" title="Ambiance chaude (> 25 °C)">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="4"/>
                                    <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>
                                </svg>
                            </div>
                            <!-- 2. Frais / Froid -->
                            <div class="comfort-badge" id="badge-cold" title="Ambiance fraîche (< 19 °C)">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <line x1="12" y1="2" x2="12" y2="22"/>
                                    <line x1="2" y1="12" x2="22" y2="12"/>
                                    <path d="m20 16-4-4 4-4M4 8l4 4-4 4M16 4l-4 4-4-4M8 20l4-4 4 4"/>
                                </svg>
                            </div>
                            <!-- 3. Humide (goutte pleine) -->
                            <div class="comfort-badge" id="badge-humid" title="Air humide (> 60 %)">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/>
                                    <path d="M12 6.5l3.6 3.6a5.1 5.1 0 1 1-7.2 0z" fill="currentColor" stroke="none"/>
                                </svg>
                            </div>
                            <!-- 4. Sec (goutte vide) -->
                            <div class="comfort-badge" id="badge-dry" title="Air sec (< 35 %)">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/>
                                </svg>
                            </div>
                        </div>
                    </div>
                </section>
            </div>

            <!-- ==============================================================
                 ONGLET 4 : ÉVOLUTION (Courbes Jour / Semaine / Mois)
                 ============================================================== -->
            <div class="tab-view" id="view-evolution" role="tabpanel" aria-labelledby="tab-evolution" hidden>
                <div class="evolution-toolbar">
                    <div class="date-nav-group">
                        <button type="button" class="btn" id="btn-prev-day" aria-label="Jour précédent" title="Jour précédent">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="15 18 9 12 15 6"/>
                            </svg>
                        </button>
                        <input
                            type="date"
                            class="date-input"
                            id="history-date-picker"
                            value="<?= htmlspecialchars($todayDate, ENT_QUOTES, 'UTF-8') ?>"
                            max="<?= htmlspecialchars($todayDate, ENT_QUOTES, 'UTF-8') ?>"
                            aria-label="Date de référence"
                        >
                        <button type="button" class="btn" id="btn-next-day" aria-label="Jour suivant" title="Jour suivant">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="9 18 15 12 9 6"/>
                            </svg>
                        </button>
                        <button type="button" class="btn" id="btn-today">Aujourd'hui</button>
                    </div>

                    <div class="segmented-group" role="group" aria-label="Période d'évolution">
                        <button type="button" class="seg-btn is-active" data-period="day">Jour</button>
                        <button type="button" class="seg-btn" data-period="week">Semaine</button>
                        <button type="button" class="seg-btn" data-period="month">Mois</button>
                    </div>
                </div>

                <div class="empty-evo-box" id="empty-evolution" hidden>
                    Aucun relevé enregistré sur cette période.
                </div>

                <div id="evolution-charts-wrap">
                    <!-- 1. Température (°C) -->
                    <section class="evo-chart-section">
                        <div class="evo-chart-head">
                            <h2 class="evo-chart-title">Température (°C)</h2>
                            <div class="evo-badges">
                                <span class="evo-stat-item"><span class="evo-pill pill-temp-min">Min</span> <span id="evo-temp-min">—</span></span>
                                <span class="evo-stat-item"><span class="evo-pill pill-temp-avg">Moy</span> <span id="evo-temp-avg">—</span></span>
                                <span class="evo-stat-item"><span class="evo-pill pill-temp-max">Max</span> <span id="evo-temp-max">—</span></span>
                            </div>
                        </div>
                        <div class="evo-canvas-box">
                            <canvas id="chart-evo-temp"></canvas>
                        </div>
                    </section>

                    <!-- 2. Humidité (%) -->
                    <section class="evo-chart-section">
                        <div class="evo-chart-head">
                            <h2 class="evo-chart-title">Humidité (%)</h2>
                            <div class="evo-badges">
                                <span class="evo-stat-item"><span class="evo-pill pill-hum-min">Min</span> <span id="evo-hum-min">—</span></span>
                                <span class="evo-stat-item"><span class="evo-pill pill-hum-avg">Moy</span> <span id="evo-hum-avg">—</span></span>
                                <span class="evo-stat-item"><span class="evo-pill pill-hum-max">Max</span> <span id="evo-hum-max">—</span></span>
                            </div>
                        </div>
                        <div class="evo-canvas-box">
                            <canvas id="chart-evo-hum"></canvas>
                        </div>
                    </section>

                    <!-- 3. Pression atmosphérique (hPa) -->
                    <section class="evo-chart-section">
                        <div class="evo-chart-head">
                            <h2 class="evo-chart-title">Pression atmosphérique (hPa)</h2>
                            <div class="evo-badges">
                                <span class="evo-stat-item"><span class="evo-pill pill-pres-min">Min</span> <span id="evo-pres-min">—</span></span>
                                <span class="evo-stat-item"><span class="evo-pill pill-pres-avg">Moy</span> <span id="evo-pres-avg">—</span></span>
                                <span class="evo-stat-item"><span class="evo-pill pill-pres-max">Max</span> <span id="evo-pres-max">—</span></span>
                            </div>
                        </div>
                        <div class="evo-canvas-box">
                            <canvas id="chart-evo-pres"></canvas>
                        </div>
                    </section>

                    <!-- 4. Vent & Rafales (km/h) -->
                    <section class="evo-chart-section">
                        <div class="evo-chart-head">
                            <h2 class="evo-chart-title">Vent &amp; Rafales (km/h)</h2>
                            <div class="evo-badges">
                                <span class="evo-stat-item"><span class="evo-pill pill-wind-avg">Moy</span> <span id="evo-wind-avg">—</span></span>
                                <span class="evo-stat-item"><span class="evo-pill pill-wind-max">Max</span> <span id="evo-wind-max">—</span></span>
                            </div>
                        </div>
                        <div class="evo-canvas-box">
                            <canvas id="chart-evo-wind"></canvas>
                        </div>
                    </section>

                    <!-- 5. Précipitations (mm) -->
                    <section class="evo-chart-section">
                        <div class="evo-chart-head">
                            <h2 class="evo-chart-title">Pluie (mm)</h2>
                            <div class="evo-badges">
                                <span class="evo-stat-item"><span class="evo-pill pill-rain-tot">Cumul</span> <span id="evo-rain-tot">—</span></span>
                            </div>
                        </div>
                        <div class="evo-canvas-box">
                            <canvas id="chart-evo-rain"></canvas>
                        </div>
                    </section>
                </div>
            </div>

            <!-- ==============================================================
                 ONGLET 5 : TABLEAUX & RÉSUMÉ CLIMATOLOGIQUE (PAR HEURE / PAR JOURNÉE / DJU)
                 ============================================================== -->
            <div class="tab-view" id="view-tableaux" role="tabpanel" aria-labelledby="tab-tableaux" hidden>
                <!-- Barre de navigation bleue (choix Par heure & Résumé / Par journée + navigation temporelle) -->
                <div class="tableaux-toolbar">
                    <div class="segmented-group" role="group" aria-label="Mode d'affichage des tableaux">
                        <button type="button" class="seg-btn is-active" data-tab-mode="day">Par heure &amp; Résumé</button>
                        <button type="button" class="seg-btn" data-tab-mode="month">Par journée (Mois)</button>
                    </div>

                    <!-- Contrôles pour la vue Journée (Par heure & Résumé) -->
                    <div class="tableaux-nav-controls" id="tab-day-controls">
                        <button type="button" class="btn btn-ic-nav" id="btn-tab-prev-day" title="Jour précédent">‹ Jour préc.</button>
                        <input
                            type="date"
                            class="date-input"
                            id="tab-date-picker"
                            value="<?= htmlspecialchars($todayDate, ENT_QUOTES, 'UTF-8') ?>"
                            max="<?= htmlspecialchars($todayDate, ENT_QUOTES, 'UTF-8') ?>"
                            aria-label="Date du tableau horaire"
                        >
                        <button type="button" class="btn btn-ic-nav" id="btn-tab-next-day" title="Jour suivant">Jour suiv. ›</button>
                        <button type="button" class="btn" id="btn-tab-today">Aujourd'hui</button>

                        <div class="segmented-group" role="group" aria-label="Pas horaire">
                            <button type="button" class="seg-btn is-active" data-tab-step="30">30 min</button>
                            <button type="button" class="seg-btn" data-tab-step="60">1 h</button>
                            <button type="button" class="seg-btn" data-tab-step="raw">Brut</button>
                        </div>
                    </div>

                    <!-- Contrôles pour la vue Mensuelle (Par journée) -->
                    <div class="tableaux-nav-controls" id="tab-month-controls" hidden>
                        <button type="button" class="btn btn-ic-nav" id="btn-tab-prev-month">« MOIS PRÉC.</button>
                        <select class="ic-month-select" id="tab-month-select" aria-label="Mois à afficher"></select>
                        <button type="button" class="btn btn-ic-nav" id="btn-tab-next-month">MOIS SUIV. »</button>
                    </div>
                </div>

                <!-- SOUS-VUE A : PAR HEURE & RÉSUMÉ CLIMATOLOGIQUE DE LA JOURNÉE -->
                <div class="tableaux-subview" id="subview-tab-day">
                    <!-- Bloc supérieur : Fiche Résumé (Tn/Tx/Records/Rafale/Pluie 1h/Pluie jour/DJU) + Graphique Barres Flottantes -->
                    <div class="clim-summary-grid">
                        <!-- Colonne gauche : Fiche climatologique empilée -->
                        <div class="clim-stack" aria-label="Résumé climatologique de la journée">
                            <!-- 1. Température maximale -->
                            <div class="clim-band clim-band-tx">
                                <div class="clim-band-left">
                                    <span class="clim-band-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none">
                                            <path d="M14 14.76V3.5a2.5 2.5 0 0 0-5 0v11.26a4.5 4.5 0 1 0 5 0Z" stroke="#ff6b6b" stroke-width="2"/>
                                            <circle cx="11.5" cy="17.5" r="2.5" fill="#ef4444"/>
                                            <line x1="11.5" y1="7" x2="11.5" y2="16" stroke="#ef4444" stroke-width="2.2" stroke-linecap="round"/>
                                        </svg>
                                    </span>
                                    <div>
                                        <div class="clim-band-title">Température maximale</div>
                                        <div class="clim-band-sub" id="clim-date-subtitle">0h à 24h locales</div>
                                    </div>
                                </div>
                                <div class="clim-band-right">
                                    <div class="clim-band-val" id="clim-tx-val">—</div>
                                    <span class="clim-time-chip" id="clim-tx-time" hidden>—</span>
                                </div>
                            </div>

                            <!-- Records mensuels des Tx -->
                            <div class="clim-records-row clim-records-tx">
                                <span class="clim-records-label" id="clim-rec-tx-title">Records en ce mois</span>
                                <div class="clim-records-pair">
                                    <div class="clim-rec-col">
                                        <span class="clim-rec-head">record max.</span>
                                        <span class="clim-rec-val" id="clim-rec-tx-max">—</span>
                                        <span class="clim-rec-date" id="clim-rec-tx-max-date">—</span>
                                    </div>
                                    <div class="clim-rec-col">
                                        <span class="clim-rec-head">record min.</span>
                                        <span class="clim-rec-val" id="clim-rec-tx-min">—</span>
                                        <span class="clim-rec-date" id="clim-rec-tx-min-date">—</span>
                                    </div>
                                </div>
                            </div>

                            <!-- 2. Température minimale -->
                            <div class="clim-band clim-band-tn">
                                <div class="clim-band-left">
                                    <span class="clim-band-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none">
                                            <path d="M14 14.76V3.5a2.5 2.5 0 0 0-5 0v11.26a4.5 4.5 0 1 0 5 0Z" stroke="#7dd3fc" stroke-width="2"/>
                                            <circle cx="11.5" cy="17.5" r="2.5" fill="#0ea5e9"/>
                                            <line x1="11.5" y1="12" x2="11.5" y2="16" stroke="#0ea5e9" stroke-width="2.2" stroke-linecap="round"/>
                                        </svg>
                                    </span>
                                    <div>
                                        <div class="clim-band-title">Température minimale</div>
                                        <div class="clim-band-sub">0h à 24h locales</div>
                                    </div>
                                </div>
                                <div class="clim-band-right">
                                    <div class="clim-band-val" id="clim-tn-val">—</div>
                                    <span class="clim-time-chip" id="clim-tn-time" hidden>—</span>
                                </div>
                            </div>

                            <!-- Records mensuels des Tn -->
                            <div class="clim-records-row clim-records-tn">
                                <span class="clim-records-label" id="clim-rec-tn-title">Records en ce mois</span>
                                <div class="clim-records-pair">
                                    <div class="clim-rec-col">
                                        <span class="clim-rec-head">record min.</span>
                                        <span class="clim-rec-val" id="clim-rec-tn-min">—</span>
                                        <span class="clim-rec-date" id="clim-rec-tn-min-date">—</span>
                                    </div>
                                    <div class="clim-rec-col">
                                        <span class="clim-rec-head">record max.</span>
                                        <span class="clim-rec-val" id="clim-rec-tn-max">—</span>
                                        <span class="clim-rec-date" id="clim-rec-tn-max-date">—</span>
                                    </div>
                                </div>
                            </div>

                            <!-- 3. Rafale maximale -->
                            <div class="clim-band clim-band-gust">
                                <div class="clim-band-left">
                                    <span class="clim-band-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none">
                                            <line x1="4" y1="3" x2="4" y2="22" stroke="#cbd5e1" stroke-width="2" stroke-linecap="round"/>
                                            <polygon points="5,5 21,7.5 21,11.5 5,14" fill="#ef4444" stroke="#f8fafc" stroke-width="1"/>
                                            <polygon points="10,5.8 14,6.4 14,12.6 10,13.2" fill="#f8fafc"/>
                                        </svg>
                                    </span>
                                    <div>
                                        <div class="clim-band-title">Rafale maximale</div>
                                        <div class="clim-band-sub">0h–24h locales</div>
                                    </div>
                                </div>
                                <div class="clim-band-right">
                                    <div class="clim-band-val" id="clim-gust-val">—</div>
                                    <span class="clim-time-chip" id="clim-gust-meta" hidden>—</span>
                                </div>
                            </div>

                            <!-- 4. Cumul maxi en 1h -->
                            <div class="clim-band clim-band-rain1h">
                                <div class="clim-band-left">
                                    <span class="clim-band-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="#5eead4" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M20 16.2A4.5 4.5 0 0 0 17.5 8h-1.8A7 7 0 1 0 4 14.9"/>
                                            <path d="M16 14v6M8 14v6M12 16v6"/>
                                        </svg>
                                    </span>
                                    <div>
                                        <div class="clim-band-title">Cumul maxi en 1h</div>
                                        <div class="clim-band-sub">60 minutes glissantes</div>
                                    </div>
                                </div>
                                <div class="clim-band-right">
                                    <div class="clim-band-val" id="clim-rain1h-val">—</div>
                                </div>
                            </div>

                            <!-- 5. Cumul du jour -->
                            <div class="clim-band clim-band-rainday">
                                <div class="clim-band-left">
                                    <span class="clim-band-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="#7dd3fc" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M20 17.58A5 5 0 0 0 18 8h-1.26A8 8 0 1 0 4 16.25"/>
                                            <line x1="8" y1="16" x2="8.01" y2="16"/>
                                            <line x1="12" y1="18" x2="12.01" y2="18"/>
                                            <line x1="16" y1="16" x2="16.01" y2="16"/>
                                        </svg>
                                    </span>
                                    <div>
                                        <div class="clim-band-title">Cumul du jour</div>
                                        <div class="clim-band-sub">0h à 24h locales</div>
                                    </div>
                                </div>
                                <div class="clim-band-right">
                                    <div class="clim-band-val" id="clim-rainday-val">—</div>
                                </div>
                            </div>

                            <!-- 6. Degrés Jour Unifiés (DJU) -->
                            <div class="clim-band clim-band-dju">
                                <div class="clim-band-left">
                                    <div>
                                        <div class="clim-band-title">Degrés Jour Unifiés (DJU)</div>
                                        <div class="clim-band-sub">méthode « professionnels de l'énergie », base 18 °C</div>
                                    </div>
                                </div>
                                <div class="clim-band-right">
                                    <div class="clim-dju-vals">
                                        <span><strong id="clim-djc-val">—</strong> chauffe (DJC)</span>
                                        <span><strong id="clim-djf-val">—</strong> froid (DJF)</span>
                                    </div>
                                </div>
                            </div>

                            <!-- 7. Prévision archivée pour cette journée (Champagne-sur-Seine 77430) -->
                            <div class="clim-band clim-band-fc" id="clim-fc-band" hidden>
                                <div class="clim-band-left">
                                    <span class="clim-band-icon" id="clim-fc-emoji" style="font-size:1.35rem;" aria-hidden="true">⛅</span>
                                    <div>
                                        <div class="clim-band-title" id="clim-fc-title">Prévision archivée</div>
                                        <div class="clim-band-sub" id="clim-fc-sub">Champagne-sur-Seine (77430)</div>
                                    </div>
                                </div>
                                <div class="clim-band-right">
                                    <div class="clim-dju-vals" id="clim-fc-vals">
                                        <span>—</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Colonne droite : Graphique à barres flottantes Tn–Tx -->
                        <section class="clim-chart-card" aria-labelledby="clim-chart-heading">
                            <div class="clim-chart-head">
                                <div>
                                    <h2 class="clim-chart-title" id="clim-chart-heading">Climatologie Tn / Tx</h2>
                                    <p class="clim-chart-sub"><?= $stationTitle ?> — Plages de températures minimales et maximales (°C)</p>
                                </div>
                                <div class="segmented-group" role="group" aria-label="Série climatologique">
                                    <button type="button" class="seg-btn is-active" data-clim-series="recent">14 jours</button>
                                    <button type="button" class="seg-btn" data-clim-series="years">Ce jour / année</button>
                                </div>
                            </div>
                            <div class="clim-canvas-box">
                                <canvas id="chart-clim-bars"></canvas>
                            </div>
                        </section>
                    </div>

                    <!-- Tableau horaire / demi-horaire de la journée -->
                    <div class="ic-table-card">
                        <div class="ic-table-scroll">
                            <table class="ic-table" aria-label="Relevés horaires de la journée">
                                <thead>
                                    <tr>
                                        <th>Heure locale</th>
                                        <th>Température</th>
                                        <th>Temps</th>
                                        <th>Pluie</th>
                                        <th>Vent</th>
                                        <th>Humidité</th>
                                        <th>Bio-météo</th>
                                        <th>Pt. de rosée</th>
                                        <th>Pression</th>
                                    </tr>
                                </thead>
                                <tbody id="tbody-hourly-table">
                                    <tr><td colspan="9">Chargement des relevés…</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- SOUS-VUE B : PAR JOURNÉE (TABLEAU MENSUEL + COMPARAISON PRÉVISION / RÉEL) -->
                <div class="tableaux-subview" id="subview-tab-month" hidden>
                    <!-- Bandeau récapitulatif du mois -->
                    <div class="month-kpi-strip" aria-label="Bilan mensuel">
                        <div class="month-kpi-box">
                            <span class="month-kpi-label">Tempé. min moyenne</span>
                            <span class="month-kpi-val" id="mkpi-tn-avg">—</span>
                        </div>
                        <div class="month-kpi-box">
                            <span class="month-kpi-label">Tempé. max moyenne</span>
                            <span class="month-kpi-val" id="mkpi-tx-avg">—</span>
                        </div>
                        <div class="month-kpi-box">
                            <span class="month-kpi-label">Pluie (Réel vs Prévu)</span>
                            <span class="month-kpi-val" id="mkpi-rain">—</span>
                        </div>
                        <div class="month-kpi-box">
                            <span class="month-kpi-label">Rafale maximale</span>
                            <span class="month-kpi-val" id="mkpi-gust">—</span>
                        </div>
                        <div class="month-kpi-box">
                            <span class="month-kpi-label">Cumul DJU (base 18 °C)</span>
                            <span class="month-kpi-val" id="mkpi-dju">—</span>
                        </div>
                        <div class="month-kpi-box">
                            <span class="month-kpi-label">Fiabilité Prévisions (Soleil &amp; ΔT)</span>
                            <span class="month-kpi-val" id="mkpi-fc-cmp">—</span>
                        </div>
                    </div>

                    <div class="ic-table-card">
                        <div class="ic-table-scroll">
                            <table class="ic-table ic-table-daily" aria-label="Tableau climatologique mensuel par journée avec colonnes Relevé et Prévu côte à côte">
                                <thead>
                                    <tr class="ic-thead-groups">
                                        <th rowspan="2">Jour</th>
                                        <th rowspan="2" class="is-group-end">Ciel prévu</th>
                                        <th colspan="2" class="is-group-end">Soleil (h)</th>
                                        <th colspan="2" class="is-group-end">Tempé. min (°C)</th>
                                        <th colspan="2" class="is-group-end">Tempé. max (°C)</th>
                                        <th colspan="2" class="is-group-end">Tempé. moy. (°C)</th>
                                        <th colspan="2" class="is-group-end">Précip. (mm)</th>
                                        <th colspan="2" class="is-group-end">Rafale max (km/h)</th>
                                        <th rowspan="2">DJU</th>
                                        <th rowspan="2">Obs.</th>
                                    </tr>
                                    <tr class="ic-thead-sub">
                                        <th>Relevé</th>
                                        <th class="is-fc-col is-group-end">Prévu</th>
                                        <th>Relevé</th>
                                        <th class="is-fc-col is-group-end">Prévu</th>
                                        <th>Relevé</th>
                                        <th class="is-fc-col is-group-end">Prévu</th>
                                        <th>Relevé</th>
                                        <th class="is-fc-col is-group-end">Prévu</th>
                                        <th>Relevé</th>
                                        <th class="is-fc-col is-group-end">Prévu</th>
                                        <th>Relevé</th>
                                        <th class="is-fc-col is-group-end">Prévu</th>
                                    </tr>
                                </thead>
                                <tbody id="tbody-monthly-table">
                                    <tr><td colspan="16">Chargement du mois…</td></tr>
                                </tbody>
                                <tfoot class="ic-tfoot" id="tfoot-monthly-table" hidden></tfoot>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ==============================================================
                 ONGLET 6 : PRÉVISIONS MÉTÉO À 14 JOURS (CHAMPAGNE-SUR-SEINE, 77430)
                 ============================================================== -->
            <div class="tab-view" id="view-previsions" role="tabpanel" aria-labelledby="tab-previsions" hidden>
                <div class="forecast-top-bar">
                    <div>
                        <h2 class="forecast-loc-title">
                            <span>📍</span>
                            <span id="fc-loc-name"><?= htmlspecialchars(FORECAST_LOCATION_NAME, ENT_QUOTES, 'UTF-8') ?></span>
                        </h2>
                        <p class="forecast-loc-meta" id="fc-sync-info">
                            Prévisions à 14 jours sauvegardées automatiquement chaque jour dans SQLite pour la comparaison « Prévision vs Réel » du tableau quotidien.
                        </p>
                    </div>
                    <button type="button" class="btn btn-primary" id="btn-refresh-forecast">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 12a9 9 0 1 1-2.64-6.36"/>
                            <polyline points="21 3 21 9 15 9"/>
                        </svg>
                        <span id="btn-refresh-forecast-label">Actualiser les prévisions</span>
                    </button>
                </div>

                <!-- Graphique d'évolution des prévisions sur 14 jours (Tn, Tx & Pluie) -->
                <section class="forecast-chart-card" aria-labelledby="fc-chart-title">
                    <div class="evo-chart-head">
                        <h3 class="clim-chart-title" id="fc-chart-title">Tendance à 14 jours — Températures (°C) &amp; Pluie prévue (mm)</h3>
                        <div class="evo-badges">
                            <span class="evo-stat-item"><span class="evo-pill pill-temp-max">Tx max</span></span>
                            <span class="evo-stat-item"><span class="evo-pill pill-hum-min">Tn min</span></span>
                            <span class="evo-stat-item"><span class="evo-pill pill-rain-tot">Pluie (mm)</span></span>
                        </div>
                    </div>
                    <div class="forecast-chart-box">
                        <canvas id="chart-forecast-14d"></canvas>
                    </div>
                </section>

                <!-- Grille des 14 cartes journalières -->
                <div class="forecast-14-grid" id="forecast-14-grid" aria-live="polite">
                    <div class="empty-evo-box">Chargement des prévisions à 14 jours pour Champagne-sur-Seine…</div>
                </div>
            </div>

            <!-- ==============================================================
                 ONGLET 7 : SAUVEGARDE & RESTAURATION SQLITE (DOWNLOAD / UPLOAD)
                 ============================================================== -->
            <div class="tab-view" id="view-sauvegarde" role="tabpanel" aria-labelledby="tab-sauvegarde" hidden>
                <div class="backup-layout">
                    <!-- Colonne 1 : État de la base SQLite & Téléchargement -->
                    <section class="help-card" aria-labelledby="backup-dl-title">
                        <div class="backup-card-head">
                            <h2 id="backup-dl-title">Base SQLite &amp; Téléchargement</h2>
                            <button type="button" class="btn" id="btn-backup-refresh" title="Rafraîchir l'état de la base de données">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M21 12a9 9 0 1 1-2.64-6.36"/>
                                    <polyline points="21 3 21 9 15 9"/>
                                </svg>
                                <span>Rafraîchir</span>
                            </button>
                        </div>
                        <p class="help-lead">
                            Toutes les mesures sont enregistrées dans une base <strong>SQLite 3</strong> embarquée dans le conteneur Docker (<code>data/meteo.sqlite</code>).
                        </p>

                        <div class="db-stats-grid">
                            <div class="db-stat-box">
                                <span class="db-stat-label">Moteur intégré</span>
                                <span class="db-stat-val" id="db-stat-engine">SQLite 3 —</span>
                            </div>
                            <div class="db-stat-box">
                                <span class="db-stat-label">Taille sur disque</span>
                                <span class="db-stat-val is-accent" id="db-stat-size">—</span>
                            </div>
                            <div class="db-stat-box">
                                <span class="db-stat-label">Relevés stockés</span>
                                <span class="db-stat-val" id="db-stat-readings">—</span>
                            </div>
                            <div class="db-stat-box">
                                <span class="db-stat-label">Jours d'historique</span>
                                <span class="db-stat-val" id="db-stat-days">—</span>
                            </div>
                            <div class="db-stat-box">
                                <span class="db-stat-label">Premier relevé</span>
                                <span class="db-stat-val" id="db-stat-first">—</span>
                            </div>
                            <div class="db-stat-box">
                                <span class="db-stat-label">Dernier relevé</span>
                                <span class="db-stat-val" id="db-stat-last">—</span>
                            </div>
                        </div>

                        <div class="backup-download-box">
                            <div class="form-field">
                                <label class="form-label" for="backup-dl-key">Touche de station (clé secrète)</label>
                                <input type="password" class="form-input" id="backup-dl-key" value="<?= $secretKeyVal ?>" autocomplete="off">
                                <span class="form-hint">Génère à chaud une archive <code>.sqlite</code> compacte et intègre via <code>VACUUM INTO</code> sans interrompre la réception WSLink.</span>
                            </div>

                            <button type="button" class="btn btn-primary btn-full" id="btn-backup-download">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                    <polyline points="7 10 12 15 17 10"/>
                                    <line x1="12" y1="15" x2="12" y2="3"/>
                                </svg>
                                <span>Télécharger la sauvegarde (.sqlite)</span>
                            </button>
                        </div>
                    </section>

                    <!-- Colonne 2 : Restauration / Import (Upload) -->
                    <section class="help-card" aria-labelledby="backup-ul-title">
                        <h2 id="backup-ul-title">Restaurer / Importer une sauvegarde</h2>
                        <p class="help-lead">
                            Téléversez un fichier <code>.sqlite</code> exporté précédemment pour fusionner un historique ou restaurer intégralement votre serveur.
                        </p>

                        <form class="backup-form" id="form-backup-upload">
                            <div class="form-field">
                                <label class="form-label" for="backup-file-input">Fichier de base SQLite (<code>.sqlite</code>, <code>.db</code>)</label>
                                <input type="file" class="file-input" id="backup-file-input" name="backup_file" accept=".sqlite,.sqlite3,.db" required>
                            </div>

                            <div class="form-field">
                                <span class="form-label">Mode d'importation</span>
                                <div class="mode-options">
                                    <label class="mode-option">
                                        <input type="radio" name="mode" value="merge" checked>
                                        <span>
                                            <span class="mode-option-title">Fusionner avec les données actuelles (recommandé)</span>
                                            <span class="mode-option-desc">Ajoute les anciens relevés manquants sans écraser les mesures récentes déjà présentes.</span>
                                        </span>
                                    </label>
                                    <label class="mode-option">
                                        <input type="radio" name="mode" value="replace">
                                        <span>
                                            <span class="mode-option-title">Remplacer intégralement la base actuelle</span>
                                            <span class="mode-option-desc">Efface les mesures actuelles et restaure exactement le contenu du fichier sélectionné.</span>
                                        </span>
                                    </label>
                                </div>
                            </div>

                            <div class="form-field">
                                <label class="form-label" for="backup-ul-key">Touche de station (clé secrète)</label>
                                <input type="password" class="form-input" id="backup-ul-key" name="secret_key" value="<?= $secretKeyVal ?>" autocomplete="off" required>
                            </div>

                            <button type="submit" class="btn btn-primary btn-full" id="btn-backup-upload">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                    <polyline points="17 8 12 3 7 8"/>
                                    <line x1="12" y1="3" x2="12" y2="15"/>
                                </svg>
                                <span id="btn-backup-upload-label">Importer et restaurer la sauvegarde</span>
                            </button>
                        </form>

                        <div class="backup-feedback" id="backup-feedback" role="status" aria-live="polite" hidden></div>

                        <div class="safety-backup-box" id="safety-backup-box" hidden>
                            <div class="safety-backup-title">Copie de sécurité automatique disponible</div>
                            <div class="safety-backup-meta" id="safety-backup-meta">—</div>
                            <button type="button" class="btn" id="btn-restore-safety">
                                Restaurer l'état avant la dernière importation (.bak)
                            </button>
                        </div>
                    </section>
                </div>
            </div>

            <!-- ==============================================================
                 ONGLET 6 : AIDE & DIAGNOSTIC WSLINK
                 ============================================================== -->
            <div class="tab-view" id="view-aide" role="tabpanel" aria-labelledby="tab-aide" hidden>
                <div class="diag-banner" id="diag-banner" role="status" aria-live="polite">
                    <strong>Diagnostic de réception :</strong>
                    <span id="diag-text">Aucune requête de la station n'a encore atteint ce serveur.</span>
                </div>

                <div class="help-layout">
                    <section class="help-card" aria-labelledby="help-params-title">
                        <h2 id="help-params-title">Serveur météo → Autre serveur (WSLink)</h2>
                        <p class="help-lead">
                            <strong>Important :</strong> dans le champ <strong>URL</strong> de WSLink, ne saisissez <strong>ni <code>http://</code>, ni <code>https://</code>, ni <code>/api/meteo.php</code></strong> — uniquement <strong><code>IP_LOCALE:6585</code></strong> !
                        </p>

                        <div class="config-list">
                            <div class="config-row config-row-full config-row-highlight">
                                <div>
                                    <div class="config-label">URL (Port HTTPS Bresser 6585 — Recommandé)</div>
                                    <div class="config-hint">Sans http://, sans https:// et sans /api/meteo.php (adresse IP locale du serveur)</div>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code" id="cfg-wslink-https"><?= $wslinkHttpsTargetSafe ?></code>
                                    <button type="button" class="btn btn-copy" data-copy-target="cfg-wslink-https">Copier</button>
                                </div>
                            </div>

                            <div class="config-row config-row-highlight">
                                <div>
                                    <div class="config-label">ID de la station</div>
                                    <div class="config-hint">Configuré dans src/config.php</div>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code" id="cfg-station-id"><?= $stationIdVal ?></code>
                                    <button type="button" class="btn btn-copy" data-copy-target="cfg-station-id">Copier</button>
                                </div>
                            </div>

                            <div class="config-row config-row-highlight">
                                <div>
                                    <div class="config-label">Touche de station</div>
                                    <div class="config-hint">Clé secrète dans src/config.php</div>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code" id="cfg-secret-key"><?= $secretKeyVal ?></code>
                                    <button type="button" class="btn btn-copy" data-copy-target="cfg-secret-key">Copier</button>
                                </div>
                            </div>

                            <div class="config-row">
                                <div>
                                    <div class="config-label">Intervalle de téléchargement</div>
                                    <div class="config-hint">Fréquence d'envoi</div>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code">1 minute</code>
                                </div>
                            </div>

                            <div class="config-row">
                                <div>
                                    <div class="config-label">Télécharger</div>
                                    <div class="config-hint">Interrupteur en bas de l'écran</div>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code">Activé (ON)</code>
                                </div>
                            </div>

                            <div class="config-row config-row-full">
                                <div>
                                    <div class="config-label">URL alternative HTTP (uniquement pour anciens modèles sans SSL)</div>
                                    <div class="config-hint">Toujours sans http:// ni chemin</div>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code" id="cfg-wslink-http"><?= $wslinkHttpTargetSafe ?></code>
                                    <button type="button" class="btn btn-copy" data-copy-target="cfg-wslink-http">Copier</button>
                                </div>
                            </div>
                        </div>
                    </section>

                    <aside class="help-card" aria-labelledby="help-guide-title">
                        <h2 id="help-guide-title">Étapes dans WSLink</h2>
                        <p class="help-lead">Configuration sur l'écran <em>Autre serveur</em> :</p>

                        <ol class="help-steps">
                            <li>Saisissez uniquement <code>IP_LOCALE_SERVEUR:6585</code> dans <strong>URL</strong> (sans <code>http://</code> ni chemin).</li>
                            <li>Saisissez <strong>ID de la station</strong> = <code><?= $stationIdVal ?></code> et <strong>Touche de station</strong> = <code><?= $secretKeyVal ?></code>.</li>
                            <li>Activez <strong>Télécharger</strong> puis appuyez sur <strong>Économiser</strong>.</li>
                            <li>Vérifiez le bandeau <strong>Diagnostic de réception</strong> ci-dessus après 1 minute.</li>
                        </ol>

                        <div class="curl-block">
                            <div class="curl-block-head">
                                <span>Tester le port HTTPS 6585 depuis un terminal</span>
                                <button type="button" class="btn btn-copy" data-copy-target="cfg-curl">Copier</button>
                            </div>
                            <pre class="curl-pre" id="cfg-curl"><?= $curlCommandSafe ?></pre>
                        </div>
                    </aside>
                </div>

                <!-- Exposition API JSON pour applications tierces locales -->
                <section class="help-card api-local-card" aria-labelledby="api-local-title">
                    <div class="backup-card-head">
                        <h2 id="api-local-title">API JSON locale (intégration dans une autre application)</h2>
                        <button type="button" class="btn" id="btn-test-live-api">
                            Tester l'endpoint en direct
                        </button>
                    </div>
                    <p class="help-lead">
                        Expose en temps réel la température, l'humidité, la pression, le vent, la pluie, l'intérieur et les extrêmes du jour (CORS activé pour <code>fetch()</code>, Home Assistant, Jeedom, Node-RED, scripts Python/JS…).
                    </p>

                    <div class="config-list">
                        <div class="config-row config-row-full config-row-highlight">
                            <div>
                                <div class="config-label">Endpoint complet (JSON structuré : valeurs actuelles, min/max du jour, unités, état en ligne)</div>
                                <div class="config-hint">Alias court également disponible sur <code>/api/live</code></div>
                            </div>
                            <div class="config-value-group">
                                <code class="config-code" id="cfg-api-live"><?= $localApiUrlSafe ?></code>
                                <button type="button" class="btn btn-copy" data-copy-target="cfg-api-live">Copier</button>
                            </div>
                        </div>

                        <div class="config-row">
                            <div>
                                <div class="config-label">Sélectionner uniquement certains capteurs (<code>?fields=...</code>)</div>
                                <div class="config-hint">Ex. <code>temperature,humidity,pressure,wind_speed,rain_daily,indoor_temperature</code></div>
                            </div>
                            <div class="config-value-group">
                                <code class="config-code" id="cfg-api-fields"><?= $localApiFieldsUrlSafe ?></code>
                                <button type="button" class="btn btn-copy" data-copy-target="cfg-api-fields">Copier</button>
                            </div>
                        </div>

                        <div class="config-row">
                            <div>
                                <div class="config-label">Format plat à un seul niveau (<code>?flat=1</code>)</div>
                                <div class="config-hint">Idéal pour les parseurs domotiques simples (<code>{"temperature": 20.5, "humidity": 58, ...}</code>)</div>
                            </div>
                            <div class="config-value-group">
                                <code class="config-code" id="cfg-api-flat"><?= $localApiFlatUrlSafe ?></code>
                                <button type="button" class="btn btn-copy" data-copy-target="cfg-api-flat">Copier</button>
                            </div>
                        </div>
                    </div>

                    <div class="curl-block" id="live-api-preview-wrap" hidden>
                        <div class="curl-block-head">
                            <span>Aperçu de la réponse JSON actuelle (<code>/api/live.php?pretty=1</code>)</span>
                            <button type="button" class="btn btn-copy" data-copy-target="live-api-preview">Copier JSON</button>
                        </div>
                        <pre class="api-preview-pre" id="live-api-preview"></pre>
                    </div>
                </section>
            </div>
        </main>

        <footer class="app-footer">
            Serveur météo Bresser autonome · PHP 8.3 &amp; SQLite 3 · Actualisation automatique toutes les 60 s
        </footer>
    </div>

    <script>
    (() => {
        'use strict';

        const REFRESH_INTERVAL_SEC = 60;
        const CARDINAUX_16 = [
            'N', 'NNE', 'NE', 'ENE', 'E', 'ESE', 'SE', 'SSE',
            'S', 'SSO', 'SO', 'OSO', 'O', 'ONO', 'NO', 'NNO'
        ];

        const PALETTES = {
            humidity: ['#cbf7fe', '#7de9fb', '#2bd2f2', '#0aa4cc', '#067091'],
            pressure: ['#a8b6ff', '#8193fa', '#5f72ee', '#4557d1', '#3140a6'],
            rainRate: ['#d4f7fd', '#8ceafa', '#38d4f2', '#0ba4ce', '#066f91'],
            solar:    ['#fde46b', '#fbbd23', '#f5920b', '#d96b06', '#a84b05'],
            wind:     ['#c4ebff', '#82d4fd', '#3bb7fb', '#0793e2', '#0566a6'],
            uv:       ['#56a802', '#6cc204', '#f7d417', '#f7b500', '#f5820b', '#ee5a0b', '#e01515', '#b80d48', '#93197b', '#7b2cbf']
        };

        const state = {
            activeTab: 'actuel',
            selectedDate: document.getElementById('history-date-picker').value,
            todayDate: document.getElementById('history-date-picker').value,
            selectedPeriod: 'day',
            windUnit: 'kmh',
            lastPayload: null,
            lastMeasurementTs: null,
            serverClockOffsetMs: 0,
            staleThresholdSec: <?= (int) STALE_THRESHOLD_SECONDS ?>,
            countdownSec: REFRESH_INTERVAL_SEC,
            isFetching: false,
            charts: {},
            tabMode: 'day',
            tabDate: document.getElementById('history-date-picker').value,
            tabMonth: document.getElementById('history-date-picker').value.slice(0, 7),
            tabStep: '30',
            climSeriesMode: 'recent',
            climSeriesManual: false,
            climChart: null,
            forecastChart: null,
            lastTableauxPayload: null
        };

        const el = {
            freshnessBadge: document.getElementById('freshness-badge'),
            freshnessText: document.getElementById('freshness-text'),
            headerLocalTime: document.getElementById('header-local-time'),
            btnRefresh: document.getElementById('btn-refresh'),
            countdownLabel: document.getElementById('countdown-label'),
            staleAlert: document.getElementById('stale-alert'),
            staleAlertMessage: document.getElementById('stale-alert-message'),
            datePicker: document.getElementById('history-date-picker'),
            btnPrevDay: document.getElementById('btn-prev-day'),
            btnNextDay: document.getElementById('btn-next-day'),
            btnToday: document.getElementById('btn-today'),
            emptyEvolution: document.getElementById('empty-evolution'),
            evolutionChartsWrap: document.getElementById('evolution-charts-wrap'),
            diagBanner: document.getElementById('diag-banner'),
            diagText: document.getElementById('diag-text')
        };

        /* ==================================================================
           Utilitaires de Formatage & Géométrie SVG
           ================================================================== */

        function isNum(v) {
            return v !== null && v !== undefined && v !== '' && !Number.isNaN(Number(v)) && Number.isFinite(Number(v));
        }

        function fmt(value, decimals = 1, fallback = '-') {
            if (!isNum(value)) return fallback;
            return Number(value).toLocaleString('fr-FR', {
                minimumFractionDigits: decimals,
                maximumFractionDigits: decimals
            });
        }

        function clamp(val, min, max) {
            return Math.min(max, Math.max(min, val));
        }

        function polarToCartesian(cx, cy, radius, angleDeg) {
            const rad = (angleDeg * Math.PI) / 180;
            return {
                x: cx + radius * Math.cos(rad),
                y: cy + radius * Math.sin(rad)
            };
        }

        function describeAnnulusSector(cx, cy, rInner, rOuter, startDeg, endDeg) {
            const p1o = polarToCartesian(cx, cy, rOuter, startDeg);
            const p2o = polarToCartesian(cx, cy, rOuter, endDeg);
            const p2i = polarToCartesian(cx, cy, rInner, endDeg);
            const p1i = polarToCartesian(cx, cy, rInner, startDeg);
            const largeArc = (endDeg - startDeg) > 180 ? 1 : 0;
            return [
                `M ${p1o.x.toFixed(2)} ${p1o.y.toFixed(2)}`,
                `A ${rOuter} ${rOuter} 0 ${largeArc} 1 ${p2o.x.toFixed(2)} ${p2o.y.toFixed(2)}`,
                `L ${p2i.x.toFixed(2)} ${p2i.y.toFixed(2)}`,
                `A ${rInner} ${rInner} 0 ${largeArc} 0 ${p1i.x.toFixed(2)} ${p1i.y.toFixed(2)}`,
                'Z'
            ].join(' ');
        }

        function degVersCardinalCourt(deg) {
            if (!isNum(deg)) return '-';
            const norm = ((Number(deg) % 360) + 360) % 360;
            return CARDINAUX_16[Math.round(norm / 22.5) % 16];
        }

        function formaterDateLongueFr(dateIso) {
            if (!dateIso) return '';
            const [y, m, d] = dateIso.split('-').map(Number);
            const dt = new Date(y, m - 1, d);
            return dt.toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' });
        }

        function convertirVent(valKmh) {
            if (!isNum(valKmh)) return null;
            return state.windUnit === 'ms' ? Number(valKmh) / 3.6 : Number(valKmh);
        }

        /* ==================================================================
           Générateurs de Mini-Tableaux Jour / Mois / Année
           ================================================================== */

        /**
         * Mini-tableau 3 colonnes (ex: Max / Min, Max / Total, Max / Heures).
         */
        function buildTable3Cols({ unitLabel, col1Type, col1Label, col2Type, col2Label, rows, blankDailyCol1 = false, inactive = false }) {
            const c1Icon = col1Type === 'max' ? '▲ ' : '';
            const c2Icon = col2Type === 'min' ? '▼ ' : (col2Type === 'total' ? '+ ' : (col2Type === 'sun' ? '☀ ' : ''));

            let html = `<div class="stats-mini-table cols-3">`;
            html += `<span class="stat-unit-hdr">${unitLabel}</span>`;
            html += `<span class="stat-pill-hdr is-${col1Type}">${c1Icon}${col1Label}</span>`;
            html += `<span class="stat-pill-hdr is-${col2Type}">${c2Icon}${col2Label}</span>`;

            const labels = [
                ['daily', 'Jour'],
                ['monthly', 'Mois'],
                ['yearly', 'Année']
            ];

            labels.forEach(([key, label], idx) => {
                const r = rows[key] || [null, null];
                html += `<span class="stat-period-pill">${label}</span>`;
                if (idx === 0 && blankDailyCol1) {
                    html += `<span class="stat-cell-blank" aria-hidden="true"></span>`;
                } else {
                    html += `<span class="stat-cell-val">${inactive ? '-' : r[0]}</span>`;
                }
                html += `<span class="stat-cell-val">${inactive ? '-' : r[1]}</span>`;
            });

            html += `</div>`;
            return html;
        }

        /**
         * Mini-tableau 2 colonnes (Période | ▲ Max).
         */
        function buildTable2Cols({ unitLabel, rows, inactive = false }) {
            let html = `<div class="stats-mini-table cols-2">`;
            html += `<span class="stat-unit-hdr">${unitLabel}</span>`;
            html += `<span class="stat-pill-hdr is-max">▲ Max</span>`;

            [
                ['daily', 'Jour'],
                ['monthly', 'Mois'],
                ['yearly', 'Année']
            ].forEach(([key, label]) => {
                const val = rows[key] ?? '-';
                html += `<span class="stat-period-pill">${label}</span>`;
                html += `<span class="stat-cell-val">${inactive ? '-' : val}</span>`;
            });

            html += `</div>`;
            return html;
        }

        /* ==================================================================
           Générateurs d'Instruments SVG (Thermomètre, Jauge Radiale, Bécher, Boussole, Rose des Vents)
           ================================================================== */

        /**
         * 1. Thermomètre SVG (-40 à 60 °C)
         */
        function renderThermometer(containerId, { title, value, decimals = 1, periods, minKey, maxKey, forceInactive = false }) {
            const container = document.getElementById(containerId);
            if (!container) return;

            const active = !forceInactive && isNum(value);
            container.classList.toggle('is-inactive', !active);

            const clipId = `clip-thermo-${containerId}`;
            const ratio = active ? clamp((Number(value) - (-40)) / 100, 0, 1) : 0;
            const yTop = (138 - ratio * 120).toFixed(2);
            const hRect = (168 - Number(yTop)).toFixed(2);

            const scaleColors = ['#e60a17', '#ed6a6e', '#f3b6b8', '#8be8f7', '#1fd4f2'];
            const scaleTicks = [60, 40, 20, 0, -20, -40];

            let scaleSvg = '';
            scaleColors.forEach((col, idx) => {
                scaleSvg += `<rect x="64" y="${18 + idx * 24}" width="11" height="23" fill="${col}"/>`;
            });
            scaleTicks.forEach((t, idx) => {
                scaleSvg += `<text x="57" y="${22 + idx * 24}" text-anchor="end" fill="#cdd5dd" font-size="11">${t}</text>`;
            });

            const mercurySvg = active ? `
                <g clip-path="url(#${clipId})">
                    <rect class="mercury-rect" x="108" y="${yTop}" width="28" height="${hRect}" fill="#e6000e"/>
                    <circle cx="122" cy="162" r="19" fill="#e6000e"/>
                </g>
            ` : '';

            const valueSvg = active
                ? `<text x="93" y="175" text-anchor="end" fill="#f3f6f9" font-size="21" font-weight="500">${fmt(value, decimals)} °C</text>`
                : '';

            const p = periods || {};
            const tableHtml = buildTable3Cols({
                unitLabel: '°C',
                col1Type: 'max',
                col1Label: 'Max',
                col2Type: 'min',
                col2Label: 'Min',
                inactive: !active && !(p.yearly && isNum(p.yearly[maxKey])),
                rows: {
                    daily:   [fmt(p.daily?.[maxKey], decimals),   fmt(p.daily?.[minKey], decimals)],
                    monthly: [fmt(p.monthly?.[maxKey], decimals), fmt(p.monthly?.[minKey], decimals)],
                    yearly:  [fmt(p.yearly?.[maxKey], decimals),  fmt(p.yearly?.[minKey], decimals)]
                }
            });

            container.innerHTML = `
                <h3 class="instrument-title">${title}</h3>
                <div class="gauge-svg-wrap">
                    <svg viewBox="0 0 210 200" role="img" aria-label="${title} : ${active ? fmt(value, decimals) + ' °C' : 'indisponible'}">
                        <defs>
                            <clipPath id="${clipId}">
                                <path d="M 112.5 144.8 L 112.5 27 A 9.5 9.5 0 0 1 131.5 27 L 131.5 144.8 A 19 19 0 1 1 112.5 144.8 Z"/>
                            </clipPath>
                        </defs>
                        ${scaleSvg}
                        ${mercurySvg}
                        <path d="M 109 143.03 L 109 27 A 13 13 0 0 1 135 27 L 135 143.03 A 23 23 0 1 1 109 143.03 Z"
                              fill="none" stroke="#9aa5b1" stroke-width="2"/>
                        ${valueSvg}
                    </svg>
                </div>
                ${tableHtml}
            `;
        }

        /**
         * 2. Jauge Radiale SVG à segments colorés et aiguille bleue
         */
        function renderRadialGauge(containerId, {
            title, value, min, max, decimals = 1, unitDisplay = '', palette, ticks, tableHtml, forceInactive = false
        }) {
            const container = document.getElementById(containerId);
            if (!container) return;

            const active = !forceInactive && isNum(value);
            container.classList.toggle('is-inactive', !active);

            const cx = 105;
            const cy = 102;
            const segCount = palette.length;
            const segSpan = 270 / segCount;

            let arcsSvg = '';
            palette.forEach((color, i) => {
                const a1 = 135 + i * segSpan + 0.55;
                const a2 = 135 + (i + 1) * segSpan - 0.55;
                arcsSvg += `<path d="${describeAnnulusSector(cx, cy, 68, 83, a1, a2)}" fill="${color}"/>`;
            });

            let ticksSvg = '';
            ticks.forEach(tk => {
                const val = typeof tk === 'object' ? tk.val : tk;
                const lbl = typeof tk === 'object' ? tk.label : String(tk);
                const ang = 135 + ((val - min) / (max - min)) * 270;
                const pos = polarToCartesian(cx, cy, 51, ang);
                ticksSvg += `<text x="${pos.x.toFixed(1)}" y="${pos.y.toFixed(1)}" text-anchor="middle" dominant-baseline="central" fill="#dbe3eb" font-size="11">${lbl}</text>`;
            });

            const ratio = active ? clamp((Number(value) - min) / (max - min), 0, 1) : 0;
            const rotDeg = (-135 + ratio * 270).toFixed(2);

            const needleSvg = active ? `
                <g class="gauge-needle" transform="translate(${cx}, ${cy}) rotate(${rotDeg})">
                    <polygon points="-3.6,15 3.6,15 1.1,-76 -1.1,-76" fill="#099ad9"/>
                </g>
            ` : '';

            const valText = active ? fmt(value, decimals) : '';

            container.innerHTML = `
                <h3 class="instrument-title">${title}</h3>
                <div class="gauge-svg-wrap">
                    <svg viewBox="0 0 210 205" role="img" aria-label="${title} : ${active ? valText + ' ' + unitDisplay : 'indisponible'}">
                        <circle cx="${cx}" cy="${cy}" r="90" fill="none" stroke="#9aa5b1" stroke-width="1.8"/>
                        ${arcsSvg}
                        ${ticksSvg}
                        ${unitDisplay ? `<text x="${cx}" y="135" text-anchor="middle" fill="#cbd5e1" font-size="12">${unitDisplay}</text>` : ''}
                        ${active ? `<text x="${cx}" y="167" text-anchor="middle" fill="#f3f6f9" font-size="24" font-weight="500">${valText}</text>` : ''}
                        ${needleSvg}
                        <circle cx="${cx}" cy="${cy}" r="12" fill="#13191e" stroke="#7f8c98" stroke-width="2.2"/>
                    </svg>
                </div>
                ${tableHtml}
            `;
        }

        /**
         * 3. Pluviomètre Bécher en U SVG (Pluie & Évapotranspiration)
         */
        function renderBeaker(containerId, { title, value, maxScale, ticks, decimals = 1, tableHtml, forceInactive = false }) {
            const container = document.getElementById(containerId);
            if (!container) return;

            const active = !forceInactive && isNum(value);
            container.classList.toggle('is-inactive', !active);

            const clipId = `clip-beaker-${containerId}`;
            const barColors = ['#067091', '#0aa4cc', '#2bd2f2', '#8ceafa', '#d4f7fd'];

            let scaleSvg = '';
            barColors.forEach((col, idx) => {
                scaleSvg += `<rect x="46" y="${20 + idx * 24}" width="12" height="23" fill="${col}"/>`;
            });
            ticks.forEach((t, idx) => {
                scaleSvg += `<text x="39" y="${24 + idx * 24}" text-anchor="end" fill="#cdd5dd" font-size="11">${t}</text>`;
            });

            const ratio = active ? clamp(Number(value) / maxScale, 0, 1) : 0;
            const fillH = (ratio * 118).toFixed(2);
            const fillY = (139 - Number(fillH)).toFixed(2);

            const waterSvg = (active && ratio > 0) ? `
                <g clip-path="url(#${clipId})">
                    <rect class="beaker-fill-rect" x="76" y="${fillY}" width="90" height="${fillH}" fill="rgba(18, 194, 238, 0.72)"/>
                </g>
            ` : '';

            container.innerHTML = `
                <h3 class="instrument-title">${title}</h3>
                <div class="gauge-svg-wrap">
                    <svg viewBox="0 0 210 205" role="img" aria-label="${title} : ${active ? fmt(value, decimals) + ' mm' : 'indisponible'}">
                        <defs>
                            <clipPath id="${clipId}">
                                <path d="M 77 20 L 77 124 A 15 15 0 0 0 92 139 L 150 139 A 15 15 0 0 0 165 124 L 165 20 Z"/>
                            </clipPath>
                        </defs>
                        ${scaleSvg}
                        ${waterSvg}
                        <path d="M 76 20 L 76 124 A 16 16 0 0 0 92 140 L 150 140 A 16 16 0 0 0 166 124 L 166 20"
                              fill="none" stroke="#9aa5b1" stroke-width="2.1" stroke-linecap="round"/>
                        ${active ? `<text x="121" y="175" text-anchor="middle" fill="#f3f6f9" font-size="24" font-weight="500">${fmt(value, decimals)} mm</text>` : ''}
                    </svg>
                </div>
                ${tableHtml}
            `;
        }

        /**
         * 4. Boussole Circulaire de Direction du Vent (Degrés ou Point Cardinal)
         */
        function renderWindCompass(containerId, { title, degValue, showCardinal = false }) {
            const container = document.getElementById(containerId);
            if (!container) return;

            const active = isNum(degValue);
            container.classList.toggle('is-inactive', !active);

            const cx = 105;
            const cy = 102;
            let ringSvg = '';
            for (let i = 0; i < 16; i++) {
                const a1 = -90 + i * 22.5 - 10.4;
                const a2 = -90 + i * 22.5 + 10.4;
                ringSvg += `<path d="${describeAnnulusSector(cx, cy, 69, 82, a1, a2)}" fill="#c5eafd"/>`;
            }

            const cardLabels = [
                { lbl: 'N',  ang: -90, big: true },
                { lbl: 'NE', ang: -45, big: false },
                { lbl: 'E',  ang: 0,   big: true },
                { lbl: 'SE', ang: 45,  big: false },
                { lbl: 'S',  ang: 90,  big: true },
                { lbl: 'SO', ang: 135, big: false },
                { lbl: 'O',  ang: 180, big: true },
                { lbl: 'NO', ang: 225, big: false }
            ];
            let labelsSvg = '';
            cardLabels.forEach(c => {
                const p = polarToCartesian(cx, cy, 51, c.ang);
                labelsSvg += `<text x="${p.x.toFixed(1)}" y="${p.y.toFixed(1)}" text-anchor="middle" dominant-baseline="central" fill="#e2e8f0" font-size="${c.big ? '14' : '10.5'}">${c.lbl}</text>`;
            });

            const normDeg = active ? (((Number(degValue) % 360) + 360) % 360) : 0;
            const centerText = active
                ? (showCardinal ? degVersCardinalCourt(normDeg) : `${Math.round(normDeg)}°`)
                : '—';

            const pointerSvg = active ? `
                <g class="gauge-needle" transform="translate(${cx}, ${cy}) rotate(${normDeg})">
                    <polygon points="0,-65 -11,-89 11,-89" fill="#0685c5"/>
                </g>
            ` : '';

            container.innerHTML = `
                <h3 class="instrument-title">${title}</h3>
                <div class="gauge-svg-wrap">
                    <svg viewBox="0 0 210 205" role="img" aria-label="${title} : ${centerText}">
                        <circle cx="${cx}" cy="${cy}" r="89" fill="none" stroke="#9aa5b1" stroke-width="1.8"/>
                        ${ringSvg}
                        ${labelsSvg}
                        <text x="${cx}" y="${cy + 2}" text-anchor="middle" dominant-baseline="central" fill="#f3f6f9" font-size="25" font-weight="500">${centerText}</text>
                        ${pointerSvg}
                    </svg>
                </div>
            `;
        }

        /**
         * 5. Rose des Vents Polaire 16 Secteurs (Répartition % & Vitesse moyenne)
         */
        function renderWindRose(containerId, { title, subtitle, values16, unitSuffix }) {
            const container = document.getElementById(containerId);
            if (!container) return;

            const cx = 150;
            const cy = 150;
            const arr = Array.isArray(values16) && values16.length === 16 ? values16.map(Number) : new Array(16).fill(0);
            const maxVal = Math.max(...arr, 0);

            const rBase = 28;
            const rMax = 122;

            let petalsSvg = '';
            for (let i = 0; i < 16; i++) {
                const val = arr[i] || 0;
                const r = maxVal > 0 ? (rBase + (val / maxVal) * (rMax - rBase)) : rBase;
                const centerDeg = -90 + i * 22.5;
                const a1 = centerDeg - 9.0;
                const a2 = centerDeg + 9.0;
                const p1 = polarToCartesian(cx, cy, r, a1);
                const p2 = polarToCartesian(cx, cy, r, a2);
                const tip = `M ${cx} ${cy} L ${p1.x.toFixed(2)} ${p1.y.toFixed(2)} A ${r.toFixed(2)} ${r.toFixed(2)} 0 0 1 ${p2.x.toFixed(2)} ${p2.y.toFixed(2)} Z`;
                petalsSvg += `<path class="windrose-petal" d="${tip}" fill="#00b7f1"><title>${CARDINAUX_16[i]} : ${fmt(val, 1)} ${unitSuffix}</title></path>`;
            }

            container.innerHTML = `
                <h3 class="instrument-title">${title}</h3>
                <p class="instrument-subtitle">${subtitle}</p>
                <div class="windrose-svg-wrap">
                    <svg viewBox="0 0 300 300" role="img" aria-label="${title}">
                        <circle cx="${cx}" cy="${cy}" r="134" fill="none" stroke="#9aa5b1" stroke-width="1.6"/>
                        <circle cx="${cx}" cy="${cy}" r="100.5" fill="none" stroke="rgba(255,255,255,0.22)" stroke-dasharray="1.5 3.8"/>
                        <circle cx="${cx}" cy="${cy}" r="67" fill="none" stroke="rgba(255,255,255,0.22)" stroke-dasharray="1.5 3.8"/>
                        <circle cx="${cx}" cy="${cy}" r="33.5" fill="none" stroke="rgba(255,255,255,0.22)" stroke-dasharray="1.5 3.8"/>
                        <text x="${cx}" y="30" text-anchor="middle" fill="#f3f6f9" font-size="14">N</text>
                        ${petalsSvg}
                        <circle cx="${cx}" cy="${cy}" r="4.5" fill="#13191e"/>
                    </svg>
                </div>
            `;
        }

        /* ==================================================================
           Rendu Complet des Onglets Actuel, Vent et Intérieur
           ================================================================== */

        function mettreAJourTousLesInstruments(data) {
            const cur = data?.current || {};
            const per = data?.periods || { daily: {}, monthly: {}, yearly: {} };

            // --- ONGLET 1 : ACTUEL ---
            renderThermometer('inst-temp', {
                title: 'Température',
                value: cur.temp,
                periods: per,
                minKey: 'temp_min',
                maxKey: 'temp_max'
            });

            renderRadialGauge('inst-hum', {
                title: 'Humidité',
                value: cur.hum,
                min: 0,
                max: 100,
                decimals: 0,
                unitDisplay: '%',
                palette: PALETTES.humidity,
                ticks: [0, 20, 40, 60, 80, 100],
                tableHtml: buildTable3Cols({
                    unitLabel: '%',
                    col1Type: 'max',
                    col1Label: 'Max',
                    col2Type: 'min',
                    col2Label: 'Min',
                    inactive: !isNum(cur.hum),
                    rows: {
                        daily:   [fmt(per.daily?.hum_max, 0),   fmt(per.daily?.hum_min, 0)],
                        monthly: [fmt(per.monthly?.hum_max, 0), fmt(per.monthly?.hum_min, 0)],
                        yearly:  [fmt(per.yearly?.hum_max, 0),  fmt(per.yearly?.hum_min, 0)]
                    }
                })
            });

            renderRadialGauge('inst-pres', {
                title: 'Pression atmosphérique',
                value: cur.pres,
                min: 950,
                max: 1050,
                decimals: 1,
                unitDisplay: 'hPa',
                palette: PALETTES.pressure,
                ticks: [950, 970, 990, 1010, 1030, 1050],
                tableHtml: buildTable3Cols({
                    unitLabel: 'hPa',
                    col1Type: 'max',
                    col1Label: 'Max',
                    col2Type: 'min',
                    col2Label: 'Min',
                    inactive: !isNum(cur.pres),
                    rows: {
                        daily:   [fmt(per.daily?.pres_max, 1),   fmt(per.daily?.pres_min, 1)],
                        monthly: [fmt(per.monthly?.pres_max, 1), fmt(per.monthly?.pres_min, 1)],
                        yearly:  [fmt(per.yearly?.pres_max, 1),  fmt(per.yearly?.pres_min, 1)]
                    }
                })
            });

            renderThermometer('inst-dew', {
                title: 'Point de rosée',
                value: cur.dew,
                periods: per,
                minKey: 'dew_min',
                maxKey: 'dew_max'
            });

            renderThermometer('inst-chill', {
                title: 'Refroidissement éolien',
                value: cur.chill ?? cur.temp,
                periods: per,
                minKey: 'chill_min',
                maxKey: 'chill_max'
            });

            renderThermometer('inst-heat', {
                title: 'Indice de chaleur',
                value: cur.heat,
                periods: per,
                minKey: 'heat_min',
                maxKey: 'heat_max',
                forceInactive: !isNum(cur.heat)
            });

            // Pluie & Intensité
            const rainVal = isNum(cur.rain_daily) ? cur.rain_daily : (isNum(per.daily?.rain_total) ? per.daily.rain_total : null);
            renderBeaker('inst-rain', {
                title: 'Pluie',
                value: rainVal,
                maxScale: 100,
                ticks: [100, 80, 60, 40, 20, 0],
                decimals: 1,
                tableHtml: buildTable3Cols({
                    unitLabel: 'mm',
                    col1Type: 'max',
                    col1Label: 'Max',
                    col2Type: 'total',
                    col2Label: 'Total',
                    blankDailyCol1: true,
                    inactive: !isNum(rainVal),
                    rows: {
                        daily:   ['', fmt(per.daily?.rain_total ?? rainVal, 1)],
                        monthly: [fmt(per.monthly?.rain_day_max, 1), fmt(per.monthly?.rain_total, 1)],
                        yearly:  [fmt(per.yearly?.rain_day_max, 1),  fmt(per.yearly?.rain_total, 1)]
                    }
                })
            });

            const rateVal = isNum(cur.rain_rate) ? cur.rain_rate : (isNum(cur.temp) ? 0.0 : null);
            renderRadialGauge('inst-rain-rate', {
                title: 'Intensité de pluie',
                value: rateVal,
                min: 0,
                max: 50,
                decimals: 1,
                unitDisplay: 'mm/h',
                palette: PALETTES.rainRate,
                ticks: [0, 10, 20, 30, 40, 50],
                tableHtml: buildTable2Cols({
                    unitLabel: 'mm/h',
                    inactive: !isNum(rateVal),
                    rows: {
                        daily:   fmt(per.daily?.rain_rate_max ?? 0, 1),
                        monthly: fmt(per.monthly?.rain_rate_max ?? 0, 1),
                        yearly:  fmt(per.yearly?.rain_rate_max ?? 0, 1)
                    }
                })
            });

            // Solaire, Évapotranspiration, UV
            renderRadialGauge('inst-solar', {
                title: 'Rayonnement solaire',
                value: cur.solar,
                min: 0,
                max: 1500,
                decimals: 1,
                unitDisplay: 'W/m²',
                palette: PALETTES.solar,
                ticks: [0, 300, 600, 900, 1200, 1500],
                tableHtml: buildTable3Cols({
                    unitLabel: 'W/m²',
                    col1Type: 'max',
                    col1Label: 'Max',
                    col2Type: 'sun',
                    col2Label: 'Heures',
                    inactive: !isNum(cur.solar),
                    rows: {
                        daily:   [fmt(per.daily?.solar_max, 1),   fmt(per.daily?.sun_hours ?? 0, 1)],
                        monthly: [fmt(per.monthly?.solar_max, 1), fmt(per.monthly?.sun_hours ?? 0, 1)],
                        yearly:  [fmt(per.yearly?.solar_max, 1),  fmt(per.yearly?.sun_hours ?? 0, 1)]
                    }
                })
            });

            renderBeaker('inst-et', {
                title: 'Évapotranspiration',
                value: cur.et,
                maxScale: 10,
                ticks: [10, 8, 6, 4, 2, 0],
                decimals: 1,
                forceInactive: !isNum(cur.et),
                tableHtml: buildTable3Cols({
                    unitLabel: 'mm',
                    col1Type: 'max',
                    col1Label: 'Max',
                    col2Type: 'total',
                    col2Label: 'Total',
                    blankDailyCol1: true,
                    inactive: !isNum(cur.et),
                    rows: {
                        daily:   ['', fmt(per.daily?.et_total, 1)],
                        monthly: [fmt(per.monthly?.et_day_max, 1), fmt(per.monthly?.et_total, 1)],
                        yearly:  [fmt(per.yearly?.et_day_max, 1),  fmt(per.yearly?.et_total, 1)]
                    }
                })
            });

            renderRadialGauge('inst-uv', {
                title: 'Indice UV',
                value: cur.uv,
                min: 0,
                max: 12,
                decimals: 1,
                unitDisplay: '',
                palette: PALETTES.uv,
                ticks: [
                    { val: 3, label: '3' },
                    { val: 6, label: '6' },
                    { val: 8, label: '8' },
                    { val: 11, label: '11+' }
                ],
                tableHtml: buildTable2Cols({
                    unitLabel: '',
                    inactive: !isNum(cur.uv),
                    rows: {
                        daily:   fmt(per.daily?.uv_max, 1),
                        monthly: fmt(per.monthly?.uv_max, 1),
                        yearly:  fmt(per.yearly?.uv_max, 1)
                    }
                })
            });

            // --- ONGLET 2 : VENT ---
            const isMs = state.windUnit === 'ms';
            const wUnitLbl = isMs ? 'm/s' : 'km/h';
            const wScaleMax = isMs ? 50 : 100;
            const wTicks = isMs ? [0, 10, 20, 30, 40, 50] : [0, 20, 40, 60, 80, 100];

            renderRadialGauge('inst-wind-speed', {
                title: 'Vitesse du vent',
                value: convertirVent(cur.wind),
                min: 0,
                max: wScaleMax,
                decimals: 1,
                unitDisplay: wUnitLbl,
                palette: PALETTES.wind,
                ticks: wTicks,
                tableHtml: buildTable2Cols({
                    unitLabel: wUnitLbl,
                    inactive: !isNum(cur.wind),
                    rows: {
                        daily:   fmt(convertirVent(per.daily?.wind_max), 1),
                        monthly: fmt(convertirVent(per.monthly?.wind_max), 1),
                        yearly:  fmt(convertirVent(per.yearly?.wind_max), 1)
                    }
                })
            });

            const avgWindSrc = isNum(cur.wind_avg) ? cur.wind_avg : cur.wind;
            renderRadialGauge('inst-wind-avg', {
                title: 'Vitesse moyenne du vent',
                value: convertirVent(avgWindSrc),
                min: 0,
                max: wScaleMax,
                decimals: 1,
                unitDisplay: wUnitLbl,
                palette: PALETTES.wind,
                ticks: wTicks,
                tableHtml: buildTable2Cols({
                    unitLabel: wUnitLbl,
                    inactive: !isNum(avgWindSrc),
                    rows: {
                        daily:   fmt(convertirVent(per.daily?.wind_avg_max ?? per.daily?.wind_max), 1),
                        monthly: fmt(convertirVent(per.monthly?.wind_avg_max ?? per.monthly?.wind_max), 1),
                        yearly:  fmt(convertirVent(per.yearly?.wind_avg_max ?? per.yearly?.wind_max), 1)
                    }
                })
            });

            const gustSrc = isNum(cur.gust) ? cur.gust : cur.wind;
            renderRadialGauge('inst-wind-gust', {
                title: 'Rafales de vent',
                value: convertirVent(gustSrc),
                min: 0,
                max: wScaleMax,
                decimals: 1,
                unitDisplay: wUnitLbl,
                palette: PALETTES.wind,
                ticks: wTicks,
                tableHtml: buildTable2Cols({
                    unitLabel: wUnitLbl,
                    inactive: !isNum(gustSrc),
                    rows: {
                        daily:   fmt(convertirVent(per.daily?.gust_max), 1),
                        monthly: fmt(convertirVent(per.monthly?.gust_max), 1),
                        yearly:  fmt(convertirVent(per.yearly?.gust_max), 1)
                    }
                })
            });

            renderWindCompass('inst-wind-dir', {
                title: 'Direction du vent',
                degValue: cur.dir,
                showCardinal: false
            });

            renderWindCompass('inst-wind-dir-avg', {
                title: 'Direction moyenne du vent',
                degValue: isNum(cur.dir_avg) ? cur.dir_avg : cur.dir,
                showCardinal: true
            });

            const roseDateLabel = formaterDateLongueFr(data?.selected_date || state.selectedDate);
            const distPct = data?.wind_rose?.distribution_pct || new Array(16).fill(0);
            const speedBySectorKmh = data?.wind_rose?.avg_speed_kmh || new Array(16).fill(0);
            const speedBySector = speedBySectorKmh.map(v => (isMs ? Number(v) / 3.6 : Number(v)));

            renderWindRose('inst-wind-dist', {
                title: 'Répartition du vent',
                subtitle: roseDateLabel,
                values16: distPct,
                unitSuffix: '%'
            });

            renderWindRose('inst-wind-rose-speed', {
                title: 'Vitesse moyenne du vent',
                subtitle: roseDateLabel,
                values16: speedBySector,
                unitSuffix: wUnitLbl
            });

            // --- ONGLET 3 : INTÉRIEUR ---
            renderThermometer('inst-in-temp', {
                title: 'Température intérieure',
                value: cur.indoor_temp,
                periods: per,
                minKey: 'in_temp_min',
                maxKey: 'in_temp_max'
            });

            renderThermometer('inst-in-dew', {
                title: 'Point de rosée intérieur',
                value: cur.indoor_dew,
                periods: per,
                minKey: 'in_dew_min',
                maxKey: 'in_dew_max',
                forceInactive: !isNum(cur.indoor_dew)
            });

            renderThermometer('inst-in-heat', {
                title: 'Indice de chaleur intérieur',
                value: cur.indoor_heat,
                periods: per,
                minKey: 'in_heat_min',
                maxKey: 'in_heat_max',
                forceInactive: !isNum(cur.indoor_heat)
            });

            renderRadialGauge('inst-in-hum', {
                title: 'Humidité intérieure',
                value: cur.indoor_hum,
                min: 0,
                max: 100,
                decimals: 0,
                unitDisplay: '%',
                palette: PALETTES.humidity,
                ticks: [0, 20, 40, 60, 80, 100],
                tableHtml: buildTable3Cols({
                    unitLabel: '%',
                    col1Type: 'max',
                    col1Label: 'Max',
                    col2Type: 'min',
                    col2Label: 'Min',
                    inactive: !isNum(cur.indoor_hum),
                    rows: {
                        daily:   [fmt(per.daily?.in_hum_max, 0),   fmt(per.daily?.in_hum_min, 0)],
                        monthly: [fmt(per.monthly?.in_hum_max, 0), fmt(per.monthly?.in_hum_min, 0)],
                        yearly:  [fmt(per.yearly?.in_hum_max, 0),  fmt(per.yearly?.in_hum_min, 0)]
                    }
                })
            });

            mettreAJourConfortThermique(cur.indoor_temp, cur.indoor_hum);
        }

        /**
         * Calcule et affiche l'indice de confort thermique intérieur (0-100 %) et les 4 pastilles (Chaud, Frais, Humide, Sec).
         */
        function mettreAJourConfortThermique(inTemp, inHum) {
            const fillEl = document.getElementById('comfort-fill');
            const barEl = document.getElementById('comfort-progressbar');
            const labelEl = document.getElementById('comfort-score-label');
            const bHot = document.getElementById('badge-hot');
            const bCold = document.getElementById('badge-cold');
            const bHumid = document.getElementById('badge-humid');
            const bDry = document.getElementById('badge-dry');
            const widget = document.getElementById('comfort-widget');

            if (!isNum(inTemp) || !isNum(inHum)) {
                widget.style.opacity = '0.32';
                fillEl.style.width = '0%';
                labelEl.textContent = '—';
                bHot.className = 'comfort-badge';
                bCold.className = 'comfort-badge';
                bHumid.className = 'comfort-badge';
                bDry.className = 'comfort-badge';
                return;
            }

            widget.style.opacity = '1';
            const t = Number(inTemp);
            const h = Number(inHum);

            // Zone optimale centrée sur 21,5 °C et 48 % HR
            const tempPenalty = Math.max(0, Math.abs(t - 21.5) - 1.0) * 13.5;
            const humPenalty = Math.max(0, Math.abs(h - 48.0) - 7.0) * 1.4;
            const score = Math.round(clamp(100 - tempPenalty - humPenalty, 5, 100));

            fillEl.style.width = `${score}%`;
            barEl.setAttribute('aria-valuenow', String(score));
            labelEl.textContent = `${score} %`;

            bHot.className = t > 25.0 ? 'comfort-badge is-active-hot' : 'comfort-badge';
            bCold.className = t < 19.0 ? 'comfort-badge is-active-cold' : 'comfort-badge';
            bHumid.className = h > 60.0 ? 'comfort-badge is-active-humid' : 'comfort-badge';
            bDry.className = h < 35.0 ? 'comfort-badge is-active-dry' : 'comfort-badge';
        }

        /* ==================================================================
           Onglet Évolution : Courbes Empilées Chart.js (Min / Moy / Max)
           ================================================================== */

        function calcSerieStats(series, minKey, avgKey, maxKey) {
            const mins = series.map(s => s[minKey]).filter(isNum).map(Number);
            const avgs = series.map(s => s[avgKey]).filter(isNum).map(Number);
            const maxs = series.map(s => s[maxKey]).filter(isNum).map(Number);
            return {
                min: mins.length ? Math.min(...mins) : null,
                avg: avgs.length ? (avgs.reduce((a, b) => a + b, 0) / avgs.length) : null,
                max: maxs.length ? Math.max(...maxs) : null
            };
        }

        function creerOptionsEvolution(unitSuffix, yBounds = {}) {
            return {
                responsive: true,
                maintainAspectRatio: false,
                animation: { duration: 220 },
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        display: true,
                        position: 'bottom',
                        labels: {
                            color: '#cdd5dd',
                            boxWidth: 11,
                            boxHeight: 11,
                            padding: 16,
                            font: { family: "'Plus Jakarta Sans', sans-serif", size: 12 }
                        }
                    },
                    tooltip: {
                        backgroundColor: '#0f1418',
                        borderColor: 'rgba(255,255,255,0.18)',
                        borderWidth: 1,
                        titleColor: '#f3f6f9',
                        bodyColor: '#cdd5dd',
                        padding: 10,
                        callbacks: {
                            label(ctx) {
                                const v = ctx.parsed.y;
                                if (!isNum(v)) return '';
                                const dec = unitSuffix === '%' ? 0 : (unitSuffix === 'mm' ? 2 : 1);
                                return ` ${ctx.dataset.label} : ${fmt(v, dec)} ${unitSuffix}`;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        border: { color: 'rgba(255,255,255,0.35)' },
                        ticks: {
                            color: '#cdd5dd',
                            maxTicksLimit: 24,
                            font: { family: "'Plus Jakarta Sans', sans-serif", size: 11 }
                        }
                    },
                    y: {
                        ...yBounds,
                        border: { color: 'rgba(255,255,255,0.35)' },
                        grid: {
                            color: 'rgba(255,255,255,0.16)',
                            tickBorderDash: [2, 3]
                        },
                        ticks: {
                            color: '#cdd5dd',
                            font: { family: "'Plus Jakarta Sans', sans-serif", size: 11 }
                        }
                    }
                }
            };
        }

        function upsertChart(key, canvasId, type, labels, datasets, options) {
            if (!state.charts[key]) {
                state.charts[key] = new window.Chart(document.getElementById(canvasId), {
                    type,
                    data: { labels, datasets },
                    options
                });
            } else {
                const c = state.charts[key];
                c.data.labels = labels;
                datasets.forEach((ds, idx) => {
                    if (c.data.datasets[idx]) {
                        c.data.datasets[idx].data = ds.data;
                    }
                });
                c.update('none');
            }
        }

        function mettreAJourEvolution(series) {
            const hasPoints = Array.isArray(series) && series.some(s => isNum(s.temp_avg) || isNum(s.hum_avg) || isNum(s.pres_avg) || isNum(s.wind_avg));
            el.emptyEvolution.hidden = hasPoints;
            el.evolutionChartsWrap.style.display = hasPoints ? 'block' : 'none';

            if (!hasPoints || typeof window.Chart === 'undefined') {
                return;
            }

            const labels = series.map(s => s.label);

            // 1. Température
            const tStats = calcSerieStats(series, 'temp_min', 'temp_avg', 'temp_max');
            document.getElementById('evo-temp-min').textContent = `${fmt(tStats.min, 1)} °C`;
            document.getElementById('evo-temp-avg').textContent = `${fmt(tStats.avg, 1)} °C`;
            document.getElementById('evo-temp-max').textContent = `${fmt(tStats.max, 1)} °C`;

            upsertChart('temp', 'chart-evo-temp', 'line', labels, [
                { label: 'Min', data: series.map(s => s.temp_min), borderColor: '#ef6c6c', backgroundColor: '#ef6c6c', borderWidth: 1.7, pointRadius: 2.5, tension: 0.25, spanGaps: true },
                { label: 'Moy', data: series.map(s => s.temp_avg), borderColor: '#e61717', backgroundColor: '#e61717', borderWidth: 2.3, pointRadius: 3, tension: 0.25, spanGaps: true },
                { label: 'Max', data: series.map(s => s.temp_max), borderColor: '#8d191c', backgroundColor: '#8d191c', borderWidth: 1.7, pointRadius: 2.5, tension: 0.25, spanGaps: true }
            ], creerOptionsEvolution('°C'));

            // 2. Humidité
            const hStats = calcSerieStats(series, 'hum_min', 'hum_avg', 'hum_max');
            document.getElementById('evo-hum-min').textContent = `${fmt(hStats.min, 0)} %`;
            document.getElementById('evo-hum-avg').textContent = `${fmt(hStats.avg, 0)} %`;
            document.getElementById('evo-hum-max').textContent = `${fmt(hStats.max, 0)} %`;

            upsertChart('hum', 'chart-evo-hum', 'line', labels, [
                { label: 'Min', data: series.map(s => s.hum_min), borderColor: '#5be2f8', backgroundColor: '#5be2f8', borderWidth: 1.7, pointRadius: 2.5, tension: 0.25, spanGaps: true },
                { label: 'Moy', data: series.map(s => s.hum_avg), borderColor: '#14bee0', backgroundColor: '#14bee0', borderWidth: 2.3, pointRadius: 3, tension: 0.25, spanGaps: true },
                { label: 'Max', data: series.map(s => s.hum_max), borderColor: '#0e728b', backgroundColor: '#0e728b', borderWidth: 1.7, pointRadius: 2.5, tension: 0.25, spanGaps: true }
            ], creerOptionsEvolution('%', { min: 0, max: 100 }));

            // 3. Pression atmosphérique
            const pStats = calcSerieStats(series, 'pres_min', 'pres_avg', 'pres_max');
            document.getElementById('evo-pres-min').textContent = `${fmt(pStats.min, 1)} hPa`;
            document.getElementById('evo-pres-avg').textContent = `${fmt(pStats.avg, 1)} hPa`;
            document.getElementById('evo-pres-max').textContent = `${fmt(pStats.max, 1)} hPa`;

            upsertChart('pres', 'chart-evo-pres', 'line', labels, [
                { label: 'Min', data: series.map(s => s.pres_min), borderColor: '#7e8dff', backgroundColor: '#7e8dff', borderWidth: 1.7, pointRadius: 2.5, tension: 0.25, spanGaps: true },
                { label: 'Moy', data: series.map(s => s.pres_avg), borderColor: '#4d5ef0', backgroundColor: '#4d5ef0', borderWidth: 2.3, pointRadius: 3, tension: 0.25, spanGaps: true },
                { label: 'Max', data: series.map(s => s.pres_max), borderColor: '#3b2db8', backgroundColor: '#3b2db8', borderWidth: 1.7, pointRadius: 2.5, tension: 0.25, spanGaps: true }
            ], creerOptionsEvolution('hPa'));

            // 4. Vent & Rafales
            const wAvgs = series.map(s => s.wind_avg).filter(isNum).map(Number);
            const gMaxs = series.map(s => s.gust_max).filter(isNum).map(Number);
            const wAvgMean = wAvgs.length ? (wAvgs.reduce((a, b) => a + b, 0) / wAvgs.length) : null;
            const gMaxPeak = gMaxs.length ? Math.max(...gMaxs) : null;

            document.getElementById('evo-wind-avg').textContent = `${fmt(wAvgMean, 1)} km/h`;
            document.getElementById('evo-wind-max').textContent = `${fmt(gMaxPeak, 1)} km/h`;

            upsertChart('wind', 'chart-evo-wind', 'line', labels, [
                { label: 'Vent moyen', data: series.map(s => s.wind_avg), borderColor: '#26a9e0', backgroundColor: '#26a9e0', borderWidth: 2.2, pointRadius: 2.5, tension: 0.25, spanGaps: true },
                { label: 'Rafales max', data: series.map(s => s.gust_max), borderColor: '#0b6fa4', backgroundColor: '#0b6fa4', borderWidth: 1.8, borderDash: [5, 4], pointRadius: 2.5, tension: 0.25, spanGaps: true }
            ], creerOptionsEvolution('km/h', { suggestedMin: 0 }));

            // 5. Pluie
            const rainVals = series.map(s => (isNum(s.rain) ? Number(s.rain) : 0));
            const rainTotal = rainVals.reduce((a, b) => a + b, 0);
            document.getElementById('evo-rain-tot').textContent = `${fmt(rainTotal, 2)} mm`;

            upsertChart('rain', 'chart-evo-rain', 'bar', labels, [
                { label: 'Pluie', data: rainVals, backgroundColor: 'rgba(0, 196, 240, 0.72)', borderColor: '#00c4f0', borderWidth: 1, borderRadius: 3 }
            ], creerOptionsEvolution('mm', { suggestedMin: 0 }));
        }

        /* ==================================================================
           Fraîcheur, Diagnostic & Navigation par Onglets
           ================================================================== */

        function formaterAgeSecondes(sec) {
            const s = Math.max(0, Math.floor(sec));
            if (s < 5) return "à l'instant";
            if (s < 60) return `il y a ${s} s`;
            const min = Math.floor(s / 60);
            if (min < 60) {
                const rem = s % 60;
                return min < 5 && rem > 0 ? `il y a ${min} min ${rem} s` : `il y a ${min} min`;
            }
            const h = Math.floor(min / 60);
            const remMin = min % 60;
            if (h < 24) return remMin > 0 ? `il y a ${h} h ${remMin} min` : `il y a ${h} h`;
            return `il y a ${Math.floor(h / 24)} j`;
        }

        function mettreAJourFraicheur() {
            const nowServer = new Date(Date.now() + state.serverClockOffsetMs);
            el.headerLocalTime.textContent = nowServer.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });

            if (state.lastMeasurementTs === null) {
                el.freshnessBadge.className = 'freshness-line';
                el.freshnessText.textContent = 'En attente du premier relevé WSLink';
                el.staleAlert.className = 'alert-banner is-info';
                if (el.staleAlert.dataset.mode !== 'waiting') {
                    el.staleAlert.dataset.mode = 'waiting';
                    el.staleAlertMessage.innerHTML =
                        'Aucun relevé n\'a encore été reçu. Consultez l\'onglet <button type="button" class="inline-link-btn" id="btn-open-aide">Aide</button> pour configurer WSLink.';
                    document.getElementById('btn-open-aide')?.addEventListener('click', () => activerOnglet('aide'));
                }
                el.staleAlert.hidden = false;
                return;
            }

            el.staleAlert.dataset.mode = 'live';
            const ageSec = Math.max(0, Math.round((nowServer.getTime() / 1000) - state.lastMeasurementTs));
            const ageLabel = formaterAgeSecondes(ageSec);

            if (ageSec > state.staleThresholdSec) {
                el.freshnessBadge.className = 'freshness-line is-stale';
                el.freshnessText.textContent = `Dernière mise à jour ${ageLabel} (> 10 min)`;
                el.staleAlert.className = 'alert-banner';
                el.staleAlertMessage.textContent =
                    `Alerte réception : aucun relevé reçu depuis plus de ${Math.floor(state.staleThresholdSec / 60)} minutes (dernier contact ${ageLabel}).`;
                el.staleAlert.hidden = false;
            } else {
                el.freshnessBadge.className = 'freshness-line is-fresh';
                el.freshnessText.textContent = `Mis à jour ${ageLabel}`;
                el.staleAlert.hidden = true;
            }
        }

        function afficherDiagnostic(diag) {
            if (!el.diagBanner || !el.diagText) return;
            if (!diag || !diag.timestamp) {
                el.diagBanner.className = 'diag-banner';
                el.diagText.textContent =
                    "Aucune requête de la station n'a encore atteint ce serveur. Relancez ./run.sh (port HTTPS 6585) et saisissez uniquement IP_LOCALE:6585 sans http:// dans WSLink.";
                return;
            }

            const code = Number(diag.http_code) || 0;
            const timeInfo = `${diag.date || ''} à ${diag.time || ''}`.trim();
            const protoInfo = `${diag.scheme || 'HTTP'} ${diag.method || 'GET'} ${diag.uri_path || ''} (${diag.protocol || 'Inconnu'})`;

            if (code === 200) {
                el.diagBanner.className = 'diag-banner is-ok';
                el.diagText.textContent = `Dernier contact réussi le ${timeInfo} via ${protoInfo} — HTTP 200 (${diag.status || 'OK'}).`;
            } else {
                el.diagBanner.className = 'diag-banner is-err';
                el.diagText.textContent = `Requête reçue le ${timeInfo} via ${protoInfo} mais rejetée (HTTP ${code}) — ${diag.status || 'Erreur'}.`;
            }
        }

        function activerOnglet(tabName) {
            const validTabs = ['actuel', 'vent', 'interieur', 'evolution', 'tableaux', 'previsions', 'sauvegarde', 'aide'];
            const target = validTabs.includes(tabName) ? tabName : 'actuel';
            state.activeTab = target;

            document.querySelectorAll('.nav-tab').forEach(btn => {
                const isMatch = btn.dataset.tab === target;
                btn.classList.toggle('is-active', isMatch);
                btn.setAttribute('aria-selected', isMatch ? 'true' : 'false');
            });

            validTabs.forEach(name => {
                const panel = document.getElementById(`view-${name}`);
                if (panel) panel.hidden = (name !== target);
            });

            if (window.history && window.history.replaceState) {
                const hash = target === 'actuel' ? '' : `#${target}`;
                window.history.replaceState(null, '', window.location.pathname + window.location.search + hash);
            }

            if (target === 'evolution') {
                Object.values(state.charts).forEach(c => c && c.resize());
            } else if (target === 'tableaux') {
                chargerTableaux();
                if (state.climChart) state.climChart.resize();
            } else if (target === 'previsions') {
                chargerPrevisions14Jours(false);
                if (state.forecastChart) state.forecastChart.resize();
            } else if (target === 'sauvegarde') {
                chargerInfosSauvegarde();
            }
        }

        function actualiserBoutonsDate() {
            const isToday = state.selectedDate >= state.todayDate;
            el.btnNextDay.disabled = isToday;
            el.btnToday.disabled = isToday;
        }

        function decalerDate(dateIso, deltaDays) {
            const [y, m, d] = dateIso.split('-').map(Number);
            const dt = new Date(Date.UTC(y, m - 1, d + deltaDays));
            return dt.toISOString().slice(0, 10);
        }

        /* ==================================================================
           Onglet Tableaux & Résumé Climatologique (Horaire, Mensuel, DJU)
           ================================================================== */

        function escapeHtml(val) {
            return String(val ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        function fmtPoint(val, dec = 1) {
            if (!isNum(val)) return '—';
            return Number(val).toFixed(dec);
        }

        function couleurBarreThermique(t) {
            if (!isNum(t)) return 'transparent';
            const v = Number(t);
            if (v < -5) return '#3b82f6';
            if (v < 0)  return '#00b4ff';
            if (v < 5)  return '#00e5a3';
            if (v < 10) return '#22d34b';
            if (v < 15) return '#84e10c';
            if (v < 20) return '#eab308';
            if (v < 25) return '#f97316';
            if (v < 30) return '#ef4444';
            return '#be123c';
        }

        function couleurBarrePluie(mm) {
            if (!isNum(mm) || Number(mm) <= 0) return 'transparent';
            const v = Number(mm);
            if (v < 2)  return '#38bdf8';
            if (v < 10) return '#0284c7';
            return '#6366f1';
        }

        function svgFlecheVentHoraire(deg, cardinal) {
            if (!isNum(deg)) return '';
            const blowAngle = (Number(deg) + 180) % 360;
            const tip = cardinal ? `Vent de secteur ${escapeHtml(cardinal)} (${Math.round(Number(deg))}°)` : `${Math.round(Number(deg))}°`;
            return `<svg class="ic-wind-arrow" viewBox="0 0 16 16" aria-label="${tip}" title="${tip}">
                <g transform="rotate(${blowAngle} 8 8)">
                    <polygon points="8,1.6 12.6,13.4 8,10.6 3.4,13.4" fill="#65c454" stroke="#1b3a1a" stroke-width="0.7"/>
                </g>
            </svg>`;
        }

        function svgDisqueSecteurRafale(sectorIdx, cardinal) {
            let wedge = '';
            if (isNum(sectorIdx)) {
                const centerDeg = Number(sectorIdx) * 22.5;
                const a1 = (centerDeg - 13) * Math.PI / 180;
                const a2 = (centerDeg + 13) * Math.PI / 180;
                const r = 10.5;
                const x1 = (13 + r * Math.sin(a1)).toFixed(2);
                const y1 = (13 - r * Math.cos(a1)).toFixed(2);
                const x2 = (13 + r * Math.sin(a2)).toFixed(2);
                const y2 = (13 - r * Math.cos(a2)).toFixed(2);
                wedge = `<path d="M 13 13 L ${x1} ${y1} A ${r} ${r} 0 0 1 ${x2} ${y2} Z" fill="#3b82f6" fill-opacity="0.9"/>`;
            }
            const label = cardinal ? `Direction rafale : ${escapeHtml(cardinal)}` : 'Direction rafale';
            return `<svg class="ic-sector-disc" viewBox="0 0 26 26" aria-label="${label}" title="${label}">
                <circle cx="13" cy="13" r="11" fill="rgba(255,255,255,0.04)" stroke="rgba(255,255,255,0.28)" stroke-width="1"/>
                <line x1="13" y1="2" x2="13" y2="24" stroke="rgba(255,255,255,0.2)" stroke-width="0.8"/>
                <line x1="2" y1="13" x2="24" y2="13" stroke="rgba(255,255,255,0.2)" stroke-width="0.8"/>
                ${wedge}
            </svg>`;
        }

        function iconeTempsCellule(iconType) {
            if (iconType === 'rain') {
                return '<span title="Précipitations observées">🌧️</span>';
            }
            if (iconType === 'sun') {
                return '<span title="Ensoleillement">☀️</span>';
            }
            return '';
        }

        function basculerSousVueTableaux(mode) {
            state.tabMode = mode === 'month' ? 'month' : 'day';
            document.querySelectorAll('[data-tab-mode]').forEach(b => {
                b.classList.toggle('is-active', b.dataset.tabMode === state.tabMode);
            });

            const dayControls = document.getElementById('tab-day-controls');
            const monthControls = document.getElementById('tab-month-controls');
            const subDay = document.getElementById('subview-tab-day');
            const subMonth = document.getElementById('subview-tab-month');

            if (dayControls) dayControls.hidden = (state.tabMode !== 'day');
            if (monthControls) monthControls.hidden = (state.tabMode !== 'month');
            if (subDay) subDay.hidden = (state.tabMode !== 'day');
            if (subMonth) subMonth.hidden = (state.tabMode !== 'month');

            if (state.tabMode === 'day' && state.climChart) {
                state.climChart.resize();
            }
        }

        function rendreResumeClimatologique(summary) {
            const s = summary || {};
            const setTxt = (id, txt) => {
                const n = document.getElementById(id);
                if (n) n.textContent = txt;
            };
            const setChip = (id, txt) => {
                const n = document.getElementById(id);
                if (!n) return;
                if (txt) {
                    n.textContent = txt;
                    n.hidden = false;
                } else {
                    n.hidden = true;
                }
            };

            setTxt('clim-date-subtitle', s.label_fr ? `${s.label_fr} (0h–24h)` : '0h à 24h locales');
            setTxt('clim-tx-val', isNum(s.temp_max) ? `${fmtPoint(s.temp_max, 1)}°C` : '—');
            setChip('clim-tx-time', s.temp_max_time ? `à ${s.temp_max_time}` : '');

            setTxt('clim-tn-val', isNum(s.temp_min) ? `${fmtPoint(s.temp_min, 1)}°C` : '—');
            setChip('clim-tn-time', s.temp_min_time ? `à ${s.temp_min_time}` : '');

            const mName = s.month_name_fr || 'ce mois';
            setTxt('clim-rec-tx-title', `Records en ${mName}`);
            setTxt('clim-rec-tn-title', `Records en ${mName}`);

            const rec = s.month_records || {};
            setTxt('clim-rec-tx-max', rec.tx_max && isNum(rec.tx_max.val) ? `${fmtPoint(rec.tx_max.val, 1)}°C` : '—');
            setTxt('clim-rec-tx-max-date', rec.tx_max?.date || '—');
            setTxt('clim-rec-tx-min', rec.tx_min && isNum(rec.tx_min.val) ? `${fmtPoint(rec.tx_min.val, 1)}°C` : '—');
            setTxt('clim-rec-tx-min-date', rec.tx_min?.date || '—');

            setTxt('clim-rec-tn-min', rec.tn_min && isNum(rec.tn_min.val) ? `${fmtPoint(rec.tn_min.val, 1)}°C` : '—');
            setTxt('clim-rec-tn-min-date', rec.tn_min?.date || '—');
            setTxt('clim-rec-tn-max', rec.tn_max && isNum(rec.tn_max.val) ? `${fmtPoint(rec.tn_max.val, 1)}°C` : '—');
            setTxt('clim-rec-tn-max-date', rec.tn_max?.date || '—');

            setTxt('clim-gust-val', isNum(s.gust_max) ? `${fmtPoint(s.gust_max, 1)} km/h` : '—');
            const gustParts = [];
            if (s.gust_max_time) gustParts.push(`à ${s.gust_max_time}`);
            if (s.gust_cardinal) gustParts.push(s.gust_cardinal);
            setChip('clim-gust-meta', gustParts.join(' · '));

            setTxt('clim-rain1h-val', isNum(s.rain_max_1h) ? `${fmtPoint(s.rain_max_1h, 1)} mm` : '0.0 mm');
            setTxt('clim-rainday-val', isNum(s.rain_total) ? `${fmtPoint(s.rain_total, 1)} mm` : '0.0 mm');

            setTxt('clim-djc-val', s.dju && isNum(s.dju.djc) ? fmtPoint(s.dju.djc, 1) : '—');
            setTxt('clim-djf-val', s.dju && isNum(s.dju.djf) ? fmtPoint(s.dju.djf, 1) : '—');

            // Bandeau de la prévision archivée pour cette journée
            const fcBand = document.getElementById('clim-fc-band');
            if (fcBand) {
                if (s.forecast) {
                    const fc = s.forecast;
                    setTxt('clim-fc-emoji', fc.weather_icon || '⛅');
                    setTxt('clim-fc-title', `Prévision : ${fc.weather_label || '—'}`);
                    setTxt('clim-fc-sub', `Champagne-sur-Seine · capturée le ${fc.captured_date || s.date}`);
                    const fcValsEl = document.getElementById('clim-fc-vals');
                    if (fcValsEl) {
                        const tLine = `<strong>${fmtPoint(fc.temp_min, 1)}° / ${fmtPoint(fc.temp_max, 1)}°</strong> prévu`;
                        const rLine = `🌧️ ${fmtPoint(fc.precip_mm ?? 0, 1)} mm · ☀️ ${fmtPoint(fc.sunshine_hours ?? 0, 1)} h`;
                        fcValsEl.innerHTML = `<span>${tLine}</span><span>${rLine}</span>`;
                    }
                    fcBand.hidden = false;
                } else {
                    fcBand.hidden = true;
                }
            }
        }

        const climFloatingLabelsPlugin = {
            id: 'climFloatingLabels',
            afterDatasetsDraw(chart) {
                const { ctx } = chart;
                const meta = chart.getDatasetMeta(0);
                const rawData = chart.data.datasets[0]?.data || [];
                if (!meta || !meta.data) return;

                ctx.save();
                ctx.font = '700 11px "Plus Jakarta Sans", sans-serif';
                ctx.textAlign = 'center';

                meta.data.forEach((barElem, idx) => {
                    const pair = rawData[idx];
                    if (!Array.isArray(pair) || !isNum(pair[0]) || !isNum(pair[1])) return;
                    const tn = Number(pair[0]);
                    const tx = Number(pair[1]);
                    const topY = Math.min(barElem.y, barElem.base);
                    const botY = Math.max(barElem.y, barElem.base);

                    ctx.fillStyle = '#f3f6f9';
                    ctx.textBaseline = 'bottom';
                    ctx.fillText(tx.toFixed(1), barElem.x, topY - 4);

                    ctx.fillStyle = '#9dd9ff';
                    ctx.textBaseline = 'top';
                    ctx.fillText(tn.toFixed(1), barElem.x, botY + 4);
                });
                ctx.restore();
            }
        };

        function rendreGraphiqueClimatologie(climObj) {
            if (!window.Chart || !climObj) return;
            const canvas = document.getElementById('chart-clim-bars');
            if (!canvas) return;

            const yearsArr = Array.isArray(climObj.same_day_years) ? climObj.same_day_years : [];
            const recentArr = Array.isArray(climObj.recent_days) ? climObj.recent_days : [];

            if (!state.climSeriesManual) {
                state.climSeriesMode = yearsArr.length >= 2 ? 'years' : 'recent';
                document.querySelectorAll('[data-clim-series]').forEach(b => {
                    b.classList.toggle('is-active', b.dataset.climSeries === state.climSeriesMode);
                });
            }

            const activeArr = state.climSeriesMode === 'years' ? yearsArr : recentArr;
            const heading = document.getElementById('clim-chart-heading');
            if (heading) {
                heading.textContent = state.climSeriesMode === 'years'
                    ? (climObj.day_month_title || 'Climatologie par année')
                    : (climObj.recent_title || 'Amplitudes Tn / Tx récentes');
            }

            const labels = activeArr.map(item => item.label);
            const pairs = activeArr.map(item => {
                const tn = Number(item.temp_min);
                const tx = Number(item.temp_max);
                // Garantir une hauteur visuelle minimale si Tn === Tx sur une journée tout juste commencée
                return tx - tn < 0.15 ? [tn, Number((tn + 0.15).toFixed(2))] : [tn, tx];
            });
            const exactPairs = activeArr.map(item => [Number(item.temp_min), Number(item.temp_max)]);

            let minV = 0;
            let maxV = 15;
            if (exactPairs.length > 0) {
                minV = Math.min(...exactPairs.map(p => p[0]));
                maxV = Math.max(...exactPairs.map(p => p[1]));
            }
            const pad = Math.max(2.5, (maxV - minV) * 0.22);

            if (state.climChart) {
                state.climChart.destroy();
                state.climChart = null;
            }

            state.climChart = new window.Chart(canvas.getContext('2d'), {
                type: 'bar',
                data: {
                    labels,
                    datasets: [{
                        label: 'Plage Tn – Tx (°C)',
                        data: pairs,
                        exactPairs,
                        backgroundColor: 'rgba(108, 178, 235, 0.88)',
                        hoverBackgroundColor: '#82c4f8',
                        borderColor: '#93d3ff',
                        borderWidth: 1,
                        borderRadius: 2,
                        borderSkipped: false,
                        maxBarThickness: 54
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    animation: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            backgroundColor: '#0f171e',
                            borderColor: 'rgba(255,255,255,0.18)',
                            borderWidth: 1,
                            callbacks: {
                                label(ctx) {
                                    const ep = ctx.dataset.exactPairs?.[ctx.dataIndex];
                                    if (!ep) return '';
                                    return `Min : ${ep[0].toFixed(1)} °C  |  Max : ${ep[1].toFixed(1)} °C`;
                                }
                            }
                        }
                    },
                    scales: {
                        x: {
                            grid: { display: false },
                            ticks: { color: '#cdd5dd', font: { size: 11, weight: '600' } }
                        },
                        y: {
                            suggestedMin: Math.floor(minV - pad),
                            suggestedMax: Math.ceil(maxV + pad),
                            grid: { color: 'rgba(255,255,255,0.07)' },
                            ticks: {
                                color: '#8a97a4',
                                font: { size: 11 },
                                callback: v => `${v}°`
                            },
                            title: {
                                display: true,
                                text: 'Températures (°C)',
                                color: '#8a97a4',
                                font: { size: 11 }
                            }
                        }
                    }
                },
                plugins: [climFloatingLabelsPlugin]
            });
        }

        function rendreTableauHoraire(rows) {
            const tbody = document.getElementById('tbody-hourly-table');
            if (!tbody) return;

            if (!Array.isArray(rows) || rows.length === 0) {
                tbody.innerHTML = '<tr><td colspan="9" style="text-align:center;color:var(--text-muted);padding:1.6rem;">Aucun relevé disponible pour cette journée.</td></tr>';
                return;
            }

            const html = rows.map(r => {
                const tBar = couleurBarreThermique(r.temp);
                const bioBar = couleurBarreThermique(r.bio);
                const dewBar = couleurBarreThermique(r.dew);
                const humBar = isNum(r.hum) ? '#0ea5e9' : 'transparent';
                const presBar = isNum(r.pres) ? '#f59e0b' : 'transparent';

                const tempCell = isNum(r.temp)
                    ? `<strong>${fmtPoint(r.temp, 1)}</strong> <span class="ic-unit">°C</span>`
                    : '—';

                let rainCell = '';
                if (r.show_rain_1h && isNum(r.rain_1h)) {
                    const isWet = Number(r.rain_1h) > 0;
                    const rDisp = Number(r.rain_1h) === 0 ? '0' : fmtPoint(r.rain_1h, 1);
                    rainCell = `<div class="ic-rain-slot${isWet ? ' is-wet' : ''}">
                        <span>${rDisp} mm/1h</span>
                        <span>${isWet ? '🌧️' : '☁️'}</span>
                    </div>`;
                }

                let windCell = '—';
                if (isNum(r.wind) || isNum(r.gust)) {
                    const wStr = isNum(r.wind) ? Math.round(Number(r.wind)) : '0';
                    const gStr = isNum(r.gust) ? (Number(r.gust) === 0 ? '0' : fmtPoint(r.gust, 1)) : '0';
                    windCell = `<div class="ic-wind-cell">
                        ${svgFlecheVentHoraire(r.dir, r.dir_cardinal)}
                        <div class="ic-wind-lines">
                            <span><strong>${wStr}</strong> <span class="ic-unit">km/h</span></span>
                            <span class="ic-wind-raf">raf. <strong>${gStr}</strong></span>
                        </div>
                    </div>`;
                }

                const humCell = isNum(r.hum) ? `<strong>${r.hum}%</strong>` : '—';
                const bioCell = isNum(r.bio) ? fmtPoint(r.bio, 1) : '—';
                const dewCell = isNum(r.dew) ? `<strong>${fmtPoint(r.dew, 1)}</strong> <span class="ic-unit">°C</span>` : '—';

                let presCell = '—';
                if (isNum(r.pres)) {
                    let arrow = '→';
                    let cls = '';
                    if (r.pres_trend === 'rising') { arrow = '↗'; cls = ' is-up'; }
                    else if (r.pres_trend === 'falling') { arrow = '↘'; cls = ' is-down'; }
                    presCell = `<div class="ic-pres-cell">
                        <span>${fmtPoint(r.pres, 1)} <span class="ic-unit">hPa</span></span>
                        <span class="ic-pres-trend${cls}">${arrow}</span>
                    </div>`;
                }

                return `<tr>
                    <td>${escapeHtml(r.time_label)}</td>
                    <td class="has-bar" style="--bar-color:${tBar}">${tempCell}</td>
                    <td>${iconeTempsCellule(r.weather_icon)}</td>
                    <td>${rainCell}</td>
                    <td>${windCell}</td>
                    <td class="has-bar" style="--bar-color:${humBar}">${humCell}</td>
                    <td class="has-bar" style="--bar-color:${bioBar}">${bioCell}</td>
                    <td class="has-bar" style="--bar-color:${dewBar}">${dewCell}</td>
                    <td class="has-bar" style="--bar-color:${presBar}">${presCell}</td>
                </tr>`;
            }).join('');

            tbody.innerHTML = html;
        }

        function badgeDeltaTemperature(realVal, fcVal) {
            if (!isNum(realVal) || !isNum(fcVal)) return '';
            const diff = Number(realVal) - Number(fcVal);
            const absDiff = Math.abs(diff);
            const sign = diff > 0.04 ? '+' : '';
            let cls = 'is-good';
            if (absDiff > 1.5) {
                cls = diff > 0 ? 'is-warm' : 'is-cool';
            }
            return `<span class="ic-delta-pill ${cls}">${sign}${diff.toFixed(1)}°</span>`;
        }

        function rendreTableauMensuel(monthView) {
            if (!monthView) return;
            const tbody = document.getElementById('tbody-monthly-table');
            const tfoot = document.getElementById('tfoot-monthly-table');
            const selectEl = document.getElementById('tab-month-select');
            const btnPrevM = document.getElementById('btn-tab-prev-month');
            const btnNextM = document.getElementById('btn-tab-next-month');

            if (selectEl && Array.isArray(monthView.available_months)) {
                selectEl.innerHTML = monthView.available_months.map(m =>
                    `<option value="${escapeHtml(m.value)}"${m.value === monthView.month ? ' selected' : ''}>${escapeHtml(m.label)}</option>`
                ).join('');
            }
            if (btnPrevM) {
                btnPrevM.dataset.targetMonth = monthView.prev_month || '';
                btnPrevM.textContent = `« ${monthView.prev_month_label || 'MOIS PRÉC.'}`;
            }
            if (btnNextM) {
                btnNextM.dataset.targetMonth = monthView.next_month || '';
                btnNextM.textContent = `${monthView.next_month_label || 'MOIS SUIV.'} »`;
                btnNextM.disabled = !monthView.can_next;
            }

            const tot = monthView.totals || {};
            const fcCmp = tot.forecast_compare || {};
            const setTxt = (id, v) => {
                const n = document.getElementById(id);
                if (n) n.textContent = v;
            };
            setTxt('mkpi-tn-avg', isNum(tot.tn_avg) ? `${fmtPoint(tot.tn_avg, 1)} °C (min ${fmtPoint(tot.tn_min, 1)}°)` : '—');
            setTxt('mkpi-tx-avg', isNum(tot.tx_avg) ? `${fmtPoint(tot.tx_avg, 1)} °C (max ${fmtPoint(tot.tx_max, 1)}°)` : '—');

            if (isNum(tot.rain_total)) {
                const rainCmpTxt = fcCmp.compared_days > 0
                    ? ` · Prévu ${fmtPoint(fcCmp.fc_rain_mm, 1)} mm`
                    : ` (${tot.rain_days || 0} j ≥ 1 mm)`;
                setTxt('mkpi-rain', `${fmtPoint(tot.rain_total, 1)} mm${rainCmpTxt}`);
            } else {
                setTxt('mkpi-rain', '—');
            }

            setTxt('mkpi-gust', isNum(tot.gust_max) ? `${fmtPoint(tot.gust_max, 1)} km/h` : '—');
            setTxt('mkpi-dju', `${fmtPoint(tot.djc_total ?? 0, 1)} DJC · ${fmtPoint(tot.djf_total ?? 0, 1)} DJF`);

            if (fcCmp.compared_days > 0) {
                const maeTxt = isNum(fcCmp.mae_temp) ? `±${fmtPoint(fcCmp.mae_temp, 1)}°C` : '—';
                const sunTxt = isNum(fcCmp.real_sun_h)
                    ? `☀️ ${fmtPoint(fcCmp.real_sun_h, 1)}h / ${fmtPoint(fcCmp.fc_sun_h, 1)}h prév.`
                    : `☀️ ${fmtPoint(fcCmp.fc_sun_h, 1)}h prév.`;
                setTxt('mkpi-fc-cmp', `${maeTxt} · ${sunTxt}`);
            } else {
                setTxt('mkpi-fc-cmp', 'Archivage auto actif');
            }

            if (!tbody) return;
            const days = Array.isArray(monthView.days) ? monthView.days : [];
            if (days.length === 0) {
                tbody.innerHTML = '<tr><td colspan="16" style="text-align:center;color:var(--text-muted);padding:1.6rem;">Aucune donnée pour ce mois.</td></tr>';
                if (tfoot) {
                    tfoot.innerHTML = '';
                    tfoot.hidden = true;
                }
                return;
            }

            const calIcon = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
            </svg>`;

            tbody.innerHTML = days.map(d => {
                const fc = d.forecast || null;
                const rowClasses = [];
                if (d.has_data || fc) rowClasses.push('is-clickable');
                else rowClasses.push('is-empty-day');
                if (d.is_weekend) rowClasses.push('ic-day-weekend');

                const tnBar = couleurBarreThermique(d.temp_min);
                const txBar = couleurBarreThermique(d.temp_max);
                const tavgBar = couleurBarreThermique(d.temp_avg);
                const rBar = couleurBarrePluie(d.rain_total);

                // Ciel prévu
                const skyCell = fc
                    ? `<span class="ic-sky-main"><span>${fc.weather_icon || '⛅'}</span><span>${escapeHtml(fc.weather_label || 'Prévu')}</span></span>`
                    : '—';

                // Soleil (h) : Relevé | Prévu
                const sunRealCell = isNum(d.sun_hours)
                    ? `<strong>${fmtPoint(d.sun_hours, 1)}</strong> <span class="ic-unit">h</span>`
                    : '—';
                const sunFcCell = fc && isNum(fc.sunshine_hours)
                    ? `<span class="ic-fc-val">${fmtPoint(fc.sunshine_hours, 1)}</span> <span class="ic-unit">h</span>`
                    : '—';

                // Température min (°C) : Relevé | Prévu (+ écart)
                const tnRealCell = isNum(d.temp_min)
                    ? `<strong>${fmtPoint(d.temp_min, 1)}°</strong>`
                    : '—';
                const tnFcCell = fc && isNum(fc.temp_min)
                    ? `<span class="ic-fc-val">${fmtPoint(fc.temp_min, 1)}°</span>${badgeDeltaTemperature(d.temp_min, fc.temp_min)}`
                    : '—';

                // Température max (°C) : Relevé | Prévu (+ écart)
                const txRealCell = isNum(d.temp_max)
                    ? `<strong>${fmtPoint(d.temp_max, 1)}°</strong>`
                    : '—';
                const txFcCell = fc && isNum(fc.temp_max)
                    ? `<span class="ic-fc-val">${fmtPoint(fc.temp_max, 1)}°</span>${badgeDeltaTemperature(d.temp_max, fc.temp_max)}`
                    : '—';

                // Température moyenne (°C) : Relevé | Prévu (+ écart)
                const tavgRealCell = isNum(d.temp_avg)
                    ? `<strong>${fmtPoint(d.temp_avg, 1)}°</strong>`
                    : '—';
                const tavgFcCell = fc && isNum(fc.temp_avg)
                    ? `<span class="ic-fc-val">${fmtPoint(fc.temp_avg, 1)}°</span>${badgeDeltaTemperature(d.temp_avg, fc.temp_avg)}`
                    : '—';

                // Précipitations (mm) : Relevé | Prévu (+ probabilité)
                const rainRealCell = isNum(d.rain_total)
                    ? `<strong>${fmtPoint(d.rain_total, 1)}</strong>`
                    : '—';
                const rainProb = fc && isNum(fc.precip_prob) ? `<span class="ic-fc-prob">(${fc.precip_prob}%)</span>` : '';
                const rainFcCell = fc && isNum(fc.precip_mm)
                    ? `<span class="ic-fc-val">${fmtPoint(fc.precip_mm, 1)}</span>${rainProb}`
                    : '—';

                // Rafale max (km/h) : Relevé (+ disque sectoriel) | Prévu
                const gustRealCell = isNum(d.gust_max)
                    ? `<div class="ic-gust-cell"><strong>${fmtPoint(d.gust_max, 1)}</strong>${svgDisqueSecteurRafale(d.gust_sector, d.gust_cardinal)}</div>`
                    : '—';
                const gustFcCell = fc && isNum(fc.gust_max)
                    ? `<span class="ic-fc-val">${Math.round(Number(fc.gust_max))}</span>`
                    : '—';

                const djcCell = isNum(d.djc) ? `${fmtPoint(d.djc, 1)}` : '—';

                const obsBadges = Array.isArray(d.events) && d.events.length > 0
                    ? `<div class="ic-obs-wrap">` + d.events.map(ev => {
                        const ico = ev.type === 'rain' ? '🌧️' : (ev.type === 'wind' ? '💨' : '☀️');
                        return `<span class="ic-obs-badge"><span class="ic-obs-hour">${escapeHtml(ev.hour)}</span><span class="ic-obs-icon">${ico}</span></span>`;
                    }).join('') + `</div>`
                    : '';

                const clickable = d.has_data || Boolean(fc);
                const dataAttr = clickable ? ` data-day-date="${escapeHtml(d.date)}" title="Voir le détail horaire et le résumé du ${escapeHtml(d.label)}"` : '';

                return `<tr class="${rowClasses.join(' ')}"${dataAttr}>
                    <td><span class="ic-day-link">${calIcon}<span>${escapeHtml(d.label)}</span></span></td>
                    <td class="is-group-end">${skyCell}</td>
                    <td>${sunRealCell}</td>
                    <td class="is-fc-col is-group-end">${sunFcCell}</td>
                    <td class="has-bar" style="--bar-color:${tnBar}">${tnRealCell}</td>
                    <td class="is-fc-col is-group-end">${tnFcCell}</td>
                    <td class="has-bar" style="--bar-color:${txBar}">${txRealCell}</td>
                    <td class="is-fc-col is-group-end">${txFcCell}</td>
                    <td class="has-bar" style="--bar-color:${tavgBar}">${tavgRealCell}</td>
                    <td class="is-fc-col is-group-end">${tavgFcCell}</td>
                    <td class="has-bar" style="--bar-color:${rBar}">${rainRealCell}</td>
                    <td class="is-fc-col is-group-end">${rainFcCell}</td>
                    <td>${gustRealCell}</td>
                    <td class="is-fc-col is-group-end">${gustFcCell}</td>
                    <td>${djcCell}</td>
                    <td style="text-align:left;">${obsBadges}</td>
                </tr>`;
            }).join('');

            // Ligne de synthèse mensuelle (moyennes & cumuls Relevé vs Prévu côte à côte)
            if (tfoot) {
                const hasAnySummary = (Number(tot.days_measured) > 0)
                    || [tot.fc_tn_avg, tot.fc_tx_avg, tot.fc_tavg_avg, tot.fc_rain_total, tot.fc_sun_total, tot.fc_gust_max].some(isNum);
                if (hasAnySummary) {
                    const fmtOpt = (val, dec, suffix = '') => isNum(val) ? `${fmtPoint(val, dec)}${suffix}` : '—';
                    tfoot.innerHTML = `<tr>
                        <td style="text-align:left;">Moy. / Cumul mois</td>
                        <td class="is-group-end">—</td>
                        <td>${fmtOpt(tot.sun_total, 1, ' h')}</td>
                        <td class="is-fc-col is-group-end">${fmtOpt(tot.fc_sun_total, 1, ' h')}</td>
                        <td>${fmtOpt(tot.tn_avg, 1, '°')}</td>
                        <td class="is-fc-col is-group-end">${fmtOpt(tot.fc_tn_avg, 1, '°')}</td>
                        <td>${fmtOpt(tot.tx_avg, 1, '°')}</td>
                        <td class="is-fc-col is-group-end">${fmtOpt(tot.fc_tx_avg, 1, '°')}</td>
                        <td>${fmtOpt(tot.tavg_avg, 1, '°')}</td>
                        <td class="is-fc-col is-group-end">${fmtOpt(tot.fc_tavg_avg, 1, '°')}</td>
                        <td>${isNum(tot.rain_total) && Number(tot.days_measured) > 0 ? fmtPoint(tot.rain_total, 1) : '—'}</td>
                        <td class="is-fc-col is-group-end">${fmtOpt(tot.fc_rain_total, 1)}</td>
                        <td>${fmtOpt(tot.gust_max, 1)}</td>
                        <td class="is-fc-col is-group-end">${isNum(tot.fc_gust_max) ? Math.round(Number(tot.fc_gust_max)) : '—'}</td>
                        <td>${Number(tot.days_measured) > 0 && isNum(tot.djc_total) ? fmtPoint(tot.djc_total, 1) : '—'}</td>
                        <td style="text-align:left;">${Number(tot.days_measured) || 0} j relevés</td>
                    </tr>`;
                    tfoot.hidden = false;
                } else {
                    tfoot.innerHTML = '';
                    tfoot.hidden = true;
                }
            }

            // Clic sur une journée du mois -> ouvre directement son tableau horaire et son résumé !
            tbody.querySelectorAll('tr[data-day-date]').forEach(tr => {
                tr.addEventListener('click', () => {
                    const targetDate = tr.getAttribute('data-day-date');
                    if (!targetDate) return;
                    state.tabDate = targetDate;
                    const dp = document.getElementById('tab-date-picker');
                    if (dp) dp.value = targetDate;
                    basculerSousVueTableaux('day');
                    chargerTableaux();
                });
            });
        }

        function actualiserBoutonsDateTableaux() {
            const btnNext = document.getElementById('btn-tab-next-day');
            const btnToday = document.getElementById('btn-tab-today');
            const isToday = state.tabDate >= state.todayDate;
            if (btnNext) btnNext.disabled = isToday;
            if (btnToday) btnToday.disabled = isToday;
        }

        async function chargerTableaux() {
            actualiserBoutonsDateTableaux();
            try {
                const url = `api/tableaux.php?date=${encodeURIComponent(state.tabDate)}&month=${encodeURIComponent(state.tabMonth)}&step=${encodeURIComponent(state.tabStep)}&_=${Date.now()}`;
                const res = await fetch(url, { cache: 'no-store' });
                const payload = await res.json();
                if (!res.ok || !payload || payload.ok !== true) {
                    throw new Error(payload?.error || `HTTP ${res.status}`);
                }

                state.lastTableauxPayload = payload;
                if (payload.today_date) {
                    const dp = document.getElementById('tab-date-picker');
                    if (dp) dp.max = payload.today_date;
                }

                if (payload.day_view) {
                    rendreResumeClimatologique(payload.day_view.summary);
                    rendreGraphiqueClimatologie(payload.day_view.climatology);
                    rendreTableauHoraire(payload.day_view.rows);
                }
                if (payload.month_view) {
                    rendreTableauMensuel(payload.month_view);
                }
                actualiserBoutonsDateTableaux();
            } catch (err) {
                console.error('Erreur chargement tableaux climatologiques :', err);
            }
        }

        function initialiserTableaux() {
            document.querySelectorAll('[data-tab-mode]').forEach(btn => {
                btn.addEventListener('click', () => {
                    basculerSousVueTableaux(btn.dataset.tabMode);
                });
            });

            document.querySelectorAll('[data-tab-step]').forEach(btn => {
                btn.addEventListener('click', () => {
                    const st = btn.dataset.tabStep;
                    if (!st || st === state.tabStep) return;
                    state.tabStep = st;
                    document.querySelectorAll('[data-tab-step]').forEach(b => {
                        b.classList.toggle('is-active', b.dataset.tabStep === state.tabStep);
                    });
                    chargerTableaux();
                });
            });

            document.querySelectorAll('[data-clim-series]').forEach(btn => {
                btn.addEventListener('click', () => {
                    const mode = btn.dataset.climSeries === 'years' ? 'years' : 'recent';
                    state.climSeriesMode = mode;
                    state.climSeriesManual = true;
                    document.querySelectorAll('[data-clim-series]').forEach(b => {
                        b.classList.toggle('is-active', b.dataset.climSeries === mode);
                    });
                    if (state.lastTableauxPayload?.day_view?.climatology) {
                        rendreGraphiqueClimatologie(state.lastTableauxPayload.day_view.climatology);
                    }
                });
            });

            const dp = document.getElementById('tab-date-picker');
            const btnPrevD = document.getElementById('btn-tab-prev-day');
            const btnNextD = document.getElementById('btn-tab-next-day');
            const btnTodayD = document.getElementById('btn-tab-today');

            if (dp) {
                dp.addEventListener('change', () => {
                    if (!dp.value) return;
                    state.tabDate = dp.value > state.todayDate ? state.todayDate : dp.value;
                    state.tabMonth = state.tabDate.slice(0, 7);
                    dp.value = state.tabDate;
                    chargerTableaux();
                });
            }
            if (btnPrevD) {
                btnPrevD.addEventListener('click', () => {
                    state.tabDate = decalerDate(state.tabDate, -1);
                    state.tabMonth = state.tabDate.slice(0, 7);
                    if (dp) dp.value = state.tabDate;
                    chargerTableaux();
                });
            }
            if (btnNextD) {
                btnNextD.addEventListener('click', () => {
                    const nxt = decalerDate(state.tabDate, 1);
                    if (nxt <= state.todayDate) {
                        state.tabDate = nxt;
                        state.tabMonth = state.tabDate.slice(0, 7);
                        if (dp) dp.value = state.tabDate;
                        chargerTableaux();
                    }
                });
            }
            if (btnTodayD) {
                btnTodayD.addEventListener('click', () => {
                    state.tabDate = state.todayDate;
                    state.tabMonth = state.todayDate.slice(0, 7);
                    if (dp) dp.value = state.tabDate;
                    chargerTableaux();
                });
            }

            const selM = document.getElementById('tab-month-select');
            const btnPrevM = document.getElementById('btn-tab-prev-month');
            const btnNextM = document.getElementById('btn-tab-next-month');

            if (selM) {
                selM.addEventListener('change', () => {
                    if (!selM.value) return;
                    state.tabMonth = selM.value;
                    chargerTableaux();
                });
            }
            if (btnPrevM) {
                btnPrevM.addEventListener('click', () => {
                    if (btnPrevM.dataset.targetMonth) {
                        state.tabMonth = btnPrevM.dataset.targetMonth;
                        chargerTableaux();
                    }
                });
            }
            if (btnNextM) {
                btnNextM.addEventListener('click', () => {
                    if (btnNextM.dataset.targetMonth && !btnNextM.disabled) {
                        state.tabMonth = btnNextM.dataset.targetMonth;
                        chargerTableaux();
                    }
                });
            }
        }

        /* ==================================================================
           Onglet Prévisions Météo à 14 Jours (Champagne-sur-Seine, 77430)
           ================================================================== */

        function rendreGraphiquePrevisions14Jours(days) {
            if (!window.Chart || !Array.isArray(days) || days.length === 0) return;
            const canvas = document.getElementById('chart-forecast-14d');
            if (!canvas) return;

            const labels = days.map(d => d.chart_label || d.date);
            const txSeries = days.map(d => (isNum(d.temp_max) ? Number(d.temp_max) : null));
            const tnSeries = days.map(d => (isNum(d.temp_min) ? Number(d.temp_min) : null));
            const rainSeries = days.map(d => (isNum(d.precip_mm) ? Number(d.precip_mm) : 0));

            if (state.forecastChart) {
                state.forecastChart.destroy();
                state.forecastChart = null;
            }

            state.forecastChart = new window.Chart(canvas.getContext('2d'), {
                data: {
                    labels,
                    datasets: [
                        {
                            type: 'line',
                            label: 'Tempé. max (°C)',
                            data: txSeries,
                            yAxisID: 'yTemp',
                            borderColor: '#ef4444',
                            backgroundColor: 'rgba(239, 68, 68, 0.15)',
                            borderWidth: 2.2,
                            pointRadius: 3,
                            tension: 0.3
                        },
                        {
                            type: 'line',
                            label: 'Tempé. min (°C)',
                            data: tnSeries,
                            yAxisID: 'yTemp',
                            borderColor: '#38bdf8',
                            backgroundColor: 'rgba(56, 189, 248, 0.12)',
                            borderWidth: 2.2,
                            pointRadius: 3,
                            tension: 0.3
                        },
                        {
                            type: 'bar',
                            label: 'Pluie prévue (mm)',
                            data: rainSeries,
                            yAxisID: 'yRain',
                            backgroundColor: 'rgba(0, 196, 240, 0.42)',
                            borderColor: '#00c4f0',
                            borderWidth: 1,
                            borderRadius: 3,
                            maxBarThickness: 26
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    animation: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            backgroundColor: '#0f171e',
                            borderColor: 'rgba(255,255,255,0.18)',
                            borderWidth: 1
                        }
                    },
                    scales: {
                        x: {
                            grid: { display: false },
                            ticks: { color: '#cdd5dd', font: { size: 11 } }
                        },
                        yTemp: {
                            type: 'linear',
                            position: 'left',
                            grid: { color: 'rgba(255,255,255,0.07)' },
                            ticks: { color: '#cdd5dd', font: { size: 11 }, callback: v => `${v}°` }
                        },
                        yRain: {
                            type: 'linear',
                            position: 'right',
                            beginAtZero: true,
                            suggestedMax: 10,
                            grid: { drawOnChartArea: false },
                            ticks: { color: '#5bc0f8', font: { size: 11 }, callback: v => `${v} mm` }
                        }
                    }
                }
            });
        }

        function rendreCartesPrevisions14Jours(days) {
            const grid = document.getElementById('forecast-14-grid');
            if (!grid) return;

            if (!Array.isArray(days) || days.length === 0) {
                grid.innerHTML = '<div class="empty-evo-box" style="grid-column:1/-1;">Aucune prévision disponible pour le moment. Vérifiez la connexion Internet du serveur puis cliquez sur Actualiser.</div>';
                return;
            }

            grid.innerHTML = days.map(d => {
                const probTxt = isNum(d.precip_prob) ? ` (${d.precip_prob}%)` : '';
                const gustCard = d.wind_cardinal ? ` · ${escapeHtml(d.wind_cardinal)}` : '';
                let todayRealBox = '';

                if (d.is_today && d.actual) {
                    const a = d.actual;
                    const parts = [];
                    if (isNum(a.temp_min) || isNum(a.temp_max)) {
                        parts.push(`T° ${fmtPoint(a.temp_min, 1)}° / ${fmtPoint(a.temp_max, 1)}°`);
                    }
                    if (isNum(a.rain_total)) {
                        parts.push(`Pluie ${fmtPoint(a.rain_total, 1)} mm`);
                    }
                    if (parts.length > 0) {
                        todayRealBox = `<div class="fc-today-real"><strong>Réel en cours :</strong><br>${parts.join(' · ')}</div>`;
                    }
                }

                return `<article class="fc-day-card${d.is_today ? ' is-today' : ''}">
                    <div>
                        <div class="fc-card-head">
                            <span class="fc-card-day">${escapeHtml(d.title_fr)}</span>
                            <span class="fc-card-date">${escapeHtml(d.sub_fr)}</span>
                        </div>
                        <div class="fc-card-sky">
                            <span class="fc-card-emoji" aria-hidden="true">${d.weather_icon || '⛅'}</span>
                            <span class="fc-card-wlabel">${escapeHtml(d.weather_label || '—')}</span>
                        </div>
                    </div>

                    <div class="fc-card-temps">
                        <span class="fc-temp-min" title="Température minimale prévue">${fmtPoint(d.temp_min, 1)}°</span>
                        <span class="ic-unit">/</span>
                        <span class="fc-temp-max" title="Température maximale prévue">${fmtPoint(d.temp_max, 1)}°C</span>
                    </div>

                    <div class="fc-card-metrics">
                        <div class="fc-metric-row">
                            <span class="fc-metric-key">☀️ Soleil</span>
                            <span class="fc-metric-val is-sun">${isNum(d.sunshine_hours) ? fmtPoint(d.sunshine_hours, 1) + ' h' : '—'}</span>
                        </div>
                        <div class="fc-metric-row">
                            <span class="fc-metric-key">🌧️ Pluie</span>
                            <span class="fc-metric-val is-rain">${isNum(d.precip_mm) ? fmtPoint(d.precip_mm, 1) + ' mm' + probTxt : '0.0 mm'}</span>
                        </div>
                        <div class="fc-metric-row">
                            <span class="fc-metric-key">💨 Rafales</span>
                            <span class="fc-metric-val">${isNum(d.gust_max) ? Math.round(Number(d.gust_max)) + ' km/h' + gustCard : '—'}</span>
                        </div>
                    </div>
                    ${todayRealBox}
                </article>`;
            }).join('');
        }

        async function chargerPrevisions14Jours(force = false) {
            const btn = document.getElementById('btn-refresh-forecast');
            const btnLbl = document.getElementById('btn-refresh-forecast-label');
            const syncInfo = document.getElementById('fc-sync-info');

            if (force && btn) {
                btn.disabled = true;
                if (btnLbl) btnLbl.textContent = 'Synchronisation…';
            }

            try {
                const url = `api/previsions.php?${force ? 'refresh=1&' : ''}_=${Date.now()}`;
                const res = await fetch(url, { cache: 'no-store' });
                const payload = await res.json();
                if (!res.ok || !payload || payload.ok !== true) {
                    throw new Error(payload?.error || `HTTP ${res.status}`);
                }

                if (syncInfo) {
                    const lastFr = payload.sync?.last_sync_fr
                        ? `Dernière mise à jour : ${payload.sync.last_sync_fr} · `
                        : '';
                    const acc = payload.accuracy;
                    const accTxt = acc && acc.compared_days > 0 && isNum(acc.mae_tx)
                        ? `Historique comparé : ${acc.compared_days} j (écart moyen Tx ±${fmtPoint(acc.mae_tx, 1)} °C).`
                        : 'Chaque jour, la prévision (soleil, pluie, T°, vent) est figée dans SQLite pour votre tableau quotidien « Prévision vs Réel ».';
                    syncInfo.textContent = lastFr + accTxt;
                }

                rendreGraphiquePrevisions14Jours(payload.forecast_days || []);
                rendreCartesPrevisions14Jours(payload.forecast_days || []);
            } catch (err) {
                console.error('Erreur chargement prévisions 14 jours :', err);
            } finally {
                if (btn) btn.disabled = false;
                if (btnLbl) btnLbl.textContent = 'Actualiser les prévisions';
            }
        }

        function initialiserPrevisions() {
            const btn = document.getElementById('btn-refresh-forecast');
            if (btn) {
                btn.addEventListener('click', () => chargerPrevisions14Jours(true));
            }
        }

        /* ==================================================================
           Sauvegarde & Restauration SQLite (Download / Upload)
           ================================================================== */

        function formaterOctets(bytes) {
            const b = Number(bytes);
            if (!Number.isFinite(b) || b <= 0) return '0 o';
            if (b < 1024) return `${b} o`;
            if (b < 1024 * 1024) return `${(b / 1024).toFixed(1).replace('.', ',')} Ko`;
            return `${(b / (1024 * 1024)).toFixed(2).replace('.', ',')} Mo`;
        }

        function afficherFeedbackSauvegarde(type, message) {
            const box = document.getElementById('backup-feedback');
            if (!box) return;
            if (!message) {
                box.hidden = true;
                return;
            }
            box.className = 'backup-feedback' + (type === 'ok' ? ' is-ok' : type === 'err' ? ' is-err' : '');
            box.textContent = message;
            box.hidden = false;
        }

        async function chargerInfosSauvegarde() {
            try {
                const res = await fetch(`api/backup.php?action=info&_=${Date.now()}`, { cache: 'no-store' });
                const info = await res.json();
                if (!res.ok || !info || info.ok !== true) {
                    throw new Error(info?.error || `HTTP ${res.status}`);
                }

                const setTxt = (id, val) => {
                    const node = document.getElementById(id);
                    if (node) node.textContent = val;
                };

                setTxt('db-stat-engine', `SQLite ${info.sqlite_version || '3'} (${info.journal_mode || 'WAL'})`);
                setTxt('db-stat-size', formaterOctets(info.db_size_bytes));
                setTxt('db-stat-readings', Number(info.readings_count || 0).toLocaleString('fr-FR'));
                setTxt('db-stat-days', Number(info.days_count || 0).toLocaleString('fr-FR'));
                setTxt('db-stat-first', info.first_reading?.label || 'Aucun relevé');
                setTxt('db-stat-last', info.last_reading?.label || 'Aucun relevé');

                const safetyBox = document.getElementById('safety-backup-box');
                const safetyMeta = document.getElementById('safety-backup-meta');
                if (safetyBox && safetyMeta) {
                    if (info.safety_backup && info.safety_backup.exists) {
                        safetyMeta.textContent = `Créée le ${info.safety_backup.label || '—'} (${formaterOctets(info.safety_backup.size_bytes)})`;
                        safetyBox.hidden = false;
                    } else {
                        safetyBox.hidden = true;
                    }
                }
            } catch (err) {
                console.error('Erreur lecture infos SQLite :', err);
            }
        }

        function initialiserGestionSauvegarde() {
            const btnRefreshDb = document.getElementById('btn-backup-refresh');
            const btnDownload = document.getElementById('btn-backup-download');
            const dlKeyInput = document.getElementById('backup-dl-key');
            const formUpload = document.getElementById('form-backup-upload');
            const fileInput = document.getElementById('backup-file-input');
            const btnUpload = document.getElementById('btn-backup-upload');
            const btnUploadLabel = document.getElementById('btn-backup-upload-label');
            const ulKeyInput = document.getElementById('backup-ul-key');
            const btnRestoreSafety = document.getElementById('btn-restore-safety');

            if (btnRefreshDb) {
                btnRefreshDb.addEventListener('click', () => chargerInfosSauvegarde());
            }

            if (btnDownload) {
                btnDownload.addEventListener('click', async () => {
                    const key = (dlKeyInput?.value || '').trim();
                    if (!key) {
                        afficherFeedbackSauvegarde('err', 'Veuillez renseigner la Touche de station pour télécharger la sauvegarde.');
                        return;
                    }

                    btnDownload.disabled = true;
                    try {
                        const url = `api/backup.php?action=download&secret_key=${encodeURIComponent(key)}&_=${Date.now()}`;
                        const res = await fetch(url, { cache: 'no-store' });
                        if (!res.ok) {
                            let errMsg = `Erreur HTTP ${res.status}`;
                            try {
                                const errJson = await res.json();
                                if (errJson?.error) errMsg = errJson.error;
                            } catch (_) {}
                            afficherFeedbackSauvegarde('err', errMsg);
                            return;
                        }

                        const blob = await res.blob();
                        const disposition = res.headers.get('Content-Disposition') || '';
                        const match = disposition.match(/filename="([^"]+)"/i);
                        const filename = match ? match[1] : `meteo-bresser-${state.todayDate}.sqlite`;

                        const blobUrl = URL.createObjectURL(blob);
                        const link = document.createElement('a');
                        link.href = blobUrl;
                        link.download = filename;
                        document.body.appendChild(link);
                        link.click();
                        document.body.removeChild(link);
                        setTimeout(() => URL.revokeObjectURL(blobUrl), 2000);

                        afficherFeedbackSauvegarde('ok', `Sauvegarde « ${filename} » téléchargée (${formaterOctets(blob.size)}).`);
                    } catch (err) {
                        afficherFeedbackSauvegarde('err', 'Impossible de télécharger la sauvegarde : ' + (err.message || err));
                    } finally {
                        btnDownload.disabled = false;
                    }
                });
            }

            if (formUpload) {
                formUpload.addEventListener('submit', async (ev) => {
                    ev.preventDefault();
                    if (!fileInput?.files || fileInput.files.length === 0) {
                        afficherFeedbackSauvegarde('err', 'Veuillez sélectionner un fichier .sqlite à importer.');
                        return;
                    }

                    const selectedMode = formUpload.querySelector('input[name="mode"]:checked')?.value || 'merge';
                    if (selectedMode === 'replace') {
                        const ok = window.confirm(
                            'Attention : toutes les données actuelles vont être remplacées par le fichier sélectionné (une copie de sécurité automatique .bak sera conservée). Continuer ?'
                        );
                        if (!ok) return;
                    }

                    const formData = new FormData(formUpload);
                    if (btnUpload) btnUpload.disabled = true;
                    if (btnUploadLabel) btnUploadLabel.textContent = 'Importation en cours…';
                    afficherFeedbackSauvegarde('wait', 'Vérification de l\'intégrité SQLite et importation des relevés en cours…');

                    try {
                        const res = await fetch('api/backup.php?action=upload', {
                            method: 'POST',
                            body: formData
                        });
                        const payload = await res.json();
                        if (!res.ok || !payload || payload.ok !== true) {
                            throw new Error(payload?.error || `Erreur HTTP ${res.status}`);
                        }

                        afficherFeedbackSauvegarde('ok', payload.message || 'Sauvegarde importée avec succès.');
                        fileInput.value = '';
                        await chargerInfosSauvegarde();
                        await chargerDonnees();
                    } catch (err) {
                        afficherFeedbackSauvegarde('err', err.message || 'Échec de l\'importation SQLite.');
                    } finally {
                        if (btnUpload) btnUpload.disabled = false;
                        if (btnUploadLabel) btnUploadLabel.textContent = 'Importer et restaurer la sauvegarde';
                    }
                });
            }

            if (btnRestoreSafety) {
                btnRestoreSafety.addEventListener('click', async () => {
                    const ok = window.confirm(
                        'Restaurer la copie de sécurité automatique (.bak) créée avant la dernière importation ?'
                    );
                    if (!ok) return;

                    const key = (ulKeyInput?.value || dlKeyInput?.value || '').trim();
                    const fd = new FormData();
                    fd.append('secret_key', key);

                    btnRestoreSafety.disabled = true;
                    afficherFeedbackSauvegarde('wait', 'Restauration de la copie de sécurité en cours…');

                    try {
                        const res = await fetch('api/backup.php?action=restore_safety', {
                            method: 'POST',
                            body: fd
                        });
                        const payload = await res.json();
                        if (!res.ok || !payload || payload.ok !== true) {
                            throw new Error(payload?.error || `Erreur HTTP ${res.status}`);
                        }

                        afficherFeedbackSauvegarde('ok', payload.message || 'Copie de sécurité restaurée.');
                        await chargerInfosSauvegarde();
                        await chargerDonnees();
                    } catch (err) {
                        afficherFeedbackSauvegarde('err', err.message || 'Impossible de restaurer la copie de sécurité.');
                    } finally {
                        btnRestoreSafety.disabled = false;
                    }
                });
            }
        }

        /* ==================================================================
           Chargement API & Événements
           ================================================================== */

        async function chargerDonnees() {
            if (state.isFetching) return;
            state.isFetching = true;
            el.btnRefresh.classList.add('is-loading');

            try {
                const url = `api/data.php?date=${encodeURIComponent(state.selectedDate)}&period=${encodeURIComponent(state.selectedPeriod)}&_=${Date.now()}`;
                const response = await fetch(url, { cache: 'no-store' });
                if (!response.ok) throw new Error(`HTTP ${response.status}`);

                const data = await response.json();
                if (!data || data.ok !== true) throw new Error(data?.error || 'Réponse JSON invalide');

                state.lastPayload = data;
                if (typeof data.server_time === 'number') {
                    state.serverClockOffsetMs = (data.server_time * 1000) - Date.now();
                }
                if (typeof data.stale_threshold_sec === 'number') {
                    state.staleThresholdSec = data.stale_threshold_sec;
                }

                const wasViewingToday = state.selectedDate === state.todayDate;
                const wasTabToday = state.tabDate === state.todayDate;
                if (data.today_date) {
                    state.todayDate = data.today_date;
                    el.datePicker.max = data.today_date;
                    if (wasViewingToday && state.selectedDate !== data.today_date) {
                        state.selectedDate = data.today_date;
                        el.datePicker.value = data.today_date;
                    }
                    if (wasTabToday && state.tabDate !== data.today_date) {
                        state.tabDate = data.today_date;
                        state.tabMonth = data.today_date.slice(0, 7);
                        const tdp = document.getElementById('tab-date-picker');
                        if (tdp) {
                            tdp.max = data.today_date;
                            tdp.value = data.today_date;
                        }
                    }
                }

                state.lastMeasurementTs = data.current && isNum(data.current.timestamp)
                    ? Number(data.current.timestamp)
                    : null;

                mettreAJourTousLesInstruments(data);
                mettreAJourEvolution(data.evolution_series || []);
                afficherDiagnostic(data.last_diagnostic || null);
                mettreAJourFraicheur();
                actualiserBoutonsDate();
                if (state.activeTab === 'tableaux') {
                    chargerTableaux();
                } else if (state.activeTab === 'previsions') {
                    chargerPrevisions14Jours(false);
                } else if (state.activeTab === 'sauvegarde') {
                    chargerInfosSauvegarde();
                }
                state.countdownSec = REFRESH_INTERVAL_SEC;
            } catch (err) {
                el.freshnessBadge.className = 'freshness-line is-stale';
                el.freshnessText.textContent = 'Erreur de connexion API';
                console.error('Erreur chargement données météo :', err);
            } finally {
                state.isFetching = false;
                el.btnRefresh.classList.remove('is-loading');
            }
        }

        function initialiserInfosUrlAide() {
            try {
                const host = window.location.hostname || 'localhost';
                const httpsTarget = `${host}:<?= (int) HTTPS_PORT_DEFAULT ?>`;
                const httpTarget = `${host}:<?= (int) HTTP_PORT_DEFAULT ?>`;
                const baseOrigin = window.location.origin || `http://${httpTarget}`;
                const liveApiBase = `${baseOrigin}/api/live.php`;
                const stationId = (document.getElementById('cfg-station-id')?.textContent || '').trim();
                const secretKey = (document.getElementById('cfg-secret-key')?.textContent || '').trim();

                const httpsEl = document.getElementById('cfg-wslink-https');
                const httpEl = document.getElementById('cfg-wslink-http');
                const curlEl = document.getElementById('cfg-curl');
                const apiLiveEl = document.getElementById('cfg-api-live');
                const apiFieldsEl = document.getElementById('cfg-api-fields');
                const apiFlatEl = document.getElementById('cfg-api-flat');

                if (httpsEl) httpsEl.textContent = httpsTarget;
                if (httpEl) httpEl.textContent = httpTarget;
                if (apiLiveEl) apiLiveEl.textContent = liveApiBase;
                if (apiFieldsEl) apiFieldsEl.textContent = `${liveApiBase}?fields=temperature,humidity,pressure`;
                if (apiFlatEl) apiFlatEl.textContent = `${liveApiBase}?flat=1`;
                if (curlEl) {
                    const sampleQuery = `?wsid=${encodeURIComponent(stationId)}&wspw=${encodeURIComponent(secretKey)}&t1cn=1&t1tem=10.5&t1hum=90&rbar=1012.9&t1dew=9.0&t1ws=2.5&t1wgust=4.2&t1wdir=150&t1rainra=0.0&t1raindy=0.0&intem=16.9&inhum=62&t1solrad=12.2&t1uvi=0.0`;
                    curlEl.textContent = `curl -ki "https://${httpsTarget}/data/upload.php${sampleQuery}"`;
                }

                const btnTestLive = document.getElementById('btn-test-live-api');
                const previewWrap = document.getElementById('live-api-preview-wrap');
                const previewPre = document.getElementById('live-api-preview');
                if (btnTestLive && previewWrap && previewPre) {
                    btnTestLive.addEventListener('click', async () => {
                        btnTestLive.disabled = true;
                        try {
                            const res = await fetch(`api/live.php?pretty=1&_=${Date.now()}`, { cache: 'no-store' });
                            const txt = await res.text();
                            previewPre.textContent = txt;
                            previewWrap.hidden = false;
                        } catch (err) {
                            previewPre.textContent = 'Erreur de requête : ' + (err.message || err);
                            previewWrap.hidden = false;
                        } finally {
                            btnTestLive.disabled = false;
                        }
                    });
                }
            } catch (_) {}
        }

        async function copierDansPressePapiers(texte) {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(texte);
                return;
            }
            const ta = document.createElement('textarea');
            ta.value = texte;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.left = '-9999px';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
        }

        // Écouteurs d'onglets
        document.querySelectorAll('.nav-tab').forEach(btn => {
            btn.addEventListener('click', () => activerOnglet(btn.dataset.tab));
        });

        // Bascule d'unité du vent (km/h <-> m/s)
        document.querySelectorAll('[data-wind-unit]').forEach(btn => {
            btn.addEventListener('click', () => {
                state.windUnit = btn.dataset.windUnit === 'ms' ? 'ms' : 'kmh';
                document.querySelectorAll('[data-wind-unit]').forEach(b => {
                    b.classList.toggle('is-active', b.dataset.windUnit === state.windUnit);
                });
                if (state.lastPayload) {
                    mettreAJourTousLesInstruments(state.lastPayload);
                }
            });
        });

        // Bascule de période Évolution (Jour / Semaine / Mois)
        document.querySelectorAll('[data-period]').forEach(btn => {
            btn.addEventListener('click', () => {
                const p = btn.dataset.period;
                if (!p || p === state.selectedPeriod) return;
                state.selectedPeriod = p;
                document.querySelectorAll('[data-period]').forEach(b => {
                    b.classList.toggle('is-active', b.dataset.period === state.selectedPeriod);
                });
                chargerDonnees();
            });
        });

        // Contrôles de date
        el.btnRefresh.addEventListener('click', () => chargerDonnees());

        el.datePicker.addEventListener('change', () => {
            if (!el.datePicker.value) return;
            state.selectedDate = el.datePicker.value > state.todayDate ? state.todayDate : el.datePicker.value;
            el.datePicker.value = state.selectedDate;
            actualiserBoutonsDate();
            chargerDonnees();
        });

        el.btnPrevDay.addEventListener('click', () => {
            state.selectedDate = decalerDate(state.selectedDate, -1);
            el.datePicker.value = state.selectedDate;
            actualiserBoutonsDate();
            chargerDonnees();
        });

        el.btnNextDay.addEventListener('click', () => {
            const next = decalerDate(state.selectedDate, 1);
            if (next <= state.todayDate) {
                state.selectedDate = next;
                el.datePicker.value = state.selectedDate;
                actualiserBoutonsDate();
                chargerDonnees();
            }
        });

        el.btnToday.addEventListener('click', () => {
            if (state.selectedDate !== state.todayDate) {
                state.selectedDate = state.todayDate;
                el.datePicker.value = state.selectedDate;
                actualiserBoutonsDate();
                chargerDonnees();
            }
        });

        // Boutons Copier (onglet Aide)
        document.querySelectorAll('.btn-copy').forEach(btn => {
            btn.addEventListener('click', async () => {
                const targetEl = document.getElementById(btn.getAttribute('data-copy-target') || '');
                if (!targetEl) return;
                try {
                    await copierDansPressePapiers(targetEl.textContent.trim());
                    const orig = btn.dataset.orig || btn.textContent;
                    btn.dataset.orig = orig;
                    btn.textContent = 'Copié !';
                    btn.classList.add('is-copied');
                    setTimeout(() => {
                        btn.textContent = orig;
                        btn.classList.remove('is-copied');
                    }, 1800);
                } catch (e) {
                    console.error('Erreur copie :', e);
                }
            });
        });

        // Boucle 1 seconde : fraîcheur + auto-refresh 60 s
        setInterval(() => {
            mettreAJourFraicheur();
            state.countdownSec -= 1;
            if (state.countdownSec <= 0) {
                state.countdownSec = REFRESH_INTERVAL_SEC;
                chargerDonnees();
            }
            el.countdownLabel.textContent = `Actualiser (${Math.max(0, state.countdownSec)} s)`;
        }, 1000);

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                chargerDonnees();
            }
        });

        window.addEventListener('DOMContentLoaded', () => {
            initialiserInfosUrlAide();
            initialiserTableaux();
            initialiserPrevisions();
            initialiserGestionSauvegarde();
            // Dessiner immédiatement les instruments à vide avant même la réponse réseau
            mettreAJourTousLesInstruments(null);

            const initialHash = window.location.hash.replace(/^#/, '').toLowerCase();
            if (['actuel', 'vent', 'interieur', 'evolution', 'tableaux', 'previsions', 'sauvegarde', 'aide'].includes(initialHash)) {
                activerOnglet(initialHash);
            } else {
                // Assurer l'archivage silencieux des prévisions du jour même depuis l'onglet Actuel
                fetch(`api/previsions.php?_=${Date.now()}`, { cache: 'no-store' }).catch(() => {});
            }

            actualiserBoutonsDate();
            chargerDonnees();
        });
    })();
    </script>
</body>
</html>

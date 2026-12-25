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
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $stationTitle ?> — Tableau de bord météo</title>
    <meta name="description" content="Tableau de bord météorologique en temps réel (Actuel, Vent, Intérieur, Évolution) de la station Bresser (WSLink).">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css">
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
                 ONGLET 5 : SAUVEGARDE & RESTAURATION SQLITE (DOWNLOAD / UPLOAD)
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
            charts: {}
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
            const validTabs = ['actuel', 'vent', 'interieur', 'evolution', 'sauvegarde', 'aide'];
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
                if (data.today_date) {
                    state.todayDate = data.today_date;
                    el.datePicker.max = data.today_date;
                    if (wasViewingToday && state.selectedDate !== data.today_date) {
                        state.selectedDate = data.today_date;
                        el.datePicker.value = data.today_date;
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
                if (state.activeTab === 'sauvegarde') {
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
            initialiserGestionSauvegarde();
            // Dessiner immédiatement les instruments à vide avant même la réponse réseau
            mettreAJourTousLesInstruments(null);

            const initialHash = window.location.hash.replace(/^#/, '').toLowerCase();
            if (['actuel', 'vent', 'interieur', 'evolution', 'sauvegarde', 'aide'].includes(initialHash)) {
                activerOnglet(initialHash);
            }

            actualiserBoutonsDate();
            chargerDonnees();
        });
    })();
    </script>
</body>
</html>

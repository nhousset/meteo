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

// Détermination automatique de l'adresse serveur pour l'onglet Aide
// Important : dans WSLink ("Autre serveur"), le champ URL attend uniquement "HÔTE:PORT" SANS http:// ni chemin !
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
    . '&t1cn=1&t1tem=10.5&t1hum=90&rbar=1012.9&t1dew=9.0&t1ws=2.5&t1wgust=4.2&t1wdir=220&t1rainra=0.0&t1raindy=0.0';
$curlCommandSafe = htmlspecialchars('curl -ki "' . $curlSampleUrl . '"', ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $stationTitle ?> — Tableau de bord météo en direct</title>
    <meta name="description" content="Tableau de bord météorologique en temps réel et historique journalier de la station Bresser (WSLink).">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js" defer></script>
</head>
<body>
    <div class="app-shell">
        <!-- En-tête principal -->
        <header class="top-bar">
            <div class="brand-group">
                <div class="brand-title-row">
                    <svg class="brand-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>
                    </svg>
                    <h1 id="station-heading"><?= $stationTitle ?></h1>
                </div>
                <p class="brand-subtitle" id="station-subtitle">Fuseau <?= htmlspecialchars(TIMEZONE, ENT_QUOTES, 'UTF-8') ?> · Réception locale WSLink</p>
            </div>

            <div class="status-controls">
                <div class="freshness-badge" id="freshness-badge" role="status" aria-live="polite">
                    <span class="status-dot" aria-hidden="true"></span>
                    <span id="freshness-text">Chargement des données…</span>
                </div>

                <div class="refresh-actions">
                    <span class="auto-refresh-hint" id="countdown-hint" title="Rafraîchissement automatique toutes les 60 secondes">Auto 60 s</span>
                    <button type="button" class="btn" id="btn-refresh" aria-label="Actualiser les données maintenant">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 12a9 9 0 1 1-2.64-6.36"/>
                            <polyline points="21 3 21 9 15 9"/>
                        </svg>
                        <span>Actualiser</span>
                    </button>
                </div>
            </div>
        </header>

        <!-- Barre d'onglets : Tableau de bord / Aide -->
        <nav class="tabs-nav" role="tablist" aria-label="Navigation principale">
            <button
                type="button"
                class="tab-btn is-active"
                id="tab-dashboard"
                role="tab"
                aria-selected="true"
                aria-controls="panel-dashboard"
            >
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="3" y="3" width="7" height="9" rx="1"/>
                    <rect x="14" y="3" width="7" height="5" rx="1"/>
                    <rect x="14" y="12" width="7" height="9" rx="1"/>
                    <rect x="3" y="16" width="7" height="5" rx="1"/>
                </svg>
                <span>Tableau de bord</span>
            </button>
            <button
                type="button"
                class="tab-btn"
                id="tab-aide"
                role="tab"
                aria-selected="false"
                aria-controls="panel-aide"
            >
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/>
                    <line x1="12" y1="17" x2="12.01" y2="17"/>
                </svg>
                <span>Aide</span>
            </button>
        </nav>

        <main>
            <!-- ONGLET 1 : TABLEAU DE BORD -->
            <div class="tab-panel" id="panel-dashboard" role="tabpanel" aria-labelledby="tab-dashboard">
                <!-- Bannière d'alerte de fraîcheur (> 10 min) ou d'attente initiale -->
                <div class="alert-banner" id="stale-alert" role="alert" hidden>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/>
                        <line x1="12" y1="9" x2="12" y2="13"/>
                        <line x1="12" y1="17" x2="12.01" y2="17"/>
                    </svg>
                    <div id="stale-alert-message">Aucune donnée récente reçue depuis plus de 10 minutes.</div>
                </div>

                <!-- Relevés actuels -->
                <div class="section-header">
                    <h2 class="section-title">Conditions actuelles</h2>
                    <span class="section-meta" id="last-measure-clock">—</span>
                </div>

            <section class="metrics-grid" aria-label="Mesures météorologiques en direct">
                <!-- 1. Température -->
                <article class="metric-card" id="card-temp">
                    <div class="metric-head">
                        <span class="metric-label">Température</span>
                        <svg class="metric-icon icon-temp" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M14 14.76V3.5a2.5 2.5 0 0 0-5 0v11.26a4.5 4.5 0 1 0 5 0z"/>
                        </svg>
                    </div>
                    <div class="metric-main">
                        <span class="metric-value" id="val-temp">--,-</span>
                        <span class="metric-unit">°C</span>
                    </div>
                    <div class="metric-foot">
                        <span id="sub-temp-min">Min : —</span>
                        <span id="sub-temp-max">Max : —</span>
                    </div>
                </article>

                <!-- 2. Humidité -->
                <article class="metric-card" id="card-hum">
                    <div class="metric-head">
                        <span class="metric-label">Humidité relative</span>
                        <svg class="metric-icon icon-hum" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/>
                        </svg>
                    </div>
                    <div class="metric-main">
                        <span class="metric-value" id="val-hum">--</span>
                        <span class="metric-unit">%</span>
                    </div>
                    <div class="meter-track" aria-hidden="true">
                        <div class="meter-fill" id="hum-bar"></div>
                    </div>
                    <div class="metric-foot">
                        <span id="sub-hum-range">Jour : —</span>
                    </div>
                </article>

                <!-- 3. Pression atmosphérique -->
                <article class="metric-card" id="card-pres">
                    <div class="metric-head">
                        <span class="metric-label">Pression atmosphérique</span>
                        <svg class="metric-icon icon-pres" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="12" cy="12" r="9"/>
                            <path d="M12 7v5l3 3"/>
                        </svg>
                    </div>
                    <div class="metric-main">
                        <span class="metric-value" id="val-pres">----,-</span>
                        <span class="metric-unit">hPa</span>
                    </div>
                    <div class="metric-foot">
                        <span id="sub-pres-trend">Tendance : —</span>
                        <span id="sub-pres-range">—</span>
                    </div>
                </article>

                <!-- 4. Vent & Rafales + Direction cardinale -->
                <article class="metric-card" id="card-wind">
                    <div class="metric-head">
                        <span class="metric-label">Vent &amp; Rafales</span>
                        <svg class="metric-icon icon-wind" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M17.7 7.7a2.5 2.5 0 1 1 1.8 4.3H2"/>
                            <path d="M9.6 4.6A2 2 0 1 1 11 8H2"/>
                            <path d="M12.6 19.4A2 2 0 1 0 14 16H2"/>
                        </svg>
                    </div>
                    <div class="wind-layout">
                        <div class="metric-main">
                            <span class="metric-value" id="val-wind">--,-</span>
                            <span class="metric-unit">km/h</span>
                        </div>
                        <div class="compass-dial" title="Provenance du vent">
                            <span class="compass-n">N</span>
                            <svg class="compass-arrow" id="wind-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <line x1="12" y1="19" x2="12" y2="5"/>
                                <polyline points="6 11 12 5 18 11"/>
                            </svg>
                        </div>
                    </div>
                    <div class="metric-foot">
                        <span id="sub-wind-gust">Rafales : —</span>
                        <span id="sub-wind-dir">Dir. : —</span>
                    </div>
                </article>

                <!-- 5. Pluie du jour -->
                <article class="metric-card" id="card-rain">
                    <div class="metric-head">
                        <span class="metric-label">Pluie du jour</span>
                        <svg class="metric-icon icon-rain" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M4 14.899A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 2.5 8.242"/>
                            <path d="M16 14v6"/>
                            <path d="M8 14v6"/>
                            <path d="M12 16v6"/>
                        </svg>
                    </div>
                    <div class="metric-main">
                        <span class="metric-value" id="val-rain">--,--</span>
                        <span class="metric-unit">mm</span>
                    </div>
                    <div class="metric-foot">
                        <span id="sub-rain-rate">Intensité : — mm/h</span>
                    </div>
                </article>

                <!-- 6. Point de rosée -->
                <article class="metric-card" id="card-dew">
                    <div class="metric-head">
                        <span class="metric-label">Point de rosée</span>
                        <svg class="metric-icon icon-dew" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M7 16.3c2.2 0 4-1.83 4-4.05 0-1.16-.57-2.26-1.71-3.19S7.29 6.75 7 5.3c-.29 1.45-1.14 2.84-2.29 3.76S3 11.1 3 12.25c0 2.22 1.8 4.05 4 4.05z"/>
                            <path d="M12.56 6.6A10.97 10.97 0 0 0 14 3.02c.5 2.5 2 4.9 4 6.5s3 3.5 3 5.5a6.98 6.98 0 0 1-11.91 4.97"/>
                        </svg>
                    </div>
                    <div class="metric-main">
                        <span class="metric-value" id="val-dew">--,-</span>
                        <span class="metric-unit">°C</span>
                    </div>
                    <div class="metric-foot">
                        <span id="sub-dew-comfort">Confort : —</span>
                    </div>
                </article>

                <!-- 7. Synthèse Min / Max du jour -->
                <article class="metric-card extremes-card" id="card-extremes">
                    <div class="metric-head">
                        <span class="metric-label">Extrêmes enregistrés aujourd'hui</span>
                        <span class="section-meta" id="today-samples-count">0 relevé</span>
                    </div>
                    <div class="extremes-grid">
                        <div class="extreme-item">
                            <span class="extreme-title">Température min.</span>
                            <span class="extreme-val" id="ext-temp-min">—</span>
                            <span class="extreme-sub" id="ext-temp-min-time">—</span>
                        </div>
                        <div class="extreme-item">
                            <span class="extreme-title">Température max.</span>
                            <span class="extreme-val" id="ext-temp-max">—</span>
                            <span class="extreme-sub" id="ext-temp-max-time">—</span>
                        </div>
                        <div class="extreme-item">
                            <span class="extreme-title">Rafale maximale</span>
                            <span class="extreme-val" id="ext-gust-max">—</span>
                            <span class="extreme-sub" id="ext-gust-max-time">—</span>
                        </div>
                        <div class="extreme-item">
                            <span class="extreme-title">Cumul pluie du jour</span>
                            <span class="extreme-val" id="ext-rain-total">—</span>
                            <span class="extreme-sub">Depuis minuit</span>
                        </div>
                    </div>
                </article>
            </section>

            <!-- Capteurs additionnels affichés automatiquement s'ils sont transmis (Intérieur, UV, Solaire) -->
            <div class="extra-sensors" id="extra-sensors" hidden></div>

            <!-- Section Historique journalier & Graphiques Chart.js -->
            <section class="history-panel" aria-labelledby="history-title">
                <div class="history-toolbar">
                    <div class="history-heading">
                        <h2 id="history-title">Historique journalier</h2>
                        <p>Évolution de la température, de l'humidité et de la pression sur la journée sélectionnée</p>
                    </div>

                    <div class="date-controls">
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
                            aria-label="Sélectionner une date d'historique"
                        >
                        <button type="button" class="btn" id="btn-next-day" aria-label="Jour suivant" title="Jour suivant">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="9 18 15 12 9 6"/>
                            </svg>
                        </button>
                        <button type="button" class="btn" id="btn-today">Aujourd'hui</button>
                    </div>
                </div>

                <div class="day-digest" id="selected-day-digest">
                    <span>Date : <strong id="digest-date"><?= htmlspecialchars($todayDate, ENT_QUOTES, 'UTF-8') ?></strong></span>
                    <span>Min / Max : <strong id="digest-temp">—</strong></span>
                    <span>Rafale max : <strong id="digest-gust">—</strong></span>
                    <span>Pluie : <strong id="digest-rain">—</strong></span>
                    <span>Relevés : <strong id="digest-count">0</strong></span>
                </div>

                <div class="empty-history" id="empty-history" hidden>
                    Aucun relevé enregistré pour cette date.
                </div>

                <div class="charts-stack" id="charts-container">
                    <div class="chart-box chart-box-wide">
                        <div class="chart-box-header">
                            <h3 class="chart-box-title">Température &amp; Point de rosée</h3>
                            <span class="chart-box-unit">°C</span>
                        </div>
                        <div class="chart-canvas-wrap">
                            <canvas id="chart-temp"></canvas>
                        </div>
                    </div>

                    <div class="chart-box">
                        <div class="chart-box-header">
                            <h3 class="chart-box-title">Humidité relative</h3>
                            <span class="chart-box-unit">%</span>
                        </div>
                        <div class="chart-canvas-wrap">
                            <canvas id="chart-hum"></canvas>
                        </div>
                    </div>

                    <div class="chart-box">
                        <div class="chart-box-header">
                            <h3 class="chart-box-title">Pression atmosphérique</h3>
                            <span class="chart-box-unit">hPa</span>
                        </div>
                        <div class="chart-canvas-wrap">
                            <canvas id="chart-pres"></canvas>
                        </div>
                    </div>
                </div>
            </section>
            </div>

            <!-- ONGLET 2 : AIDE & CONFIGURATION WSLINK -->
            <div class="tab-panel" id="panel-aide" role="tabpanel" aria-labelledby="tab-aide" hidden>
                <!-- Diagnostic de réception en direct -->
                <div class="diag-banner" id="diag-banner" role="status" aria-live="polite">
                    <strong>Diagnostic de réception :</strong>
                    <span id="diag-text">Aucune requête de la station n'a encore atteint ce serveur.</span>
                </div>

                <div class="help-layout">
                    <section class="help-card" aria-labelledby="help-params-title">
                        <h2 id="help-params-title">Serveur météo → Autre serveur (WSLink)</h2>
                        <p class="help-lead">
                            <strong>Attention :</strong> dans le champ <strong>URL</strong> de WSLink, ne saisissez <strong>ni <code>http://</code>, ni <code>https://</code>, ni <code>/api/meteo.php</code></strong> — uniquement <strong><code>IP_LOCALE:6585</code></strong> ! La station Bresser envoie en HTTPS (SSL) et ajoute elle-même le chemin automatiquement.
                        </p>

                        <div class="config-list">
                            <!-- Champ 1 : URL (HTTPS port 6585 recommandé pour Bresser WSLink) -->
                            <div class="config-row config-row-full config-row-highlight">
                                <div class="config-meta">
                                    <span class="config-label">URL (Port HTTPS Bresser 6585 — Recommandé)</span>
                                    <span class="config-hint">Sans http://, sans https:// et sans /api/meteo.php (utilisez l'IP locale du serveur)</span>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code" id="cfg-wslink-https"><?= $wslinkHttpsTargetSafe ?></code>
                                    <button type="button" class="btn btn-copy" data-copy-target="cfg-wslink-https">Copier</button>
                                </div>
                            </div>

                            <!-- Champ 2 : ID de la station -->
                            <div class="config-row config-row-highlight">
                                <div class="config-meta">
                                    <span class="config-label">ID de la station</span>
                                    <span class="config-hint">Identifiant configuré dans src/config.php</span>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code" id="cfg-station-id"><?= $stationIdVal ?></code>
                                    <button type="button" class="btn btn-copy" data-copy-target="cfg-station-id">Copier</button>
                                </div>
                            </div>

                            <!-- Champ 3 : Touche de station -->
                            <div class="config-row config-row-highlight">
                                <div class="config-meta">
                                    <span class="config-label">Touche de station</span>
                                    <span class="config-hint">Clé secrète configurée dans src/config.php</span>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code" id="cfg-secret-key"><?= $secretKeyVal ?></code>
                                    <button type="button" class="btn btn-copy" data-copy-target="cfg-secret-key">Copier</button>
                                </div>
                            </div>

                            <!-- Champ 4 : Intervalle de téléchargement -->
                            <div class="config-row">
                                <div class="config-meta">
                                    <span class="config-label">Intervalle de téléchargement</span>
                                    <span class="config-hint">Fréquence d'envoi recommandée</span>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code" id="cfg-interval">1 minute</code>
                                </div>
                            </div>

                            <!-- Champ 5 : Télécharger -->
                            <div class="config-row">
                                <div class="config-meta">
                                    <span class="config-label">Télécharger</span>
                                    <span class="config-hint">Interrupteur en bas du formulaire</span>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code">Activé (ON)</code>
                                </div>
                            </div>

                            <!-- Alternative URL HTTP port 6584 (anciens firmwares non-SSL) -->
                            <div class="config-row config-row-full">
                                <div class="config-meta">
                                    <span class="config-label">URL alternative en HTTP non chiffré (uniquement si ancien firmware sans SSL)</span>
                                    <span class="config-hint">Toujours sans http:// ni chemin</span>
                                </div>
                                <div class="config-value-group">
                                    <code class="config-code" id="cfg-wslink-http"><?= $wslinkHttpTargetSafe ?></code>
                                    <button type="button" class="btn btn-copy" data-copy-target="cfg-wslink-http">Copier</button>
                                </div>
                            </div>
                        </div>
                    </section>

                    <aside class="help-card" aria-labelledby="help-guide-title">
                        <h2 id="help-guide-title">Pourquoi le port 6585 sans <code>http://</code> ?</h2>
                        <p class="help-lead">Deux particularités des stations Bresser sous WSLink :</p>

                        <ol class="help-steps">
                            <li><strong>Format strict <code>IP:PORT</code> :</strong> dans le champ <strong>URL</strong> de l'écran <em>Autre serveur</em>, la station attend uniquement l'adresse IP locale de votre serveur Docker suivie de <code>:6585</code> (ex. <code>192.168.1.50:6585</code>). Si vous mettez <code>http://</code> ou <code>/api/meteo.php</code>, la station n'arrive pas à résoudre l'adresse.</li>
                            <li><strong>SSL / HTTPS obligatoire :</strong> la puce Wi-Fi Bresser envoie ses relevés en <strong>HTTPS</strong> avec d'anciens chiffrements RSA (souvent rejetés par Traefik, Cloudflare ou un port HTTP simple). Le port <strong>6585</strong> du conteneur embarque un certificat auto-signé compatible avec la puce Bresser.</li>
                            <li>Saisissez <strong>ID de la station</strong> = <code><?= $stationIdVal ?></code> et <strong>Touche de station</strong> = <code><?= $secretKeyVal ?></code>, activez <strong>Télécharger</strong> puis appuyez sur <strong>Économiser</strong>.</li>
                            <li>Patientez 1 minute : l'encadré <strong>Diagnostic de réception</strong> en haut de cet onglet s'allumera en vert dès le premier paquet reçu.</li>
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
            </div>
        </main>

        <footer class="app-footer">
            Serveur météo autonome PHP 8.3 · Stockage JSONL sans base de données · Rafraîchissement toutes les 60 s
        </footer>
    </div>

    <script>
    (() => {
        'use strict';

        const REFRESH_INTERVAL_SEC = 60;
        const CARDINAUX_FR = [
            'N', 'NNE', 'NE', 'ENE', 'E', 'ESE', 'SE', 'SSE',
            'S', 'SSO', 'SO', 'OSO', 'O', 'ONO', 'NO', 'NNO'
        ];

        const state = {
            selectedDate: document.getElementById('history-date-picker').value,
            todayDate: document.getElementById('history-date-picker').value,
            lastMeasurementTs: null,
            serverClockOffsetMs: 0,
            staleThresholdSec: <?= (int) STALE_THRESHOLD_SECONDS ?>,
            countdownSec: REFRESH_INTERVAL_SEC,
            isFetching: false,
            charts: {
                temp: null,
                hum: null,
                pres: null
            }
        };

        const el = {
            freshnessBadge: document.getElementById('freshness-badge'),
            freshnessText: document.getElementById('freshness-text'),
            countdownHint: document.getElementById('countdown-hint'),
            btnRefresh: document.getElementById('btn-refresh'),
            staleAlert: document.getElementById('stale-alert'),
            staleAlertMessage: document.getElementById('stale-alert-message'),
            lastMeasureClock: document.getElementById('last-measure-clock'),

            valTemp: document.getElementById('val-temp'),
            subTempMin: document.getElementById('sub-temp-min'),
            subTempMax: document.getElementById('sub-temp-max'),

            valHum: document.getElementById('val-hum'),
            humBar: document.getElementById('hum-bar'),
            subHumRange: document.getElementById('sub-hum-range'),

            valPres: document.getElementById('val-pres'),
            subPresTrend: document.getElementById('sub-pres-trend'),
            subPresRange: document.getElementById('sub-pres-range'),

            valWind: document.getElementById('val-wind'),
            windArrow: document.getElementById('wind-arrow'),
            subWindGust: document.getElementById('sub-wind-gust'),
            subWindDir: document.getElementById('sub-wind-dir'),

            valRain: document.getElementById('val-rain'),
            subRainRate: document.getElementById('sub-rain-rate'),

            valDew: document.getElementById('val-dew'),
            subDewComfort: document.getElementById('sub-dew-comfort'),

            todaySamplesCount: document.getElementById('today-samples-count'),
            extTempMin: document.getElementById('ext-temp-min'),
            extTempMinTime: document.getElementById('ext-temp-min-time'),
            extTempMax: document.getElementById('ext-temp-max'),
            extTempMaxTime: document.getElementById('ext-temp-max-time'),
            extGustMax: document.getElementById('ext-gust-max'),
            extGustMaxTime: document.getElementById('ext-gust-max-time'),
            extRainTotal: document.getElementById('ext-rain-total'),

            extraSensors: document.getElementById('extra-sensors'),

            datePicker: document.getElementById('history-date-picker'),
            btnPrevDay: document.getElementById('btn-prev-day'),
            btnNextDay: document.getElementById('btn-next-day'),
            btnToday: document.getElementById('btn-today'),

            digestDate: document.getElementById('digest-date'),
            digestTemp: document.getElementById('digest-temp'),
            digestGust: document.getElementById('digest-gust'),
            digestRain: document.getElementById('digest-rain'),
            digestCount: document.getElementById('digest-count'),

            emptyHistory: document.getElementById('empty-history'),
            chartsContainer: document.getElementById('charts-container')
        };

        /**
         * Formate un nombre avec virgule française.
         */
        function fmt(value, decimals = 1, fallback = '—') {
            if (value === null || value === undefined || Number.isNaN(Number(value))) {
                return fallback;
            }
            return Number(value).toLocaleString('fr-FR', {
                minimumFractionDigits: decimals,
                maximumFractionDigits: decimals
            });
        }

        /**
         * Convertit un angle en degrés (0-359) en point cardinal français.
         */
        function degresVersCardinal(deg) {
            if (deg === null || deg === undefined || Number.isNaN(Number(deg))) {
                return null;
            }
            const normalized = ((Number(deg) % 360) + 360) % 360;
            const idx = Math.round(normalized / 22.5) % 16;
            return `${CARDINAUX_FR[idx]} (${Math.round(normalized)}°)`;
        }

        /**
         * Qualifie la sensation d'humidité à partir du point de rosée (°C).
         */
        function qualifierPointDeRosee(dew) {
            if (dew === null || dew === undefined || Number.isNaN(Number(dew))) {
                return 'Confort : —';
            }
            const d = Number(dew);
            if (d < 5) return 'Air très sec';
            if (d < 10) return 'Air sec et frais';
            if (d < 16) return 'Confortable';
            if (d < 19) return 'Assez humide';
            if (d < 22) return 'Temps lourd';
            return 'Très lourd';
        }

        /**
         * Formate une durée écoulée en français lisible ("il y a 42 s", "il y a 6 min", etc.).
         */
        function formaterAgeSecondes(sec) {
            const s = Math.max(0, Math.floor(sec));
            if (s < 5) return "à l'instant";
            if (s < 60) return `il y a ${s} s`;
            const min = Math.floor(s / 60);
            if (min < 60) {
                const remSec = s % 60;
                return min < 5 && remSec > 0 ? `il y a ${min} min ${remSec} s` : `il y a ${min} min`;
            }
            const h = Math.floor(min / 60);
            const remMin = min % 60;
            if (h < 24) {
                return remMin > 0 ? `il y a ${h} h ${remMin} min` : `il y a ${h} h`;
            }
            const j = Math.floor(h / 24);
            return `il y a ${j} j`;
        }

        /**
         * Met à jour en direct l'indicateur de fraîcheur et l'alerte > 10 minutes.
         */
        function mettreAJourFraicheur() {
            if (state.lastMeasurementTs === null) {
                el.freshnessBadge.className = 'freshness-badge';
                el.freshnessText.textContent = 'En attente du premier relevé';
                el.staleAlert.className = 'alert-banner alert-banner-info';
                if (el.staleAlert.dataset.mode !== 'waiting') {
                    el.staleAlert.dataset.mode = 'waiting';
                    el.staleAlertMessage.innerHTML =
                        'Aucun relevé n\'a encore été reçu. Consultez l\'onglet <button type="button" class="inline-tab-link" id="link-open-aide">Aide</button> pour obtenir l\'URL, l\'ID de la station et la clé à saisir dans WSLink.';
                    const linkBtn = document.getElementById('link-open-aide');
                    if (linkBtn) {
                        linkBtn.addEventListener('click', () => activerOnglet('aide'));
                    }
                }
                el.staleAlert.hidden = false;
                return;
            }
            el.staleAlert.dataset.mode = 'live';

            const estimatedServerNowSec = (Date.now() + state.serverClockOffsetMs) / 1000;
            const ageSec = Math.max(0, Math.round(estimatedServerNowSec - state.lastMeasurementTs));
            const ageLabel = formaterAgeSecondes(ageSec);

            if (ageSec > state.staleThresholdSec) {
                el.freshnessBadge.className = 'freshness-badge is-stale';
                el.freshnessText.textContent = `Hors délai · ${ageLabel}`;
                el.staleAlert.className = 'alert-banner';
                el.staleAlertMessage.textContent =
                    `Alerte réception : aucun relevé reçu depuis plus de ${Math.floor(state.staleThresholdSec / 60)} minutes (dernier contact ${ageLabel}). Vérifiez la passerelle Wi-Fi Bresser / WSLink.`;
                el.staleAlert.hidden = false;
            } else {
                el.freshnessBadge.className = 'freshness-badge is-fresh';
                el.freshnessText.textContent = `En direct · ${ageLabel}`;
                el.staleAlert.hidden = true;
            }
        }

        /**
         * Calcule la tendance barométrique sur les 3 dernières heures de l'historique.
         */
        function calculerTendancePression(historyRows) {
            if (!Array.isArray(historyRows) || historyRows.length < 2) {
                return 'Tendance : —';
            }
            const valid = historyRows.filter(r => r.pres !== null && r.pres !== undefined && !Number.isNaN(Number(r.pres)));
            if (valid.length < 2) {
                return 'Tendance : —';
            }
            const latest = valid[valid.length - 1];
            const targetTs = Number(latest.t) - (3 * 3600);

            let ref = valid[0];
            for (let i = valid.length - 2; i >= 0; i--) {
                ref = valid[i];
                if (Number(valid[i].t) <= targetTs) {
                    break;
                }
            }

            const diff = Number(latest.pres) - Number(ref.pres);
            const sign = diff > 0 ? '+' : '';
            if (diff >= 1.0) return `En hausse (${sign}${fmt(diff, 1)} hPa)`;
            if (diff <= -1.0) return `En baisse (${fmt(diff, 1)} hPa)`;
            return `Stable (${sign}${fmt(diff, 1)} hPa)`;
        }

        /**
         * Met à jour les cartes des valeurs actuelles et les extrêmes du jour.
         */
        function afficherReleveActuel(current, todaySummary, historyForTrend) {
            if (!current) {
                state.lastMeasurementTs = null;
                el.lastMeasureClock.textContent = 'Aucun relevé';
                return;
            }

            state.lastMeasurementTs = Number(current.timestamp) || null;
            el.lastMeasureClock.textContent = current.time
                ? `Dernière mesure à ${current.time}`
                : '—';

            // Température
            el.valTemp.textContent = fmt(current.temp, 1, '--,-');
            el.subTempMin.textContent = todaySummary && todaySummary.temp_min !== null
                ? `Min : ${fmt(todaySummary.temp_min, 1)} °C`
                : 'Min : —';
            el.subTempMax.textContent = todaySummary && todaySummary.temp_max !== null
                ? `Max : ${fmt(todaySummary.temp_max, 1)} °C`
                : 'Max : —';

            // Humidité
            const humDecimals = current.hum !== null && Number(current.hum) % 1 !== 0 ? 1 : 0;
            el.valHum.textContent = fmt(current.hum, humDecimals, '--');
            const humPct = current.hum !== null ? Math.min(100, Math.max(0, Number(current.hum))) : 0;
            el.humBar.style.width = `${humPct}%`;
            el.subHumRange.textContent = (todaySummary && todaySummary.hum_min !== null && todaySummary.hum_max !== null)
                ? `Min ${fmt(todaySummary.hum_min, 0)} % · Max ${fmt(todaySummary.hum_max, 0)} %`
                : 'Jour : —';

            // Pression
            el.valPres.textContent = fmt(current.pres, 1, '----,-');
            el.subPresTrend.textContent = calculerTendancePression(historyForTrend);
            el.subPresRange.textContent = (todaySummary && todaySummary.pres_min !== null && todaySummary.pres_max !== null)
                ? `${fmt(todaySummary.pres_min, 0)}–${fmt(todaySummary.pres_max, 0)} hPa`
                : '';

            // Vent & Rafales
            el.valWind.textContent = fmt(current.wind, 1, '--,-');
            el.subWindGust.textContent = current.gust !== null && current.gust !== undefined
                ? `Rafales : ${fmt(current.gust, 1)} km/h`
                : 'Rafales : —';

            const cardinal = degresVersCardinal(current.dir);
            el.subWindDir.textContent = cardinal ? `Dir. : ${cardinal}` : 'Dir. : —';
            if (current.dir !== null && current.dir !== undefined && !Number.isNaN(Number(current.dir))) {
                // La flèche indique la direction vers laquelle souffle le vent (provenance + 180°)
                const flowAngle = (Number(current.dir) + 180) % 360;
                el.windArrow.style.transform = `rotate(${flowAngle}deg)`;
                el.windArrow.style.opacity = '1';
            } else {
                el.windArrow.style.opacity = '0.3';
            }

            // Pluie
            const dailyRain = current.rain_daily !== null && current.rain_daily !== undefined
                ? current.rain_daily
                : (todaySummary ? todaySummary.rain_total : null);
            el.valRain.textContent = fmt(dailyRain, 2, '--,--');
            el.subRainRate.textContent = current.rain_rate !== null && current.rain_rate !== undefined
                ? `Intensité : ${fmt(current.rain_rate, 2)} mm/h`
                : 'Intensité : 0,00 mm/h';

            // Point de rosée
            el.valDew.textContent = fmt(current.dew, 1, '--,-');
            el.subDewComfort.textContent = qualifierPointDeRosee(current.dew);

            // Carte Extrêmes du jour
            if (todaySummary) {
                const count = Number(todaySummary.samples_count) || 0;
                el.todaySamplesCount.textContent = `${count} relevé${count > 1 ? 's' : ''}`;
                el.extTempMin.textContent = todaySummary.temp_min !== null ? `${fmt(todaySummary.temp_min, 1)} °C` : '—';
                el.extTempMinTime.textContent = todaySummary.temp_min_time ? `à ${todaySummary.temp_min_time}` : '—';
                el.extTempMax.textContent = todaySummary.temp_max !== null ? `${fmt(todaySummary.temp_max, 1)} °C` : '—';
                el.extTempMaxTime.textContent = todaySummary.temp_max_time ? `à ${todaySummary.temp_max_time}` : '—';
                el.extGustMax.textContent = todaySummary.gust_max !== null ? `${fmt(todaySummary.gust_max, 1)} km/h` : '—';
                el.extGustMaxTime.textContent = todaySummary.gust_max_time ? `à ${todaySummary.gust_max_time}` : '—';
                el.extRainTotal.textContent = todaySummary.rain_total !== null ? `${fmt(todaySummary.rain_total, 2)} mm` : '0,00 mm';
            }

            // Capteurs complémentaires optionnels (intérieur, UV, solaire)
            const chips = [];
            if (current.indoor_temp !== null && current.indoor_temp !== undefined) {
                chips.push(`<span class="extra-chip">Temp. intérieure : <strong>${fmt(current.indoor_temp, 1)} °C</strong></span>`);
            }
            if (current.indoor_hum !== null && current.indoor_hum !== undefined) {
                chips.push(`<span class="extra-chip">Hum. intérieure : <strong>${fmt(current.indoor_hum, 0)} %</strong></span>`);
            }
            if (current.uv !== null && current.uv !== undefined) {
                chips.push(`<span class="extra-chip">Indice UV : <strong>${fmt(current.uv, 1)}</strong></span>`);
            }
            if (current.solar !== null && current.solar !== undefined) {
                chips.push(`<span class="extra-chip">Rayonnement solaire : <strong>${fmt(current.solar, 1)} W/m²</strong></span>`);
            }

            if (chips.length > 0) {
                el.extraSensors.innerHTML = chips.join('');
                el.extraSensors.hidden = false;
            } else {
                el.extraSensors.hidden = true;
            }
        }

        /**
         * Met à jour le bandeau récapitulatif de la date sélectionnée.
         */
        function afficherResumeJourSelectionne(dateStr, summary, historyLen) {
            el.digestDate.textContent = dateStr.split('-').reverse().join('/');
            el.digestCount.textContent = String(historyLen);

            if (!summary) {
                el.digestTemp.textContent = '—';
                el.digestGust.textContent = '—';
                el.digestRain.textContent = '—';
                return;
            }

            const tMin = summary.temp_min !== null ? `${fmt(summary.temp_min, 1)} °C` : '—';
            const tMax = summary.temp_max !== null ? `${fmt(summary.temp_max, 1)} °C` : '—';
            el.digestTemp.textContent = `${tMin} / ${tMax}`;
            el.digestGust.textContent = summary.gust_max !== null ? `${fmt(summary.gust_max, 1)} km/h` : '—';
            el.digestRain.textContent = summary.rain_total !== null ? `${fmt(summary.rain_total, 2)} mm` : '0,00 mm';
        }

        /**
         * Sous-échantillonne légèrement l'historique si > 720 points pour garder des courbes ultra-fluides sur mobile.
         */
        function preparerPointsGraphique(rows, maxPoints = 720) {
            if (!Array.isArray(rows) || rows.length <= maxPoints) {
                return rows || [];
            }
            const step = Math.ceil(rows.length / maxPoints);
            return rows.filter((_, index) => index % step === 0 || index === rows.length - 1);
        }

        /**
         * Options communes Chart.js en mode sombre.
         */
        function creerOptionsChart(unitSuffix, yBounds = {}) {
            return {
                responsive: true,
                maintainAspectRatio: false,
                animation: { duration: 250 },
                interaction: {
                    mode: 'index',
                    intersect: false
                },
                plugins: {
                    legend: {
                        display: unitSuffix === '°C',
                        labels: {
                            color: 'hsl(214, 15%, 72%)',
                            boxWidth: 12,
                            usePointStyle: true,
                            font: { family: "'Plus Jakarta Sans', sans-serif", size: 12 }
                        }
                    },
                    tooltip: {
                        backgroundColor: 'hsl(215, 24%, 10%)',
                        borderColor: 'hsl(215, 16%, 24%)',
                        borderWidth: 1,
                        titleColor: 'hsl(210, 25%, 96%)',
                        bodyColor: 'hsl(214, 15%, 80%)',
                        padding: 10,
                        callbacks: {
                            label(ctx) {
                                const val = ctx.parsed.y;
                                if (val === null || val === undefined) return '';
                                return ` ${ctx.dataset.label} : ${fmt(val, 1)} ${unitSuffix}`;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { color: 'hsla(215, 16%, 25%, 0.25)' },
                        ticks: {
                            color: 'hsl(215, 12%, 55%)',
                            maxTicksLimit: 8,
                            font: { family: "'JetBrains Mono', monospace", size: 11 }
                        }
                    },
                    y: {
                        ...yBounds,
                        grid: { color: 'hsla(215, 16%, 25%, 0.25)' },
                        ticks: {
                            color: 'hsl(215, 12%, 55%)',
                            font: { family: "'JetBrains Mono', monospace", size: 11 }
                        }
                    }
                }
            };
        }

        /**
         * Crée ou met à jour les 3 graphiques Chart.js (Température/Rosée, Humidité, Pression).
         */
        function mettreAJourGraphiques(historyRows) {
            if (!Array.isArray(historyRows) || historyRows.length === 0) {
                el.emptyHistory.hidden = false;
                el.chartsContainer.style.display = 'none';
                return;
            }

            el.emptyHistory.hidden = true;
            el.chartsContainer.style.display = 'grid';

            if (typeof window.Chart === 'undefined') {
                return;
            }

            const sampled = preparerPointsGraphique(historyRows);
            const labels = sampled.map(row => {
                const d = new Date(Number(row.t) * 1000);
                return d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
            });

            const temps = sampled.map(r => (r.temp !== null && r.temp !== undefined ? Number(r.temp) : null));
            const dews = sampled.map(r => (r.dew !== null && r.dew !== undefined ? Number(r.dew) : null));
            const hums = sampled.map(r => (r.hum !== null && r.hum !== undefined ? Number(r.hum) : null));
            const press = sampled.map(r => (r.pres !== null && r.pres !== undefined ? Number(r.pres) : null));

            // 1. Graphique Température + Point de rosée
            if (!state.charts.temp) {
                state.charts.temp = new window.Chart(document.getElementById('chart-temp'), {
                    type: 'line',
                    data: {
                        labels,
                        datasets: [
                            {
                                label: 'Température',
                                data: temps,
                                borderColor: 'hsl(32, 92%, 60%)',
                                backgroundColor: 'hsla(32, 92%, 60%, 0.12)',
                                fill: true,
                                borderWidth: 2,
                                pointRadius: 0,
                                pointHoverRadius: 4,
                                tension: 0.25,
                                spanGaps: true
                            },
                            {
                                label: 'Point de rosée',
                                data: dews,
                                borderColor: 'hsl(176, 62%, 52%)',
                                backgroundColor: 'transparent',
                                borderDash: [5, 4],
                                borderWidth: 1.6,
                                pointRadius: 0,
                                pointHoverRadius: 3,
                                tension: 0.25,
                                spanGaps: true
                            }
                        ]
                    },
                    options: creerOptionsChart('°C')
                });
            } else {
                state.charts.temp.data.labels = labels;
                state.charts.temp.data.datasets[0].data = temps;
                state.charts.temp.data.datasets[1].data = dews;
                state.charts.temp.update('none');
            }

            // 2. Graphique Humidité
            if (!state.charts.hum) {
                state.charts.hum = new window.Chart(document.getElementById('chart-hum'), {
                    type: 'line',
                    data: {
                        labels,
                        datasets: [
                            {
                                label: 'Humidité',
                                data: hums,
                                borderColor: 'hsl(199, 88%, 58%)',
                                backgroundColor: 'hsla(199, 88%, 58%, 0.12)',
                                fill: true,
                                borderWidth: 2,
                                pointRadius: 0,
                                pointHoverRadius: 4,
                                tension: 0.25,
                                spanGaps: true
                            }
                        ]
                    },
                    options: creerOptionsChart('%', { suggestedMin: 0, suggestedMax: 100 })
                });
            } else {
                state.charts.hum.data.labels = labels;
                state.charts.hum.data.datasets[0].data = hums;
                state.charts.hum.update('none');
            }

            // 3. Graphique Pression atmosphérique
            if (!state.charts.pres) {
                state.charts.pres = new window.Chart(document.getElementById('chart-pres'), {
                    type: 'line',
                    data: {
                        labels,
                        datasets: [
                            {
                                label: 'Pression',
                                data: press,
                                borderColor: 'hsl(164, 72%, 48%)',
                                backgroundColor: 'hsla(164, 72%, 48%, 0.11)',
                                fill: true,
                                borderWidth: 2,
                                pointRadius: 0,
                                pointHoverRadius: 4,
                                tension: 0.25,
                                spanGaps: true
                            }
                        ]
                    },
                    options: creerOptionsChart('hPa')
                });
            } else {
                state.charts.pres.data.labels = labels;
                state.charts.pres.data.datasets[0].data = press;
                state.charts.pres.update('none');
            }
        }

        /**
         * Met à jour l'état activé/désactivé des boutons de navigation par date.
         */
        function actualiserBoutonsDate() {
            const isToday = state.selectedDate >= state.todayDate;
            el.btnNextDay.disabled = isToday;
            el.btnToday.disabled = isToday;
        }

        /**
         * Décale une date YYYY-MM-DD de `deltaDays` jours.
         */
        function decalerDate(dateIso, deltaDays) {
            const [y, m, d] = dateIso.split('-').map(Number);
            const dt = new Date(Date.UTC(y, m - 1, d + deltaDays));
            return dt.toISOString().slice(0, 10);
        }

        /**
         * Charge les données depuis src/api/data.php.
         */
        async function chargerDonnees() {
            if (state.isFetching) return;
            state.isFetching = true;
            el.btnRefresh.classList.add('is-loading');

            try {
                const url = `api/data.php?date=${encodeURIComponent(state.selectedDate)}&_=${Date.now()}`;
                const response = await fetch(url, { cache: 'no-store' });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const data = await response.json();
                if (!data || data.ok !== true) {
                    throw new Error((data && data.error) || 'Réponse JSON invalide');
                }

                // Synchronisation d'horloge avec le serveur pour un calcul d'âge exact
                if (typeof data.server_time === 'number') {
                    state.serverClockOffsetMs = (data.server_time * 1000) - Date.now();
                }
                if (typeof data.stale_threshold_sec === 'number') {
                    state.staleThresholdSec = data.stale_threshold_sec;
                }

                // Si la date du jour a basculé à minuit et que l'utilisateur consultait aujourd'hui, suivre le nouveau jour
                const wasViewingToday = state.selectedDate === state.todayDate;
                if (data.today_date) {
                    state.todayDate = data.today_date;
                    el.datePicker.max = data.today_date;
                    if (wasViewingToday && state.selectedDate !== data.today_date) {
                        state.selectedDate = data.today_date;
                        el.datePicker.value = data.today_date;
                    }
                }

                const historyRows = Array.isArray(data.history) ? data.history : [];
                afficherReleveActuel(
                    data.current,
                    data.daily_summary,
                    state.selectedDate === state.todayDate ? historyRows : []
                );
                afficherResumeJourSelectionne(state.selectedDate, data.selected_summary, historyRows.length);
                afficherDiagnostic(data.last_diagnostic || null);
                mettreAJourGraphiques(historyRows);
                mettreAJourFraicheur();
                actualiserBoutonsDate();
                state.countdownSec = REFRESH_INTERVAL_SEC;
            } catch (err) {
                el.freshnessBadge.className = 'freshness-badge is-stale';
                el.freshnessText.textContent = 'Erreur de connexion API';
                console.error('Erreur lors du chargement des données météo :', err);
            } finally {
                state.isFetching = false;
                el.btnRefresh.classList.remove('is-loading');
            }
        }

        // --- Gestion des onglets (Tableau de bord / Aide) ---
        const tabDashboard = document.getElementById('tab-dashboard');
        const tabAide = document.getElementById('tab-aide');
        const panelDashboard = document.getElementById('panel-dashboard');
        const panelAide = document.getElementById('panel-aide');
        const diagBanner = document.getElementById('diag-banner');
        const diagText = document.getElementById('diag-text');

        /**
         * Affiche dans l'onglet Aide le détail de la dernière requête reçue par le serveur (acceptée ou rejetée).
         */
        function afficherDiagnostic(diag) {
            if (!diagBanner || !diagText) return;
            if (!diag || !diag.timestamp) {
                diagBanner.className = 'diag-banner';
                diagText.textContent =
                    "Aucune requête de la station n'a encore atteint ce serveur. Vérifiez que le conteneur a bien été relancé avec ./run.sh (port HTTPS 6585 ouvert) et que le champ URL dans WSLink contient uniquement IP_LOCALE:6585 sans http://.";
                return;
            }

            const code = Number(diag.http_code) || 0;
            const timeInfo = `${diag.date || ''} à ${diag.time || ''}`.trim();
            const protoInfo = `${diag.scheme || 'HTTP'} ${diag.method || 'GET'} ${diag.uri_path || ''} (${diag.protocol || 'Inconnu'})`;

            if (code === 200) {
                diagBanner.className = 'diag-banner is-ok';
                diagText.textContent = `Dernier contact réussi le ${timeInfo} via ${protoInfo} — HTTP 200 (${diag.status || 'OK'}).`;
            } else {
                diagBanner.className = 'diag-banner is-err';
                diagText.textContent = `Requête reçue le ${timeInfo} via ${protoInfo} mais rejetée (HTTP ${code}) — ${diag.status || 'Erreur'}.`;
            }
        }

        function activerOnglet(nomOnglet) {
            const isAide = nomOnglet === 'aide';

            tabDashboard.classList.toggle('is-active', !isAide);
            tabDashboard.setAttribute('aria-selected', isAide ? 'false' : 'true');
            panelDashboard.hidden = isAide;

            tabAide.classList.toggle('is-active', isAide);
            tabAide.setAttribute('aria-selected', isAide ? 'true' : 'false');
            panelAide.hidden = !isAide;

            if (window.history && window.history.replaceState) {
                window.history.replaceState(null, '', isAide ? '#aide' : window.location.pathname + window.location.search);
            }

            if (!isAide) {
                Object.values(state.charts).forEach(chart => {
                    if (chart) chart.resize();
                });
            }
        }

        tabDashboard.addEventListener('click', () => activerOnglet('dashboard'));
        tabAide.addEventListener('click', () => activerOnglet('aide'));

        /**
         * Affine les champs URL de l'onglet Aide (format HÔTE:6585 / HÔTE:6584 sans http://) à partir de l'hôte courant.
         */
        function initialiserInfosUrlAide() {
            try {
                const host = window.location.hostname || 'localhost';
                const httpsTarget = `${host}:<?= (int) HTTPS_PORT_DEFAULT ?>`;
                const httpTarget = `${host}:<?= (int) HTTP_PORT_DEFAULT ?>`;

                const stationId = (document.getElementById('cfg-station-id')?.textContent || '').trim();
                const secretKey = (document.getElementById('cfg-secret-key')?.textContent || '').trim();

                const httpsEl = document.getElementById('cfg-wslink-https');
                const httpEl = document.getElementById('cfg-wslink-http');
                const curlEl = document.getElementById('cfg-curl');

                if (httpsEl) httpsEl.textContent = httpsTarget;
                if (httpEl) httpEl.textContent = httpTarget;

                if (curlEl) {
                    const sampleQuery = `?wsid=${encodeURIComponent(stationId)}&wspw=${encodeURIComponent(secretKey)}&t1cn=1&t1tem=10.5&t1hum=90&rbar=1012.9&t1dew=9.0&t1ws=2.5&t1wgust=4.2&t1wdir=220&t1rainra=0.0&t1raindy=0.0`;
                    curlEl.textContent = `curl -ki "https://${httpsTarget}/data/upload.php${sampleQuery}"`;
                }
            } catch (_) {
                // Conserver les valeurs pré-remplies côté PHP en cas d'erreur
            }
        }

        /**
         * Copie une chaîne dans le presse-papiers (compatible HTTP local non-HTTPS grâce au fallback textarea).
         */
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

        document.querySelectorAll('.btn-copy').forEach(btn => {
            btn.addEventListener('click', async () => {
                const targetId = btn.getAttribute('data-copy-target');
                const targetEl = targetId ? document.getElementById(targetId) : null;
                if (!targetEl) return;

                try {
                    await copierDansPressePapiers(targetEl.textContent.trim());
                    const originalLabel = btn.dataset.originalLabel || btn.textContent;
                    btn.dataset.originalLabel = originalLabel;
                    btn.textContent = 'Copié !';
                    btn.classList.add('is-copied');
                    setTimeout(() => {
                        btn.textContent = originalLabel;
                        btn.classList.remove('is-copied');
                    }, 1800);
                } catch (e) {
                    console.error('Impossible de copier dans le presse-papiers :', e);
                }
            });
        });

        // Événements utilisateur
        el.btnRefresh.addEventListener('click', () => {
            chargerDonnees();
        });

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

        // Boucle seconde par seconde : mise à jour de l'âge du relevé + auto-rafraîchissement toutes les 60 s
        setInterval(() => {
            mettreAJourFraicheur();
            state.countdownSec -= 1;
            if (state.countdownSec <= 0) {
                state.countdownSec = REFRESH_INTERVAL_SEC;
                chargerDonnees();
            }
            el.countdownHint.textContent = `Auto ${Math.max(0, state.countdownSec)} s`;
        }, 1000);

        // Actualiser immédiatement au retour sur l'onglet navigateur
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                chargerDonnees();
            }
        });

        // Premier chargement dès que le DOM (et Chart.js en defer) est prêt
        window.addEventListener('DOMContentLoaded', () => {
            initialiserInfosUrlAide();
            if (window.location.hash === '#aide') {
                activerOnglet('aide');
            }
            actualiserBoutonsDate();
            chargerDonnees();
        });
    })();
    </script>
</body>
</html>

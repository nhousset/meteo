<?php

declare(strict_types=1);

/**
 * Configuration globale du serveur météo Bresser (WSLink).
 */

// Identifiant de la station configuré dans WSLink (champ "Station ID" / ID Wunderground).
define('STATION_ID', getenv('METEO_STATION_ID') !== false && getenv('METEO_STATION_ID') !== '' ? getenv('METEO_STATION_ID') : '1');

// Clé secrète partagée avec l'application WSLink (champ "Mot de passe" / PASSWORD Wunderground).
// Peut également être surchargée via la variable d'environnement METEO_SECRET_KEY.
define('SECRET_KEY', getenv('METEO_SECRET_KEY') !== false && getenv('METEO_SECRET_KEY') !== '' ? getenv('METEO_SECRET_KEY') : '1');

// Nom affiché sur le tableau de bord
const STATION_NAME = 'Station Météo Bresser';

// Fuseau horaire utilisé pour l'horodatage et le découpage journalier
const TIMEZONE = 'Europe/Paris';

// Chemins de stockage des fichiers JSON / JSONL
const DATA_DIR = __DIR__ . '/data';
const HISTORY_DIR = DATA_DIR . '/history';
const CURRENT_FILE = DATA_DIR . '/current.json';
const DAILY_SUMMARY_FILE = DATA_DIR . '/daily_summary.json';
const DIAGNOSTIC_FILE = DATA_DIR . '/last_diagnostic.json';
const INGEST_LOCK_FILE = DATA_DIR . '/.ingest.lock';

// Ports exposés par run.sh (6584 = HTTP dashboard, 6585 = HTTPS/SSL dédié aux stations Bresser WSLink)
const HTTP_PORT_DEFAULT = 6584;
const HTTPS_PORT_DEFAULT = 6585;

// Durée de rétention des fichiers historiques journaliers (en jours)
const RETENTION_DAYS = 365;

// Délai minimal (en secondes) entre deux écritures successives (anti-doublon dans la même seconde)
const THROTTLE_SECONDS = 1;

// Seuil d'alerte de fraîcheur des données sur le dashboard (en secondes : 600 s = 10 min)
const STALE_THRESHOLD_SECONDS = 600;

date_default_timezone_set(TIMEZONE);

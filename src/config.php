<?php

declare(strict_types=1);

/**
 * Configuration globale du serveur météo Bresser (WSLink) avec base SQLite embarquée.
 */

// Identifiant de la station configuré dans WSLink (champ "ID de la station").
define('STATION_ID', getenv('METEO_STATION_ID') !== false && getenv('METEO_STATION_ID') !== '' ? getenv('METEO_STATION_ID') : '1');

// Clé secrète partagée avec l'application WSLink (champ "Touche de station") et la restauration de sauvegarde.
define('SECRET_KEY', getenv('METEO_SECRET_KEY') !== false && getenv('METEO_SECRET_KEY') !== '' ? getenv('METEO_SECRET_KEY') : '1');

// Jeton optionnel de lecture pour l'endpoint API externe (/api/live.php).
// Laisser vide ('') pour un accès direct sans authentification depuis vos applications locales (Home Assistant, Jeedom, scripts...).
define('API_READ_TOKEN', getenv('METEO_API_READ_TOKEN') !== false ? getenv('METEO_API_READ_TOKEN') : '');

// Nom affiché sur le tableau de bord
const STATION_NAME = 'Station Météo Bresser';

// Fuseau horaire utilisé pour l'horodatage et le découpage journalier
const TIMEZONE = 'Europe/Paris';

// Chemins de stockage de la base de données SQLite et de sa copie de sécurité avant restauration
const DATA_DIR = __DIR__ . '/data';
const DB_FILE = DATA_DIR . '/meteo.sqlite';
const DB_BACKUP_SAFETY_FILE = DATA_DIR . '/meteo.sqlite.bak';

// Ports exposés par run.sh (6584 = HTTP dashboard, 6585 = HTTPS/SSL dédié aux stations Bresser WSLink)
const HTTP_PORT_DEFAULT = 6584;
const HTTPS_PORT_DEFAULT = 6585;

// Durée de rétention des relevés dans la base SQLite (en jours ; 0 = conservation illimitée)
const RETENTION_DAYS = 3650; // 10 ans par défaut grâce à la compacité de SQLite

// Délai minimal (en secondes) entre deux écritures successives (anti-doublon dans la même seconde)
const THROTTLE_SECONDS = 1;

// Seuil d'alerte de fraîcheur des données sur le dashboard (en secondes : 600 s = 10 min)
const STALE_THRESHOLD_SECONDS = 600;

// Localisation géographique pour les prévisions météo à 14 jours : Champagne-sur-Seine (77430, France)
const FORECAST_LOCATION_NAME = 'Champagne-sur-Seine (77430, France)';
const FORECAST_LATITUDE = 48.3979;
const FORECAST_LONGITUDE = 2.7979;
const FORECAST_ELEVATION_M = 52;
const FORECAST_DAYS = 14;
const FORECAST_SYNC_INTERVAL_SEC = 10800; // Actualisation automatique des prévisions toutes les 3 h

date_default_timezone_set(TIMEZONE);
@putenv('TZ=' . TIMEZONE);


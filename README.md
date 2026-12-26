# Station Météo Bresser (WSLink) — Serveur PHP 8.3 & Base SQLite 3 intégrée

Serveur autonome et léger écrit en **PHP 8.3 vanilla** (zéro framework, zéro dépendance Composer) avec **base de données SQLite 3 intégrée directement dans l'image Docker** (`pdo_sqlite` en mode `WAL`) pour réceptionner, convertir en unités métriques, archiver, comparer aux **prévisions météo à 14 jours**, sauvegarder/restaurer (**Download / Upload**) et visualiser les relevés d'une station météo **Bresser** via l'application mobile **WSLink**.

![Aperçu du tableau de bord — Onglet Actuel](docs/screenshots/actuel.png)

---

## 1. Aperçu de l'interface (Captures d'écran)

### Tableau mensuel quotidien — Colonnes côte à côte « Relevé | Prévu »
Comparaison jour par jour entre les mesures réelles de la station et les prévisions archivées automatiquement la veille (**Soleil**, **Tempé. min**, **Tempé. max**, **Tempé. moy.**, **Précip.** et **Rafale max**), avec badges d'écart thermique (`ΔT`) et ligne récapitulative **`Moy. / Cumul mois`** :

![Tableau mensuel par journée avec colonnes Relevé et Prévu côte à côte](docs/screenshots/tableaux-mensuel.png)

### Tableau horaire (30 min / 1 h) & Fiche climatologique du jour
Fiche résumé quotidienne (extrêmes, **records du mois**, cumul maxi sur 1 h glissante, **DJU Chauffe / Froid base 18 °C**, prévision archivée), graphique d'amplitudes **Tn / Tx** sur 14 jours et relevés détaillés tranche par tranche :

![Tableau horaire et résumé climatologique quotidien](docs/screenshots/tableaux-horaire.png)

### Prévisions météo à 14 jours (Champagne-sur-Seine, 77430)
Courbe de tendance à 14 jours (**Tn**, **Tx** et **pluie prévue**) et cartes journalières avec suivi du réel en cours et archivage quotidien automatique dans SQLite :

![Prévisions météo à 14 jours — Champagne-sur-Seine](docs/screenshots/previsions.png)

### Vent & Rose des vents · Courbes d'évolution

| Onglet **Vent** (jauges, boussole & rose à 16 secteurs) | Onglet **Évolution** (courbes Jour / Semaine / Mois) |
| :---: | :---: |
| ![Onglet Vent et rose des vents](docs/screenshots/vent.png) | ![Onglet Évolution Chart.js](docs/screenshots/evolution.png) |

### Sauvegarde SQLite à chaud & Aide (WSLink + API JSON locale)

| Onglet **Sauvegarde** (Download `VACUUM INTO` & Upload / Fusion) | Onglet **Aide** (configuration WSLink `:6585` & API `/api/live.php`) |
| :---: | :---: |
| ![Onglet Sauvegarde SQLite](docs/screenshots/sauvegarde.png) | ![Onglet Aide et API JSON locale](docs/screenshots/aide.png) |

---

## 2. Présentation et arborescence du projet

### Fonctionnalités principales
- **Base de données SQLite 3 embarquée (`src/data/meteo.sqlite`)** :
  - Intégrée nativement dans le conteneur `php:8.3-apache` (aucun serveur MySQL/PostgreSQL externe à gérer).
  - Journalisation **`WAL` (Write-Ahead Logging)** pour supporter simultanément l'écriture continue de la station météo et la lecture ou l'export depuis le dashboard.
  - Tables indexées (`readings`, `daily_stats`, `forecasts`, `meta`) offrant des requêtes instantanées sur les statistiques **Jour / Mois / Année**, la rose des vents à 16 secteurs et les tableaux climatologiques.
  - **Migration automatique** : si d'anciens fichiers `src/data/history/*.jsonl` sont présents lors du premier démarrage, ils sont automatiquement importés une seule fois dans SQLite.
- **Mécanisme complet de Sauvegarde & Restauration (Download / Upload)** :
  - Onglet dédié **Sauvegarde** dans l'application web (`src/api/backup.php`).
  - **Téléchargement à chaud (Download)** : génère une archive `.sqlite` atomique, défragmentée et cohérente via `VACUUM INTO` sans interrompre l'acquisition WSLink.
  - **Importation / Restauration (Upload)** : vérifie la signature binaire SQLite 3, exécute `PRAGMA integrity_check`, crée automatiquement une copie de sécurité locale (`meteo.sqlite.bak`) restaurable en un clic, puis importe les relevés au choix en mode **Fusion** (recommandé, sans perte des relevés récents) ou **Remplacement complet**.
- **Ingestion locale 100 % compatible Bresser / WSLink** :
  - Port **HTTPS `6585`** compatible avec les puces Wi-Fi Bresser (`@SECLEVEL=1`, certificat RSA-2048 auto-signé et suites `AES128-SHA` / `AES256-SHA`) et port **HTTP `6584`** pour le tableau de bord web.
  - Supporte le format natif **WSLink** (`/data/upload.php?wsid=...&wspw=...`), le protocole **Wunderground** (`/weatherstation/updateweatherstation.php?ID=...&PASSWORD=...`) et **Ecowitt (`POST`)**.
- **Prévisions météo à 14 jours & Historique « Relevé vs Prévu » (Champagne-sur-Seine, 77430)** :
  - Récupération automatique à 14 jours via Open-Meteo (sans clé API) configurée sur **Champagne-sur-Seine (77430, France)** (`48.3979°N, 2.7979°E`).
  - **Archivage et figeage quotidien automatique dans SQLite (`forecasts`)** : chaque jour, la prévision (ciel, durée d'ensoleillement, pluie et probabilité, Tn, Tx, Tmoy, rafales) est sauvegardée puis **figée** dès que la journée débute afin d'alimenter les colonnes côte à côte **`Relevé` | `Prévu`** du tableau mensuel.
- **Tableau de bord Mode Sombre (8 onglets)** :
  - **Actuel**, **Vent**, **Intérieur**, **Évolution** (Jour / Semaine / Mois via Chart.js), **Tableaux** (tableau demi-horaire/horaire + fiche résumé DJU & records, et tableau mensuel par journée avec colonnes **`Relevé` | `Prévu`** côte à côte), **Prévisions** (14 jours à Champagne-sur-Seine), **Sauvegarde** (Download / Upload SQLite) et **Aide** (paramètres WSLink + API locale + diagnostic).

### Arborescence du dépôt

```text
meteo/
├── .gitignore               # Ignore les bases SQLite runtime (*.sqlite, *-wal, *-shm, *.bak)
├── Dockerfile               # Image php:8.3-apache + SQLite 3 + SSL :443 Bresser + upload 128 Mo
├── README.md                # Documentation complète illustrée (installation, WSLink, API, Git)
├── run.sh                   # Script exécutable de build et lancement Docker (ports 6584 et 6585)
├── docs/
│   └── screenshots/         # Captures d'écran des différents onglets de l'application
└── src/
    ├── config.php           # Identifiants (1 / 1), Champagne-sur-Seine (77430), chemin SQLite, rétention
    ├── db.php               # Connexion PDO SQLite 3 (WAL), tables readings, daily_stats, forecasts, meta
    ├── forecast.php         # Synchronisation Open-Meteo 14 jours et figeage quotidien Prévision vs Réel
    ├── index.php            # Tableau de bord météo sombre à 8 onglets (SVG + Chart.js)
    ├── api/
    │   ├── meteo.php        # Endpoint d'ingestion WSLink / Wunderground (GET) & Ecowitt (POST)
    │   ├── data.php         # Endpoint JSON alimentant les jauges, bilans et graphiques depuis SQLite
    │   ├── tableaux.php     # Endpoint SQLite des tableaux horaires/mensuels (Relevé | Prévu, records, DJU)
    │   ├── previsions.php   # Endpoint JSON des prévisions à 14 jours (Champagne-sur-Seine, 77430)
    │   ├── live.php         # Endpoint JSON local pour applications tierces (CORS, ?fields=..., ?flat=1)
    │   └── backup.php       # Endpoint de sauvegarde (Download VACUUM INTO) et restauration (Upload)
    ├── assets/
    │   └── style.css        # Feuille de style mode sombre (mobile-first, cache-busting MD5 auto)
    └── data/
        ├── .htaccess        # Protection Apache : Require all denied (bloque l'accès direct à *.sqlite)
        ├── meteo.sqlite     # (généré dans le volume persistant) Base de données SQLite 3 principale
        └── meteo.sqlite.bak # (généré avant import) Copie de sécurité automatique
```

---

## 3. Configuration (`src/config.php` et application WSLink)

### A. Configurer le serveur (`src/config.php`)

Par défaut, `STATION_ID` et `SECRET_KEY` sont configurés à `1` et `1` et la localisation des prévisions est réglée sur **Champagne-sur-Seine (77430, France)** dans `src/config.php` :

```php
define('STATION_ID', getenv('METEO_STATION_ID') !== false && getenv('METEO_STATION_ID') !== '' ? getenv('METEO_STATION_ID') : '1');
define('SECRET_KEY', getenv('METEO_SECRET_KEY') !== false && getenv('METEO_SECRET_KEY') !== '' ? getenv('METEO_SECRET_KEY') : '1');

const STATION_NAME = 'Station Météo Bresser';
const TIMEZONE = 'Europe/Paris';
const DB_FILE = DATA_DIR . '/meteo.sqlite';
const RETENTION_DAYS = 3650; // 10 ans d'historique conservés par défaut

// Prévisions météo à 14 jours (Open-Meteo, sans clé API)
const FORECAST_LOCATION_NAME = 'Champagne-sur-Seine (77430, France)';
const FORECAST_LATITUDE = 48.3979;
const FORECAST_LONGITUDE = 2.7979;
```

### B. Configurer l'application mobile **WSLink** (écran « Serveur météo → Autre serveur »)

Dans l'application **WSLink** connectée à votre station météo Bresser, ouvrez **Serveur météo → Autre serveur** (retrouvez aussi ces informations et le **diagnostic de réception en direct** dans l'onglet **Aide** de la webapp) :

| Champ dans WSLink | Valeur à saisir |
| :--- | :--- |
| **URL** | **`<IP_LOCALE_DU_SERVEUR>:6585`** *(ex. `192.168.1.50:6585` — **SANS `http://`, SANS `https://` et SANS `/api/meteo.php`** !)* |
| **ID de la station** | `1` *(correspond à `STATION_ID` dans `src/config.php`)* |
| **Touche de station** | `1` *(correspond à `SECRET_KEY` dans `src/config.php`)* |
| **Intervalle de téléchargement** | `1 minute` |
| **Télécharger** | **Activé** (basculer l'interrupteur à droite) |
| **Validation** | Appuyer sur le bouton **Économiser** en bas de l'écran |

> **Pourquoi `IP:6585` sans `http://` ni chemin ?**
> 1. Dans le champ `URL` de l'écran *Autre serveur*, le firmware de la station attend uniquement `HÔTE:PORT` et ajoute lui-même `/data/upload.php` ou `/weatherstation/updateweatherstation.php`.
> 2. Les stations Bresser sous WSLink envoient leurs mesures en **HTTPS/SSL** avec des suites RSA historiques (`AES128-SHA` / `AES256-SHA`), prises en charge nativement par le port **`6585`** du conteneur Docker.

---

## 4. Lancement rapide, Sauvegarde SQLite et tests `curl`

### Démarrer le serveur avec Docker

```bash
chmod +x run.sh
./run.sh
```

Ce script construit l'image `meteo-bresser`, monte `./src/data:/var/www/html/data` pour persister `meteo.sqlite` sur l'hôte, et expose :
- **`http://IP_DU_SERVEUR:6584/`** : interface web du tableau de bord météo.
- **`https://IP_DU_SERVEUR:6585/`** : endpoint HTTPS dédié à l'envoi des mesures par la station Bresser.

### Sauvegarder et restaurer la base SQLite (Web UI ou CLI)

- **Depuis l'interface web** : ouvrez l'onglet **Sauvegarde** (`http://IP_DU_SERVEUR:6584/#sauvegarde`) pour consulter la taille et le nombre de relevés, télécharger un fichier `meteo-bresser-YYYY-MM-DD-HHMM.sqlite`, ou téléverser une sauvegarde existante (en mode *Fusionner* ou *Remplacer*).
- **Depuis un terminal (ex. tâche cron de sauvegarde distante)** :

```bash
# Télécharger une sauvegarde SQLite propre à chaud
curl -fOJ "http://localhost:6584/api/backup.php?action=download&secret_key=1"

# Restaurer / fusionner un fichier .sqlite existant
curl -X POST "http://localhost:6584/api/backup.php?action=upload" \
  -F "secret_key=1" \
  -F "mode=merge" \
  -F "backup_file=@meteo-bresser.sqlite"
```

### Tester l'ingestion météo avec `curl`

```bash
# Test sur le port HTTPS Bresser 6585 (format natif WSLink)
curl -ki "https://localhost:6585/data/upload.php?wsid=1&wspw=1&t1cn=1&t1tem=20.5&t1hum=58&rbar=1015.2&t1dew=12.0&t1ws=3.4&t1wgust=6.3&t1wdir=245&t1rainra=0.0&t1raindy=3.05&intem=21.4&inhum=48"

# Test au format Wunderground (conversion impérial -> métrique)
curl -i "http://localhost:6584/api/meteo.php?ID=1&PASSWORD=1&dateutc=now&tempf=68.9&humidity=58&dewptf=53.6&baromin=29.98&windspeedmph=7.5&windgustmph=14.2&winddir=245&rainin=0.00&dailyrainin=0.12&action=updateraw"
```

Réponse attendue : HTTP `200 OK` avec le corps exact `success`.

Vérifier la lecture JSON et la protection HTTP `403 Forbidden` sur le fichier SQLite brut :

```bash
curl -s "http://localhost:6584/api/data.php" | jq .current
curl -i "http://localhost:6584/data/meteo.sqlite"
```

---

## 5. Exposer les données vers une autre application locale (`/api/live.php`)

L'endpoint **`GET http://IP_DU_SERVEUR:6584/api/live.php`** (ou **`/api/live`**) permet d'intégrer facilement vos mesures météo dans n'importe quelle application locale (webapp personnelle, Home Assistant, Jeedom, Domoticz, Node-RED, script Python / JS, ESP32…). Les en-têtes **CORS (`Access-Control-Allow-Origin: *`)** sont activés par défaut.

### Paramètres `GET` disponibles

| URL / Paramètre | Description |
| :--- | :--- |
| `/api/live.php` *(ou `/api/live`)* | Réponse JSON complète : état `station` (`online`, `age_seconds`, `updated_iso`), `values` (tous les capteurs), `daily` (min/max/cumul du jour) et `units`. |
| `?fields=temperature,humidity,pressure` | Ne retourne dans `values` que les champs demandés *(alias courts supportés : `temp`, `hum`, `pres`, `dew`, `feels`, `wind`, `gust`, `dir`, `cardinal`, `rain`, `rate`, `in_temp`, `in_hum`, `uv`, `solar`)*. |
| `?flat=1` | Retourne un objet JSON **plat à un seul niveau** (`{"ok":true,"online":true,"temperature":20.5,"humidity":58,...}`), combinable avec `?fields=...`. |
| `?history=60` | Ajoute le tableau `history` contenant les `N` derniers relevés chronologiques (`1` à `1440`). |
| `?pretty=1` | Indente le JSON pour un affichage lisible. |

### Exemples d'utilisation

```bash
# 1. Récupérer toutes les mesures actuelles et les min/max du jour
curl -s "http://localhost:6584/api/live.php?pretty=1"

# 2. Récupérer uniquement température, humidité et pression au format plat
curl -s "http://localhost:6584/api/live.php?flat=1&fields=temperature,humidity,pressure"
# -> {"ok":true,"online":true,"age_seconds":12,"updated_at":1798202793,"updated_iso":"...","temperature":20.5,"humidity":58,"pressure":1015.2}
```

Exemple d'appel JavaScript (`fetch`) depuis une autre application web locale :

```js
const res = await fetch('http://192.168.1.50:6584/api/live.php');
const meteo = await res.json();
console.log(meteo.values.temperature, meteo.values.humidity, meteo.station.online);
```

> **Optionnel (sécurisation par jeton) :** Si vous souhaitez restreindre la lecture, renseignez `API_READ_TOKEN` dans `src/config.php` (ou la variable d'environnement `METEO_API_READ_TOKEN`), puis passez `?token=VOTRE_JETON` ou l'en-tête `X-API-Key: VOTRE_JETON`.

---

## 6. Workflow Git (remote)

La base de données générée à l'exécution (`src/data/meteo.sqlite*`, `src/data/*.bak`) est ignorée par `.gitignore` afin de ne jamais être écrasée lors d'un `git pull`.

### A. Cloner le dépôt sur le serveur distant

```bash
git clone https://github.com/nhousset/meteo.git
cd meteo
./run.sh
```

### B. Ajouter, commiter et pousser des modifications

```bash
git status
git add .
git commit -m "Mise à jour de la documentation et des captures d'écran"
git push origin main
```

### C. Récupérer les mises à jour sur le serveur et relancer le conteneur

```bash
git pull && ./run.sh
```

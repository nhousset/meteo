# Station Météo Bresser (WSLink) — Serveur PHP 8.3 & Stockage JSON

Serveur autonome, léger et sans base de données écrit en **PHP 8.3 vanilla** (zéro framework, zéro dépendance Composer) pour réceptionner, convertir en unités métriques, archiver de façon économique en **JSON / JSON Lines (`.jsonl`)** et visualiser les relevés d'une station météo **Bresser** via l'application mobile **WSLink**.

---

## 1. Présentation et arborescence du projet

### Fonctionnalités principales
- **Ingestion locale compatible WSLink / Bresser** : supporte le protocole **Wunderground (`HTTP GET`)** nativement envoyé par WSLink ainsi que les requêtes **`HTTP POST`** (compatibilité optionnelle passerelles Ecowitt).
- **Sécurité intégrée** : validation du jeton (`PASSWORD` ou `token`) en temps constant avec `hash_equals()`, blocage de tout accès HTTP direct aux fichiers JSON bruts via `.htaccess` (`Require all denied`), et verrouillage atomique (`LOCK_EX`) lors des écritures.
- **Conversion métrique automatique** : transforme à la volée les unités impériales (`°F`, `inHg`, `mph`, `in`) en unités métriques (`°C`, `hPa`, `km/h`, `mm`).
- **Stockage JSON économique** :
  - `current.json` : dernier état instantané de la station.
  - `daily_summary.json` : extrêmes journaliers (température min/max horodatée, rafale maximale, cumul de pluie).
  - `history/YYYY-MM-DD.jsonl` : un fichier texte par jour au format JSON Lines avec clés courtes (`t`, `temp`, `hum`, `pres`, `wind`, `gust`, `dir`, `rain`, `dew`) et purge automatique au-delà de la durée de rétention configurée (365 jours par défaut).
- **Tableau de bord Mode Sombre** : interface responsive mobile-first en français avec indicateur de fraîcheur en direct (alerte si aucun relevé depuis plus de 10 min), boussole de direction cardinale du vent, sélecteur de date et courbes historiques **Chart.js** auto-rafraîchies toutes les 60 secondes.

### Arborescence du dépôt

```text
meteo/
├── .gitignore               # Ignore les données runtime (JSON/JSONL) et fichiers temporaires
├── Dockerfile               # Image php:8.3-apache configurée (mod_rewrite, AllowOverride, droits www-data)
├── README.md                # Documentation complète d'installation, WSLink et workflow Git
├── run.sh                   # Script exécutable de build et lancement Docker sur le port 6584
└── src/
    ├── config.php           # Clé secrète, fuseau Europe/Paris, chemins et durée de rétention
    ├── index.php            # Tableau de bord météo responsive en mode sombre (Chart.js via CDN)
    ├── api/
    │   ├── meteo.php        # Endpoint d'ingestion WSLink / Wunderground (GET) & Ecowitt (POST)
    │   └── data.php         # Endpoint JSON propre alimentant le dashboard (?date=YYYY-MM-DD)
    ├── assets/
    │   └── style.css        # Feuille de style moderne mode sombre (mobile-first)
    └── data/
        ├── .htaccess        # Protection Apache : Require all denied
        ├── current.json     # (généré) Dernier relevé reçu
        ├── daily_summary.json # (généré) Min/Max, rafale max et cumul pluie par jour
        └── history/
            └── YYYY-MM-DD.jsonl # (généré) Historique journalier compact au format JSON Lines
```

---

## 2. Configuration (`src/config.php` et application WSLink)

### A. Configurer le serveur (`src/config.php`)

Ouvrez `src/config.php` pour vérifier ou personnaliser l'identifiant `STATION_ID` et la clé `SECRET_KEY` (configurés par défaut à `1` et `1`) :

```php
define('STATION_ID', getenv('METEO_STATION_ID') !== false && getenv('METEO_STATION_ID') !== '' ? getenv('METEO_STATION_ID') : '1');
define('SECRET_KEY', getenv('METEO_SECRET_KEY') !== false && getenv('METEO_SECRET_KEY') !== '' ? getenv('METEO_SECRET_KEY') : '1');

const STATION_NAME = 'Station Météo Bresser';
const TIMEZONE = 'Europe/Paris';
const RETENTION_DAYS = 365; // Nombre de jours d'historique conservés
```

> **Astuce :** Vous pouvez modifier `STATION_ID` et `SECRET_KEY` directement dans `src/config.php` avant de lancer `./run.sh`, ou définir les variables d'environnement `METEO_STATION_ID` et `METEO_SECRET_KEY` sur le conteneur Docker.

### B. Configurer l'application mobile **WSLink** (écran « Serveur météo → Autre serveur »)

Dans l'application **WSLink** connectée à votre station météo Bresser, ouvrez **Serveur météo → Autre serveur** (retrouvez aussi ces informations et un **diagnostic de réception en direct** dans l'onglet **Aide** de la webapp) :

| Champ dans WSLink | Valeur à saisir |
| :--- | :--- |
| **URL** | **`<IP_LOCALE_DU_SERVEUR>:6585`** *(ex. `192.168.1.50:6585` — **SANS `http://`, SANS `https://` et SANS `/api/meteo.php`** !)* |
| **ID de la station** | `1` *(correspond à `STATION_ID` dans `src/config.php`)* |
| **Touche de station** | `1` *(correspond à `SECRET_KEY` dans `src/config.php`)* |
| **Intervalle de téléchargement** | `1 minute` |
| **Télécharger** | **Activé** (basculer l'interrupteur à droite) |
| **Validation** | Appuyer sur le bouton **Économiser** en bas de l'écran |

> **Pourquoi `IP:6585` sans `http://` ni chemin ?**
> 1. Dans le champ `URL` de l'écran *Autre serveur*, le firmware de la station attend uniquement `HÔTE:PORT` et ajoute lui-même `/data/upload.php` ou `/weatherstation/updateweatherstation.php` (ajouter `http://` ou un chemin empêche la station de résoudre l'hôte).
> 2. Les stations Bresser sous WSLink envoient leurs mesures **uniquement en HTTPS/SSL** avec des suites de chiffrement RSA historiques (`AES128-SHA` / `AES256-SHA`) qui échouent sur un port HTTP classique (`6584`) et sont rejetées par défaut par Cloudflare/Traefik. Le port **`6585`** du conteneur active SSL avec un certificat auto-signé (accepté par la station) et ces suites RSA (`@SECLEVEL=1`). *(Si vous possédez un ancien modèle Bresser non-SSL, utilisez `<IP_LOCALE_DU_SERVEUR>:6584`.)*

---

## 3. Lancement rapide et test `curl`

### Démarrer le serveur avec Docker

À la racine du projet :

```bash
chmod +x run.sh
./run.sh
```

Ce script :
1. Crée automatiquement `./src/data/history` et vérifie la présence de `./src/data/.htaccess`.
2. Construit l'image Docker `meteo-bresser` basée sur `php:8.3-apache`.
3. Arrête et remplace proprement un éventuel ancien conteneur `meteo-bresser`.
4. Monte `./src/data` en volume persistant vers `/var/www/html/data` et expose le serveur sur le port **`6584`** avec redémarrage automatique (`--restart unless-stopped`).

Le tableau de bord est immédiatement accessible sur : **`http://IP_DU_SERVEUR:6584/`**

### Tester l'ingestion avec `curl`

Avec la configuration `ID=1` et `PASSWORD=1` :

```bash
curl -i "http://localhost:6584/api/meteo.php?ID=1&PASSWORD=1&dateutc=now&tempf=68.9&humidity=58&dewptf=53.6&baromin=29.98&windspeedmph=7.5&windgustmph=14.2&winddir=245&rainin=0.00&dailyrainin=0.12&action=updateraw"
```

Réponse attendue (obligatoire pour WSLink) :

```http
HTTP/1.1 200 OK
Content-Type: text/plain; charset=UTF-8

success
```

Vous pouvez ensuite vérifier la lecture JSON convertie en unités métriques (`20.5 °C`, `1015.2 hPa`, `12.1 km/h`, `3.05 mm`, etc.) :

```bash
curl -s "http://localhost:6584/api/data.php" | jq .
```

Et vérifier que l'accès direct aux fichiers bruts est bien interdit (`HTTP 403 Forbidden`) :

```bash
curl -i "http://localhost:6584/data/current.json"
```

---

## 4. Workflow Git (remote)

Les fichiers de mesures générés à l'exécution (`src/data/current.json`, `src/data/daily_summary.json`, `src/data/history/*.jsonl`) sont exclus via `.gitignore` afin de ne jamais polluer le dépôt Git ni être écrasés lors d'une mise à jour.

### A. Initialiser ou cloner le dépôt sur le serveur distant

**Option 1 — Cloner un dépôt distant existant sur le serveur :**

```bash
git clone https://github.com/nhousset/meteo.git
cd meteo
# Éditer la clé secrète avant le premier lancement
nano src/config.php
./run.sh
```

**Option 2 — Initialiser un nouveau dépôt local et le lier à un remote Git :**

```bash
cd meteo
git init -b main
git remote add origin https://github.com/nhousset/meteo.git
git push -u origin main
```

### B. Ajouter, commiter et pousser des modifications (poste de développement)

```bash
# 1. Vérifier les fichiers modifiés (s'assurer qu'aucune donnée privée n'est suivie)
git status

# 2. Indexer l'ensemble des modifications
git add .

# 3. Créer un commit descriptif
git commit -m "Initialisation du serveur météo Bresser PHP 8.3 et dashboard sombre"

# 4. Pousser vers le dépôt distant
git push origin main
```

### C. Récupérer les mises à jour sur le serveur et relancer le conteneur

Sur votre serveur hôte (NAS, VPS, Raspberry Pi, Home Server), une seule commande suffit pour récupérer la dernière version du code, reconstruire l'image et redémarrer le conteneur **tout en conservant l'historique météo dans `./src/data`** :

```bash
git pull && ./run.sh
```

> **Note :** Si vous avez modifié localement `src/config.php` sur le serveur de production (pour votre `SECRET_KEY`), vous pouvez soit utiliser `git stash && git pull && git stash pop && ./run.sh`, soit passer votre clé via la variable d'environnement `METEO_SECRET_KEY` dans `docker run`.

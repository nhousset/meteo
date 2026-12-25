# Station Météo Bresser (WSLink) - Serveur PHP & JSON

Serveur autonome et ultra-léger en PHP 8.3 pour réceptionner, convertir, stocker en JSON économique et visualiser les données d'une station météo **Bresser** via l'application **WSLink**.

## Structure du projet
- `src/` : ensemble des sources PHP, API, assets et données JSON (`src/data/`).
- `Dockerfile` : image `php:8.3-apache` embarquant le contenu de `src/`.
- `run.sh` : script de build et de démarrage du conteneur Docker sur le port **6584**.

## Lancement rapide
```bash
chmod +x run.sh
./run.sh

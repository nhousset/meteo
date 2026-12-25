#!/usr/bin/env bash
set -euo pipefail

# Se placer dans le répertoire du script (racine du projet)
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "${SCRIPT_DIR}"

IMAGE_NAME="meteo-bresser"
CONTAINER_NAME="meteo-bresser"
HOST_HTTP_PORT="6584"
HOST_HTTPS_PORT="6585"
DATA_DIR="${SCRIPT_DIR}/src/data"

echo "==> Préparation du répertoire de données persistantes..."
mkdir -p "${DATA_DIR}/history"

# S'assurer que le fichier .htaccess de protection existe dans le volume monté
if [[ ! -f "${DATA_DIR}/.htaccess" ]]; then
    cat > "${DATA_DIR}/.htaccess" <<'EOF'
# Interdire tout accès HTTP direct aux fichiers JSON/JSONL bruts
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>
EOF
fi

echo "==> Construction de l'image Docker '${IMAGE_NAME}'..."
docker build -t "${IMAGE_NAME}" .

if docker ps -a --format '{{.Names}}' | grep -Fxq "${CONTAINER_NAME}"; then
    echo "==> Arrêt et suppression de l'ancien conteneur '${CONTAINER_NAME}'..."
    docker rm -f "${CONTAINER_NAME}" >/dev/null
fi

echo "==> Démarrage du conteneur '${CONTAINER_NAME}' (HTTP : ${HOST_HTTP_PORT}, HTTPS Bresser : ${HOST_HTTPS_PORT})..."
docker run -d \
    --name "${CONTAINER_NAME}" \
    --restart unless-stopped \
    -p "${HOST_HTTP_PORT}:80" \
    -p "${HOST_HTTPS_PORT}:443" \
    -v "${DATA_DIR}:/var/www/html/data" \
    "${IMAGE_NAME}" >/dev/null

# Garantir les droits d'écriture à l'utilisateur Apache (www-data) sur le volume monté
# sans rendre exécutable .htaccess (évite tout conflit lors d'un futur git pull)
docker exec "${CONTAINER_NAME}" chown -R www-data:www-data /var/www/html/data
docker exec "${CONTAINER_NAME}" sh -c 'find /var/www/html/data -type d -exec chmod 775 {} + && find /var/www/html/data -type f -exec chmod 664 {} +'

# Détection indicative de l'IP locale du serveur
LOCAL_IP="$(hostname -I 2>/dev/null | awk '{print $1}' || true)"
DISPLAY_HOST="${LOCAL_IP:-IP_DU_SERVEUR}"

echo "==> Serveur météo Bresser démarré avec succès !"
echo "    Dashboard Web (HTTP)              : http://${DISPLAY_HOST}:${HOST_HTTP_PORT}/"
echo "    Champ URL dans WSLink (HTTPS SSL) : ${DISPLAY_HOST}:${HOST_HTTPS_PORT}"
echo "    Champ URL alternatif (HTTP)       : ${DISPLAY_HOST}:${HOST_HTTP_PORT}"

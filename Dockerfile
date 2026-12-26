FROM php:8.3-apache

# S'assurer qu'openssl et sqlite3 sont présents dans l'image
RUN apt-get update \
    && apt-get install -y --no-install-recommends openssl sqlite3 \
    && rm -rf /var/lib/apt/lists/*

# Activation des modules Apache requis (rewrite, headers et ssl pour les stations Bresser WSLink HTTPS)
RUN a2enmod rewrite headers ssl

# Autoriser la prise en compte des fichiers .htaccess (notamment src/data/.htaccess)
RUN sed -ri 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# Génération d'un certificat RSA 2048 auto-signé (les stations Bresser WSLink exigent SSL/TLS mais ne vérifient pas la CA)
RUN mkdir -p /etc/apache2/ssl \
    && openssl req -x509 -nodes -newkey rsa:2048 -days 3650 \
        -keyout /etc/apache2/ssl/meteo.key \
        -out /etc/apache2/ssl/meteo.crt \
        -subj "/CN=meteo-bresser" \
    && chmod 600 /etc/apache2/ssl/meteo.key

# VirtualHost HTTPS (:443 -> exposé sur le port hôte 6585) incluant les suites RSA AES-CBC (@SECLEVEL=1)
# indispensables aux puces Wi-Fi Bresser (ex: Bresser 7-en-1 / 7003700) qui échouent sinon au handshake TLS.
RUN cat > /etc/apache2/sites-available/meteo-ssl.conf <<'EOF'
<VirtualHost *:443>
    DocumentRoot /var/www/html
    SSLEngine on
    SSLCertificateFile /etc/apache2/ssl/meteo.crt
    SSLCertificateKeyFile /etc/apache2/ssl/meteo.key
    SSLProtocol all -SSLv3
    SSLCipherSuite ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:DHE-RSA-AES128-GCM-SHA256:DHE-RSA-AES256-GCM-SHA384:AES256-SHA256:AES128-SHA256:AES256-SHA:AES128-SHA:@SECLEVEL=1
    SSLHonorCipherOrder on
</VirtualHost>
EOF
RUN a2ensite meteo-ssl

# Router automatiquement les chemins standards Bresser / WSLink et l'alias propre /api/live pour les applications locales
RUN printf 'AliasMatch "(^|/)(weatherstation/updateweatherstation|data/upload)\\.php$" "/var/www/html/api/meteo.php"\nAliasMatch "^/api/live/?$" "/var/www/html/api/live.php"\n' \
    > /etc/apache2/conf-available/wslink-compat.conf \
    && a2enconf wslink-compat

# Configuration PHP de production (fuseau Europe/Paris + taille d'upload confortable pour la restauration SQLite)
RUN printf "display_errors = Off\nlog_errors = On\ndate.timezone = Europe/Paris\nexpose_php = Off\nupload_max_filesize = 128M\npost_max_size = 132M\nmemory_limit = 256M\n" \
    > /usr/local/etc/php/conf.d/meteo.ini

# Copie des sources de l'application dans le DocumentRoot Apache
COPY src/ /var/www/html/

# Garantir les droits de lecture Apache même si le serveur hôte utilise un umask restrictif, et droits d'écriture sur data/
RUN chmod -R a+rX /var/www/html \
    && mkdir -p /var/www/html/data \
    && chown -R www-data:www-data /var/www/html/data \
    && chmod 775 /var/www/html/data

EXPOSE 80 443

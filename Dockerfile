FROM php:8.3-apache

# Activation des modules Apache utiles (rewrite et headers)
RUN a2enmod rewrite headers

# Autoriser la prise en compte des fichiers .htaccess (notamment src/data/.htaccess)
RUN sed -ri 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# Configuration PHP de production (aucun affichage d'erreur brut côté client, fuseau Europe/Paris)
RUN printf "display_errors = Off\nlog_errors = On\ndate.timezone = Europe/Paris\nexpose_php = Off\n" \
    > /usr/local/etc/php/conf.d/meteo.ini

# Copie des sources de l'application dans le DocumentRoot Apache
COPY src/ /var/www/html/

# Création de l'arborescence de stockage et attribution des droits à www-data
RUN mkdir -p /var/www/html/data/history \
    && chown -R www-data:www-data /var/www/html/data \
    && chmod -R 775 /var/www/html/data

EXPOSE 80

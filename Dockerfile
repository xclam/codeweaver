FROM webdevops/php-nginx:8.3-alpine

# 1. Variables d'environnement pour Render et l'environnement de Dev
ENV WEB_DOCUMENT_ROOT=/app/public
ENV APP_ENV=local
ENV APP_DEBUG=true

# 2. Installation des outils de dev indispensables (Node.js pour la compilation des assets)
RUN apk add --no-cache nodejs npm

# 3. Activation de Xdebug (optionnel, utile si vous tunnelisez votre port de dev)
RUN apk add --no-cache $PHPIRE_MODULES php83-xdebug \
    && echo "xdebug.mode=debug,develop" >> /opt/docker/etc/php/php.ini

# 4. Récupération de Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /app

# 5. Copie du code avec les droits de l'utilisateur non-root de webdevops
COPY --chown=application:application . .

# 6. Configuration du fichier d'environnement pour Render
# En dev sur Render, on génère souvent un .env temporaire si les variables ne sont pas toutes dans le dashboard
RUN cp -n .env.example .env

# 7. Passage sous l'utilisateur non-privilégié pour installer les dépendances
USER application

# Installation de toutes les dépendances (y compris de dev pour cet environnement)
RUN composer install --no-interaction --no-progress

# Compilation des assets (Vite / Mix) pour l'environnement de dev
RUN npm install && npm run build

# 8. Script de démarrage personnalisé pour Render
# Render a besoin que l'application soit prête à écouter sur le port attribué
USER root
RUN echo '#!/bin/sh\n\
php artisan key:generate --force\n\
php artisan migrate --force\n\
exec /entrypoint\n' > /usr/local/bin/render-entrypoint.sh \
    && chmod +x /usr/local/bin/render-entrypoint.sh

# Render utilise la variable $PORT automatiquement, l'image webdevops écoute nativement sur le port 80/8000
EXPOSE 80

ENTRYPOINT ["/usr/local/bin/render-entrypoint.sh"]
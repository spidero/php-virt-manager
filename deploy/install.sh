#!/bin/sh
# Installs php-virt-manager on Debian/Ubuntu with nginx + php-fpm + websockify.
# Run as root from the repository directory:  sudo deploy/install.sh
# Settings (environment): APP_DIR, HTTP_PORT, HTTPS_PORT, WS_PORT, PHP_VERSION
set -eu

SRC_DIR=$(cd "$(dirname "$0")/.." && pwd)
APP_DIR=${APP_DIR:-/var/www/php-virt-manager}
HTTP_PORT=${HTTP_PORT:-8090}
HTTPS_PORT=${HTTPS_PORT:-8443}
WS_PORT=${WS_PORT:-6080}
APP_USER=www-data
APP_GROUP=libvirt
SSL_DIR=/etc/ssl/php-virt-manager

[ "$(id -u)" -eq 0 ] || { echo "Run as root (sudo)." >&2; exit 1; }

echo "== packages"
apt-get update -q
apt-get install -y -q php-cli
PHP_VERSION=${PHP_VERSION:-$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')}
# the panel needs PHP 8.2 or newer (e.g. Ubuntu 24.04, Debian 13)
php -r 'exit(version_compare($argv[1], "8.2", ">=") ? 0 : 1);' "$PHP_VERSION" \
    || { echo "PHP $PHP_VERSION is too old, php-virt-manager needs PHP 8.2 or newer." >&2; exit 1; }
# php-libvirt-php ships only the ini file, the module is in php<version>-libvirt-php
apt-get install -y -q nginx "php$PHP_VERSION-fpm" php-xml php-mbstring php-sqlite3 php-curl php-ldap \
    php-libvirt-php "php$PHP_VERSION-libvirt-php" libvirt-clients qemu-utils xorriso composer novnc websockify rsync openssl
FPM_SOCK=/run/php/php-virt-manager.sock

echo "== libvirt extension"
if [ -f "/etc/php/$PHP_VERSION/mods-available/libvirt-php.ini" ]; then
    # a manually created libvirt.ini would load the module twice
    [ -f "/etc/php/$PHP_VERSION/mods-available/libvirt.ini" ] && phpdismod -v "$PHP_VERSION" libvirt
    phpenmod -v "$PHP_VERSION" libvirt-php
else
    # older packages ship the module without an ini file
    echo "extension=libvirt-php.so" > "/etc/php/$PHP_VERSION/mods-available/libvirt.ini"
    phpenmod -v "$PHP_VERSION" libvirt
fi
php -m | grep -qx libvirt || { echo "libvirt PHP extension not loaded" >&2; exit 1; }

# libvirt's polkit rule allows members of the libvirt group; polkit checks the
# user's groups, so the php-fpm pool group alone is not enough
getent group "$APP_GROUP" >/dev/null || { echo "Group $APP_GROUP missing - install libvirt first." >&2; exit 1; }
usermod -aG "$APP_GROUP" "$APP_USER"

echo "== application in $APP_DIR"
mkdir -p "$APP_DIR"
rsync -a --delete \
    --exclude .git --exclude .github --exclude vendor --exclude templates_c --exclude cache \
    --exclude configs --exclude data --exclude /assets/css --exclude tests --exclude config.php --exclude '*.md' --exclude docs \
    --include README.md "$SRC_DIR/" "$APP_DIR/"
# version shown in the panel footer: git describe of the checkout (e.g. 2.0.0 or 2.0.0-3-gabc1234)
if git -C "$SRC_DIR" rev-parse HEAD >/dev/null 2>&1; then
    printf '%s %s\n' "$(git -C "$SRC_DIR" describe --tags --always | sed 's/^v//')" "$(git -C "$SRC_DIR" rev-parse HEAD)" > "$APP_DIR/VERSION"
fi
(cd "$APP_DIR" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-progress -q)
mkdir -p "$APP_DIR/templates_c" "$APP_DIR/cache" "$APP_DIR/configs" "$APP_DIR/data/tokens" "$APP_DIR/data/tmp"
chown -R root:root "$APP_DIR"
chown -R "$APP_USER:$APP_GROUP" "$APP_DIR/templates_c" "$APP_DIR/cache" "$APP_DIR/configs" "$APP_DIR/data"
chmod 770 "$APP_DIR/templates_c" "$APP_DIR/cache" "$APP_DIR/configs" "$APP_DIR/data" "$APP_DIR/data/tokens"

if [ ! -f "$APP_DIR/config.php" ]; then
    PASSWORD=$(openssl rand -base64 12)
    HASH=$(php -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$PASSWORD")
    sed -e "s|^\$auth_password_hash = '';|\$auth_password_hash = '$HASH';|" \
        -e "s|^\$console_enabled = false;|\$console_enabled = true;|" \
        "$APP_DIR/config-default.php" > "$APP_DIR/config.php"
    chown "root:$APP_GROUP" "$APP_DIR/config.php"
    chmod 640 "$APP_DIR/config.php"
    echo "   login: admin / $PASSWORD  (change in $APP_DIR/config.php)"
fi

echo "== TLS certificate"
if [ ! -f "$SSL_DIR/cert.pem" ]; then
    mkdir -p "$SSL_DIR"
    openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=$(hostname -f)" \
        -keyout "$SSL_DIR/key.pem" -out "$SSL_DIR/cert.pem" 2>/dev/null
    chmod 600 "$SSL_DIR/key.pem"
    echo "   self-signed certificate created in $SSL_DIR (replace with a real one if needed)"
fi

fill() {
    sed -e "s|@ROOT@|$APP_DIR|g" -e "s|@FPM_SOCK@|$FPM_SOCK|g" -e "s|@NOVNC_DIR@|/usr/share/novnc|g" \
        -e "s|@CERT@|$SSL_DIR/cert.pem|g" -e "s|@KEY@|$SSL_DIR/key.pem|g" \
        -e "s|@HTTP_PORT@|$HTTP_PORT|g" -e "s|@HTTPS_PORT@|$HTTPS_PORT|g" -e "s|@WS_PORT@|$WS_PORT|g" \
        -e "s|@USER@|$APP_USER|g" -e "s|@GROUP@|$APP_GROUP|g" -e "s|@NGINX_USER@|www-data|g" "$1"
}

echo "== php-fpm pool"
fill "$SRC_DIR/deploy/php-fpm-pool.conf.in" > "/etc/php/$PHP_VERSION/fpm/pool.d/php-virt-manager.conf"
systemctl restart "php$PHP_VERSION-fpm"

echo "== websockify service"
fill "$SRC_DIR/deploy/websockify.service.in" > /etc/systemd/system/php-virt-manager-websockify.service
systemctl daemon-reload
systemctl enable --now php-virt-manager-websockify.service
systemctl restart php-virt-manager-websockify.service

echo "== periodic tasks timer"
fill "$SRC_DIR/deploy/cron.service.in" > /etc/systemd/system/php-virt-manager-cron.service
fill "$SRC_DIR/deploy/cron.timer.in" > /etc/systemd/system/php-virt-manager-cron.timer
systemctl daemon-reload
systemctl enable --now php-virt-manager-cron.timer

echo "== nginx"
fill "$SRC_DIR/deploy/nginx.conf.in" > /etc/nginx/sites-available/php-virt-manager
ln -sf /etc/nginx/sites-available/php-virt-manager /etc/nginx/sites-enabled/php-virt-manager
nginx -t
systemctl enable --now nginx
systemctl reload nginx

echo "== done: https://$(hostname -f):$HTTPS_PORT/"

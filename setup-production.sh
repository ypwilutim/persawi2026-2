#!/bin/bash
# ============================================
# PERSawi 2026 - Production Setup Script
# Jalankan di server: bash setup-production.sh
# ============================================

set -e

echo "🚀 Starting PERSawi 2026 Production Setup..."

# Colors
GREEN='\033[0;32m'
RED='\033[0;31m'
YELLOW='\033[1;33m'
NC='\033[0m'

log() { echo -e "${GREEN}[INFO]${NC} $1"; }
warn() { echo -e "${YELLOW}[WARN]${NC} $1"; }
error() { echo -e "${RED}[ERROR]${NC} $1"; exit 1; }

# ============================================
# CONFIG - EDIT SESUAI KEBUTUHAN
# ============================================
PROJECT_PATH="/var/www/persawi"
DB_NAME="persawi_db"
DB_USER="persawi"
DB_PASS="Persawi2026!"
JWT_SECRET="PERSawi_2026_JWT_K3y_8f7a6b5c4d3e2f1a9b8c7d6e5f4a3b2c1d0e9f8a7b6c5d4e3f2a1b0c9d8e7f6"
DOMAIN="persawi.ypwilutim.com"

# ============================================
# 1. CHECK ROOT
# ============================================
if [[ $EUID -ne 0 ]]; then
   error "Jalankan sebagai root: sudo bash setup-production.sh"
fi

log "Setup dimulai untuk $DOMAIN"

# ============================================
# 2. INSTALL DEPENDENCIES
# ============================================
log "Installing PHP-FPM & extensions..."
apt-get update -qq
apt-get install -y -qq php8.3-fpm php8.3-mysql php8.3-curl php8.3-mbstring php8.3-xml php8.3-zip php8.3-gd php8.3-intl

systemctl enable php8.3-fpm
systemctl start php8.3-fpm

# ============================================
# 3. DATABASE SETUP
# ============================================
log "Setting up MariaDB..."

# Check if MySQL root password needed
if mysql -u root -e "SELECT 1" 2>/dev/null; then
    MYSQL_CMD="mysql -u root"
elif mysql -u root -p'' -e "SELECT 1" 2>/dev/null; then
    MYSQL_CMD="mysql -u root -p''"
else
    read -s -p "Enter MySQL root password: " MYSQL_ROOT_PASS
    echo
    MYSQL_CMD="mysql -u root -p$MYSQL_ROOT_PASS"
fi

$MYSQL_CMD << SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL

log "Database created: $DB_NAME"

# ============================================
# 4. RUN MIGRATIONS
# ============================================
log "Running migrations..."
if [[ -f "$PROJECT_PATH/backend/migrations/001_init.sql" ]]; then
    mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" < "$PROJECT_PATH/backend/migrations/001_init.sql"
    log "Migration 001_init.sql done"
else
    warn "Migration file not found at $PROJECT_PATH/backend/migrations/001_init.sql"
fi

if [[ -f "$PROJECT_PATH/backend/migrations/002_pendaftaran_penilaian.sql" ]]; then
    mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" < "$PROJECT_PATH/backend/migrations/002_pendaftaran_penilaian.sql"
    log "Migration 002_pendaftaran_penilaian.sql done"
fi

# ============================================
# 5. ENV CONFIG
# ============================================
log "Creating environment config..."
mkdir -p /etc/persawi
cat > /etc/persawi/backend.env << EOF
DB_HOST=localhost
DB_NAME=$DB_NAME
DB_USER=$DB_USER
DB_PASS=$DB_PASS
DB_PORT=3306
JWT_SECRET=$JWT_SECRET
R2_ACCOUNT_ID=xxx
R2_ACCESS_KEY_ID=xxx
R2_SECRET_ACCESS_KEY=xxx
R2_BUCKET=persawi
R2_PUBLIC_BASE=https://pub-xxx.r2.dev
EOF
chmod 600 /etc/persawi/backend.env
log "Environment config created at /etc/persawi/backend.env"

# ============================================
# 6. UPLOAD FOLDER
# ============================================
log "Setting up upload folder..."
mkdir -p /var/www/persawi/uploads/media
chown -R www-data:www-data /var/www/persawi/uploads
chmod -R 755 /var/www/persawi/uploads
log "Upload folder ready at /var/www/persawi/uploads/media"

# ============================================
# 7. DEPLOY CODE (rsync from current dir if exists)
# ============================================
if [[ -d "/root/persawi-source" ]]; then
    log "Deploying code from /root/persawi-source..."
    rsync -av --delete /root/persawi-source/ "$PROJECT_PATH/"
    chown -R www-data:www-data "$PROJECT_PATH"
elif [[ -d "$HOME/persawi-source" ]]; then
    log "Deploying code from $HOME/persawi-source..."
    rsync -av --delete "$HOME/persawi-source/" "$PROJECT_PATH/"
    chown -R www-data:www-data "$PROJECT_PATH"
else
    warn "Source code not found at /root/persawi-source or \$HOME/persawi-source"
    warn "Copy project manually to $PROJECT_PATH after this script"
fi

# ============================================
# 8. APACHE CONFIG
# ============================================
log "Configuring Apache..."
cat > /etc/apache2/sites-available/persawi.conf << EOF
<VirtualHost *:80>
    ServerName $DOMAIN
    DocumentRoot $PROJECT_PATH
    
    Alias /uploads /var/www/persawi/uploads
    <Directory /var/www/persawi/uploads>
        Options -Indexes
        Require all granted
        <FilesMatch "\.php$">
            Require all denied
        </FilesMatch>
    </Directory>
    
    <Directory $PROJECT_PATH>
        Options Indexes FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    
    <FilesMatch \.php$>
        SetHandler "proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost"
    </FilesMatch>
    
    # Security headers
    Header always set X-Content-Type-Options nosniff
    Header always set X-Frame-Options SAMEORIGIN
    Header always set Referrer-Policy strict-origin-when-cross-origin
    
    ErrorLog \${APACHE_LOG_DIR}/persawi_error.log
    CustomLog \${APACHE_LOG_DIR}/persawi_access.log combined
</VirtualHost>
EOF

a2ensite persawi >/dev/null
a2enmod proxy_fcgi rewrite headers >/dev/null
systemctl reload apache2
log "Apache configured and reloaded"

# ============================================
# 9. FIREWALL (UFW)
# ============================================
log "Configuring firewall..."
ufw allow 80/tcp >/dev/null 2>&1
ufw allow 443/tcp >/dev/null 2>&1
ufw allow 22/tcp >/dev/null 2>&1
ufw --force enable >/dev/null 2>&1
log "Firewall configured"

# ============================================
# 10. TEST
# ============================================
log "Testing setup..."
sleep 2

# Test API
if curl -s http://localhost/api.php?action=ping | grep -q '"status":"ok"'; then
    log "✅ API responding OK"
else
    warn "⚠️  API test failed - check logs: tail -f /var/log/apache2/persawi_error.log"
fi

# Test DB
if mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" -e "SELECT COUNT(*) as users FROM users;" 2>/dev/null; then
    log "✅ Database connection OK"
else
    warn "⚠️  Database test failed"
fi

# ============================================
# DONE
# ============================================
echo
echo "============================================"
echo -e "${GREEN}✅ SETUP SELESAI${NC}"
echo "============================================"
echo
echo "Next steps:"
echo "1. Point DNS $DOMAIN ke IP server ini (Cloudflare)"
echo "2. Cloudflare SSL/TLS → Full (strict)"
echo "3. Cloudflare → Always Use HTTPS: ON"
echo "4. Test upload di: https://$DOMAIN/media.html"
echo
echo "Logs:"
echo "  - Apache: tail -f /var/log/apache2/persawi_error.log"
echo "  - PHP-FPM: tail -f /var/log/php8.3-fpm.log"
echo
echo "Config files:"
echo "  - Env: /etc/persawi/backend.env"
echo "  - Apache: /etc/apache2/sites-available/persawi.conf"
echo "  - Uploads: /var/www/persawi/uploads/media"
echo
echo "JWT_SECRET (simpan aman):"
echo "  $JWT_SECRET"
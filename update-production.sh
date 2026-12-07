#!/bin/bash
# ============================================
# PERSawi 2026 - Production UPDATE Script (GitHub)
# Jalankan di server: sudo bash update-production.sh
# ============================================

set -e

GREEN='\033[0;32m'
RED='\033[0;31m'
YELLOW='\033[1;33m'
NC='\033[0m'

log() { echo -e "${GREEN}[INFO]${NC} $1"; }
warn() { echo -e "${YELLOW}[WARN]${NC} $1"; }
error() { echo -e "${RED}[ERROR]${NC} $1"; exit 1; }

# ============================================
# CONFIG
# ============================================
PROJECT_PATH="/var/www/persawi"
DB_NAME="persawi_db"
DB_USER="root"
DB_PASS=""
JWT_SECRET="PERSawi_2026_JWT_K3y_8f7a6b5c4d3e2f1a9b8c7d6e5f4a3b2c1d0e9f8a7b6c5d4e3f2a1b0c9d8e7f6"
GITHUB_REPO="https://github.com/ypwilutim/persawi2026-2.git"
GITHUB_BRANCH="main"

# ============================================
# CHECK ROOT
# ============================================
if [[ $EUID -ne 0 ]]; then
   error "Jalankan sebagai root: sudo bash update-production.sh"
fi

log "🔄 Starting PERSawi 2026 UPDATE from GitHub..."

# ============================================
# 1. BACKUP DATABASE
# ============================================
log "Backing up database..."
BACKUP_FILE="/tmp/persawi_backup_$(date +%Y%m%d_%H%M%S).sql"
if mysqldump -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" > "$BACKUP_FILE" 2>/dev/null; then
    log "Backup saved: $BACKUP_FILE"
else
    warn "Backup failed (continuing...)"
fi

# ============================================
# 2. CLONE / PULL LATEST CODE FROM GITHUB
# ============================================
log "Fetching latest code from GitHub..."
if [[ -d "$PROJECT_PATH/.git" ]]; then
    cd "$PROJECT_PATH"
    git fetch origin
    git reset --hard "origin/$GITHUB_BRANCH"
    git clean -fd
    log "Code updated via git pull"
else
    # Fresh clone
    rm -rf "$PROJECT_PATH"
    git clone -b "$GITHUB_BRANCH" "$GITHUB_REPO" "$PROJECT_PATH"
    log "Code cloned from GitHub"
fi

chown -R www-data:www-data "$PROJECT_PATH"

# ============================================
# 3. RUN NEW MIGRATIONS (if any)
# ============================================
log "Checking for new migrations..."
for migration in "$PROJECT_PATH/backend/migrations/"*.sql; do
    if [[ -f "$migration" ]]; then
        filename=$(basename "$migration")
        mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" -e "
            CREATE TABLE IF NOT EXISTS \`migrations\` (
                \`filename\` VARCHAR(255) PRIMARY KEY,
                \`applied_at\` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        " 2>/dev/null
        
        applied=$(mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" -se "SELECT 1 FROM migrations WHERE filename='$filename';" 2>/dev/null)
        
        if [[ -z "$applied" ]]; then
            log "Applying migration: $filename"
            mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" < "$migration"
            mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" -e "INSERT INTO migrations (filename) VALUES ('$filename');"
            log "Migration $filename applied"
        else
            log "Migration $filename already applied, skipping"
        fi
    fi
done

# ============================================
# 4. UPDATE ENV CONFIG
# ============================================
log "Updating environment config..."
mkdir -p /etc/persawi
if [[ -f "/etc/persawi/backend.env" ]]; then
    cp /etc/persawi/backend.env /etc/persawi/backend.env.backup.$(date +%Y%m%d_%H%M%S)
    if ! grep -q "JWT_SECRET=" /etc/persawi/backend.env; then
        echo "JWT_SECRET=$JWT_SECRET" >> /etc/persawi/backend.env
        log "JWT_SECRET added"
    fi
else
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
    log "Environment config created"
fi

# ============================================
# 5. ENSURE UPLOAD FOLDER
# ============================================
log "Ensuring upload folder..."
mkdir -p /var/www/persawi/uploads/media
chown -R www-data:www-data /var/www/persawi/uploads
chmod -R 755 /var/www/persawi/uploads

# ============================================
# 6. RESTART SERVICES
# ============================================
log "Restarting services..."
systemctl reload php8.3-fpm 2>/dev/null || systemctl reload php8.2-fpm 2>/dev/null || systemctl reload php-fpm
systemctl reload apache2
log "Services reloaded"

# ============================================
# 7. TEST
# ============================================
log "Testing..."
sleep 2

if curl -s http://localhost/api.php?action=ping | grep -q '"status":"ok"'; then
    log "✅ API responding OK"
else
    warn "⚠️  API test failed - check: tail -f /var/log/apache2/persawi_error.log"
fi

if mysql -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" -e "SELECT 1;" >/dev/null 2>&1; then
    log "✅ Database OK"
else
    warn "⚠️  Database test failed"
fi

# ============================================
# DONE
# ============================================
echo
echo "============================================"
echo -e "${GREEN}✅ UPDATE SELESAI${NC}"
echo "============================================"
echo
echo "Backup: $BACKUP_FILE"
echo "Test upload: https://persawi.ypwilutim.com/media.html"
echo
echo "Rollback jika ada masalah:"
echo "  mysql -u $DB_USER -p$DB_PASS $DB_NAME < $BACKUP_FILE"
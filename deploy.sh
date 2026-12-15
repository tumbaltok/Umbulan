#!/usr/bin/env bash
# ==============================================================================
# ERP META ADHYA TIRTA UMBULAN - UNIVERSAL ONE-CLICK PRODUCTION DEPLOYER
# Dioptimalkan khusus untuk aaPanel, Ubuntu/Debian VPS, dan On-Premise Server
# ==============================================================================
set -e

# 1. Tentukan Direktori Proyek Utama & Environment Dasar
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$APP_DIR"

export HOME="${HOME:-/root}"
export COMPOSER_HOME="${COMPOSER_HOME:-$HOME/.composer}"
export COMPOSER_ALLOW_SUPERUSER=1

export PATH="/www/server/php/85/bin:/www/server/php/84/bin:/www/server/php/83/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:$PATH"
for node_bin in /www/server/nodejs/*/bin; do
    [ -d "$node_bin" ] && export PATH="$node_bin:$PATH"
done

echo "=================================================================="
echo "  🚀 MEMULAI ONE-CLICK DEPLOYMENT: ERP META ADHYA TIRTA UMBULAN   "
echo "  📁 Lokasi Proyek: $APP_DIR                                      "
echo "=================================================================="

# 2. Deteksi Path PHP (Khusus kompatibilitas aaPanel & Linux Standar)
if [ -f "/www/server/php/85/bin/php" ]; then
    PHP_BIN="/www/server/php/85/bin/php"
elif [ -f "/www/server/php/84/bin/php" ]; then
    PHP_BIN="/www/server/php/84/bin/php"
elif [ -f "/www/server/php/83/bin/php" ]; then
    PHP_BIN="/www/server/php/83/bin/php"
elif [ -f "/www/server/php/82/bin/php" ]; then
    PHP_BIN="/www/server/php/82/bin/php"
elif command -v php >/dev/null 2>&1; then
    PHP_BIN="$(command -v php)"
else
    echo "❌ [ERROR] PHP tidak ditemukan di sistem. Harap install PHP 8.3+ terlebih dahulu."
    exit 1
fi
echo "🐘 [PHP] Menggunakan interpreter: $($PHP_BIN -v | head -n 1)"

# 3. Deteksi Path Composer (Auto-install composer.phar jika belum ada)
if command -v composer >/dev/null 2>&1; then
    COMPOSER_CMD="composer"
elif [ -f "/www/server/php/85/bin/composer" ]; then
    COMPOSER_CMD="$PHP_BIN /www/server/php/85/bin/composer"
elif [ -f "/www/server/php/84/bin/composer" ]; then
    COMPOSER_CMD="$PHP_BIN /www/server/php/84/bin/composer"
elif [ -f "/www/server/php/83/bin/composer" ]; then
    COMPOSER_CMD="$PHP_BIN /www/server/php/83/bin/composer"
elif [ -f "$APP_DIR/composer.phar" ]; then
    COMPOSER_CMD="$PHP_BIN $APP_DIR/composer.phar"
else
    echo "📥 [COMPOSER] Mengunduh composer.phar dengan verifikasi SHA-384..."
    EXPECTED_CHECKSUM="$($PHP_BIN -r 'copy("https://composer.github.io/installer.sig", "php://stdout");')"
    $PHP_BIN -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
    ACTUAL_CHECKSUM="$($PHP_BIN -r "echo hash_file('sha384', 'composer-setup.php');")"
    if [ "$EXPECTED_CHECKSUM" != "$ACTUAL_CHECKSUM" ]; then
        echo "❌ [ERROR] Verifikasi checksum installer Composer gagal!"
        rm -f composer-setup.php
        exit 1
    fi
    $PHP_BIN composer-setup.php --quiet
    rm -f composer-setup.php
    COMPOSER_CMD="$PHP_BIN $APP_DIR/composer.phar"
fi

# 4. Deteksi / Inisialisasi File Lingkungan (.env) & APP_KEY
if [ ! -f "$APP_DIR/.env" ]; then
    echo "📝 [ENV] File .env belum ditemukan. Menginisialisasi otomatis dari .env.example..."
    cp "$APP_DIR/.env.example" "$APP_DIR/.env"

    # Jika terminal interaktif (dijalankan langsung di terminal/SSH), tawarkan konfigurasi DB langsung
    if [ -t 0 ]; then
        echo ""
        echo "------------------------------------------------------------------"
        echo "  🛠️  SETUP DATABASE CEPAT (Tekan ENTER untuk lewati / edit manual nanti)"
        echo "------------------------------------------------------------------"
        read -p "  👉 Nama Database MySQL di aaPanel : " INPUT_DB_NAME
        read -p "  👉 Username Database MySQL         : " INPUT_DB_USER
        read -sp "  👉 Password Database MySQL         : " INPUT_DB_PASS
        echo ""
        
        if [ -n "$INPUT_DB_NAME" ]; then
            sed -i "s/^DB_DATABASE=.*/DB_DATABASE=$INPUT_DB_NAME/" "$APP_DIR/.env"
        fi
        if [ -n "$INPUT_DB_USER" ]; then
            sed -i "s/^DB_USERNAME=.*/DB_USERNAME=$INPUT_DB_USER/" "$APP_DIR/.env"
        fi
        if [ -n "$INPUT_DB_PASS" ]; then
            ESCAPED_PASS=$(printf '%s\n' "$INPUT_DB_PASS" | sed -e 's/[\/&]/\\&/g')
            sed -i "s/^DB_PASSWORD=.*/DB_PASSWORD=$ESCAPED_PASS/" "$APP_DIR/.env"
        fi
        echo "  ✅ Kredensial database berhasil disimpan ke file .env"
        echo "------------------------------------------------------------------"
    else
        echo "⚠️ [PENTING] File .env telah dibuat dari template. Sesuaikan kredensial DB di file .env."
    fi
fi

# 5. Trap Handler: Jamin aplikasi kembali ONLINE jika terjadi error saat proses deploy
cleanup() {
    EXIT_CODE=$?
    if [ $EXIT_CODE -ne 0 ]; then
        echo ""
        echo "❌ [DEPLOY ERROR] Terjadi kegagalan pada status code $EXIT_CODE!"
        echo "🔄 Memastikan status aplikasi kembali ONLINE..."
        if [ -d "$APP_DIR/vendor" ]; then
            $PHP_BIN artisan up 2>/dev/null || true
        fi
    fi
}
trap cleanup EXIT ERR

# 6. Mode Pemeliharaan (Maintenance Mode)
# Hanya aktifkan jika vendor sudah tersedia (bukan clone pertama kali)
IS_BOOTABLE=false
if [ -d "$APP_DIR/vendor" ] && [ -f "$APP_DIR/vendor/autoload.php" ]; then
    IS_BOOTABLE=true
    BYPASS_SECRET=$(openssl rand -hex 16 2>/dev/null || echo "umbulan_maint_$(date +%s)")
    echo "🔒 [1/11] Mengaktifkan Mode Pemeliharaan Sementara..."
    echo "🔑 Bypass Token: $BYPASS_SECRET"
    $PHP_BIN artisan down --render="errors::503" --secret="$BYPASS_SECRET" 2>/dev/null || true
else
    echo "✨ [1/11] Inisialisasi awal instalasi (mode pemeliharaan dilewati)..."
fi

# 7. Tarik Pembaruan Kode Terbaru dari Git (jika repository git terkonfigurasi)
if [ -d "$APP_DIR/.git" ]; then
    echo "📥 [2/11] Memeriksa pembaruan kode Git..."
    if ! git config --global --get-all safe.directory 2>/dev/null | grep -Fxq "$APP_DIR"; then
        git config --global --add safe.directory "$APP_DIR" 2>/dev/null || true
    fi
    git checkout -- public/sw.js 2>/dev/null || true
    git pull origin main 2>/dev/null || git pull 2>/dev/null || echo "ℹ️ Git pull dilewati atau sudah versi terbaru."
fi

# 8. Install & Perbarui Dependensi PHP (Composer)
echo "📦 [3/11] Memasang dependensi PHP (Composer)..."
$COMPOSER_CMD install --no-dev --optimize-autoloader --no-interaction

# 9. Pastikan APP_KEY Terbuat
if ! grep -q "^APP_KEY=base64:" "$APP_DIR/.env"; then
    echo "🔑 [4/11] Menghasilkan APP_KEY produksi baru..."
    $PHP_BIN artisan key:generate --force
fi

# 10. Memeriksa & Menginstall Node.js / NPM jika belum ada
if ! command -v npm >/dev/null 2>&1; then
    echo "⚠️ [NPM] Node.js/NPM tidak terdeteksi di PATH sistem."
    echo "ℹ️ Jika menggunakan aaPanel, silakan install 'Node.js Version Manager' di App Store aaPanel."
fi

# 11. Membangun Asset Frontend (Vite & Tailwind CSS)
if command -v npm >/dev/null 2>&1 && [ -f "$APP_DIR/package.json" ]; then
    echo "🎨 [5/11] Membangun asset frontend Vite & Tailwind CSS..."
    npm ci 2>/dev/null || npm install --no-audit --no-fund
    npm run build
fi

# 12. Sistem Notifikasi Internal Web & Antrean Pekerjaan (Queue Worker Laravel)
echo "🔔 [6/11] Notifikasi menggunakan Database Notifications Portal Web & Email..."

# 13. Migrasi Database & Symlink Storage
echo "🗄️ [7/11] Memeriksa koneksi database & menjalankan migrasi..."
if $PHP_BIN artisan migrate:status >/dev/null 2>&1; then
    $PHP_BIN artisan migrate --force
    echo "✅ Database berhasil dimigrasikan."
else
    echo "⚠️ [PERINGATAN] Database belum dapat dihubungi. Pastikan DB_DATABASE, DB_USERNAME, dan DB_PASSWORD pada file .env sudah sesuai dengan database server Anda."
fi

echo "🔗 [8/11] Memastikan Symlink Storage Aktif..."
$PHP_BIN artisan storage:link 2>/dev/null || true

# Pastikan permission dan kepemilikan storage/cache sebelum menjalankan worker
mkdir -p "$APP_DIR/storage/logs" "$APP_DIR/storage/app/private" "$APP_DIR/bootstrap/cache"
$PHP_BIN artisan webpush:vapid >/dev/null 2>&1 || true
chmod -R 775 "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" 2>/dev/null || true

WORKER_USER="$(id -un)"
if id "www" >/dev/null 2>&1; then
    WORKER_USER="www"
    chown -R www:www "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" 2>/dev/null || true
elif id "www-data" >/dev/null 2>&1; then
    WORKER_USER="www-data"
    chown -R www-data:www-data "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" 2>/dev/null || true
fi

# 14. Menjalankan Background Queue Worker (Supervisor / PM2)
echo "⚙️ [9/11] Mengonfigurasi Laravel Queue Worker..."
WORKER_STARTED=false

# Jika PM2 sudah mengelola umbulan-worker, cukup restart via PM2
if command -v pm2 >/dev/null 2>&1 && pm2 describe umbulan-worker >/dev/null 2>&1; then
    pm2 restart umbulan-worker
    pm2 save 2>/dev/null || true
    echo "✅ Queue Worker aktif via PM2 (umbulan-worker)."
    WORKER_STARTED=true
fi

# Jika Supervisor belum ada dan skrip berjalan sebagai root di Ubuntu/Debian, pasang otomatis
if [ "$WORKER_STARTED" = "false" ] && ! command -v supervisorctl >/dev/null 2>&1 && ! command -v pm2 >/dev/null 2>&1; then
    if [ "$(id -u)" -eq 0 ] && command -v apt-get >/dev/null 2>&1; then
        echo "📥 Memasang Supervisor agar Laravel Queue Worker berjalan otomatis..."
        DEBIAN_FRONTEND=noninteractive apt-get update -qq 2>/dev/null || true
        DEBIAN_FRONTEND=noninteractive apt-get install -y -qq supervisor 2>/dev/null || true
    elif command -v npm >/dev/null 2>&1; then
        echo "📥 Memasang PM2 global sebagai fallback Queue Worker..."
        npm install -g pm2 --silent 2>/dev/null || true
    fi
fi

# Konfigurasi & jalankan Supervisor jika tersedia
if [ "$WORKER_STARTED" = "false" ] && command -v supervisorctl >/dev/null 2>&1; then
    if [ "$(id -u)" -eq 0 ]; then
        systemctl enable supervisor >/dev/null 2>&1 || true
        systemctl start supervisor >/dev/null 2>&1 || service supervisor start >/dev/null 2>&1 || true
    fi

    SUPERVISOR_CONF="/etc/supervisor/conf.d/umbulan-worker.conf"
    if [ -w "/etc/supervisor/conf.d" ]; then
        touch "$APP_DIR/storage/logs/queue-worker.log" 2>/dev/null || true
        chown "$WORKER_USER:$WORKER_USER" "$APP_DIR/storage/logs/queue-worker.log" 2>/dev/null || true

        cat > "$SUPERVISOR_CONF" <<EOF
[program:umbulan-worker]
process_name=%(program_name)s_%(process_num)02d
command=$PHP_BIN $APP_DIR/artisan queue:work database --sleep=3 --tries=3 --max-time=3600 --timeout=90
directory=$APP_DIR
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=$WORKER_USER
numprocs=1
redirect_stderr=true
stdout_logfile=$APP_DIR/storage/logs/queue-worker.log
stopwaitsecs=3600
EOF
        supervisorctl reread >/dev/null 2>&1 || true
        supervisorctl update >/dev/null 2>&1 || true
        supervisorctl restart umbulan-worker:* >/dev/null 2>&1 || supervisorctl start umbulan-worker:* >/dev/null 2>&1 || true
        supervisorctl status umbulan-worker:* || true
        echo "✅ Queue Worker aktif via Supervisor ($SUPERVISOR_CONF)."
        WORKER_STARTED=true
    else
        sudo supervisorctl restart umbulan-worker:* 2>/dev/null && WORKER_STARTED=true || true
    fi
fi

# Fallback PM2 jika Supervisor tidak tersedia
if [ "$WORKER_STARTED" = "false" ] && command -v pm2 >/dev/null 2>&1; then
    pm2 start "$APP_DIR/artisan" --name umbulan-worker --interpreter "$PHP_BIN" -- queue:work database --sleep=3 --tries=3 --max-time=3600 --timeout=90
    pm2 save 2>/dev/null || true
    echo "✅ Queue Worker aktif via PM2 (umbulan-worker)."
    WORKER_STARTED=true
fi

if [ "$WORKER_STARTED" = "false" ]; then
    echo "⚠️ [PERINGATAN] Supervisor maupun PM2 tidak ditemukan dan gagal dipasang otomatis. Pasang salah satunya agar antrean Queue berjalan."
fi

# 15. Pemasangan Otomatis Cron Job (Reset Saldo Cuti Haid Bulanan, Reset Saldo Tahunan, Followup Notif)
echo "⏰ [10/11] Mengonfigurasi Crontab Otomatis untuk Laravel Scheduler..."
CRON_CMD="* * * * * cd $APP_DIR && $PHP_BIN artisan schedule:run >> /dev/null 2>&1"
CURRENT_CRON=$(crontab -l 2>/dev/null || true)

if echo "$CURRENT_CRON" | grep -Fq "$APP_DIR"; then
    echo "✅ Crontab Laravel Scheduler sudah aktif."
else
    echo "➕ Mendaftarkan Laravel Scheduler ke Crontab sistem..."
    (echo "$CURRENT_CRON"; echo "$CRON_CMD") | crontab -
    echo "✅ Berhasil mendaftarkan Scheduler (Reset Saldo Bulanan, Tahunan, & Push Notif aktif otomatis)."
fi

# 16. Optimasi Cache & Izin Berkas (File Permissions)
echo "⚡ [11/11] Mengoptimalkan cache sistem & menyesuaikan izin folder..."
$PHP_BIN artisan optimize:clear 2>/dev/null || true
$PHP_BIN artisan optimize 2>/dev/null || true
$PHP_BIN artisan view:cache 2>/dev/null || true

# Atur permission storage dan bootstrap cache
chmod -R 775 "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" 2>/dev/null || true

# Berikan kepemilikan ke user web server (aaPanel: www, Ubuntu: www-data)
if id "www" >/dev/null 2>&1; then
    chown -R www:www "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" 2>/dev/null || true
elif id "www-data" >/dev/null 2>&1; then
    chown -R www-data:www-data "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" 2>/dev/null || true
fi

# Pastikan Queue Worker memuat ulang cache konfigurasi & event listener terbaru
$PHP_BIN artisan queue:restart 2>/dev/null || true

# 17. Kembalikan Aplikasi ke Status Online
$PHP_BIN artisan up 2>/dev/null || true
trap - EXIT ERR

echo ""
echo "=================================================================="
echo "  🎉 ONE-CLICK DEPLOYMENT SELESAI & SISTEM SIAP DIGUNAKAN!        "
echo "=================================================================="
echo "  🌐 Aplikasi Web (PWA)    : ONLINE"
echo "  🔔 Notifikasi Portal Web : AKTIF (Database & Queue Worker)"
echo "  ⚙️ Queue Worker          : AKTIF (Background Service)"
echo "  ⏰ Cron Job Scheduler    : AKTIF (Reset Saldo & Followup Notif)"
echo "  🔗 Storage Symlink       : TERHUBUNG"
echo "------------------------------------------------------------------"
echo "  💡 CATATAN PENTING DI aaPanel:"
echo "     Pastikan di menu Website -> Settings -> Site Directory:"
echo "     'Running directory' diarahkan ke subfolder: /public"
echo "=================================================================="

#!/bin/sh
set -eu
cd /app
[ "${PAYMENTS_PREVIEW:-}" = "true" ] && [ "${DB_DATABASE:-}" = "bookboll_preview" ] || { echo 'Preview database guard refused startup'; exit 1; }
# Workers, HTTP and replacement containers must contend for the same locks.
export CACHE_STORE=database DB_CACHE_CONNECTION=mysql DB_CACHE_LOCK_CONNECTION=mysql
export DB_CACHE_TABLE=cache DB_CACHE_LOCK_TABLE=cache_locks CACHE_PREFIX=bbpv_
export MYSQL_PWD="$DB_PASSWORD"
db() { mariadb --protocol=TCP --host="$DB_HOST" --port="${DB_PORT:-3306}" --user="$DB_USERNAME" --database="$DB_DATABASE" --batch --skip-column-names "$@"; }
attempt=0
until db -e 'SELECT 1' >/dev/null 2>&1; do
    attempt=$((attempt+1)); [ "$attempt" -lt 60 ] || { echo 'Private database unavailable'; exit 1; }
    sleep 2
done
marker=$(db -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='preview_import_marker'")
if [ "$marker" = "0" ]; then
    tables=$(db -e 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')
    [ "$tables" = "0" ] || { echo 'Database has data but no completed-import marker; refusing to overwrite it'; exit 1; }
    echo 'Importing the isolated repository snapshot...'
    db < /opt/bookboll-snapshot.sql
    db -e 'CREATE TABLE preview_import_marker (completed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP); INSERT INTO preview_import_marker VALUES (CURRENT_TIMESTAMP)'
fi
unset MYSQL_PWD
php artisan package:discover --ansi
php artisan migrate --force
php artisan payments:prepare-preview
mkdir -p storage/app/public storage/app/private
php artisan storage:link --force
php artisan config:cache
php /opt/lock-probe.php
php artisan bookings:reconcile-creators --apply
php artisan payments:reconcile-owned-history --apply
php artisan payments:reconcile-retained-deposits --apply
php artisan workspace:sync-media
php artisan payments:reconcile-refund-projections --apply
php artisan payments:warm-report
php artisan payments:release-check --allow-workspace
php artisan preview:verify-wallet-accounting
php artisan preview:verify-bookboll-wallet
php artisan preview:verify-accounting-journal
php artisan preview:verify-accounting-processor
php artisan preview:verify-promotion-funding
php artisan preview:verify-notifications
php artisan preview:verify-venue-transfers
php artisan preview:verify-financial-handovers
php artisan preview:verify-customer-wallets
php artisan preview:rehearse-service-rules
php artisan accounting:shadow-readiness
bash /opt/rehearse.sh || echo "BB26 failed. Review rehearsal results."
php artisan preview:benchmark-transactions --runs=3
chown -R www-data:www-data storage bootstrap/cache
# Keep notification processing independent of checkout deadlines.
su -s /bin/sh www-data -c '
    while :; do
        php artisan notifications:deliver || echo "Notification processing failed"
        sleep 60
    done
' &
# Opted-in payment deadlines need their own minute loop; the reconciliation
# batch below can take longer. Only newly configured timed links are eligible.
su -s /bin/sh www-data -c '
    while :; do
        php artisan bookings:expire-payment-links || echo "Booking payment deadline check failed; inspect application logs"
        php artisan memberships:expire-payment-links || echo "Membership link timeout reconciliation pending; inspect application logs"
        sleep 60
    done
' &
# Exercise only the comeback workflow in this isolated workspace. Its delivery
# job records preview outcomes and cannot send email/WhatsApp. Do not enable
# unrelated production maintenance schedules against the imported data copy.
# Use the same user as PHP-FPM so scheduled jobs cannot create root-owned
# cache/lock directories that prevent dashboard requests from writing later.
su -s /bin/sh www-data -c '
    while :; do
        php artisan send-booking-reminders || echo "Comeback preview check failed; inspect application logs"
        php artisan chat:send-alerts || echo "Chat preview check failed; inspect application logs"
        php artisan payments:sync-processing-costs || echo "Stripe cost reconciliation failed; inspect application logs"
        php artisan payments:sync-customer-refunds || echo "Customer refund reconciliation pending; inspect application logs"
        php artisan memberships:sync-payments || echo "Membership payment reconciliation pending; inspect application logs"
        php artisan venues:activate-business-changes || echo "Scheduled venue transfer needs review; inspect application logs"
        php artisan business-wallets:sync-stripe --limit=200 || echo "Stripe wallet availability refresh pending; inspect application logs"
        php artisan business-wallets:reconcile-system-fees || echo "System fee reconciliation pending; inspect application logs"
        php artisan customer-wallets:reconcile || echo "Customer credit reconciliation pending; inspect application logs"
        php artisan business-wallets:month-end || echo "Monthly wallet request check failed; inspect application logs"
        php artisan business-wallets:sync-wise --limit=10 || echo "Provider Wise status refresh pending; inspect application logs"
        sleep 60
    done
' &
php-fpm -D
exec nginx -g 'daemon off;'

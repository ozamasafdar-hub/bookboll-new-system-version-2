#!/bin/bash
set -euo pipefail
umask 077
cd /app
[[ "$PAYMENTS_PREVIEW" == true && "$BOOKBOLL_WORKSPACE" == true && "$DB_DATABASE" == bookboll_preview ]]
[[ "$RAILWAY_PROJECT_ID" == "b06ae313-6155-4840-8d56-eb85b129dea3" && "$RAILWAY_ENVIRONMENT_ID" == "4e93ebf7-420e-4390-8c47-51cf198e98dd" ]]
[[ "$RAILWAY_SERVICE_NAME" == bookboll-admin && "$RAILWAY_GIT_BRANCH" == codex/payments-railway-preview ]]
[[ "$DB_HOST" == *.railway.internal ]]
state=init
tmp=$(mktemp -d /tmp/bb-rehearse.XXXXXXXX)
sock="$tmp/mysql.sock"
log(){ echo "BB12 $*"; }
finish(){
  if [[ -S "$sock" ]]; then mariadb-admin --no-defaults --socket="$sock" -uroot shutdown >/dev/null 2>&1 || true; fi
  if [[ "$tmp" == /tmp/bb-rehearse.???????? ]]; then rm -rf -- "$tmp"; fi
  log "cleanup stage=$state"
}
trap finish EXIT
log "starting isolated rehearsal"
chown mysql:mysql "$tmp"
mariadb-install-db --no-defaults --user=mysql --datadir="$tmp/data" --skip-test-db >"$tmp/init" 2>&1
mariadbd --no-defaults --user=mysql --skip-networking --skip-log-bin --innodb-buffer-pool-size=64M --innodb-flush-log-at-trx-commit=2 --max-allowed-packet=128M --datadir="$tmp/data" --socket="$sock" --pid-file="$tmp/pid" >"$tmp/server" 2>&1 &
db(){ mariadb --no-defaults --socket="$sock" -uroot --batch --skip-column-names "$@"; }
for i in {1..40}; do db -e "SELECT 1" >/dev/null 2>&1 && break; sleep 1; done
db -e 'CREATE DATABASE bookboll_preview CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
state=clone
MYSQL_PWD="$DB_PASSWORD" mariadb-dump --no-defaults --protocol=tcp -h "$DB_HOST" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" --single-transaction --skip-lock-tables --quick --skip-triggers --no-tablespaces --skip-comments --hex-blob "$DB_DATABASE" 2>"$tmp/dump" | db bookboll_preview 2>"$tmp/import"
export DB_SOCKET="$sock" DB_HOST=127.0.0.1 DB_USERNAME=root DB_PASSWORD='' DB_PORT=1 DB_URL='' APP_CONFIG_CACHE="$tmp/uncached.php" CACHE_STORE=array CACHE_DRIVER=array MAIL_MAILER=array QUEUE_CONNECTION=null SESSION_DRIVER=array LOG_CHANNEL=null
unset MYSQL_PWD
state=validate
php /opt/rehearse.php check
manifest(){
  db bookboll_preview -e "SELECT table_name FROM information_schema.columns WHERE table_schema=database() AND column_name='id' AND table_name REGEXP 'payment|booking|credit|wallet|invoice|loyalty|reward|membership|payout|treasury|refund|ledger' ORDER BY table_name" | while read -r t; do
    [[ "$t" =~ ^[a-zA-Z0-9_]+$ ]]
    echo "$t $(db bookboll_preview -e "SELECT COUNT(*) FROM $t")"
    db bookboll_preview -e "SELECT * FROM $t ORDER BY id" | sha256sum
  done
}
state=migrate
for n in 0 1 2; do
  if [[ $n != 0 ]]; then php artisan migrate --force >"$tmp/migrate" 2>&1; fi
  manifest >"$tmp/manifest$n"
  log "pass=$n migrations=$(db bookboll_preview -e 'SELECT COUNT(*) FROM migrations') tables=$(wc -l <"$tmp/manifest$n") hash=$(sha256sum "$tmp/manifest$n"|cut -d' ' -f1)"
  cmp "$tmp/manifest0" "$tmp/manifest$n" >/dev/null
done
state=exercise
php /opt/rehearse.php exercise 2>"$tmp/err"
state=done

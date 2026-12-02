#!/usr/bin/env bash
# Safe broadcast repair for Mirza installations deployed without Git.
# - moves old stuck campaign to root-only archive (not deleted)
# - fixes admin cancel paths without overwriting other customizations
# - replaces ONLY the blocked sendmessage HTTP cron with a CLI worker
set -Eeuo pipefail
umask 077
APP=/var/www/mirzaprobotconfig
PIN=ee1c08f7c962db1c73d44ac907e2496d7ca5f0d3
URL="https://raw.githubusercontent.com/Awrmanam/mirzabot/$PIN/cronbot/sendmessage_safe_cli.php"
WORK="$(mktemp -d)"
BACKUP="/root/mirza-broadcast-repair-$(date +%Y%m%d-%H%M%S)"
APPLIED=0
COMPLETE=0
CRON_USER=""
rollback() {
  code=$?
  if [[ "$APPLIED" -eq 1 && "$COMPLETE" -ne 1 ]]; then
    echo "Repair interrupted; attempting rollback from $BACKUP" >&2
    if [[ -f "$BACKUP/admin.php" ]]; then cp -p "$BACKUP/admin.php" "$APP/admin.php" || true; fi
    if [[ -f "$BACKUP/users.json" && ! -f "$APP/cronbot/users.json" ]]; then
      mv "$BACKUP/users.json" "$APP/cronbot/users.json" || true
    fi
    if [[ -f "$BACKUP/info" && ! -f "$APP/cronbot/info" ]]; then
      mv "$BACKUP/info" "$APP/cronbot/info" || true
    fi
    if [[ -f "$BACKUP/www-data.crontab" ]]; then
      crontab -u www-data "$BACKUP/www-data.crontab" || true
    fi
    if [[ -n "$CRON_USER" && "$CRON_USER" != www-data &&
          -f "$BACKUP/target.crontab" ]]; then
      crontab -u "$CRON_USER" "$BACKUP/target.crontab" || true
    fi
    rm -f "$APP/cronbot/sendmessage_safe_cli.php"
  fi
  rm -rf "$WORK"
  return "$code"
}
trap rollback EXIT

[[ "$EUID" -eq 0 ]] || { echo "STOP: run as root"; exit 1; }
cd "$APP" || { echo "STOP: wrong Mirza installation path"; exit 1; }
[[ -f admin.php && -f cronbot/sendmessage.php && -d cronbot ]] ||
  { echo "STOP: Mirza source files missing"; exit 1; }
[[ ! -e cronbot/sendmessage_safe_cli.php ]] ||
  { echo "STOP: safe broadcast worker is already installed"; exit 1; }
for cmd in php8.4 curl python3 crontab runuser; do command -v "$cmd" >/dev/null; done

# Run CLI as owner of queue created by the web PHP process, not as root.
CRON_USER=www-data
if [[ -f cronbot/users.json ]]; then
  OWNER=$(stat -c %U cronbot/users.json)
  if [[ "$OWNER" != root && "$OWNER" != UNKNOWN ]] && id "$OWNER" >/dev/null 2>&1; then
    CRON_USER="$OWNER"
  fi
fi
echo "Detected campaign file owner; CLI cron user: $CRON_USER"
if ! runuser -u "$CRON_USER" -- test -w "$APP/cronbot"; then
  echo "STOP: $CRON_USER cannot write in $APP/cronbot."
  echo "Check ownership and PHP-FPM pool user before enabling any sender."
  exit 1
fi

echo "=== Stage additive CLI sender ==="
curl -fsSL --retry 2 --connect-timeout 12 --max-time 90 "$URL" \
  -o "$WORK/sendmessage_safe_cli.php"
php8.4 -l "$WORK/sendmessage_safe_cli.php"

echo "=== Prepare targeted admin cancel-path correction ==="
python3 - "$APP/admin.php" "$WORK/admin.php" <<'PY'
from pathlib import Path
import sys
a, target = map(Path, sys.argv[1:])
raw = a.read_bytes()
nl = b'\r\n' if b'\r\n' in raw else b'\n'
before = (
  b'} elseif ($datain == "cancel_sendmessage") {' + nl +
  b"    file_put_contents('users.json', json_encode(array()));" + nl +
  b"    unlink('cronbot/users.json');" + nl +
  b"    unlink('cronbot/info');"
)
after = (
  b'} elseif ($datain == "cancel_sendmessage") {' + nl +
  b"    // Canonical paths; never write a stray users.json in document root." + nl +
  b"    foreach ([__DIR__ . '/cronbot/users.json', __DIR__ . '/cronbot/info'] as $broadcastFile) {" + nl +
  b"        if (is_file($broadcastFile)) {" + nl +
  b"            @unlink($broadcastFile);" + nl +
  b"        }" + nl +
  b"    }"
)
if raw.count(before) != 1:
    sys.exit('STOP: admin.php cancel handler differs from expected version. No files changed.')
target.write_bytes(raw.replace(before, after, 1))
print('Admin cancellation patch prepared, all unrelated lines preserved.')
PY
php8.4 -l "$WORK/admin.php"

echo "=== Back up campaign and cron tables ==="
mkdir -p "$BACKUP"
chmod 700 "$BACKUP"
cp -p admin.php "$BACKUP/admin.php"
for f in users.json info; do
  if [[ -f "cronbot/$f" ]]; then cp -p "cronbot/$f" "$BACKUP/$f"; fi
done
(crontab -u www-data -l 2>/dev/null || true) > "$BACKUP/www-data.crontab"
if [[ "$CRON_USER" != www-data ]]; then
  (crontab -u "$CRON_USER" -l 2>/dev/null || true) > "$BACKUP/target.crontab"
fi

echo "=== Archive obsolete campaign without sending it ==="
APPLIED=1
for f in users.json info; do
  if [[ -f "cronbot/$f" ]]; then mv "cronbot/$f" "$BACKUP/$f"; fi
done
cp "$WORK/admin.php" "$APP/admin.php"
install -m 0644 "$WORK/sendmessage_safe_cli.php" "$APP/cronbot/sendmessage_safe_cli.php"

LOGDIR=/var/lib/mirza-broadcast
install -d -o "$CRON_USER" -g "$(id -gn "$CRON_USER")" -m 0750 "$LOGDIR"

echo "=== Change only the broadcast cron ==="
# Leave unrelated Cron entries untouched. Remove the old blocked HTTP sender.
grep -v -E 'cronbot/sendmessage\.php|cronbot/sendmessage_safe_cli\.php' \
  "$BACKUP/www-data.crontab" > "$WORK/www-data.crontab" || true
crontab -u www-data "$WORK/www-data.crontab"

if [[ "$CRON_USER" == www-data ]]; then
  cp "$WORK/www-data.crontab" "$WORK/target.crontab"
else
  grep -v -E 'cronbot/sendmessage\.php|cronbot/sendmessage_safe_cli\.php' \
    "$BACKUP/target.crontab" > "$WORK/target.crontab" || true
fi
echo "* * * * * /usr/bin/flock -n $LOGDIR/broadcast.lock /usr/bin/timeout 50s /usr/bin/php8.4 $APP/cronbot/sendmessage_safe_cli.php >> $LOGDIR/worker.log 2>&1" \
  >> "$WORK/target.crontab"
crontab -u "$CRON_USER" "$WORK/target.crontab"

# No active campaign remains; the worker must make no Telegram requests.
runuser -u "$CRON_USER" -- php8.4 "$APP/cronbot/sendmessage_safe_cli.php"

COMPLETE=1
echo "SUCCESS: Broadcast CLI enabled; the old forward campaign was archived, NOT sent."
echo "CRON USER: $CRON_USER"
echo "ARCHIVE: $BACKUP"
echo "LOG: $LOGDIR/worker.log"
echo "No payment, wallet, invoice, customer or panel records were changed."
echo "Now start a NEW, small test broadcast in Mirza admin."

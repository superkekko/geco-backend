#!/usr/bin/env bash
# Esegue i test di sicurezza end-to-end contro un backend locale.
#
# ATTENZIONE: cancella e rigenera i dati del database configurato in .env
# (bin/seed-fake-data.php --yes). Usare SOLO un database di prova.
# Per confermare: GECO_TEST_DB_OK=1 tests/security/run.sh
#
# Requisiti: php, client mysql/mariadb, python3; .env con APP_ENV=development
# e lo schema già caricato (sql/00-fresh-install.sql).
# Variabili opzionali: MYSQL_CMD (default "mysql -uroot geco"), PORT (default 8099).
set -euo pipefail
cd "$(dirname "$0")/../.."

if [ "${GECO_TEST_DB_OK:-}" != "1" ]; then
  echo "Questo script CANCELLA i dati del DB in .env. Se è un DB di prova rilancia con GECO_TEST_DB_OK=1" >&2
  exit 2
fi
export MYSQL_CMD="${MYSQL_CMD:-mysql -uroot geco}"
PORT="${PORT:-8099}"
export GECO_BASE="http://127.0.0.1:${PORT}/api"

php bin/seed-fake-data.php --size=demo --yes >/dev/null
$MYSQL_CMD -e "TRUNCATE login_attempt" 2>/dev/null || true
HASH=$(php -r 'echo password_hash("Demo1234!", PASSWORD_BCRYPT);')
$MYSQL_CMD -e "SET sql_mode=''; DELETE FROM company WHERE id=2; DELETE FROM user WHERE usr_id IN ('admin-b','super','ok1');
  INSERT INTO company (id,name,stato,seats,utente_ins,utente_upd) VALUES (2,'Altra Srl','Attiva',10,'t','t');
  INSERT INTO user (usr_id,name,email,gruppo,company_id,valid,passwd_hash,lang) VALUES
   ('admin-b','Admin B','b@example.test','Admin',2,1,'$HASH','it'),
   ('super','Super','s@example.test','SuperAdmin',0,1,'$HASH','it');"

php -S "127.0.0.1:${PORT}" -t public public/index.php >/tmp/geco-test-server.log 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null || true' EXIT
sleep 2

python3 -I tests/security/test_security.py

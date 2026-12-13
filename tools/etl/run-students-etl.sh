#!/usr/bin/env bash
set -euo pipefail

# Ephemeral MariaDB ETL runner.
# Usage:
#   ETL_DUMP_PATH=/var/tmp/carmel_etl/dump.sql \
#   ./tools/etl/run-students-etl.sh --tenant=carmel --mapping=/path/to/classroom-map.json --report=/tmp/etl-report.json --dry-run

if [ -z "${ETL_DUMP_PATH:-}" ] || [ ! -f "${ETL_DUMP_PATH}" ]; then
  echo "Error: ETL_DUMP_PATH must point to an existing SQL dump file." >&2
  exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
COMPOSE_FILE="${SCRIPT_DIR}/compose.etl.yml"

export ETL_MARIADB_PORT="${ETL_MARIADB_PORT:-3307}"
export ETL_MARIADB_DATABASE="${ETL_MARIADB_DATABASE:-carmel_linx_db}"
export ETL_MARIADB_PASSWORD="${ETL_MARIADB_PASSWORD:-etl_reader_secret}"

cleanup() {
  docker compose -f "${COMPOSE_FILE}" down -v --remove-orphans >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "Starting ephemeral MariaDB container..."
docker compose -f "${COMPOSE_FILE}" up -d --wait

cd "${REPO_ROOT}/backend"
php artisan etl:students \
  --source-host=127.0.0.1 \
  --source-port="${ETL_MARIADB_PORT}" \
  --source-db="${ETL_MARIADB_DATABASE}" \
  --source-user=etl_reader \
  --source-pass="${ETL_MARIADB_PASSWORD}" \
  "$@"

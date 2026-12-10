#!/usr/bin/env bash
# 每日备份 base_med 数据库为 gzip 压缩包，并只保留最新 KEEP 份。
# 数据库连接信息从 Backend/.env 读取（不在此文件硬编码密码）。
set -euo pipefail
umask 077

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BACKEND_DIR="$(dirname "$SCRIPT_DIR")"
ENV_FILE="$BACKEND_DIR/.env"
KEEP=7
MYSQLDUMP="/usr/bin/mysqldump"
LOG="$SCRIPT_DIR/backup.log"

log() { printf '[%s] %s\n' "$(date '+%F %T')" "$*" >> "$LOG"; }

# 防止并发重复执行
exec 9>"$SCRIPT_DIR/.backup.lock"
flock -n 9 || { log "SKIP 已有备份任务在运行"; exit 0; }

env_get() { { grep -E "^${1}=" "$ENV_FILE" || true; } | tail -n1 | cut -d= -f2-; }

DB_HOST="$(env_get DB_HOST)";         DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="$(env_get DB_PORT)";         DB_PORT="${DB_PORT:-3306}"
DB_DATABASE="$(env_get DB_DATABASE)"
DB_USERNAME="$(env_get DB_USERNAME)"
DB_PASSWORD="$(env_get DB_PASSWORD)"

if [[ -z "$DB_DATABASE" || -z "$DB_USERNAME" ]]; then
  log "ERROR 无法从 $ENV_FILE 读取 DB_DATABASE/DB_USERNAME"
  exit 1
fi

TS="$(date '+%Y%m%d_%H%M%S')"
OUT="$SCRIPT_DIR/${DB_DATABASE}_${TS}.sql.gz"
TMP="$OUT.tmp"

export MYSQL_PWD="$DB_PASSWORD"
trap 'rm -f "$TMP"' EXIT

if "$MYSQLDUMP" -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USERNAME" \
      --single-transaction --quick --routines --triggers --events \
      --no-tablespaces --default-character-set=utf8mb4 --set-gtid-purged=OFF \
      "$DB_DATABASE" | gzip -9 > "$TMP"; then
  mv "$TMP" "$OUT"
  chmod 600 "$OUT"
  log "OK $(basename "$OUT") ($(du -h "$OUT" | cut -f1))"
else
  log "ERROR 备份失败：mysqldump/gzip 返回非 0"
  exit 1
fi

# 校验压缩包完整性
if ! gzip -t "$OUT"; then
  log "ERROR 压缩包损坏：$(basename "$OUT")"
  exit 1
fi

# 只保留最新 KEEP 份（文件名含时间戳，倒序即最新在前）
mapfile -t files < <(ls -1 "$SCRIPT_DIR"/"${DB_DATABASE}"_*.sql.gz 2>/dev/null | sort -r)
if (( ${#files[@]} > KEEP )); then
  for f in "${files[@]:KEEP}"; do
    rm -f -- "$f"
    log "PRUNE $(basename "$f")"
  done
fi

log "DONE 当前备份数：$(ls -1 "$SCRIPT_DIR"/"${DB_DATABASE}"_*.sql.gz 2>/dev/null | wc -l)"

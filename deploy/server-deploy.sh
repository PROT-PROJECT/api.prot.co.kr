#!/usr/bin/env bash
# 서버의 cron 이 실행한다. 브랜치에 새 커밋이 있으면 배포한다 (저장소가 public 이라 GitHub 러너를 서버에 두지 않는다)
#   api.prot.co.kr.sh dev|prod             새 커밋이 있으면 배포
#   api.prot.co.kr.sh dev|prod mark        지금 커밋은 배포한 것으로 기록만 (설치할 때)
#   api.prot.co.kr.sh dev|prod rollback <커밋 해시>
set -eo pipefail

NAME=api.prot.co.kr
REQUIRED="Gate API"
ROOT=${ROOT:-/var/www}
STATE=${STATE:-$HOME/prot-deploy}
REPO=${REPO:-https://github.com/PROT-PROJECT/$NAME.git}
TARGET_ENV=$1
ACTION=${2:-deploy}

case "$TARGET_ENV" in
  dev) BRANCH=dev ;;
  prod) BRANCH=main ;;
  *) echo "사용법: $0 dev|prod [mark|rollback]" >&2; exit 1 ;;
esac

# 운영은 그 커밋의 CI(필수 검사)가 모두 성공해야 배포한다
ci_passed() {
  curl -fsS "https://api.github.com/repos/PROT-PROJECT/$NAME/commits/$1/check-runs?per_page=100" |
    REQUIRED="$REQUIRED" python3 -c 'import json,os,sys
runs=json.load(sys.stdin)["check_runs"]
ok=all(any(r["name"]==n and r["conclusion"]=="success" for r in runs) for n in os.environ["REQUIRED"].split())
sys.exit(0 if ok else 1)'
}

if [ "$TARGET_ENV" = prod ]; then HOST=api.prot.co.kr; SHARED_API=api; COMPOSER_FLAGS=--no-dev
else HOST=api.dev.prot.co.kr; SHARED_API=api-dev; COMPOSER_FLAGS=; fi
DIR=$ROOT/$HOST
ENV_FILE=$ROOT/shared/$SHARED_API/.env
PHP=php8.5
QUEUE_PROCESS=queue.$HOST
REVERB_PROCESS=reverb.$HOST

pm2_clean() { env -i HOME="$HOME" PATH="$PATH" pm2 "$@"; }

refresh() {
  composer install $COMPOSER_FLAGS --optimize-autoloader --no-interaction --no-progress
  [ "$1" != migrate ] || "$PHP" artisan migrate --force
  # 애플리케이션 캐시는 배포 때 유지한다
  "$PHP" artisan optimize:clear --except=cache
  "$PHP" artisan optimize
  sudo systemctl reload "$PHP-fpm"
}

deploy() {
  git -C "$DIR" fetch -q --depth=1 "$REPO" "$SHA"
  git -C "$DIR" reset -q --hard FETCH_HEAD
  ln -sfn "$ENV_FILE" "$DIR/.env"
  mkdir -p "$DIR/storage/app/firebase"
  ln -sfn "$ROOT/shared/firebase-credentials.json" "$DIR/storage/app/firebase/firebase-credentials.json"
  cd "$DIR"
  refresh migrate
  if pm2_clean describe "$QUEUE_PROCESS" > /dev/null 2>&1; then
    pm2_clean restart "$QUEUE_PROCESS"
  else
    pm2_clean start ./artisan --name "$QUEUE_PROCESS" --interpreter "$(command -v "$PHP")" --kill-timeout 65000 -- queue:work database --sleep=1 --timeout=60 --max-time=3600
    pm2_clean save
  fi
  if pm2_clean describe "$REVERB_PROCESS" > /dev/null 2>&1; then
    pm2_clean restart "$REVERB_PROCESS"
  else
    pm2_clean start ./artisan --name "$REVERB_PROCESS" --interpreter "$(command -v "$PHP")" -- reverb:start
    pm2_clean save
  fi
  PORT=$(grep -m1 '^REVERB_SERVER_PORT=' "$ENV_FILE" | cut -d= -f2 | tr -d '\r')
  for attempt in $(seq 1 15); do
    if curl -fsS "http://127.0.0.1:$PORT/up" > /dev/null 2>&1; then
      echo "deployed: $(git rev-parse --short HEAD)"; return 0
    fi
    sleep 1
  done
  echo "Reverb 가 127.0.0.1:$PORT 에서 응답하지 않습니다. pm2 logs $REVERB_PROCESS 로 확인합니다" >&2
  exit 1
}

# $1: 되돌릴 커밋 해시. 마이그레이션은 되돌리지 않는다
rollback() {
  case "$1" in *[!0-9a-f]*|"") echo "커밋 해시(전체)를 적어 주세요" >&2; exit 1;; esac
  cd "$DIR"
  git fetch -q --depth=1 "$REPO" "$1"
  git reset -q --hard FETCH_HEAD
  refresh
  pm2_clean restart "$QUEUE_PROCESS"
  pm2_clean restart "$REVERB_PROCESS"
  echo "rolled back to $(git rev-parse --short HEAD). 마이그레이션은 그대로입니다."
}

mkdir -p "$STATE"
MARK=$STATE/$NAME.$TARGET_ENV.sha

if [ "$ACTION" = rollback ]; then rollback "$3"; exit; fi

SHA=$(git ls-remote "$REPO" "refs/heads/$BRANCH" | cut -f1)
[ -n "$SHA" ] || { echo "$BRANCH 커밋을 읽지 못했습니다" >&2; exit 1; }
if [ "$ACTION" = mark ]; then echo "$SHA" > "$MARK"; echo "기록: $TARGET_ENV $SHA"; exit 0; fi
[ "$SHA" != "$(cat "$MARK" 2>/dev/null || true)" ] || exit 0
[ "$TARGET_ENV" != prod ] || ci_passed "$SHA" || exit 0

# 실패한 커밋을 1분마다 다시 배포하지 않게 먼저 기록한다. 다시 하려면 $MARK 를 지운다
echo "$SHA" > "$MARK"
echo "== $(date '+%F %T') $NAME $TARGET_ENV $SHA"
deploy

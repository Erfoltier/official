#!/bin/bash
# 予約システムの新しい版を本番に反映する（Claude Code・Codex・人のだれが反映しても、これだけを使う）。
# 使い方：sudo /srv/reserve/bin/release <コミット> <だれが（claude / codex など）> [一式の .tgz]
#   .tgz を渡さないときは、/srv/reserve/deploy.conf の DEPLOY_BUCKET（S3）から app-<コミット>.tgz を取る
# 1. 予約データの控え（取れなければ反映しない） 2. 展開 3. PHP の構文確認 4. 切り替え 5. 応答の確認
# 戻すとき：sudo /srv/reserve/bin/release <前のコミット>（releases に残っていれば取り直さない）
set -euo pipefail
R=${1:?コミットを指定してください}
[[ "$R" =~ ^[0-9a-f]{7,40}$ ]] || { echo "コミットの形が正しくありません" >&2; exit 2; }
PKG=${3:-}
# 院ごとの値（install.sh が作る）。PUBLIC_URL：予約画面のアドレス、DEPLOY_BUCKET：一式を置く S3（使わないなら空）
DEPLOY_BUCKET=""
PUBLIC_URL=""
[ -f /srv/reserve/deploy.conf ] && . /srv/reserve/deploy.conf
# 古い版を消す（今の版・これから入れる版と、新しい5つは残す。院長 12/10：消さずにためてディスク 20GB があふれた）
prune() {
  local cur keep n=0
  cur=$(basename "$(dirname "$(readlink -f /srv/reserve/app)")")
  for d in $(ls -1td /srv/reserve/releases/*/ 2>/dev/null); do
    d=${d%/}; keep=$(basename "$d")
    if [ "$keep" = "$cur" ] || [ "$keep" = "$R" ]; then continue; fi
    n=$((n + 1))
    [ "$n" -le 5 ] && continue
    rm -rf "$d"
  done
}
prune
/srv/reserve/bin/backup "before-$R"
REL=/srv/reserve/releases/$R
if [ ! -d "$REL/app" ]; then
  TMP=$(mktemp)
  if [ -n "$PKG" ]; then
    cp "$PKG" "$TMP"
  elif [ -n "$DEPLOY_BUCKET" ]; then
    aws s3 cp --quiet "s3://$DEPLOY_BUCKET/app-$R.tgz" "$TMP"
  else
    echo "一式（.tgz）を3つめに指定してください" >&2; rm -f "$TMP"; exit 2
  fi
  mkdir -p "$REL" && tar xzf "$TMP" -C "$REL" && rm -f "$TMP"
  chown -R root:root "$REL"
fi
for f in "$REL"/app/lib/*.php "$REL"/app/api/index.php "$REL"/app/cron/*.php; do php -l "$f" >/dev/null; done
echo "lint ok"
# 画面の部品（/_next/…）が、この置き場所で本当に読めるか（置き場所の指定違い BASE_PATH=/reserve で作ると真っ白になる。11/1 にあった）
MISS=0
for a in $(grep -o '"/[^"]*_next/static/[^"]*\.\(js\|css\)"' "$REL/app/index.html" | tr -d '"' | sort -u); do
  [ -f "$REL/app$a" ] || { echo "画面の部品が見つかりません：$a" >&2; MISS=1; }
done
[ "$MISS" = 0 ] || { echo "一式の作り方が違います（BASE_PATH= で作り直してください）。反映しませんでした" >&2; exit 3; }
echo "assets ok"
ln -sfn "$REL/app" /srv/reserve/app.new && mv -T /srv/reserve/app.new /srv/reserve/app
systemctl reload php-fpm 2>/dev/null || true
echo "$(date -Is) $R ${2:-不明}" >> /srv/reserve/releases/RELEASES.log
readlink -f /srv/reserve/app
sleep 1
[ -n "$PUBLIC_URL" ] && curl -s -o /dev/null -w "health %{http_code}\n" "$PUBLIC_URL/api/v1/health" || true

#!/usr/bin/env bash
set -euo pipefail
umask 077
export LC_ALL=C DOCKER_HOST=unix:///var/run/docker.sock COMPOSE_DISABLE_ENV_FILE=1
unset CDPATH DOCKER_CONTEXT COMPOSE_FILE COMPOSE_ENV_FILES COMPOSE_REMOVE_ORPHANS
fail() { echo "$1" >&2; exit 1; }
[[ $# == 2 && $1 =~ ^(install|update|uninstall)$ ]] || fail 'bash manage.sh install|update|uninstall /srv/facifolio'
action=$1
root=$2
command -v jq >/dev/null || fail '管理操作には jq が必要です。'
FACIFOLIO_GID=$(id -g)
export FACIFOLIO_UID=$EUID FACIFOLIO_GID FACIFOLIO_DATA=$root/data
[[ $EUID != 0 && $FACIFOLIO_GID != 0 && $root =~ ^/[a-zA-Z0-9_./-]+$ && -d $root && -O $root &&
   $(realpath -e "$root") == "$root" && $(stat -c %a "$root") == 700 ]] || fail '非 root 所有者と専用ディレクトリの絶対パス・権限 (700) を確認してください。'
exec 9<"$root"
flock -n 9 || fail '保守処理が実行中です。'
cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
# 信頼できる経路で照合済みの一覧から、今回使う資材の行を必ず照合する。
verify() {
  local sum
  sum=$(sha256sum "$1")
  grep -Fxq "$sum" SHA256SUMS || fail "ハッシュ不一致: $1"
}
verify manage.sh
verify compose.yml
key=$(printf %s "$root" | sha256sum)
project=facifolio-${key:0:24}
compose() { docker compose -p "$project" -f compose.yml "$@"; }
data=$FACIFOLIO_DATA
label="label=com.docker.compose.project=$project"
containers=$(docker ps -aq --no-trunc --filter "$label")
networks=$(docker network ls -q --no-trunc --filter "$label")
if [[ $action == install ]]; then
  first=$(find "$root" -mindepth 1 -print -quit)
  [[ -z $first && -z $containers && -z $networks ]] || fail '既存のファイルまたはプロジェクトがあります。'
else
  # 同名プロジェクトだけでは停止・撤去しない。実際のバインド先を照合する。
  [[ $containers =~ ^[a-f0-9]{64}$ && $networks =~ ^[a-f0-9]{64}$ ]] || fail '対象プロジェクトを特定できません。'
  docker inspect "$containers" | jq -e --arg data "$data" --arg net "$networks" '
    .[0] | .Config.Labels["com.docker.compose.service"] == "web" and
    ([.NetworkSettings.Networks[].NetworkID] == [$net] or .State.Running == false) and
    ([.Mounts[] | select(.Type == "bind") | [.Source, .Destination]] | sort) ==
      (["config", "db", "logs", "storage"] | map([$data + "/" + ., "/state/data/" + .]))' >/dev/null || fail '対象のマウントまたはネットワークが異なります。'
  if [[ $action == uninstall ]]; then
    compose down
    echo "撤去しました。データ・退避・イメージは保持しています: $root"
    exit
  fi
fi

verify image-id.txt
verify facifolio-linux.tar
image=$(compose config --images)
[[ $image =~ ^facifolio:git-[0-9a-f]{40}$ ]] || fail '配布版の指定が不正です。'
matches_image() {
  local id
  id=$(docker image inspect -f '{{.Id}}' "$image") || return 1
  [[ $id =~ ^sha256:[0-9a-f]{64}$ ]] && grep -Fxq "$id" image-id.txt
}
existing=$(docker image ls -q "$image")
if [[ -n $existing ]]; then
  matches_image || fail '同名タグが別のイメージを指しています。'
else
  docker image load -i facifolio-linux.tar
  matches_image || fail '搬入したイメージの ID が異なります。'
fi

console() { compose run --rm --no-deps -T web php /app/bin/console.php "$1"; }
if [[ $action == install ]]; then
  docker run --rm --pull=never --network none --log-driver=none --user "$FACIFOLIO_UID:$FACIFOLIO_GID" \
    -v "$root:/state" "$image" php /app/bin/console.php init /state/data
else
  old=$(docker inspect -f '{{.Config.Image}} {{.Image}}' "$containers")
  compose stop web
  [[ $(docker inspect -f '{{.State.Status}}' "$containers") == exited ]] || fail '停止を確認できません。'
  db=$data/db/facifolio.sqlite
  [[ -d $data && -f $db && -f $data/config/config.json && -d $data/storage && -d $data/logs ]] || fail 'データが不足しています。'
  unsafe=$(find "$data" \( ! -type f ! -type d -o -path "$db-*" \) -print -quit)
  [[ -z $unsafe ]] || fail 'リンク・特殊ファイルまたは SQLite の未処理ファイルがあります。停止状態で確認してください。'
  jq -e '(.sqlite_journal_mode // "DELETE") == "DELETE" and .db_path == "/state/data/db/facifolio.sqlite" and
    .storage_path == "/state/data/storage" and .log_path == "/state/data/logs"' \
    "$data/config/config.json" >/dev/null 2>&1 || fail 'データパスまたは SQLite の設定が既定と異なります。'
  # 空ファイルや別の SQLite DB を新規台帳として移行しない。検査中は DB を書込み不可にする。
  docker run --rm --pull=never --network none --read-only --user "$FACIFOLIO_UID:$FACIFOLIO_GID" \
    --mount "type=bind,src=$data/db,dst=/db,readonly" "$image" php -r '
      $path = "/db/facifolio.sqlite";
      if (file_get_contents($path, false, null, 18, 2) !== chr(1).chr(1)) exit(1);
      $db = new PDO("sqlite:".$path);
      if (!$db->query("SELECT 1 FROM schema_migrations LIMIT 1")->fetchColumn()) exit(1);
    ' >/dev/null 2>&1 || fail '既存 DB のジャーナル形式または移行履歴を確認できません。'
  stage=$(mktemp -d "$root/.partial-XXXXXXXX")
  mkdir "$stage/db"
  cp "$db" "$stage/db/"
  cp -R "$data/config" "$data/storage" "$stage/"
  printf '%s\n' "$old" > "$stage/image.txt"
  backup=$root/backup-$(date -u +%Y%m%dT%H%M%SZ)-${stage##*-}
  mv -T "$stage" "$backup"
  echo "更新前の退避: $backup"
  console migrate
fi
console check
compose up -d --no-build --pull never --force-recreate --wait web
web=$(compose ps -q web)
address=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$web")
[[ -n $address ]] || fail '内部アドレスを確認できません。'
echo "HTTPS 終端からの接続先: $address:8080"

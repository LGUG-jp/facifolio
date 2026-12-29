#!/usr/bin/env bash
# package.mjs が用意した専用の一時領域だけをビルドに使う。
set -euo pipefail
trap 'echo "イメージ検査失敗: image.sh:$LINENO" >&2' ERR
export LC_ALL=C DOCKER_HOST=unix:///var/run/docker.sock COMPOSE_DISABLE_ENV_FILE=1
unset DOCKER_CONTEXT COMPOSE_FILE BUILDX_BUILDER
stage=$1
out=$2
export REVISION=$3 STAGING=$stage/build
[[ $REVISION =~ ^[0-9a-f]{40}$ && -d $stage/iis && -d $out && $EUID != 0 ]]
image=facifolio:git-$REVISION
archive=$out/facifolio-linux.tar
root=$STAGING/rootfs
mkdir -p "$root"
bash scripts/runtime.sh "$root"
cp "$root/usr/share/facifolio/runtime.tsv" "$out/"
mkdir -p "$root/etc/apache2" "$root/tmp" "$root/state/data/"{config,db,storage,logs}
chmod 1777 "$root/tmp"
printf 'www-data:x:33:33:www-data:/app:/nonexistent\n' > "$root/etc/passwd"
printf 'www-data:x:33:\n' > "$root/etc/group"
printf 'text/css css\ntext/javascript js\nimage/svg+xml svg\n' > "$root/etc/apache2/mime.types"
cp deploy/apache.conf "$root/etc/apache2/"
cp deploy/Dockerfile "$STAGING/"
cp -R "$stage/iis" "$root/app"
rm "$root/app/public/web.config"

# 専用のローカルエンジンでのみ実行する。既存タグは差し替えない。
existing=$(docker image ls --quiet "$image")
[[ -z $existing ]] || { echo '同じ版のイメージが既にあります。' >&2; exit 1; }
docker compose -p "facifolio-$REVISION" -f deploy/build.yml build --provenance=false --sbom=false web
docker image save -o "$archive" "$image"
saved=$stage/saved
mkdir "$saved" "$stage/metadata" "$stage/layer"
tar -xf "$archive" -C "$saved"
# 単一構成、単一レイヤーに限定し、削除済みファイルの隠れた層も許さない。
jq '"保存したマニフェスト: \(.manifests | length)"' -r "$saved/index.json"
jq -e '(.manifests | length) == 1' "$saved/index.json" >/dev/null
cp "$saved/index.json" "$stage/index.json"
blob() {
  local digest=$1
  [[ $digest =~ ^sha256:[0-9a-f]{64}$ ]] || return 1
  printf '%s  %s\n' "${digest#sha256:}" "$saved/blobs/sha256/${digest#sha256:}" | sha256sum -c --status || return 1
  printf '%s/blobs/sha256/%s\n' "$saved" "${digest#sha256:}"
}
manifest=$(blob "$(jq -r '.manifests[0].digest' "$saved/index.json")")
jq '"保存したレイヤー: \(.layers | length)"' -r "$manifest"
jq -e '(.layers | length) == 1' "$manifest" >/dev/null
config=$(blob "$(jq -r '.config.digest' "$manifest")")
layer=$(blob "$(jq -r '.layers[0].digest' "$manifest")")
cp "$config" "$stage/metadata/config.json"
cp "$manifest" "$stage/metadata/oci-manifest.json"
cp "$saved/"{index,manifest}.json "$stage/metadata/"
cp "$out/compose.yml" "$stage/metadata/"
jq -e --arg rev "$REVISION" '.architecture == "amd64" and .os == "linux" and
  .config.Labels["org.opencontainers.image.revision"] == $rev and (.rootfs.diff_ids | length) == 1' "$config" >/dev/null
node scripts/check-secrets.mjs dir "$stage/metadata"
tar -xf "$layer" -C "$stage/layer"
test -z "$(find "$stage/layer" ! -type d ! -type f -print -quit)"
diff -qr "$root" "$stage/layer"
node scripts/check-secrets.mjs dir "$stage/layer"
# ZIP とイメージの全共通ファイルを展開後に再照合する。
diff -qr -x web.config "$stage/iis" "$stage/layer/app"
echo 'Docker: 設定・全1レイヤー・ZIPとの共通ファイルを照合'
id=$(docker image inspect -f '{{.Id}}' "$image")
# Engine のイメージストアにより ID はマニフェストまたは設定のダイジェストになる。
printf '%s\n' "$(jq -r '.config.digest' "$manifest")" "$(jq -r '.manifests[0].digest' "$saved/index.json")" > "$out/image-id.txt"
grep -Fxq "$id" "$out/image-id.txt"
docker run --rm --pull=never --network none --read-only "$image" /usr/sbin/apache2 -v
docker run --rm --pull=never --network none --read-only --tmpfs /tmp "$image" /usr/sbin/apache2 -tf /etc/apache2/apache.conf
docker run --rm --pull=never --network none --read-only "$image" php -m
# 搬入先と同じくタグのない状態から manage.sh で読み込み、実際の起動と登録を検査する。
docker image rm "$image" >/dev/null

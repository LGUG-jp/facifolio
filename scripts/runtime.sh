#!/usr/bin/env bash
# Ubuntu 26.04 のランナーに導入済みの資材から、scratch 用の実行環境を切り出す。
set -euo pipefail
export LC_ALL=C PATH=/usr/bin:/usr/sbin
unset LD_LIBRARY_PATH LD_PRELOAD
umask 022

fail() {
  printf 'ランタイムを構成できません: %s\n' "$1" >&2
  exit 1
}

[[ $# == 1 && -d $1 ]] || fail '既存の rootfs 作業ディレクトリを指定してください。'
root=$(realpath -e -- "$1")
[[ $root != / ]] || fail 'ルートディレクトリは指定できません。'
unsafe=$(find "$root" \( -type l -o \( -type f -links +1 \) \) -print -quit)
[[ -z $unsafe ]] || fail '作業領域にリンクがあります。'
# shellcheck source=/dev/null
source /etc/os-release
[[ $ID == ubuntu && $VERSION_ID == 26.04 && $(uname -m) == x86_64 ]] || fail 'Ubuntu 26.04 x86_64 が必要です。'

# 配置先は ELF が要求する名前、由来はリンク解決後の dpkg 登録名で管理する。
declare -A sources kinds modes
add() {
  local src dest=${2} kind=${3} mode=${4:-0644}
  src=$(realpath -e -- "$1")
  [[ -f $src && -s $src && ! -e $root$dest ]] || fail "$dest"
  sources[$dest]=$src
  kinds[$dest]=$kind
  modes[$dest]=$mode
}

add /usr/sbin/apache2 /usr/sbin/apache2 direct 0755
for module in mpm_prefork authz_core dir mime alias actions cgi env headers; do
  file=/usr/lib/apache2/modules/mod_$module.so
  add "$file" "$file" direct
done
add /usr/bin/php8.5 /usr/bin/php direct 0755
add /usr/bin/php-cgi8.5 /usr/bin/php-cgi direct 0755

# ランナーの php.ini や conf.d は読み込まず、組み込みでない必須拡張だけを指定する。
extdir=$(/usr/bin/php8.5 -n -r 'echo ini_get("extension_dir");')
[[ $extdir =~ ^/usr/lib/php/[0-9]+$ ]] || fail 'PHP 拡張の配置先が不明です。'
mkdir -p "$root/etc" "$root/usr/share/facifolio"
set -C
cat > "$root/etc/php.ini" <<'INI'
expose_php = Off
display_errors = Off
display_startup_errors = Off
; 未加工の例外やパスをコンテナログに残さない。
log_errors = Off
cgi.force_redirect = 1
; /db は manage.sh が更新前の DB を読み取り専用で検査する際に使う。
open_basedir = /app:/state:/tmp:/db
disable_functions = exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec
user_ini.filename =
allow_url_fopen = Off
file_uploads = On
upload_max_filesize = 32M
post_max_size = 36M
session.save_handler = files
session.save_path = /tmp
date.timezone = UTC
INI
for ext in pdo pdo_sqlite mbstring fileinfo ctype gd; do
  file=$extdir/$ext.so
  add "$file" "$file" direct
  printf 'extension = %s\n' "$file" >> "$root/etc/php.ini"
done

# ldd は間接依存も列挙する。動的ローダー自体は実行権限が必要。
libraries=$(ldd "${sources[@]}" | awk '
  /=> not found/ { print $0 > "/dev/stderr"; exit 1 }
  $2 == "=>" && $3 ~ /^\// { print $3 }
  $1 ~ /^\// && $2 ~ /^\(/ { print $1 }
' | sort -u)
# ldd がリンク先だけを表示する場合も、ELF のインタープリター名を残す。
loader=/lib64/ld-linux-x86-64.so.2
add "$loader" "$loader" indirect 0755
while read -r file; do
  case $file in
    "$loader"|*/ld-linux-x86-64.so.2) [[ $file -ef $loader ]] || fail "$file" ;;
    /lib/x86_64-linux-gnu/*.so*|/usr/lib/x86_64-linux-gnu/*.so*) add "$file" "$file" indirect ;;
    *) fail "想定外のライブラリ: $file" ;;
  esac
done <<< "$libraries"

for zone in UTC Etc/UTC Asia/Tokyo zone.tab; do
  file=/usr/share/zoneinfo/$zone
  add "$file" "$file" direct
done
for file in /usr/share/common-licenses/*; do
  add "$file" "$file" license
done

# dpkg のファイル検索は一括で行う。copyright の実体が別パッケージに
# 属する場合も、その所有元と通知を一覧に含める。
declare -A owners versions notices
pending=("${sources[@]}")
while (( ${#pending[@]} )); do
  matches=$(dpkg-query -S "${pending[@]}")
  pending=()
  while IFS= read -r match; do
    package=${match%%: /*}
    path=${match#*: }
    [[ $package =~ ^[a-z0-9][a-z0-9+.-]*(:amd64)?$ && $path == /* ]] || fail "$match"
    owners[$path]=$package
    if [[ -v versions[$package] ]]; then continue; fi
    metadata=$(dpkg-query -W -f='${db:Status-Status}\t${Version}\t${source:Package}\t${source:Version}' "$package")
    IFS=$'\t' read -r status version source_name source_version <<< "$metadata"
    [[ $status == installed && -n $version && -n $source_name && -n $source_version ]] || fail "$package"
    versions[$package]=${metadata#*$'\t'}
    notice=/usr/share/doc/${package%%:*}/copyright
    notices[$package]=$notice
    add "$notice" "$notice" license
    pending+=("${sources[$notice]}")
  done <<< "$matches"
done

inventory=$root/usr/share/facifolio/runtime.tsv
printf 'path\tkind\tpackage\tversion\tsource_package\tsource_version\tsource_path\tlicense\tsha256\n' > "$inventory"
paths=$(printf '%s\n' "${!sources[@]}" | sort)
while IFS= read -r dest; do
  src=${sources[$dest]}
  package=${owners[$src]:?所有パッケージが不明です}
  install -D -m "${modes[$dest]}" "$src" "$root$dest"
  digest=$(sha256sum < "$root$dest")
  printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$dest" "${kinds[$dest]}" "$package" \
    "${versions[$package]}" "$src" "${notices[$package]}" "${digest%% *}" >> "$inventory"
done <<< "$paths"

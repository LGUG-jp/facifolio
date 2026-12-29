param([Parameter(Mandatory)][string]$Work)
$ErrorActionPreference = 'Stop'
$php = Split-Path (& php -n -r 'echo PHP_BINARY;')
$cgi = (Get-Item -LiteralPath (Join-Path $php 'php-cgi.exe')).FullName
if ($php -match '[^\x20-\x7e]') { throw 'PHP path must be ASCII.' }
@"
extension_dir = "$php\ext"
extension = mbstring
extension = pdo_sqlite
extension = fileinfo
extension = gd
file_uploads = On
upload_max_filesize = 32M
post_max_size = 36M
cgi.force_redirect = 0
fastcgi.impersonate = 0
expose_php = Off
display_errors = Off
log_errors = Off
user_ini.filename =
"@ | Set-Content -Encoding ascii -LiteralPath (Join-Path $Work 'php.ini')
$cgi

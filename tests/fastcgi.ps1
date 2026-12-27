# インストール済みのひな形から専用設定を作る。端末や利用者のサイト設定は変更しない。
param([Parameter(Mandatory)][string]$Root, [Parameter(Mandatory)][string]$Work, [Parameter(Mandatory)][int]$Port)
$ErrorActionPreference = 'Stop'
$iis = Join-Path $env:ProgramFiles 'IIS Express'
$template = Join-Path $iis 'config\templates\PersonalWebServer\applicationhost.config'
$php = Split-Path (& php -n -r 'echo PHP_BINARY;')
$cgi = (Get-Item (Join-Path $php 'php-cgi.exe')).FullName
$ini = Join-Path $Work 'php.ini'
@"
extension_dir = "$php\ext"
extension = mbstring
extension = pdo_sqlite
extension = fileinfo
cgi.force_redirect = 0
fastcgi.impersonate = 0
expose_php = Off
display_errors = Off
log_errors = Off
user_ini.filename =
"@ | Set-Content -Encoding ascii -Path $ini

$doc = [xml](Get-Content -Raw -LiteralPath $template)
# PHP 専用。ASP.NET の拡張子なし URL ハンドラーにルートの要求を渡さない。
$pools = $doc.SelectSingleNode('/configuration/system.applicationHost/applicationPools')
$pool = $pools.PrependChild($doc.CreateElement('add'))
$pool.SetAttribute('name', 'FaciFolioPool')
$pool.SetAttribute('managedRuntimeVersion', '')
$sites = $doc.SelectSingleNode('/configuration/system.applicationHost/sites')
foreach ($node in $sites.SelectNodes('site')) { [void]$sites.RemoveChild($node) }
$site = $doc.CreateElement('site')
$site.SetAttribute('name', 'FaciFolio')
$site.SetAttribute('id', '1')
$site.InnerXml = '<application path="/" applicationPool="FaciFolioPool"><virtualDirectory path="/" /></application><bindings><binding protocol="http" /></bindings>'
$site.SelectSingleNode('application/virtualDirectory').SetAttribute('physicalPath', $Root)
$site.SelectSingleNode('bindings/binding').SetAttribute('bindingInformation', "127.0.0.1:${Port}:")
$trace = $site.AppendChild($doc.CreateElement('traceFailedRequestsLogging'))
$trace.SetAttribute('enabled', 'true')
$trace.SetAttribute('directory', $Work)
[void]$sites.PrependChild($site)

$web = $doc.SelectSingleNode('/configuration/system.webServer')
$tracing = $web.SelectSingleNode('tracing')
if (!$tracing) { $tracing = $web.AppendChild($doc.CreateElement('tracing')) }
$rules = $tracing.SelectSingleNode('traceFailedRequests')
if (!$rules) { $rules = $tracing.AppendChild($doc.CreateElement('traceFailedRequests')) }
$rules.InnerXml = '<clear/><add path="*"><traceAreas><add provider="WWW Server" areas="RequestNotifications,Module" verbosity="Verbose" /></traceAreas><failureDefinitions statusCodes="404" /></add>'
$fast = $web.SelectSingleNode('fastCgi')
if (!$fast) { $fast = $web.AppendChild($doc.CreateElement('fastCgi')) }
$application = $fast.AppendChild($doc.CreateElement('application'))
$application.SetAttribute('fullPath', $cgi)
$variables = $application.AppendChild($doc.CreateElement('environmentVariables'))
foreach ($pair in (@{ PHPRC = $ini; FACIFOLIO_CONFIG_PATH = $env:FACIFOLIO_CONFIG_PATH }).GetEnumerator()) {
    $variable = $variables.AppendChild($doc.CreateElement('environmentVariable'))
    $variable.SetAttribute('name', $pair.Key)
    $variable.SetAttribute('value', $pair.Value)
}
$handlers = $doc.SelectSingleNode('//system.webServer/handlers')
$handler = $handlers.PrependChild($doc.CreateElement('add'))
$handler.SetAttribute('name', 'FaciFolio-PHP')
$handler.SetAttribute('path', '*.php')
$handler.SetAttribute('verb', 'GET,HEAD,POST')
$handler.SetAttribute('modules', 'FastCgiModule')
$handler.SetAttribute('scriptProcessor', $cgi)
$handler.SetAttribute('resourceType', 'File')
$doc.Save((Join-Path $Work 'applicationhost.config'))
(Get-Item (Join-Path $iis 'iisexpress.exe')).FullName

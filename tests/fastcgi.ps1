# Create an isolated configuration from the installed template without changing machine or user site settings.
param([Parameter(Mandatory)][string]$Root, [Parameter(Mandatory)][string]$Work, [Parameter(Mandatory)][int]$Port)
$ErrorActionPreference = 'Stop'
$iis = Join-Path $env:ProgramFiles 'IIS Express'
$template = Join-Path $iis 'config\templates\PersonalWebServer\applicationhost.config'
$cgi = & "$PSScriptRoot\php-ini.ps1" -Work $Work
$ini = Join-Path $Work 'php.ini'

$doc = [xml](Get-Content -Raw -LiteralPath $template)
# Use a PHP-only pool so the ASP.NET extensionless URL handler does not intercept requests to /.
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
[void]$sites.PrependChild($site)

$web = $doc.SelectSingleNode('/configuration/system.webServer')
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

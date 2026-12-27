#Requires -RunAsAdministrator
# Run only on a trusted, dedicated test machine. No existing site or pool is a target.
$ErrorActionPreference = 'Stop'
Add-Type -Path "$env:windir\System32\inetsrv\Microsoft.Web.Administration.dll"
function Open-Iis { [Microsoft.Web.Administration.ServerManager]::new() }

$name = 'FF' + [guid]::NewGuid().ToString('N').Substring(0, 16)
$work = Join-Path $env:LOCALAPPDATA $name
$public = "$work\app\public"
$ini = "$work\php.ini"
$arguments = '-c "' + $ini + '"'
$poolAdded = $siteAdded = $workCreated = $false

function Grant-PoolAccess($path, $rights) {
    $acl = Get-Acl -LiteralPath $path
    $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new(
        $sid, $rights, 'ContainerInherit,ObjectInherit', 'None', 'Allow'))
    Set-Acl -LiteralPath $path -AclObject $acl
}

function Get-PoolProfile {
    Get-CimInstance Win32_UserProfile -Filter "SID='$($sid.Value)'"
}

function Remove-TestIis {
    $iis = Open-Iis
    try {
        $pool = $iis.ApplicationPools[$name]
        $config = $iis.GetApplicationHostConfiguration()
        $fast = $config.GetSection('system.webServer/fastCgi').GetCollection()
        $entries = @($fast | Where-Object { $_['fullPath'] -eq $cgi -and $_['arguments'] -eq $arguments })
        $uses = @($iis.Sites | ForEach-Object { $_.Applications } | Where-Object ApplicationPoolName -eq $name)
        if (!$pool -or $uses.Count -ne [int]$siteAdded -or $entries.Count -ne [int]$siteAdded) {
            throw "IIS ownership changed: $name. Inspect manually."
        }
        if ($siteAdded) {
            $site = $iis.Sites[$name]
            $app = $site.Applications['/']
            if ($site.Id -ne $siteId -or $site.Applications.Count -ne 1 -or $app.ApplicationPoolName -ne $name -or
                $app.VirtualDirectories['/'].PhysicalPath -ne $public) { throw "Site changed: $name" }
            $fast.Remove($entries[0])
            $config.RemoveLocationPath($name)
            $iis.Sites.Remove($site)
        }
        $workers = @($pool.WorkerProcesses | ForEach-Object { Get-Process -Id $_.ProcessId -ErrorAction SilentlyContinue })
        $iis.ApplicationPools.Remove($pool)
        $iis.CommitChanges()
        foreach ($worker in $workers) {
            if (!$worker.WaitForExit(15000)) { throw "Worker still running: $name" }
        }
    } finally { $iis.Dispose() }

    $iis = Open-Iis
    try {
        $config = $iis.GetApplicationHostConfiguration()
        $fast = $config.GetSection('system.webServer/fastCgi').GetCollection()
        if ($iis.ApplicationPools[$name] -or $iis.Sites[$name] -or $config.GetLocationPaths() -contains $name -or
            @($fast | Where-Object { $_['arguments'] -eq $arguments }).Count) { throw "IIS cleanup incomplete: $name" }
    } finally { $iis.Dispose() }
}

function Remove-TestResidue {
    # Never traverse profiles by name or remove a profile that was present before startup.
    $profile = Get-PoolProfile
    if ($profile) {
        if ($profile.Special -or $profile.Loaded -or $profile.LocalPath -ne $profilePath -or
            (Get-Item -Force -LiteralPath $profilePath).Attributes.HasFlag([IO.FileAttributes]::ReparsePoint)) {
            throw "Profile not safe to remove: $name"
        }
        $profile | Remove-CimInstance
    }
    if ((Get-PoolProfile) -or (Test-Path -LiteralPath $profilePath)) { throw "Profile remains: $name" }
    # IIS can leave an empty per-pool compression directory even without compression.
    if (Test-Path -LiteralPath $cache) {
        if ((Get-Item -Force -LiteralPath $cache).Attributes.HasFlag([IO.FileAttributes]::ReparsePoint)) {
            throw "Unexpected cache link: $name"
        }
        [IO.Directory]::Delete($cache, $false)
    }
}

Write-Host "Local IIS test: $name"
$iis = Open-Iis
try {
    if ((Get-ChildItem Env:FACIFOLIO_*).Count -or $iis.GetRedirectionConfiguration().GetSection('configurationRedirection')['enabled']) {
        throw 'Use a clean environment and local IIS configuration.'
    }
    $config = $iis.GetApplicationHostConfiguration()
    $cacheRoot = [Environment]::ExpandEnvironmentVariables($config.GetSection('system.webServer/httpCompression')['directory'])
    $cache = Join-Path $cacheRoot $name
    $profiles = Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList'
    $profilePath = Join-Path ([Environment]::ExpandEnvironmentVariables($profiles.ProfilesDirectory)) $name
    if ($cacheRoot.TrimEnd('\') -ne "$env:SystemDrive\inetpub\temp\IIS Temporary Compressed Files") {
        throw 'Use the default local IIS compression directory.'
    }
    if ($iis.Sites[$name] -or $iis.ApplicationPools[$name] -or $config.GetLocationPaths() -contains $name -or
        (Test-Path -LiteralPath $cache) -or (Test-Path -LiteralPath $profilePath)) { throw 'Existing test resources.' }

    $null = New-Item -ItemType Directory -Path $work
    $workCreated = $true
    $acl = Get-Acl -LiteralPath $work
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($id in 'S-1-5-18', 'S-1-5-32-544', [Security.Principal.WindowsIdentity]::GetCurrent().User.Value) {
        $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new(
            [Security.Principal.SecurityIdentifier]::new($id), 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow'))
    }
    Set-Acl -LiteralPath $work -AclObject $acl
    node --input-type=module -e "import {extractPackage} from './scripts/iis-package.mjs'; const w=process.argv[1]; extractPackage(w+'/out/app.zip',w+'/app')" $work
    if ($LASTEXITCODE) { throw 'Package extraction failed.' }
    $cgi = & "$PSScriptRoot\php-ini.ps1" -Work $work
    $initial = & php -c $ini "$work\app\bin\console.php" init "$work\data" --local
    if ($LASTEXITCODE -or $initial[-1] -notmatch '^[0-9a-f]+$') { throw 'Initialization failed.' }

    $pool = $iis.ApplicationPools.Add($name)
    $pool.ManagedRuntimeVersion = ''
    $pool.ProcessModel.IdentityType = 'ApplicationPoolIdentity'
    $pool.ProcessModel.LoadUserProfile = $false
    $pool.AutoStart = $true
    $iis.CommitChanges()
    $poolAdded = $true
    $account = [Security.Principal.NTAccount]::new('IIS APPPOOL', $name)
    $wait = [Diagnostics.Stopwatch]::StartNew()
    do {
        try { $sid = $account.Translate([Security.Principal.SecurityIdentifier]); break }
        catch [Security.Principal.IdentityNotMappedException] {
            if ($wait.ElapsedMilliseconds -gt 5000) { throw }
            Start-Sleep -Milliseconds 100
        }
    } while ($true)
    if (!$sid.Value.StartsWith('S-1-5-82-') -or (Get-PoolProfile)) { throw 'Unexpected pool identity.' }
    Grant-PoolAccess $work 'ReadAndExecute'
    foreach ($sub in 'db', 'logs', 'storage') { Grant-PoolAccess "$work\data\$sub" 'Modify' }

    $tcp = [Net.Sockets.TcpListener]::new([ipaddress]::Loopback, 0)
    $tcp.Start()
    try { $port = $tcp.LocalEndpoint.Port } finally { $tcp.Stop() }
    $iis.Dispose()
    $iis = Open-Iis
    $site = $iis.Sites.Add($name, 'http', "127.0.0.1:${port}:", $public)
    $siteId = $site.Id
    $site.Applications['/'].ApplicationPoolName = $name
    $site.LogFile.Enabled = $false
    $config = $iis.GetApplicationHostConfiguration()
    $auth = $config.GetSection('system.webServer/security/authentication/anonymousAuthentication', $name)
    $auth['enabled'] = $true
    $auth['userName'] = ''
    $fast = $config.GetSection('system.webServer/fastCgi').GetCollection()
    $app = $fast.CreateElement('application')
    $app['fullPath'] = $cgi
    $app['arguments'] = $arguments
    $vars = $app.GetCollection('environmentVariables')
    $variable = $vars.CreateElement('environmentVariable')
    $variable['name'] = 'FACIFOLIO_CONFIG_PATH'
    $variable['value'] = "$work\data\config\config.json"
    [void]$vars.Add($variable)
    [void]$fast.Add($app)
    $handlers = $config.GetSection('system.webServer/handlers', $name).GetCollection()
    $handler = $handlers.CreateElement('add')
    $handler['name'] = $name
    $handler['path'] = '*.php'
    $handler['verb'] = 'GET,HEAD,POST'
    $handler['modules'] = 'FastCgiModule'
    $handler['scriptProcessor'] = "$cgi|$arguments"
    $handler['resourceType'] = 'File'
    [void]$handlers.AddAt(0, $handler)
    $iis.CommitChanges()
    $siteAdded = $true
    $previousIni = $env:PHPRC
    $previousBypass = $env:NO_PROXY
    try {
        $env:PHPRC = $ini
        # Node may use the environment proxy even for loopback requests.
        $env:NO_PROXY = '127.0.0.1'
        $initial[-1] | node tests/delivery.mjs iis-local $name $port
        if ($LASTEXITCODE) { throw 'Local IIS test failed.' }
    } finally {
        $env:PHPRC = $previousIni
        $env:NO_PROXY = $previousBypass
    }
} finally {
    $iis.Dispose()
    if ($poolAdded) { Remove-TestIis }
    try {
        if ($siteAdded) { Remove-TestResidue }
    } finally {
        if ($workCreated) {
            # Do not follow junctions in the worker's writable data directories.
            node -e "require('node:fs').rmSync(process.argv[1],{recursive:true,maxRetries:3})" $work
            if ($LASTEXITCODE -or (Test-Path -LiteralPath $work)) { throw "Test data remains: $name" }
        }
    }
    Write-Host "Cleanup complete: $name"
}

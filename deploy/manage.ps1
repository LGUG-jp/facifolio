# Run from a verified distribution. The operator owns IIS, PHP and ACLs.
[CmdletBinding()]
param(
    [Parameter(Mandatory, Position=0)][ValidateSet('install','update','uninstall')][string]$Action,
    [Parameter(Mandatory)][string]$Root,
    [switch]$Offline
)
$ErrorActionPreference = 'Stop'
if ($Action -ne 'install' -and !$Offline) {
    throw 'Stop the dedicated IIS pool and all connections, then confirm with -Offline.'
}

function Assert-PlainPath([string]$Path) {
    $item = Get-Item -Force -LiteralPath $Path
    if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -or $item.LinkType) {
        throw 'Linked paths are not supported.'
    }
}

function Copy-Tree([string]$Source, [string]$Destination) {
    Assert-PlainPath $Source
    [void][IO.Directory]::CreateDirectory($Destination)
    foreach ($entry in [IO.DirectoryInfo]::new($Source).GetFileSystemInfos()) {
        $target = Join-Path $Destination $entry.Name
        if ($entry -is [IO.DirectoryInfo]) {
            Copy-Tree $entry.FullName $target
        } else {
            Assert-PlainPath $entry.FullName
            [IO.File]::Copy($entry.FullName, $target)
        }
    }
}

function Read-Revision([string]$Directory) {
    foreach ($name in 'REVISION','bin','bin\console.php','public','public\index.php') {
        Assert-PlainPath "$Directory\$name"
    }
    $revision = [IO.File]::ReadAllText("$Directory\REVISION")
    if ($revision -cnotmatch '\A[0-9a-f]{40}\z') { throw 'Invalid application revision.' }
    return $revision
}

function Expand-Release([string]$Stage) {
    $zip = "$PSScriptRoot\facifolio-iis.zip"
    $lines = @([IO.File]::ReadAllLines("$PSScriptRoot\SHA256SUMS") -cmatch '^[0-9a-f]{64}  facifolio-iis\.zip$')
    if ($lines.Count -ne 1 -or (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ne $lines[0].Substring(0,64)) {
        throw 'IIS ZIP checksum mismatch.'
    }
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [IO.Compression.ZipFile]::ExtractToDirectory($zip, $Stage)
    $revision = Read-Revision $Stage
    [IO.File]::WriteAllText("$Stage\.facifolio-root", "$Root`n$revision")
    Write-Host "New revision: $revision"
}

function Invoke-Console([string]$Command, [string[]]$Parameters) {
    & $php "$stage\bin\console.php" $Command @Parameters
    if ($LASTEXITCODE -ne 0) { throw "Failed: $Command. Keep IIS offline." }
}

if ($Root -notmatch '\A[A-Za-z]:\\[^:]+\z') { throw 'Use an absolute local directory.' }
$Root = $Root.TrimEnd('\')
if ($Root.Length -lt 4 -or [IO.Path]::GetFullPath($Root) -ne $Root -or [IO.DriveInfo]::new($Root.Substring(0,3)).DriveType -ne 'Fixed') {
    throw 'Use a canonical path on a fixed drive.'
}
for ($dir = [IO.DirectoryInfo]::new($Root); $null -ne $dir; $dir = $dir.Parent) {
    Assert-PlainPath $dir.FullName
}
$app = "$Root\app"
$data = "$Root\data"
$config = "$data\config\config.json"
$db = "$data\db\facifolio.sqlite"
$id = [guid]::NewGuid().ToString('N')
$stage = "$Root\stage-$id"
$previous = $env:FACIFOLIO_CONFIG_PATH
$lock = [IO.FileStream]::new("$Root\.facifolio-lock", [IO.FileMode]::CreateNew,
    [IO.FileAccess]::Write, [IO.FileShare]::None, 1, [IO.FileOptions]::DeleteOnClose)
try {
    if ($Action -eq 'install') {
        if ([IO.Directory]::GetFileSystemEntries($Root).Length -ne 1) { throw 'Install requires an empty root.' }
    } else {
        Assert-PlainPath $app
        Assert-PlainPath "$app\.facifolio-root"
        $old = Read-Revision $app
        if ([IO.File]::ReadAllText("$app\.facifolio-root") -ne "$Root`n$old") { throw 'Wrong installation root or revision.' }
        if ($Action -eq 'uninstall') {
            [IO.Directory]::Move($app, "$Root\removed-$id")
            Write-Host "Application retired to $Root\removed-$id. Data retained at $data."
            return
        }
    }
    foreach ($variable in Get-ChildItem Env:FACIFOLIO_*) {
        if ($variable.Name -ne 'FACIFOLIO_CONFIG_PATH' -or $variable.Value -ne $config) {
            throw 'Remove conflicting FACIFOLIO_ environment settings.'
        }
    }
    $env:FACIFOLIO_CONFIG_PATH = $config
    $php = (Get-Command php.exe -CommandType Application | Select-Object -First 1).Source
    if ($Action -eq 'update') {
        foreach ($path in $data, "$data\config", $config, "$data\logs", "$data\db", $db) { Assert-PlainPath $path }
        if ([IO.Directory]::GetFileSystemEntries("$data\db", 'facifolio.sqlite-*').Length) {
            throw 'SQLite sidecar detected. Check all connections and journal state.'
        }
        # Check the paths with the same JSON decoder as the CLI, without printing secrets.
        $validate = @'
$path = getenv('FACIFOLIO_CONFIG_PATH');
$root = dirname($path, 2);
$c = json_decode(file_get_contents($path), true);
foreach (['db_path'=>'/db/facifolio.sqlite', 'storage_path'=>'/storage', 'log_path'=>'/logs'] as $key=>$suffix) {
    if (strcasecmp(str_replace(chr(92), '/', $c[$key] ?? ''), str_replace(chr(92), '/', $root.$suffix)) !== 0) exit(1);
}
if (($c['sqlite_journal_mode'] ?? 'DELETE') !== 'DELETE') exit(1);
$header = file_get_contents($root.'/db/facifolio.sqlite', false, null, 18, 2);
if ($header !== chr(1).chr(1)) exit(1);
$db = new Pdo\Sqlite('sqlite:'.$root.'/db/facifolio.sqlite', null, null, [
    Pdo\Sqlite::ATTR_OPEN_FLAGS => Pdo\Sqlite::OPEN_READONLY,
]);
if (!$db->query('SELECT 1 FROM schema_migrations LIMIT 1')->fetchColumn()) exit(1);
'@
        & $php -r $validate 2>$null
        if ($LASTEXITCODE -ne 0) { throw 'Unexpected data paths, journal mode or migration history.' }
    }
    Expand-Release $stage
    if ($Action -eq 'install') {
        Invoke-Console init @($data)
    } else {
        $backup = "$Root\backup-$id"
        [void][IO.Directory]::CreateDirectory("$backup\db")
        [IO.File]::Copy($db, "$backup\db\facifolio.sqlite")
        Copy-Tree "$data\config" "$backup\config"
        Copy-Tree "$data\storage" "$backup\storage"
        # No public app during migration. Never restart or restore credentials automatically.
        [IO.Directory]::Move($app, "$backup\app")
        Write-Host "Offline backup ($old): $backup"
        Invoke-Console migrate
    }
    Invoke-Console check
    [IO.Directory]::Move($stage, $app)
    Write-Host "Verify ACLs and IIS before serving $app\public. FACIFOLIO_CONFIG_PATH=$config"
} finally {
    $env:FACIFOLIO_CONFIG_PATH = $previous
    $lock.Dispose()
}

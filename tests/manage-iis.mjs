import assert from 'node:assert/strict'
import { execFileSync, spawnSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import {
  copyFileSync, cpSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, realpathSync, renameSync,
  rmSync, symlinkSync, unlinkSync, writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

// Windows の TEMP は 8.3 形式の場合がある。導入先と設定内の絶対パスを長い名前にそろえる。
const distribution = realpathSync.native(process.argv[2])
const temp = mkdtempSync(join(realpathSync.native(tmpdir()), 'facifolio iis '))
const root = join(temp, 'site')
const app = join(root, 'app')
const data = join(root, 'data')
const config = join(data, 'config', 'config.json')
const db = join(data, 'db', 'facifolio.sqlite')
const zip = 'facifolio-iis.zip'
const ps = ['-NoProfile', '-NonInteractive']
const env = Object.fromEntries(Object.entries(process.env).filter(([name]) => !/^FACIFOLIO_/i.test(name)))
const digest = path => createHash('sha256').update(readFileSync(path)).digest('hex')
const backups = () => readdirSync(root).filter(name => name.startsWith('backup-'))

function manage(action, { source = distribution, target = root, offline = action !== 'install', reject = false, overrides } = {}) {
  const args = [...ps, '-File', join(source, 'manage.ps1'), action, '-Root', target]
  if (offline) args.push('-Offline')
  // Never include init output (including on unexpected success) in test failures.
  const result = spawnSync('powershell.exe', args, {
    cwd: temp, env: { ...env, ...overrides }, stdio: ['ignore', 'ignore', reject ? 'ignore' : 'inherit'],
  })
  if (result.error) throw result.error
  assert.equal(result.status, reject ? 1 : 0, `${action} (${target}, ${source})`)
}

try {
  manage('install', { reject: true })
  assert.equal(existsSync(root), false)
  mkdirSync(root)
  manage('install', { target: 'site', reject: true })
  writeFileSync(join(root, 'existing'), 'keep')
  manage('install', { reject: true })
  assert.equal(readFileSync(join(root, 'existing'), 'utf8'), 'keep')
  unlinkSync(join(root, 'existing'))
  const next = join(temp, 'next')
  mkdirSync(next)
  for (const name of ['manage.ps1', zip, 'SHA256SUMS']) copyFileSync(join(distribution, name), join(next, name))
  // Synthetic upgrade: add a migration to the real ZIP; the original then becomes an incompatible downgrade.
  const revision = 'b'.repeat(40)
  execFileSync('powershell.exe', [...ps, '-Command', `
    $ErrorActionPreference = 'Stop'
    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $archive = [IO.Compression.ZipFile]::Open((Join-Path $pwd '${zip}'), 'Update')
    try {
      $archive.GetEntry('REVISION').Delete()
      $files = @{ 'REVISION' = '${revision}'; 'migrations/9999_delivery.sql' = 'CREATE TABLE delivery_probe (id INTEGER PRIMARY KEY);' }
      foreach ($name in $files.Keys) {
        $writer = [IO.StreamWriter]::new($archive.CreateEntry($name).Open())
        try { $writer.Write($files[$name]) } finally { $writer.Dispose() }
      }
    } finally { $archive.Dispose() }
  `], { cwd: next, env })
  manage('install', { source: next, reject: true })
  assert.deepEqual(readdirSync(root), [])
  writeFileSync(join(next, 'SHA256SUMS'), [zip, 'manage.ps1'].map(name => `${digest(join(next, name))}  ${name}\n`).join(''))

  manage('install')
  const original = readFileSync(join(app, 'REVISION'), 'utf8')
  assert.ok(existsSync(join(app, 'public', 'web.config')))
  execFileSync('php.exe', ['-r', `
    $db = new PDO('sqlite:' . $argv[1]);
    $db->exec("DELETE FROM setup_access");
    $db->exec("INSERT INTO app_settings VALUES (1,'Test',1,1,'test')");
  `, db], { env, stdio: 'ignore' })
  const configHash = digest(config)
  const dbHash = digest(db)
  const attachment = join('storage', 'nested', 'sample.bin')
  mkdirSync(join(data, 'storage', 'nested'))
  writeFileSync(join(data, attachment), 'sample')
  mkdirSync(join(data, 'db', 'sessions'), { recursive: true })
  writeFileSync(join(data, 'db', 'sessions', 'old'), 'old')
  manage('install', { reject: true })
  for (const action of ['update', 'uninstall']) manage(action, { offline: false, reject: true })
  const alias = join(temp, 'alias')
  symlinkSync(root, alias, 'junction')
  manage('uninstall', { target: alias, reject: true })
  unlinkSync(alias)
  manage('update', { reject: true, overrides: { FACIFOLIO_DB_PATH: join(temp, 'other.sqlite') } })
  for (const suffix of ['-wal', '-journal']) {
    writeFileSync(db + suffix, 'pending')
    manage('update', { reject: true })
    unlinkSync(db + suffix)
  }
  renameSync(db, join(temp, 'original.sqlite'))
  writeFileSync(db, '')
  manage('update', { reject: true })
  execFileSync('php.exe', ['-r', ` (new PDO('sqlite:' . $argv[1]))->exec('CREATE TABLE other (id INTEGER)');`, db])
  const unrelated = digest(db)
  manage('update', { reject: true })
  assert.equal(digest(db), unrelated)
  unlinkSync(db)
  renameSync(join(temp, 'original.sqlite'), db)
  assert.deepEqual(backups(), [])
  assert.equal(digest(db), dbHash)
  manage('update', { source: next })
  assert.equal(readFileSync(join(app, 'REVISION'), 'utf8'), revision)
  const [first] = backups()
  const backup = join(root, first)
  assert.equal(readFileSync(join(backup, 'app', 'REVISION'), 'utf8'), original)
  assert.equal(digest(join(backup, 'db', 'facifolio.sqlite')), dbHash)
  assert.equal(digest(join(backup, 'config', 'config.json')), configHash)
  assert.equal(existsSync(join(backup, 'db', 'sessions')), false)
  assert.equal(readFileSync(join(backup, attachment), 'utf8'), 'sample')
  execFileSync('php.exe', ['-r', `
    $db = new PDO('sqlite:' . $argv[1]);
    $db->exec('INSERT INTO delivery_probe VALUES (42)');
  `, db], { env, stdio: 'ignore' })
  const migrated = digest(db)
  manage('update', { reject: true })
  assert.equal(existsSync(app), false)
  const second = backups().find(name => name !== first)
  assert.equal(digest(join(root, second, 'db', 'facifolio.sqlite')), migrated)
  assert.equal(readFileSync(join(root, second, 'app', 'REVISION'), 'utf8'), revision)
  assert.equal(digest(db), migrated)
  assert.equal(digest(config), configHash)
  assert.equal(readFileSync(join(data, attachment), 'utf8'), 'sample')

  const other = join(temp, 'other')
  mkdirSync(other)
  manage('install', { target: other })
  // 同じ旧版を新しい場所に登録し、初期データではなく退避セットを使って保守に戻す。
  const restored = join(other, 'data')
  const otherConfig = join(restored, 'config', 'config.json')
  const paths = JSON.parse(readFileSync(otherConfig))
  renameSync(restored, join(other, 'unused'))
  for (const dir of ['config', 'db', 'storage']) cpSync(join(backup, dir), join(restored, dir), { recursive: true })
  mkdirSync(join(restored, 'logs'))
  const journal = join(data, 'logs/credentials.sqlite')
  const expected = digest(journal)
  copyFileSync(journal, join(restored, 'logs/credentials.sqlite'))
  const settings = JSON.parse(readFileSync(otherConfig))
  for (const key of ['db_path', 'storage_path', 'log_path']) settings[key] = paths[key]
  writeFileSync(otherConfig, JSON.stringify(settings))
  execFileSync('php.exe', [join(other, 'app/bin/console.php'), 'restore-revoke'], {
    env: { ...env, FACIFOLIO_CONFIG_PATH: otherConfig, FACIFOLIO_CREDENTIAL_SHA256: expected }, stdio: 'ignore',
  })
  manage('update', { target: other, source: next })
  assert.equal(readFileSync(join(restored, attachment), 'utf8'), 'sample')
  const otherDb = join(restored, 'db', 'facifolio.sqlite')
  const before = digest(otherDb)
  manage('uninstall', { target: other, source: next })
  assert.equal(existsSync(join(other, 'app')), false)
  const removed = readdirSync(other).find(name => name.startsWith('removed-'))
  assert.equal(readFileSync(join(other, removed, 'REVISION'), 'utf8'), revision)
  assert.equal(digest(otherDb), before)
  assert.equal(digest(db), migrated)
  console.log('manage-iis: 1 件検証')
} finally {
  rmSync(temp, { recursive: true, force: true, maxRetries: 3 })
}

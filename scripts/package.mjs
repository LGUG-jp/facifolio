import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { createReadStream, mkdtempSync, mkdirSync, readdirSync, readFileSync, realpathSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { basename, dirname, isAbsolute, join, relative, resolve } from 'node:path'
import assert from 'node:assert/strict'

// 配布対象の追加は明示的に行う。開発ファイルや実設定をディレクトリごと取り込まない。
const sources = [
  'LICENSE', 'THIRD_PARTY_NOTICES.md', 'bin/console.php', 'bin/recovery.php', 'data-templates/park.json',
  'migrations/0001_auth.sql', 'migrations/0002_parks.sql', 'public/index.php', 'public/web.config',
  'public/assets/app.css', 'public/assets/edit.js', 'public/assets/ledger.js',
  'src/auth.php', 'src/bootstrap.php', 'src/database.php', 'src/parks.php', 'src/setup.php',
  'templates/edit.php', 'templates/form.php', 'templates/page.php', 'templates/parks.php',
].sort()
const git = (...args) => execFileSync('git', args, { encoding: 'utf8' }).trim()
const scan = dir => execFileSync(process.execPath, ['scripts/check-secrets.mjs', 'dir', dir], { stdio: 'inherit' })
async function digest(file) {
  const hash = createHash('sha256')
  for await (const data of createReadStream(file)) hash.update(data)
  return hash.digest('hex')
}

const [, , destination, option] = process.argv
if (!destination || (option && option !== '--zip-only') || process.argv.length > 4) {
  throw Error('node scripts/package.mjs <新規出力ディレクトリ> [--zip-only]')
}
const requested = resolve(destination)
const out = join(realpathSync(dirname(requested)), basename(requested))
const path = relative(realpathSync(process.cwd()), out)
assert.ok(isAbsolute(path) || /^\.\.[/\\]/.test(path), 'リポジトリの外に出力してください')
assert.equal(git('status', '--porcelain'), '', '変更のない対象コミットで生成してください')
const revision = git('rev-parse', 'HEAD')
const entries = git('ls-tree', '-r', revision, '--', 'LICENSE', 'THIRD_PARTY_NOTICES.md',
  'bin', 'data-templates', 'migrations', 'public', 'src', 'templates').split('\n')
const blobs = new Map(entries.map(entry => {
  const match = entry.match(/^100(?:644|755) blob ([a-f0-9]+)\t(.+)$/)
  assert.ok(match, '配布対象に通常ファイル以外が含まれています')
  return [match[2], match[1]]
}))
assert.deepEqual([...blobs.keys()].sort(), sources, '配布対象とコミットの内容が異なります')
mkdirSync(out)
const stage = mkdtempSync(join(tmpdir(), 'facifolio-package-'))
try {
  const zip = join(out, 'facifolio-iis.zip')
  const app = join(stage, 'iis')
  git('archive', '--format=zip', `--output=${zip}`, `--add-virtual-file=REVISION:${revision}`, revision, '--', ...sources)
  mkdirSync(app)
  if (process.platform === 'win32') execFileSync('tar.exe', ['-xf', zip, '-C', app])
  else execFileSync('unzip', ['-q', zip, '-d', app])
  const files = readdirSync(app, { recursive: true, withFileTypes: true }).filter(entry => !entry.isDirectory()).map(entry => {
    assert.ok(entry.isFile(), '展開結果に通常ファイル以外があります')
    return relative(app, join(entry.parentPath, entry.name)).replaceAll('\\', '/')
  }).sort()
  assert.deepEqual(files, [...sources, 'REVISION'].sort())
  assert.equal(readFileSync(join(app, 'REVISION'), 'utf8'), revision)
  const manifest = { revision, iis: { external: ['Windows Server x64', 'IIS/FastCGI', 'PHP 8.5 x64 NTS', 'VC runtime'] }, files: [] }
  for (const name of files) {
    const file = join(app, name)
    if (blobs.has(name)) assert.equal(git('hash-object', '--no-filters', file), blobs.get(name), name)
    manifest.files.push({ path: name, sha256: await digest(file) })
  }
  console.log(`版 ${revision} / IIS ZIP ${files.length} ファイルの内容一致`)
  scan(app)
  execFileSync(process.execPath, ['tests/delivery.mjs', 'zip', app], { stdio: 'inherit' })
  if (!option) {
    const image = `facifolio:git-${revision}`
    const compose = readFileSync('deploy/compose.yml', 'utf8').replace('git-REVISION', `git-${revision}`)
    writeFileSync(join(out, 'compose.yml'), compose)
    execFileSync('bash', ['scripts/image.sh', stage, out, revision], { stdio: 'inherit' })
    const descriptor = JSON.parse(readFileSync(join(stage, 'index.json'), 'utf8')).manifests
    assert.equal(descriptor.length, 1)
    assert.match(descriptor[0].digest, /^sha256:[0-9a-f]{64}$/)
    manifest.docker = { image, digest: descriptor[0].digest, packages: 'runtime.tsv', excluded: ['public/web.config'] }
    console.log(image, manifest.docker.digest)
    execFileSync(process.execPath, ['tests/delivery.mjs', 'docker', out, image], { stdio: 'inherit' })
  }
  writeFileSync(join(out, 'manifest.json'), JSON.stringify(manifest, null, 2) + '\n')
  scan(out)
  const hashes = []
  for (const file of readdirSync(out).sort()) hashes.push(`${await digest(join(out, file))}  ${file}`)
  writeFileSync(join(out, 'SHA256SUMS'), hashes.join('\n') + '\n')
  console.log(hashes.join('\n'))
} finally {
  rmSync(stage, { recursive: true, force: true, maxRetries: 3 })
}

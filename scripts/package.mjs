import { execFileSync } from 'node:child_process'
import { copyFileSync, mkdtempSync, readFileSync, realpathSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { basename, dirname, isAbsolute, join, relative, resolve } from 'node:path'
import assert from 'node:assert/strict'
import { extractPackage } from './iis-package.mjs'
import { digest, writeChecksums } from './offline.mjs'
const scan = dir => execFileSync(process.execPath, ['scripts/check-secrets.mjs', 'dir', dir], { stdio: 'inherit' })

const [, , destination, option] = process.argv
if (!destination || (option && option !== '--zip-only') || process.argv.length > 4) {
  throw Error('node scripts/package.mjs <新規出力ディレクトリ> [--zip-only]')
}
const requested = resolve(destination)
const out = join(realpathSync(dirname(requested)), basename(requested))
const path = relative(realpathSync(process.cwd()), out)
assert.ok(isAbsolute(path) || /^\.\.[/\\]/.test(path), 'リポジトリの外に出力してください')
const stage = mkdtempSync(join(tmpdir(), 'facifolio-package-'))
try {
  const zip = join(out, 'facifolio-iis.zip')
  const app = join(stage, 'iis')
  const { revision, files } = extractPackage(zip, app)
  // ホスト用の保守コマンドは Web アプリやイメージの外に置く。
  copyFileSync('deploy/manage.ps1', join(out, 'manage.ps1'))
  const manifest = { revision, iis: { external: ['Windows Server x64', 'IIS/FastCGI', 'PHP 8.5 x64 NTS', 'VC runtime'] }, files: [] }
  for (const name of files) {
    const file = join(app, name)
    manifest.files.push({ path: name, sha256: await digest(file) })
  }
  scan(app)
  execFileSync(process.execPath, ['tests/delivery.mjs', 'zip', app], { stdio: 'inherit' })
  if (!option) {
    const image = `facifolio:git-${revision}`
    const compose = readFileSync('deploy/compose.yml', 'utf8').replace('git-REVISION', `git-${revision}`)
    writeFileSync(join(out, 'compose.yml'), compose)
    copyFileSync('deploy/manage.sh', join(out, 'manage.sh'))
    execFileSync('bash', ['scripts/image.sh', stage, out, revision], { stdio: 'inherit' })
    const descriptor = JSON.parse(readFileSync(join(stage, 'index.json'), 'utf8')).manifests
    assert.equal(descriptor.length, 1)
    assert.match(descriptor[0].digest, /^sha256:[0-9a-f]{64}$/)
    manifest.docker = { image, digest: descriptor[0].digest, packages: 'runtime.tsv', excluded: ['public/web.config'] }
    console.log(image, manifest.docker.digest)
  }
  writeFileSync(join(out, 'manifest.json'), JSON.stringify(manifest, null, 2) + '\n')
  scan(out)
  const hashes = await writeChecksums(out)
  const test = !option ? 'manage-docker' : process.platform === 'win32' ? 'manage-iis' : null
  if (test) {
    const result = execFileSync(process.execPath, [`tests/${test}.mjs`, out], {
      encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'],
    }).trim()
    assert.equal(result, `${test}: 1 件検証`, '保守操作の検証が完了していません')
    console.log(result)
  }
  console.log(hashes.join('\n'))
} finally {
  rmSync(stage, { recursive: true, force: true, maxRetries: 3 })
}

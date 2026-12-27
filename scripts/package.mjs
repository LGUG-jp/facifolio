import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { createReadStream, mkdtempSync, mkdirSync, readdirSync, readFileSync, realpathSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { basename, dirname, isAbsolute, join, relative, resolve } from 'node:path'
import assert from 'node:assert/strict'
import { extractPackage } from './iis-package.mjs'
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
mkdirSync(out)
const stage = mkdtempSync(join(tmpdir(), 'facifolio-package-'))
try {
  const zip = join(out, 'facifolio-iis.zip')
  const app = join(stage, 'iis')
  const { revision, files } = extractPackage(zip, app)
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

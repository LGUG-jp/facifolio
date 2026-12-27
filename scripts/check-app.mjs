import { execFileSync } from 'node:child_process'
import { readdirSync } from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'

process.chdir(fileURLToPath(new URL('../', import.meta.url)))
const files = ['bin', 'public', 'src', 'templates', 'tests', 'scripts'].flatMap(dir => {
  const paths = readdirSync(dir, { recursive: true }).filter(path => path.endsWith('.php'))
  if (!paths.length) throw Error(`${dir} に検査対象の PHP がありません`)
  return paths.map(path => join(dir, path))
})
for (const file of files) execFileSync('php', ['-l', file])
console.log(`PHP 構文 ${files.length} 件成功`)
execFileSync('php', ['scripts/check-php.php', ...files], { stdio: 'inherit' })
for (const script of ['ledger', 'edit', 'equipment', 'equipment-type', 'fields']) {
  execFileSync(process.execPath, ['--check', `public/assets/${script}.js`], { stdio: 'inherit' })
}
for (const [command, script, group, minimum] of [
  ['php', 'tests/database.php', 'database', 46],
  [process.execPath, 'tests/registration.mjs', 'registration', 67],
  [process.execPath, 'tests/edit.mjs', 'edit', 38],
  [process.execPath, 'tests/equipment.mjs', 'equipment', 53],
  [process.execPath, 'tests/equipment-types.mjs', 'equipment-types', 35],
  [process.execPath, 'tests/master-settings.mjs', 'master-settings', 50],
  [process.execPath, 'tests/fields.mjs', 'fields', 47],
  [process.execPath, 'tests/sharing.mjs', 'sharing', 31],
  [process.execPath, 'tests/recovery.mjs', 'recovery', 15],
]) {
  const result = execFileSync(command, [script], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] })
  const count = result.trim().match(new RegExp(`^${group}: (\\d+) 件検証$`))?.[1]
  if (!count || Number(count) < minimum) throw Error(`${group} の検証件数が不足しています`)
  console.log(result.trim())
}

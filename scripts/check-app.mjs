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
for (const script of ['domain-settings', 'park-csv', 'ledger', 'edit', 'equipment', 'equipment-batch', 'equipment-type', 'fields', 'inspections', 'work-log', 'work-history', 'repairs']) {
  execFileSync(process.execPath, ['--check', `public/assets/${script}.js`], { stdio: 'inherit' })
}
for (const [command, script, group, minimum] of [
  ['php', 'tests/database.php', 'database', 71],
  ['php', 'tests/csv-ledger.php', 'csv-ledger', 18],
  [process.execPath, 'tests/park-csv.mjs', 'park-csv', 57],
  [process.execPath, 'tests/ledger.mjs', 'ledger', 82],
  [process.execPath, 'tests/registration.mjs', 'registration', 69],
  [process.execPath, 'tests/domains.mjs', 'domains', 100],
  [process.execPath, 'tests/edit.mjs', 'edit', 38],
  [process.execPath, 'tests/equipment.mjs', 'equipment', 76],
  [process.execPath, 'tests/equipment-batch.mjs', 'equipment-batch', 54],
  [process.execPath, 'tests/equipment-types.mjs', 'equipment-types', 36],
  [process.execPath, 'tests/master-settings.mjs', 'master-settings', 71],
  [process.execPath, 'tests/fields.mjs', 'fields', 60],
  [process.execPath, 'tests/sharing.mjs', 'sharing', 42],
  [process.execPath, 'tests/inspections.mjs', 'inspections', 98],
  [process.execPath, 'tests/inspection-table.mjs', 'inspection-table', 23],
  [process.execPath, 'tests/work-log.mjs', 'work-log', 156],
  ['php', 'tests/repair-migration.php', 'repair-migration', 8],
  ['php', 'tests/utility-month.php', 'utility-month', 27],
  [process.execPath, 'tests/repair-grants.mjs', 'repair-grants', 19],
  [process.execPath, 'tests/repairs.mjs', 'repairs', 86],
  [process.execPath, 'tests/repair-form.mjs', 'repair-form', 20],
  [process.execPath, 'tests/recovery.mjs', 'recovery', 21],
]) {
  const result = execFileSync(command, [script], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] })
  const count = result.trim().match(new RegExp(`^${group}: (\\d+) 件検証$`))?.[1]
  if (!count || Number(count) < minimum) throw Error(`${group} の検証件数が不足しています`)
  console.log(result.trim())
}

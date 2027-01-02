import { execFile, execFileSync } from 'node:child_process'
import { availableParallelism } from 'node:os'
import { promisify } from 'node:util'
import { readdirSync } from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { checkPublicJs } from './check-public-js.mjs'

process.chdir(fileURLToPath(new URL('../', import.meta.url)))
execFileSync('php', ['-r', `
  if (PHP_VERSION_ID < 80400) {
    fwrite(STDERR, "PHP 8.4 以上が必要です。現在の版: " . PHP_VERSION . PHP_EOL);
    exit(1);
  }
  require 'src/database.php';
  checkPhpExtensions();
`], { stdio: 'inherit' })
const files = ['bin', 'public', 'src', 'templates', 'tests', 'scripts'].flatMap(dir => {
  const paths = readdirSync(dir, { recursive: true }).filter(path => path.endsWith('.php'))
  if (!paths.length) throw Error(`${dir} に検査対象の PHP がありません`)
  return paths.map(path => join(dir, path))
})
execFileSync('php', ['-l', ...files], { stdio: ['ignore', 'ignore', 'inherit'] })
console.log(`PHP 構文 ${files.length} 件成功`)
execFileSync('php', ['scripts/check-php.php', ...files], { stdio: 'inherit' })
console.log(`公開 JavaScript 構文 ${checkPublicJs('.')} 件成功`)
const groups = [
  [process.execPath, 'tests/check-public-js.mjs', 'check-public-js', 4],
  [process.execPath, 'tests/demo.mjs', 'demo', 65],
  ['php', 'tests/database.php', 'database', 121],
  ['php', 'tests/csv-ledger.php', 'csv-ledger', 18],
  [process.execPath, 'tests/park-csv.mjs', 'park-csv', 59],
  ['php', 'tests/park-import-migration.php', 'park-import-migration', 23],
  [process.execPath, 'tests/park-import.mjs', 'park-import', 62],
  ['php', 'tests/facility-import-migration.php', 'facility-import-migration', 17],
  [process.execPath, 'tests/facility-import.mjs', 'facility-import', 65],
  ['php', 'tests/ledger-migration-schema.php', 'ledger-migration-schema', 19],
  [process.execPath, 'tests/history-import.mjs', 'history-import', 28],
  [process.execPath, 'tests/history-inspection.mjs', 'history-inspection', 15],
  [process.execPath, 'tests/history-work.mjs', 'history-work', 22],
  [process.execPath, 'tests/history-repair.mjs', 'history-repair', 39],
  [process.execPath, 'tests/history-utility.mjs', 'history-utility', 39],
  [process.execPath, 'tests/facility-csv.mjs', 'facility-csv', 28],
  [process.execPath, 'tests/ledger-migration.mjs', 'ledger-migration', 27],
  [process.execPath, 'tests/equipment-csv.mjs', 'equipment-csv', 26],
  ['php', 'tests/park-report-migration.php', 'park-report-migration', 22],
  [process.execPath, 'tests/park-report.mjs', 'park-report', 71],
  ['php', 'tests/facility-report-migration.php', 'facility-report-migration', 11],
  [process.execPath, 'tests/facility-report.mjs', 'facility-report', 44],
  [process.execPath, 'tests/ledger.mjs', 'ledger', 187],
  [process.execPath, 'tests/recent-records.mjs', 'recent-records', 11],
  [process.execPath, 'tests/registration.mjs', 'registration', 69],
  [process.execPath, 'tests/passwords.mjs', 'passwords', 69],
  [process.execPath, 'tests/staff-accounts.mjs', 'staff-accounts', 46],
  [process.execPath, 'tests/credential-recovery.mjs', 'credential-recovery', 10],
  [process.execPath, 'tests/domains.mjs', 'domains', 191],
  [process.execPath, 'tests/edit.mjs', 'edit', 40],
  [process.execPath, 'tests/equipment.mjs', 'equipment', 76],
  [process.execPath, 'tests/equipment-batch.mjs', 'equipment-batch', 54],
  [process.execPath, 'tests/equipment-types.mjs', 'equipment-types', 36],
  [process.execPath, 'tests/master-settings.mjs', 'master-settings', 71],
  [process.execPath, 'tests/fields.mjs', 'fields', 62],
  [process.execPath, 'tests/sharing.mjs', 'sharing', 50],
  [process.execPath, 'tests/inspections.mjs', 'inspections', 113],
  [process.execPath, 'tests/inspection-table.mjs', 'inspection-table', 23],
  [process.execPath, 'tests/work-log.mjs', 'work-log', 162],
  [process.execPath, 'tests/work-drafts.mjs', 'work-drafts', 109],
  [process.execPath, 'tests/work-summary.mjs', 'work-summary', 128],
  ['php', 'tests/repair-migration.php', 'repair-migration', 8],
  ['php', 'tests/utility-month.php', 'utility-month', 27],
  ['php', 'tests/utility-migration.php', 'utility-migration', 30],
  ['php', 'tests/utility-record-migration.php', 'utility-record-migration', 45],
  [process.execPath, 'tests/utility-records.mjs', 'utility-records', 53],
  ['php', 'tests/utility-batch-migration.php', 'utility-batch-migration', 13],
  [process.execPath, 'tests/utility-batch-grants.mjs', 'utility-batch-grants', 26],
  [process.execPath, 'tests/utility-batch.mjs', 'utility-batch', 55],
  [process.execPath, 'tests/utility-batch-table.mjs', 'utility-batch-table', 31],
  [process.execPath, 'tests/utility-summary.mjs', 'utility-summary', 57],
  ['php', 'tests/budget-summary.php', 'budget-summary', 26],
  [process.execPath, 'tests/budget.mjs', 'budget', 86],
  [process.execPath, 'tests/budget-forecast.mjs', 'budget-forecast', 10],
  [process.execPath, 'tests/maintenance.mjs', 'maintenance', 84],
  [process.execPath, 'tests/maintenance-form.mjs', 'maintenance-form', 12],
  [process.execPath, 'tests/projects.mjs', 'projects', 64],
  ['php', 'tests/attachment-migration.php', 'attachment-migration', 58],
  [process.execPath, 'tests/plan-markers.mjs', 'plan-markers', 51],
  [process.execPath, 'tests/attachments.mjs', 'attachments', 102],
  [process.execPath, 'tests/attachment-recovery.mjs', 'attachment-recovery', 49],
  [process.execPath, 'tests/attachment-settings.mjs', 'attachment-settings', 26],
  [process.execPath, 'tests/utility-contracts.mjs', 'utility-contracts', 44],
  [process.execPath, 'tests/utility-history.mjs', 'utility-history', 20],
  [process.execPath, 'tests/repair-grants.mjs', 'repair-grants', 27],
  [process.execPath, 'tests/repairs.mjs', 'repairs', 87],
  [process.execPath, 'tests/recent-repairs.mjs', 'recent-repairs', 35],
  [process.execPath, 'tests/repair-form.mjs', 'repair-form', 42],
  [process.execPath, 'tests/recovery.mjs', 'recovery', 22],
]

const run = promisify(execFile)
const pending = groups.values()
const concurrency = process.argv.includes('--parallel') ? Math.min(4, availableParallelism()) : 1

async function worker() {
  // 各群は別の一時領域と自動割当ポートを使う。失敗後は実行中の群の後片付けを待つ。
  while (!process.exitCode) {
    const { value, done } = pending.next()
    if (done) return
    const [command, script, group, minimum] = value
    try {
      const { stdout, stderr } = await run(command, [script])
      if (stderr) process.stderr.write(stderr)
      const count = stdout.trim().match(new RegExp(`^${group}: (\\d+) 件検証$`))?.[1]
      if (!count || Number(count) < minimum) throw Error(`${group} の検証件数が不足しています`)
      console.log(stdout.trim())
    } catch (error) {
      console.error(`${group}: ${error.message}`)
      process.exitCode = 1
    }
  }
}

await Promise.all(Array.from({ length: concurrency }, worker))

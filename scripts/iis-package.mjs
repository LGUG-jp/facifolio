import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { mkdirSync, readdirSync, readFileSync } from 'node:fs'
import { dirname, join, relative } from 'node:path'

// 配布対象の追加は明示的に行う。開発ファイルや実設定をディレクトリごと取り込まない。
const sources = [
  'src/dashboard.php', 'src/dashboard-work.php', 'templates/dashboard.php', 'templates/dashboard-work.php',
  'public/assets/dashboard.css', 'public/assets/dashboard.js',
  'migrations/0018_park_attachments.sql', 'bin/attachment-maintenance.php', 'src/attachments.php',
  'src/attachment-files.php', 'src/attachment-settings.php', 'templates/attachments.php', 'templates/attachment-settings.php',
  'public/assets/attachments.css',
  'migrations/0028_plan_markers.sql', 'src/plan-markers.php', 'templates/plan-markers.php', 'public/assets/plan-markers.js',
  'migrations/0029_work_drafts.sql', 'src/work-drafts.php',
  'migrations/0030_maintenance.sql', 'src/maintenance.php', 'src/contracts.php',
  'templates/maintenance.php', 'public/assets/maintenance.css', 'public/assets/maintenance.js',
  'migrations/0031_projects.sql', 'src/projects.php', 'src/project-repairs.php',
  'templates/projects.php', 'public/assets/projects.css', 'public/assets/projects.js',
  'migrations/0016_facility_import.sql', 'migrations/0025_ledger_migration.sql',
  'migrations/0026_history_import.sql', 'src/history-import.php', 'templates/history-import.php',
  'migrations/0027_color_preferences.sql', 'src/color-preferences.php', 'templates/color-preferences.php',
  'public/assets/color-preferences.js',
  'src/history-inspection.php', 'src/history-work.php', 'src/history-repair.php', 'src/history-utility.php',
  'src/ledger-migration.php', 'templates/ledger-migration.php', 'src/equipment-csv.php',
  'migrations/0015_facility_report.sql',
  'migrations/0013_park_report.sql', 'src/park-report.php', 'templates/park-report.php',
  'public/assets/park-report.css', 'public/assets/park-report.js',
  'migrations/0012_park_csv.sql', 'src/park-csv.php', 'templates/park-csv.php', 'public/assets/park-csv.js',
  'public/assets/park-csv.css',
  'migrations/0014_park_import.sql', 'src/park-import.php',
  'migrations/0010_work_log.sql', 'src/work-log.php', 'src/work-history.php',
  'templates/work-log.php', 'templates/work-history.php', 'templates/work-summary.php', 'public/assets/work-log.css',
  'public/assets/work-log.js', 'public/assets/work-history.js',
  'templates/work-report.php', 'public/assets/work-history.css',
  'migrations/0011_repairs.sql', 'src/repairs.php', 'src/repair-grants.php', 'templates/repair-grants.php',
  'templates/repairs.php', 'public/assets/repairs.js', 'public/assets/repairs.css',
  'migrations/0009_ledger.sql', 'src/ledger.php', 'templates/ledger-attributes.php',
  'migrations/0008_equipment_batches.sql', 'public/assets/equipment-batch.js', 'public/assets/equipment-batch.css',
  'src/equipment-batch.php', 'templates/equipment-batch.php',
  'data-templates/facility.json', 'migrations/0007_domain_setup.sql', 'src/domains.php',
  'public/assets/domain-settings.js', 'public/assets/domain-settings.css', 'templates/domain-settings.php', 'templates/history.php', 'public/assets/history.css',
  'LICENSE', 'THIRD_PARTY_NOTICES.md', 'bin/console.php', 'bin/recovery.php', 'data-templates/park.json',
  'migrations/0001_auth.sql', 'migrations/0002_parks.sql', 'migrations/0003_equipment.sql',
  'migrations/0004_equipment_types.sql', 'public/assets/equipment-type.js',
  'migrations/0006_master_fields.sql', 'public/assets/fields.js',
  'public/assets/sharing.css', 'public/assets/sharing.js',
  'src/masters.php', 'src/master-settings.php', 'src/fields.php', 'src/sharing.php',
  'src/utility-month.php', 'src/utility-contracts.php', 'templates/utility.php', 'migrations/0017_utility_contracts.sql',
  'public/assets/utility.css', 'public/assets/utility.js',
  'src/utility-records.php', 'migrations/0019_utility_records.sql',
  'src/utility-batch.php', 'templates/utility-batch.php', 'public/assets/utility-batch.js', 'migrations/0020_utility_batches.sql',
  'migrations/0021_ledger_display.sql',
  'migrations/0022_attachment_targets.sql', 'src/attachment-targets.php',
  'migrations/0023_staff_accounts.sql', 'src/staff-accounts.php', 'src/credential-journal.php',
  'migrations/0024_budgets.sql', 'src/budget.php', 'src/budget-summary.php', 'src/budget-csv.php',
  'templates/budget.php', 'templates/budget-comparison.php', 'public/assets/budget.css', 'public/assets/budget.js',
  'templates/change-password.php', 'templates/reset-password.php', 'templates/staff-accounts.php',
  'public/assets/utility-batch.css',
  'src/utility-summary.php', 'templates/utility-summary.php', 'public/assets/utility-summary.css',
  'public/assets/master-settings.css',
  'templates/master-settings.php', 'templates/fields.php', 'templates/fields-form.php',
  'templates/fields-detail.php', 'templates/field-history.php', 'templates/sharing.php',
  'templates/inspection-coverage.php',
  'migrations/0005_inspections.sql', 'public/assets/inspections.js', 'public/assets/inspections.css', 'src/inspections.php', 'templates/inspections.php',
  'public/index.php', 'public/web.config', 'public/assets/app.css', 'public/assets/ledger-form.css', 'public/assets/edit.js',
  'public/assets/tokens.css', 'public/assets/controls.css',
  'public/assets/brand/FaciFolio-A5-dark.svg', 'public/assets/brand/FaciFolio-A5-light.svg', 'public/assets/brand/FaciFolio-A5-favicon.svg',
  'public/assets/brand/town.svg',
  'public/assets/recovery.css',
  'public/assets/icons/ok.svg', 'public/assets/icons/error.svg', 'public/assets/icons/plus.svg', 'public/assets/icons/search.svg',
  'public/assets/icons/ui.svg',
  'public/assets/common.js',
  'public/assets/header.js', 'public/assets/feedback.js', 'public/assets/ledger.js', 'public/assets/equipment.js', 'public/assets/equipment-entry.css',
  'public/assets/setup.css', 'public/assets/setup.js',
  'src/auth.php', 'src/password-blocklist.sha256', 'src/bootstrap.php', 'src/database.php', 'src/parks.php', 'src/setup.php',
  'src/http/routes.php', 'src/http/ledger-routes.php', 'src/http/menu.php',
  'src/http/handlers.php', 'src/http/responses.php', 'src/http/errors.php',
  'src/equipment.php', 'src/equipment-settings.php', 'src/equipment-types.php',
  'templates/edit.php', 'templates/form.php', 'templates/page.php', 'templates/parks.php',
  'templates/ledger-menu.php', 'templates/recent-records.php',
  'templates/grant-controls.php', 'public/assets/operation-grants.css', 'public/assets/operation-grants.js',
  'templates/equipment.php', 'templates/equipment-settings.php', 'templates/equipment-list.php', 'templates/equipment-type.php',
].sort()
const git = (...args) => execFileSync('git', args, { encoding: 'utf8' }).trim()

export function extractPackage(zip, app) {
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
  mkdirSync(dirname(zip))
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
  for (const [name, oid] of blobs) {
    assert.equal(git('hash-object', '--no-filters', join(app, name)), oid, name)
  }
  console.log(`版 ${revision} / IIS ZIP ${files.length} ファイルの内容一致`)
  return { revision, files }
}

import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { createHash, randomBytes } from 'node:crypto'
import { existsSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { client, fixture, hidden } from './fixture.mjs'

const app = fixture()
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}
const cli = 'scripts/demo/generate.php'
const clean = { ...app.env }
delete clean.FACIFOLIO_CONFIG_PATH
function generate(path, size, env = clean) {
  return spawnSync('php', [cli, path, '--size=' + size], { env, encoding: 'utf8' })
}
const root = join(app.root, '..', 'demo')
const repeat = join(app.root, '..', 'repeat')
function select(path) {
  app.env.FACIFOLIO_CONFIG_PATH = join(path, 'config', 'config.json')
}
function sample() {
  return ['facilities', 'equipments', 'inspections', 'repairs', 'work_logs', 'utility_records',
    'budgets', 'budget_modes', 'budget_revisions'].map(table =>
    app.php('-r', `require 'src/bootstrap.php'; $db=connectDb(loadConfig());
      $rows=$db->query("SELECT * FROM ${table} ORDER BY id")->fetchAll();
      foreach ($rows as &$row) unset($row['created_at'], $row['updated_at']);
      echo hash('sha256',serialize($rows));`))
}
try {
  check(generate(root, 'invalid').status === 2 && !existsSync(root), '規模の誤指定')
  check(generate(root, 'small', app.env).status === 2 && !existsSync(root), '既存の設定を拒否')
  check(generate(root, 'small', { ...clean, FACIFOLIO_DB_PATH_FILE: '' }).status === 2 && !existsSync(root), '空の上書き設定も拒否')
  check(generate('relative', 'small').status === 1, '相対パスを拒否')
  check(generate(process.cwd(), 'small').status === 1, 'アプリ内を拒否')
  const result = generate(root, 'small')
  check(result.status === 0 && !result.stderr && !/[a-f0-9]{32}/.test(result.stdout), '認証情報を出力せず生成')
  select(root)
  const sql = app.sql
  const before = sample()
  const original = readFileSync(join(root, 'db', 'facifolio.sqlite'))
  check(generate(root, 'large').status === 1 && original.equals(readFileSync(join(root, 'db', 'facifolio.sqlite'))), '再実行で DB を変更しない')
  const secretHash = () => createHash('sha256').update(JSON.parse(readFileSync(app.env.FACIFOLIO_CONFIG_PATH)).app_secret).digest('hex')
  const secret = secretHash()
  check(generate(root, 'small').status === 1 && (secret === secretHash()), '既存の設定を保持')
  assert.deepEqual(sample(), before)
  check(generate(repeat, 'small').status === 0, '別領域で再生成')
  select(repeat)
  check(secret !== secretHash(), '別の設定を作成')
  assert.deepEqual(sample(), before)
  select(root)
  check(sql('PRAGMA integrity_check') === 'ok' && !sql('PRAGMA foreign_key_check'), 'DB 整合性')
  for (const [table, count] of Object.entries({ facilities: 4, equipments: 30, inspections: 108, repairs: 21, work_logs: 51, utility_records: 280 })) {
    check(Number(sql('SELECT count(*) FROM ' + table)) === count, table)
  }
  check(sql('SELECT count(*) FROM equipments e WHERE NOT EXISTS (SELECT 1 FROM inspections i WHERE i.equipment_id=e.id)') === '3', '未点検')
  check(sql("SELECT count(*) FROM utility_records WHERE amount_yen=0 AND billing_ym='2025-05'") === '8', '実測 0')
  check(sql("SELECT count(*) FROM utility_records WHERE billing_ym='2025-06'") === '0', '欠測')
  const host = await app.serve()
  const actor = client()
  const login = 'demo-staff'
  const password = randomBytes(18).toString('hex')
  const token = app.php('bin/console.php', 'activate', login)
  for (const page of ['activate', 'login']) {
    const csrf = hidden((await actor(host, page)).body, 'csrf')
    const response = await actor(host, page, { login, password, csrf, ...(page === 'activate' && { token }) })
    check(response.status === 303, page)
  }
  for (const [page, label] of [
    ['parks&department_id=1&q=みどり', 'P-0002'],
    ['facilities&department_id=1', '星見第1公民館'],
    ['inspection-history&department_id=1&id=1', '手すりのぐらつき'],
    ['repairs&domain=park', '舗装のひび割れ'],
    ['work-history&department_id=1&id=1&year=2025', '園路の落ち葉清掃'],
    ['utility-summary&domain=park&department_id=1&year=2025', 'data-ym="2025-08" data-metric="amount_yen">81000<'],
  ]) {
    const response = await actor(host, page)
    check(response.status === 200 && response.body.includes(label), page)
  }
  const budget = await actor(host, 'budget&domain=park&department_id=1&year=2025')
  const row = item => budget.body.split(`data-budget-row="${item}:0"`)[1]?.split('</tr>')[0] ?? ''
  check(budget.status === 200 && budget.body.includes('夏季の追加配分') && row('electricity').includes('220,000')
    && row('electricity').includes('注意'), '電気料金の補正と注意')
  check(row('water').includes('超過') && row('repair').includes('未設定'), '水道のゼロ円超過と修繕の未設定を区別')
  check((await actor(host, 'staff-accounts')).status === 403, '台帳担当者には職員管理を許可しない')
  const admin = client()
  const credentials = { login: 'demo-admin', password: randomBytes(18).toString('hex') }
  const initial = app.php('bin/console.php', 'activate', credentials.login)
  for (const page of ['activate', 'login']) {
    const csrf = hidden((await admin(host, page)).body, 'csrf')
    assert.equal((await admin(host, page, { ...credentials, csrf, ...(page === 'activate' && { token: initial }) })).status, 303)
  }
  const stopped = await admin(host, 'staff-accounts&q=demo-inactive')
  check(stopped.status === 200 && stopped.body.includes('停止中') && !stopped.body.includes('demo-staff'), '職員管理で停止中の職員を絞り込む')
  const id = sql("SELECT id FROM users WHERE login='demo-inactive'")
  const detail = await admin(host, `staff-accounts&user_id=${id}`)
  check(detail.status === 200 && detail.body.includes('再有効化') && !detail.body.includes('初回設定用の再発行'), '停止中は再有効化前に初回情報を発行できない')
  console.log(`demo: ${checks} 件検証`)
} finally {
  await app.dispose()
}

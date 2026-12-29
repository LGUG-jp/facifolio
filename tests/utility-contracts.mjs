import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 3)
const { sql, actors: [{ request }, { request: other }, { request: viewer }] } = app
const park = 'utility&domain=park'
const facility = 'utility&domain=facility'
const feb = { department_id: '1', id: '1', billing_ym: '2026-02', utility_type: 'electricity' }
const water = { ...feb, utility_type: 'water' }
const hall = { ...feb, id: '4' }
const key = () => randomBytes(16).toString('hex')
const search = (fields, page = park, actor = request) => actor(`${page}&${new URLSearchParams(fields)}`)
const select = (contract_key, fields = feb, page = park, actor = request) => search({ ...fields, contract_key }, page, actor)
let checks = 0
function check(value, label) {
  assert.ok(value, label)
  checks++
}
const counts = () => sql(`SELECT (SELECT count(*) FROM utility_contracts) || ':' ||
  (SELECT count(*) FROM utility_readings) || ':' || (SELECT count(*) FROM utility_receipts) || ':' ||
  (SELECT count(*) FROM audit_events WHERE action='utility.create') || ':' ||
  (SELECT count(*) FROM audit_events WHERE action='utility.reading')`)
async function register(data, page = park) {
  assert.equal((await request(page, data)).status, 303, data.manager)
  const id = sql(`SELECT contract_id FROM utility_receipts WHERE request_key='${data.key}' AND user_id=1`)
  assert.match(id, /^[1-9]\d*$/)
  return id
}
try {
  sql(`INSERT INTO template_applications VALUES
    ('park',1,'2026-01-01','setup',1,'fixture'), ('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE facilities SET department_id=2,name='別課公園' WHERE id=3")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'公園1','公園1',1,'2025-01-01')`)
  sql("INSERT INTO user_department_roles VALUES (1,1,'facility','staff')")
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  for (const detail of ['parks&department_id=1&id=1', 'facilities&department_id=1&id=4']) {
    check((await request(detail)).body.includes('page=utility'), '台帳詳細から契約へ ' + detail)
  }
  const empty = await search(feb)
  assert.equal(empty.status, 200)
  const csrf = hidden(empty.body, 'csrf')
  const first = { ...feb, csrf, key: hidden(empty.body, 'key'), action: 'create', manager: '旧管理者',
    effective_from: '2025-04-01', effective_to: '2026-02-15', reading_date: '2026-02-14' }
  const create = fields => ({ ...first, effective_to: '', key: key(), ...fields })
  const reading = (contract_key, reading_date, version = '0', fields = feb) =>
    ({ ...fields, csrf, key: key(), action: 'reading', contract_key, reading_date, version })
  check((await request(park, create({ csrf: 'bad' }))).status === 403, 'CSRF 不一致')
  for (const fields of [
    { manager: '' }, { effective_from: '2026-02-29' }, { effective_to: '2025-04-01' },
    { reading_date: '2026-02-29' }, { reading_date: '2026-03-01' }, { effective_from: '2026-02-15' },
    { effective_to: '2026-02-14' },
  ]) {
    check((await request(park, create(fields))).status === 422, '契約入力の拒否 ' + JSON.stringify(fields))
  }
  sql(`CREATE TRIGGER fail_utility BEFORE INSERT ON audit_events WHEN NEW.action IN ('utility.create','utility.reading')
    BEGIN SELECT RAISE(ABORT,'stop'); END`)
  check((await request(park, first)).status === 500 && counts() === '0:0:0:0:0', '監査失敗で契約・検針日・受付を取り消す')
  sql('DROP TRIGGER fail_utility')
  const old = await register(first)
  check((await request(park, first)).status === 303 && (await request(park, { ...first, manager: '変更' })).status === 409
    && counts() === '1:1:1:1:0', '登録再送と同一キーの内容変更を区別')
  const next = await register(create({ manager: '新管理者', effective_from: '2026-02-15', reading_date: '' }))
  const march = await search({ ...feb, billing_ym: '2026-03' })
  check(march.body.includes('新管理者') && !march.body.includes('保存しました'), '応答消失後に別月を開いても保存成功と表示しない')
  const overlap = await register(create({ manager: '併設管理者', reading_date: '2026-02-15' }))
  const tap = await register(create({ ...water, manager: '水道管理者' }))
  const building = await register(create({ ...hall, manager: '施設管理者' }), facility)
  check(new Set([old, next, overlap, tap, building]).size === 5 && counts() === '5:4:5:5:0',
    '同種で重なる契約も別 ID、未確認の検針日は補完しない')
  const list = await search(feb)
  check(list.status === 200 && ['公園1', '旧管理者', '新管理者', '併設管理者', '要確認'].every(s => list.body.includes(s))
    && !/水道管理者|施設管理者/.test(list.body), '対象と管理主体を表示し、同名施設・別種を混ぜない')
  check((await select(old)).status === 200 && (await select(overlap)).status === 200
    && (await select(next)).status === 422, '14 日の旧契約と併設契約は選択可、未確認は選択不可')
  check((await select(tap, water)).status === 200 && (await select(building, hall, facility)).status === 200,
    '水道・同名施設は各自の台帳と種別で選択可')
  for (const [contract, fields] of [[tap, feb], [building, feb], [old, { ...feb, id: '2' }],
    [overlap, { ...feb, billing_ym: '2026-03' }]]) {
    check((await select(contract, fields)).status === 422, '候補を再照合 ' + contract + JSON.stringify(fields))
  }
  for (const data of [reading(old, '2026-02-15', '1'), reading(next, '2026-02-14'), reading(next, ''),
    reading(next, '2026-02-29'), reading(next, '2026-03-01'), reading(tap, '2026-02-16', '1'),
    reading(building, '2026-02-16', '1'), reading(old, '2026-02-13', '1', { ...feb, id: '2' })]) {
    check((await request(park, data)).status === 422, `検針日の期間・年月・所属を照合 ${data.contract_key} ${data.reading_date}`)
  }
  const confirm = reading(next, '2026-02-15')
  check((await request(park, confirm)).status === 303 && (await request(park, confirm)).status === 303
    && (await select(next)).status === 200 && counts() === '5:5:6:5:1', '開始日当日の検針を確認・再送し、再検索で選択')
  const refreshed = await search(feb)
  check(refreshed.body.includes(`契約 ID ${next} を選択`) && refreshed.body.includes('2026-02-15'),
    '検針日の登録後は未確認だった契約を選択できる')
  const otherCsrf = hidden((await search(feb, park, other)).body, 'csrf')
  check((await other(park, { ...reading(next, '2026-02-16'), csrf: otherCsrf })).status === 409,
    '未確認のまま開いていた別職員の初回保存は競合')
  const changes = [reading(next, '2026-02-17', '1'), { ...reading(next, '2026-02-18', '1'), csrf: otherCsrf }]
  const results = await Promise.all([request(park, changes[0]), other(park, changes[1])])
  const winner = results.findIndex(r => r.status === 303)
  check(winner >= 0 && results[1 - winner].status === 409, '別接続で同じ版を同時更新して片方だけ成功')
  const saved = () => sql(`SELECT reading_date || ':' || version || ':' || updated_by FROM utility_readings
    WHERE contract_id=${next} AND billing_ym='2026-02'`)
  const expected = `${changes[winner].reading_date}:2:${winner + 1}`
  check((await request(park, confirm)).status === 303 && saved() === expected && counts() === '5:5:7:5:2',
    '先行結果を旧版の再送で戻さず、版・操作者・監査を保持')
  const pending = reading(next, '2026-02-19', '2')
  sql(`CREATE TRIGGER fail_reading BEFORE INSERT ON audit_events WHEN NEW.action='utility.reading'
    BEGIN SELECT RAISE(ABORT,'stop'); END`)
  check((await request(park, pending)).status === 500 && saved() === expected && counts() === '5:5:7:5:2',
    '検針日変更の監査失敗でも先行版と受付を維持')
  sql('DROP TRIGGER fail_reading')
  for (const date of ['2026-03-31', '2026-04-01']) {
    const month = { ...feb, billing_ym: date.slice(0, 7) }
    check(!(await search(month)).body.includes('旧管理者') && (await select(next, month)).status === 422
      && (await request(park, reading(next, date, '0', month))).status === 303 && (await select(next, month)).status === 200,
    '終了済みを除外し、年度境界で月ごとに確認 ' + date)
  }
  check(sql(`SELECT group_concat(reading_date, ',') FROM (SELECT reading_date FROM utility_readings
    WHERE contract_id=${next} ORDER BY billing_ym)`) === `${changes[winner].reading_date},2026-03-31,2026-04-01`,
  '別月の登録で同じ契約の検針日を上書きしない')
  const forbidden = await search({ ...feb, id: '3' })
  check(forbidden.status === 404 && !forbidden.body.includes('別課公園') && (await request(park, create({ id: '3' }))).status === 404
    && (await search(hall)).status === 404, '他所管・領域違いの台帳 ID の直接指定を拒否')
  const readOnly = await select(next, feb, park, viewer)
  const viewerCsrf = hidden((await viewer('parks')).body, 'csrf')
  check(readOnly.status === 200 && readOnly.body.includes('新管理者')
    && (await viewer(park, create({ csrf: viewerCsrf }))).status === 403
    && (await viewer(park, { ...pending, csrf: viewerCsrf })).status === 403, '閲覧者は選択のみ可能')
  for (const [feature, department] of [['utility', '1'], ['utility', 'NULL'], ['ledger', '1']]) {
    sql(`INSERT INTO feature_limits VALUES ('park','${feature}',${department})`)
    check((await select(next)).status === 404 && (await request(park, pending)).status === 404
      && (await request(park, first)).status === 404 && (await select(building, hall, facility)).status === 200,
    `機能停止後は選択・変更・再送不可、他領域には影響なし ${feature} ${department}`)
    sql(`DELETE FROM feature_limits WHERE feature='${feature}'`)
  }
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=1 AND domain='park'")
  check((await request(park, pending)).status === 403 && (await request(park, first)).status === 403
    && saved() === expected && counts() === '5:7:9:5:4', '降格後は変更・再送を拒否し先行結果を保持')
  console.log(`utility-contracts: ${checks} 件検証`)
} finally {
  await app.dispose()
}

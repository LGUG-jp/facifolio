import assert from 'node:assert/strict'
import { loadAsset } from './asset-vm.mjs'
import { editFixture, hidden } from './fixture.mjs'

const { repairSummary } = loadAsset('repairs.js', { functions: ['repairSummary'] })()
const app = await editFixture(2, 3)
const { sql, actors: [{ request }, { request: other }] } = app
const park = 'repairs&domain=park&department_id=1&until=2026-04-30'
const hall = park.replace('park', 'facility')
let checks = 0
function check(value, label) {
  assert.ok(value, label)
  checks++
}
async function data(page, actor = request) {
  const { status, body } = await actor(page)
  assert.equal(status, 200, page)
  return JSON.parse(body.match(/data-repairs="([^"]+)"/)[1].replaceAll('&quot;', '"').replaceAll('&amp;', '&'))
}
async function match(ids, amount, page = park) {
  for (const mode of ['summary', 'detail']) {
    const { recent, records } = await data(page + '&recent=' + mode)
    assert.equal(recent.from, '2026-04-01')
    assert.equal(recent.to, '2026-04-30')
    const { rows, total } = repairSummary(records, mode === 'summary' ? {} : recent)
    assert.deepEqual(Array.from(rows, row => row.id), ids)
    check(total === BigInt(amount), mode + ' の件数・順序と合計 ' + amount)
  }
}
function insert(id, facility, date, yen, equipment = 'NULL') {
  sql(`INSERT INTO repairs(id,facility_id,repaired_on,amount_yen,equipment_id,target_name,reason,content,
    facility_name,type_unset_at_event,snapshot_source,record_status,created_by,created_at,version)
    SELECT ${id},id,'2026-${date}',${yen},${equipment},'園路','劣化','補修',name,1,'unknown','active',1,'2026-05-02',1
    FROM facilities WHERE id=${facility}`)
}
try {
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture'), ('facility',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql('INSERT INTO memberships VALUES (1,2,1)')
  sql("INSERT INTO user_department_roles VALUES (1,2,'park','staff'),(1,1,'facility','staff')")
  sql("UPDATE facilities SET department_id=2 WHERE id=3")
  sql("UPDATE facilities SET name=CASE WHEN id=2 THEN '東公園' ELSE '中央公園' END")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'会館','会館',1,'2025-01-01')`)
  sql(`INSERT INTO master_items(domain,template_key,category,name,semantic_role,transfer_rule) VALUES
    ('park','park.etype.playground','equipment_type','遊具','playground_target','required')`)
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    VALUES (1,'遊具',1,1,'new',1,'2025-01-01'),(2,'遊具',1,1,'new',1,'2025-01-01')`)
  for (const ledger of ['parks', 'facilities']) {
    check((await request(ledger + '&department_id=1')).body.includes('最近の修繕'), ledger + ' のメニュー')
  }
  await match([], 0)
  insert(101, 1, '04-20', 30000, 1)
  insert(102, 1, '04-20', 12000)
  insert(103, 2, '04-03', 0, 2)
  insert(104, 1, '03-31', 5000)
  insert(105, 3, '04-20', 30000)
  insert(106, 4, '04-01', 6000)
  insert(107, 1, '05-01', 5000)
  await match([102, 101, 103], 42000)
  await match([106], 6000, hall)
  for (const [page, domain, id, amount] of [[park, 'park', '101', 42000], [hall, 'facility', '106', 6000]]) {
    const { body } = await request(page + `&recent=detail&selected_repair=${id}&scroll=125&back_status=active&q=中央`)
    const link = body.match(/id="back" href="([^"]+)"/)[1].replaceAll('&amp;', '&')
    const params = new URL(link, 'http://127.0.0.1').searchParams
    check(params.get('domain') === domain && params.get('department_id') === '1' && params.get('recent') === 'summary'
      && params.get('until') === '2026-04-30' && params.get('selected_repair') === id && params.get('scroll') === '125'
      && params.get('back_status') === 'active' && params.get('q') === '中央', '初期HTMLの戻り先で所管と表示条件を保持 ' + domain)
    const summary = await data(link.slice('/?page='.length))
    check(summary.recent.mode === 'summary' && repairSummary(summary.records).total === BigInt(amount),
      'スクリプトの初期化前でも同じ所管の集計に戻れる ' + domain)
  }
  const detail = park + '&recent=detail'
  const scoped = await data(detail)
  check(!scoped.records.some(row => row.id === 105) && scoped.facilities.every(f => f.department_id === 1),
    '兼務先の明細も候補も送らない')
  check((await data('repairs&domain=park')).records.some(row => row.id === 105), '直接の横断検索を維持')
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  await match([102], 12000)
  sql("DELETE FROM feature_limits WHERE feature='equipment'")
  sql(`INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation)
    VALUES (2,1,1,2026,'correct'),(2,1,1,2026,'cancel')`)
  async function change(fields) {
    const { body } = await other(detail)
    const input = { csrf: hidden(body, 'csrf'), key: hidden(body, 'key'), recent_department: '1',
      facility_id: '1', repair_id: '101', version: '1', operation: 'correct', change_reason: '伝票確認',
      repaired_on: '2026-04-20', equipment_id: '1', target_name: '遊具', reason: '劣化',
      content: '補修', amount_yen: '35000', ...fields }
    const preview = await other('repairs&domain=park', { ...input, action: 'preview' })
    if (preview.status !== 200) return preview.status
    const save = () => other('repairs&domain=park', { ...input, action: 'save' })
    assert.equal((await save()).status, 200)
    return (await save()).status
  }
  check(await change({ recent_department: '2' }) === 404, '所管不一致の更新を拒否')
  check(await change({ repaired_on: '2026-03-31' }) === 403, '年度をまたぐ資格が不足')
  await match([102, 101, 103], 42000)
  check(await change({}) === 200, '別職員の訂正と再送')
  await match([102, 101, 103], 47000)
  sql("INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation) VALUES (2,1,1,2025,'correct')")
  check(await change({ repaired_on: '2026-03-31', version: '2' }) === 200, '年度をまたぐ訂正')
  await match([102, 103], 12000)
  check(await change({ operation: 'cancel', repair_id: '102' }) === 200, '取消と再送')
  await match([103], 0)
  check((await data(detail)).records.some(r => r.id === 102 && r.record_status === 'void'), '取消履歴を保持')
  for (let i = 0; i < 6; i++) insert(110 + i, 1, ['04-01', '04-02', '04-30'][i % 3], 1000)
  await match([115, 112, 103, 114, 111, 113, 110], 6000)
  sql('UPDATE facilities SET department_id=2 WHERE id=1')
  await match([103], 0)
  sql("INSERT INTO feature_limits VALUES ('park','repair',1)")
  for (const mode of ['summary', 'detail']) {
    check((await request(park + '&recent=' + mode)).status === 404, '機能停止 ' + mode)
  }
  sql("DELETE FROM feature_limits WHERE feature='repair'")
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    VALUES (2,'東ベンチ',1,1,'new',1,'2025-01-01')`)
  sql(`INSERT INTO contracts(id,domain,department_id,service,status,kind,kind_name,category)
    VALUES (1,'park',1,'設備工事','cancelled','unknown','種別不明','project')`)
  sql(`INSERT INTO work_orders(id,contract_id,facility_id,management_no,title,priority,completed_on,content,status)
    VALUES (1,1,2,'AB-01','設備補修','normal','2026-04-20','塗装','completed')`)
  sql('INSERT INTO work_order_equipment VALUES (1,2),(1,3)')
  insert(120, 2, '04-20', 8000)
  sql('UPDATE repairs SET work_order_id=1 WHERE id=120')
  await match([120, 103], 0)
  const multi = (await data(detail)).records.filter(record => record.id === 120)
  for (const filters of [{ equipment_id: '2' }, { equipment_id: '3' }, { q: '東ベンチ' }]) {
    assert.deepEqual(Array.from(repairSummary(multi, filters).rows, row => row.id), [120])
  }
  check(!repairSummary(multi, { equipment_id: '0' }).rows.length, '複数設備の工事を設備指定なしに含めない')
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  await match([], 0)
  check(!(await data(detail)).records.some(row => row.id === 120), '設備停止時は複数設備の工事も送信しない')
  sql('UPDATE memberships SET active=0 WHERE user_id=1 AND department_id=1')
  for (const mode of ['summary', 'detail']) {
    const response = await request(park + '&recent=' + mode + '&selected_repair=101&scroll=200')
    check(response.status === 404 && !response.body.includes('data-repairs'), '失効時は別課へ切り替えない ' + mode)
  }
  check((await request('repairs&domain=park&recent=detail')).status === 404, '所管指定を必須とする')
  console.log('recent-repairs: ' + checks + ' 件検証')
} finally {
  await app.dispose()
}

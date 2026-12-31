import assert from 'node:assert/strict'
import { editFixture } from './fixture.mjs'

const app = await editFixture(1, 2)
const { sql, actors: [{ request }] } = app
let checks = 0

async function detail(id, expected, empty = 0) {
  const page = id === 3 ? 'facilities' : 'parks'
  const { status, body } = await request(`${page}&department_id=1&id=${id}`)
  assert.equal(status, 200)
  assert.equal(body.match(/記録はありません。/g)?.length ?? 0, empty)
  for (const kind of ['点検', '作業', '修繕']) {
    const labels = body.match(new RegExp(`${kind}例[0-9]+`, 'g')) ?? []
    assert.deepEqual(labels, (expected[kind] ?? []).map(n => `${kind}例${n}`), `${page} ${id} ${kind}`)
  }
  checks++
  return body
}

function insert(n, facility, date, equipment = 'NULL') {
  const name = equipment === 'NULL' ? 'NULL' : "'当時の遊具'"
  sql(`INSERT INTO repairs(id,facility_id,repaired_on,amount_yen,equipment_id,equipment_name,target_name,reason,content,
    facility_name,type_unset_at_event,snapshot_source,record_status,created_by,created_at,version)
    VALUES (${n},${facility},'${date}',100,${equipment},${name},'塗装','劣化','修繕例${n}','中央',1,'unknown','active',1,'${date}',1)`)
  if (facility === 3) return
  sql(`INSERT INTO inspection_batches(id,created_by,department_id,facility_id,idempotency_key,request_hash,created_at)
    VALUES (${n},1,1,${facility},'batch${n}','hash','${date}')`)
  sql(`INSERT INTO inspections(id,batch_id,facility_id,equipment_id,inspection_type_id,inspector_person_id,inspector_name,
    inspected_on,result_code,finding,action_taken,inspection_type_name,snapshot_source,created_by,created_at)
    VALUES (${n},${n},${facility},${equipment},2,1,'架空 一郎','${date}','observe','点検例${n}','清掃','日常点検','historical',1,'${date}')`)
  sql(`INSERT INTO work_logs(id,facility_id,equipment_id,equipment_name,work_on,work_type_id,status,content,
    created_by,created_at,updated_by,updated_at,department_name,facility_name,work_type_name,classification,snapshot_source)
    VALUES (${n},${facility},${equipment},${name},'${date}',1,'ongoing','作業例${n}',1,'${date}',1,'${date}',
      '公園課','中央','草刈り','{}','historical')`)
}

const all = (...ids) => ({ 点検: ids, 作業: ids, 修繕: ids })
try {
  sql(`INSERT INTO template_applications VALUES ('common',1,'2026-01-01','setup',1,'fixture'),
    ('park',3,'2026-01-01','setup',1,'fixture'),('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql(`INSERT INTO master_items(domain,template_key,category,name,semantic_role) VALUES
    ('common','common.cut','work_type','草刈り',NULL),('park','park.itype.daily','inspection_type','日常点検',NULL),
    ('park','park.etype.playground','equipment_type','遊具','playground_target')`)
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    VALUES (1,'現在の遊具',3,1,'new',1,'2025-01-01')`)
  sql("UPDATE facilities SET name='中央',search_name='中央'")
  sql("INSERT INTO user_department_roles VALUES (1,1,'facility','viewer')")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'中央','中央',1,'2025-01-01')`)
  await detail(1, {}, 3)
  await detail(3, {}, 1)
  insert(1, 1, '2026-04-01')
  const single = await detail(1, all(1))
  assert.match(single, /要経過観察.*指摘：点検例1.*処置：清掃/)
  assert.match(single, /草刈り.*対応中.*作業例1/)
  insert(2, 1, '2026-04-03')
  insert(3, 1, '2026-04-03', 1)
  insert(4, 1, '2026-04-02')
  insert(5, 2, '2026-04-04')
  insert(6, 3, '2026-04-05')
  const multiple = await detail(1, all(3, 2, 4))
  assert.match(multiple, /現在の遊具（設備ID 1）/)
  assert.equal(multiple.match(/当時の遊具（設備ID 1）/g)?.length, 2, '作業と修繕は当時の名称と設備IDを併記')
  assert.match(multiple, /当時の遊具（設備ID 1）.*塗装/)
  const long = '定期清掃'.repeat(20)
  sql(`UPDATE work_logs SET work_type_name='${long}' WHERE id=5`)
  sql(`UPDATE inspections SET finding='点検例5${long}' WHERE id=5`)
  const other = await detail(2, all(5))
  assert.match(other, /定期清掃.*….*対応中.*作業例5/)
  assert.match(other, /点検例5.*….*清掃/)
  assert.ok(!other.includes(long), '長い種別や指摘が対応状況・処置を押し出さない')
  await detail(3, { 修繕: [6] })
  for (const [route, page, id, tab] of [
    ['inspection-history&id=1', 'parks', 1, 'work'],
    ['work-history&id=1&facility_id=1', 'parks', 1, 'work'],
    ['repairs&domain=park&facility_id=1', 'parks', 1, 'repair'],
    ['repairs&domain=facility&facility_id=3', 'facilities', 3, 'repair'],
  ]) {
    const layout = `10-325.2-ledger-${tab}`
    const { body, status } = await request(`${route}&department_id=1&q=中央&back_show=recent&layout=${layout}`)
    assert.equal(status, 200, route)
    const back = new URL(body.match(/id="back" href="([^"]+)"/)[1].replaceAll('&amp;', '&'), 'http://localhost')
    assert.equal(back.hash, tab === 'repair' ? '#repair-history' : '#' + route.split('&')[0])
    assert.deepEqual(Object.fromEntries(back.searchParams), {
      page, department_id: '1', id: String(id), q: '中央', show: 'recent', layout,
    }, route)
  }
  const create = await request('repairs&domain=park&facility_id=1&department_id=1&layout=11-0-ledger-repair&new=1')
  assert.match(create.body, /id="back" href="[^"]+#repair-entry"/)
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  await detail(1, all(2, 4, 1))
  sql("DELETE FROM feature_limits WHERE feature='equipment'")
  for (const [table, field, label] of [['inspections', 'finding', '点検'], ['work_logs', 'content', '作業'], ['repairs', 'content', '修繕']]) {
    sql(`UPDATE ${table} SET ${field}='${label}例7',version=2 WHERE id=2`)
  }
  await detail(1, all(3, 7, 4))
  sql("UPDATE inspections SET record_status='void' WHERE id=3")
  sql("UPDATE work_logs SET record_status='cancelled' WHERE id=3")
  sql("UPDATE repairs SET record_status='void',voided_at='2026-04-06',void_reason='重複' WHERE id=3")
  sql("UPDATE user_department_roles SET role='viewer' WHERE domain='park'")
  await detail(1, all(7, 4, 1))
  sql("INSERT INTO feature_limits VALUES ('park','inspection',1),('park','repair',1)")
  await detail(1, { 作業: [7, 4, 1] })
  sql("INSERT INTO feature_limits VALUES ('park','work_log',1)")
  await detail(1, {})
  sql("DELETE FROM user_department_roles WHERE domain='facility'")
  const denied = await request('facilities&department_id=1&id=3')
  assert.equal(denied.status, 404)
  assert.doesNotMatch(denied.body, /修繕例6/)
  console.log(`recent-records: ${checks} 件検証`)
} finally {
  await app.dispose()
}

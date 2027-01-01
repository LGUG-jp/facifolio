import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture()
const { sql, actors: [{ request }, { request: other }] } = app
const page = 'history-import&domain=park&department_id=1&kind=inspection'
const header = '移行元履歴ID,台帳ID,版,操作,設備ID,点検日,点検種別ID,点検者ID,結果,時間分,指摘,対応'
const first = 'A,1,1,登録,2,2025-05-04,2,2,observe,0,指摘あり,監視'
const csv = [header, first, 'B,1,1,登録,2,2025-05-05,2,1,normal,,,', 'C,1,1,登録,,2025-05-06,2,1,normal,5,,'].join('\n')
const count = () => Number(sql('SELECT count(*) FROM inspections'))
let checks = 0
function check(value, message) {
  if (!value) throw Error(message)
  checks++
}

async function preview(actor, csv) {
  const csrf = hidden((await actor(page)).body, 'csrf')
  const response = await actor(page, { action: 'preview', csrf, csv })
  return { ...response, save: () => actor(page, { action: 'save', csrf, key: hidden(response.body, 'key'), csv }) }
}

try {
  sql("UPDATE history_import_grants SET allowed=1 WHERE feature='inspection'")
  sql("INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',5,'fixture')")
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('park','park.etype.bench','equipment_type','ベンチ'), ('park','park.itype.daily','inspection_type','日常点検')`)
  sql(`INSERT INTO persons(name,kind,can_work,can_inspect) VALUES
    ('同名','internal',1,1),('同名','external',0,1),('作業員','internal',1,0)`)
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at) VALUES
    (1,'同名設備',1,2,'new',1,'2025-01-01'),(1,'同名設備',1,2,'new',1,'2025-01-01')`)
  for (const bad of [first.replace('A,1', 'A,2'), first.replace('2,observe', '3,observe'),
    first.replace('observe', 'invalid'), first.replace('登録', '取消'), first.replace(',0,', ',-1,')]) {
    const result = await preview(request, [header, bad].join('\n'))
    check([404, 422].includes(result.status) && count() === 0, '所属・点検者・結果・取消・負数を検証')
  }
  const confirmed = header + ',当時情報の根拠,原資料参照番号,当時所管名,当時設備種別名\n'
    + first.replace('2025-', '2010-').replace('A,', 'D,') + ',confirmed,REF-1,旧所管,旧設備'
  check((await preview(request, confirmed)).status === 403, '原資料確認資格が必要')
  sql('UPDATE inspection_confirmation_grants SET allowed=1 WHERE user_id=1')
  const before = await preview(request, confirmed)
  sql("UPDATE inspection_confirmation_grants SET revision='changed' WHERE user_id=1")
  check((await before.save()).status === 409 && count() === 0, '原資料確認資格の版変更で保存しない')
  const valid = await preview(request, csv)
  check(valid.status === 200 && valid.body.includes('同名設備') && count() === 0, '確認では未登録')
  check((await valid.save()).status === 200 && count() === 3, '同一設備の複数点検・公園全体を別の履歴に保存')
  check(sql("SELECT equipment_id||':'||inspector_person_id||':'||duration_minutes FROM inspections WHERE result_code='observe'") === '2:2:0'
    && sql('SELECT count(*) FROM inspections WHERE duration_minutes IS NULL') === '1', '同名でもIDを使い、0分と空欄を区別')
  check((await valid.save()).status === 200 && count() === 3, '同じ要求の再送を重複登録しない')
  const again = await preview(other, csv)
  check((await again.save()).status === 200 && count() === 3, '別職員の再取込を重複登録しない')
  const source = await preview(request, confirmed)
  check((await source.save()).status === 200 && sql("SELECT confirmation_reference FROM inspections WHERE snapshot_source='confirmed'") === 'REF-1',
    '原資料確認済みの根拠を保存')
  sql('UPDATE inspection_confirmation_grants SET allowed=0 WHERE user_id=1')
  check((await source.save()).status === 403 && count() === 4, '確定済みでも再送時に資格を再確認')
  check(sql('PRAGMA foreign_key_check') === '', '参照整合性を維持')
  console.log(`history-inspection: ${checks} 件検証`)
} finally {
  await app.dispose()
}

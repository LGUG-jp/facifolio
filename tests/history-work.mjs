import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture()
const { sql, actors: [{ request }] } = app
const page = 'history-import&domain=park&department_id=1&kind=work_log'
const header = '移行元履歴ID,台帳ID,版,操作,設備ID,作業日,作業種別ID,作業員ID一覧,時間分,状態,内容'
const first = 'A,1,1,登録,2,2025-05-04,1,1|2,10,done,除草'
const csv = [header, first, 'B,1,1,登録,,2025-05-05,1,2,,ongoing,清掃'].join('\n')
const count = () => Number(sql('SELECT count(*) FROM work_logs'))
let checks = 0
function check(value, message) {
  if (!value) throw Error(message)
  checks++
}

async function preview(csv) {
  const csrf = hidden((await request(page)).body, 'csrf')
  const response = await request(page, { action: 'preview', csrf, csv })
  return { ...response, save: () => request(page, { action: 'save', csrf, key: hidden(response.body, 'key'), csv }) }
}

try {
  sql("UPDATE history_import_grants SET allowed=1 WHERE feature='work_log' AND user_id=1")
  sql(`INSERT INTO template_applications VALUES ('common',1,'2026-01-01','setup',3,'fixture'),
    ('park',3,'2026-01-01','setup',3,'fixture')`)
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('common','common.cut','work_type','草刈り'),('park','park.etype.bench','equipment_type','ベンチ')`)
  sql(`INSERT INTO persons(name,kind,can_work,can_inspect) VALUES
    ('同名','internal',1,1),('同名','external',1,0),('点検者','internal',0,1)`)
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at) VALUES
    (1,'同名設備',2,2,'new',1,'2025-01-01'),(1,'同名設備',2,2,'new',1,'2025-01-01')`)
  sql('UPDATE work_batch_grants SET allowed=1 WHERE user_id=1')
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,installed_on,transferred_on,created_by,created_at)
    VALUES (1,'移設設備',2,1,'transfer','2025-05-01','2025-05-04',1,'2025-06-01')`)
  const moved = first.replace('登録,2,', '登録,3,')
  for (const date of ['2025-04-30', '2025-05-03']) {
    check((await preview(header + '\n' + moved.replace('2025-05-04', date))).status === 422, '設置・移設より前の作業を拒否')
  }
  check((await preview(header + '\n' + moved)).status === 200, '移設当日の作業を許可')
  for (const bad of [first.replace('A,1', 'A,2'), first.replace('1|2', '1|1'), first.replace('1|2', '1|3'),
    first.replace('done', 'invalid'), first.replace('登録', '取消'), first.replace('10,done', '1441,done')]) {
    check([404, 422].includes((await preview(header + '\n' + bad)).status) && count() === 0, '所属・重複・作業資格・状態・取消・時間を検証')
  }
  const confirmed = header + ',当時情報の根拠,原資料参照番号,当時所管名,当時設備種別名\n'
    + first.replace('2025-', '2010-').replace('A,', 'D,') + ',confirmed,REF-1,旧所管,旧設備'
  check((await preview(confirmed)).status === 403, '原資料確認資格が必要')
  sql('UPDATE work_confirmation_grants SET allowed=1 WHERE user_id=1')
  const source = await preview(confirmed)
  check((await source.save()).status === 200 && sql("SELECT confirmation_reference FROM work_logs WHERE snapshot_source='confirmed'") === 'REF-1',
    '原資料確認済みの根拠を保存')
  const before = await preview(csv)
  sql("UPDATE work_batch_grants SET revision='changed' WHERE user_id=1")
  check((await before.save()).status === 409 && count() === 1, '一括登録資格の版変更で保存しない')
  const valid = await preview(csv)
  check(valid.status === 200 && valid.body.includes('同名設備') && count() === 1, '確認では未登録')
  check((await valid.save()).status === 200 && count() === 3, '1作業1行で設備・公園全体を別の履歴に保存')
  check(sql(`SELECT count(*) FROM work_logs l JOIN work_log_workers w ON l.id=w.work_log_id
    WHERE l.equipment_id=2 AND l.work_on='2025-05-04' AND l.duration_minutes=10`) === '2'
    && sql('SELECT count(*) FROM work_logs WHERE duration_minutes IS NULL') === '1', '同名設備・作業員をIDで識別し、時間未入力を維持')
  check((await valid.save()).status === 200 && count() === 3, '同じ要求の再送を重複登録しない')
  const again = await preview(csv)
  check((await again.save()).status === 200 && count() === 3, '再取込を重複登録しない')
  const single = await preview([header, 'C,1,1,登録,,2025-05-06,1,2,5,done,清掃'].join('\n'))
  check((await single.save()).status === 200, '公園全体の作業を移行')
  sql("UPDATE work_logs SET equipment_id=2,version=version+1 WHERE work_on='2025-05-06'")
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  check((await single.save()).status === 404, '訂正後の設備が非公開なら再送を拒否')
  check((await preview([header, 'C,1,1,登録,,2025-05-06,1,2,5,done,清掃'].join('\n'))).status === 404, '再取込も拒否')
  sql("DELETE FROM feature_limits WHERE feature='equipment'")
  sql('UPDATE work_batch_grants SET allowed=0 WHERE user_id=1')
  check((await valid.save()).status === 403 && count() === 4, '確定済みでも再送時に一括登録資格を再確認')
  check(sql('PRAGMA foreign_key_check') === '', '参照整合性を維持')
  console.log(`history-work: ${checks} 件検証`)
} finally {
  await app.dispose()
}

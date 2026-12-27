import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 3)
const { sql, actors: [{ request }, { request: other }, { request: viewer }] } = app
let checks = 0
function check(value, reason) {
  if (!value) throw Error(reason)
  checks++
}
const scope = '&department_id=1&id=1'
const entry = 'inspections' + scope
const history = 'inspection-history' + scope
const count = () => Number(sql('SELECT count(*) FROM inspections'))
const payload = async (actor, ids, changes = {}) => {
  const { body } = await actor(entry)
  const rows = ids.map(id => ({
    target: String(id), revision: body.match(new RegExp('data-target="' + id + '"[^>]*data-revision="([0-9-]+)"'))?.[1],
    result: 'normal', finding: '', action: '', minutes: '', playground: '',
  }))
  return { key: hidden(body, 'key'), csrf: hidden(body, 'csrf'), department_id: '1', id: '1', type: '3',
    inspector: '点検員甲', inspected_on: '2026-03-31', rows: JSON.stringify(rows), confirmed: '1', ...changes }
}
const post = (actor, data, action = 'preview') => actor('inspections', { ...data, action })
const save = (data, actor = request) => post(actor, data, 'save')
const changeRow = (data, index, patch) => {
  const rows = JSON.parse(data.rows)
  Object.assign(rows[index], patch)
  return { ...data, rows: JSON.stringify(rows) }
}
try {
  sql("INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',5,'fixture')")
  sql(`INSERT INTO master_items(domain,template_key,category,name,semantic_role,transfer_rule) VALUES
    ('park','park.etype.playground','equipment_type','改名した器具','playground_target','required'),
    ('park','park.etype.bench','equipment_type','遊具',NULL,NULL),
    ('park','park.itype.daily','inspection_type','日常点検',NULL,NULL),
    ('park','park.itype.periodic','inspection_type','定期点検',NULL,NULL),
    ('park','park.ptype.slide','playground_type','すべり台',NULL,NULL)`)
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE facilities SET department_id=2,name='権限外公園' WHERE id=3")
  sql(`WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<12)
    INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    SELECT CASE WHEN i=12 THEN 3 ELSE 1 END, '設備名' || i, CASE WHEN i=11 THEN 2 ELSE 1 END,
      3,'new',1,'2025-03-01' FROM n`)
  const detail = await request('parks' + scope + '&q=公園')
  check(detail.body.includes('点検を登録') && detail.body.includes('点検履歴'), '公園詳細から開始')
  const form = await request(entry + '&q=公園&layout=01-123')
  check(form.status === 200 && form.body.includes('layout=01-123') && form.body.includes('公園1')
    && !form.body.includes('設備名12') && !form.body.includes('class="panes"'), '点検専用画面と復帰情報')
  check((form.body.match(/data-group="play"/g) || []).length === 10 && !form.body.includes('value="normal" selected')
    && !form.body.includes(' checked'), '名称と数量に依存せず10件、初期値なし')
  check((await viewer(entry)).status === 403 && !(await viewer('parks' + scope)).body.includes('点検を登録'), '閲覧者への登録拒否')
  check((await viewer(history)).status === 200 && (await request('inspection-history&department_id=2&id=3')).status === 404,
    '閲覧権限と現所管')
  check((await request(history + '&target=12')).status === 404 && (await request(history + '&target=999')).status === 404,
    '直接指定で存在を開示しない')
  const initial = await payload(request, [1, 2, 3, 4, 5, 6, 7, 8])
  const batch = changeRow(initial, 0, { finding: '<摩耗>', action: '確認中', minutes: '15', playground: '5', result: 'observe' })
  check((await save(batch)).status === 409 && !count(), '確認の省略を拒否')
  check((await post(request, { ...batch, csrf: 'bad' })).status === 403, 'CSRF')
  for (const [patch, reason] of [
    [{ result: '' }, '結果なし'], [{ minutes: '-1' }, '負の時間'], [{ minutes: '2.5' }, '小数'],
    [{ target: '1' }, '対象の重複'], [{ playground: '3' }, '遊具種別の分類違い'], [{ finding: '長'.repeat(1001) }, '長すぎる指摘'],
  ]) {
    check((await post(request, changeRow(batch, 7, patch))).status === 422 && !count(), reason)
  }
  check((await post(request, { ...batch, inspected_on: '2026-02-29' })).status === 422, '存在しない日付')
  check((await post(request, { ...batch, rows: '[]' })).status === 422, '選択なし')
  const invalid = changeRow(changeRow(batch, 2, { minutes: 'n/a', result: '' }), 6, { action: '長'.repeat(1001) })
  const errors = JSON.parse((await post(request, invalid)).body).latest.errors
  check(errors.length === 2 && errors[0].issues['minutes-3'] && errors[0].issues['result-3']
    && errors[1].issues['action-7'], '複数行と複数列の誤りを一度に抽出')
  const denied = await save(changeRow(batch, 7, { target: '12' }))
  check(denied.status === 404 && !denied.body.includes('設備名12') && !count(), '他部署設備の混入を拒否')
  sql("UPDATE facilities SET name='改名公園',version=version+1 WHERE id=1")
  sql("UPDATE master_items SET name='改名すべり台' WHERE id=5")
  const current = JSON.parse((await post(request, batch)).body)
  check(current.park === '改名公園' && current.targets[1].type === '改名すべり台'
    && current.type === '日常点検' && current.inspector === '点検員甲', '確認時の公園・遊具・点検種別と点検者を表示')
  sql("UPDATE master_items SET name='すべり台' WHERE id=5")
  check((await save(batch)).error === 'VERSION_CONFLICT' && !count(), '確認後に遊具種別名が変わった場合は再確認')
  check((await post(request, batch)).status === 200, '選択8件を確認')
  check((await save(changeRow(batch, 0, { finding: '変更' }))).status === 409 && !count(), '確認後の改変を拒否')
  sql(`CREATE TRIGGER fail_batch BEFORE INSERT ON inspections WHEN NEW.equipment_id=5
    BEGIN SELECT RAISE(ABORT,'stop'); END`)
  check((await save(batch)).status === 500 && !count() && sql('SELECT count(*) FROM inspection_batches') === '0'
    && sql('SELECT count(*) FROM inspection_persons') === '0' && sql('SELECT version FROM equipments WHERE id=1') === '1'
    && sql("SELECT count(*) FROM audit_events WHERE action='inspection.create'") === '0', '5件目の失敗で分類・点検者・履歴・監査・再送結果を取消')
  sql('DROP TRIGGER fail_batch')
  const saved = await save(batch)
  check(saved.status === 200 && JSON.parse(saved.body).saved === 8 && count() === 8, '全件再試行')
  check((await save(batch)).status === 200 && count() === 8
    && sql("SELECT count(*) FROM audit_events WHERE action='inspection.create'") === '8', '再送で重複なし')
  check((await save({ ...batch, type: '4' })).error === 'IDEMPOTENCY_CONFLICT', '異なる内容で再送')
  const report = (await request(history + '&group=play')).body
  check(report.includes('8 / 10件（80%）') && (report.match(/未点検/g) || []).length === 2, '8件だけを数える')
  check(report.includes('&lt;摩耗&gt;') && report.includes('確認中') && report.includes('点検員甲') && report.includes('15'),
    '指摘・対応・点検者・時間とHTMLエスケープ')
  check((await request(history + '&playground=5&type=3&person=1')).body.includes('点検履歴（1件）'), '独立した絞り込み')
  check((await request(history + '&from=2026-04-01')).body.includes('0 / 10件（0%）'), '年度境界')
  check((await request('inspection-history&department_id=1&id=2&group=play')).body.includes('対象なし'), '分母0')
  const staleType = JSON.parse((await post(request, {
    ...batch, key: hidden((await request(entry)).body, 'key'),
  })).body)
  check(staleType.latest.errors[0].current.type_name === 'すべり台', '競合時に先行登録者が設定した遊具種別を表示')
  const second = await payload(request, [1, 0, 11], { type: '4', person: '1', inspector: '' })
  check((await post(request, second)).status === 200 && (await save(second)).status === 200 && count() === 11, '同日の複数回・公園・他設備')
  const summary = (await request(history)).body
  check(summary.includes('8 / 10件（80%）') && summary.includes('公園全体　1 / 1件') && summary.includes('その他の設備　1 / 1件')
    && summary.indexOf('異常なし') < summary.indexOf('要経過観察'), '最新と履歴、対象別の重複排除')
  check((await request(history + '&target=11')).body.includes('点検履歴（1件）'), '遊具以外も保持')
  const stale = await payload(request, [9, 2])
  const first = await payload(other, [2])
  check((await post(request, stale)).status === 200 && (await post(other, first)).status === 200
    && (await save(first, other)).status === 200, '別接続からの登録')
  const conflict = await save(stale)
  check(conflict.error === 'VERSION_CONFLICT' && JSON.parse(conflict.body).field === 'select-2'
    && sql('SELECT count(*) FROM inspections WHERE equipment_id=9') === '0', '末尾の競合でも全件取消')
  const retry = JSON.parse((await save(batch)).body)
  check(retry.revisions[2] === JSON.parse(saved.body).revisions[2]
    && retry.revisions[2] !== JSON.parse(conflict.body).latest.errors[0].current.revision,
  '再送時点の他者の更新を次回入力の確認済みの版にしない')
  check(JSON.parse(conflict.body).latest.errors[0].current.last.result === '異常なし', '競合した設備の比較用最新結果')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=1")
  check((await save(stale)).status === 403 && (await save(batch)).status === 403, '保存時と再送時の失効')
  sql("UPDATE user_department_roles SET role='staff' WHERE user_id=1")
  const locked = await app.withLock('IMMEDIATE', () => save(stale))
  check(locked.status === 503 && locked.error === 'DB_BUSY_RETRYABLE', 'ロックと版競合を区別')
  const old = await payload(request, [9, 1])
  check((await post(request, old)).status === 200, '移設前に確認')
  sql('UPDATE equipment_transfer_grants SET allowed=1 WHERE user_id=1')
  const move = await request('equipment' + scope + '&mode=move&equipment_id=1')
  const transfer = { id: '1', department_id: '1', equipment_id: '1', mode: 'move', destination_id: '2',
    expected_version: hidden(move.body, 'expected_version'), type_version: hidden(move.body, 'type_version'),
    csrf: hidden(move.body, 'csrf'), key: hidden(move.body, 'key'), record_source: '1', confirm: '1', reason: '試験' }
  check((await request('equipment', { ...transfer, transferred_on: '2026-03-30' })).status === 422, '点検前への移設を拒否')
  check((await request('equipment', { ...transfer, transferred_on: '2026-04-01' })).status === 303, '移設')
  check((await save(old)).error === 'DELETED_CONFLICT' && count() === 12, '保存前の移設で取消')
  check((await request(history + '&target=1')).body.includes('点検履歴（2件）')
    && (await request('inspection-history&department_id=1&id=2&target=13')).body.includes('点検履歴（0件）'), '過去の所属を維持')
  const incoming = await payload(request, [13], { id: '2', rows: JSON.stringify([{ target: '13', revision: '1-1-0', result: 'normal' }]) })
  check((await post(request, incoming)).status === 422 && sql('SELECT playground_type_id FROM equipments WHERE id=13') === '5',
    '移設前の点検を新公園に登録できず種別を引き継ぐ')
  const moveAgain = await request('equipment&department_id=1&id=2&mode=move&equipment_id=13')
  const unknownDate = { ...transfer, id: '2', equipment_id: '13', destination_id: '1', transferred_on: '',
    expected_version: hidden(moveAgain.body, 'expected_version'), key: hidden(moveAgain.body, 'key') }
  check((await request('equipment', unknownDate)).status === 303, '日付不明の再移設')
  const back = await payload(request, [14])
  check((await post(request, back)).status === 422
    && (await post(request, { ...back, inspected_on: '2026-04-01' })).status === 200,
    '直近の移設日が不明でも、同じ所管でたどれる移設日より前に登録しない')
  sql("UPDATE master_items SET name='変更後',active=0 WHERE id=3")
  check((await request(history + '&type=3')).body.includes('日常点検') && (await post(request, old)).status === 422,
    '改名と無効化で過去の表示を維持')
  // 共通マスタの有無を独立した PHP プロセスで切り替え、候補と履歴の区別を確認する。
  const shared = app.php('-r', `
    require 'src/bootstrap.php';
    function domainAccess($db, $user, $domain, $feature) {
      return $domain === 'park' && $feature === 'inspection' && $user === 1 ? [1=>['role'=>'viewer']] : [];
    }
    function personCandidates($db, $role, $department) {
      return $role === 'inspector' && $department === 1 ? ['1'=>['name'=>'共通の点検員']] : [];
    }
    function masterCandidates($db, $category, $department) {
      return $category === 'inspection_type' && $department === 1 ? [4=>['id'=>4]] : [];
    }
    $db=connectDb(loadConfig());
    if (inspectionAccess($db,1)[1]['role'] !== 'viewer' || inspectionAccess($db,2)) exit(1);
    $park=findPark($db,1,1);
    $catalog=inspectionCatalog($db,$park);
    if ($catalog['playgrounds'][5]['active'] || $catalog['types'][3]['active']) exit(1);
    $row=['revision'=>$catalog['targets'][9]['revision'],'result'=>'observe'];
    $input=['inspected_on'=>'2026-04-01','type'=>'4','person'=>'m1'];
    $data=validateInspection($db,1,$input,$catalog,[9=>$row]);
    transaction($db,fn()=>insertInspections($db,$park,$catalog['targets'],$data,[1,1,newKey()],'fixture'));
    $catalog=inspectionCatalog($db,$park);
    echo json_encode([$catalog['candidates'],$catalog['people'],count(inspectionHistory($db,$park,$catalog,['person'=>'m1'])['history'])]);
  `)
  const [candidates, people, total] = JSON.parse(shared)
  check(candidates.m1 === '共通の点検員' && !candidates[1] && people[1] === '点検員甲' && total === 1,
    '共通マスタと単独版の同じ番号を混同せず、無効化した候補の履歴を維持')
  sql('UPDATE facilities SET department_id=2 WHERE id=1')
  check((await request(history)).status === 404 && (await save(batch)).status === 404
    && !(await request('inspection-history&department_id=1&id=2')).body.includes('点検員甲'), '所管変更後の履歴・再送・候補を拒否')
  console.log('inspections: ' + checks + ' 件検証')
} finally {
  await app.dispose()
}

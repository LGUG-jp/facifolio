import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'
import { editFixture, hidden } from './fixture.mjs'

// 配信する検索・集計処理に、実際の HTTP 応答に含まれる権限内の明細だけを渡す。
const sandbox = {}
runInNewContext(readFileSync('public/assets/repairs.js', 'utf8'), sandbox)
const app = await editFixture(3, 3)
const { sql, actors: [staff, { request: other }, { request: viewer }] } = app
const request = staff.request
const park = 'repairs&domain=park'
const facility = 'repairs&domain=facility'
let checks = 0
function check(value, label) {
  assert.ok(value, label)
  checks++
}
function records(response) {
  assert.equal(response.status, 200)
  const raw = response.body.match(/data-repairs="([^"]+)"/)[1]
  return JSON.parse(raw.replaceAll('&quot;', '"').replaceAll('&#039;', "'")
    .replaceAll('&lt;', '<').replaceAll('&gt;', '>').replaceAll('&amp;', '&')).records
}
function summary(data, filters, ids, yen) {
  const { rows, total } = sandbox.repairSummary(data, filters)
  assert.deepEqual(Array.from(rows, row => row.id).sort(), ids, JSON.stringify(filters))
  check(total === yen && total === rows.reduce((sum, row) => sum + BigInt(row.amount_yen), 0n),
    '集計と表示明細の一致 ' + JSON.stringify(filters))
}
async function form(fields = {}, actor = request, page = park) {
  const { body } = await actor(page)
  const tokens = { csrf: hidden(body, 'csrf'), key: hidden(body, 'key') }
  if (fields.operation === 'cancel') return { ...tokens, ...fields }
  return {
    ...tokens, operation: 'create', facility_id: '1', equipment_id: '',
    repaired_on: '2026-03-31', target_name: '園路', reason: 'ひび割れ', content: '舗装補修', vendor_id: '1',
    amount_yen: '12000', ...fields,
  }
}
const preview = (data, actor = request, page = park) => actor(page, { ...data, action: 'preview' })
const save = (data, actor = request, page = park) => actor(page, { ...data, action: 'save' })
async function commit(data, actor = request, page = park) {
  assert.equal((await preview(data, actor, page)).status, 200)
  const response = await save(data, actor, page)
  assert.equal(response.status, 200)
  return JSON.parse(response.body).record
}
const count = () => Number(sql('SELECT count(*) FROM repairs'))
try {
  sql(`INSERT INTO template_applications VALUES
    ('park',1,'2026-01-01','setup',1,'fixture'), ('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql(`INSERT INTO master_items(domain,template_key,category,name,semantic_role,transfer_rule) VALUES
    ('park','park.etype.playground','equipment_type','遊具','playground_target','required'),
    ('park','park.etype.bench','equipment_type','ベンチ',NULL,NULL),
    ('park','park.fixture','facility_type','街区公園',NULL,NULL)`)
  sql("INSERT INTO vendors(name) VALUES ('架空工務店'),('別課専用業者')")
  sql('INSERT INTO vendor_hidden VALUES (2,1)')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql('INSERT INTO memberships VALUES (2,2,1)')
  sql("INSERT INTO user_department_roles VALUES (2,2,'park','staff'),(1,1,'facility','staff')")
  sql("UPDATE facilities SET name='中央公園', management_no='A',type_master_id=3 WHERE id=1")
  sql("UPDATE facilities SET name='中央公園', management_no='B' WHERE id=2")
  sql("UPDATE facilities SET department_id=2,name='権限外公園' WHERE id=3")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'架空会館','架空会館',1,'2025-01-01')`)
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    VALUES (1,'すべり台',1,1,'new',1,'2025-01-01'),(2,'長椅子',2,1,'new',1,'2025-01-01')`)
  // 実行日に依存せず、修繕日当時の所管・種別の履歴有無を再現する。
  sql("UPDATE repair_facility_history SET effective_from='2025-01-01'")
  sql("UPDATE inspection_type_history SET effective_from='2025-01-01'")
  const detail = await request('parks&department_id=1&id=1')
  check(detail.body.includes('修繕履歴') && detail.body.includes('修繕を登録'), '公園詳細から履歴と登録を開く')
  const path = await form({ content: '舗装補修\n再塗装', reason: 'ひび割れ\n段差' })
  check((await request('repairs&domain=invalid')).status === 404, '不正領域を公園として扱わない')
  check((await preview({ ...path, facility_id: '' })).status === 422, '台帳未選択を識別')
  check((await preview({ ...path, work_order_id: '1' })).status === 400, '予約済みの案件IDは受け付けない')
  check((await preview({ ...path, csrf: 'bad' })).status === 403, 'CSRF 検証')
  check((await save(path)).status === 409 && !count(), '確認前の確定を拒否')
  for (const [field, value] of [
    ['amount_yen', ''], ['amount_yen', '-1'], ['amount_yen', '0.5'], ['amount_yen', '1e5'],
    ['amount_yen', '9223372036854775808'], ['repaired_on', '2026-02-29'], ['repaired_on', ''],
    ['target_name', '　'], ['content', '長'.repeat(1001)], ['reason', ''],
  ]) {
    const invalid = await preview({ ...path, [field]: value })
    check(invalid.status === 422 && JSON.parse(invalid.body).field === field, '入力欄の特定 ' + field)
  }
  check((await preview({ ...path, equipment_id: '2' })).status === 404, '同名でも所属の違う設備を拒否')
  check((await preview({ ...path, vendor_id: '2' })).status === 404, '非表示の業者を拒否')
  const retro = JSON.parse((await preview({ ...path, repaired_on: '2024-01-01' })).body).record
  check(retro.snapshot_source === 'unknown' && !retro.department_name_at_event && !retro.type_name_at_event,
    '導入前の当時情報は最古の履歴で確定しない')
  const confirmed = JSON.parse((await preview(path)).body).record
  check(confirmed.facility_name === '中央公園' && confirmed.equipment_id === null
    && confirmed.target_name === '園路' && confirmed.amount_yen === '12000' && !count(), '園路補修の対象と金額を確認')
  check((await save({ ...path, amount_yen: '0' })).status === 409 && !count(), '確認後の金額改変を拒否')
  assert.equal((await preview(path)).status, 200)
  const busy = await app.withLock('IMMEDIATE', () => save(path))
  check(busy.status === 503 && busy.error === 'DB_BUSY_RETRYABLE' && !count(), 'ロック超過時は未保存')
  sql(`CREATE TRIGGER fail_repair BEFORE INSERT ON audit_events WHEN NEW.action='repair.create'
    BEGIN SELECT RAISE(ABORT,'stop'); END`)
  check((await save(path)).status === 500 && !count(), '監査失敗で修繕・再送結果も取り消す')
  sql('DROP TRIGGER fail_repair')
  const twice = await Promise.all([save(path), request(park, { ...path, action: 'save' }, app.actors[1].host)])
  check(twice.every(r => r.status === 200 && JSON.parse(r.body).record.id === 1) && count() === 1
    && sql("SELECT count(*) FROM audit_events WHERE action='repair.create'") === '1', '別接続からの二重送信と監査の一意性')
  check((await save({ ...path, amount_yen: '1' })).error === 'IDEMPOTENCY_CONFLICT', '別内容の再送を拒否')

  const play = { equipment_id: '1', repaired_on: '2026-04-01', target_name: '遊具', content: '塗装', amount_yen: '8000' }
  const slide = await commit(await form(play))
  const bench = await commit(await form({ facility_id: '2', equipment_id: '2', target_name: '腰掛け',
    content: '座板交換', amount_yen: '5000', vendor_id: '' }))
  check(slide.equipment_name === 'すべり台' && bench.vendor_id === null && count() === 3, '設備指定と業者未指定')
  check(slide.snapshot_source === 'historical' && slide.department_name_at_event === '公園課'
    && slide.type_name_at_event === '街区公園' && slide.equipment_type_name_at_event === '遊具', '修繕時点の所管・種別を保持')
  check(bench.snapshot_source === 'historical' && bench.type_unset_at_event === 1
    && bench.type_name_at_event === null, '種別未設定の公園でも当時の履歴を保持')
  const estimate = await preview(await form({ facility_id: '2', source: 'estimated' }))
  check(estimate.status === 200 && JSON.parse(estimate.body).record.snapshot_source === 'historical',
    '未設定の種別は最古の履歴から推定しない')
  const all = records(await request(park))
  const byId = [...all].sort((a, b) => a.id - b.id)
  const { rows } = sandbox.repairSummary(byId)
  const voids = sandbox.repairSummary(byId.map(record => ({ ...record, record_status: 'void' })))
  check(rows.map(r => r.id).join() === '2,3,1' && voids.cancelled.map(r => r.id).join() === '2,3,1'
    && voids.total === 0n, '有効・取消一覧とも修繕日、同日は修繕IDの降順。取消は合計外')
  summary(all, {}, [1, 2, 3], 25000n)
  summary(all, { facility_id: '1' }, [1, 2], 20000n)
  summary(all, { year: '2025' }, [1, 3], 17000n)
  summary(all, { year: '2026' }, [2], 8000n)
  const period = { year: '2026', from: '2026-03-31', to: '2026-04-01' }
  check(sandbox.repairPeriod(period) === '2026年度 ／ 2026-03-31 ～ 2026-04-01'
    && sandbox.repairSummary(all, period).total === 8000n, '日付範囲と年度の両方を示し、重なる期間だけを集計')
  summary(all, { repaired_on: '2026-04-01', equipment_id: '1' }, [2], 8000n)
  summary(all, { type: '3' }, [1, 2], 20000n)
  summary(all, { equipment_id: '0' }, [1], 12000n)
  summary(all, { from: '2026-03-31', to: '2026-03-31', q: '交換' }, [3], 5000n)
  summary(all, { q: '架空工務店' }, [1, 2], 20000n)
  check(all.some(r => r.id === 1 && r.content === path.content && r.reason === path.reason), '理由と修繕内容の改行を保存')
  const correction = { ...play, operation: 'correct', repair_id: '2', version: '1', change_reason: '金額誤記\n伝票確認済み', amount_yen: '9000' }
  check((await preview(await form(correction))).status === 403, '登録権限だけでは訂正不可')
  sql(`INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation)
    VALUES (1,1,1,2026,'correct'), (2,1,1,2026,'correct'), (1,1,2,2025,'cancel')`)
  sql(`INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation)
    VALUES (1,1,2,2025,'correct'), (1,1,2,2025,'confirm')`)
  const evidence = await preview(await form({ facility_id: '2', equipment_id: '2', operation: 'correct',
    repair_id: '3', version: '1', change_reason: '内容変更', source: 'confirmed',
    confirmation_reference: '架空資料', type_name_at_event: '上書き不可' }))
  const prior = JSON.parse(evidence.body).record
  check(prior.snapshot_source === 'historical' && prior.type_name_at_event === null,
    '同日訂正で原資料確認資格があっても、履歴上の種別未設定を上書きしない')
  const first = await form(correction)
  check((await preview({ ...first, repaired_on: '2026-03-31' })).status === 403, '移動先の年度にも訂正資格が必要')
  const stale = await form({ ...correction, amount_yen: '8500' }, other)
  check((await preview({ ...first, change_reason: '' })).status === 422, '訂正理由が必須')
  assert.equal((await preview(stale, other)).status, 200)
  const corrected = await commit(first)
  const conflict = await save(stale, other)
  check(corrected.version === 2 && conflict.error === 'VERSION_CONFLICT'
    && JSON.parse(conflict.body).latest.amount_yen === '9000', '他者の先行訂正と競合したら最新値を返す')
  check((await save(first)).status === 200 && sql('SELECT version FROM repairs WHERE id=2') === '2', '訂正の再送')
  summary(records(await request(park)), {}, [1, 2, 3], 26000n)
  const cancellation = { operation: 'cancel', facility_id: '2', repair_id: '3', version: '1', change_reason: '重複申請' }
  const cancel = await form(cancellation)
  const concurrent = await form(cancellation)
  assert.equal((await preview(concurrent)).status, 200)
  check((await preview({ ...cancel, change_reason: '　' })).status === 422, '取消理由が必須')
  assert.equal((await preview(cancel)).status, 200)
  sql(`CREATE TRIGGER fail_cancel BEFORE INSERT ON audit_events WHEN NEW.action='repair.cancel'
    BEGIN SELECT RAISE(ABORT,'stop'); END`)
  check((await save(cancel)).status === 500 && sql("SELECT count(*) FROM repairs WHERE id=3 AND version=1 AND record_status='active'") === '1',
    '取消監査の失敗で版と有効状態も戻る')
  sql('DROP TRIGGER fail_cancel')
  const cancelled = JSON.parse((await save(cancel)).body).record
  check(cancelled.record_status === 'void' && cancelled.version === 2 && count() === 3
    && (await save(cancel)).status === 200, '取消を再送しても元の明細を保持')
  const voided = await save(concurrent)
  check(voided.error === 'DELETED_CONFLICT' && JSON.parse(voided.body).latest.record_status === 'void',
    '別操作で取消済みになった場合は版競合と区別')
  summary(records(await request(park)), {}, [1, 2], 21000n)
  check(sql(`SELECT count(*) FROM audit_events WHERE user_id=1 AND occurred_at<>'' AND (
    (action='repair.correct' AND target_id=2 AND json_extract(details,'$.change_reason')='金額誤記'||char(10)||'伝票確認済み'
      AND CAST(json_extract(details,'$.before.amount_yen') AS INTEGER)=8000
      AND CAST(json_extract(details,'$.after.amount_yen') AS INTEGER)=9000)
    OR (action='repair.cancel' AND target_id=3 AND json_extract(details,'$.change_reason')='重複申請'
      AND json_extract(details,'$.before.record_status')='active'
      AND json_extract(details,'$.after.record_status')='void'))`) === '2', '変更前後・訂正取消理由・実行者・日時の監査')

  const pending = await form({ ...correction, version: '2', amount_yen: '9100' })
  assert.equal((await preview(pending)).status, 200)
  sql("DELETE FROM repair_grants WHERE operation='correct' AND user_id=1")
  check((await save(pending)).status === 403 && (await save(first)).status === 403
    && sql('SELECT amount_yen FROM repairs WHERE id=2') === '9000', '訂正資格失効後は保存と再送を拒否')
  check(sql("SELECT count(*) FROM audit_events WHERE user_id=1 AND action='repair.denied'") === '2',
    '確定・再送の権限拒否をロールバック後にも記録')
  summary(records(await viewer(park)), {}, [1, 2], 21000n)
  const readOnly = { ...path, csrf: hidden((await viewer('parks')).body, 'csrf') }
  check((await preview(readOnly, viewer)).status === 403 && (await save(readOnly, viewer)).status === 403,
    '閲覧者は確認・確定不可')
  const pendingPath = await form()
  assert.equal((await preview(pendingPath)).status, 200)
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=1 AND domain='park'")
  check((await save(pendingPath)).status === 403 && (await save(path)).status === 403 && count() === 3,
    '編集中の降格を確定・再送時に再検証')
  sql("UPDATE user_department_roles SET role='staff' WHERE user_id=1 AND domain='park'")
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  const restricted = await request(park)
  summary(records(restricted), {}, [1], 12000n)
  check(!restricted.body.includes('すべり台') && !restricted.body.includes('&quot;9000&quot;')
    && (await preview(await form(play))).status === 404, '設備停止時は設備の修繕・金額を開示しない')
  sql("DELETE FROM feature_limits WHERE feature='equipment'")
  for (const department of ['1', 'NULL']) {
    sql(`INSERT INTO feature_limits VALUES ('park','repair',${department})`)
    check((await request(park)).status === 404 && (await viewer(park)).status === 404
      && !(await request('parks&department_id=1&id=1')).body.includes('修繕履歴')
      && (await save(path)).status === 404 && (await request(facility)).status === 200, '部署・自治体での領域別停止 ' + department)
    sql("DELETE FROM feature_limits WHERE feature='repair'")
  }
  const hall = await form({ facility_id: '4', target_name: '会館全体', amount_yen: '0' }, request, facility)
  const zero = await commit(hall, request, facility)
  check(zero.amount_yen === '0' && zero.equipment_id === null, '施設全体の修繕費0円を空欄と区別')
  check(zero.snapshot_source === 'historical' && zero.type_unset_at_event === 1, '施設でも未設定を履歴として保持')
  sql("INSERT INTO classification_history(facility_id,recorded_at) VALUES (4,'2023-01-01')")
  const historicalHall = await form({ facility_id: '4', repaired_on: '2024-01-01' }, request, facility)
  const historicalPreview = await preview(historicalHall, request, facility)
  assert.equal(historicalPreview.status, 200)
  const partial = JSON.parse(historicalPreview.body).record
  check(partial.snapshot_source === 'unknown' && partial.type_unset_at_event === 1
    && sandbox.repairType(partial) !== sandbox.repairType(retro), '分類履歴のみ残るときは所管不明、種別未設定として区別する')
  summary(records(await request(facility)), {}, [4], 0n)
  check((await request(park + '&facility_id=4')).status === 404 && (await request(facility + '&facility_id=1')).status === 404
    && (await other(facility)).status === 404 && (await preview(hall)).status === 404, '公園と施設の領域分離・直接指定')
  const secret = await form({ facility_id: '3', target_name: '別課限定', vendor_id: '2', amount_yen: '987654321' }, other)
  await commit(secret, other)
  const wrongRecord = await preview({ ...pending, repair_id: '5' })
  check(wrongRecord.status === 404 && !wrongRecord.body.includes('987654321'), '権限内の施設と権限外の履歴 ID を組み合わせても非開示')
  const own = await request(park)
  summary(records(own), {}, [1, 2], 21000n)
  summary(records(await other(park)), {}, [1, 2, 5], 987675321n)
  check(!/別課限定|別課専用業者|権限外公園|987654321|会館全体/.test(own.body), '他部署・他領域の候補や明細を応答に含めない')
  for (const id of ['3', '999']) {
    const denied = await request(park + '&facility_id=' + id)
    check(denied.status === 404 && !denied.body.includes('987654321')
      && (await preview({ ...pendingPath, facility_id: id })).status === 404, '権限外と不存在を区別しない ' + id)
  }
  sql('UPDATE equipment_transfer_grants SET allowed=1 WHERE user_id=1')
  const move = await request('equipment&department_id=1&id=1&mode=move&equipment_id=1')
  const transfer = { id: '1', department_id: '1', equipment_id: '1', mode: 'move', destination_id: '2',
    expected_version: hidden(move.body, 'expected_version'), type_version: hidden(move.body, 'type_version'),
    csrf: hidden(move.body, 'csrf'), key: hidden(move.body, 'key'), record_source: '1', confirm: '1', reason: '架空試験' }
  check((await request('equipment', { ...transfer, transferred_on: '2026-03-31' })).status === 422, '最終修繕日前への移設を拒否')
  check((await request('equipment', { ...transfer, transferred_on: '2026-04-02' })).status === 303, '遊具を公園Bへ移設')
  const after = await form({ ...play, facility_id: '2', equipment_id: '3', amount_yen: '9007199254740993' })
  check((await preview(after)).status === 422, '移設日前の修繕を移設先に登録しない')
  await commit({ ...after, repaired_on: '2026-04-03' })
  sql("UPDATE vendors SET name='新業者名',active=0 WHERE id=1")
  sql("UPDATE facilities SET name='旧園廃止',status='retired' WHERE id=1")
  const saved = records(await request(park))
  summary(saved, { facility_id: '1' }, [1, 2], 21000n)
  summary(saved, { facility_id: '2' }, [6], 9007199254740993n)
  check(saved.some(r => r.id === 2 && r.equipment_id === 1 && r.facility_name === '中央公園'
    && r.vendor_name === '架空工務店'), '移設元の撤去・廃止、業者の改名・無効化後も履歴を保存')
  const invalidVendor = await form({ ...play, facility_id: '2', equipment_id: '3', repaired_on: '2026-04-03' })
  check((await preview(invalidVendor)).status === 404, '無効業者を新規指定できない')
  sql('UPDATE facilities SET department_id=2 WHERE id=1')
  check((await save(path)).status === 404 && (await request(park + '&facility_id=1')).status === 404,
    '旧所管に再送結果・履歴を返さない')
  summary(records(await request(park)), {}, [6], 9007199254740993n)
  await Promise.all(app.actors.map(actor => app.stop(actor.host)))
  const restarted = await app.serve()
  const persisted = records(await other(park, undefined, restarted))
  check(persisted.find(r => r.id === 2).department_name_at_event === '公園課', '所管変更前の修繕の当時情報を維持')
  summary(persisted, { year: '2026' }, [2, 6], 9007199254749993n)
  summary(persisted, { q: '舗装補修', facility_id: '1' }, [1], 12000n)
  check(sql("SELECT count(*) FROM repairs WHERE work_order_id IS NOT NULL OR typeof(amount_yen)<>'integer'") === '0'
    && sql('PRAGMA foreign_key_check') === '', '工事案件なし・整数保存・参照整合性')
  console.log('repairs: ' + checks + ' 件検証')
} finally {
  await app.dispose()
}

import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3)
const { sql, actors: [{ request: admin }, { request: staff }, { request: other }] } = app
const page = 'equipment-type'
const form = 'equipment&mode=new&id=1&department_id=1'
let checks = 0
function check(value, reason) {
  if (!value) throw Error(reason)
  checks++
}
function applyFields(response, action = 'apply') {
  return { action, csrf: hidden(response.body, 'csrf'), nonce: hidden(response.body, 'nonce') }
}
try {
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture')")
  sql(`INSERT INTO master_items(domain,template_key,category,name,semantic_role) VALUES
    ('park','park.etype.playground','equipment_type','遊具','playground_target'), ('park','park.ftype.block','facility_type','街区公園',NULL)`)
  sql('UPDATE users SET is_admin=1 WHERE id IN (1,3)')
  sql('UPDATE memberships SET active=0 WHERE user_id=3')
  const create = { action: 'preview', name: '街区公園', active: '1', sort_order: '2', csrf: hidden((await admin(page)).body, 'csrf') }
  const first = { ...create, type_master_id: '1', expected_version: '1', name: '大型遊具', sort_order: '5' }
  check((await staff(page)).status === 403 && (await staff(page, { ...create, csrf: hidden((await staff('parks')).body, 'csrf') })).status === 403,
    '業務権限では種別を管理できない')
  check((await admin(page + '&type_master_id=2')).status === 404, '別カテゴリを操作できない')
  check((await admin(page, { ...create, csrf: '' })).status === 403, 'プレビューでCSRFを確認')
  check((await admin(page, { ...first, active: '0' })).status === 422, '最後の有効な種別を無効化できない')
  for (const patch of [{ name: '　' }, { name: '種'.repeat(101) }, { sort_order: '-1' }, { active: '0' }]) {
    check((await admin(page, { ...create, ...patch })).status === 422, `種別追加時の不正値 ${Object.keys(patch)[0]}`)
  }
  const duplicate = await admin(page, { ...create, name: '遊具', sort_order: '-1' })
  check(duplicate.status === 422 && duplicate.error === 'BUSINESS_DUPLICATE'
    && duplicate.body.includes('href="#name"') && duplicate.body.includes('href="#sort_order"')
    && !duplicate.body.includes('href="#active"') && !duplicate.body.includes('この内容で確定'),
    '重複名と表示順の不正を同時に知らせ、追加画面の修正可能な欄だけへ案内する')
  const invalid = await admin(page, { ...first, name: '　', sort_order: '-1', active: '0' })
  check(invalid.status === 422 && invalid.body.includes('value="-1"') && invalid.body.includes('value="0" selected')
    && sql('SELECT version FROM master_items WHERE id=1') === '1', '複数の入力不備では更新せず、表示順と無効の選択を保持する')
  for (const [id, message] of [['name', '設備種別名を入力'], ['sort_order', '表示順は'], ['active', '少なくとも 1 件']]) {
    const control = invalid.body.match(new RegExp(`<(?:input|select)[^>]* id="${id}"[^>]*>`))?.[0]
    check(invalid.body.includes(`href="#${id}"`) && control?.includes('aria-invalid="true"')
      && control.includes(`aria-describedby="error-${id}"`)
      && new RegExp(`id="error-${id}">[^<]*${message}`).test(invalid.body), `要約から ${id} 欄へ移動でき、対応する説明を参照する`)
  }
  const preview = await app.withLock('IMMEDIATE', () => admin(page, create))
  check(preview.body.includes('この内容で確定') && sql("SELECT count(*) FROM master_items WHERE category='equipment_type'") === '1',
    '別カテゴリと同名は許可し、確認前は保存しない')
  check((await admin(page, { ...create, name: '' })).status === 422, '別タブの入力失敗で有効な確認を消さない')
  const revised = await admin(page, applyFields(preview, 'revise'))
  check(revised.body.includes('街区公園') && !revised.body.includes('この内容で確定') && (await admin(page, applyFields(preview))).status === 409,
    '戻って修正すると古い確認を失効')
  const stale = applyFields(await admin(page, create))
  const recent = applyFields(await admin(page, { ...create, name: '水路' }))
  const expired = await admin(page, { ...stale, name: create.name, sort_order: '2', active: '1' })
  check(expired.status === 409 && expired.body.includes('街区公園') && (await admin(page, { ...recent, action: 'revise' })).status === 200,
    '古いタブの確認を拒否して入力を返し、直近の確認は維持する')
  const posted = applyFields(await admin(page, create))
  const busy = await app.withLock('IMMEDIATE', () => admin(page, posted))
  check(busy.status === 503 && busy.body.includes(create.name) && hidden(busy.body, 'nonce') === posted.nonce,
    'ロック超過時は確認済みの種別名と同じ確認キーを保持')
  check((await admin(page, { ...posted, name: '変更していない名前', semantic_role: 'playground_target' })).status === 303
    && sql("SELECT count(*) FROM master_items WHERE category='equipment_type' AND name='街区公園' AND semantic_role IS NULL AND transfer_rule IS NULL") === '1',
    '確認済みの内容だけで一般種別を追加')
  check((await admin(page, posted)).status === 409 && (await admin(page, create)).error === 'BUSINESS_DUPLICATE', '再実行と同名の新規追加を拒否')
  const register = async () => {
    const response = await staff(form)
    return { id: '1', department_id: '1', mode: 'new', name: 'すべり台', type_master_id: '1', quantity: '1',
      key: hidden(response.body, 'key'), csrf: hidden(response.body, 'csrf') }
  }
  const old = await register()
  check((await staff('equipment', old)).status === 303, '改名前に設備登録')
  const pendingField = await admin(page, first)
  sql("INSERT INTO custom_field_definitions(template_key,target_entity,target_type_id,label,data_type) VALUES ('park.local.model','equipment',1,'型番','text')")
  check((await admin(page, applyFields(pendingField))).error === 'VERSION_CONFLICT', '確認後に対象種別の項目が増えたら再確認')
  const pendingInspection = await admin(page, first)
  sql("INSERT INTO master_items(domain,template_key,category,name) VALUES ('park','park.itype.daily','inspection_type','日常点検')")
  sql("INSERT INTO persons(name,kind,can_work,can_inspect) VALUES('点検員','internal',0,1)")
  sql("INSERT INTO inspection_batches(created_by,department_id,facility_id,idempotency_key,request_hash,created_at) VALUES(2,1,1,'batch','fixture','2026-04-02')")
  sql(`INSERT INTO inspections(batch_id,facility_id,equipment_id,type_id_at_event,inspection_type_id,inspector_person_id,inspector_name,
      inspected_on,result_code,finding,action_taken,inspection_type_name,snapshot_source,created_by,created_at)
    SELECT 1,1,1,1,id,1,'点検員','2026-04-01','normal','','','日常点検','historical',2,'2026-04-02'
      FROM master_items WHERE template_key='park.itype.daily'`)
  check((await admin(page, applyFields(pendingInspection))).error === 'VERSION_CONFLICT', '確認後に当時の種別を参照する点検が増えたら再確認')
  const rename = await admin(page, first)
  check(rename.body.includes('関連する追加項目</dt><dd>1 件') && rename.body.includes('分類履歴</dt><dd>1 件')
    && rename.body.includes('点検実績</dt><dd>1 件'),
    '設定と業務履歴の件数を表示')
  check(rename.body.includes('閲覧できる所管で 1 件') && rename.body.includes('大型遊具'), '改名前に閲覧範囲の影響件数を表示')
  const noAccess = await other(page, { ...first, csrf: hidden((await other(page)).body, 'csrf') })
  check(!noAccess.body.includes('分類履歴') && noAccess.body.includes('閲覧権限がないため非表示') && !noAccess.body.includes('すべり台'), '管理者だけには件数・設備名を開示しない')
  check((await staff('equipment', await register())).status === 303 && (await admin(page, applyFields(rename))).status === 409,
    '確認から反映の間に設備が増えたら再確認')
  const current = applyFields(await admin(page, first))
  sql('UPDATE users SET is_admin=0 WHERE id=1')
  check((await admin(page, current)).status === 403 && sql('SELECT version FROM master_items WHERE id=1') === '1', '保存直前に管理資格を再照合')
  sql('UPDATE users SET is_admin=1 WHERE id=1')
  sql(`CREATE TRIGGER audit_failure BEFORE INSERT ON audit_events WHEN NEW.action='equipment.type_save'
    BEGIN SELECT RAISE(ABORT, '失敗'); END`)
  check((await admin(page, applyFields(await admin(page, first)))).status === 500 && sql('SELECT name FROM master_items WHERE id=1') === '遊具',
    '監査失敗で改名を取消')
  sql('DROP TRIGGER audit_failure')
  check((await admin(page, applyFields(await admin(page, first)))).status === 303
    && sql("SELECT count(*) FROM master_items WHERE id=1 AND name='大型遊具' AND semantic_role='playground_target' AND version=2") === '1',
    '改名しても個体参照と遊具の意味を変更しない')
  const staleEdit = await admin(page, { ...first, name: '別名' })
  check(staleEdit.error === 'VERSION_CONFLICT' && staleEdit.body.includes('別名') && staleEdit.body.includes('大型遊具')
    && sql(`SELECT count(*) FROM audit_events WHERE action='equipment.type_conflict' AND user_id=1 AND target_id=1
      AND json_extract(details,'$.expected_version')=1 AND json_extract(details,'$.version')=2`) === '1',
    '確認に進む前の版競合でも入力と最新値を表示し対象・送信版・現在版を記録')
  const choices = (await staff(form)).body
  check(choices.includes('街区公園') && choices.indexOf('街区公園') < choices.indexOf('大型遊具'), '新規候補を設定した順序に切替')
  const revisedConflict = await other(page, applyFields(noAccess, 'revise'))
  check(revisedConflict.error === 'VERSION_CONFLICT' && revisedConflict.body.includes('大型遊具'), '確認中に別の管理者が変更したら戻る時も版競合を通知')
  sql("UPDATE equipment_transfer_grants SET allowed=1 WHERE user_id=2")
  sql("UPDATE master_items SET transfer_rule='required' WHERE id=1")
  const move = (await staff('equipment&mode=move&department_id=1&id=1&equipment_id=1')).body
  const transfer = { mode: 'move', id: '1', equipment_id: '1', department_id: '1', destination_id: '2', record_source: '1',
    reason: '更新', confirm: '1', type_version: hidden(move, 'type_version'), expected_version: hidden(move, 'expected_version'),
    key: hidden(move, 'key'), csrf: hidden(move, 'csrf') }
  const pending = await register()
  const disable = { ...first, active: '0', expected_version: '2' }
  const warning = await admin(page, disable)
  check(warning.body.includes('移設できなくなります') && warning.body.includes('閲覧できる所管で 2 件'), '無効化の影響範囲を確認')
  check((await admin(page, applyFields(warning))).status === 303 && !(await staff(form)).body.includes('大型遊具')
    && (await staff('equipment', pending)).status === 422, '無効化後に新規候補と入力中の登録の両方を拒否')
  check((await staff('equipment', transfer)).error === 'VERSION_CONFLICT'
    && sql('SELECT status FROM equipments WHERE id=1') === 'active', '無効化前に開いた移設フォームで撤去できない')
  check((await staff('parks&department_id=1&id=1')).body.includes('大型遊具（種別無効）') && (await staff('equipment', old)).status === 303,
    '既存設備の種別表示と保存済み結果を維持')
  check((await admin(page, { ...create, name: '大型遊具' })).error === 'BUSINESS_DUPLICATE', '無効な名称を別の種別に使い回さない')
  const outdated = await other(page, { ...first, csrf: hidden(noAccess.body, 'csrf'), active: '0', expected_version: '3', name: '小型遊具' })
  const enable = await admin(page, { ...first, expected_version: '3' })
  check((await admin(page, applyFields(enable))).status === 303 && (await staff(form)).body.includes('大型遊具')
    && sql("SELECT count(*) FROM audit_events WHERE action='equipment.type_save' AND target_id=1") === '3', '再有効化で同じIDを復帰し変更を監査')
  check((await other(page, applyFields(outdated))).error === 'VERSION_CONFLICT', '古い版の確定で他者の再有効化を取り消さない')
  check((await staff('equipment', { ...transfer, type_version: '4', record_source: '0' })).status === 422
    && (await staff('equipment', { ...transfer, type_version: '4' })).status === 303, '再有効化後も移設元必須を維持')
} finally {
  await app.dispose()
}
console.log(`equipment-types: ${checks} 件検証`)

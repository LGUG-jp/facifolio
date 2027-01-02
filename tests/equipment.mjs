import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 4)
const { sql, actors: [{ request }, { request: admin }, { request: viewer }] } = app
let checks = 0
function check(value, reason) {
  if (!value) throw Error(reason)
  checks++
}
const detail = id => `parks&department_id=1&id=${id}`
const form = (id, mode, source = '') => `equipment&department_id=1&id=${id}&mode=${mode}${source ? `&equipment_id=${source}` : ''}`
const save = fields => request('equipment', fields)
const settings = 'equipment-settings'
const csrf = r => hidden(r.body, 'csrf')
const key = r => hidden(r.body, 'key')
try {
  sql(`INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',2,'fixture'),
    ('common',1,'2026-01-01','setup',2,'fixture')`)
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('park','park.etype.bench','equipment_type','ベンチ・東屋'), ('park','park.ftype.block','facility_type','街区公園')`)
  sql('UPDATE users SET is_admin=1 WHERE id=2')
  sql('UPDATE memberships SET active=0 WHERE user_id=2')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  sql("INSERT INTO departments(name,effective_from) VALUES ('他部署','2020-01-01')")
  sql("UPDATE facilities SET department_id=2,name='他部署公園' WHERE id=4")
  const config = await admin(settings)
  check(config.status === 200 && config.body.includes('未設定') && config.body.includes('staff1')
    && !config.body.includes('staff3') && !config.body.includes('登録済み設備：'), '管理者に業務の件数や閲覧者の付与欄を見せない')
  const rule = { csrf: csrf(config), action: 'rule', type_master_id: '1', expected_version: '1', transfer_rule: 'required', confirm: '1' }
  const grant = { csrf: rule.csrf, action: 'grant', user_id: '1', department_id: '1', allow: '1', revision: hidden(config.body, 'revision'),
    reason: '移設の担当', end_condition: '担当終了', confirm: '1' }
  const initial = await request(form(1, 'new'))
  check(initial.body.includes('保存して完了') && initial.body.includes('value="1">保存して続ける')
    && initial.body.includes('新設先') && !initial.body.includes('id="destination_id"'), '新設先と連続登録の操作を区別')
  const data = { csrf: csrf(initial), key: key(initial), department_id: '1', id: '1', mode: 'new', type_master_id: '1',
    name: '木製ベンチ', management_no: '木-1', installed_on: '2024-02-29', quantity: '1', note: '南口<入口>' }
  check((await admin(form(1, 'new'))).status === 404 && (await viewer(form(1, 'new'))).status === 403, '管理権限単独・閲覧者は登録不可')
  check((await request(settings)).status === 403 && (await request(settings, { ...grant, csrf: data.csrf })).status === 403, '一般職員は管理不可')
  check((await admin(settings, { ...grant, user_id: '2' })).status === 403 && (await admin(settings, { ...grant, user_id: '3' })).status === 404,
    '自分・閲覧者への付与を拒否')
  check((await save({ ...data, csrf: '' })).status === 403 && (await admin(settings, { ...rule, csrf: '' })).status === 403, '登録と設定のCSRF対策')
  const confirmationRevision = body => hidden(body.split('name="action" value="confirmation-grant"')[1], 'revision')
  const confirmation = { ...grant, action: 'confirmation-grant', revision: confirmationRevision(config.body), reason: '点検原資料の照合' }
  const confirmationState = 'SELECT allowed FROM inspection_confirmation_grants WHERE user_id=1 AND department_id=1'
  check(config.body.includes('href="/?page=domains"'), '設備設定から利用領域に戻る')
  for (const [feature, blocked, available] of [['equipment', grant, confirmation], ['inspection', confirmation, grant]]) {
    sql(`INSERT INTO feature_limits VALUES ('park','${feature}',1)`)
    const limited = await admin(settings)
    const refused = await admin(settings, blocked)
    check(limited.body.includes(available.revision) && !limited.body.includes(blocked.revision)
      && refused.status === 404 && refused.body.includes(blocked.reason) && !refused.body.includes('staff1')
      && !refused.body.includes(blocked.revision),
    `部署で停止した機能の付与欄を隠し、送信した理由は転記できるが職員名や再送用の版を返さない ${feature}`)
    sql(`UPDATE feature_limits SET department_id=NULL WHERE feature='${feature}'`)
    const restricted = await admin(settings)
    check(restricted.status === 200 && restricted.body.includes(available.revision) && !restricted.body.includes(blocked.revision)
      && (await admin(settings, blocked)).status === 403 && (await admin('domains')).body.includes('page=equipment-settings'),
    `自治体で停止した機能のみ付与を拒否し他方の設定へ到達できる ${feature}`)
    if (feature === 'equipment') {
      check(!restricted.body.includes('ベンチ・東屋') && !restricted.body.includes('page=equipment-type')
        && (await admin('equipment-type')).status === 403 && (await admin(settings, rule)).status === 403,
      '点検のみ有効な場合、設備種別の表示・設定を拒否')
    } else {
      check(!restricted.body.includes('原資料確認資格') && restricted.body.includes('ベンチ・東屋'),
        '設備のみ有効な場合は確認資格を表示しない')
    }
    sql(`DELETE FROM feature_limits WHERE feature='${feature}'`)
  }
  sql("INSERT INTO feature_limits VALUES ('park','equipment',NULL), ('park','inspection',NULL)")
  check((await admin(settings)).status === 403 && !(await admin('domains')).body.includes('page=equipment-settings'),
    '両機能の停止中は設定へのリンクと直接アクセスを拒否')
  sql("DELETE FROM feature_limits WHERE domain='park' AND feature IN ('equipment','inspection')")
  check(sql(confirmationState) === '0' && (await request(settings, { ...confirmation, csrf: data.csrf })).status === 403
    && (await admin(settings, { ...confirmation, user_id: '2' })).status === 403
    && (await admin(settings, { ...confirmation, user_id: '3' })).status === 404, '原資料確認は既定で不可、一般職員の操作・自己付与・閲覧者への付与を拒否')
  for (const field of ['reason', 'end_condition', 'confirm']) {
    const invalid = await admin(settings, { ...confirmation, [field]: '' })
    const id = field === 'confirm' ? 'confirm-confirmation-grant-1-1' : field
    check(invalid.status === 422 && invalid.body.includes(`href="#${id}"`) && sql(confirmationState) === '0', `原資料確認資格の必須項目 ${field}`)
  }
  sql("INSERT INTO feature_limits VALUES ('park','equipment',NULL)")
  check((await admin(settings, { ...confirmation, revision: grant.revision })).status === 409
    && (await admin(settings, confirmation)).status === 303 && sql(confirmationState) === '1'
    && sql('SELECT allowed FROM equipment_transfer_grants WHERE user_id=1') === '0', '移設の版は使えず、原資料確認だけを許可')
  sql("DELETE FROM feature_limits WHERE feature='equipment'")
  const permitted = await admin(settings)
  check(permitted.body.includes('staff1の原資料確認資格を解除する')
    && (await admin(settings, { ...confirmation, allow: '0', revision: confirmationRevision(permitted.body) })).status === 303
    && sql(confirmationState) === '0' && (await admin(settings, confirmation)).error === 'VERSION_CONFLICT', '解除後の古い確認資格付与を拒否')
  const events = JSON.parse(sql(`SELECT json_group_array(json(details)) FROM audit_events
    WHERE action='inspection.confirmation_grant' AND user_id=2 AND target_id=1`))
  check(events.length === 2 && events.some(e => e.after === true) && events.some(e => e.after === false)
    && events.every(e => e.before !== e.after && e.department_id === 1 && e.reason === confirmation.reason && e.end_condition === confirmation.end_condition)
    && sql("SELECT count(*) FROM audit_events WHERE action='inspection.confirmation_grant_conflict' AND target_id=1") === '2',
    '確認資格の付与・解除と競合を監査')
  for (const patch of [{ name: '　' }, { name: '字'.repeat(101) }, { installed_on: '2025-02-29' }, { quantity: '0' },
    { quantity: '-3' }, { quantity: '1.5' }, { type_master_id: '2' }, { transferred_on: '2026-02-28' }, { equipment_id: '1' }]) {
    check((await save({ ...data, ...patch })).status === 422, `不正な新設内容を拒否 ${Object.keys(patch)[0]}`)
  }
  sql("UPDATE facilities SET status='retired' WHERE id=1")
  check((await save(data)).error === 'DELETED_CONFLICT' && (await request(form(1, 'new'))).status === 409,
    '入力中に公園が廃止されたら新設・再表示を停止')
  sql("UPDATE facilities SET status='active' WHERE id=1")
  const repairOnly = '01-42-ledger-equipment-repair'
  const filteredLayout = repairOnly + '.' + Buffer.from('E-01').toString('hex')
  for (const page of [form(1, 'new'), 'equipment-batch&department_id=1&id=1']) {
    const filtered = await request(page + '&layout=' + filteredLayout)
    check(filtered.body.includes('layout=' + filteredLayout + '#detail">')
      && filtered.body.includes('layout=01-42-ledger-equipment#detail" target="_blank"'), '取消時だけ設備の検索語も復元する')
    const edit = await request(page + '&layout=' + repairOnly)
    check(edit.body.includes('layout=01-42-ledger-equipment#detail" target="_blank"')
      && edit.body.includes('layout=' + repairOnly + '#detail">'), '保存結果の照合時だけ設備を全件表示し、取消時は絞り込みを維持')
  }
  const first = await save({ ...data, continue: '1', q: '公園', layout: '01-42' })
  check(first.status === 303 && first.location === '/?page=equipment&mode=new&department_id=1&id=1'
    + '&q=' + encodeURIComponent('公園') + '&layout=01-42', '連続新設で対象公園・検索条件・一覧の位置を維持')
  const next = await request(first.location.slice('/?page='.length))
  check(next.status === 200 && next.body.includes('設備を登録しました') && key(next) !== data.key
    && !next.body.includes('木製ベンチ') && !next.body.includes('木-1') && !next.body.includes('2024-02-29')
    && !next.body.includes('南口'), '登録済み個体の名前・番号・設置日・備考は次の設備へ引き継がない')
  check((await save({ ...data, layout: filteredLayout })).location === '/?page=' + detail(1) + '&layout=01-42-ledger-equipment',
    '新設した未点検の設備を隠さず公園の一覧位置を維持')
  check((await save(data)).location === '/?page=' + detail(1) && (await save(data)).status === 303
    && sql('SELECT count(*) FROM equipments') === '1', '同じ設備の再送')
  check((await save({ ...data, name: '別の設備' })).error === 'IDEMPOTENCY_CONFLICT', '異内容の再送を拒否')
  const second = { ...data, key: key(await request(form(1, 'new'))) }
  const duplicate = await save(second)
  check(duplicate.error === 'BUSINESS_DUPLICATE' && key(duplicate) !== second.key
    && duplicate.body.includes('南口&lt;入口&gt;') && duplicate.body.includes('href="#management_no"'), '公園内の重複と修正用の新しいキー・入力保持')
  check((await save({ ...second, key: key(duplicate), management_no: '', installed_on: '', note: '北口' })).status === 303
    && sql('SELECT count(*) FROM equipments') === '2', '同種同名の個体を区別し番号なしで登録')
  const shown = await viewer(detail(1))
  check(shown.body.includes('設備ID 1') && shown.body.includes('設備ID 2') && shown.body.includes('北口')
    && !shown.body.includes('page=equipment&') && !shown.body.includes('南口<入口>'), '閲覧者の詳細とエスケープ')
  const external = { ...second, key: key(await request(form(2, 'incoming'))), id: '2', mode: 'incoming', installed_on: '', transferred_on: '2026-03-01' }
  check((await save(external)).status === 422, '種別の未設定を任意扱いにしない')
  check((await admin(settings, { ...rule, confirm: '' })).status === 422 && (await admin(settings, rule)).status === 303, '適用対象確認後に種別ルール保存')
  check((await admin(settings, rule)).error === 'VERSION_CONFLICT' && (await save(external)).status === 422, '設定競合と移設元必須')
  check((await request(form(1, 'move', 1))).status === 403, '通常の編集資格だけでは移設できない')
  const missing = await admin(settings, { ...grant, end_condition: '' })
  check(missing.status === 422 && missing.body.includes('移設の担当') && missing.body.includes('href="#end_condition"'), '権限の終了条件と入力保持')
  sql("INSERT INTO feature_limits VALUES ('park','inspection',NULL)")
  check((await admin(settings, grant)).status === 303 && (await admin(settings, grant)).status === 409, '点検停止中も移設を許可し重複を拒否')
  sql("DELETE FROM feature_limits WHERE feature='inspection'")
  const move = await request(form(1, 'move', 1))
  check(move.status === 200 && move.body.includes('台帳ID 2 ／ 公園2') && move.body.includes('この種別は移設元を必ず記録します。') && !move.body.includes('他部署公園'), '移設先候補を所管内に限定')
  const transfer = { csrf: data.csrf, key: key(move), department_id: '1', id: '1', mode: 'move', equipment_id: '1',
    expected_version: hidden(move.body, 'expected_version'), type_version: hidden(move.body, 'type_version'), destination_id: '2',
    transferred_on: '2025-03-01', management_no: '木-2', record_source: '1', reason: '園路の改修', confirm: '1', q: '1', layout: '11-50' }
  for (const patch of [{ record_source: '0' }, { confirm: '' }, { reason: '' }, { transferred_on: '2024-02-28' }, { destination_id: '1' }]) {
    check((await save({ ...transfer, ...patch })).status === 422, `移設の業務検証 ${Object.keys(patch)[0]}`)
  }
  check((await save({ ...transfer, destination_id: '4' })).status === 404 && (await save({ ...transfer, id: '2' })).status === 404, '他部署と公園の取り違えを拒否')
  sql("UPDATE facilities SET status='retired' WHERE id=2")
  check(!(await request(form(1, 'move', 1))).body.includes('公園2') && (await save(transfer)).error === 'DELETED_CONFLICT'
    && sql('SELECT status FROM equipments WHERE id=1') === 'active', '廃止された移設先を候補から外し旧設備を維持')
  sql("UPDATE facilities SET status='active' WHERE id=2")
  const revoke = { ...grant, allow: '0', revision: hidden((await admin(settings)).body, 'revision') }
  check((await admin(settings, revoke)).status === 303 && (await admin(settings, grant)).status === 409, '古い許可画面の再利用を拒否')
  const denied = await save(transfer)
  check(denied.status === 403 && denied.body.includes(transfer.reason) && denied.body.includes('記録する')
    && !denied.body.includes(data.name) && !denied.body.includes('name="key"'),
    '入力中の移設権限失効では送信値だけを転記できる')
  check((await admin(settings, { ...grant, revision: hidden((await admin(settings)).body, 'revision') })).status === 303, '再確認後の付与')
  sql(`CREATE TRIGGER audit_failure BEFORE INSERT ON audit_events WHEN NEW.action='equipment.create'
    BEGIN SELECT RAISE(ABORT,'audit error'); END`)
  const failure = await save(transfer)
  check(failure.status === 500 && failure.body.includes('id="entry-dirty" hidden') && key(failure) === transfer.key && failure.body.includes(transfer.reason)
    && sql("SELECT status FROM equipments WHERE id=1") === 'active' && sql("SELECT count(*) FROM audit_events WHERE action='equipment.retire'") === '0'
    && sql('SELECT count(*) FROM equipments') === '2', '監査失敗時は撤去から一括取消')
  sql('DROP TRIGGER audit_failure')
  for (const lock of ['IMMEDIATE', 'EXCLUSIVE']) {
    const busy = await app.withLock(lock, () => save({ ...transfer, layout: filteredLayout, back_area: '5', back_group: 'area' }))
    check(busy.status === 503 && key(busy) === transfer.key && busy.body.includes(transfer.reason)
      && hidden(busy.body, 'back_area') === '5' && busy.body.includes('name="back_group" value="area"')
      && busy.body.includes(`name="layout" value="${filteredLayout}"`)
      && (lock !== 'EXCLUSIVE' || !busy.body.includes(data.name)), `設備移設のロック超過時に入力を保持 ${lock}`)
  }
  const saved = await save(transfer)
  check(saved.location === '/?page=' + detail(2) + '&q=1&layout=11-50' && (await save(transfer)).location === saved.location,
    '移設先へ復帰し、完了後再送でも重複しない')
  check(sql(`SELECT count(*) FROM equipments e JOIN equipments old ON old.id=e.transferred_from_equipment_id
    WHERE old.facility_id=1 AND old.status='retired' AND old.version=2 AND e.facility_id=2 AND e.installed_on='2024-02-29'
    AND e.transferred_on=old.retired_on AND e.status='active'`) === '1', '撤去した個体の所属と当初設置日を保持')
  sql('UPDATE master_items SET active=0 WHERE id=1')
  const disabledRule = await admin(settings, { ...rule, expected_version: '2', transfer_rule: 'optional' })
  check(disabledRule.status === 409 && disabledRule.error === 'VERSION_CONFLICT'
    && disabledRule.body.includes('送信した設定：任意。無効な種別には設定できません。')
    && !disabledRule.body.includes('id="rule-1"') && sql('SELECT transfer_rule FROM master_items WHERE id=1') === 'required',
    '無効化された設備種別に移設ルールを保存せず、送信内容だけ見直せる')
  check((await save(transfer)).location === saved.location && (await request(form(1, 'move', 2))).status === 409, '種別無効化後は確定済み再送だけを許可')
  sql('UPDATE master_items SET active=1 WHERE id=1')
  const conflict = await save({ ...transfer, key: key(await request(form(1, 'new'))) })
  check(conflict.error === 'DELETED_CONFLICT' && conflict.body.includes('園路の改修') && !conflict.body.includes('>移設する</button>'), '二度目の移設を拒否し入力を残す')
  check((await request(detail(1))).body.includes('id=2#equipment-3') && (await request(detail(2))).body.includes('id=1#equipment-1'), '移設先・元を双方向にたどれる')
  check((await request(detail(1))).body.includes('1年（当初設置日から撤去日まで。休止期間を含む）')
    && (await request(detail(2))).body.includes('当初設置日</dt><dd>2024-02-29</dd>'), '移設元の年数は撤去日時点で固定し、移設先でも起算日を保持')
  const again = { ...transfer, id: '2', equipment_id: '3', destination_id: '3', key: key(await request(form(2, 'move', 3))) }
  check((await save({ ...again, transferred_on: '2025-02-28' })).status === 422, '前回の移設日より前の再移設を拒否')
  check((await admin(settings, { ...rule, expected_version: '2', transfer_rule: 'optional' })).status === 303
    && (await save(again)).error === 'VERSION_CONFLICT', '移設の入力中に種別設定が変わったら保存しない')
  const lost = await save({ ...again, type_version: '3', record_source: '0', destination_id: '4' })
  check(lost.status === 404 && lost.body.includes('記録しない') && !lost.body.includes('他部署公園') && !lost.body.includes('name="key"'),
    '移設先を参照できなくなっても任意設定で選択した記録方法を転記できる')
  sql("INSERT INTO master_items(domain,template_key,category,name) VALUES ('common','common.cut','work_type','草刈り')")
  sql(`INSERT INTO work_logs(facility_id,equipment_id,equipment_name,work_on,work_type_id,status,content,
    created_by,created_at,updated_by,updated_at,department_name,facility_name,work_type_name,classification,snapshot_source)
    VALUES (2,3,'木製ベンチ','2025-03-03',(SELECT id FROM master_items WHERE template_key='common.cut'),'done','清掃',
      1,'2025-03-03',1,'2025-03-03','公園課','公園2','草刈り','{}','historical')`)
  check((await save({ ...again, type_version: '3', transferred_on: '2025-03-02' })).status === 422
    && sql('SELECT status FROM equipments WHERE id=3') === 'active', '作業日より前の移設を拒否して旧設備を維持')
  check((await save({ ...again, type_version: '3', transferred_on: '' })).status === 303 && (await request(detail(2))).body.includes('id=3#equipment-4'),
    '任意で記録する場合の鎖状追跡')
  const earlier = { ...again, id: '3', equipment_id: '4', destination_id: '1', management_no: '', type_version: '3',
    key: key(await request(form(3, 'move', 4))), transferred_on: '2025-02-28' }
  check((await save(earlier)).status === 422, '移設日不明の中間設備を挟んでも過去の移設より前に戻さない')
  check((await save({ ...earlier, transferred_on: '2025-03-02' })).status === 422, '移設日不明でも旧設備の作業日より前に戻さない')
  check(sql("SELECT count(*) FROM audit_events WHERE action='equipment.conflict' AND target_id IN (1,3)") === '2'
    && sql("SELECT count(DISTINCT action) FROM audit_events WHERE action LIKE 'equipment.transfer_%_conflict'") === '2', '移設と設定の競合拒否を対象別に監査')
  check((await save(external)).status === 303 && sql('SELECT installed_on IS NULL AND transferred_from_equipment_id IS NULL FROM equipments WHERE id=5') === '1',
    '元不明の設備の当初設置日を移設日で補わない')
  const unlinked = { ...transfer, equipment_id: '2', management_no: '', key: key(await request(form(1, 'move', 2))), type_version: '4' }
  check((await admin(settings, { ...rule, expected_version: '3', transfer_rule: 'none' })).status === 303
    && (await save(unlinked)).status === 422 && (await save({ ...unlinked, record_source: '0' })).status === 303,
    '不要の種別は元設備を撤去して参照を残さない')
  check(sql('SELECT count(*) FROM equipments WHERE transferred_from_equipment_id IS NOT NULL') === '2'
    && sql('SELECT version FROM facilities WHERE id=1') === '1', '種別変更前の移設元と親公園の版を維持')
  sql('UPDATE facilities SET department_id=2 WHERE id=2')
  check(!(await request(detail(1))).body.includes('#equipment-3') && !(await request(detail(3))).body.includes('公園2') && (await save(transfer)).status === 404,
    '移設後の所管変更時は参照と再送結果を開示しない')
  const renewed = { ...confirmation, revision: confirmationRevision((await admin(settings)).body) }
  check((await admin(settings, renewed)).status === 303, '移設を許可した職員にも確認資格を別途付与')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=1")
  sql("UPDATE user_department_roles SET role='staff' WHERE user_id=1")
  check(sql(confirmationState) === '0' && (await admin(settings, renewed)).status === 409, '降格で確認資格を失い再昇格時は未許可かつ旧版無効')
  check((await request(form(3, 'move', 4))).status === 403, '降格前の追加権限は復活しない')
} finally {
  await app.dispose()
}
console.log(`equipment: ${checks} 件検証`)

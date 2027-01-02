import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { editFixture, hidden } from './fixture.mjs'
import { verifyMarkerForm } from './plan-marker-form.mjs'

const app = await editFixture(2, 2)
const { sql, actors: [{ request }, { request: other }] } = app
const key = () => randomBytes(16).toString('hex')
const gallery = 'attachments&department_id=1&id=1'
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}
try {
  await verifyMarkerForm(check)
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO master_items(domain,template_key,category,name,semantic_role) VALUES ('park','park.etype.playground','equipment_type','遊具','playground_target')")
  for (const i of [1, 2, 3]) {
    sql(`INSERT INTO equipments(facility_id,management_no,name,type_master_id,quantity,registration_kind,created_by,created_at)
      VALUES(${i === 3 ? 2 : 1},'S-${i}','すべり台',1,1,'new',1,'2026-01-01')`)
  }
  const base = { department_id: 1, id: 1, csrf: hidden((await request(gallery)).body, 'csrf') }
  const image = format => Buffer.from(app.php('-r', `
    $im=imagecreatetruecolor(${format === 'png' ? '900,450' : '400,800'});
    imagefill($im,0,0,imagecolorallocate($im,225,240,230));
    ob_start(); image${format}($im); echo base64_encode(ob_get_clean());`), 'base64')
  async function attachment(action, version, format, kind = 'drawing') {
    const data = new FormData()
    const fields = { ...base, action, key: key(), ...(version ? { attachment_id: 1, version, reason: '検査' } : { attachment_kind: kind }) }
    for (const [name, value] of Object.entries(fields)) data.set(name, value)
    if (format) data.set('file', new Blob([image(format)], { type: 'image/' + format }), '配置図.' + format)
    check((await request('attachments', data)).status === 303, action)
  }
  await attachment('create', 0, 'png')
  await attachment('create', 0, 'jpeg', 'photo')
  const plan = gallery + '&plan=1&revision=1'
  const view = await request(plan)
  check(view.status === 200 && view.body.includes('S-1') && view.body.includes('S-2') && !view.body.includes('S-3'), '同じ公園の2台だけを表示')
  const fields = { ...base, action: 'place', plan: 1, revision: 1, version: 1, equipment_id: 1,
    equipment_version: 1, marker_version: 0, x: '0', y: '1' }
  async function post(status, values, actor = request) {
    const result = await actor('attachments', { ...fields, key: key(), ...values })
    assert.equal(result.status, status, `${values.action || 'place'} ${result.error}`)
    checks++
    return result
  }
  await post(403, { csrf: 'bad' })
  await post(404, { equipment_id: 3 })
  await post(404, { id: 2 })
  await post(404, { plan: 2 })
  for (const x of ['-0.1','1.1','NaN','1e-2','']) await post(422, { x })
  const first = { key: key() }
  await post(303, first)
  await post(303, first)
  await post(409, { ...first, x: '0.1' })
  const rejected = () => sql("SELECT count(*) FROM audit_events WHERE action='request.conflict' AND json_extract(details,'$.page')='attachments'")
  check(rejected() === '0', '再送内容の不一致を版競合に含めない')
  await post(409, {})
  await post(303, { equipment_id: 2, x: '0.5', y: '0.6' })
  check(sql("SELECT count(*) FROM audit_events WHERE action='plan.place'") === '2', '再送で二重記録しない')
  const detail = 'parks&department_id=1&id=1&plan=1&revision=1&selected=2'
  check((await request(detail)).body.includes('元の図面に戻る'), '設備詳細から復帰')
  const move = { action: 'move', marker_version: 1, x: '0.125' }
  const second = { ...move, csrf: hidden((await other(plan)).body, 'csrf') }
  await post(303, move)
  const conflict = await post(409, { ...second, x: '0.9' }, other)
  assert.deepEqual(JSON.parse(conflict.body).latest, { x: 0.125, y: 1, version: 2 })
  check(rejected() === '2', '先行登録と移動後の版競合を要求単位で記録')
  sql("CREATE TRIGGER fail_rejection BEFORE INSERT ON audit_events WHEN NEW.action='request.conflict' BEGIN SELECT RAISE(ABORT,'stop'); END")
  await post(409, second, other)
  sql('DROP TRIGGER fail_rejection')
  const filtered = await request(plan + '&back_show=favorite')
  check(filtered.body.includes('&amp;show=favorite&amp;plan=1'), '詳細で台帳の絞り込みを維持')
  check((await request(detail + '&back_show=favorite&show=favorite')).body.includes('back_show=favorite&amp;plan=1'), '図面への復帰条件を維持')
  const position = () => sql('SELECT x FROM plan_markers WHERE equipment_id=1 AND revision=1')
  check(position() === '0.125', '先行移動を保持')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=2")
  const denied = await post(403, { ...second, marker_version: 2 }, other)
  check(JSON.parse(denied.body).latest === null, '失権時は比較値を返さない')
  check(!(await other(plan)).body.includes('id="plan-form"'), '閲覧者には配置フォームを出さない')
  for (const feature of ['attachment', 'equipment']) {
    sql(`INSERT INTO feature_limits VALUES ('park','${feature}',1)`)
    check((await request(plan)).status === 404, '機能停止後は非開示')
    await post(feature === 'attachment' ? 404 : 403, { ...move, marker_version: 2 })
    sql(`DELETE FROM feature_limits WHERE feature='${feature}' AND department_id=1`)
  }
  const clear = { action: 'clear', marker_version: 2 }
  sql("CREATE TRIGGER fail_marker BEFORE INSERT ON audit_events WHEN NEW.action='plan.clear' BEGIN SELECT RAISE(ABORT,'stop'); END")
  await post(500, clear)
  check(position() === '0.125', '監査失敗で解除を取り消す')
  sql('DROP TRIGGER fail_marker')
  await post(303, clear)
  await post(409, {})
  check(sql('SELECT count(*) FROM equipments') === '3' && sql('SELECT x IS NULL FROM plan_markers WHERE equipment_id=1') === '1', '配置だけを解除')
  await post(303, { marker_version: 3 })
  await attachment('replace', 1, 'jpeg')
  check((await request(plan)).status === 409 && (await request(detail)).status === 409, '旧版リンクを新版に読み替えない')
  await post(409, move)
  const latest = gallery + '&plan=1&revision=2'
  check(!(await request(latest)).body.includes('設備詳細</a>') && position() === '0', '新版は未配置で旧版を保持')
  const fresh = { revision: 2, version: 2, x: '0.25' }
  await post(303, fresh)
  sql("INSERT INTO attachment_delete_grants(user_id,department_id,granted_by,granted_at) VALUES (1,1,2,'2026-01-01')")
  await attachment('delete', 2)
  check((await request(latest)).status === 404, '削除中は非開示')
  await post(404, { ...fresh, ...move })
  await attachment('restore', 3)
  check((await request(latest)).body.includes('data-x="0.25"'), '同じ画像の復元で位置を再表示')
  await post(409, { ...fresh, ...move })
  sql("UPDATE equipments SET version=version+1 WHERE id=1")
  await post(409, { ...fresh, ...move, version: 4 })
  sql("UPDATE equipments SET status='retired' WHERE id=1")
  await post(404, { ...fresh, ...move, version: 4 })
  check(!(await request(latest)).body.includes('S-1'), '撤去設備は表示しない')
  console.log(`plan-markers: ${checks} 件検証`)
} finally {
  await app.dispose()
}

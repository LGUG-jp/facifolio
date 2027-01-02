import { verifyAttachmentRetry } from './attachment-form.mjs'
import assert from 'node:assert/strict'
import { createHash, randomBytes } from 'node:crypto'
import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { sizedJpeg } from './attachment-image.mjs'
import { editFixture, hidden } from './fixture.mjs'

let checks = 0
await verifyAttachmentRetry(check)

const app = await editFixture(2, 3)
const { sql, actors: [{ request, host }, { request: other }] } = app
const page = 'attachments&department_id=1&id=1'
const key = () => randomBytes(16).toString('hex')
const digest = bytes => createHash('sha256').update(bytes).digest('hex')
function check(value, label) {
  assert.ok(value, label)
  checks++
}
async function post(status, fields, file, actor = request) {
  const data = new FormData()
  for (const [name, value] of Object.entries(fields)) data.set(name, value)
  if (file) data.set('file', new Blob([file.bytes], { type: file.type }), file.name)
  const response = await actor(fields.domain === 'facility' ? 'attachments&domain=facility' : 'attachments', data)
  assert.equal(response.status, status, `${fields.action} ${file?.name ?? ''} ${file?.bytes.length ?? ''} ${response.error ?? ''}`)
  checks++
}

function drawing() {
  let pdf = '%PDF-1.4\n'
  let xref = 'xref\n0 4\n0000000000 65535 f \n'
  for (const [i, object] of [
    '/Type /Catalog /Pages 2 0 R', '/Type /Pages /Kids [3 0 R] /Count 1',
    '/Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Resources << >>',
  ].entries()) {
    xref += `${String(pdf.length).padStart(10, '0')} 00000 n \n`
    pdf += `${i + 1} 0 obj\n<< ${object} >>\nendobj\n`
  }
  return Buffer.from(`${pdf}${xref}trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n${pdf.length}\n%%EOF\n`)
}
try {
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE facilities SET department_id=2,name='公園1',search_name='公園1' WHERE id=3")
  const storage = JSON.parse(readFileSync(app.env.FACIFOLIO_CONFIG_PATH, 'utf8')).storage_path
  const files = () => readdirSync(storage).sort()
  const stored = (id, revision) => sql(`SELECT storage_key FROM attachment_versions WHERE attachment_id=${id} AND revision=${revision}`)
  const read = (name, ext = 'bin') => readFileSync(join(storage, `${name}.${ext}`))
  const image = format => Buffer.from(app.php('-r', `
    $im=imagecreatetruecolor(1200,600); ob_start(); image${format}($im); echo base64_encode(ob_get_clean());`), 'base64')
  const png = { name: '現場.png', type: 'image/png', bytes: image('png') }
  const jpg = { name: '新版.jpg', type: 'image/jpeg', bytes: image('jpeg') }
  const pdf = { name: '配置.pdf', type: 'application/pdf', bytes: drawing() }
  check((await request('parks&department_id=1&id=1')).body.includes('page=attachments'), '公園詳細から添付へ')
  const empty = await request(page)
  check(empty.status === 200 && empty.body.includes('公園1'), '添付先を表示')
  const csrf = hidden(empty.body, 'csrf')
  const base = { csrf, department_id: 1, id: 1 }
  const create = attachment_kind => ({ ...base, key: key(), action: 'create', attachment_kind })
  const first = { ...create('photo'), key: hidden(empty.body, 'key') }
  await post(403, { ...first, csrf: 'bad' }, png)
  await post(404, { ...first, id: 3 }, png)
  await post(303, first, png)
  const id = sql(`SELECT attachment_id FROM attachment_receipts WHERE request_key='${first.key}'`)
  assert.match(id, /^[1-9]\d*$/)
  const change = (action, version) => ({ ...base, key: key(), action, version, attachment_id: id })
  const original = `${page}&attachment_id=${id}&file=original`
  const thumbnail = `${page}&attachment_id=${id}&file=thumbnail`
  const state = () => sql(`SELECT version||':'||current_revision||':'||(deleted_at IS NOT NULL)||':'||
    (SELECT count(*) FROM attachments)||':'||(SELECT count(*) FROM attachment_versions)||':'||
    (SELECT count(*) FROM attachment_receipts)||':'||(SELECT count(*) FROM audit_events WHERE action IN ('attachment.create','attachment.replace','attachment.delete','attachment.restore'))
    FROM attachments WHERE id=${id}`)
  const old = stored(id, 1)
  assert.match(old, /^[a-f0-9]{32}$/)
  const list = await request(page)
  check(list.body.includes(png.name) && list.body.includes('file=thumbnail') && list.body.includes('file=original')
    && !list.body.includes(old) && !list.body.includes(storage), '一覧には原本と縮小画像への経路だけを表示')
  const ledger = 'parks&department_id=1&id=1'
  const gallery = (await request(ledger)).body
  check(gallery.includes(png.name) && gallery.includes(`attachment_id=${id}&amp;revision=1&amp;file=thumbnail`)
    && !gallery.includes(old) && !gallery.includes(storage) && !(await request('parks&department_id=1&id=2')).body.includes(png.name),
    '同じ所管でも選択した公園の現行画像だけを台帳に表示')
  check((await request(page + '&layout=11-40-ledger-attachments')).body.includes('layout=11-40-ledger-attachments#detail'),
    '添付管理から写真・図面タブへ戻る')
  check(gallery.includes(`#attachment-${id}"`) && list.body.includes(`id="attachment-${id}"`)
    && list.body.includes('差し替える') && !list.body.includes('削除を確認'), '編集者は台帳から対象の差替えに進めるが削除はできない')
  const full = await request(original)
  const thumb = await app.withLock('IMMEDIATE', () => request(thumbnail))
  check(full.status === 200 && full.headers.get('content-disposition').startsWith('attachment')
    && full.headers.get('content-type') === png.type && full.body.equals(png.bytes) && read(old).equals(png.bytes), '原本の保存と取得')
  check(thumb.status === 200 && thumb.headers.get('content-type') === 'image/png'
    && thumb.headers.get('content-disposition').startsWith('inline') && thumb.body.equals(read(old, 'png'))
    && thumb.body.readUInt32BE(16) < 1200 && thumb.body.readUInt32BE(20) < 600, '縮小した PNG を配信')
  for (const ext of ['bin', 'png']) {
    const direct = await fetch(`${host}/${old}.${ext}`, { redirect: 'manual' })
    check(direct.status === 404, `保存キーで公開領域から直接取得できない ${ext}`)
  }
  check(sql("SELECT count(*) FROM audit_events WHERE action='attachment.download'") === '1', '原本の取得開始を記録')
  sql("CREATE TRIGGER no_download BEFORE INSERT ON audit_events WHEN NEW.action='attachment.download' BEGIN SELECT RAISE(ABORT,'stop'); END")
  check((await request(original)).status === 500, '監査不能時に原本を返さない')
  sql('DROP TRIGGER no_download')
  const initial = files()
  await post(303, first, png)
  await post(409, first, { ...jpg, name: '現場.jpg' })
  for (const [kind, file] of [
    ['photo', pdf], ['other', png], ['photo', { ...png, bytes: Buffer.from('偽装') }],
    ['photo', { ...jpg, bytes: png.bytes }], ['photo', { ...png, name: '現場.php' }],
    ['drawing', { ...pdf, bytes: Buffer.from('%PDF-1.4\n%%EOF') }], ['drawing', { ...png, bytes: Buffer.alloc(0) }],
  ]) await post(422, create(kind), file)
  const replace = change('replace', 1)
  const remove = { ...change('delete', 1), reason: '誤登録' }
  await post(403, remove)
  const otherCsrf = hidden((await other(page)).body, 'csrf')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=2")
  check((await other(original)).body.equals(png.bytes) && (await other(thumbnail)).body.equals(thumb.body), '閲覧者は両方を取得可能')
  const viewed = (await other(page)).body
  check(viewed.includes(png.name) && viewed.includes('file=original') && !viewed.includes('data-attachment')
    && !viewed.includes('削除済みの添付'), '閲覧者に登録・変更フォームと削除済み一覧の導線を出さない')
  await post(403, { ...create('photo'), csrf: otherCsrf }, png, other)
  await post(403, { ...replace, csrf: otherCsrf }, jpg, other)
  for (const feature of ['attachment', 'ledger']) {
    sql(`INSERT INTO feature_limits VALUES ('park','${feature}',1)`)
    check((await request(page)).status === 404 && (await request(original)).status === 404
      && (await request(thumbnail)).status === 404, `機能停止後の閲覧拒否 ${feature}`)
    const limited = (await request(ledger)).body
    check(!limited.includes(png.name) && !limited.includes('file=thumbnail'), '利用停止時は台帳にも写真を表示しない')
    await post(404, replace, jpg)
    await post(404, first, png)
    sql(`DELETE FROM feature_limits WHERE feature='${feature}'`)
  }
  for (const park of [2, 3]) {
    for (const url of [original, thumbnail]) {
      const denied = await request(url.replace('&id=1', `&id=${park}`))
      check(denied.status === 404 && !denied.body.includes(old) && !denied.body.includes(png.name), '別公園に紐付けた直接取得を拒否')
    }
    await post(404, { ...replace, id: park }, jpg)
  }
  sql('UPDATE facilities SET department_id=2 WHERE id=1')
  check((await request(original)).status === 404 && (await request(thumbnail)).status === 404, '移管後は登録者にも非開示')
  await post(404, first, png)
  sql('UPDATE facilities SET department_id=1 WHERE id=1')
  sql("INSERT INTO attachment_delete_grants(user_id,department_id,granted_by,granted_at) VALUES (1,1,2,'2026-01-01')")
  await post(422, { ...remove, reason: '' })
  for (const table of ['attachment_versions', 'audit_events']) {
    const condition = table === 'audit_events' ? "WHEN NEW.action LIKE 'attachment.%'" : ''
    sql(`CREATE TRIGGER fail_save BEFORE INSERT ON ${table} ${condition} BEGIN SELECT RAISE(ABORT,'stop'); END`)
    await post(500, create('photo'), jpg)
    await post(500, replace, jpg)
    if (table === 'audit_events') await post(500, remove)
    sql('DROP TRIGGER fail_save')
    assert.deepEqual(files(), initial)
    check(state() === '1:1:0:1:1:1:1' && (await request(original)).body.equals(png.bytes), `${table} 障害時は先行版だけを保持`)
  }
  await post(303, replace, jpg)
  await post(303, replace, jpg)
  const current = stored(id, 2)
  check((await request(`${original}&revision=1`)).status === 409 && (await request(`${thumbnail}&revision=1`)).status === 409,
    '旧版の一覧リンクから新版を配信しない')
  const updated = (await other(ledger)).body
  check(updated.includes(jpg.name) && !updated.includes(png.name) && updated.includes('revision=2&amp;file=thumbnail'),
    '閲覧者の写真タブも最新の版だけを表示')
  const replaced = files()
  await post(409, remove)
  await post(409, change('replace', 1), png)
  assert.deepEqual(files(), replaced)
  check(state() === '2:2:0:1:2:2:2' && current !== old && read(old).equals(png.bytes) && read(current).equals(jpg.bytes)
    && (await request(original)).body.equals(jpg.bytes), '差替え後は旧版を残し古い版への削除と再差替えを拒否')
  const deletion = { ...change('delete', 2), reason: '誤登録' }
  await post(303, deletion)
  await post(303, deletion)
  check(state() === '3:2:1:1:2:3:3' && sql(`SELECT delete_reason FROM attachments WHERE id=${id}`) === deletion.reason
    && !(await request(page)).body.includes(jpg.name) && (await request(`${page}&deleted=1`)).body.includes(jpg.name)
    && (await request(original)).status === 404 && (await request(thumbnail)).status === 404, '論理削除後は通常一覧と直接取得から除外')
  assert.deepEqual(files(), replaced)
  check(!(await request(ledger + '&deleted=1')).body.includes(jpg.name), '復元権限があっても台帳には削除済みを出さない')
  const restore = change('restore', 3)
  sql('DELETE FROM attachment_delete_grants')
  await post(404, first, png)
  await post(404, change('replace', 2), jpg)
  check(state() === '3:2:1:1:2:3:3', '削除済みを参照できない職員の再送・差替えで成功や最新版を返さず状態を保持')
  await post(403, restore)
  check(!(await request(`${page}&deleted=1`)).body.includes(jpg.name), '追加許可失効後は削除済みを非開示')
  sql("INSERT INTO attachment_delete_grants(user_id,department_id,granted_by,granted_at) VALUES (1,1,2,'2026-01-01')")
  await post(303, restore)
  await post(303, restore)
  check(state() === '4:2:0:1:2:4:4' && (await request(original)).body.equals(jpg.bytes)
    && (await request(thumbnail)).body.equals(read(current, 'png')), '復元で新版を再公開し版ファイルを増やさない')
  check(sql(`SELECT group_concat(action) FROM (SELECT action FROM audit_events WHERE action LIKE 'attachment.%' AND action<>'attachment.download' ORDER BY id)`)
    === 'attachment.create,attachment.replace,attachment.delete,attachment.restore', '各操作の監査は一度だけ')
  await post(303, create('drawing'), png)
  const plan = create('drawing')
  await post(303, plan, pdf)
  const planId = sql(`SELECT attachment_id FROM attachment_receipts WHERE request_key='${plan.key}'`)
  const plans = (await request(ledger)).body
  check(plans.includes(`attachment_id=${planId}&amp;revision=1&amp;file=original`)
    && !plans.includes(`attachment_id=${planId}&amp;revision=1&amp;file=thumbnail`), '台帳のPDF図面は原本へのリンクのみ')
  check((await request(page + '&plan=' + planId + '&revision=1')).status === 404, 'PDFでは配置画面を開かない')
  const download = await request(`${page}&attachment_id=${planId}&file=original`)
  check(download.headers.get('content-type') === pdf.type && download.body.equals(pdf.bytes)
    && (await request(`${page}&attachment_id=${planId}&file=thumbnail`)).status === 404, 'PDF 図面は原本だけ配信')
  for (const [kind, limit] of [['photo', 10000000], ['drawing', 30000000]]) {
    const accepted = create(kind)
    const bytes = sizedJpeg(jpg.bytes, limit)
    await post(303, accepted, { ...jpg, bytes })
    const version = sql(`SELECT size_bytes||':'||sha256 FROM attachment_versions JOIN attachment_receipts USING(attachment_id)
      WHERE request_key='${accepted.key}'`)
    check(version === `${limit}:${digest(bytes)}`, `上限ちょうどの JPEG を切り詰めず保存 ${kind}`)
    const before = files()
    await post(422, create(kind), { ...jpg, bytes: sizedJpeg(jpg.bytes, limit + 1) })
    assert.deepEqual(files(), before)
  }
  for (const [size, label] of [[1548290, '約1.5 MB'], [15482, '約15.5 KB']]) {
    await post(303, create('photo'), { ...jpg, bytes: sizedJpeg(jpg.bytes, size) })
    check((await request(page)).body.includes(label), `一覧の実サイズを十進単位で概算表示 ${label}`)
  }
  sql('UPDATE attachment_limits SET photo_bytes=1548290,drawing_bytes=15482,version=version+1')
  const limits = await request(page)
  check(limits.body.includes('1.54829 MBまで') && limits.body.includes('15.482 KBまで'), '端数のある登録上限は丸めない')
  sql('UPDATE attachment_limits SET photo_bytes=1,drawing_bytes=1,version=version+1')
  await post(422, change('replace', 4), jpg)
  await post(422, { ...change('replace', 1), attachment_id: planId }, pdf)
  await post(303, { ...change('delete', 4), reason: '対象確認' })
  await post(303, change('restore', 5))
  check(read(old).equals(png.bytes) && (await request(original)).body.equals(jpg.bytes)
    && (await request(`${page}&attachment_id=${planId}&file=original`)).body.equals(pdf.bytes), '引下げ後も旧版と現行版を保持し復元可能')
  sql('UPDATE attachment_limits SET photo_bytes=10000000,drawing_bytes=30000000,version=version+1')
  sql("INSERT INTO template_applications VALUES ('facility',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO user_department_roles VALUES (1,1,'facility','staff')")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'公園1','公園1',1,'2026-01-01'),('facility',2,'公園1','公園1',1,'2026-01-01')`)
  const facility = { ...create('photo'), domain: 'facility', id: 4 }
  const galleryPage = 'attachments&domain=facility&id=4&department_id=1'
  await post(404, { ...facility, id: 5 }, png)
  await post(303, facility, png)
  const fid = sql(`SELECT attachment_id FROM attachment_receipts WHERE request_key='${facility.key}'`)
  const facilityFile = `${galleryPage}&attachment_id=${fid}`
  const edit = { ...change('replace', 1), id: 4, attachment_id: fid, domain: 'facility' }
  check((await request('facilities&department_id=1&id=4')).body.includes(`attachment_id=${fid}&amp;revision=1`)
    && (await request(facilityFile + '&file=thumbnail')).status === 200
    && (await request(page + `&attachment_id=${fid}&file=original`)).status === 404, '同名公園と施設を分離')
  await post(303, edit, jpg)
  await post(409, { ...edit, key: key() }, png)
  const prior = facilityFile + '&file=previous&revision=1'
  check((await request(prior)).body.equals(png.bytes) && (await request(facilityFile + '&file=original')).body.equals(jpg.bytes), '施設の旧版・現行版を区別')
  const del = { ...edit, action: 'delete', key: key(), version: 2, reason: '誤り' }
  await post(403, del)
  sql("INSERT INTO attachment_delete_grants VALUES (1,1,'facility',2,'2026-01-01')")
  await post(303, del)
  check((await request(prior)).status === 404 && (await request(facilityFile + '&file=thumbnail')).status === 404, '施設削除済みの旧版と縮小画像を非開示')
  await post(303, { ...del, key: key(), action: 'restore', version: 3 })
  sql("DELETE FROM user_department_roles WHERE domain='facility'")
  for (const url of [prior, facilityFile + '&file=original', facilityFile + '&file=thumbnail']) {
    check((await request(url)).status === 404, '施設の閲覧失効時は再認可で拒否')
  }
  await post(404, facility, png)
  console.log(`attachments: ${checks} 件検証`)
} finally {
  await app.dispose()
}

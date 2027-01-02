import { verifyReselection } from './ledger-reselection.mjs'
import { editFixture, hidden } from './fixture.mjs'
import { verifyFavorite } from './ledger-favorite.mjs'

const app = await editFixture(2, 298)
const { sql, actors: [{ request }, { request: other }] } = app
let checks = 0
function check(value, reason) {
  if (!value) throw Error(reason)
  checks++
}

async function form(actor, page, id) {
  const r = await actor(`${page}&department_id=1${id ? `&id=${id}` : ''}`)
  if (r.status !== 200) throw Error(`${page}: ${r.status}`)
  const fields = { department_id: 1, csrf: hidden(r.body, 'csrf'), key: hidden(r.body, 'key') }
  if (id) Object.assign(fields, { id, expected_version: hidden(r.body, 'expected_version') })
  return fields
}

async function candidates(actor, page, filters = {}) {
  const r = await actor(`${page}&department_id=1&suggest=1&${new URLSearchParams(filters)}`)
  if (r.status !== 200) throw Error(`${page} 候補: ${r.status}`)
  return JSON.parse(r.body).parks
}

async function search(actor, q) {
  const r = await actor(`ledger-search&${new URLSearchParams({ q })}`)
  if (r.status !== 200) throw Error(`横断検索: ${r.status}`)
  return JSON.parse(r.body)
}

function destination(domain, department, id) {
  return `ledger-search&domain=${domain}&department_id=${department}&id=${id}`
}

function showsKind(response, scene, label) {
  const kind = response.body.match(/<div class="record-kind">([^]*?)<\/div>/)?.[1]
  return response.status === 200 && response.body.includes('#scene-' + scene + '"') && kind?.includes(label)
}

function only(rows, ...ids) {
  return rows.length === ids.length && ids.every(id => rows.some(row => Number(row.id) === id))
}

function displays(response, panes = 3, density = 'standard', width = 400, motion = false, progress = false) {
  const form = response.body.match(/<form [^>]*id="display-form"[^>]*>([^]*?)<\/form>/)?.[1]
  return form && new RegExp(`name="panes" value="${panes}"[^>]*\\schecked\\b`).test(form)
    && form.includes(`name="density" value="${density}" checked`)
    && new RegExp(`name="width"[^>]*value="${width}"`).test(form)
    && form.includes('name="motion" value="1" checked') === motion
    && form.includes('name="progress" value="1" checked') === progress
}

function returnsTo(body, expected) {
  return [...body.matchAll(/href="(\/\?[^"#]+)/g)].some(([, href]) => {
    const params = new URLSearchParams(href.slice(2).replaceAll('&amp;', '&'))
    return Object.entries(expected).every(([k, v]) => params.get(k) === String(v))
  })
}

try {
  await verifyReselection(check)
  sql(`INSERT INTO template_applications VALUES ('common',1,'2026-01-01','setup',3,'fixture'),
    ('park',1,'2026-01-01','setup',2,'fixture'), ('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('common','common.east','area','東地区'),('common','common.west','area','西地区'),
    ('common','common.direct','management_type','直営'),('park','park.ftype.green','facility_type','緑地'),
    ('facility','facility.ftype.office','facility_type','庁舎'),('park','park.bench','equipment_type','ベンチ')`)
  sql("INSERT INTO user_department_roles VALUES (1,1,'facility','staff'),(2,1,'facility','staff')")
  sql('UPDATE facilities SET area_master_id=1')
  sql("INSERT INTO departments(name,effective_from) VALUES ('別所管','2020-01-01')")
  const name = '中央Ａさくら'
  for (const [domain, page, create, edit, type] of [
    ['park', 'parks', 'new', 'edit', 4], ['facility', 'facilities', 'facility-new', 'facility-edit', 5],
  ]) {
    const data = { ...await form(request, create), name, type_master_id: type, area_master_id: 2,
      management_category_id: 3, management_no: '001-A', reading: 'なかの', alias: '旧広場', address: '東町一丁目',
      area_sqm: '0', installed_on: '2024-02-29', status: 'active', daily: 0, note: '入口<東>' }
    for (const bad of [{ installed_on: '2023-02-29' }, { area_sqm: '-1' }, { status: 'unknown' },
      { type_master_id: type === 4 ? 5 : 4 }]) {
      check((await request(create, { ...data, ...bad })).status === 422, `${domain} 不正な日付・面積・状態・別領域種別を拒否 ${JSON.stringify(bad)}`)
    }
    const saved = await request(create, data)
    check(saved.status === 303 && (await request(create, data)).location === saved.location
      && (await request(create, { ...data, reading: '差し替え' })).error === 'IDEMPOTENCY_CONFLICT', `${domain} 登録と属性変更を伴う再送を区別`)
    const id = Number(new URL(saved.location, app.actors[0].host).searchParams.get('id'))
    const detail = `${page}&department_id=1&id=${id}`
    const initial = await request(detail)
    check(initial.status === 200 && [name, '001-A', 'なかの', '旧広場', '東町一丁目', '入口&lt;東&gt;', '西地区', '直営',
      domain === 'park' ? '緑地' : '庁舎'].every(text => initial.body.includes(text))
      && sql(`SELECT CAST(area_sqm AS TEXT) FROM facilities WHERE id=${id}`) === '0', `${domain} 詳細に原文・分類、面積0は未入力と区別`)
    const scene = domain === 'park' ? 'green' : 'office'
    const typeName = domain === 'park' ? '緑地' : '庁舎'
    check(showsKind(initial, scene, typeName) && initial.body.includes('<span class="record-type">' + typeName + '</span>'), `${domain} 一覧と詳細見出しの種別と標準絵を照合`)
    sql(`UPDATE master_items SET name='改名<東>' WHERE id=${type}`)
    const renamed = await request(detail)
    check(showsKind(renamed, scene, '改名&lt;東&gt;')
      && (await candidates(request, page, { q: '001-A' }))[0]?.type_master_id_name === '改名<東>', `${domain} 改名後も絵を維持して候補には新名称を返す`)
    sql(`UPDATE master_items SET name='${typeName}' WHERE id=${type}`)
    const second = { ...await form(request, create), name, management_no: '001-A', area_sqm: '' }
    const duplicate = await request(create, second)
    check(duplicate.status === 422 && duplicate.error === 'BUSINESS_DUPLICATE', `${domain} 同一領域の管理番号重複`)
    const twin = await request(create, { ...second, management_no: '002-B', area_master_id: 1 })
    check(twin.status === 303, `${domain} 同名別番号を許可`)
    const twinId = Number(new URL(twin.location, app.actors[0].host).searchParams.get('id'))
    check(sql(`SELECT coalesce(area_sqm,'') FROM facilities WHERE id=${twinId}`) === '', `${domain} 未入力面積は0にしない`)
    const twinDetail = `${page}&department_id=1&id=${twinId}`
    const unset = await request(twinDetail)
    check(showsKind(unset, domain, '種別未設定'), `${domain} 種別未設定は基本絵`)
    const stale = { ...await form(other, edit, id), name: '後発', note: '別職員の入力' }
    const change = { ...await form(request, edit, id), name, management_no: '003-C', reading: 'みどりがおか',
      alias: '北ｶﾞｰﾃﾞﾝ', address: '西町二丁目', area_sqm: '10.25', installed_on: '2025-01-02',
      status: 'suspended', daily: 1, note: '改修中' }
    if (domain === 'facility') Object.assign(change, { type_master_id: type, area_master_id: 1, management_category_id: 3 })
    const collision = await request(edit, { ...change, management_no: '002-B' })
    check(collision.status === 422 && collision.error === 'BUSINESS_DUPLICATE', `${domain} 編集でも他の対象と重複不可`)
    check((await request(edit, { ...change, department_id: 2 })).status === 404, `${domain} 編集で所管を差し替えない`)
    check((await request(edit, change)).status === 303 && (await request(edit, change)).status === 303
      && (await request(edit, { ...change, daily: 0 })).error === 'IDEMPOTENCY_CONFLICT', `${domain} 同一編集は一度だけ、日常管理の差し替えを拒否`)
    const conflict = await other(edit, stale)
    check(conflict.status === 409 && conflict.error === 'VERSION_CONFLICT' && conflict.body.includes(stale.note)
      && sql(`SELECT version FROM facilities WHERE id=${id}`) === '2', `${domain} 競合時は入力保持、二重更新なし`)
    check((await request(edit, { ...await form(request, edit, id), name })).status === 303
      && sql(`SELECT count(*) FROM facilities WHERE id=${id} AND department_id=1 AND management_no='003-C'
        AND reading='みどりがおか' AND alias='北ｶﾞｰﾃﾞﾝ' AND address='西町二丁目' AND area_sqm='10.25'
        AND installed_on='2025-01-02' AND status='suspended' AND daily=1 AND note='改修中'
        AND type_master_id=${type} AND area_master_id=${domain === 'park' ? 2 : 1} AND management_category_id=3`) === '1',
    `${domain} 名称だけを送る旧画面でも編集後の属性・分類を保持`)
    const matches = filters => candidates(request, page, filters)
    const result = await request(`${page}&department_id=1&q=${encodeURIComponent('aサク')}`)
    check(result.status === 200 && /一覧（2\s*件）/.test(result.body) && result.body.includes('003-C') && result.body.includes('002-B')
      && returnsTo(result.body, { page, id }) && returnsTo(result.body, { page, id: twinId }), `${domain} 一覧の同名2件を管理番号で識別し別々の詳細へ進める`)
    const twins = await matches({ q: 'aサク' })
    check(only(twins, id, twinId) && twins.every(row => row.name === name && row.management_no === (Number(row.id) === id ? '003-C' : '002-B')),
      `${domain} 幅・かなを吸収しても同名の原文と管理番号・IDを区別`)
    for (const q of ['ドリガ', 'がーで', '３-c']) check(only(await matches({ q }), id), `${domain} 部分一致 ${q}`)
    check(only(await matches({ q: '旧広場' })) && only(await matches({ q: 'なかの' })), `${domain} 編集前の検索語は残さない`)
    const filters = { q: 'a', area: domain === 'park' ? 2 : 1, type, management: 3, daily: 1, status: 'suspended', group: 'area' }
    check(only(await matches(filters), id) && only(await matches({ ...filters, status: 'active' }))
      && only(await matches({ ...filters, area: filters.area === 1 ? 2 : 1 })), `${domain} 分類・検索語・状態の積集合`)
    for (const filter of [{ type }, { management: 3 }, { daily: 1 }, { status: 'suspended' }]) {
      check(only(await matches(filter), id), `${domain} 単独条件 ${JSON.stringify(filter)}`)
    }
    const filtered = await request(`${page}&department_id=1&${new URLSearchParams(filters)}`)
    const links = [...filtered.body.matchAll(/href="(\/\?[^"]+)" aria-label="[^"]+を解除"/g)]
    for (const key of ['area', 'daily', 'group']) {
      const remaining = { ...filters }
      delete remaining[key]
      check(links.some(([, href]) => {
        const url = new URL(href.replaceAll('&amp;', '&'), app.actors[0].host)
        return !url.searchParams.has(key) && Object.entries({ page, department_id: 1, ...remaining })
          .every(([k, v]) => url.searchParams.get(k) === String(v))
      }), `${domain} ${key} の解除時も検索語とほかの適用条件を維持`)
    }
    const back = { department_id: 1, id, ...filters, layout: '10-80.2-utility-work' }
    const origin = new URLSearchParams({ department_id: 1, id, layout: back.layout, q: filters.q })
    for (const [key, value] of Object.entries(filters)) {
      if (key !== 'q') origin.set(`back_${key}`, value)
    }
    sql(`INSERT INTO master_hidden VALUES (${filters.area},1)`)
    const missing = await request(`${page}&department_id=1&area=${filters.area}`)
    check(missing.body.includes(`value="${filters.area}" selected>利用できない条件`) && only(await matches({ area: filters.area })),
      `${domain} 非表示に変わった絞り込みは利用不可を明示し、候補も空にする`)
    sql('DELETE FROM master_hidden')
    const history = await request(`history&domain=${domain}&${origin}`)
    check(history.status === 200 && returnsTo(history.body, { page, ...back }), `${domain} 登録履歴から選択・絞り込み・配置を維持して復帰`)
    if (domain === 'park') {
      const rows = await matches({})
      check(rows.length === 300 && new Set(rows.map(row => row.id)).size === 300
        && (await matches({ area: 1 })).length === 299 && only(await matches({ area: 2 }), id), '299対1の地域偏在でも全候補を検索できる')
      sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
        VALUES (${id},'旧対象だけの長椅子',6,1,'new',1,'2026-01-01')`)
      const before = await request(detail)
      const after = await request(`${page}&department_id=1&id=${twinId}`)
      check(before.body.includes('旧対象だけの長椅子') && after.status === 200 && !after.body.includes('旧対象だけの長椅子'), '同名公園を切り替えても旧設備を表示しない')
      sql("INSERT INTO persons(name,kind,can_work,can_inspect) VALUES ('点検員','internal',1,1)")
      sql("INSERT INTO master_items(domain,template_key,category,name) VALUES ('park','park.itype.daily','inspection_type','日常点検')")
      sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
        VALUES (${id},'第二',6,3,'new',1,'2025-01-01'),(${id},'第三',6,1,'new',1,'2025-01-01'),
          (${twinId},'同名別園',6,1,'new',1,'2025-01-01'),(1,'要修繕のみ',6,1,'new',1,'2025-01-01'),
          (2,'未点検',6,1,'new',1,'2025-01-01')`)
      sql(`INSERT INTO inspection_batches(id,created_by,department_id,facility_id,idempotency_key,request_hash,created_at)
        SELECT id,1,1,facility_id,'batch'||id,'hash','2026-01-02' FROM equipments`)
      sql(`INSERT INTO inspections(batch_id,facility_id,equipment_id,inspection_type_id,inspector_person_id,inspector_name,
        inspected_on,result_code,finding,action_taken,inspection_type_name,snapshot_source,created_by,created_at)
        SELECT id,facility_id,id,7,1,'点検員','2026-01-02',
          CASE WHEN id IN (3,5) THEN 'repair_needed' ELSE 'prohibited' END,'','','日常点検','historical',1,'2026-01-02'
        FROM equipments WHERE id<=5`)
      const prohibited = { judgement: 'prohibited' }
      const repair = { judgement: 'repair_needed' }
      for (const [filter, expected] of [[prohibited, [id, twinId]], [repair, [id, 1]],
        [{ ...prohibited, area: '1.2', q: 'aサク', status: 'suspended' }, [id]], [{ ...repair, q: '002-B' }, []]]) {
        const list = await request(`parks&department_id=1&${new URLSearchParams(filter)}`)
        const records = [...list.body.matchAll(/id="park-(\d+)"/g)].map(([, id]) => ({ id }))
        check(list.status === 200 && only(records, ...expected) && only(await matches(filter), ...expected),
          `300公園の一覧と候補で最新判定が一致 ${JSON.stringify(filter)}`)
      }
      const verifyEquipment = async (...ids) => {
        const { body } = await request(detail)
        const records = [...body.matchAll(/id="equipment-(\d+)"[^>]*data-status="active"[^>]*data-result="prohibited"/g)]
          .map(([, id]) => ({ id }))
        const metric = body.match(/data-metric="prohibited"[^>]*>[^]*?<\/button>/)?.[0]
        check(only(records, ...ids) && (ids.length ? metric?.includes(`${ids.length}件`) : !metric),
          `使用禁止の件数と稼働中の設備IDが一致 ${ids}`)
      }
      await verifyEquipment(1, 2)
      sql("UPDATE inspections SET result_code='normal' WHERE equipment_id=2")
      await verifyEquipment(1)
      sql("UPDATE inspections SET record_status='void' WHERE equipment_id=1")
      await verifyEquipment()
      check(only(await matches(prohibited), twinId), '訂正・取消後の対象公園のみ残る')
      const outside = await request(detail + '&judgement=prohibited')
      check(outside.status === 200 && !/class="record-row"[^>]*aria-current/.test(outside.body)
        && !outside.body.includes('id="park-' + id + '"') && outside.body.includes('id="park-' + twinId + '"')
        && outside.body.includes('選択中の公園は検索条件に一致しません。')
        && hidden(outside.body, 'id') === String(id), '判定の変更で一覧外になった選択を別の公園へ振り替えない')
      sql("UPDATE inspections SET record_status='active' WHERE equipment_id=1")
      await verifyEquipment(1)
      const restored = await request(`history&domain=park&department_id=1&id=${id}&back_judgement=prohibited&layout=11-22-ledger-equipment-prohibited`)
      check(returnsTo(restored.body, { page, id, ...prohibited, layout: '11-22-ledger-equipment-prohibited' }),
        '履歴から判定と設備タブの使用禁止条件を復元')
      for (const suffix of ['', '&suggest=1']) {
        check((await request(`parks&department_id=1&judgement=unknown${suffix}`)).status === 422
          && (await request(`facilities&department_id=1&judgement=prohibited${suffix}`)).status === 403,
        '無効判定と施設台帳への直接指定で全件に戻さない')
      }
    }
    const clear = { ...await form(request, edit, id), name, area_sqm: '', installed_on: '', daily: 0, status: 'retired' }
    const pending = { ...await form(other, edit, id), name: '失効後', note: '未保存の入力' }
    if (domain === 'park') {
      const rejected = await request(edit, clear)
      check(rejected.status === 422 && rejected.body.includes('href="#status"') && only(await matches({ status: 'suspended' }), id),
        '未撤去設備があれば公園の廃止を拒否')
      sql(`UPDATE equipments SET status='retired' WHERE facility_id=${id}`)
      check(only(await matches({ judgement: 'prohibited' }), twinId) && only(await matches({ judgement: 'repair_needed' }), 1),
        '撤去した設備の判定を一覧条件に含めない')
    }
    check((await request(edit, clear)).status === 303 && only(await matches({ status: 'retired' }), id)
      && only(await matches({ daily: 1 })) && sql(`SELECT count(*) FROM facilities WHERE id=${id}
        AND coalesce(area_sqm,'')='' AND coalesce(installed_on,'')=''`) === '1', `${domain} 明示した空欄と0は既存値を解除し廃止後も検索可能`)
    const deleted = await other(edit, pending)
    check(deleted.error === 'DELETED_CONFLICT' && deleted.body.includes(pending.note) && !deleted.body.includes('変更を保存')
      && (await request(edit, clear)).status === 303 && (await request(`${edit}&department_id=1&id=${id}`)).error === 'DELETED_CONFLICT',
      `${domain} 廃止と競合した編集は転記だけ可能、廃止の同一再送は成功`)
    if (domain === 'park') {
      const denied = await request('fields', { ...pending, csrf: clear.csrf })
      check(denied.error === 'DELETED_CONFLICT' && denied.body.includes('廃止済みの公園')
        && !(await request(detail)).body.includes('設備を新設'), '廃止公園は分類編集と設備の新設不可')
    }
    sql(`UPDATE user_department_roles SET role='viewer' WHERE user_id=2 AND domain='${domain}'`)
    check((await other(edit, pending)).status === 403, `${domain} 個別に編集資格を失った職員は保存不可`)
    const csrf = hidden((await other(detail)).body, 'csrf')
    const prefer = (action, target = id, token = csrf) => other('ledger-preference', { csrf: token, domain, department_id: 1, id: target, action })
    const personal = show => candidates(other, page, { show })
    check((await prefer('favorite', id, '')).status === 403 && only(await personal('favorite')) && only(await personal('recent')),
      `${domain} CSRF不備と詳細GETで個人設定を変えない`)
    check((await prefer('favorite')).status === 204 && (await prefer('recent', twinId)).status === 204
      && only(await personal('favorite'), id) && only(await personal('recent'), twinId)
      && only(await matches({ show: 'favorite' })) && only(await matches({ show: 'recent' })), `${domain} 閲覧者の個人設定は用途・職員別`)
    const repeat = await app.withLock('IMMEDIATE', () => prefer('recent', twinId))
    check(repeat.status === 204, `${domain} 先頭の再記録では書込ロックを取らない`)
    const busy = await app.withLock('IMMEDIATE', () => prefer('recent', id))
    check(busy.status === 503 && only(await personal('recent'), twinId) && only(await personal('favorite'), id)
      && (await other(detail)).status === 200, `${domain} 別対象の記録失敗で選択・個人設定を変更しない`)
    if (domain === 'park') {
      const recent = target => request('ledger-preference', { csrf: data.csrf, domain, department_id: 1, id: target, action: 'recent' })
      for (let target = 11; target >= 1; target--) {
        check((await recent(target)).status === 204, '別職員の公園を順に記録')
      }
      const top = await matches({ show: 'recent' })
      check(top.map(row => Number(row.id)).join() === '1,2,3,4,5,6,7,8,9,10' && only(await personal('recent'), twinId),
        '最近使用を直近10件に限り別職員の順序を変えない')
    }
    const display = { csrf, display_version: 0, domain, department_id: 1, panes: 2, density: 'compact', width: 330, motion: 1 }
    if (domain === 'park') display.progress = 1
    const apply = changes => other('ledger-display', { ...display, ...changes })
    const restored = response => displays(response, 2, 'compact', 330, true, domain === 'park')
    check((await apply({ csrf: '' })).status === 403 && (await apply({ department_id: 2 })).status === 404
      && (await apply({ domain: 'unknown' })).status === 404 && displays(await other(detail)), `${domain} 表示設定のCSRF・所管・領域を検証`)
    check((await apply({ user_id: 1, q: '未保存' })).status === 204 && restored(await other(detail))
      && displays(await request(detail)) && only(await personal('favorite'), id), `${domain} 表示設定は本人のみ、検索条件は保存しない`)
    check((await apply()).status === 409 && (await apply({ reset: 1 })).status === 409 && restored(await other(detail)),
      `${domain} 別タブからの古い表示設定の保存・初期化を拒否`)
    check(sql(`SELECT count(*) FROM audit_events WHERE action='request.conflict'
      AND json_extract(details,'$.page')='ledger-display' AND json_extract(details,'$.domain')='${domain}'`) === '2',
      `${domain} 表示設定の競合を認可済みの領域に記録`)
    display.display_version++
    sql(`CREATE TRIGGER reject_display BEFORE INSERT ON audit_events WHEN NEW.action='ledger.display_reset'
      BEGIN SELECT RAISE(IGNORE); END`)
    check((await apply({ reset: 1 })).status === 500 && restored(await other(detail)), `${domain} 監査失敗時は初期化を取り消す`)
    sql('DROP TRIGGER reject_display')
    for (const bad of [{ panes: '2x' }, { density: 'old' }, { width: 329 }, { width: '330.5' }, { width: 601 },
      { motion: '0' }, { progress: 'on' }, { reset: 'yes' }]) {
      check((await apply(bad)).status === 422, `${domain} 不正な表示設定を拒否 ${JSON.stringify(bad)}`)
    }
    const searchError = await other(`${page}&department_id=1&q=${'a'.repeat(101)}`)
    check(searchError.status === 422 && restored(searchError), `${domain} 検索エラーでも保存済みの表示設定を利用可能`)
    if (domain === 'park') {
      check(displays(await other('facilities&department_id=1')), '施設に公園の表示設定を適用しない')
      for (const feature of ['inspection', 'equipment']) {
        sql(`INSERT INTO feature_limits VALUES ('park','${feature}',1)`)
        const disabled = await other(detail)
        for (const suffix of ['', '&suggest=1']) {
          const denied = await other(`parks&department_id=1&judgement=prohibited${suffix}`)
          check(denied.status === 403 && !denied.body.includes(name), `${feature} 無効時は判定で対象を推測できない`)
        }
        check(disabled.status === 200 && !disabled.body.includes('name="progress"') && (await apply()).status === 403,
          `${feature} 無効時は点検進捗を要求できない`)
        const { progress, ...available } = display
        const saved = await other('ledger-display', { ...available, width: 500 })
        sql(`DELETE FROM feature_limits WHERE feature='${feature}'`)
        available.display_version++
        const afterEnable = await other('ledger-display', { ...available, width: 500 })
        display.display_version += 2
        check(afterEnable.status === 204 && displays(await other(detail), 2, 'compact', 500, true, true),
          `${feature} 再開前に開いた画面からの保存で進捗を初期化しない`)
        check(saved.status === 204 && displays(await other(detail), 2, 'compact', 500, true, true)
          && (await apply()).status === 204, `${feature} 無効時に他の表示設定を変えても既存の進捗設定を保つ`)
        display.display_version++
      }
      const locked = await app.withLock('IMMEDIATE', () => apply({ reset: 1 }))
      check(locked.status === 503 && restored(await other(detail)), '更新競合時は初期化失敗を通知し保存値を維持')
    } else {
      check((await apply({ progress: 1 })).status === 403, '施設台帳で点検進捗を拒否')
    }
    const wide = { domain, department_id: 1, panes: 3, density: 'standard', width: 600 }
    check((await other('ledger-display', { ...wide, csrf, display_version: display.display_version++,
      ...(domain === 'park' ? { progress: 0 } : {}) })).status === 204
      && displays(await other(detail), 3, 'standard', 600), `${domain} 幅上限とチェック解除を上書き保存`)
    check((await request('ledger-display', { ...wide, csrf: data.csrf, display_version: 0 })).status === 204
      && (await apply({ reset: 1 })).status === 204 && displays(await other(detail))
      && displays(await request(detail), 3, 'standard', 600)
      && only(await personal('favorite'), id) && only(await personal('recent'), twinId),
      `${domain} 初期化で別職員の設定・お気に入り・最近使用を変更しない`)
    check((await prefer('unfavorite')).status === 204 && only(await personal('favorite')) && only(await personal('recent'), twinId),
      `${domain} お気に入り解除は最近使用に影響しない`)
    const favoriteEmpty = await other(`${page}&department_id=1&show=favorite&q=${encodeURIComponent(name)}`)
    check(favoriteEmpty.status === 200 && favoriteEmpty.body.includes('一覧（0件）') && favoriteEmpty.body.includes('id="search-address"')
      && favoriteEmpty.body.includes('class="record-prompt"') && !favoriteEmpty.body.includes('id="preference"'),
      `${domain} 解除後の一覧には空の案内と横断検索を出し、詳細は残さない`)
    sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
      VALUES ('${domain}',2,'他部署限定名','他部署限定名',1,'2026-01-01')`)
    const outside = sql(`SELECT id FROM facilities WHERE department_id=2 AND domain='${domain}'`)
    const list = await other(`${page}&department_id=1&q=${encodeURIComponent('限定')}`)
    check(list.status === 200 && /一覧（0\s*件）/.test(list.body) && !list.body.includes('他部署限定名')
      && only(await candidates(other, page, { q: '限定' }))
      && (await prefer('favorite', outside)).status === 404, `${domain} 他部署の件数・候補・個人設定を拒否`)
    check(list.body.includes('#scene-' + domain + '"') && !/id="favorite"|class="detail-tabs"/.test(list.body),
      `${domain} 検索結果なしでは基本絵を表示し、個別の操作を残さない`)
    sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES ('${domain}','${domain}.local.fixture','facility_type','独自種別')`)
    sql(`UPDATE facilities SET type_master_id=(SELECT id FROM master_items WHERE domain='${domain}' AND name='独自種別') WHERE id=${twinId}`)
    const custom = await request(twinDetail)
    check(showsKind(custom, domain, '独自種別'), `${domain} 独自種別は基本絵と名称で表示`)
    const found = await search(other, 'aサク')
    const record = found.parks.find(row => Number(row.id) === id)
    check(found.count === 2 && only(found.parks, id, twinId)
      && found.parks.every(row => row.domain === domain && Number(row.department_id) === 1 && row.department === '公園課' && row.name === name)
      && record.management_no === '003-C' && record.address === '西町二丁目' && record.status === 'retired'
      && record.type_master_id_name === typeName && record.area_master_id_name === (domain === 'park' ? '西地区' : '東地区')
      && !('note' in record), `${domain} 横断検索は閲覧できる同名の台帳だけを識別情報付きで返す`)
    const target = destination(domain, 1, twinId)
    const allowed = await other(target)
    check(allowed.status === 204 && allowed.body === '', `${domain} 閲覧者も同名の2件目へ移動できる`)
    const wrong = await request(destination(domain === 'park' ? 'facility' : 'park', 1, twinId))
    const hiddenTarget = await other(destination(domain, 2, outside))
    check(wrong.status === 404 && hiddenTarget.status === 404 && wrong.body === hiddenTarget.body
      && !wrong.body.includes(name) && !hiddenTarget.body.includes('他部署限定名'), `${domain} 誤領域と権限外の移動先を区別せず拒否`)
    check((await prefer('favorite', id)).status === 204 && (await prefer('recent', id)).status === 204
      && only(await personal('favorite'), id) && (await prefer('recent', twinId)).status === 204
      && (await personal('recent')).map(row => Number(row.id)).join() === [twinId, id].join(),
      `${domain} A→A→B→A で A を先頭に戻す`)
    sql(`DELETE FROM user_department_roles WHERE user_id=2 AND domain='${domain}'`)
    const revoked = await other(target)
    const empty = await search(other, 'aサク')
    check(revoked.status === 404 && revoked.body === wrong.body && empty.count === 0 && only(empty.parks),
      `${domain} 候補取得後の権限失効を移動前と再検索で反映`)
    const lost = await other(edit, pending)
    check(lost.status === 404 && lost.body.includes(pending.note) && !lost.body.includes('003-C')
      && !lost.body.includes('name="key"'), `${domain} 閲覧失効時は送信した入力だけ転記可能`)
    for (const suffix of ['', '&suggest=1&show=recent', `&id=${id}`]) {
      const denied = await other(`${page}&department_id=1${suffix}`)
      check(denied.status === 404 && !denied.body.includes(name) && !denied.body.includes('003-C'), `${domain} 閲覧失効後の一覧・候補・詳細を非開示 ${suffix}`)
    }
    check([403, 404].includes((await prefer('recent')).status)
      && [403, 404].includes((await prefer('recent', twinId)).status), `${domain} 閲覧失効後は最近使用も更新不可`)
    check((await apply()).status === 404 && (await apply({ reset: 1 })).status === 404,
      `${domain} 閲覧失効後は表示設定の保存・初期化を拒否`)
  }
  const both = await search(request, 'がーで')
  check(both.count === 2 && both.parks.length === 2 && new Set(both.parks.map(row => row.domain)).size === 2
    && both.parks.every(row => row.management_no === '003-C'), '横断検索は別領域の同名・同番号を統合しない')
  for (const q of ['', '　 ']) {
    const empty = await search(request, q)
    check(empty.count === 0 && only(empty.parks), `横断検索の空欄は全件を返さない ${JSON.stringify(q)}`)
  }
  check((await request('ledger-search&q[]=1')).status === 400, '横断検索も配列入力を拒否')
  sql('INSERT INTO memberships VALUES (2,2,1)')
  sql("INSERT INTO user_department_roles VALUES (2,2,'facility','viewer')")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    SELECT 'facility',2,'追加公園'||id,'追加公園'||id,1,'2026-01-01' FROM facilities WHERE id <= 31`)
  const limited = await search(other, '公園')
  check(limited.count === 31 && limited.parks.length === 30 && new Set(limited.parks.map(row => row.id)).size === 30
    && limited.parks.every(row => row.domain === 'facility' && row.department === '別所管' && Number(row.department_id) === 2),
    '先行する権限外の公園298件を除いてから総数と上限30件を決める')
  const moved = limited.parks[0].id
  const elsewhere = both.parks.find(row => row.domain === 'facility').id
  check((await other(destination('facility', 2, moved))).status === 204
    && (await other(destination('facility', 2, elsewhere))).status === 404, '所管に権限があっても別所管の施設IDでは移動できない')
  const record = { csrf: hidden((await other('facilities&department_id=2')).body, 'csrf'),
    domain: 'facility', department_id: 2, action: 'recent', id: moved }
  check((await other('ledger-preference', record)).status === 204
    && (await other('ledger-preference', { ...record, id: elsewhere })).status === 404
    && (await other('ledger-preference', { ...record, domain: 'park' })).status === 404,
    '最近使用の記録で所管と領域を取り違えない')
  sql('UPDATE memberships SET active=0 WHERE user_id=2 AND department_id=2')
  check((await other('ledger-preference', record)).status === 404, '所属失効後は同じ先頭の記録も拒否')
  const from = new URLSearchParams({ from_domain: 'park', from_department_id: 1, from_q: 'ミドリ',
    from_area: '1.2', from_layout: '11-52-ledger', from_id: '1' })
  const late = `facilities&department_id=2&id=${moved}&${from}`
  check((await other(late)).status === 404, '移動元の閲覧権限も失った場合に元一覧を再表示しない')
  sql("INSERT INTO user_department_roles VALUES (2,1,'park','viewer')")
  const fallback = await other(late)
  const returned = new URL(fallback.location, app.actors[0].host)
  check(fallback.status === 303 && returned.hash === '#results'
    && Object.entries({ page: 'parks', department_id: '1', id: '1', area: '1.2', q: 'ミドリ', layout: '11-52-ledger' })
      .every(([k, v]) => returned.searchParams.get(k) === v)
    && (await other(returned.search.slice('?page='.length))).body.includes('元の条件で一覧を表示'),
    '候補の照合後に移動先が失効しても再認可した元一覧へ条件を保って戻る')
  sql("DELETE FROM user_department_roles WHERE user_id=2 AND domain='park'")
  const inactive = await search(other, '公園')
  check(inactive.count === 0 && only(inactive.parks) && (await other(destination('facility', 2, moved))).status === 404,
    '役割が残っていても所属失効後は件数・候補・移動先を非開示')
  await verifyFavorite(check)
  const created = await request('facility-new', { ...await form(request, 'facility-new'), name, type_master_id: 5 })
  const office = new URL(created.location, app.actors[0].host).searchParams.get('id')
  sql(`INSERT INTO custom_field_definitions(domain, template_key, target_entity, target_type_id, label, data_type, is_required)
    VALUES ('facility','facility.seats','facility',5,'庁舎座席数','integer',1)`)
  const missing = await request('facilities&department_id=1')
  check(missing.body.includes('必須項目未入力（1件）') && missing.body.includes('庁舎座席数')
    && !(await request('parks&department_id=1')).body.includes('庁舎座席数'), '施設の必須未入力を領域と種別で抽出')
  const editOffice = async type => request('facility-edit', {
    ...await form(request, 'facility-edit', office), name, type_master_id: type,
  })
  check((await editOffice(5)).status === 303 && (await editOffice('')).status === 303,
    '既存の必須未入力は同じ種別での編集と種別解除を妨げない')
  const blocked = await editOffice(5)
  check(blocked.status === 422 && blocked.body.includes('庁舎座席数')
    && sql(`SELECT count(*) FROM facilities WHERE id=${office} AND type_master_id IS NULL`) === '1',
    '新たに必須になる項目が未入力なら施設種別の変更を拒否')
  sql(`INSERT INTO custom_field_values(facility_id,field_id,value_state,value_raw)
    SELECT ${office},id,'entered','0' FROM custom_field_definitions WHERE template_key='facility.seats'`)
  check((await editOffice(5)).status === 303 && !(await request('facilities&department_id=1')).body.includes('必須項目未入力'),
    '保管済みの0は入力済みとして施設種別を戻せる')
  sql('ALTER TABLE ledger_display RENAME TO unavailable_display')
  const unavailable = await request('parks&department_id=1')
  check(unavailable.status === 200 && displays(unavailable)
    && (await request('ledger-display', { csrf: hidden(unavailable.body, 'csrf'), department_id: 1, domain: 'park', reset: 1, display_version: 0 })).status === 500,
    '表示設定を利用できないときも初期表示で閲覧でき、保存成功を返さない')
} finally {
  await app.dispose()
}
console.log(`ledger: ${checks} 件検証`)

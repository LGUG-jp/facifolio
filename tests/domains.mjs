import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { client, fixture, hidden } from './fixture.mjs'

let checks = 0
function check(condition, reason) {
  assert.ok(condition, reason)
  checks++
}

const csrf = r => hidden(r.body, 'csrf')
async function scenario(choice) {
  const app = fixture()
  const { sql } = app
  try {
    const host = await app.serve()
    const session = () => client().bind(null, host)
    const start = session()
    const first = await start('setup')
    await start('setup', { token: app.token, csrf: csrf(first) })
    const form = await start('organization')
    await start('organization', { municipality: '架空市', department: '管理課', admin: 'manager', staff: 'member', grant: 1, csrf: csrf(form) })
    check((await start('setup')).location === '/?page=standard', '途中で離れても未確定の手順に戻る')
    const standard = await start('standard')
    check((await start('standard', { domain: 'common', csrf: csrf(standard) })).status === 422, '共通だけでは開始不可')
    await start('standard', { domain: choice, csrf: csrf(standard) })
    check((await start('setup')).location === '/?page=confirm', '領域選択後の再開')
    const confirm = await start('confirm')
    check(confirm.body.includes('公民館') === (choice !== 'park') && confirm.body.includes('街区公園') === (choice !== 'facility'),
      '適用対象の分類だけを確認')
    check(confirm.body.includes('初回の登録項目：名称・所管部署')
      && confirm.body.includes('公園管理で初期有効：公園台帳、設備管理、点検') === (choice !== 'facility')
      && !confirm.body.includes('機能設定のみ')
      && confirm.body.includes('施設管理で初期有効：施設台帳') === (choice !== 'park'), '確定前に登録項目と選択領域の利用機能を表示')
    const submit = { key: hidden(confirm.body, 'key'), csrf: csrf(confirm) }
    const complete = await start('confirm', submit)
    check(complete.status === 200 && (await start('confirm', submit)).status === 404, '初期設定再送を拒否')
    const codes = [...complete.body.matchAll(/<code>([a-f0-9]+)<\/code>/g)].map(m => m[1])
    const admin = session()
    const staff = session()
    for (const [i, agent] of [admin, staff].entries()) {
      const login = i ? 'member' : 'manager'
      const password = randomBytes(16).toString('hex')
      const activate = await agent('activate')
      await agent('activate', { login, password, token: codes[i], csrf: csrf(activate) })
      const r = await agent('login', { login, password, csrf: csrf(await agent('login')) })
      const expected = i ? { park: 'parks', facility: 'facilities', both: 'domains' }[choice] : 'domains'
      check(r.location === '/?page=' + expected, '有効な領域数ごとのログイン先')
    }
    const guestHome = await session()('')
    check((await staff('')).location === '/?page=domains' && !guestHome.body.includes('ホームへ戻る')
      && guestHome.body.includes('name="password"'), 'ホームはログイン中だけ領域選択に戻る')
    const landing = await admin('domains')
    check(landing.body.includes('利用できる業務領域がありません') && landing.body.includes('aria-label="管理設定"')
      && landing.body.includes('page=domain-settings') && !landing.body.includes('管理者に連絡'), '管理専任者は案内から設定を開ける')
    check(!landing.body.includes('#display-options'), '台帳を持たない管理者に台帳の設定先を案内しない')
    const entry = await staff(choice === 'both' ? 'domains' : choice === 'park' ? 'parks' : 'facilities')
    const account = entry.body.match(/<form id="account-options"[^]*?<\/form>/)?.[0]
    const colors = entry.body.match(/<dialog [^>]*id="color-options"[^]*?<\/dialog>/)?.[0]
    check(account?.includes('配色設定') && colors?.includes('name="base"')
      && colors.includes('name="park"') === (choice !== 'facility')
      && colors.includes('name="facility"') === (choice !== 'park'), '配色設定の対象は基本と本人の利用可能な領域だけ')
    check(account?.includes('member') && account.includes('管理課') && account.includes('ログアウト')
      && account.includes('page=change-password') && (choice === 'both' || account.includes('台帳の閲覧・登録・編集'))
      && !/管理設定|page=domain-settings|page=csv-settings/.test(entry.body), '一般職員の所属と個人操作のみを表示')
    if (choice === 'both') {
      for (const route of ['parks', 'facilities']) {
        const link = account.match(new RegExp(`href="/\\?page=(${route})#display-options"`))
        const ledger = link && await staff(link[1])
        check(ledger?.status === 200 && ledger.body.includes('id="display-options"')
          && ledger.body.includes(route === 'parks' ? '公園台帳の表示設定' : '施設台帳の表示設定'), '本人メニューから選んだ領域の設定へ移動できる')
      }
    }
    if (choice === 'both') {
      const theme = r => r.body.match(/<html [^>]*data-theme="([^"]+)"/)?.[1]
      const save = values => staff('color-preferences', { csrf: csrf(entry), ...values })
      const initial = { base: 'warm', park: 'forest', facility: '', version: 0 }
      check(theme(entry) === 'navy' && theme(guestHome) === 'navy', '未保存時とログイン前は標準配色')
      check((await save({ ...initial, csrf: '' })).status === 403
        && (await session()('color-preferences', initial)).status === 401, '配色保存にも本人認証とCSRFを要求')
      check((await admin('color-preferences', { csrf: csrf(landing), ...initial })).status === 403,
        '管理者でも本人にない領域の配色は指定不可')
      check((await save({ ...initial, facility: 'custom' })).status === 422 && theme(await staff('parks')) === 'navy',
        '不正な領域色は基本色を含めて保存しない')
      const saved = await save(initial)
      check(saved.status === 200 && JSON.parse(saved.body).version === 1
        && theme(await staff('parks')) === 'forest' && theme(await staff('facilities')) === 'warm'
        && theme(await staff('change-password')) === 'warm' && theme(await admin('domains')) === 'navy',
        '領域指定を優先し、未指定領域・共通画面には本人の基本色を適用。他職員には適用しない')
      const conflict = await save({ ...initial, park: 'blue' })
      check(conflict.status === 409 && JSON.parse(conflict.body).message.includes('再読み込み')
        && sql(`SELECT count(*) FROM audit_events WHERE action='request.conflict' AND json_extract(details,'$.page')='color-preferences'`) === '1'
        && theme(await staff('parks')) === 'forest', '古い配色設定で上書きせず再読込を案内')
      check((await save({ base: 'navy', park: '', facility: 'slate', version: 1 })).status === 200
        && theme(await staff('parks')) === 'navy' && theme(await staff('facilities')) === 'slate'
        && theme(await staff('domains')) === 'navy', '公園だけ解除し施設だけを指定できる')
      check((await save({ base: 'navy', park: '', facility: '', version: 2 })).status === 200
        && theme(await staff('facilities')) === 'navy', '初期化で領域指定を解除')
    }
    async function payload(input) {
      const r = await admin('domain-settings')
      return { csrf: csrf(r), revision: hidden(r.body, 'revision'), confirm: 1, ...input }
    }
    async function change(input) {
      const r = await admin('domain-settings', await payload(input))
      check(r.status === 303, input.action + ' の変更 ' + r.status)
    }
    const role = (domain, role, department_id = 1) => ({
      action: 'role', domain, role, department_id, user_id: 2, reason: '兼務見直し', end_condition: '担当終了',
    })
    const feature = (domain, feature, enabled, department_id = 1) => ({ action: 'feature', domain, feature, enabled, department_id })
    const preset = domain => ({ action: 'template', domain })
    const create = async (page, name) => {
      const form = await staff(page)
      const fields = { department_id: 1, csrf: csrf(form), key: hidden(form.body, 'key'), name }
      const saved = await staff(page, fields)
      check(saved.status === 303 && (await staff(page, fields)).location === saved.location, '台帳登録と再送')
      return fields
    }
    if (choice !== 'both') {
      const isPark = choice === 'park'
      check((await admin('domain-settings', await payload(feature(choice, 'ledger', 0, 0)))).status === 422,
        '自治体の最後の有効領域を停止しない')
      const only = await staff(isPark ? 'parks' : 'facilities')
      check(!only.body.includes('管理に切り替え') && (await staff(isPark ? 'facilities' : 'parks')).status === 404, '単独利用')
      await create(isPark ? 'new' : 'facility-new', 'さくら')
      check((await staff((isPark ? 'parks' : 'facilities') + '&q=' + encodeURIComponent('サクラ'))).body.includes('さくら'), '最初の登録を検索')
      sql("UPDATE master_items SET name='独自の名称',active=0 WHERE template_key='common.mgmt.direct'")
      sql("UPDATE template_applications SET version=0 WHERE domain='common'")
      const other = isPark ? 'facility' : 'park'
      const selected = isPark ? 'facility.ftype.office' : 'park.ftype.block'
      const field = 'add_' + Buffer.from(selected).toString('hex')
      const selection = await payload({ ...preset(other), [field]: 1 })
      sql("UPDATE template_applications SET version=1 WHERE domain='common'")
      for (const status of [409, 422]) {
        const response = await admin('domain-settings', status === 409 ? selection : await payload({ ...preset(other), [field]: 1, confirm: 0 }))
        const boxes = [...response.body.matchAll(/name="(add_[a-f0-9]+)" value="1"( checked)?>/g)]
        check(response.status === status && response.body.includes('送信時：追加') && boxes.length > 1
          && boxes.filter(m => m[2]).map(m => m[1]).join() === field, `${status}で標準設定の追加と選択解除を維持`)
      }
      sql("UPDATE template_applications SET version=0 WHERE domain='common'")
      await change({ ...preset(other), [field]: 1 })
      check(sql("SELECT template_key FROM master_items WHERE domain='" + other + "'") === selected
        && sql("SELECT count(*) FROM master_items WHERE domain='" + other + "'") === '1', '選んだ不足分だけを適用')
      await change(preset(choice))
      check(sql("SELECT count(*) FROM master_items WHERE domain='common' AND category='management_type'") === '4'
        && sql("SELECT count(*) FROM master_items WHERE domain='common' AND category='work_type' AND department_id IS NULL") === '5'
        && sql("SELECT count(*) FROM master_items WHERE domain='common'") === '9'
        && sql("SELECT count(*) FROM template_applications") === '3'
        && sql("SELECT name FROM master_items WHERE template_key='common.mgmt.direct' AND active=0") === '独自の名称'
        && sql('SELECT count(*) FROM user_department_roles') === '1', '両順序で標準更新後も独自設定と権限を維持')
      for (const [key, label] of [['maintenance', '維持管理'], ['projects', '工事']]) {
        const page = `${key}-settings`
        check((await admin(page)).status === 403, `${label}は初期無効で追加許可を設定できない`)
        await change(feature(choice, key, 1, 0))
        const action = `${choice}-${key}-grant`
        const scope = `FROM ${key}_change_grants WHERE user_id=2 AND department_id=1 AND domain='${choice}'`
        for (const cause of ['降格', '所属解除']) {
          const settings = await admin(page)
          const section = settings.body.split(`value="${action}"`)[1].split('</form>')[0]
          const grant = { csrf: csrf(settings), action, user_id: 2, department_id: 1, allow: 1,
            revision: hidden(section, 'revision'), reason: '契約担当', end_condition: '異動時', confirm: 1 }
          check((await admin(page, grant)).status === 303 && sql(`SELECT allowed ${scope}`) === '1', `${label}の訂正・取消を許可`)
          if (cause === '降格') await change(role(choice, 'viewer'))
          else sql('UPDATE memberships SET active=0 WHERE user_id=2 AND department_id=1')
          check(sql(`SELECT count(*) ${scope}`) === '0', `${cause}で${label}の許可が失効`)
          await change(role(choice, 'staff'))
          check((await admin(page, grant)).status === 409 && sql(`SELECT allowed ${scope}`) === '0',
            `${cause}後に職員に戻っても許可は復活せず、古い画面からの再付与を拒否`)
        }
      }
      return
    }

    const settings = async () => {
      const response = await admin('domains')
      assert.equal(response.status, 200)
      assert.match(response.body, /aria-label="管理設定"/)
      return response.body
    }
    sql(`INSERT INTO feature_limits VALUES ('park','equipment',NULL), ('park','work_log',NULL), ('park','utility',NULL)`)
    const partial = await settings()
    check(partial.includes('page=equipment-settings') && partial.includes('page=utility-settings')
      && !partial.includes('page=work-settings'), '点検か施設の光熱費が有効なら対応する設定を残す')
    sql("INSERT INTO feature_limits VALUES ('park','inspection',NULL), ('facility','utility',NULL)")
    check(!/page=(equipment|work|utility)-settings/.test(await settings()), '自治体で停止中の業務は設定の入口を隠す')
    sql("DELETE FROM feature_limits WHERE department_id IS NULL AND feature IN ('equipment','inspection','work_log','utility')")
    const resumed = await settings()
    check(['equipment', 'work', 'utility'].every(key => resumed.includes('page=' + key + '-settings')), '再開後は各設定を表示する')

    const menu = await staff('domains')
    check(menu.body.includes('公園管理') && menu.body.includes('施設管理'), '両領域を選択可能')
    const reduceMotion = async (agent, page) => {
      const response = await agent(page)
      assert.equal(response.status, 200, page)
      return /<body\b[^>]*class="[^"]*\breduce-motion\b/.test(response.body)
    }
    const display = { department_id: 1, display_version: 0, panes: 3, density: 'standard', width: 400, motion: 1 }
    check((await staff('ledger-display', { ...display, csrf: csrf(menu), domain: 'facility' })).status === 204
      && await reduceMotion(staff, 'facilities') && await reduceMotion(staff, 'facility-new')
      && !await reduceMotion(staff, 'new'), '初回描画から施設台帳と施設登録だけに動きの軽減を反映')
    check(await reduceMotion(staff, 'domains') && !await reduceMotion(admin, 'domain-settings'),
      '領域選択では本人の施設側の軽減設定を使い、別の利用者には適用しない')
    check((await staff('ledger-display', { csrf: csrf(menu), department_id: 1, domain: 'facility', display_version: 1, reset: 1 })).status === 204
      && !await reduceMotion(staff, 'facility-new') && !await reduceMotion(staff, 'domains'), '初期化後は台帳外でも動きの軽減を解除')
    check((await staff('domain-settings')).status === 403 && (await staff('domain-settings',
      { ...await payload(preset('park')), csrf: csrf(menu) })).status === 403, '一般職員の直接設定を拒否')
    const pending = await payload({ ...role('park', 'viewer'), reason: '異動<予定>', password: '控えの対象外' })
    sql('UPDATE users SET is_admin=0 WHERE id=1')
    const denied = await admin('domain-settings', pending)
    check(denied.status === 403 && denied.body.includes('入力控え') && denied.body.includes('対象職員ID</dt><dd>2</dd>')
      && denied.body.includes('変更後の権限</dt><dd>閲覧</dd>') && denied.body.includes('異動&lt;予定&gt;') && denied.body.includes('担当終了')
      && !/member|控えの対象外|現在の設定を確認する|同じ内容で再試行|name="revision"/.test(denied.body),
    '設定権限を失った場合は対象職員名や再送手段を示さず、送信した変更内容だけを転記できる')
    const unverified = await admin('domain-settings', { ...pending, csrf: 'invalid' })
    check(unverified.status === 403 && !/入力控え|担当終了/.test(unverified.body), '送信元を確認できないときは控えを返さない')
    sql('UPDATE users SET is_admin=1 WHERE id=1')
    check((await admin('domain-settings', await payload({ ...role('park', 'staff'), user_id: 1 }))).status === 403, '自己昇格を拒否')
    await create('new', '公園だけの名称')
    const facility = await create('facility-new', '施設だけの名称')
    const detail = 'facilities&department_id=1&id=2'
    const read = await staff(detail)
    check(read.body.includes('施設だけの名称') && !read.body.includes('公園だけの名称') && !read.body.includes('設備')
      && read.body.includes('公園管理に切り替え'), '施設の表示に公園候補や設備を出さない')
    check((await staff('parks&id=2')).status === 404 && (await staff('facilities&id=1')).status === 404, '領域外の詳細拒否')
    const lost = await staff('facility-edit&department_id=1&id=99999')
    check(lost.status === 404 && lost.body.includes('href="/?page=facilities&amp;department_id=1">施設台帳へ戻る')
      && !lost.body.includes('99999') && !lost.body.includes('公園だけの名称'), '対象消失時は元の所管・領域だけに戻る')
    const unauthorized = await staff('facility-edit&department_id=99999&id=2')
    check(unauthorized.status === 404 && !unauthorized.body.includes('台帳へ戻る'), '閲覧できない所管を復帰先にしない')
    const expired = await session()('facility-edit&department_id=1&id=2')
    check(expired.status === 401 && !expired.body.includes('台帳へ戻る'), '認証前に元の所管を案内しない')
    const edit = await staff('facility-edit&department_id=1&id=2')
    const post = { ...facility, id: 2, expected_version: 1, key: hidden(edit.body, 'key'), name: '編集後の施設' }
    check((await staff('facility-edit', post)).status === 303
      && (await staff('facility-edit', { ...post, key: facility.key })).status === 409, '施設の編集と楽観ロック')
    const invalid = await admin('domain-settings', await payload({ ...role('facility', 'viewer'), end_condition: '' }))
    check(invalid.status === 422 && invalid.body.includes('href="#end_condition-facility-1-2"')
      && invalid.body.includes('value="viewer" selected') && invalid.body.includes('value="兼務見直し"'), '権限の入力を保ち終了条件に誘導')
    const back = await staff('history&domain=facility&department_id=1&id=2&q=abc&layout=10-80')
    check(back.body.includes('page=facilities&amp;department_id=1&amp;id=2&amp;q=abc&amp;layout=10-80'), '同じ領域への復帰条件を維持')
    check((await admin('domain-settings')).body.includes('集計対象外または閲覧権限なし')
      && !(await admin('domain-settings')).body.includes('台帳 1件'), '管理資格だけでは影響件数を開示しない')
    const stale = await payload(role('facility', 'viewer'))
    await change(role('facility', 'viewer'))
    const roleConflict = await admin('domain-settings', stale)
    check(roleConflict.status === 409, '設定の古い再送を拒否')
    check(roleConflict.body.includes('現在の権限：閲覧 ／ 送信した権限：閲覧') && roleConflict.body.includes('value="兼務見直し"')
      && roleConflict.body.includes('value="担当終了"'), '既に反映された権限と送信理由・終了条件を比較')
    const viewer = await staff(detail)
    check(viewer.body.includes(post.name) && !viewer.body.includes('facility-new') && !viewer.body.includes('facility-edit')
      && (await staff('parks&id=1')).body.includes('page=edit&amp;department_id=1&amp;id=1'), '公園編集・施設閲覧')
    const deniedPost = await staff('facility-edit', post)
    check((await staff('facility-new', facility)).status === 403 && deniedPost.status === 403,
      '閲覧者へ降格後の登録・編集再送を拒否')
    check(deniedPost.body.includes('href="/?page=facilities&amp;department_id=1" target="_blank" rel="noopener">別のタブで施設台帳を開く')
      && deniedPost.body.includes('入力控え') && deniedPost.body.includes('ホームへ戻る（別のタブ）')
      && [...deniedPost.body.matchAll(/<a href="\/"[^>]*>|<a class="button secondary" href="\/"[^>]*>/g)]
        .every(([link]) => link.includes('target="_blank" rel="noopener"')), '編集権限を失った場合は控えを残して台帳やホームを開く')
    const department = await payload({ action: 'department', department: '移管先' })
    await change({ action: 'department', department: '移管先' })
    for (const status of [409, 422]) {
      const response = await admin('domain-settings', status === 409 ? department : await payload({ action: 'department', department: '移管先' }))
      check(response.status === status && response.body.includes('現在の部署：管理課、移管先 ／ 送信した部署名：移管先')
        && response.body.includes('name="department" value="移管先"'), `${status}で最新の部署と送信した部署名を比較`)
    }
    await change(role('facility', 'staff', 2))
    check((await staff('facility-edit', { ...post, department_id: 2 })).status === 404
      && !(await staff('facilities&department_id=2')).body.includes(post.name), '別部署の編集権限を合成しない')
    const stop = await payload(feature('park', 'equipment', 0))
    const unconfirmed = await admin('domain-settings', { ...stop, confirm: 0 })
    check(unconfirmed.status === 422 && unconfirmed.body.includes('設備管理 ／ 現在の設定：制限なし ／ 送信内容：停止')
      && unconfirmed.body.includes('<details class="feature" open>'), '確認不足の機能を開いて停止の意図を維持')
    await change(feature('park', 'equipment', 0))
    const stopped = await admin('domain-settings', stop)
    check(stopped.status === 409 && stopped.body.includes('設備管理 ／ 現在の設定：停止 ／ 送信内容：停止')
      && !stopped.body.includes('管理課 ／ 設備管理を上位設定に従って再開'), '停止済みの機能に対して解除を再送させない')
    check(!(await staff('parks&id=1')).body.includes('設備') && (await staff('equipment&mode=new&department_id=1&id=1')).status === 404,
      '設備の入口と直接操作の両方を無効化')
    await change(feature('park', 'ledger', 0))
    check((await staff('domains')).location === '/?page=facilities' && (await staff('parks&id=1')).status === 404,
      '従来の公園設定を部署単位で無効化')
    await change(feature('park', 'ledger', 1))
    await change(feature('facility', 'ledger', 0))
    await change(feature('facility', 'ledger', 0, 0))
    const suspended = (await admin('domain-settings')).body
    check(suspended.includes('自治体：無効 ／ 部署：停止') && suspended.includes('自治体：無効 ／ 部署：制限なし')
      && suspended.includes('閲覧（台帳停止中）') && suspended.includes('閲覧・登録・編集（台帳停止中）'),
      '自治体の停止と兼務する各部署の制限・権限を区別')
    check((await admin('domain-settings', await payload(feature('facility', 'ledger', 1)))).status === 403,
      '自治体無効中に部署の制限を解除できない')
    check((await staff(detail)).status === 404 && (await staff('domains')).location === '/?page=parks', '自治体の制限を部署が緩めない')
    await change(feature('facility', 'ledger', 1, 0))
    check((await staff(detail)).status === 404, '自治体で再開後も部署の制限を維持')
    await change(feature('facility', 'ledger', 1))
    check((await staff(detail)).body.includes(post.name), '再有効化後に既存台帳を表示')
    sql("INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at) VALUES ('facility',1,'過年度の登録','過年度',2,'2023-03-31T23:59:59+09:00')")
    sql("UPDATE facilities SET department_id=2,name='現在の名称',version=2 WHERE id=3")
    sql("UPDATE departments SET name='改名後の部署' WHERE id=1")
    const year = 'history&domain=facility&year=2022&department_id='
    const moved = await staff(year + '2')
    // ヘッダーの現在の所属と、履歴本文の登録時所管を区別する。
    const history = moved.body.split('<main')[1]
    check(moved.body.includes('改名後の部署、移管先') && history.includes('過年度の登録') && history.includes('href="#unit-1"') && history.includes('2023-03-31') && moved.body.includes('管理課（部署ID 1） 1件')
      && !history.includes('改名後の部署') && !moved.body.includes('現在の名称') && !(await staff(year + '1')).body.includes('過年度の登録'), '現所管で年度を絞り登録時所管で集計')
    sql("INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at) VALUES ('facility',1,'同年度の登録','同年度',2,'2023-03-31T23:59:59+09:00')")
    sql("UPDATE facilities SET department_id=2 WHERE id=4")
    const renamed = await staff(year + '2')
    check(renamed.body.includes('部署名は明細に表示（部署ID 1） 2件') && renamed.body.includes('管理課')
      && renamed.body.split('<main')[1].includes('改名後の部署'), '同一部署の改名前後を合算して登録時の名称を個別に表示')
    await change(role('facility', 'none', 2))
    check((await staff(year + '2')).status === 404 && !(await staff('facilities')).body.includes('移管先'), '失効した兼務先の候補・集計を拒否')
    await change(role('facility', 'none'))
    check((await staff(detail)).status === 404 && (await staff('facility-edit', post)).status === 404, '閲覧失効後の直接表示と再送拒否')
    sql("INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at) VALUES ('park',1,'別所管','別所管',2,'2026-01-01')")
    sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
      SELECT 1,'ベンチ',id,1,'new',2,'2026-01-02' FROM master_items WHERE template_key='park.etype.bench'`)
    sql(`INSERT INTO inspection_batches(created_by,department_id,facility_id,idempotency_key,request_hash,created_at)
      SELECT 2,1,id,'batch-'||id,'fixture','2026-01-03' FROM facilities WHERE domain='park'`)
    sql(`INSERT INTO inspections(batch_id,facility_id,equipment_id,inspection_type_id,inspector_person_id,inspector_name,inspected_on,
        result_code,finding,action_taken,department_id_at_event,inspection_type_name,snapshot_source,created_by,created_at)
      SELECT b.id,b.facility_id,t.eid,m.id,1,'架空 一郎','2026-01-03','normal','','',1,'日常点検','historical',2,'2026-01-03'
      FROM inspection_batches b JOIN (SELECT NULL AS eid UNION ALL SELECT id FROM equipments) t
        ON t.eid IS NULL OR b.facility_id=1 JOIN master_items m ON m.template_key='park.itype.daily'`)
    sql("UPDATE facilities SET department_id=2 WHERE name='別所管'")
    check(!(await admin('domain-settings')).body.includes('点検実績'), '設定資格だけでは点検件数を開示しない')
    sql('INSERT INTO memberships VALUES (1,1,1) ON CONFLICT DO UPDATE SET active=1')
    sql("INSERT INTO user_department_roles VALUES (1,1,'park','viewer')")
    const ledger = await admin('parks')
    check(ledger.body.includes('popovertarget="settings-options"') && ledger.body.includes('page=domain-settings')
      && !ledger.body.match(/<form id="account-options"[^]*?<\/form>/)[0].includes('page=domain-settings'), '台帳の管理設定を個人操作から分離')
    check((await admin('ledger-display', { ...display, csrf: csrf(ledger), domain: 'park' })).status === 204
      && await reduceMotion(admin, 'domain-settings'), '公園台帳で保存した動きの軽減を管理設定の初回描画にも反映')
    for (const key of ['projects', 'maintenance']) await change(feature('park', key, 1, 0))
    sql(`INSERT INTO contracts(id,domain,department_id,service,status,kind,kind_name,category) VALUES
      (1,'park',1,'設備工事','planned','unknown','不明','project'),
      (2,'park',1,'一括工事','planned','unknown','不明','project'),
      (3,'park',1,'設備清掃','planned','unknown','不明','maintenance'),
      (4,'park',1,'園内清掃','planned','unknown','不明','maintenance'),
      (5,'park',1,'一括清掃','planned','unknown','不明','maintenance')`)
    sql('INSERT INTO contract_targets(contract_id,facility_id,equipment_id) SELECT 1,1,id FROM equipments')
    sql("INSERT INTO contract_targets(contract_id,facility_id) SELECT 2,id FROM facilities WHERE domain='park'")
    sql("INSERT INTO work_orders(contract_id,facility_id,management_no,title,priority) VALUES (1,1,'工1','設備工事','normal')")
    sql('INSERT INTO work_order_equipment SELECT 1,id FROM equipments')
    sql('INSERT INTO work_order_inspections SELECT 1,id FROM inspections WHERE equipment_id IS NOT NULL')
    sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
      SELECT 1,'ベンチ二号',id,1,'new',2,'2026-01-04' FROM master_items WHERE template_key='park.etype.bench'`)
    sql('INSERT INTO contract_targets(contract_id,facility_id,equipment_id) SELECT 3,1,id FROM equipments')
    sql('INSERT INTO contract_targets(contract_id,facility_id) VALUES (4,1)')
    sql('INSERT INTO contract_targets(contract_id,facility_id,equipment_id) SELECT 5,1,id FROM equipments')
    sql("INSERT INTO contract_targets(contract_id,facility_id) SELECT 5,id FROM facilities WHERE name='別所管'")
    const limited = await admin('domain-settings')
    check(limited.body.includes('工事記録 0件') && limited.body.includes('維持管理記録 1件')
      && !limited.body.includes('設備対象の維持管理'), '設備停止中は公園全体の維持管理だけを集計')
    check(limited.body.includes('点検実績 1件') && !limited.body.includes('点検実績 2件') && !limited.body.includes('設備点検'),
      '設備停止中は現所管の公園全体の点検だけを集計')
    await change(feature('park', 'equipment', 1))
    const enabled = await admin('domain-settings')
    check(enabled.body.includes('点検実績 2件') && enabled.body.includes('設備点検 1件') && !enabled.body.includes('点検実績 3件'),
      '設備再開後も移管済みの点検は自治体合計に含めない')
    check(enabled.body.includes('工事記録 1件') && enabled.body.includes('維持管理記録 2件')
      && enabled.body.includes('指摘付き工事 1件') && enabled.body.includes('設備対象の工事 1件'), '設備再開後も一部移管した契約は集計しない')
    const affectedForms = enabled.body.match(/<form\b[^]*?<\/form>/g).filter(form => form.includes('設備対象の維持管理'))
    check(affectedForms.length === 2 && affectedForms.every(form => form.includes('name="feature" value="equipment"')
      && form.includes('設備対象の維持管理 1件')), '自治体と閲覧可能な部署の設備停止確認だけに、複数設備の維持管理を契約単位で表示')
    await change(feature('park', 'inspection', 0))
    check((await admin('domain-settings')).body.includes('工事記録 0件'), '点検停止中は指摘付き工事を件数にも含めない')
    await change(feature('park', 'inspection', 1))
    for (const table of ['equipment_transfer_grants', 'inspection_confirmation_grants']) {
      sql(`UPDATE ${table} SET allowed=1 WHERE user_id=2`)
      const before = await payload(role('park', 'none'))
      sql(`UPDATE ${table} SET revision=lower(hex(randomblob(16))) WHERE user_id=2`)
      const conflict = await admin('domain-settings', before)
      check(conflict.status === 409 && conflict.body.includes('value="none" selected')
        && conflict.body.includes('value="兼務見直し"'), `${table}の版だけが変わっても解除を再確認`)
    }
    const preview = await admin('domain-settings')
    check(preview.body.includes('移設権限が失効') && preview.body.includes('原資料確認資格が失効'), '編集解除前に両資格の失効を表示')
    sql("CREATE TRIGGER audit_fail BEFORE INSERT ON audit_events WHEN NEW.action='domain.role' BEGIN SELECT RAISE(ABORT,'stop'); END")
    check((await admin('domain-settings', await payload(role('park', 'none')))).status === 500
      && (await staff('parks&id=1')).status === 200, '監査に失敗した権限変更の取消')
    sql('DROP TRIGGER audit_fail')
    sql("CREATE TRIGGER grant_fail BEFORE INSERT ON audit_events WHEN NEW.action='inspection.confirmation_grant' BEGIN SELECT RAISE(ABORT,'stop'); END")
    check((await admin('domain-settings', await payload(role('park', 'none')))).status === 500
      && sql('SELECT allowed FROM equipment_transfer_grants WHERE user_id=2') === '1'
      && sql("SELECT count(*) FROM audit_events WHERE action='equipment.transfer_grant'") === '0', '資格失効の監査失敗時は権限と先行監査も戻す')
    sql('DROP TRIGGER grant_fail')
    await change(role('park', 'none'))
    check(sql(`SELECT count(DISTINCT action) FROM audit_events WHERE user_id=1 AND target_id=2
      AND action IN ('equipment.transfer_grant','inspection.confirmation_grant')
      AND json_extract(details,'$.department_id')=1 AND json_extract(details,'$.before')=1
      AND json_extract(details,'$.after')=0 AND json_extract(details,'$.cause')='domain.role'`) === '2',
    '役割の解除に伴う両資格の失効を対象職員・部署別に監査')
    const none = await staff('domains')
    check(none.body.includes('利用できる業務領域がありません') && !/一覧|登録|domain-settings|切り替え/.test(none.body), '権限なしは案内のみ')
    check(sql("SELECT count(*) FROM audit_events WHERE action='domain.role' AND user_id=1 AND target_id=2") === '5', '成功した割当変更だけを監査')
    const pendingRole = await payload(role('facility', 'viewer'))
    sql('UPDATE users SET active=0 WHERE id=2')
    const inactive = await admin('domain-settings', pendingRole)
    check(inactive.status === 409 && inactive.body.includes('対象職員ID</dt><dd>2</dd>')
      && inactive.body.includes('変更後の権限</dt><dd>閲覧</dd>') && inactive.body.includes('兼務見直し')
      && inactive.body.includes('担当終了') && !inactive.body.includes('name="user_id" value="2"'),
    '無効になった職員への権限変更は送信内容を転記でき、再送できない')
  } finally {
    await app.dispose()
  }
}
for (const choice of ['park', 'facility', 'both']) await scenario(choice)
console.log(`domains: ${checks} 件検証`)

import { client, editFixture, hidden } from './fixture.mjs'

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
const coverage = 'inspection-coverage&department_id=1'
const play = coverage + '&group=play'
const count = () => Number(sql('SELECT count(*) FROM inspections'))
const progress = () => JSON.parse(app.php('-r', `require 'src/bootstrap.php';
  echo json_encode(ledgerInspectionProgress(connectDb(loadConfig()), 1));`))
const payload = async (actor, ids, changes = {}) => {
  const { body } = await actor(entry)
  const rows = ids.map(id => ({
    target: String(id), revision: body.match(new RegExp('data-target="' + id + '"[^>]*data-revision="([0-9-]+)"'))?.[1],
    result: 'normal', finding: '', action: '', minutes: '', playground: '', source: 'unknown',
  }))
  return { key: hidden(body, 'key'), csrf: hidden(body, 'csrf'), department_id: '1', id: '1', type: '3',
    person: 'm1', inspected_on: '2026-03-31', rows: JSON.stringify(rows), ...changes }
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
  sql(`INSERT INTO persons(name,kind,can_work,can_inspect) VALUES
    ('点検員甲','internal',1,1), ('移設先の点検員','external',0,1), ('作業のみ','internal',1,0)`)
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
  check((await request(entry + '&layout=11-0-work')).body.includes('layout=11-0-work#inspection-entry-basic"')
    && (await request(entry + '&layout=11-0-ledger-work')).body.includes('layout=11-0-ledger-work#inspection-entry"'),
    '点検からの復帰先は左ナビの分類ではなく、開いていた詳細タブで決める')
  check(form.status === 200 && form.body.includes('layout=01-123') && form.body.includes('公園1')
    && !form.body.includes('設備名12') && !form.body.includes('class="panes"'), '点検専用画面と復帰情報')
  check(form.body.includes('選択行の共通項目') && form.body.includes('対象ごとの入力')
    && form.body.includes('<th scope="col">実施した対象</th>'), '共通項目と対象ごとの列見出し')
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
  // 直前のロールバック後、別セッションでは確認をやり直す。確定応答は画面に渡さない。
  const password = app.php('-r', `require 'src/bootstrap.php';
    $db=connectDb(loadConfig());
    $value=newKey();
    $db->prepare("UPDATE users SET password_hash=? WHERE id=1")->execute([password_hash($value, PASSWORD_DEFAULT)]);
    echo $value;`)
  const session = client()
  const renewed = (page, fields) => session(app.actors[0].host, page, fields)
  const csrf = hidden((await renewed('login')).body, 'csrf')
  check((await renewed('login', { login: 'staff1', password, csrf })).status === 303, '同じ職員で再ログイン')
  const afterLogin = await renewed(entry)
  const resumed = { ...batch, csrf: hidden(afterLogin.body, 'csrf') }
  check(afterLogin.body.includes('data-actor="1"') && resumed.csrf !== batch.csrf && (await save(batch, renewed)).status === 403,
    '再認証後の職員を照合でき、古い送信元トークンを拒否')
  check((await save(resumed, renewed)).error === 'VERSION_CONFLICT' && !count(), '未確定で確認情報がない場合は再確認を要求')
  check((await post(renewed, resumed)).status === 200, '元の対象・入力・版・キーを再確認')
  check((await save(resumed, renewed)).status === 200, '再確認後に確定し、応答本文を破棄')
  const committedOnce = () => count() === 8 && sql('SELECT count(*) FROM inspection_batches') === '1'
    && sql("SELECT count(*) FROM audit_events WHERE action='inspection.create'") === '8'
  check(committedOnce(), '確定応答を破棄しても業務行・受付・成功監査は保存済み')
  const retryBusy = await app.withLock('IMMEDIATE', () => save(resumed, renewed))
  check(retryBusy.status === 503 && retryBusy.error === 'DB_BUSY_RETRYABLE' && committedOnce(), '再送のロック超過は初回確定に影響しない')
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=1")
  const revoked = await save(resumed, renewed)
  check(revoked.status === 403 && !JSON.parse(revoked.body).latest && !revoked.body.includes('摩耗'), '権限失効後は受付済みでも最新値を返さない')
  sql("UPDATE user_department_roles SET role='staff' WHERE user_id=1")
  const saved = await save(batch)
  check(saved.status === 200 && JSON.parse(saved.body).saved === 8 && count() === 8, '全件再試行')
  check(JSON.parse(saved.body).previous[1].finding === '<摩耗>', '保存後も選択した対象の前回結果を更新できる')
  check((await save(resumed, renewed)).status === 200 && committedOnce(), '再認可と同じ要求の再送で重複なし')
  check((await save({ ...batch, type: '4' })).error === 'IDEMPOTENCY_CONFLICT', '異なる内容で再送')
  sql(`UPDATE inspection_batches SET created_at='2000-01-01T00:00:00+09:00' WHERE idempotency_key='${batch.key}'`)
  check((await save(batch)).status === 200 && committedOnce(), '一括点検は単件の期限後も再送可能')
  const report = (await request(history + '&group=play')).body
  check(report.includes('8 / 10件（80%）') && (report.match(/<td[^>]*>未点検（条件に合う記録なし）<\/td>/g) || []).length === 2, '8件だけを数える')
  check(report.includes('&lt;摩耗&gt;') && report.includes('確認中') && report.includes('点検員甲') && report.includes('15'),
    '指摘・対応・点検者・時間とHTMLエスケープ')
  check((await request(history + '&playground=5&type=3&person=m1')).body.includes('点検履歴（1件）'), '独立した絞り込み')
  check((await request(history + '&from=2026-04-01')).body.includes('0 / 10件（0%）'), '年度境界')
  const reversed = await request(history + '&type=3&from=2026-04-01&to=2026-03-31')
  check(reversed.status === 422 && reversed.body.includes('href="#to"') && reversed.body.includes('value="3" selected>日常点検')
    && reversed.body.includes('value="2026-04-01"') && !reversed.body.includes('検索条件に合う最新結果'), '期間エラーでも絞り込みを保持')
  check(reversed.body.includes('id="menu-toggle"') && reversed.body.includes('href="/?page=inspection-coverage&amp;department_id=1&amp;id=1'),
    '期間エラー後も選択中の公園を引き継いで所管集計に移れる')
  check((await request('inspection-history&department_id=1&id=2&group=play')).body.includes('対象なし'), '分母0')
  const staleType = JSON.parse((await post(request, {
    ...batch, key: hidden((await request(entry)).body, 'key'),
  })).body)
  check(staleType.latest.errors[0].current.type_name === 'すべり台', '競合時に先行登録者が設定した遊具種別を表示')
  const second = changeRow(await payload(request, [1, 0, 11], { type: '4' }), 2, { result: 'repair_needed' })
  check((await post(request, second)).status === 200 && (await save(second)).status === 200 && count() === 11, '同日の複数回・公園・他設備')
  const overview = (await viewer('parks' + scope)).body
  const previousResult = (body, id) => body.split(`id="previous-${id}"`)[1].split('</button>')[0]
  const sheet = (await request(entry)).body
  check(previousResult(sheet, 11).includes('要修繕') && previousResult(sheet, 1).includes('異常なし')
    && previousResult(sheet, 0).includes('異常なし') && previousResult(sheet, 10).includes('未点検'),
  '前回判定を対象ごとに分け、同日の最後の点検を優先')
  check(overview.includes('稼働中の設備 11件を表示') && overview.includes('未点検 2件を表示')
    && overview.includes('直近で要修繕 1件を表示'), '設備の台帳件数だけを数え、数量、公園全体、同日再点検を重複加算しない')
  const equipmentResult = (body, id) => body.split(`id="equipment-${id}"`)[1].split('</summary>')[0]
  check(equipmentResult(overview, 11).includes('要修繕') && equipmentResult(overview, 1).includes('異常なし'),
    '設備ごとの表示は公園全体や他の設備の判定と混ぜない')
  const initialProgress = progress()
  check(initialProgress[1].done === 9 && initialProgress[1].total === 11
    && initialProgress[1].repair_needed === 1 && initialProgress[1].prohibited === 0
    && initialProgress[2].done === 0 && initialProgress[2].total === 0 && !initialProgress[3],
  '一覧の進捗は詳細と同じ設備単位で、設備なしの公園を残し、別所管を除外する')
  sql("UPDATE inspections SET result_code='prohibited' WHERE id=1")
  check(progress()[1].prohibited === 0, '同日の後続の異常なしが使用禁止に優先')
  sql("UPDATE inspections SET inspected_on='2026-04-01' WHERE id=1")
  const later = progress()[1]
  check(later.prohibited === 1 && later.repair_needed === 1 && later.done === 9,
    '登録順より点検日を優先し、使用禁止と要修繕を別々に集計')
  sql("UPDATE inspections SET inspected_on='2026-03-31' WHERE id=1")
  sql("UPDATE inspections SET result_code='repair_needed' WHERE id=1")
  check((await viewer('parks' + scope)).body.includes('直近で要修繕 1件を表示'), '同日の再点検で正常なら当初の要修繕を数えない')
  sql("UPDATE inspections SET record_status='void' WHERE equipment_id=11")
  const afterVoid = (await viewer('parks' + scope)).body
  check(previousResult((await request(entry)).body, 11).includes('未点検'), '取消済みの判定を一括入力に残さない')
  const replayAfterVoid = JSON.parse((await save(second)).body)
  check(!replayAfterVoid.previous[11] && replayAfterVoid.previous[1].result === '異常なし', '再送時は取消済みの対象だけ未点検に戻す')
  check(afterVoid.includes('直近で要修繕 0件を表示') && afterVoid.includes('未点検 3件を表示'), '取消後の設備を未点検に戻す')
  check(equipmentResult(afterVoid, 11).includes('未点検'), '取消済みの判定を設備の最新状態に残さない')
  check(progress()[1].done === 8, '取消した設備を一覧でも未点検に戻す')
  sql("UPDATE inspections SET result_code='observe' WHERE id=1")
  sql("UPDATE inspections SET record_status='active' WHERE equipment_id=11")
  const equipmentLayout = '11-220-ledger-equipment.' + Buffer.from('遊具&1').toString('hex')
  const narrowed = await viewer(history + '&layout=' + equipmentLayout)
  check(narrowed.body.includes('layout=' + equipmentLayout + '#detail')
    && narrowed.body.includes(`name="layout" value="${equipmentLayout}"`), '点検履歴の再検索と詳細への復帰で設備の検索語を保持')
  const restored = await viewer(history + '&layout=11-220-ledger-equipment-repair')
  check(restored.body.includes('layout=11-220-ledger-equipment-repair#detail'), '点検履歴から要修繕の絞り込みに戻れる')
  const summary = (await request(history)).body
  check(summary.includes('8 / 10件（80%）') && summary.includes('公園全体　1 / 1件') && summary.includes('その他の設備　1 / 1件')
    && summary.indexOf('異常なし') < summary.indexOf('要経過観察'), '最新と履歴、対象別の重複排除')
  check((await request(history + '&target=11')).body.includes('点検履歴（1件）'), '遊具以外も保持')
  const period = '&from=2026-03-31&to=2026-03-31'
  const dashboard = await viewer(coverage + period + '&id=1&q=公園&layout=11-123&back_status=active')
  check((await viewer('parks&department_id=1')).body.includes('所管の点検率と未点検一覧')
    && dashboard.status === 200 && dashboard.body.includes('公園全体の未点検（1件）')
    && dashboard.body.includes('公園2') && dashboard.body.includes('8 / 10件') && dashboard.body.includes('80%')
    && !dashboard.body.includes('権限外公園'), '閲覧者が所管内の公園と遊具の点検率を別に確認')
  check(dashboard.body.includes('aria-label="遊具の点検済み 8 / 10件、全対象を表示"'), '読み上げでも点検済みと分母を区別')
  check(dashboard.body.includes('絞り込み中') && dashboard.body.includes('2026-03-31 ～ 2026-03-31')
    && dashboard.body.includes('公園全体の未点検 1件を表示" aria-current="true"'), '期間と明細の選択を明示')
  const missingPlay = body => body.match(/href="([^"]+)" aria-label="遊具の未点検 2件を表示"/)[1]
    .replaceAll('&amp;', '&').split('#')[0].split('?page=')[1]
  const drill = missingPlay(dashboard.body)
  const pending = (await viewer(drill)).body
  const coverageReturn = body => body.match(/href="\/\?page=(parks[^"]+)">公園台帳に戻る/)[1].replaceAll('&amp;', '&')
  const ledgerLink = coverageReturn(pending)
  check(ledgerLink.includes('id=1&q=' + encodeURIComponent('公園')) && ledgerLink.includes('layout=11-123&status=active#detail')
    && !ledgerLink.includes('group=play') && (await viewer(ledgerLink.split('#')[0])).status === 200, '明細から台帳の選択・検索・位置だけを復元')
  const workLayout = '&layout=11-0-work-work'
  const fromDetail = detail.body.match(/href="\/\?page=(inspection-coverage[^"]+)">点検率と未点検一覧/)[1].replaceAll('&amp;', '&')
  const fromMenu = detail.body.match(/href="\/\?page=(inspection-coverage[^"]+)">所管の点検率と未点検一覧/)[1].replaceAll('&amp;', '&')
  const workDashboard = (await viewer(fromDetail + workLayout + period)).body
  const workReturn = coverageReturn((await viewer(missingPlay(workDashboard))).body)
  const returned = await viewer(workReturn.split('#')[0])
  check(workDashboard.includes('name="from_detail" value="1"') && workReturn.endsWith(workLayout + '#inspection-coverage')
    && /id="park-1"[^>]*aria-current="true"/.test(returned.body) && returned.body.includes('id="inspection-coverage"'),
    '再集計と未点検件数のリンクに復帰元を引き継ぎ、元の公園の点検・日誌タブの呼出元に戻る')
  check(coverageReturn((await viewer(fromMenu + workLayout)).body) === workReturn.split('#')[0] + '#detail',
    '同じ公園と点検・日誌タブでも左ナビからは詳細全体に戻る')
  check(coverageReturn((await viewer(fromDetail + '&layout=11-0-work')).body).endsWith('#detail')
    && coverageReturn((await viewer(coverage + '&from_detail=1' + workLayout)).body).endsWith('#results'),
    '該当タブを開いていないときや公園未選択時は詳細の呼出元を仮定しない')
  check(drill.includes(period) && pending.includes('遊具の未点検（2件）')
    && pending.includes('設備名9（') && pending.includes('設備名10（') && !pending.includes('設備名1（')
    && !pending.includes('設備名12'), '件数リンクで日付を引き継ぎ未点検の2件だけを表示')
  const targetLink = pending.match(/href="\/\?page=(inspection-history[^"]+)"/)[1].replaceAll('&amp;', '&')
  const missing = (await viewer(targetLink)).body
  check(missing.includes('対象：設備名9（設備ID 9）') && missing.includes('2026-03-31 ～ 2026-03-31')
    && missing.includes('未点検（条件に合う記録なし）'), '所管から開いた個別履歴で対象と期間を照合')
  check(targetLink.includes('target=9') && targetLink.includes(period) && (await viewer(targetLink)).body.includes('点検履歴（0件）'),
    '明細から同じ条件で点検履歴を照合')
  const completed = (await request(play + '&show=all')).body
  check(completed.includes('遊具の全対象（10件）') && completed.includes('異常なし') && !completed.includes('要経過観察')
    && completed.includes('8 / 10件'), '同日再点検は最後の結果だけを表示し分子は増やさない')
  check((await request(coverage + '&group=other')).body.includes('その他の設備の未点検（0件）')
    && (await request(play + '&from=2026-04-01')).body.includes('遊具の未点検（10件）'), '一般設備の点検と年度境界')
  check((await request(coverage + '&group=other')).body.includes('すべて点検済み')
    && (await request(play + '&status=retired')).body.includes('条件に合う台帳はありません'), '全件点検済みと分母ゼロの区別')
  check((await request(play + '&status=retired')).body.includes('対象なし')
    && !(await request(play + '&status=retired')).body.includes('0 / 0'), '撤去済み設備がない場合の分母0')
  const invalidPeriod = await request(play + '&from=2026-04-01&to=2026-03-31')
  check(invalidPeriod.status === 422 && invalidPeriod.body.includes('href="#to"')
    && invalidPeriod.body.includes('aria-describedby="period-error"') && invalidPeriod.body.includes('id="period-error"')
    && invalidPeriod.body.includes('value="2026-04-01"') && !invalidPeriod.body.includes('区分別の点検率'), '期間逆転時は集計を出さない')
  check((await request('inspection-coverage&department_id=2')).status === 404
    && (await request(play + '&show=bad')).status === 404, '他部署・不正な指定を拒否')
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
  check(JSON.parse(conflict.body).latest.errors[0].current.previous.result === '異常なし', '競合後の再編集で前回判定も更新')
  check(JSON.parse(conflict.body).latest.errors[0].current.last.person === 'm1', '競合の比較では点検者名だけでなく共通人物IDも区別')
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
  check((await viewer('parks' + scope)).body.includes('稼働中の設備 10件を表示'), '移設元の撤去済み設備を概要から除外')
  const movedProgress = progress()
  check(movedProgress[1].done === 8 && movedProgress[1].total === 10
    && movedProgress[2].done === 0 && movedProgress[2].total === 1,
  '一覧で移設元の撤去済み設備を除き、移設先の新しい設備を未点検として数える')
  const retired = (await request(play + '&status=retired&show=all')).body
  check(retired.includes('設備名1（設備ID 1）') && retired.includes('1 / 1件')
    && (await request(play + '&status=active')).body.includes('遊具の未点検（3件）'), '撤去済みの履歴は旧公園で集計し移設後の新しい個体を未点検とする')
  const incoming = await payload(request, [13], { id: '2', rows: JSON.stringify([
    { target: '13', revision: '1-1-0', result: 'normal', source: 'unknown' },
  ]) })
  check((await post(request, incoming)).status === 422 && sql('SELECT playground_type_id FROM equipments WHERE id=13') === '5',
    '移設前の点検を新公園に登録できず種別を引き継ぐ')
  const beforeMove = { ...incoming, inspected_on: '2026-04-10', person: 'm2' }
  check((await post(request, beforeMove)).status === 200 && (await save(beforeMove)).status === 200, '再移設前の点検')
  const moveAgain = await request('equipment&department_id=1&id=2&mode=move&equipment_id=13')
  const unknownDate = { ...transfer, id: '2', equipment_id: '13', destination_id: '1', transferred_on: '',
    expected_version: hidden(moveAgain.body, 'expected_version'), key: hidden(moveAgain.body, 'key') }
  check((await request('equipment', unknownDate)).status === 303, '日付不明の再移設')
  const back = await payload(request, [14])
  check((await post(request, back)).status === 422
    && (await post(request, { ...back, inspected_on: '2026-04-01' })).status === 422
    && (await post(request, { ...back, inspected_on: '2026-04-10' })).status === 200,
    '移設日不明でも旧所属での最終点検日を下限とし、当日は許可する')
  const moveBack = await request('equipment' + scope + '&mode=move&equipment_id=14')
  check((await request('equipment', { ...transfer, equipment_id: '14', key: hidden(moveBack.body, 'key'),
    expected_version: hidden(moveBack.body, 'expected_version'), transferred_on: '2026-04-09' })).status === 422,
    '移設日不明でも旧所属での点検より前には再移設しない')
  // 架空の変更日を固定し、実行日とは独立に導入前・境界・改名後を確認する。
  sql("UPDATE inspection_department_history SET effective_from='2026-01-01' WHERE facility_id=1")
  sql("UPDATE inspection_type_history SET effective_from='2026-01-01' WHERE equipment_id=9")
  sql("UPDATE departments SET name='現公園課' WHERE id=1")
  sql("UPDATE master_items SET name='現器具' WHERE id=1")
  sql("UPDATE inspection_department_history SET effective_from='2026-02-01' WHERE facility_id=1 AND name='現公園課'")
  sql("UPDATE inspection_type_history SET effective_from='2026-02-01' WHERE equipment_id=9 AND name='現器具'")
  const before = await payload(request, [9, 0], { inspected_on: '2026-01-31' })
  const prior = JSON.parse((await post(request, before)).body).targets
  check(prior[9].snapshot.snapshot_source === 'historical' && prior[9].snapshot.type_name_at_event === '改名した器具'
    && prior[0].snapshot.department_name_at_event === '公園課' && !prior[0].snapshot.type_name_at_event,
  '自動適用は変更日前日まで旧名称、公園は所管のみ')
  const boundary = { ...before, inspected_on: '2026-02-01' }
  const now = JSON.parse((await post(request, boundary)).body).targets
  check(now[9].snapshot.type_name_at_event === '現器具' && now[0].snapshot.department_name_at_event === '現公園課'
    && (await save(boundary)).status === 200, '変更当日は新しい履歴、手動の不明指定は無効')
  const retro = await payload(request, [9, 10, 0], { inspected_on: '2025-12-31' })
  check((await post(request, changeRow(retro, 0, { source: '' }))).status === 422
    && (await post(request, changeRow(retro, 0, { source: 'historical' }))).status === 422,
  '導入前は根拠の選択が必須で履歴を捏造できない')
  const explicit = { source: 'confirmed', department_name_at_event: '旧緑地係', type_name_at_event: '旧器具',
    confirmation_reference: '控え<01>', confirmed_by: '2' }
  const mixed = changeRow(changeRow(retro, 0, { source: 'estimated' }), 1, explicit)
  const priorCount = count()
  check(!form.body.includes('原資料で確認') && (await post(request, mixed)).status === 403
    && (await save(mixed)).status === 403 && count() === priorCount, '通常職員の原資料確認を一括でも拒否')
  sql('UPDATE inspection_confirmation_grants SET allowed=1 WHERE user_id=1')
  check((await request(entry)).body.includes('原資料で確認')
    && (await post(request, changeRow(mixed, 1, { confirmation_reference: ' ' }))).status === 422
    && (await post(request, changeRow(mixed, 1, { type_name_at_event: '' }))).status === 422
    && (await post(request, changeRow(mixed, 1, { department_name_at_event: '' }))).status === 422,
  '別資格でのみ表示し参照番号と当時名称を検証')
  const partial = await payload(request, [10], { inspected_on: '2026-01-31' })
  const unknownType = JSON.parse((await post(request, partial)).body).targets[10].snapshot
  const confirmedType = JSON.parse((await post(request, changeRow(partial, 0, explicit))).body).targets[10].snapshot
  check(unknownType.department_name_at_event === '公園課' && unknownType.type_name_at_event === null
    && confirmedType.department_name_at_event === '公園課' && confirmedType.type_name_at_event === '旧器具',
  '履歴のある所管は不明・原資料確認で上書きせず、種別だけを補う')
  const review = JSON.parse((await post(request, mixed)).body).targets
  check(review[9].snapshot.snapshot_source === 'estimated' && review[9].snapshot.department_name_at_event === '公園課'
    && review[9].snapshot.type_name_at_event === '改名した器具' && review[10].snapshot.confirmed_by === 1
    && review[0].snapshot.snapshot_source === 'unknown' && !review[0].snapshot.department_name_at_event,
  '最古の推定候補・原資料・不明を行別に確認')
  sql('UPDATE inspection_confirmation_grants SET allowed=0 WHERE user_id=1')
  check((await save(mixed)).status === 403 && count() === priorCount, '確認後の資格失効で全件取消')
  sql("UPDATE inspection_confirmation_grants SET allowed=1, revision='new' WHERE user_id=1")
  check((await save(mixed)).status === 409 && (await post(request, mixed)).status === 200
    && (await save(mixed)).status === 200 && (await save(mixed)).status === 200 && count() === priorCount + 3,
  '再付与後は全件再確認、同内容の再送で重複なし')
  check((await save(changeRow(mixed, 1, { confirmation_reference: '別資料' }))).error === 'IDEMPOTENCY_CONFLICT',
    '根拠を変えた再送を拒否')
  check(sql(`SELECT count(*) FROM inspections i JOIN audit_events a ON a.target_id=i.id AND a.action='inspection.create'
    WHERE i.snapshot_source='confirmed' AND i.confirmed_by=1 AND i.created_by=1 AND i.department_id_at_event IS NULL
      AND i.type_id_at_event IS NULL AND i.department_name_at_event='旧緑地係' AND i.type_name_at_event='旧器具'
      AND i.confirmation_reference='控え<01>' AND json_extract(a.details,'$.confirmation_reference')=i.confirmation_reference
      AND json_extract(a.details,'$.confirmed_by')=1 AND json_extract(a.details,'$.inspected_on')='2025-12-31'`) === '1',
  '当時の名称と参照番号、実際の入力者・確認者、業務日を保存し監査')
  const evidence = (await request(history)).body
  check(['旧緑地係', '控え&lt;01&gt;', '確認者ID 1', '推定', '履歴あり', '当時情報不明'].every(text => evidence.includes(text)),
    '履歴で根拠別に表示し参照番号をエスケープ')
  sql('UPDATE inspection_confirmation_grants SET allowed=0 WHERE user_id=1')
  check((await save(mixed)).status === 403, '保存済みでも再送時に原資料確認資格を再検証')
  const pendingEquipment = await payload(request, [9])
  check((await post(request, pendingEquipment)).status === 200, '設備の利用停止前に点検を確認')
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  const parkDashboard = await request(coverage)
  check(parkDashboard.status === 200 && !parkDashboard.body.includes('遊具') && !parkDashboard.body.includes('設備')
    && (await request(play)).status === 404, '設備停止後は集計と明細の両方から設備を除外')
  const parkForm = await request(entry)
  const parkReport = await request(history)
  check((await request(history + '&group=play')).status === 404
    && (await request(history + '&group=other')).status === 404
    && (await request(history + '&status=retired')).status === 404
    && (await request(history + '&status=active')).status === 404
    && (await request(history + '&group=park')).body.includes('公園全体　1 / 1件'),
  '設備停止後は履歴画面で変更できない設備条件付きの旧URLを拒否し公園全体は表示')
  check(parkForm.status === 200 && parkForm.body.includes('data-target="0"') && !parkForm.body.includes('設備名')
    && parkReport.body.includes('公園全体　1 / 1件') && !parkReport.body.includes('すべり台')
    && !parkReport.body.includes('移設先の点検員') && !parkReport.body.includes('摩耗')
    && (await request(history + '&target=9')).status === 404 && (await request(history + '&playground=5')).status === 404,
  '設備停止中は公園全体のみを表示し設備固有の候補・履歴を開示しない')
  check((await save(pendingEquipment)).status === 404 && (await save(batch)).status === 404
    && (await save(boundary)).status === 404, '設備を含む点検の保存・再送は公園との混在時も拒否')
  const parkOnly = await payload(request, [0])
  check((await post(request, parkOnly)).status === 200 && (await save(parkOnly)).status === 200
    && (await save(parkOnly)).status === 200 && count() === priorCount + 4, '設備停止中も公園全体の点検は保存・再送できる')
  sql(`UPDATE inspection_batches SET created_at='2000-01-01T00:00:00+09:00' WHERE idempotency_key='${parkOnly.key}'`)
  check((await save(parkOnly)).error === 'IDEMPOTENCY_CONFLICT' && count() === priorCount + 4, '単件点検の期限後は履歴を保ち再送拒否')
  sql("DELETE FROM feature_limits WHERE feature='equipment'")
  const pendingPark = await payload(request, [0])
  check((await post(request, pendingPark)).status === 200, '点検の利用停止前に公園全体の点検を確認')
  const beforeRetirement = count()
  // 受付期限と公園の状態を独立に検証するため、期限内の受付を用意する。
  sql(`UPDATE inspection_batches SET created_at=strftime('%Y-%m-%dT%H:%M:%S+09:00','now','+9 hours')
    WHERE idempotency_key='${parkOnly.key}'`)
  sql("UPDATE facilities SET status='retired' WHERE id=1")
  check((await request(entry)).status === 409 && (await post(request, pendingPark)).error === 'DELETED_CONFLICT'
    && (await save(pendingPark)).error === 'DELETED_CONFLICT' && count() === beforeRetirement,
  '廃止後は入力・確認・確定を拒否する')
  check((await request(history)).status === 200 && (await save(parkOnly)).status === 200
    && count() === beforeRetirement, '廃止後も履歴と確定済みの結果は参照できる')
  sql("UPDATE facilities SET status='active' WHERE id=1")
  for (const department of ['1', 'NULL']) {
    sql(`INSERT INTO feature_limits VALUES ('park','inspection',${department})`)
    const ledger = await request('parks' + scope)
    check(!ledger.body.includes('inspection-coverage') && (await viewer(coverage)).status === 404, '点検停止中は集計の入口も直接参照も不可')
    check(!ledger.body.includes('直近で要修繕') && !ledger.body.includes('未点検')
      && !ledger.body.includes('repair_needed'), '点検停止時は台帳概要にも設備行にも結果を出さない')
    check(ledger.status === 200 && !ledger.body.includes('点検を登録') && !ledger.body.includes('点検履歴')
      && (await request(entry)).status === 404 && (await viewer(history)).status === 404
      && (await request(history)).status === 404, `台帳の権限があっても点検停止中は登録画面・履歴を開けない ${department}`)
    check((await post(request, pendingPark)).status === 404 && (await save(pendingPark)).status === 404
      && (await save(parkOnly)).status === 404 && (await save(batch)).status === 404 && count() === priorCount + 4,
    `点検停止中は確認・保存・公園と設備の再送を拒否 ${department}`)
    sql("DELETE FROM feature_limits WHERE feature='inspection'")
  }
  sql("UPDATE master_items SET name='変更後',active=0 WHERE id=3")
  check((await request(history + '&type=3')).body.includes('日常点検') && (await post(request, old)).status === 422,
    '改名と無効化で過去の表示を維持')
  check((await viewer(history)).status === 200 && (await viewer(entry)).status === 403,
    '点検再開後も閲覧者の権限は履歴の参照のみ')
  // 旧版から残る点検者 ID 1 は、同じ番号の共通人物 m1 とは別の履歴。
  sql("INSERT INTO inspection_persons(id,name) VALUES (1,'旧点検員')")
  sql("UPDATE inspections SET local_person_id=1, inspector_person_id=NULL, inspector_name='旧点検員' WHERE id=1")
  const legacy = (await request(history + '&person=1')).body
  const fresh = await payload(request, [9], { type: '4' })
  check(legacy.includes('点検履歴（1件）') && legacy.includes('旧点検員')
    && !(await request(entry)).body.includes('旧点検員') && (await post(request, { ...fresh, person: '1' })).status === 404,
  '旧版の点検者を共通人物と混同せず、以前の履歴からのみ参照')
  check((await post(request, { ...fresh, person: '', inspector: '登録不可' })).status === 422
    && (await post(request, { ...fresh, person: 'm3' })).status === 404, '自由入力や作業専用の人物で点検を登録しない')
  check((await post(request, fresh)).status === 200, 'マスタから点検者を選択')
  sql('INSERT INTO person_hidden VALUES (1,1)')
  check((await save(fresh)).status === 404 && !(await request(entry)).body.includes('点検員甲')
    && (await request(history + '&person=m1')).body.includes('点検員甲'), '非表示後は保存を拒否し履歴だけに残す')
  sql('INSERT INTO master_hidden VALUES (4,1),(5,1)')
  check((await post(request, { ...fresh, person: 'm2' })).status === 422
    && (await request(history + '&type=4&playground=5')).body.includes('定期点検'), '点検種別・遊具種別の非表示と既存履歴を区別')
  sql('UPDATE facilities SET department_id=2 WHERE id=1')
  check((await viewer(workReturn.split('#')[0])).status === 404, '未点検一覧から復帰する公園が他所管へ移った場合は別の公園を表示しない')
  check((await request(history)).status === 404 && (await save(batch)).status === 404
    && !(await request('inspection-history&department_id=1&id=2')).body.includes('点検員甲'), '所管変更後の履歴・再送・候補を拒否')
  check(!(await request(play)).body.includes('公園1（'), '他所管へ移った公園は集計対象外')
  sql(`WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<51)
    INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    SELECT 'park',1,'追加公園','追加公園',1,'2026-01-01' FROM n`)
  const firstPage = (await viewer(coverage + '&show=all')).body
  const secondPage = (await viewer(coverage + '&show=all&start=51')).body
  check(firstPage.includes('1～50件目') && firstPage.includes('start=51') && secondPage.includes('51～52件目')
    && secondPage.includes('start=1') && (secondPage.match(/の点検履歴/g) || []).length === 2, '同名公園も台帳ID順で50件ずつ照合')
  const paged = (await viewer(coverage + '&show=all&id=2&from_detail=1' + workLayout)).body
  const nextPage = paged.match(/href="\/\?page=([^"#]+)#targets">次へ/)[1].replaceAll('&amp;', '&')
  check(coverageReturn((await viewer(nextPage)).body).endsWith('id=2' + workLayout + '#inspection-coverage'),
    '明細の次ページからも元の公園の呼出元に戻る')
  console.log('inspections: ' + checks + ' 件検証')
} finally {
  await app.dispose()
}

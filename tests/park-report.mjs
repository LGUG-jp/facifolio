import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 0)
const { sql, actors: [{ request: admin }, { request }, { request: viewer }] } = app
let checks = 0
function check(ok, message) {
  assert.ok(ok, message)
  checks++
}
const url = 'park-report&department_id=1&q=中央'
async function grant(allow) {
  const { body } = await admin('csv-settings')
  const form = body.split('value="park-report-grant"')[1]
  return admin('csv-settings', { csrf: hidden(body, 'csrf'), action: 'park-report-grant',
    revision: hidden(form, 'revision'), user_id: '3', department_id: '1', allow, confirm: '1',
    reason: '架空帳票', end_condition: '作業終了' })
}
try {
  app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', '--', `
    UPDATE users SET is_admin=1 WHERE id=1;
    INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture');
    UPDATE user_department_roles SET role='viewer' WHERE user_id=3;
    INSERT INTO departments(name,effective_from) VALUES ('他課','2020-01-01');
    INSERT INTO facilities(id,domain,department_id,name,search_name,version,management_no,created_by,created_at) VALUES
      (101,'park',1,'中央公園','中央公園',3,'0012',2,'2025-04-01'),
      (205,'park',1,'中央公園','中央公園',3,'12',2,'2025-04-01'),
      (206,'park',1,'東公園','東公園',3,'13',2,'2025-04-01'),
      (306,'park',2,'中央公園','中央公園',3,'14',2,'2025-04-01');
    INSERT INTO master_items(domain,template_key,category,name) VALUES
      ('park','park.first','facility_type','街区公園'),('park','park.second','facility_type','児童公園');
    UPDATE facilities SET type_master_id=1 WHERE id=101;
    INSERT INTO template_applications VALUES ('common',1,'2026-01-01','setup',3,'fixture');
    INSERT INTO master_items(id,domain,template_key,category,name) VALUES
      (3,'common','common.east','area','東部'),(4,'common','common.north','area','北部'),
      (5,'common','common.west','area','西部');
    UPDATE facilities SET area_master_id=3 WHERE id=206;
    INSERT INTO facilities(id,domain,department_id,name,search_name,area_master_id,management_no,created_by,created_at) VALUES
      (401,'park',1,'みどり公園','ミドリ公園',3,'E01',2,'2025-04-01'),
      (402,'park',1,'みどり公園','ミドリ公園',4,'N01',2,'2025-04-01'),
      (403,'park',1,'みどり公園','ミドリ公園',5,'W01',2,'2025-04-01');
    INSERT INTO custom_field_definitions(id,template_key,target_entity,label,data_type,value_state_mode) VALUES
      (23,'bench','facility','ベンチ数','integer','extended'),
      (31,'sign','facility','旧案内板','text','extended'),
      (45,'other','facility','別名札','text','standard'),
      (46,'hidden','equipment','設備専用','text','standard'),
      (47,'class','facility','区分','select','standard');
    INSERT INTO custom_field_options(id,field_id,label) VALUES (1,47,'2'),(2,47,'別の区分');
    INSERT INTO custom_field_values(facility_id,field_id,value_state,option_id) VALUES (101,47,'entered',1);
    UPDATE custom_field_definitions SET target_type_id=1 WHERE id=31;
    INSERT INTO custom_field_values(facility_id,field_id,value_state,value_raw) VALUES
      (101,23,'entered','0'),(101,31,'entered','東口, "緑"'),(101,45,'entered','別の値'),
      (205,31,'entered','=1+2');
    INSERT INTO park_csv_mappings(user_id,department_id,columns_json,revision) VALUES (2,1,'{}','original');`)
  const list = await request('parks&department_id=1&q=中央&daily=1')
  check(list.body.includes('page=park-report') && list.body.includes('back_daily=1'), '一覧から条件を引き継ぐ')
  const page = await request(url)
  check(page.status === 200 && page.body.includes('0012') && !page.body.includes('東公園'), '所管と検索語')
  check(!page.body.includes('設備専用'), '設備の項目を表示しない')
  check(page.body.includes('id="report-count"') && page.body.includes('id="report-order"')
    && page.body.includes('台帳ID 101') && page.body.includes('台帳ID 205'), '出力件数と列順を照合し台帳IDで識別')
  const input = { csrf: hidden(page.body, 'csrf'), department_id: '1', q: '中央', scope: 'all', purpose: '架空帳票',
    order_field_31: '2', heading_field_31: '@案内', order_management_no: '1', heading_management_no: '番号',
    order_field_23: '3', heading_field_23: '台数', revision: '', action: 'export' }
  const post = (patch = {}) => request('park-report', { ...input, ...patch })
  const search = 'parks&department_id=1&q=ミドリ&area='
  const candidates = async area => {
    const response = await request(search + area + '&suggest=1')
    assert.equal(response.status, 200)
    return JSON.parse(response.body).parks.map(row => Number(row.id)).sort()
  }
  const regionExport = back_area => post({ q: 'ミドリ', back_area })
  check((await candidates('4')).join() === '402' && (await regionExport('4')).body === "番号,'@案内,台数\r\nN01,,\r\n",
    '単一地域の旧URLと帳票条件は北部だけ')
  const regions = (await request(search + '3.4')).body
  check(/一覧（2\s*件）/.test(regions) && regions.includes('E01') && regions.includes('N01') && !regions.includes('W01')
    && (await candidates('3.4')).join() === '401,402', '一覧と候補は東部・北部のいずれかでミドリに一致する公園だけ')
  function link(body, expected) {
    for (const [, href] of body.matchAll(/href="\/\?([^"#]+)/g)) {
      const params = new URLSearchParams(href.replaceAll('&amp;', '&'))
      if (Object.entries(expected).every(([key, value]) => params.get(key) === value)) return params.toString().slice('page='.length)
    }
    throw Error(`リンクがありません: ${JSON.stringify(expected)}`)
  }
  const back = { department_id: '1', q: 'ミドリ', back_area: '3.4' }
  const report = await request(link(regions, { page: 'park-report', ...back }))
  const origin = { page: 'parks', department_id: '1', q: 'ミドリ', area: '3.4' }
  check(report.body.includes('name="back_area" value="3.4"') && report.body.includes('すべて（2件）')
    && (await request(link(report.body, origin))).body.includes('N01'), '帳票フォームと台帳への復帰で両地域を保持')
  const history = await request('history&domain=park&id=401&' + new URLSearchParams(back))
  check(history.status === 200 && link(history.body, { ...origin, id: '401' }), '登録履歴から両地域と公園の選択を保持して復帰')
  check((await regionExport('3.4')).body === "番号,'@案内,台数\r\nE01,,\r\nN01,,\r\n", '帳票も同じ2件だけを出力')
  for (const [change, restore] of [
    ['UPDATE master_items SET active=0 WHERE id=4', 'UPDATE master_items SET active=1 WHERE id=4'],
    ['INSERT INTO master_hidden VALUES (4,1)', 'DELETE FROM master_hidden WHERE master_id=4'],
  ]) {
    sql(change)
    const unavailable = await request(search + '3.4')
    check(unavailable.body.includes('利用できない条件') && !unavailable.body.includes('E01')
      && (await candidates('3.4')).length === 0 && (await regionExport('3.4')).status === 422,
    '北部が無効・非表示なら東部だけに置き換えず一覧・候補・出力を空にする')
    sql(restore)
  }
  check((await candidates('3.999')).length === 0 && (await regionExport('3.999')).status === 422, '存在しない地域の混在も対象なし')
  for (const area of ['3.0', '3..4', '3.4x']) {
    for (const response of [await request(search + area), await request(search + area + '&suggest=1'), await regionExport(area)]) {
      check(response.status >= 400 && response.status < 500, `不正な地域指定を拒否 ${area}`)
    }
  }
  const saved = await post({ action: 'save', scope: 'selected', row_101: '1' })
  const savedPage = saved.location.slice('/?page='.length)
  const resumed = (await request(savedPage)).body
  check(saved.status === 303 && resumed.includes('列設定を保存しました'), '列設定を保存')
  check(resumed.includes('value="selected" checked') && resumed.includes('name="row_101" value="1" checked')
    && !resumed.includes('name="row_205" value="1" checked') && resumed.includes('value="架空帳票"'), '列保存後も出力対象と目的を保持')
  check((await request(savedPage)).body.includes('value="selected" checked'), '再読込で選択が消えても全件出力に戻らない')
  check(!(await request(url + '&saved=1')).body.includes('列設定を保存しました'), 'URLだけで保存成功を表示しない')
  const conflict = await post({ action: 'save', heading_field_31: '競合した見出し' })
  check(conflict.status === 409 && conflict.error === 'VERSION_CONFLICT' && conflict.body.split('検索語　').length === 2
    && conflict.body.includes('必要な内容を控えてから、<a') && conflict.body.includes('競合した見出し') && !conflict.body.includes('value="save"'), '古い設定で上書きせず入力を保持')
  check(sql('SELECT revision FROM park_csv_mappings') === 'original', '更新設定は独立')
  const inline = await request('park-report', {
    ...input, revision: hidden(resumed, 'revision'), action: 'save', scope: 'selected', row_205: '1',
  }, undefined, { 'X-FaciFolio-Save': 'park-report' })
  const target = inline.headers.get('X-FaciFolio-Detail')
  assert.equal(inline.status, 204)
  assert.match(target, /^\/\?page=park-report&/)
  const restored = (await request(target.slice('/?page='.length))).body
  assert.ok(restored.includes('列設定を保存しました') && restored.includes('name="row_205" value="1" checked')
    && !restored.includes('name="row_101" value="1" checked') && restored.includes('value="架空帳票"'))
  sql("UPDATE custom_field_definitions SET label='案内表示',is_active=0 WHERE id=31")
  sql("UPDATE custom_field_definitions SET label='旧案内板' WHERE id=45")
  sql('UPDATE facilities SET type_master_id=2 WHERE id=101')
  sql('UPDATE master_items SET active=0 WHERE id=1')
  const reopened = (await request(url)).body
  check(reopened.includes('name="order_field_31" value="2"') && reopened.includes('name="heading_field_31" maxlength="100" value="@案内"')
    && reopened.includes('name="order_field_45" value=""'), '改名・無効化と旧名再利用後の列順・見出し')
  check(!(await admin(url)).body.includes('@案内'), '他人の設定を読めない')
  const empty = await post({ back_daily: '1' })
  check(empty.status === 422 && empty.body.includes('出力対象の公園がありません'), '絞込条件に合う公園がなければ出力不可')
  check((await post({ back_type: '2' })).body.includes('東口'), '現種別で絞り込んでも旧種別の保存値を出力')
  const sample = readFileSync(new URL('./report-samples/park.csv', import.meta.url))
  const all = await post()
  check(sample.equals(all.rawCsv), '公園の実機確認用CSVと応答がバイト単位で一致')
  const header = "番号,'@案内,台数\r\n"
  const first = '0012,"東口, ""緑""",0\r\n'
  check(all.status === 200 && all.body === header + first + "12,'=1+2,\r\n", '同名2件と引用符、ゼロ、空欄、式')
  check((await post({ scope: 'selected', row_101: '1' })).body === header + first, '選択行だけを出力')
  const audit = JSON.parse(sql("SELECT details FROM audit_events WHERE action='park.report_export' ORDER BY id DESC LIMIT 1"))
  check(audit.count === 1 && audit.scope === 'selected' && audit.ids.join() === '101' && audit.department_id === 1
    && audit.purpose === '架空帳票' && !JSON.stringify(audit).includes('東口'), '返却前に範囲・目的・件数を監査')
  const choice = await post({ scope: 'selected', row_101: '1', order_field_47: '4', heading_field_47: '区分' })
  check(choice.status === 200 && choice.body.endsWith(',"2（選択肢ID 1）"\r\n'), '数字の選択肢名と別の選択肢のIDを混同しない')
  sql("UPDATE custom_field_values SET value_raw='-10' WHERE field_id IN (23,31)")
  check((await post()).body.includes("0012,'-10,-10"), '文字列と数値の負数')
  for (const [literal, safe] of [["'文字", "''文字"], ['__CLEAR__', "'__CLEAR__"], ['なし', "'なし"], ['不明', "'不明"], ['+2', "'+2"]]) {
    sql("UPDATE custom_field_values SET value_raw='" + literal.replaceAll("'", "''") + "' WHERE field_id=31")
    check((await post()).body.includes('0012,' + safe + ',-10'), '予約語・危険文字 ' + literal)
  }
  sql("UPDATE custom_field_values SET value_state='unknown',value_raw=NULL WHERE field_id=23")
  check((await post()).body.includes(',不明\r\n'), '状態の不明は引用しない')
  for (const [patch, status] of [[{ csrf: '' }, 403], [{ department_id: '2' }, 404], [{ domain: 'facility' }, 403],
    [{ scope: 'selected' }, 422], [{ scope: 'selected', row_101: '1', row_306: '1' }, 403], [{ row_206: '1' }, 403],
    [{ order_field_46: '4' }, 403], [{ order_field_31: '1' }, 422], [{ purpose: '' }, 422]]) {
    const denied = await post(patch)
    check(denied.status === status && !denied.body.startsWith(header), '不正な要求を拒否 ' + Object.keys(patch))
  }
  const retry = await post({ row_101: '1' })
  check(retry.status === 422 && retry.body.includes('name="row_101" value="1" checked')
    && retry.body.includes('value="@案内"'), '選択中の全件出力を止めて入力を保持')
  const stale = retry.body.match(/name="revision" value="([^"]*)"/)?.[1]
  check(stale === '' && (await post({ action: 'save', revision: stale })).status === 409, '入力エラー後も旧版で他画面を上書きしない')
  check((await viewer(url)).status === 403, '閲覧者は初期許可なし')
  const skipGrant = "CREATE TRIGGER skip_grant BEFORE INSERT ON audit_events WHEN NEW.action='park.report_grant' BEGIN SELECT RAISE(IGNORE); END"
  sql(skipGrant)
  check((await grant('1')).status === 500 && (await viewer(url)).status === 403, '監査されない許可を取り消す')
  sql('DROP TRIGGER skip_grant')
  check((await grant('1')).status === 303, '管理者が本人以外に追加許可')
  const permitted = await viewer(url)
  const viewerPost = action => viewer('park-report', { ...input, csrf: hidden(permitted.body, 'csrf'), action })
  check(permitted.status === 200 && (await viewerPost('save')).status === 303, '許可後に設定保存')
  check((await viewerPost('export')).body.startsWith(header), '許可した閲覧者だけ出力')
  sql(skipGrant)
  check((await grant('0')).status === 500 && (await viewer(url)).status === 200, '監査されない解除を取り消す')
  sql('DROP TRIGGER skip_grant')
  check((await grant('0')).status === 303 && (await viewerPost('export')).status === 403, '許可解除後の再利用を拒否')
  check((await viewerPost('save')).status === 403, '解除後は設定も保存不可')
  sql("INSERT INTO feature_limits VALUES ('park','ledger',1)")
  check((await post()).status === 404, '機能停止後は出力不可')
  sql('DELETE FROM feature_limits')
  sql("CREATE TRIGGER fail_report BEFORE INSERT ON audit_events WHEN NEW.action='park.report_export' BEGIN SELECT RAISE(ABORT,'stop'); END")
  const failed = await post()
  check(failed.status >= 500 && !failed.body.includes(header), '監査失敗時に返却しない')
  sql('DROP TRIGGER fail_report')
  sql("CREATE TRIGGER skip_report BEFORE INSERT ON audit_events WHEN NEW.action='park.report_export' BEGIN SELECT RAISE(IGNORE); END")
  check((await post()).status === 500, '監査の挿入が無視された場合も拒否')
  sql('DROP TRIGGER skip_report')
  const countExports = () => sql("SELECT count(*) FROM audit_events WHERE action='park.report_export'")
  const before = countExports()
  const busy = await app.withLock('IMMEDIATE', () => post({ scope: 'selected', row_101: '1' }))
  check(busy.status === 503 && busy.body.includes('value="@案内"') && busy.body.includes('name="row_101" value="1" checked')
    && countExports() === before, '監査のロック超過時は出力せず選択と入力を保持')
  // 一時 DB で生成後、書込開始の直前に所管・権限を変える。短い書き込みも別の PHP プロセスで注入する。
  const simulate = mode => app.php('-d', 'disable_functions=fwrite', '-r', `
    require 'src/bootstrap.php';
    require 'src/http/handlers.php';
    function fwrite($file, $bytes) {
      return $GLOBALS['mode'] === 'short' ? 1 : fputs($file, $bytes);
    }
    class ReportConnection extends PDO {
      public function exec(string $statement): int|false {
        if ($statement === 'BEGIN IMMEDIATE') {
          if ($GLOBALS['mode'] === 'move') parent::exec('UPDATE facilities SET department_id=2 WHERE id=101');
          if ($GLOBALS['mode'] === 'deny') parent::exec('UPDATE memberships SET active=0 WHERE user_id=2');
        }
        return parent::exec($statement);
      }
    }
    $mode=$argv[1];
    $config=loadConfig();
    $db=new ReportConnection('sqlite:'.$config['db_path'], options: [PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $_SESSION['auth']=newKey();
    $db->prepare('INSERT INTO auth_sessions VALUES (?,2,unixepoch(),unixepoch())')->execute([hash('sha256',$_SESSION['auth'])]);
    $view=[];
    $before=count(get_resources('stream'));
    try {
      ledgerReportPost($db,json_decode($argv[2],true),$view,'park');
    } catch (RuntimeException $e) {
      echo $e instanceof HttpError ? $e->status : $e->getMessage();
      if ($db->inTransaction() || count(get_resources('stream')) !== $before) echo '未解放';
      if ($mode !== 'short' && isset($view['report']) && in_array(101,array_column($view['report']['parks'],'id'))) echo '旧一覧';
    }`, '--', mode, JSON.stringify({ ...input, csrf: '' }))
  check(simulate('short') === 'CSV 書き込みに失敗しました。' && countExports() === before, '生成失敗時に成功監査なし')
  check(simulate('move') === '409' && countExports() === before, '生成後に所管が変わった行を出力・再表示せず一時資材を解放')
  sql('UPDATE facilities SET department_id=1 WHERE id=101')
  const extra = await post({ scope: 'selected', row_101: '1', order_version: '4', heading_version: '版' })
  check(extra.status === 200 && extra.body.endsWith(',3\r\n'), '一覧に含まれない版も選択行の値を出力')
  const revision = hidden(reopened, 'revision')
  sql("CREATE TRIGGER skip_columns BEFORE INSERT ON audit_events WHEN NEW.action='park.report_columns' BEGIN SELECT RAISE(IGNORE); END")
  const ignored = await post({ action: 'save', revision, heading_field_31: '保存しない' })
  check(ignored.status === 500 && sql('SELECT revision FROM park_report_columns WHERE user_id=2') === revision,
    '列設定の監査が無視されたら保存を取り消す')
  check(simulate('deny') === '404' && countExports() === String(Number(before) + 1), '生成後の権限失効時も出力と監査なし')
  console.log(`park-report: ${checks} 件検証`)
} finally {
  await app.dispose()
}

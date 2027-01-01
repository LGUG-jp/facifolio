# データモデル案（論理設計）

[Issue #18](https://github.com/LGUG-jp/facifolio/issues/18) の基本設計案（提案段階）。
[#9](https://github.com/LGUG-jp/facifolio/issues/9) の初回リリース範囲合意（A 14 機能、F-05 光熱費、F-06 簡易予算、F-08 添付閲覧を初回対象とし、F-11 工事・F-12 委託は将来連携の設計のみ先行して実装を後続、F-18 建物固有を後続）を反映した。
本書の記載は設計案の更新であり、設計案や ADR の正式承認、実装完了を示すものではない。
業務上の仮定は[動く機能で確認](requirements.md#5-動く機能での確認と残件)する。
業務領域の分離方針と判断理由は [ADR 0004](adr/0004-domain-boundaries-and-common-data-model.md)、設定と履歴保全は [パラメータ基本設計](parameter-design.md)（[ADR 0002](adr/0002-parameter-and-history-preservation.md)）、認可は [認証・認可基本設計](authentication-authorization.md)（[ADR 0003](adr/0003-database-isolation-and-authorization.md)）、楽観ロックと冪等性は [同時編集・競合制御](concurrency-and-reliability.md) を正本とする。
業務仕様の正本は [要求仕様](requirements.md) とする。
物理テーブル名、SQLite 列型、インデックス詳細は実装規約（[#20](https://github.com/LGUG-jp/facifolio/issues/20)）および最小技術検証（[#4](https://github.com/LGUG-jp/facifolio/issues/4)）を経て確定する。

---

## 1. 業務領域と項目分類

公園管理（`park`）と施設管理（`facility`）は共通台帳 `facilities` 上で `domain` により明確に分離する。
公園・施設・設備の個体は履歴を持つ台帳、種別・地域・管理区分は分類マスタ（`master_items`）として区別し、地域 → 種別 → 公園のような固定階層を要求しない（`area_master_id` は NULL 可、名称・よみ・別名のみで検索可能）。

### 1.1 共通項目・固有項目・設定変更項目の分類

| 区分 | 管理場所 | 対象項目（代表例） | 変更・拡張のルール |
|---|---|---|---|
| **共通固定項目（台帳コア）** | `facilities` / `equipments` 本体 | 内部 ID、領域（`domain`）、管理番号、名称、よみ、別名、現所管部署（`department_id`）、種別 ID、地域 ID（任意）、管理区分 ID（任意）、所在地、設置日、状態（`status`）、備考、`version` | システム固定。識別・認可・検索・競合制御の基準とする |
| **公園・施設の面積と日常管理** | `facilities` | 面積（m²、未入力可）、日常管理対象 | 面積は十進数で記録し、未入力と 0 を区別する。既存の独自項目から自動転記しない。日常管理対象は一覧の絞り込みに使い、点検の分母を変更しない。 |
| **業務履歴の共通項目** | 初回：`inspections` / `repairs` / `work_logs` / `utility_records` / `budgets` / `budget_revisions`<br>将来連携設計：`work_orders` / `maintenance_contracts` | 対象施設 ID、設備 ID（任意）、業務発生日時・対象年度/年月、入力者（`created_by`）、金額（円整数）・時間・数量、論理取消状態（`record_status`）、`version`（過年度集計対象の履歴には当時属性スナップショット `*_at_event`・`snapshot_source` を保持） | 業務単位で独立管理。スナップショットは集計・再現専用とし認可に使わない。F-11・F-12 は実装後続 |
| **添付・図面** | 初回：`attachments`<br>後続：`plan_markers` | 対象施設 ID（必須）、設備 ID・業務履歴 ID（任意）、区分（写真／図面／資料、修繕前後区分）、保存キー、MIME・サイズ。後続の図面マーカーは正規化座標（`x`, `y`） | 公開領域外に保存。設備・履歴指定時は所属施設一致を検証。スナップショットは持たない。後続の配置は画像図面に限る |
| **設定・マスタで変更する項目** | `master_items` / `app_settings` / `department_settings` | 公園種別・施設種別・設備種別（移設元記録ルール必須／任意／不要の設定を含む）・遊具種別・地域階層（0〜3 階層）・管理区分・点検種別・作業種別・人物・委託先・予算科目（標準費目：電気料金、水道料金、修繕費。追加・変更・無効化可能）、利用機能 ON/OFF | 自治体・部署設定で変更可能。改名・無効化しても内部 ID 参照と過去履歴・CSV 列対応を失わない |
| **領域・種別固有項目（動的）** | `custom_field_definitions` / `custom_field_values` | 便器数、照明型番、外灯タイマー有無、構造種別・延床面積などの自治体差・種別差項目 | #11 の 4 パターン（`domain` × `facility`/`equipment` × `target_type_id`）で定義。値の状態（未入力／不明／なし／0／実測値）を分離 |
| **将来の構造化固有項目（F-18）** | 領域固有の 1:1 拡張テーブル（将来） | 建物固有の法定点検体系・建築諸元など、カスタム項目では扱えない構造化業務 | F-18 要件確定後に追加。公園領域へ強制しない |

**添付の帰属と認可**：[設備移設の規則](adr/0004-domain-boundaries-and-common-data-model.md)に従い、移設元の設備 ID と登録時の台帳 ID を書き換えない。
[親施設の認可](authentication-authorization.md)について、設備そのものに付けた資料だけは、移設元参照でつながる同一個体の最終設置先を現在の親とする。
現在の所管で設備と添付の両方を認可し、移設元の台帳や履歴まで公開しない。参照がなければ同名でも引き継がない。撤去後は閲覧に限る。
点検・修繕前後・日誌の資料は元の履歴 ID と区分に残し、対象の台帳、履歴、関連設備、添付のすべてを閲覧できる場合だけ表示する。
旧所管の過年度閲覧だけでは添付を許可しない。

### 1.2 初期導入パターン別の最小必須項目と後追加項目（#9 / F-20 連携）

| 導入パターン | 共通台帳の最小必須項目（初回登録時） | 後から追加・有効化できる項目 |
|---|---|---|
| **公園のみ（`park`）** | `domain = park`、名称、現所管部署、公園種別（標準テンプレートまたは独自）、状態（初期 `active`） | 管理番号、よみ・別名、所在地、面積、設置日、地域（不使用可）、管理区分、設備（遊具等）、カスタム項目、点検・日誌・修繕・料金・予算・添付 |
| **施設のみ（`facility`）** | `domain = facility`、名称、現所管部署、施設種別（標準テンプレート最小構成または独自）、状態（初期 `active`） | 管理番号、よみ・別名、所在地、設置日、地域（不使用可）、管理区分、設備、カスタム項目、点検・修繕・日誌・料金・予算・添付、将来の F-18 固有業務 |
| **両方（`park` + `facility`）** | 上記を領域ごとに適用（共通マスタ・人物・委託先は重複作成せず共有） | 公園と公園内建物の関連リンク（`facility_relations`）、部署別の利用機能・表示設定、領域別カスタム項目 |

---

## 2. エンティティ一覧（論理モデル）

### 2.1 台帳・関連・添付

| エンティティ | 主な属性・関連 | 更新単位（`version`）・補足 |
|---|---|---|
| **Facility（施設・公園）** | `id`（不変内部 ID）、`domain`（`park` / `facility`・不変）、`management_no`（任意）、`name`、`name_kana`、`aliases`、`department_id`（現所管）、`type_master_id`、`area_master_id`（任意）、`management_category_id`（任意）、`address`、`area_sqm`（任意）、`installed_on`、`status`、`retired_on`、`note`、`version` | 施設本体＋当該施設の `custom_field_values` を `facilities.version` へ集約（#19） |
| **FacilityRelation（施設間関連）** | `id`、`source_facility_id`、`target_facility_id`、`relation_type`（例：`located_in_park`）、`note`、`created_by`、`created_at` | 不変レコード（変更は削除＋再作成）。`relation_type` ごとに方向・領域を固定（`located_in_park` は `facility → park`）。**認可・集計の自動連動は行わず、権限外の相手先リンクは非表示（存在非開示）** |
| **Equipment（設備）** | `id`、`facility_id`、`management_no`（任意）、`name`、`type_master_id`、`playground_type_id`（任意・`park` のみ）、`installed_on`（個体の当初設置日。不明時は NULL）、`quantity`、`status`、`retired_on`、`registration_kind`（新設／移設等の登録区分）、`transferred_from_equipment_id`（任意・移設元参照）、`transferred_on`（任意・移設日。不明時は NULL）、`note`、`version` | 設備本体＋当該設備の `custom_field_values` を `equipments.version` へ集約。親施設 `version` とは独立（#19）。移設元記録の必須／任意／不要は種別設定（例：遊具は必須とする運用例）に従う。移設元は `retired` 設備のみ参照可（1 対 1・分岐や循環は禁止、複数回の鎖状追跡は可）。不明な移設元・当初設置日・移設日は推定しない |
| **Attachment（写真・図面等）** | `id`、`facility_id`（必須）、`equipment_id`（任意）、`inspection_id`（任意）、`repair_id`（任意）、`work_log_id`（任意）、`attachment_kind`（写真／図面／資料）、`photo_stage`（任意・修繕写真の前後区分：`before`／`after` 等）、`storage_key`（推測不能・一意）、`original_filename`、`mime_type`、`size_bytes`、版、論理削除状態、`created_by`、`created_at` | 初回（F-08）は公園・施設、設備・遊具、点検、修繕前後、作業日誌の写真、および図面の閲覧と個別登録を対象とする（一括移行は対象外）。各版の実体は不変。差替えと論理削除は[同時編集・競合制御 第 6.1 節](concurrency-and-reliability.md)に従う。`inspection_id`、`repair_id`、`work_log_id` は同時に 1 つまで指定可。設備・履歴指定時は `facility_id`（および該当時の `equipment_id`）の一致をサーバーが検証。実体は公開領域外の `storage_path` へ保存。将来の F-11・F-12 添付も同方式で拡張可 |
| **PlanMarker（図面マーカー）** | `id`、`attachment_id`（図面 ID）、`revision`（画像の版）、`equipment_id`、`page_no`（画像は 1）、`x`、`y`（実画像領域基準の正規化座標 `0..1`）、`version` | 画像図面と設備の所属施設一致を検証する。解除しても設備台帳や履歴を削除しない。画像の版ごとに設備 1 台につき 1 点を持つ。解除時は両座標を NULL にして版番号を進める。差替え後は未配置から始め、旧版の位置は保持する。同じ画像の削除・復元では位置も再表示する |

### 2.2 業務履歴（初回対象と将来連携設計）

初回対象は `Inspection`、`WorkLog`、`Repair`、`UtilityRecord`、`Budget`、`BudgetRevision` とする。
`WorkOrder`（F-11）と `MaintenanceContract`（F-12）は将来連携を前提とした設計を示し、実装は後続とする。
業務履歴の論理取消状態は業務ステータス（`status`）と分離し、共通属性 `record_status`（`active` / `void`、取消時は `voided_at`・`void_reason` と監査ログを記録）で管理する。

| エンティティ | 主な属性・関連 | 補足・未確定事項 |
|---|---|---|
| **Inspection（点検・初回）** | `id`、`facility_id`、`equipment_id`（任意）、`inspection_type_id`、`inspected_on`、`inspector_person_id`（`persons`）、`duration_minutes`（任意）、`result_code`、`finding`、`action_taken`、当時スナップショット（所管・種別・必要に応じ地域、`snapshot_source`）、`record_status`、`created_by`、`version` | 施設全体点検（`equipment_id = NULL`）と設備点検を明確に区別。遊具点検の判定基準・周期は #9 未決 |
| **WorkLog（作業日誌・初回）** | `id`、`facility_id`、`equipment_id`（任意）、`work_on`、`work_type_id`、`duration_minutes`（任意。未入力は NULL）、`status`（作業状態）、`content`、当時スナップショット、`record_status`、`created_by`、`version` + **WorkLogWorker**（`work_log_id`, `person_id`） | 作業員を子テーブルで分離し、作業件数と時間未入力件数は作業員数によらず日誌の記録単位で数える。時間未入力の行は延べ時間の計算から除く（個人別時間の要否は #9 未決） |
| **Repair（修繕履歴・初回）** | `id`、`facility_id`、`equipment_id`（任意）、`work_order_id`（任意・F-11 連携予約）、`repaired_on`、`target_name`、`reason`、`content`、`vendor_id`（任意）、`amount_yen`（整数）、当時スナップショット、`record_status`、`created_by`、`version` | 設備未指定（園路等）の修繕を許容。F-06 簡易予算（修繕費）の実績集計元。`work_order_id` は将来の工事完了連携（再入力防止）用に設計し、初回は未使用。0011 で予約列を追加。訂正は理由と変更前後を監査し、返金は未決 |
| **WorkOrder（工事・修繕案件・将来連携設計）** | `id`、`facility_id`、`management_no`、`title`、`priority`、`due_on`、`emergency_action`、`planned_fiscal_year`、`estimated_yen`、`quoted_yen`、`contract_id`（発注後の親契約）、`status`（案件進捗）、当時スナップショット、`record_status`、`created_by`、`version` + 関連設備・関連指摘リンク | **実装は後続（F-11）**。決定業者・発注日・契約額は親契約で管理し、実績額は親契約の有効な支払から求める。単独契約の場合だけ契約額・実績額を案件の金額として参照する。一括契約では案件別の金額を算出しない。`Repair` との関連付けで修繕の再入力を防ぐ |
| **MaintenanceContract（維持管理・委託・将来連携設計）** | `id`、対象施設・設備の関連、年度別内訳、`service_name`、`execution_type`（直営／委託／地域管理）、`vendor_id`（任意）、`frequency`、`period_from`、`period_to`、`contract_yen`、`actual_yen`、`note`、当時スナップショット、`record_status`、`created_by`、`version` | **実装は後続（F-12）**。契約単位で年度別内訳から契約額（`contract_yen`）、有効な支払から実績額（`actual_yen`）を求め、施設別の額として複製しない。将来予算実績へ連携する際は修繕履歴・光熱費・委託の間で計上元を 1 つに限定して二重計上を防ぐ |
| **UtilityContract（光熱費の契約マスタ・初回）** | `contract_key`（契約ごとに発行する不変の内部 ID）、対象施設、料金種別（電気／水道）、有効期間、管理主体、月別の検針日 | F-05 の月別明細とは別に契約を管理する。個別入力では対象施設・料金種別・対象年月に合う契約を候補とし、契約識別子と管理主体を表示する。 |
| **UtilityRecord（光熱費・料金・初回）** | `id`、`facility_id`、`utility_type`（電気／水道）、`contract_key`（`UtilityContract` を参照）、`billing_ym`（対象年月）、`usage_state`（実測／不明／請求なし）、`usage_amount`（単位・精度明示）、`amount_yen`（整数・NULL=未入力と 0 円を区別）、当時スナップショット、`record_status`、`created_by`、`version` | F-05 対象。保存時にサーバーで契約マスタを参照し、契約の対象施設・料金種別が明細と一致し、検針日が対象年月と契約の有効期間に含まれることを検証する。施設と月だけで上書きしない。F-06 簡易予算（電気料金・水道料金）の実績集計元。施設間配賦は後続。 |
| **Budget（予算・初回簡易版）** | `id`、`fiscal_year`、`domain`、`department_id`、`budget_item_id`（予算科目マスタ）、`management_unit`（`lump_sum`：一括／`by_type`：公園・施設種別別）、`target_type_id`（任意：`by_type` 時は種別 ID、`lump_sum` 時は NULL）、`initial_yen`（当初予算額。0 以上の整数、NULL 不可）、`record_status`、`created_by`、`version` | F-06 簡易予算対象。同一 `(fiscal_year, domain, department_id, budget_item_id)` 内で一括管理と種別別管理を混在させない。総額は一括行または種別別行の合計から算出し、総額行を重複保持しない。対象の有効行がない場合（未登録または取消済み）は予算未設定とし、0 円として計算しない。有効行があれば当初額に有効な増減額の合計を加える。増減履歴がなければ当初額が現行予算額となる。実績は光熱費・修繕明細から自動集計し、残額・執行率・警告・照合用明細を導出。発注残・見込額・施設間配賦・委託連携は後続。種別名・部署名変更は適用期間履歴を参照（実績帰属を現行種別と当時スナップショットのどちらで取るかは未決） |
| **BudgetRevision（予算増減履歴・初回簡易版）** | `id`、`budget_id`、`effective_on`（適用・変更日）、`delta_yen`（整数・増額は正、減額は負）、`reason`（理由・備考）、`record_status`、`created_by`、`created_at`、`version` | F-06 簡易予算対象。年度途中の増減履歴を記録し、当初額の上書きによる履歴喪失を防ぐ。確定トランザクション内で権限と参照先を検証し、有効な予算行に限り増減を登録する。当初額 0 円の行にも登録できる。予算を取り消した場合は増減履歴を保全し、当該予算とともに集計から除く。流用や一括↔種別別の年度途中切替手順、減額で現行予算額が負になるケースの可否は未決 |

### 2.3 設定・マスタ・履歴保全・認可・監査（正本参照）

- **設定・マスタ・カスタム項目**: `app_settings`、`template_applications`、`department_settings`、`master_items`（標準費目：電気料金・水道料金・修繕費を備え追加・変更・無効化できる `budget_item`、および移設元記録ルール必須／任意／不要の設定対象となる設備種別を含む）、`persons`、`vendors`、`custom_field_definitions`、`custom_field_options`、`custom_field_values`、適用期間付き変更履歴（部署・所管・種別の半開区間 `[effective_from, effective_to)`）→ [パラメータ基本設計](parameter-design.md) を正本とする。
- **認証・認可・監査**: `departments`、`users`、`user_department_roles`、`audit_events` → [認証・認可基本設計](authentication-authorization.md) を正本とする。
- **冪等性・取込**: `import_jobs`、単件冪等性キー記録 → [同時編集・競合制御](concurrency-and-reliability.md) を正本とする。

### 光熱費の月別候補と前年同月の照合（F-05）

[月別照合処理](../src/utility-month.php) は、呼び出し側が権限内に絞った契約と、保存時に契約との対応を確認した明細を受け取る。
契約別の `reading_dates` から検針日を取り、対象年月 `billing_ym` と契約期間 `[effective_from, effective_to)` の両方に含まれる場合に候補とする。
例えば旧契約の終了日と新契約の開始日が 2 月 15 日なら、14 日の検針は旧契約、15 日の検針は新契約に属する。
検針日が不明な契約は確認対象として区別し、職員が日付を確認するまで月初・月末で補完しない。

当月の候補に、同じ施設・料金種別・契約識別子の当月と前年同月の有効明細を対応付ける。明細がなければ未入力、明細があれば請求なし・使用量不明・実測を区別する。使用量は小数文字列で保持し、使用量が不明でも料金は残す。個別選択の照合にはサーバー側で再抽出した候補を使う。

[年度集計](../src/utility-summary.php) は現所管と領域の閲覧範囲から、選択年度と前年度の各月の契約を独立に抽出する。
前年だけの契約も含め、検針月ごとの有効明細の料金と使用量を別々に合計する。
種別は明細に保存した当時の ID で集計し、未設定、当時情報不明、原資料で名称だけ確認したものを区別する。
検針日が確定していて明細がない場合はその日の履歴で分類し、検針日未確認の契約は分類しない。

---

## 3. 架空例による関係・識別子と公園内建物の境界

### 3.1 架空の公園と公共施設の関係図

以下は、公園管理領域の「中央公園（`F-001`）」と、その敷地内に建つ施設管理領域の「中央公園管理棟・集会所（`F-002`）」を併存させる架空例である。

```mermaid
flowchart LR
  subgraph Org["所管部署（認可境界 #10）"]
    D1["D-01: 公園緑地課"]
    D2["D-02: 管財課"]
  end

  subgraph Park["公園管理領域 (domain=park)"]
    F1["Facility F-001<br/>管理番号: PK-001 / 中央公園<br/>所管: D-01 / 地域: 東地区(任意)"]
    E1["Equipment E-101<br/>管理番号: PG-01 / すべり台A"]
    E2["Equipment E-102<br/>管理番号: LT-01 / 外灯1号"]
    I1["Inspection I-501<br/>設備点検: E-101<br/>当時所管: D-01"]
    R1["Repair R-301<br/>施設全体修繕: 園路補修<br/>equipment_id=NULL"]
    A1["Attachment A-901<br/>公園配置図 / 施設=F-001"]
    M1["PlanMarker M-01（後続）<br/>図面=A-901, 設備=E-101"]
  end

  subgraph Fac["施設管理領域 (domain=facility)"]
    F2["Facility F-002<br/>管理番号: FC-010 / 中央公園管理棟<br/>所管: D-02 / 地域: 東地区(任意)"]
    E3["Equipment E-201<br/>管理番号: AC-01 / 空調機1号"]
    I2["Inspection I-601<br/>設備点検: E-201<br/>当時所管: D-02"]
    A2["Attachment A-902<br/>建物平面図 / 施設=F-002"]
  end

  D1 -->|主所管| F1
  D2 -->|主所管| F2
  F1 -->|1:N| E1
  F1 -->|1:N| E2
  F1 -->|1:N| R1
  E1 -->|1:N| I1
  F1 -->|1:N| A1
  A1 -->|1:N| M1
  E1 -.->|参照| M1

  F2 -->|1:N| E3
  E3 -->|1:N| I2
  F2 -->|1:N| A2

  F2 -.->|"FacilityRelation (located_in_park)<br/>※参照のみ・認可非継承・自動合算なし"| F1
```

### 3.2 公園内建物の境界ルール

| 論点 | 設計ルール |
|---|---|
| **重複登録の防止** | 独立した建物管理の対象（`F-002`）は `domain = facility` の `facilities` にのみ登録し、公園（`F-001`）の `equipments` へ二重登録しない。公園の付帯設備（遊具・外灯・ベンチ等）のみを公園配下の `equipments` とする。 |
| **管理責任・操作権限・存在非開示** | 主所管（`department_id`）は各 `facilities` が独立して持つ（例：公園＝公園緑地課、公園内建物＝管財課）。`FacilityRelation` から権限を継承せず、閲覧権限のない相手先施設へのリンクは非表示として存在を秘匿する（#10 §5）。異部署・異領域を跨ぐ関連の作成・削除権限は #10 と整合して確定する。共同管理が必要な場合は #10 の施設単位例外割当を使う。 |
| **横断検索・集計の範囲** | 通常の検索・一覧・集計は領域単位で実行する。両領域の権限を持つ利用者が横断照会する場合も、`domain` と所管を明示して区別し、`FacilityRelation` 経由で面積・点検件数・修繕費・光熱費を自動合算しない。 |

---

## 4. 不変条件・状態遷移・業務一意制約

### 4.1 参照整合と履歴保全（[品質不変条件 1 節](quality-invariants.md) と整合）

- すべての関連は不変の内部 ID で参照し、名称や管理番号で結合しない。
- `inspections`、`repairs`、`work_logs`、`work_orders`（関連設備リンク含む）、`maintenance_contracts`、`attachments`、`plan_markers`（後続）で設備を指定する場合、所属施設の一致（`equipment.facility_id == facility_id`、図面マーカーでは `attachment.facility_id == equipment.facility_id`）をサーバーが検証する。`attachments` に `inspection_id`、`repair_id`、`work_log_id` を指定する場合も、対象履歴の `facility_id`（および `equipment_id` を併記するときは対象履歴の `equipment_id`）との一致をサーバーが検証し、複数の履歴 ID を同時に指定する登録を拒否する。DB 制約（複合 FK 等）の適用範囲は #20 で確定する。
- `budgets` で `management_unit = 'by_type'` を指定する場合、`target_type_id` の `domain` と `budgets.domain` の一致、および `target_type_id` の必須を検証する。`lump_sum` の場合は `target_type_id` が NULL であることを検証する。`budget_revisions` の登録先は `record_status = 'active'` の予算に限る。後から予算を取り消しても履歴の参照先は変えない。
- マスタ・カスタム項目参照では、対象 `facilities.domain` とマスタ・項目定義の `domain`（または `common`）の一致を検証し、別領域の同名項目と取り違えない。
- 設備の移設（所属施設変更）が発生した場合は、旧設備の `facility_id` を直接書き換えない。
  **旧設備を `retired` とし、移設先施設へ新規設備として登録することで旧履歴の帰属を旧施設配下に維持する。**
  移設登録時に `transferred_from_equipment_id` を必須／任意／不要のいずれとするかは設備種別ごとの設定（例：遊具は必須とする運用例）に従い、新設登録と移設登録を区別する。
  移設元参照は `retired` 設備のみ・1 対 1（分岐・重複・自己・循環参照禁止、複数回の鎖状追跡は可）とする。
  移設先でも `installed_on` は個体の当初設置日、`transferred_on` は今回の移設日を表す。移設元が不明または記録不要でも、当初設置日が分かれば記録する。不明な日付は NULL とし、移設日で当初設置日を補わない。
  他部署・他領域を跨ぐ移設の権限確認、および権限外の移設元・移設先・旧履歴の存在非開示は #10 に従う。
- 履歴参照のある施設・設備・マスタ・人物を物理削除しない。

### 4.2 論理削除・廃止の状態遷移（#19 引継ぎ）

| 対象 | 状態 | 許可する主な遷移 | 集計・編集・削除・競合の扱い |
|---|---|---|---|
| **Facility** | `status`: `active`（供用中） / `suspended`（休止） / `retired`（廃止） / `void`（誤登録取消） | `active` ↔ `suspended`、`active`/`suspended` → `retired`、**全履歴・子設備・添付・マーカー・施設間関連・移設参照が 0 件の誤登録のみ** `active` → `void` | `retired` 移行時は配下に未撤去の設備が残らないこと（事前撤去または明示確認付き一括撤去）を前提とし、全照会・集計でも親状態を参照する。`retired` への通常編集競合・`void` への編集競合はいずれも `DELETED_CONFLICT`（409）。廃止日以前の過年度遡及入力可否は #10/#11 で確定 |
| **Equipment** | `status`: `active`（稼働中） / `out_of_service`（使用中止） / `retired`（撤去・移設元終了） / `void`（誤登録取消） | `active` ↔ `out_of_service`、`active`/`out_of_service` → `retired`、**全履歴・添付・マーカー・移設参照が 0 件の誤登録のみ** `active` → `void` | `retired` は撤去・移設後も旧施設配下に過去履歴を保持（通常編集競合は `DELETED_CONFLICT`）。遊具点検の分母除外ルールは #9 で確定 |
| **業務履歴** | `record_status`: `active`（有効） / `void`（訂正・取消） | 権限者による監査付き訂正・取消のみ | `BudgetRevision` を含む。業務ステータス（`WorkLog.status` / `WorkOrder.status`）とは別列で管理。誤登録訂正は監査ログに理由と前後値を記録（#10・#11 整合） |

### 4.3 業務一意制約と数値・集計契約（#19・#11 引継ぎ）

| 対象 | 業務一意制約（案） | 補足 |
|---|---|---|
| **Facility** | `(domain, management_no)`（`management_no` 非 NULL かつ `status != 'void'`） | 領域内で管理番号を一意化。`retired` 後は原則再利用しないが、`void`（履歴 0 件の誤登録取消）は部分一意制約の対象外とし正しい番号の再登録を許容する。衝突時（`BUSINESS_DUPLICATE`）は権限外レコードの名称・ID・所管部署を開示しない（#10 §5） |
| **Equipment** | `(facility_id, management_no)`（`management_no` 非 NULL かつ `status != 'void'`） | 同種設備が複数ある場合の個体識別子。`void` は対象外。管理番号未付与時は内部 ID と名称・設置場所備考で識別 |
| **FacilityRelation** | `(source_facility_id, target_facility_id, relation_type)` | 自己参照（`source == target`）および重複登録を禁止。`relation_type` ごとに方向・領域を固定（例：`located_in_park` は `facility → park` のみ） |
| **Equipment（移設元）** | `transferred_from_equipment_id`（非 NULL かつ `status != 'void'`） | 1 つの撤去設備に対して移設先を 1 件に限定（重複・循環参照を禁止） |
| **Attachment** | `storage_key` は版ごとに一意 | 添付 ID と版で実体を区別する。推測不能な保存キーを発行し、差替え前の版と論理削除済みの版も復元対象に含める |
| **Attachment（履歴参照）** | `inspection_id`、`repair_id`、`work_log_id` は排他（最大 1 つ非 NULL） | 1 添付が複数の業務履歴レコードへ同時に紐付く曖昧な参照を防止 |
| **PlanMarker（後続）** | `(attachment_id, equipment_id, page_no)` | 後続実装時に同一図面・同一ページ上の同一設備の重複配置を防止（複数配置が必要になった場合は仕様確認の上で変更） |
| **UtilityRecord** | `(facility_id, utility_type, contract_key, billing_ym)`（`record_status = 'active'`） | 契約ごとに同月の有効明細は 1 件。別契約の明細を上書きしない |
| **Budget** | `lump_sum`：`(fiscal_year, domain, department_id, budget_item_id)`（`target_type_id IS NULL` かつ `record_status = 'active'`）<br>`by_type`：`(fiscal_year, domain, department_id, budget_item_id, target_type_id)`（`target_type_id IS NOT NULL` かつ `record_status = 'active'`） | 同一 `(fiscal_year, domain, department_id, budget_item_id)` 内で `lump_sum` と `by_type` の混在を禁止する。一意性・混在の判定には 0 円を含む有効行だけを使い、取消行は含めない。SQLite の `UNIQUE` は NULL 同士を重複とみなさない。方式別の一意制約だけでは混在を防げないため、同じ組の管理方式を一つに限定する制約も設ける（物理定義は #20） |
| **金額・数量・日付** | 金額は円の整数、使用量は単位と精度を明示、不正日付・存在しない参照先を拒否。金額の負値は原則拒否し、`BudgetRevision.delta_yen`（減額）のみ正負を許容 | 未入力・不明・なし・0 を区別。減額により現行予算額が負になるケースの可否は #9 で確認。集計ロジックは一覧・詳細・ダッシュボードで共通化する |

---

### 4.4 #9 方針に基づく管理単位・個体追跡・将来連携

- **簡易予算（F-06）**：同じ課の修繕費を都市公園と児童遊園で別に配分するような運用に対応するため、年度・領域・部署・費目の組ごとに「一括管理」か「公園／施設種別ごとの管理」かを選ぶ。同一の組の中で両方を混在させず、総額は一括の単一行または種別別行の合算で算出して二重計上を禁止する。標準費目は電気料金、水道料金、修繕費とし、予算科目マスタで追加・変更・無効化できる。集計と自動連動は表示名ではなく内部 ID および固定の `semantic_role` で対応付ける。年度途中の増減は `BudgetRevision` に履歴として記録し、初回の実績は有効な光熱費明細と修繕明細から自動集計する。残額・執行率・警告・照合用明細の計算契約は要求仕様 3 節に従う。発注考慮残、執行見込残と委託実績の扱いは[後続開発の順序](roadmap.md#後続開発の順序)に従う。施設間配賦は含めない。
- **設備移設と個体追跡（F-02・F-03）**：移設時に旧設備の `facility_id` を書き換えると過去履歴の帰属と認可境界が不整合になるため、旧設備を `retired` として移設先へ新規登録する方式を維持する。移設登録時の移設元参照（`transferred_from_equipment_id`）の要否は設備種別ごとの設定で「必須／任意／不要」から選べるようにし（例：遊具は必須とする運用例）、新設登録と移設登録を区別する。移設元が必須なら不明のまま登録できない。通算使用年数の算定は[要求仕様の設備移設](requirements.md#初回から設計する業務間のつながり)に従う。移設元・当初設置日・移設日が不明な場合、サーバーと画面は自動推定せず不明なまま保持する。閲覧権限のある範囲内に限り、`transferred_from_equipment_id` の鎖をたどって当初設置日、移設元・移設先と移設日、点検履歴・修繕履歴と修繕費、通算使用年数を追跡する。権限外の設備・施設・履歴の存在は秘匿する（#10）。
- **添付閲覧と後続機能（F-08）**：初回は公園・施設、設備・遊具、点検、修繕前後、作業日誌の写真、および図面の閲覧と個別登録を対象とする。後続では画像図面に設備を配置する。添付ファイルの一括移行は含めない。
- **修繕実績（F-04、F-06）**：現所管と領域、機能の閲覧範囲内で `repairs.record_status = 'active'` の明細を使う。修繕日が 4 月 1 日以上、翌年 4 月 1 日未満の明細を年度別に集計する。予算帰属には当時の所管・種別 ID を使い、ID が不明な明細は別掲する。画面の費用は 0 円以上の整数とし、通信時は十進文字列、合計は `BigInt` を使う。
- **工事の重複防止（F-11）**：単独修繕の `work_order_id` は NULL とする。同じ施設の既存修繕を発注時に関連付ける場合は、発注と予算の計上元の切替を同じトランザクションで確定する。後から判明した場合は訂正として関連付ける。完了時は関連済みの行を使い、該当しない場合だけ完了と修繕の新規登録を同時に確定する。案件 ID の一意制約で重複を防ぎ、取消済みでも自動再作成しない。予算では連携した修繕を修繕日による集計から除外し、支払明細だけを計上する。
- **工事・委託の将来連携（F-11・F-12、実装は後続）**：[年度帰属と検算例](adr/0007-contract-accounting.md)に従う。予定 ID と予定年度の組に金額、費目、登録時の領域・所管・種別を持ち、発注時に対応する予定 ID を契約に結び付ける。
  工事案件と修繕は各 1 施設に属する。契約 ID に対象施設の集合と発注時の分類を持ち、複数案件を束ねるときは契約額・実績額を各案件に複製しない。施設別の修繕額がない場合は「配賦なし」とし、0 円で代用しない。初回の修繕額は必須なので、後続の移行では一括契約に連携した修繕に限って金額なしを許し、既存の単独修繕の金額は保持する。
  年度別内訳は契約 ID と対象年度で一意とし、当初額、変更・取消履歴と版を持つ。契約総額は内訳の合計、実績額は支払明細の合計から求める。支払は独立した ID、対象の内訳、支払日、金額、状態、版を持ち、同額・同日でも別の支払を許す。再送は受付キーと内容で識別する。

## 5. 関連 Issue との整合・未確定事項

| 関連 Issue | 本書からの引き渡し・整合 | 未確定事項（追跡先） |
|---|---|---|
| **#4（技術検証）** | Phase 2A 最小モデル（`facilities`・`equipments`・`inspections`・`attachments`）は本書の共通台帳設計と一致 | SQLite 外部キー・部分一意インデックス・`version` 競合・300 件検索・復元整合の実測確認 |
| **#9（要求確定）** | A 14 機能＋F-05＋F-06 簡易予算＋F-08 添付閲覧の初回対象、F-11・F-12 将来連携設計、F-18 後続、初期導入パターンを整合 | 以下の残件は[要求仕様第 5 節](requirements.md#5-動く機能での確認と残件)と #2 から引き継ぐ各機能の実装 Issue で追跡する。設備種別ごとの移設元記録ルールの既定値、遊具個体識別・点検周期・除外基準、光熱費の日割り・配賦（後続）、予算の流用・一括↔種別別途中切替・負額予算・標準費目無効化制限・独自費目への明細割当・種別変更時の過去予算実績帰属、訂正・返金、取消履歴に紐付く添付の扱い、修繕前後写真区分の必須有無、F-11/F-12 の詳細仕様（発注残・見込額・部分払い・複数年度）、図面マーカーと一括移行、F-18 の対象業務 |
| **#10（認証・認可）** | 領域・現所管の独立、設備・添付の親施設認可継承、`FacilityRelation` の認可非継承・存在非開示、移設チェーン追跡時の権限外非開示、`BUSINESS_DUPLICATE` 時の非開示、スナップショット非認可原則を整合 | 異部署・異領域を跨ぐ `FacilityRelation`・設備移設の操作権限、`retired` 後の過年度遡及入力・過年度閲覧・訂正権限、機能無効化時の履歴添付閲覧可否、設備固有の個別アクセス権の要否 |
| **#11（パラメータ設計）** | 台帳と分類マスタの分離、標準費目を持つ `budget_item`、設備種別別の移設元記録ルール、カスタム項目 4 パターン、スナップショット＋遡及 4 区分、地域変更・設備移設の履歴方針を整合 | 地域再編に伴う過年度遡及時の地域自動特定の要否、標準テンプレートの `budget_item` 初期値整合 |
| **#12（UI/UX）** | 地域なし検索、公園内建物への参照リンク表示（権限内のみ）、廃止・撤去・取消状態の表示区分、簡易予算の残額・執行率・警告・明細導線、移設追跡表示、F-08 添付閲覧を引き渡し | 公園内建物の画面導線・比較表示、修繕前後写真・添付閲覧 UI、図面マーカー（後続）の差替時再配置 UI |
| **#19（競合制御）** | 施設/設備/履歴（`BudgetRevision` 含む）の独立 `version` 更新単位、論理削除・廃止遷移（`DELETED_CONFLICT`）、業務一意制約（`BUSINESS_DUPLICATE`・非開示契約）を整合 | 業務一意制約違反時の画面案内と再編集手順、`Budget` の `lump_sum`／`by_type` 排他検証時の競合案内 |
| **#20（実装規約・配布）** | 論理モデルと一意制約・外部キー制約の前提を引き渡し | SQLite の物理テーブル名・型・複合 FK（後続 `PlanMarker` 含む）・`Budget` の一括／種別別混在禁止制約と部分一意インデックス記法・`repairs.work_order_id` の追加時期・マイグレーション規約 |

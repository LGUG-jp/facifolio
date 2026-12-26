# データモデル案（論理設計）

[Issue #18](https://github.com/LGUG-jp/facifolio/issues/18) の基本設計案（提案段階）。
業務領域の分離方針と判断理由は [ADR 0004](adr/0004-domain-boundaries-and-common-data-model.md)、設定・履歴保全は [パラメータ基本設計](parameter-design.md)（[ADR 0002](adr/0002-parameter-and-history-preservation.md)）、認可は [認証・認可基本設計](authentication-authorization.md)（[ADR 0003](adr/0003-database-isolation-and-authorization.md)）、楽観ロックと冪等性は [同時編集・競合制御](concurrency-and-reliability.md) を正本とする。
物理テーブル名・SQLite 列型・インデックス詳細は実装規約（[#20](https://github.com/LGUG-jp/facifolio/issues/20)）および最小技術検証（[#4](https://github.com/LGUG-jp/facifolio/issues/4)）を経て確定する。初回実装範囲（A/B/C 採否）は [#9](https://github.com/LGUG-jp/facifolio/issues/9) で確定する。

---

## 1. 業務領域と項目分類

公園管理（`park`）と施設管理（`facility`）は共通台帳 `facilities` 上で `domain` により明確に分離する。
公園・施設・設備の個体は履歴を持つ台帳、種別・地域・管理区分は分類マスタ（`master_items`）として区別し、地域 → 種別 → 公園のような固定階層を要求しない（`area_master_id` は NULL 可、名称・よみ・別名のみで検索可能）。

### 1.1 共通項目・固有項目・設定変更項目の分類

| 区分 | 管理場所 | 対象項目（代表例） | 変更・拡張のルール |
|---|---|---|---|
| **共通固定項目（台帳コア）** | `facilities` / `equipments` 本体 | 内部 ID、領域（`domain`）、管理番号、名称、よみ、別名、現所管部署（`department_id`）、種別 ID、地域 ID（任意）、管理区分 ID（任意）、所在地、設置日、状態（`status`）、備考、`version` | システム固定。識別・認可・検索・競合制御の基準とする |
| **業務履歴の共通項目** | `inspections` / `repairs` / `work_logs` / `work_orders` / `maintenance_contracts` / `utility_records` / `budgets` | 対象施設 ID、設備 ID（任意）、業務発生日時・対象年度/年月、入力者（`created_by`）、金額（円整数）・時間・数量、論理取消状態（`record_status`）、`version`（過年度集計対象の履歴には当時属性スナップショット `*_at_event`・`snapshot_source` を保持） | 業務単位で独立管理。スナップショットは集計・再現専用とし認可に使わない |
| **添付・図面** | `attachments` / `plan_markers` | 対象施設 ID、設備 ID（任意）、保存キー、MIME・サイズ、正規化座標（`x`, `y`） | 公開領域外に保存。設備指定時は所属施設一致を検証。スナップショットは持たない |
| **設定・マスタで変更する項目** | `master_items` / `app_settings` / `department_settings` | 公園種別・施設種別・設備種別・遊具種別・地域階層（0〜3 階層）・管理区分・点検種別・作業種別・人物・委託先・予算科目、利用機能 ON/OFF | 自治体・部署設定で変更可能。改名・無効化しても内部 ID 参照と過去履歴・CSV 列対応を失わない |
| **領域・種別固有項目（動的）** | `custom_field_definitions` / `custom_field_values` | 便器数、照明型番、外灯タイマー有無、面積・構造種別・延床面積などの自治体差・種別差項目 | #11 の 4 パターン（`domain` × `facility`/`equipment` × `target_type_id`）で定義。値の状態（未入力／不明／なし／0／実測値）を分離 |
| **将来の構造化固有項目（F-18）** | 領域固有の 1:1 拡張テーブル（将来） | 建物固有の法定点検体系・建築諸元など、カスタム項目では扱えない構造化業務 | F-18 要件確定後に追加。公園領域へ強制しない |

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
| **Equipment（設備）** | `id`、`facility_id`、`management_no`（任意）、`name`、`type_master_id`、`playground_type_id`（任意・`park` のみ）、`installed_on`、`quantity`、`status`、`retired_on`、`transferred_from_equipment_id`（任意・移設元参照）、`note`、`version` | 設備本体＋当該設備の `custom_field_values` を `equipments.version` へ集約。親施設 `version` とは独立（#19）。移設元は `retired` 設備のみ参照可（1 対 1・循環禁止） |
| **Attachment（写真・図面等）** | `id`、`facility_id`、`equipment_id`（任意）、`attachment_kind`（写真／図面／資料）、`storage_key`（推測不能・一意）、`original_filename`、`mime_type`、`size_bytes`、`created_by`、`created_at` | 原則不変（登録・削除順序は #19 §6.1）。`equipment_id` 指定時は `equipment.facility_id == facility_id` を強制。実体は公開領域外の `storage_path` へ保存 |
| **PlanMarker（図面マーカー）** | `id`、`attachment_id`（図面 ID）、`equipment_id`、`page_no`（画像は 1、PDF 対応は未確定）、`x`、`y`（実画像領域基準の正規化座標 `0..1`）、`version` | 図面と設備の所属施設一致を検証。解除しても設備台帳や履歴を削除しない。図面差替時に旧マーカーが無言でずれない扱い（旧版保持・再配置等）は #9/#12 で後続判断 |

### 2.2 業務履歴（初回採否は #9 依存）

業務履歴の論理取消状態は業務ステータス（`status`）と分離し、共通属性 `record_status`（`active` / `void`、取消時は `voided_at`・`void_reason` と監査ログを記録）で管理する。

| エンティティ | 主な属性・関連 | 補足・未確定事項 |
|---|---|---|
| **Inspection（点検）** | `id`、`facility_id`、`equipment_id`（任意）、`inspection_type_id`、`inspected_on`、`inspector_person_id`（`persons`）、`duration_minutes`（任意）、`result_code`、`finding`、`action_taken`、当時スナップショット（所管・種別・必要に応じ地域、`snapshot_source`）、`record_status`、`created_by`、`version` | 施設全体点検（`equipment_id = NULL`）と設備点検を明確に区別。遊具点検の判定基準・周期は #9 未決 |
| **WorkLog（作業日誌）** | `id`、`facility_id`、`equipment_id`（任意）、`work_on`、`work_type_id`、`duration_minutes`、`status`（作業状態）、`content`、当時スナップショット、`record_status`、`created_by`、`version` + **WorkLogWorker**（`work_log_id`, `person_id`） | 作業員を子テーブルで分離し、複数人作業でも作業件数を重複計上せず延べ時間を算出できる構造（個人別時間の要否は #9 未決） |
| **Repair（修繕履歴）** | `id`、`facility_id`、`equipment_id`（任意）、`work_order_id`（任意・案件連携）、`repaired_on`、`target_name`、`reason`、`content`、`vendor_id`（任意）、`amount_yen`（整数）、当時スナップショット、`record_status`、`created_by`、`version` | 設備未指定（園路等）の修繕を許容。訂正・返金の扱いは #9 未決 |
| **WorkOrder（工事・修繕案件）** | `id`、`facility_id`、`management_no`、`title`、`priority`、`due_on`、`emergency_action`、`planned_fiscal_year`、`estimated_yen`、`quoted_yen`、`contracted_vendor_id`、`contracted_on`、`contracted_yen`、`actual_yen`、`status`（案件進捗）、当時スナップショット、`record_status`、`created_by`、`version` + 関連設備・関連指摘リンク | 予定・発注・完了で予算実績を二重計上しない。完了時に修繕履歴と連携し再入力を防ぐ（部分払い・複数年度は #9 未決） |
| **MaintenanceContract（維持管理・委託）** | `id`、`facility_id`、`equipment_id`（任意）、`fiscal_year`、`service_name`、`execution_type`（直営／委託／地域管理）、`vendor_id`（任意）、`frequency`、`period_from`、`period_to`、`contract_yen`、`actual_yen`、`note`、当時スナップショット、`record_status`、`created_by`、`version` | 契約額と執行済額を分離 |
| **UtilityRecord（光熱費・料金）** | `id`、`facility_id`、`utility_type`（電気／水道）、`contract_key`（契約識別子・粒度は要確認）、`billing_ym`（対象年月）、`usage_state`（実測／不明／請求なし）、`usage_amount`（単位・精度明示）、`amount_yen`（整数・NULL=未入力と 0 円を区別）、当時スナップショット、`record_status`、`created_by`、`version` | 単一契約の仮定で上書きしない。複数契約・検針月・施設間配賦・月次基準日（#11 §2.3 引継ぎ）は #9 未決 |
| **Budget（予算）** | `id`、`fiscal_year`、`domain`、`department_id`、`budget_item_id`（予算科目マスタ）、`budget_yen`（整数・未設定と 0 円を区別）、`revision_note`、`record_status`、`created_by`、`version` | 年度・部署・科目をキーとするため別途スナップショット不要（部署名変更は適用期間履歴を参照）。補正予算・流用の扱いは #9 未決 |

### 2.3 設定・マスタ・履歴保全・認可・監査（正本参照）

- **設定・マスタ・カスタム項目**: `app_settings`、`template_applications`、`department_settings`、`master_items`、`persons`、`vendors`、`custom_field_definitions`、`custom_field_options`、`custom_field_values`、適用期間付き変更履歴（部署・所管・種別の半開区間 `[effective_from, effective_to)`）→ [パラメータ基本設計](parameter-design.md) を正本とする。
- **認証・認可・監査**: `departments`、`users`、`user_department_roles`、`audit_events` → [認証・認可基本設計](authentication-authorization.md) を正本とする。
- **冪等性・取込**: `import_jobs`、単件冪等性キー記録 → [同時編集・競合制御](concurrency-and-reliability.md) を正本とする。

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
    M1["PlanMarker M-01<br/>図面=A-901, 設備=E-101"]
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
- `inspections`、`repairs`、`work_logs`、`work_orders`（関連設備リンク含む）、`maintenance_contracts`、`attachments`、`plan_markers` で設備を指定する場合、所属施設の一致（`equipment.facility_id == facility_id`、図面マーカーでは `attachment.facility_id == equipment.facility_id`）をサーバー側で必ず検証する。DB 制約（`PlanMarker` に `facility_id` を持たせる複合 FK 等）の適用範囲は #20 で確定する。
- マスタ・カスタム項目参照では、対象 `facilities.domain` とマスタ・項目定義の `domain`（または `common`）の一致を検証し、別領域の同名項目と取り違えない。
- 設備の移設（所属施設変更）が発生した場合は、旧設備の `facility_id` を直接書き換えず、**旧設備を `retired` とし、移設先施設へ新規設備として登録（任意で `transferred_from_equipment_id` に旧設備 ID を記録）** する。移設元参照は `retired` 設備のみ・1 対 1（重複・自己・循環参照禁止）とし、他部署・他領域を跨ぐ移設の権限確認および権限外移設元の存在非開示は #10 に従う。
- 履歴参照のある施設・設備・マスタ・人物を物理削除しない。

### 4.2 論理削除・廃止の状態遷移（#19 引継ぎ）

| 対象 | 状態 | 許可する主な遷移 | 集計・編集・削除・競合の扱い |
|---|---|---|---|
| **Facility** | `status`: `active`（供用中） / `suspended`（休止） / `retired`（廃止） / `void`（誤登録取消） | `active` ↔ `suspended`、`active`/`suspended` → `retired`、**全履歴・子設備・添付・マーカー・施設間関連・移設参照が 0 件の誤登録のみ** `active` → `void` | `retired` 移行時は配下に未撤去の設備が残らないこと（事前撤去または明示確認付き一括撤去）を前提とし、全照会・集計でも親状態を参照する。`retired` への通常編集競合・`void` への編集競合はいずれも `DELETED_CONFLICT`（409）。廃止日以前の過年度遡及入力可否は #10/#11 で確定 |
| **Equipment** | `status`: `active`（稼働中） / `out_of_service`（使用中止） / `retired`（撤去） / `void`（誤登録取消） | `active` ↔ `out_of_service`、`active`/`out_of_service` → `retired`、**全履歴・添付・マーカー・移設参照が 0 件の誤登録のみ** `active` → `void` | `retired` は撤去後も過去履歴を保持（通常編集競合は `DELETED_CONFLICT`）。遊具点検の分母除外ルールは #9 で確定 |
| **業務履歴** | `record_status`: `active`（有効） / `void`（訂正・取消） | 権限者による監査付き訂正・取消のみ | 業務ステータス（`WorkLog.status` / `WorkOrder.status`）とは別列で管理。誤登録訂正は監査ログに理由と前後値を記録（#10・#11 整合） |

### 4.3 業務一意制約と数値・集計契約（#19・#11 引継ぎ）

| 対象 | 業務一意制約（案） | 補足 |
|---|---|---|
| **Facility** | `(domain, management_no)`（`management_no` 非 NULL かつ `status != 'void'`） | 領域内で管理番号を一意化。`retired` 後は原則再利用しないが、`void`（履歴 0 件の誤登録取消）は部分一意制約の対象外とし正しい番号の再登録を許容する。衝突時（`BUSINESS_DUPLICATE`）は権限外レコードの名称・ID・所管部署を開示しない（#10 §5） |
| **Equipment** | `(facility_id, management_no)`（`management_no` 非 NULL かつ `status != 'void'`） | 同種設備が複数ある場合の個体識別子。`void` は対象外。管理番号未付与時は内部 ID と名称・設置場所備考で識別 |
| **FacilityRelation** | `(source_facility_id, target_facility_id, relation_type)` | 自己参照（`source == target`）および重複登録を禁止。`relation_type` ごとに方向・領域を固定（例：`located_in_park` は `facility → park` のみ） |
| **Equipment（移設元）** | `transferred_from_equipment_id`（非 NULL かつ `status != 'void'`） | 1 つの撤去設備に対して移設先を 1 件に限定（重複・循環参照を禁止） |
| **Attachment** | `storage_key` 一意 | 推測不能な保存キーを使用 |
| **PlanMarker** | `(attachment_id, equipment_id, page_no)` | 同一図面・同一ページ上の同一設備の重複配置を防止（複数配置が必要になった場合は仕様確認の上で変更） |
| **UtilityRecord** | `(facility_id, utility_type, contract_key, billing_ym)`（暫定・`record_status = 'active'`） | 契約粒度の確定（#9）後に正式確定。単一契約の仮定でデータを上書きしない |
| **Budget** | `(fiscal_year, domain, department_id, budget_item_id)`（暫定・`record_status = 'active'`） | このキーでは同一部署・同一科目の予算を施設種別ごとに分けられない。種別別予算と補正の扱いは下記参照 |
| **金額・数量・日付** | 金額は円の整数、使用量は単位と精度を明示、負値・不正日付・存在しない参照先を拒否 | 未入力・不明・なし・0 を区別。集計ロジックは一覧・詳細・ダッシュボードで共通化する |

---

### 4.4 #9 で決める管理単位と個体追跡

- **予算（F-06）**：同じ課の修繕費を都市公園と児童遊園で別に配分する例で確認する。種別ごとに予算額と残額を管理する場合は、予算の一意キーに種別 ID を加え、執行明細を対応する年度・種別・科目に割り当てる。全体額は内訳から集計し、総額との二重計上を避ける。部署で予算を一括管理する場合は、種別別に示せるのは執行額等に限られ、種別別の予算残額は算出できない。F-06 の要求を満たす管理単位と、補正を別行にするか履歴にするかを実装前に決める。
- **設備移設（F-02・F-03）**：移設元参照を省略すると、旧台帳の履歴は残るが、移設先から同一個体の点検・修繕履歴をたどれない。遊具など、通算使用年数や継続的な点検履歴が必要な設備種別では、移設登録時に限り移設元参照を必須とする案を検討する。新設と区別し、移設元不明時の扱い、使用期間の数え方、部署をまたぐ参照権限（#10）も確認する。

## 5. 関連 Issue との整合・未確定事項

| 関連 Issue | 本書からの引き渡し・整合 | 未確定事項（追跡先） |
|---|---|---|
| **#4（技術検証）** | Phase 2A 最小モデル（`facilities`・`equipments`・`inspections`・`attachments`）は本書の共通台帳設計と一致 | SQLite 外部キー・部分一意インデックス・`version` 競合・300 件検索・復元整合の実測確認 |
| **#9（要求確定）** | F-01〜F-20 の論理構造と初期導入パターン（公園のみ／施設のみ／両方）を整合 | A/B 機能の採否、設備種別別の移設元参照の要否・遊具個体識別・点検周期・除外基準、光熱費契約粒度・検針月・施設間配賦・月次基準日、種別別予算の管理単位・予算補正（§4.4）、訂正・返金、図面差替時のマーカー扱い、F-18 の対象業務 |
| **#10（認証・認可）** | 領域・現所管の独立、設備の親施設認可継承、`FacilityRelation` の認可非継承・存在非開示、`BUSINESS_DUPLICATE` 時の非開示、スナップショット非認可原則を整合 | 異部署・異領域を跨ぐ `FacilityRelation`・設備移設の操作権限、`retired` 後の過年度遡及入力・過年度閲覧・訂正権限、設備固有の個別アクセス権の要否 |
| **#11（パラメータ設計）** | 台帳と分類マスタの分離、カスタム項目 4 パターン、スナップショット＋遡及 4 区分、地域変更・設備移設の履歴方針を整合 | 地域再編に伴う過去遡及時の地域自動特定の要否、月次業務（`billing_ym`）の適用期間基準日（#11 §2.3 引継ぎ） |
| **#12（UI/UX）** | 地域なし検索、公園内建物への参照リンク表示（権限内のみ）、廃止・撤去・取消状態の表示区分を引き渡し | 公園内建物の画面導線・比較表示、図面差替時の再配置 UI の具体設計 |
| **#19（競合制御）** | 施設/設備/履歴の独立 `version` 更新単位、論理削除・廃止遷移（`DELETED_CONFLICT`）、業務一意制約（`BUSINESS_DUPLICATE`・非開示契約）を整合 | 業務一意制約違反時の画面案内と再編集手順 |
| **#20（実装規約・配布）** | 論理モデルと一意制約・外部キー制約の前提を引き渡し | SQLite の物理テーブル名・型・複合 FK（`PlanMarker` 含む）・部分一意インデックス記法・マイグレーション規約 |

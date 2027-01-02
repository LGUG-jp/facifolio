# 閉域配備・長期保守方針

[ADR 0001](adr/0001-technology-stack.md)（提案）と [実装規約・配布構成](implementation-conventions.md) に基づく運用設計と試験手順を示す。
IIS と Docker の正式な対応環境は実機検証後に決める。

## 1. 配備と通信

- Windows Server / IIS 用 ZIP と Linux 用 Docker イメージの両配布方式を初期設計対象とする（Docker を IIS 導入の必須条件にせず、IIS 固有の条件も Docker に課さない）。インターネットへの到達性を要求せず、内部HTTPS・内部認証基盤の要件は区別する。外部CDN、フォント、テレメトリ、外部API、起動時の外部ライセンス確認等に依存しない。
- 開発環境・CI で PHP、HTML、CSS、JavaScript を ZIP と Docker イメージにまとめる。現在の JavaScript はビルド不要で、本番環境では npm install、Composer install、コンパイルを実行しない。
- IIS向けにはIIS/CGI機能、対応PHP公式x64 NTS配布物、必要なVCランタイム・拡張等の別途必要資材を明示し、閉域への持込手順を用意する。Docker向けにはComposeローカルビルド（開発・公開前検証）と固定版イメージ利用を区別し、閉域では保存したイメージアーカイブとCompose設定をハッシュ照合・`docker load` で搬入する。
- 管理者が取得元・版・公開ハッシュ/署名（提供される場合）を確認し、組織の持込・マルウェア検査ルールに従う。アプリ配布物（ZIP・イメージ）にはSHA-256を付与し、持込後に照合する。ハッシュの照合だけで出所の信頼性を保証しない。
- 公開ルートはpublic/のみとし、実行アカウントを最小権限にする。DB・添付・ログは非公開・非実行のローカル永続領域（Dockerではローカル永続ボリューム／マウント）へ分離して必要な書込み権限のみを与え、実設定・秘密ファイルはアプリ実行アカウントから原則読取専用（Dockerでは読取専用マウントを原則）とする。バックアップ領域は通常のアプリ実行権限から分離して保守処理専用とし、コンテナ再作成や配布物更新で実データが失われない構成とする。HTTPS・接続元制限・認可は [SECURITY.md](../SECURITY.md) に従う。

### 配備時の保護設定

- 内部 HTTPS の終端で証明書の信頼、更新手順、HTTP からの転送を確認する。専用ホストで HTTPS を継続できる場合は、終端の HTTPS 応答に `Strict-Transport-Security: max-age=300` を設定し、短期間の試行後に期間を延ばす。解除には有効な HTTPS で `max-age=0` を返す。ほかの業務への影響を避け、サブドメインへの拡張や preload は行わない。
- IIS と Docker の両方で、端末から `/assets/app.css` と `/assets/icons/ok.svg` を取得する。応答が 200 で、`X-Content-Type-Options: nosniff`、`X-Frame-Options: DENY`、`Referrer-Policy: no-referrer` がそれぞれ一つあることを確認する。終端で重複付与しない。
- Docker の Apache CGI は `cgi.force_redirect=1` とし、通常の起動と CGI の直接呼び出し拒否を確認する。IIS FastCGI は導入先の PHP の要件に合わせる。試験用の `tests/php-ini.ps1` は本番へ転用しない。実行系ごとに管理端末で読込先と実効値を確認し、設定を返すページは公開しない。
- Docker の PHP は外部コマンド実行関数を制限し、ファイルアクセスを本体、状態領域、一時領域、更新前の読取専用 DB に限定する。更新前の検査と復旧を検証用データで試す。別のパスに退避した資料を使う場合は、保守用の隔離環境で許可範囲とマウントを確認する。例外に含まれる機微情報を残さないよう PHP の `log_errors` は Off を維持し、障害調査には保護された業務・監査記録を使う。

### 認証要求の制限

本番では、庁内のリバースプロキシなど信頼できる入口で接続元ごとの要求頻度と同時処理数を制限する。アプリの[ログイン名ごとの制限](authentication-authorization/account-requirements.md)だけでは、複数の利用者にまたがる試行や初回設定の負荷を抑えられない。

1. IIS・Docker への直接接続を遮断し、入口だけから転送を受ける。入口は端末からの転送ヘッダを除去し、実際の接続元を使う。上流の機器がある場合は、管理下の機器からの情報だけを採用する。
2. 初期設定、初回パスワード設定、ログイン、本人変更、再設定の POST を対象にする。アプリは `/` と `/index.php` の両方を受け付け、画面指定がない場合も初期設定かログインを処理する。入口でアプリと同じ振り分けを保証できない場合は両パスの POST 全体に上限を設け、通常の登録や一括入力も含めて調整する。
3. 共有端末や同一の送信元に集約される部署の繁忙時の件数を測り、短時間の集中を許容する上限を決める。超過分だけを一時的に HTTP 429 で返し、共有 IP を長時間遮断しない。認証情報、Cookie、要求本文を記録せず、制限件数と解除を監視する。
4. 検証環境で架空の利用者を使い、通常時に同じ部署の複数人が操作できること、上限超過時に入口で制限し別の接続元には影響しないこと、時間経過で再開できることを確認する。アプリ側では初期設定と初回設定の成否を保護されたログで確認する。上限と解除条件が未確認の間は本番受入を保留する。

### 添付 PDF を開く前の確認

1. 管理者は閉域内で承認済みの対策製品と PDF 閲覧ソフトを更新し、検証端末でダウンロード直後の検査と隔離が機能することを確認する。外部の検査サービスへ送信しない。
2. 職員は添付を端末に保存し、自動で開かず、検査完了と安全判定を確認してから保護モードで開く。アプリの形式検査だけでは安全性を保証できない。
3. 検出時や検査不能時は開封・再配布を中止する。端末の保存物を隔離し、管理者に対象の記録と検出時刻を伝える。管理者は再取得を防ぎ、影響範囲を確認する。サーバーの原本を直接削除しない。

### 公園台帳の導入試験

次の手順は検証用で、対応環境や配布版の決定ではない。
[配布物検査](verification.md#配布物の検査手順)の結果と実機の記録は分ける。

1. 変更のない対象コミットで `node scripts/package.mjs <リポジトリ外の新規出力先>` を実行する。
   使い捨ての Ubuntu 26.04 x86_64 ランナーとローカル Docker Engine、Compose、Git、Node.js、PHP 8.5（CLI・CGI）、Apache、unzip、jq、Gitleaks 8.30.1 を使う。
   CI では既設の Ubuntu パッケージから単一の検証用イメージを作り、保存・再読込する。公式 PHP Apache イメージの採用可否は別途判断する。
   Windows で `--zip-only` を付けると、ZIP と PowerShell の管理コマンドを生成し、組み込みサーバーとアプリの入れ替えを試験する。
2. 成功した出力の `SHA256SUMS` を信頼できる経路で取得し、搬入前後に `sha256sum -c SHA256SUMS` または `Get-FileHash -Algorithm SHA256` で照合する。
   `manifest.json` のコミット、ファイルごとのハッシュ、イメージのタグとダイジェスト、`runtime.tsv` の依存と権利表示を確認する。失敗途中の出力を使わない。
3. 外部通信を遮断し、内部 HTTPS と接続元制限を用意する。検証用の匿名データだけを扱う。
   `init` が表示する一時認証情報をログや報告に残さない。`--local` はループバックの予備試験以外で使わない。

管理者は、照合した出力先で該当する操作だけを実行する。
導入先には配布物と別の、保守担当者だけがアクセスできるローカルの空ディレクトリを用意する。
更新には新版、撤去には稼働版の配布物を使い、導入時と同じ絶対パスを指定する。
これらのコマンドで導入していない環境は対象外とする。

#### IIS 用アプリを導入する

Windows PowerShell 5.1 と、`PATH` に登録した PHP CLI を使う。
先に IIS の CGI、PHP 8.5 x64 NTS、VC ランタイムを用意し、CLI と FastCGI の双方で[必須拡張](implementation-conventions.md#22-php-拡張と-https-要件の分離)を確認する。
既存環境の更新前にも GD の JPEG・PNG 対応と FastCGI の `file_uploads = On`、`upload_max_filesize = 32M`、`post_max_size = 36M` を確認する。
受信上限は IIS・Apache で 40 MiB、アプリの設定上限は 32 MiB。画像は各辺 16,384 ピクセル以下かつ 2,400 万画素以下で、展開に必要なメモリを確保できるものに限る。
PDF の形式検査は無害化ではない。閉域内の運用に従い登録前に検査し、安全性を確認できないファイルは開かない。
`FACIFOLIO_` 環境変数のないシェルで [manage.ps1](../deploy/manage.ps1) を実行する。

```powershell
.\manage.ps1 install -Root D:\FaciFolio
```

スクリプトは ZIP を展開し、設定と DB を初期化して `check` を実行する。
IIS 自体の設定やアクセス権は変更しない。
管理者は専用サイトとアプリケーションプールを次のように設定する。

- 公開先は `D:\FaciFolio\app\public` のみとする。
  .NET CLR は「マネージド コードなし」にし、`*.php` を FastCGI の `php-cgi.exe` に割り当てる。
  ハンドラーが使えない場合は配信しない。
- FastCGI の `FACIFOLIO_CONFIG_PATH` に `D:\FaciFolio\data\config\config.json` を指定する。
  プールには `app` と `data\config` の読取り、`data\db`、`data\storage`、`data\logs` の変更だけを許可する。
  導入先全体にアクセス権を付けない。

#### Docker で導入する

専用 Linux ホストのローカル Docker Engine、Compose、Bash、GNU coreutils、find、flock、jq を使う。
Docker を操作できる非 root の保守担当者が、所有する専用領域（権限 `700`、例：`/srv/facifolio`）を指定して [manage.sh](../deploy/manage.sh) を実行する。
同じ担当者の UID と GID でコンテナを動かす。

```sh
bash manage.sh install /srv/facifolio
```

管理コマンドは未搬入のイメージをアーカイブから読み込み、`image-id.txt` のダイジェストと照合してから初期化する。
ビルドや外部取得、ホストへのポート公開は行わない。
`data/config` は読取専用で、DB、添付、ログは個別にマウントする。
同じホストの HTTPS 終端から、起動時に表示された内部アドレスの 8080 番に接続する。
プロジェクト名は導入先から決まるため、別のディレクトリで単独の `docker compose up` を実行しない。

[Docker の Apache](../deploy/apache.conf) は、同じホストの HTTPS 終端から受けた要求に応答するたびに接続を閉じる（`KeepAlive Off`）。
次の要求を待つ接続が `prefork` の子プロセスを占有するのを防ぐためで、端末と HTTPS 終端の間の接続設定は変更しない。
HTTPS 終端を経由して、連続操作と数秒間隔を空けた操作の両方で接続エラーや保存の重複がないことを確認する。
要求ごとに TCP 接続を作るため、[同時利用の測定条件](concurrency-and-reliability.md#7-4-性能検証競合検証の測定条件と合否判定基準)で応答時間と接続数を確認し、起動直後とウォームアップ後の結果を分けて記録する。

#### 導入結果を確認する

内部 HTTPS の `/` と `/index.php` で初期設定画面を確認し、[初期設定と公園登録](development.md)を行う。
OS、Web サーバー、PHP と拡張、SQLite の実版を記録する。
IIS のプールを再起動するか、次の更新手順で Docker コンテナを再作成する。
再ログインして公園名で検索し、台帳 ID を照合する。
外部設定、DB、ログが保持され、HTTP から直接取得できないことを確認する。

CI では Windows Server 2025 の IIS Express と Linux の Docker で登録と再検索を試す。
管理操作は Docker では CI の配布物生成時に、PowerShell では Windows で `node scripts/package.mjs <新規出力先> --zip-only` を実行したときに検査する。
PowerShell の変更時はこのローカル試験の結果を PR に記録する。
専用プールの権限、内部 HTTPS、ブラウザでの受入、PHP の独立更新は別途実機で確認する。

### 更新する

通常接続を遮断し、保守処理を含む他の書込みを止める。
退避用の空き容量を確保し、旧版の配布物を保管する。
IIS では専用プールを停止し、ワーカーと DB 接続の終了を確認してから `-Offline` を指定する。
**`-Offline` は停止済みの申告であり、IIS を停止する機能ではない。**
Docker では管理コマンドが対象の `web` を停止する。

```powershell
.\manage.ps1 update -Root D:\FaciFolio -Offline
```

```sh
bash manage.sh update /srv/facifolio
```

更新できるのは初期設定どおりのデータパスと SQLite の `DELETE` モードを使う環境に限る。
空の DB、移行履歴がない DB、未処理のジャーナルがある場合は、退避と移行を始めず停止する。
更新前に `backup-*` へ DB 本体、`config`、`storage` をまとめて退避する。
旧版は IIS では退避先の `app`、Docker では `image.txt` に記録したタグと ID で識別する。
`db/sessions` とログは退避せず、稼働領域のまま残す。
退避先には秘密設定が含まれるため、アプリからアクセスできないようにし、別媒体にも保管する。

`migrate` と `check` が成功したら、IIS では新しい `app` の読取権限を設定して専用プールを起動する。
Docker では再作成したコンテナのアドレスを HTTPS 終端に反映する。
通常接続を戻す前に、保守端末からログインと同じ台帳の再検索を確認する。

失敗時は通常接続を戻さない。
退避中の中断や SQLite の補助ファイルが残っている場合は、不完全な退避を使わず、接続とジャーナルの状態を調べる。
移行後に旧アプリだけを起動してはならない。
旧版と同時点の整合セットを別領域に復元し、[復元後の失効処理](#公園台帳を復元した後の失効処理)を終えてから再開する。
認証情報や権限を復活させないため、管理コマンドは自動で切り戻さない。

### 添付の照合と孤立ファイルの清掃

移行 0018 以降では復元後の通常接続再開前にも実施する。通常接続・書込みを止め、進行中の登録と差替えが終了したことを確認する。
復元先の設定で `php bin/console.php attachment-maintenance` を実行する。Docker では停止した環境で `docker compose run --rm --no-deps -T web php /app/bin/console.php attachment-maintenance` を使う。
現行版、旧版、削除済みの版について、原本のサイズと SHA-256 を照合する。
画像は縮小画像の SHA-256、形式、寸法も確認する。
移行 0022 以降は、公園・施設の台帳 ID と、添付先の設備・点検・修繕・作業日誌の ID の対応も検査する。
移設済みの設備は登録時の台帳と設備の組で照合する。
参照切れや破損があれば清掃せず、同時点の DB・設定・添付の組を確認して復元し直す。

削除候補がある場合、保守担当者はバックアップと照合し、列挙された全件が不要な場合だけ、停止したまま同じコマンドの末尾に `--delete <確認値>` を追加して実行する。
確認値や保存キーは外部に転記しない。排他を確保できない場合や候補の変更時は再点検する。終了後に再度引数なしで照合する。

### アンインストールする

更新時と同様に通常接続を遮断し、IIS では専用プールを停止してから実行する。

```powershell
.\manage.ps1 uninstall -Root D:\FaciFolio -Offline
```

```sh
bash manage.sh uninstall /srv/facifolio
```

IIS では公開先の `app` を `removed-*` に移す。
管理者が用意したサイト、プール、PHP、証明書は変更しない。
Docker では対象のコンテナとネットワークを撤去し、イメージは残す。
どちらも `data` と退避済みの `backup-*` を削除しない。
同じ場所での `install` は既存データの上書きを防ぐため拒否する。

## 2. 更新・依存関係の保守責任

| 管理対象 | 主な保守主体 | 更新・確認 |
|---|---|---|
| Windows Server / IIS | Microsoft・導入自治体 | 組織のオフラインOS更新手順 |
| PHP公式ランタイム、VCランタイム等（IIS方式） | 各提供元・導入自治体 | 対応範囲内の公式配布物をアプリ本体と独立して更新し、拡張・設定・起動を確認 |
| Linux / Docker ベースイメージ（Docker方式） | 各提供元・LGUG・導入自治体 | ベースイメージ（OS/Apache/PHP）更新を含むイメージの再ビルド・差し替えで更新し、永続データ保持と起動を確認 |
| PHPが利用するSQLite等 | 配布元・導入自治体 | 実際の組込版・修正有無を確認。PHP更新が常にSQLiteの修正を含むとは限らない |
| 開発・ビルド時依存 | LGUG | ロックファイル・CI・既知脆弱性検査・ビルドの再現性 |
| FaciFolio・同梱依存 | LGUGまたは保守を引き継ぐ者 | 変更レビュー、修正版ZIP・Dockerイメージ・通知、導入自治体の適用 |

この役割分担は運用上の想定であり、LGUGが期限付きの修正提供や永続的なサポートを保証するものではない。利用自治体は閉域環境でも更新・脆弱性情報の収集、影響判定、適用可否を管理する。開発停止時もアプリのソース・ビルド手順・標準形式のデータから引継ぎできることを目指す。

### 依存の最小化・脆弱性管理

- 実行時、開発・ビルド時、OS/ランタイム依存を区分。標準機能で合理的・安全に実現可能なら新規依存を追加しない。追加時には必要性、代替、直接/間接依存、保守状況、脆弱性、ライセンス、閉域更新方法をPRで確認する。
- ライセンス・通知は [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md) に従う。npm等を導入する場合はロックファイルを管理し、CIで固定された依存からビルドする。依存更新PRは無条件で自動マージしない。
- 接続可能な開発側で定期的な既知脆弱性検査・公式情報の確認を行う。自動検査でPHPに組込まれたSQLite等まで網羅できるとは限らないため、PHP/SQLite、OS/IIS、同梱資材の情報も個別に確認する。
- リリース時は配布物のSBOMまたは機械可読な構成一覧（版・由来・直接/間接依存）を作成し、別途必要なランタイム・対応範囲を明示する。実行時環境の実際のバージョンは管理者が確認できるようにする。

## 3. データ保全と更新

- アプリ本体、環境設定、DB、写真・図面、バックアップ、ログを分離し、ZIP更新やDockerコンテナ再作成・イメージ差し替えで実データを上書き・消失させない。
- IIS方式ではアプリの更新とPHPの更新を独立して実施できる設計を基本とし、PHP更新後は必須拡張、PHP/SQLiteの実版、主要機能、設定の互換性を確認する。Docker方式ではイメージ更新後の起動と永続ボリューム整合を確認する。
- DBマイグレーションは履歴管理し、更新前に復元可能なバックアップを確保する。失敗時は旧版アプリ・対応するDB・添付・必要設定を整合した状態へ戻す。単なるDBファイルのコピーを稼働中の安全なバックアップとみなさない。
- 初期方式はメンテナンス停止等による書込み停止を許容し、SQLiteと添付を整合させる。バックアップ検証、別環境への復元、保存先アクセス制御・保管期間・世代管理を設計する。
- システム情報にはアプリ、DBスキーマ、PHP、SQLite、必要拡張の情報を管理者のみが確認できる形で提供する。公開ヘルスチェックで機密情報を露出しない。
- 環境チェック、初期設定、導入・更新・バックアップ支援は手作業の負担と事故リスクを減らす範囲で段階整備する。過剰なインストーラー開発は避ける。

### 公園台帳を復元した後の失効処理

[復元後の照合](authentication-authorization/operations.md#32-バックアップ復元後の照合)に従い、通常接続を遮断した状態で行う。
次のコマンドはバックアップの取得や復元、接続の遮断・再開を自動では行わない。

移行 0023 以降は、初回導入時または移行時に `log_path` に作成する **認証変更記録** `credentials.sqlite` を保護する。
記録には導入先の識別子、連番、記録 ID、利用者 ID、日時、操作種別が入る。
運用担当者はアプリの実行アカウントと保守担当者にだけ必要な権限を与え、ログの循環削除や DB と同時点への巻戻しから除外する。
記録先の障害に備えて通常の退避とは別に保全し、稼働停止時点までの記録がそろっているか確認する。
初回パスワード設定、本人変更、再設定も照合する。記録の書込みに失敗すると操作は確定しない。
退避後に発行した職員の ID も別記録に残し、復元先で別人に割り当てない。
移行中断時は保守を続け、空き容量と権限を確認して `migrate` を再実行する。DB に移行済みの版が記録されていれば、同じ導入先の `credentials.sqlite.pending-` で始まる準備済みファイルから確定を再開する。
既存の記録や他の準備ファイルを削除したり、失った記録を空のファイルや別の導入先のファイルで置き換えたりしない。

復元には移行 0023 以降の照合機能が必要になる。
旧版の退避に戻す場合も、旧版の失効処理だけで通常接続を再開しない。
移行 0023 より前の DB には照合の基点がないため、移行で空の記録を作る前に、隔離した復元先で照合機能のある版の `restore-revoke` を使う。
全員を停止したまま、管理者の復旧と対応版への移行について別途承認を受ける。

1. 保守担当者が書込みを止め、全接続の終了と未反映の WAL がないことを確認する。
   同じ時点の DB 本体、`storage`、外部設定と対応するアプリを確保する。`db/sessions` は退避・復元しない。
   稼働側の最新の `credentials.sqlite` に `-journal` や `-wal` が残っていないことを確認し、復元作業の前に稼働側で SHA-256 を取得して保守記録に残す。
   退避時点のコピーや復元先から求めた値では、その後の本人変更の欠落を検出できない。
   記録の完全性や出所を確認できない場合は照合値を指定せず、手順 2 で全員を停止する。
2. 新しい非公開の領域に整合セットを復元する。
   IIS の管理コマンドを使っていた場合は、プールを停止したまま退避時と同じ版（移行 0023 より前なら照合機能のある版）を新しい `-Root` へ `install` し、復元先専用の `app` を用意する。
   初期化直後の `data` は非公開の別名で保管し、一時認証情報を使わない。
   新しい `data` に退避した `db`、`storage`、`config` を戻し、空の `logs` を作る。
   復元した `config.json` の `db_path`、`storage_path`、`log_path` だけを新しい初期設定の値に合わせ、退避時の秘密設定は維持する。
   `FACIFOLIO_CONFIG_PATH` は復元先の設定に向け、元の `app` やパス上書き用の環境変数は流用しない。
   Docker の管理コマンドを使っていた場合は、[Docker の復元先を用意する](#docker-の復元先を用意する)に従い、以下の PHP コマンドを復元先のコンテナで実行する。
   その他の構成では復元先の `FACIFOLIO_CONFIG_PATH`、`FACIFOLIO_DB_PATH`、`FACIFOLIO_STORAGE_PATH`、`FACIFOLIO_LOG_PATH` を指定する。
   手順 1 の記録だけを復元先の空の `logs` にコピーする。
   元の稼働領域を参照していないことを確認し、手順 1 の値を環境変数 `FACIFOLIO_CREDENTIAL_SHA256` に設定して Web 起動前に `php bin/console.php restore-revoke` を実行する。
   IIS の例では、手順 1 で次の最初の 2 行を実行し、手順 2 で復元先の設定を指定してから残りを実行する。

   ```powershell
   $source = 'D:\FaciFolio\data\logs\credentials.sqlite'
   $digest = (Get-FileHash -Algorithm SHA256 -LiteralPath $source -ErrorAction Stop).Hash
   Copy-Item -LiteralPath $source -Destination 'D:\FaciFolio-restored\data\logs\' -ErrorAction Stop
   $env:FACIFOLIO_CREDENTIAL_SHA256 = $digest
   php bin/console.php restore-revoke
   Remove-Item Env:FACIFOLIO_CREDENTIAL_SHA256
   if ($LASTEXITCODE -ne 0) { throw '保守を解除しないでください。' }
   ```
   DB の整合性と初期設定の完了を確認し、旧セッションと一時認証情報を無効にする。セッション領域が存在するときは処理を拒否するため、復元元と復元先を再確認する。
   別記録にだけある変更は、確定の成否が不明なものも含めて対象者を停止する。
   照合値の未指定、不一致、別の導入先の記録、記録の欠落や破損の場合は全員を停止する。
   管理者の停止や照合不能では、失効を確定してから異常終了する。
   終了コードが 0 以外なら保守を解除せず、管理者の復旧は別途承認を受ける。
   停止対象は復元先の監査記録で確認する。
   次の照会は保守用端末から復元先の DB を読み取り専用で開き、今回の `restore.revoke` と同じ要求の `restore.stop` に絞って実行する。
   現任者名簿で本人と所属を確認し、必要な権限を改めて指定して新しいパスワードを設定するまで利用させない。

   ```sql
   SELECT target_id FROM audit_events
   WHERE action = 'restore.stop' AND request_id = (
     SELECT request_id FROM audit_events WHERE action = 'restore.revoke' ORDER BY id DESC LIMIT 1
   );
   ```
3. 現任者名簿で確認した自治体管理者が、保守担当者の立会いで退避後の失効を別管理の記録から再適用する。
   `php bin/console.php restore-restrict` は、管理者のログイン名 `admin`、パスワード `password`、変更配列 `changes` を含む JSON オブジェクトを保護された標準入力から受け取る。
   認証情報を端末に表示せず、引数・履歴・ファイル・ログに残さない。保護された入力経路がなければ作業を止める。
   配列の各要素は対象のログイン名 `login` と操作 `action` を持つ。`disable` は利用停止、`park.viewer` は部署の整数 ID `department_id` を指定し、公園の編集者を閲覧者に変更する。
   同じ形式で `facility.viewer` は施設の編集者を閲覧者に変更し、`park.remove` と `facility.remove` は対象部署の該当領域の割当を解除する。
   変更と監査は全件をまとめて確定する。管理者自身への変更や権限付与はできない。
4. 資料不足、適用できない変更、照合差異があれば通常接続を再開しない。旧セッションの拒否、初期設定の閉鎖、無効者の拒否、現任職員の再ログイン、台帳と権限を保守用端末から確認する。
   [添付の照合](#添付の照合と孤立ファイルの清掃)を済ませ、現任職員が閲覧できる台帳・設備・履歴から同名の原本を開き、対象 ID、修繕の前後、版と内容を退避時の記録と照らし合わせる。
   移設済みの設備は移設先から確認する。
   権限を解除した対象の原本や縮小画像、論理削除した添付を通常の閲覧経路から取得できる場合も再開しない。
   通常の持出しには旧版や削除済みの添付を含めないため、復元用のバックアップには使えない。
   確認者、日時、対象版、再適用した変更と結果を別管理の記録に残してから、組織の手順で再開する。

### Docker の復元先を用意する

元の `web` は停止し、HTTPS 終端の通常接続も遮断したままにする。
同じ保守担当者が、退避時の `image.txt` と照合したタグ・ID と配布物を使う。
移行 0023 より前の DB の失効処理には、照合機能のある版のイメージと配布物を別に確保して使う。
ローカルのイメージがなければハッシュを照合して `docker image load -i facifolio-linux.tar` で搬入し、`docker image inspect` で ID を再確認する。

導入時と同じ条件で新しい空の専用領域を作る。例では `/srv/facifolio-restored` の `data` に退避した `db`、`storage`、`config` を置き、空の `logs` を作る。
コンテナ内のデータパスは変えない。`install` は実行しない。
手順 1 で稼働側の `source` を指定し、`digest` を取得する。
手順 2 で照合機能のある配布物のディレクトリから同じ Bash で `unset` 以降を実行する。

```sh
set -euo pipefail
source=/srv/facifolio/data/logs/credentials.sqlite
digest=$(sha256sum "$source")
unset DOCKER_CONTEXT COMPOSE_FILE COMPOSE_ENV_FILES COMPOSE_REMOVE_ORPHANS
export DOCKER_HOST=unix:///var/run/docker.sock COMPOSE_DISABLE_ENV_FILE=1
root=/srv/facifolio-restored
test "$(realpath -e "$root")" = "$root"
export FACIFOLIO_UID=$EUID FACIFOLIO_GID=$(id -g) FACIFOLIO_DATA=$root/data
key=$(printf %s "$root" | sha256sum)
project=facifolio-${key:0:24}
label="label=com.docker.compose.project=$project"
containers=$(docker ps -aq --filter "$label")
networks=$(docker network ls -q --filter "$label")
test -z "$containers$networks"
compose() { docker compose -p "$project" -f compose.yml "$@"; }
compose create --no-build --pull never web
cp "$source" "$root/data/logs/credentials.sqlite"
compose run --rm --no-deps -T -e "FACIFOLIO_CREDENTIAL_SHA256=${digest%% *}" web php /app/bin/console.php restore-revoke
```

これが手順 2 の失効処理に当たる。失敗したら起動しない。
手順 3 の制限の再適用には、同じシェルで保護された標準入力から `compose run --rm --no-deps -T web php /app/bin/console.php restore-restrict` に渡す。
照合後に `compose start web` で起動して内部アドレスを確認し、保守端末から手順 4 を実施する。
以降の更新と撤去は復元先の絶対パスを `manage.sh` に指定する。元の領域のデータや退避は変更しない。

## 4. データ可搬性

LGUGの保守が止まっても自治体が記録を取り出せるように、施設・設備・点検・修繕・料金・予算等をCSV等の標準形式でエクスポートし、内部ID/関連ID、項目定義、文字コード、日付・年度、金額・単位を明示する。写真・図面は元ファイルまたは仕様に沿った形式と対応する一覧・IDを提供し、関連を復元できることを目標とする。

バックアップ/復元は同一システムの継続運用、エクスポートは他システムへの移行を目的とし、相互の代替とはしない。詳細形式・対象範囲・Excel互換性は設計で決める。出力は認可・監査・機密情報管理の対象とし、表計算ソフトでのCSV式注入にも配慮する。

## 5. 実機検証

[Issue #4](https://github.com/LGUG-jp/facifolio/issues/4) でIIS用ZIPとLinux用Dockerイメージの最小構成を検証する。閉域での初回導入、IISでのランタイム独立更新、Dockerでのイメージ搬入・コンテナ再作成、アプリ更新・マイグレーション、DBと添付の復元（空の永続ボリュームへの復元含む）、データ持出し、通信遮断下の起動・操作を確認する。予備検証環境（ローカルIIS・WSL2 Docker）と本番相当環境（Windows Server・独立Linux）の結果を区別し、未実施項目を対応済みと扱わない。正式リリース判定は [release.md](release.md) に従う。

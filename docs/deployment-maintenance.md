# 閉域配備・長期保守方針

状態：初期設計方針（IIS・Docker 両配布対応）。具体的なコマンド、対応バージョン、スクリプト、実環境の検証結果は今後追記する。本書は [ADR 0001](adr/0001-technology-stack.md)（提案）および [実装規約・配布構成](implementation-conventions.md) に基づく運用設計の正本であり、導入済み・検証済みを示さない。

## 1. 配備と通信

- Windows Server / IIS 用 ZIP と Linux 用 Docker イメージの両配布方式を初期設計対象とする（Docker を IIS 導入の必須条件にせず、IIS 固有の条件も Docker に課さない）。インターネットへの到達性を要求せず、内部HTTPS・内部認証基盤の要件は区別する。外部CDN、フォント、テレメトリ、外部API、起動時の外部ライセンス確認等に依存しない。
- 開発環境・CI で PHP、HTML、CSS、JavaScript を ZIP と Docker イメージにまとめる。現在の JavaScript はビルド不要で、本番環境では npm install、Composer install、コンパイルを実行しない。
- IIS向けにはIIS/CGI機能、対応PHP公式x64 NTS配布物、必要なVCランタイム・拡張等の別途必要資材を明示し、閉域への持込手順を用意する。Docker向けにはComposeローカルビルド（開発・公開前検証）と固定版イメージ利用を区別し、閉域では保存したイメージアーカイブとCompose設定をハッシュ照合・`docker load` で搬入する。
- 管理者が取得元・版・公開ハッシュ/署名（提供される場合）を確認し、組織の持込・マルウェア検査ルールに従う。アプリ配布物（ZIP・イメージ）にはSHA-256を付与し、持込後に照合する。ハッシュの照合だけで出所の信頼性を保証しない。
- 公開ルートはpublic/のみとし、実行アカウントを最小権限にする。DB・添付・ログは非公開・非実行のローカル永続領域（Dockerではローカル永続ボリューム／マウント）へ分離して必要な書込み権限のみを与え、実設定・秘密ファイルはアプリ実行アカウントから原則読取専用（Dockerでは読取専用マウントを原則）とする。バックアップ領域は通常のアプリ実行権限から分離して保守処理専用とし、コンテナ再作成や配布物更新で実データが失われない構成とする。HTTPS・接続元制限・認可は [SECURITY.md](../SECURITY.md) に従う。

### 公園台帳の導入試験

次の手順は検証用で、対応環境や配布版の決定ではない。
[配布物検査](verification.md#配布物の検査手順)の結果と実機の記録は分ける。

1. 変更のない対象コミットで `node scripts/package.mjs <リポジトリ外の新規出力先>` を実行する。
   使い捨ての Ubuntu 26.04 x86_64 ランナーとローカル Docker Engine、Compose、Git、Node.js、PHP 8.5（CLI・CGI）、Apache、unzip、jq、Gitleaks 8.30.1 を使う。
   CI では既設の Ubuntu パッケージから単一の検証用イメージを作り、保存・再読込する。公式 PHP Apache イメージの採用可否は別途判断する。
   Windows の `--zip-only` は ZIP の展開と組み込みサーバーでの予備検証に限る。
2. 成功した出力の `SHA256SUMS` を信頼できる経路で取得し、搬入前後に `sha256sum -c SHA256SUMS` または `Get-FileHash -Algorithm SHA256` で照合する。
   `manifest.json` のコミット、ファイルごとのハッシュ、イメージのタグとダイジェスト、`runtime.tsv` の依存と権利表示を確認する。失敗途中の出力を使わない。
3. 外部通信を遮断し、内部 HTTPS と接続元制限を用意する。検証用の匿名データだけを扱う。
   `init` が表示する一時認証情報をログや報告に残さない。`--local` はループバックの予備試験以外で使わない。

**IIS**：`facifolio-iis.zip` を新しい場所に展開する。専用アプリケーションプールを作り、サイトの物理パスを `public` に限定する。
事前に別途照合した PHP 8.5 x64 NTS と VC ランタイムを用意し、`*.php` を FastCGI の `php-cgi.exe` に割り当てる。
ハンドラーが使えない場合は配信を止める。CLI と FastCGI の双方で[必須拡張](implementation-conventions.md#22-php-拡張と-https-要件の分離)を確認する。
展開先で `php bin/console.php init D:\FaciFolioData` を実行し、表示された `FACIFOLIO_CONFIG_PATH` を FastCGI と保守用 CLI に設定する。
プールにはアプリと `config` の読取り、`db`・`storage`・`logs` と非公開セッション領域の変更だけを許可する。`php bin/console.php check` で版と接続を確認する。

**Docker**：搬入先の専用ホストで、出力先に移動する。以下の `image` は `manifest.json` にあるタグを使う。
`/srv/facifolio` は空のローカル領域とし、実行ユーザー（既定 UID・GID 33）だけが書き込めるようにする。
閉域での起動にビルド用ファイルは不要。ホストへのポート公開は行わない。
同じ Linux ホストの HTTPS 終端から専用ブリッジ内の `web` のアドレス（8080 番）へ接続する。再作成のたびにアドレスを確認し、接続先に反映する。

```sh
export FACIFOLIO_DATA=/srv/facifolio/data
docker image load -i facifolio-linux.tar
image=$(docker compose -f compose.yml config --images)
docker run --rm --pull=never --network none --log-driver=none -v /srv/facifolio:/state "$image" php /app/bin/console.php init /state/data
docker compose -f compose.yml run --rm --no-deps web php /app/bin/console.php check
docker compose -f compose.yml up -d --no-build --pull never
docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$(docker compose -f compose.yml ps -q web)"
```

`config` は読取専用で、実データのディレクトリは個別にマウントする。
CI の Docker 試験は隔離した使い捨てホスト内で `Secure` 属性を確認し、試験用 HTTP クライアントが Cookie を直接送る。HTTPS 終端やブラウザでの受入を代替しない。

**両方式の照合**：[初期設定と公園登録](development.md)を行い、OS、Web サーバー、PHP と拡張、SQLite の実版を記録する。
IIS のプールを再起動するか `docker compose -f compose.yml up -d --no-build --pull never --force-recreate` でコンテナを再作成する。
再ログインし、公園名で検索して台帳 ID を照合する。外部設定、DB、ログが保持され、HTTP から直接取得できないことを確認する。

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

## 4. データ可搬性

LGUGの保守が止まっても自治体が記録を取り出せるように、施設・設備・点検・修繕・料金・予算等をCSV等の標準形式でエクスポートし、内部ID/関連ID、項目定義、文字コード、日付・年度、金額・単位を明示する。写真・図面は元ファイルまたは仕様に沿った形式と対応する一覧・IDを提供し、関連を復元できることを目標とする。

バックアップ/復元は同一システムの継続運用、エクスポートは他システムへの移行を目的とし、相互の代替とはしない。詳細形式・対象範囲・Excel互換性は設計で決める。出力は認可・監査・機密情報管理の対象とし、表計算ソフトでのCSV式注入にも配慮する。

## 5. 実機検証

[Issue #4](https://github.com/LGUG-jp/facifolio/issues/4) でIIS用ZIPとLinux用Dockerイメージの最小構成を検証する。閉域での初回導入、IISでのランタイム独立更新、Dockerでのイメージ搬入・コンテナ再作成、アプリ更新・マイグレーション、DBと添付の復元（空の永続ボリュームへの復元含む）、データ持出し、通信遮断下の起動・操作を確認する。予備検証環境（ローカルIIS・WSL2 Docker）と本番相当環境（Windows Server・独立Linux）の結果を区別し、未実施項目を対応済みと扱わない。正式リリース判定は [release.md](release.md) に従う。

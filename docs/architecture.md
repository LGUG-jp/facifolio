# アーキテクチャ案

開発に採用した構成と今後の検証範囲を示す。技術方針は [ADR 0001](adr/0001-technology-stack.md)、IIS・Docker の構成は [実装規約・配布構成](implementation-conventions.md) を参照。
業務上の仕様は [要求仕様](requirements.md)、データ構造は [データモデル](data-model.md) を正本とする。

## 全体構成

```text
職員端末（Edge / Chrome）
    │ HTTPS（庁内ネットワーク）
Windows Server / IIS + FastCGI（ZIP配布）
または Linux / Docker（Apache + PHP 単一コンテナ）
    │ public/ のみ公開
    ├─ HTML / CSS / Vanilla JavaScript（ビルドなし）
    └─ PHP（public/index.php → src/http/ → src/）
         ├─ 施設・設備、点検・修繕、料金・予算、添付
         ├─ PDO_SQLITE → ローカルSQLite DB
         └─ 添付ファイル保存領域（非公開）
```

単一サーバー、単一アプリケーションを基本とする。業務モジュールを分けるが、マイクロサービス化、常駐Node.js、外部APIへの依存を前提としない。軽量導入と閉域運用を両立するため、Windows Server / IIS 用 ZIP と Linux 用 Docker イメージの両配布方式を初期設計対象とし、業務コード・DBスキーマ・設定契約を共用する（初期設計対象と実機検証済みの対応環境は区別する）。

## 責務の分離

| 層 | 責務 |
|---|---|
| UI | HTML・CSS・Vanilla JavaScript（ビルドなし、TypeScript は未導入）。画面状態、入力支援、検索、SVG による配置・グラフ。ブラウザから直接 DB を操作しない |
| HTTP 入口 | `public/index.php` から `src/http/` を読み込み、ルーティング、認証・認可呼出し、CSRF 検証、入力検証、レスポンス、統一的なエラー処理を担う |
| 業務 | `src/` 直下のモジュールで施設・設備・点検・修繕・料金・予算・添付の処理と集計を行う。年度・点検率・予算閾値の処理は共通化 |
| 永続化 | PDO とパラメータ化クエリ、読取スナップショット（`readSnapshot(PDO $db, callable $read): mixed`）、書込トランザクション、マイグレーション、参照整合性 |
| 運用 | 環境設定、監査、ログ、バックアップ/復元、配備・更新、エクスポート |

画面と業務処理のインターフェース、APIの粒度・形式は設計で決定する。UI上の検証だけで登録・閲覧の許可を決めない。不要な自作フレームワーク、抽象化、ORMの導入は避け、標準技術で明確に責務を分離する。

## ディレクトリ構成

```text
public/         # 唯一の公開ルート（IIS サイトルート / Apache DocumentRoot）。index.php と assets/ の配信資材のみ
src/            # PHP の業務・永続化処理（src/http/ に HTTP 入口のルーティング、ハンドラ、レスポンス、エラー変換を配置）
templates/      # PHP 画面テンプレート
bin/            # 初期化・移行・保守用 CLI スクリプト
migrations/     # DB スキーマ変更
data-templates/ # 標準テンプレート宣言的データ（JSON 等）
deploy/         # Docker・IIS 向けの配備設定と運用スクリプト
scripts/        # 検査・テスト・配布物作成支援
tests/          # 自動テスト
docs/           # 仕様・設計・運用
prototype/      # 参照実装。配布対象外を基本とする
```

DB、添付、バックアップ、ログ、実設定はpublic外の管理領域（Dockerではローカル永続ボリューム／マウント）に置き、配布ZIP上書きやコンテナ再作成の対象に含めない。具体的な設定注入・配布構成規約は [実装規約・配布構成](implementation-conventions.md)（#20）を参照し、#4で検証する。

## SQLite・添付の方針

- PDO_SQLITEを利用し、各接続で外部キー制約（`foreign_keys = ON`）と `busy_timeout` を設定する。`journal_mode` はDB初期化時・明示的な運用変更時のみ設定し、CLI環境チェック・コンテナ起動時・管理者ヘルスチェック時に期待モードとの整合を確認する（通常リクエストごとの確認は行わない）。短い書込トランザクションと競合時の明確な応答を設計する（#19）。
- ローカルディスク（Docker ではローカル永続領域）を必須とし、SMB 等のネットワーク共有や複数ホストからの直接共有を前提としない。[短時間の比較](https://github.com/LGUG-jp/facifolio/issues/4#issuecomment-8295487241)では WAL への変更や待機延長を必要としなかったため、開発時の既定は `DELETE`、`busy_timeout` は 1,000 ms とする。WAL でも同時書込みは一つに限られる。配布前に実際の SQLite 版で同時利用と復元を確認する。
- マイグレーションは適用履歴を管理する。更新前の整合したバックアップを確保し、スキーマ非互換時は旧コードの差替だけでなく対応するDB・添付・設定の復元手順を用意する。
- 画像・図面は非公開のファイル保存領域に置き、保存キー、元ファイル名、形式・容量、所属等をDBで管理する。ファイルとDBの登録/削除・バックアップの整合性を設計する。添付の安全性は [SECURITY.md](../SECURITY.md) に従う。

## 設計・検証の残事項

- 実際の管理台帳、識別子、点検対象・周期、費用計上、予算変更の手続等
- 利用人数・同時利用、対応Windows Server/Linux(Docker)/PHP/ブラウザ、内部HTTPS・証明書
- [ローカル認証とサーバー側認可](adr/0003-database-isolation-and-authorization.md)の導入先での適合性、権限・所管の境界、監査項目・保存期間
- API/画面遷移、物理DB設計、データ移行、複数契約・設備の識別、添付の容量
- 更新・復元、エクスポート、CIの具体的手順

[基本設計 #2](https://github.com/LGUG-jp/facifolio/issues/2) のうち、開発に採用した範囲は [ADR 0001〜0004](adr/README.md) に示す。
[開発環境での復旧・競合試験](https://github.com/LGUG-jp/facifolio/issues/4#issuecomment-8293364118)と閉域での正式な判定は[ロードマップ](roadmap.md)に従って分ける。

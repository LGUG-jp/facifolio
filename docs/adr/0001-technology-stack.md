# ADR 0001: 閉域運用・継続保守を優先する技術スタック

- 状態：採用（開発方針。正式対応環境は未決）
- 日付：2026-11-26 提案、2027-01-02 採用
- 関連：[Issue #2](https://github.com/LGUG-jp/facifolio/issues/2)、[Issue #4](https://github.com/LGUG-jp/facifolio/issues/4)

## 背景・制約

自治体向けの施設・設備管理システムとして、インターネットから分離されたWindows Server上の運用を主要な前提とする。有志コミュニティでの長期保守、担当者の交代、開発活動が停滞した場合の自治体側の継続運用も重視する。初期対象は公園管理。高性能・新規性そのものより、導入・更新・保守の容易性、少ない依存、データの可搬性、セキュリティ、共同開発のしやすさを優先する。

## 選択肢

| 案 | 利点 | 課題 |
|---|---|---|
| PHP + Vanilla TypeScript + SQLite | Netariumの知見、IIS/FastCGI、独立したPHP更新、標準機能中心の構成 | アプリの設計規律、認証/認可等の安全な実装が必要。PHP配布物に含まれるSQLite等の更新追随は別途確認 |
| Rust + Axum + Vanilla TypeScript + SQLite | 型・メモリ安全性、バイナリ配布、ランタイム導入の削減 | Windowsサービス・配備の追加設計、Cargo間接依存、静的リンクされた依存の修正時に再ビルド・再配布、保守者の学習負担 |
| Rust + Axum + Svelte + TypeScript + SQLite | 上記に加えコンポーネントによる画面状態管理 | Cargoとnpmの双方の依存・ビルド管理、長期保守負担 |
| Node.js + TypeScript + SQLite | 言語の共通化、広いエコシステム | 本番Node.js・npm実行時依存、IISとの接続・常駐運用、更新負担 |

上記は想定構成に対する定性的評価であり、パッケージ数や性能を実測したものではない。Rust等を一般に劣ると判断するものではない。

## 判断と理由

PHP、HTML/CSS、ビルド不要の JavaScript、PDO_SQLITE を使う単一アプリを採用する。
`public/assets/` の JavaScript をブラウザで直接実行できるため、TypeScript からの変換工程は設けない。
[開発環境](../development.md)では PHP 8.5 系を基準とする。

- Windows Server の IIS/FastCGI 用 ZIP と独立 Linux の Docker イメージに同じ業務コードを収める。IIS では PHP を別に管理し、Docker ではランタイムを含むイメージを差し替える。
- 配備先では Node.js、npm、Composer や外部 CDN を必要としない。依存追加時は安全性、ライセンス、更新負担を評価する。依存削減を理由に認証や暗号の標準機能を独自実装に置き換えない。
- SQLite は単一サーバーのローカルディスクに置く。アプリの交換で業務記録を失わないよう、外部設定、DB、非公開の添付ファイルを配布コードから分離し、添付との対応を DB に記録する。

構成は[アーキテクチャ](../architecture.md)、配布物の境界は[実装規約・配布構成](../implementation-conventions.md)に従う。

## トレードオフ・再検討条件

PHP自体や同梱SQLite等にも脆弱性があり、閉域でも手動のセキュリティ更新が必要。アプリ固有の脆弱性はLGUGまたは利用者側の修正を要する。標準機能を使っても安全性は自動的に保証されない。複数サーバー・高頻度同時書込み・SQLiteで許容できない競合、閉域への配備不能、標準機能で安全に実装できない要件が判明した場合は、Issueと後継ADRで再検討する。

## 検証・残事項

[初回導入の記録](https://github.com/LGUG-jp/facifolio/issues/40#issuecomment-8293353029)と[復旧・再送の予備検証](https://github.com/LGUG-jp/facifolio/issues/4#issuecomment-8293364118)では、Windows 11 の IIS と WSL2 の Docker で台帳の永続化、図面再送時の重複防止、復元後の旧セッション拒否を確認した。
模擬更新や派生イメージによる移行失敗試験は、実リリース間の更新や IIS の PHP 独立更新を保証しない。
[初期の配布物検査](https://github.com/LGUG-jp/facifolio/pull/45)や開発用の試験で未修正の依存を含むイメージは配布に使えない。

配布・実証前には[閉域配備・保守方針 第 5 節](../deployment-maintenance.md)に従い、同一版を閉域の両実機で確認する。
外部取得なしの導入、正式な負荷測定、更新と失敗時の旧版・DB・添付・設定の復元、データ持出し、依存の安全性と保守責任を含め、未確認事項を残した構成を正式対応としない。

## 公式資料

- [PHP Supported Versions](https://www.php.net/supported-versions.php)
- [PHP Windows/IIS](https://www.php.net/manual/en/install.windows.iis.php)
- [PHP PDO_SQLITE](https://www.php.net/manual/en/ref.pdo-sqlite.php)
- [SQLite WAL](https://www.sqlite.org/wal.html)

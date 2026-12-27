# ADR 0001: 閉域運用・継続保守を優先する技術スタック

- 状態：提案（PRレビューで方針合意、実環境検証で適合性を確認）
- 日付：2026-11-26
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

## 判断（採用推奨）

PHP + HTML/CSS + Vanilla TypeScript（生成JavaScript）+ SQLiteを基本とするモジュラーモノリス。Windows Server/IIS/FastCGIを第一の配備先とし、PHP公式のWindows x64 NTS配布物・PDO_SQLITEを基本候補とする。PHPの基準バージョンは8.5系を候補とし、採用時点の公式サポート・OS互換性・必要な拡張・実機検証を踏まえて確定する。サポート中の複数系列への互換性を検討し、未検証系列を対応済みとしない。

- 大規模PHP/JSフレームワーク、Composer実行時依存、フロントエンド実行時パッケージ、外部CDNを原則採用しない。必要な例外は安全性・ライセンス・更新負担を評価して合意する。認証・暗号を独自実装して依存を減らさない。
- Node.js・TypeScript等は開発・ビルド時に限り、本番ではビルド済みZIPを展開する。IIS・PHP等は別途管理する。
- SQLiteは単一アプリケーションサーバーのローカルディスクで利用し、写真・図面は非公開ファイル領域に置きDBで関連を管理する。書込競合・バックアップ方式を検証する。
- アプリ、環境設定、DB・添付のライフサイクルを分離する。PHP/SQLite等の構成情報を把握し、互換範囲内でランタイムとアプリを独立更新できることを目指す。

詳細な設計・運用要件は [アーキテクチャ案](../architecture.md)、[閉域配備・保守方針](../deployment-maintenance.md) を参照する。Netariumの知見は再利用するが、既存コードの無条件なコピーを前提としない。

## トレードオフ・再検討条件

PHP自体や同梱SQLite等にも脆弱性があり、閉域でも手動のセキュリティ更新が必要。アプリ固有の脆弱性はLGUGまたは利用者側の修正を要する。標準機能を使っても安全性は自動的に保証されない。複数サーバー・高頻度同時書込み・SQLiteで許容できない競合、閉域への配備不能、標準機能で安全に実装できない要件が判明した場合は、Issueと後継ADRで再検討する。

## 検証・残事項

Issue #2で業務ルール、認証・権限、実装計画、対応環境を整理する。Issue #4で閉域IISへの導入、ランタイム独立更新、アプリ更新、DB/添付の復元、データ持出しを検証する。実環境での適合性は未確認。正式な対応バージョンや本番利用可否は検証結果に基づき別途判断する。

[配布物の予備検証](https://github.com/LGUG-jp/facifolio/pull/45)では同一版の ZIP と Apache・PHP イメージで台帳の永続化を確認した。現行の画面はビルド不要の JavaScript を使う。検証イメージには修正が必要な依存があり、配布には使えない。閉域の IIS と独立 Linux での導入・更新・復元を確認するまでは両方式とも採用を保留する。

## 公式資料

- [PHP Supported Versions](https://www.php.net/supported-versions.php)
- [PHP Windows/IIS](https://www.php.net/manual/en/install.windows.iis.php)
- [PHP PDO_SQLITE](https://www.php.net/manual/en/ref.pdo-sqlite.php)
- [SQLite WAL](https://www.sqlite.org/wal.html)

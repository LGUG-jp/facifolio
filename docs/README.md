# ドキュメント一覧・正本

各文書の責務を以下に定める。同じルールを別文書で再定義せず、必要な箇所から正本を参照する。個別仕様に矛盾があれば、実装で勝手に解決せずIssueで整理し、該当する正本を更新する。

| 管理対象 | 正本・参照先 |
|---|---|
| プロジェクト概要・現在地 | [README.md](../README.md) |
| 要求・業務ルール・受入条件 | [requirements.md](requirements.md) |
| アーキテクチャ・技術構成 | [architecture.md](architecture.md) |
| 実装規約・IIS/Docker 配布構成 | [implementation-conventions.md](implementation-conventions.md) |
| 閉域配備・依存管理・長期保守 | [deployment-maintenance.md](deployment-maintenance.md) |
| 論理データ構造・関連 | [data-model.md](data-model.md) |
| DB 分離・認証・認可 | [認証・認可基本設計](authentication-authorization.md)（付属：[権限割当・アカウント運用・監査の詳細設計案](authentication-authorization/operations.md)、[最小技術検証条件](authentication-authorization/validation-scenarios.md)） |
| パラメータ・設定・履歴保全設計 | [parameter-design.md](parameter-design.md)（付属：[標準テンプレート](parameter-design/standard-templates.md)、[机上検証](parameter-design/validation-scenarios.md)） |
| 同時編集・競合制御・性能検証 | [concurrency-and-reliability.md](concurrency-and-reliability.md) |
| 画面・UI・デザイン | [ui-design.md](ui-design.md)、[共通デザインシステム](design-system/tokens-and-components.md)、[A5 見本帳 v2 の開き方](../prototype/README.md#デザインシステム見本帳-v2) |
| 共通 UI の刷新・移行 | [段階別の移行と受入](design-system/migration.md)、[設計判断](adr/0005-shared-layout-and-themes.md) |
| 開発の段階・優先順位 | [roadmap.md](roadmap.md) |
| 開発環境・検証・レビュー方法 | [development.md](development.md)（付属：[検証計画案](verification.md)） |
| 維持すべき品質条件 | [quality-invariants.md](quality-invariants.md) |
| Git/GitHub・並行作業・権限 | [repository-rules.md](repository-rules.md) |
| AIに委任する作業 | [AGENTS.md](../AGENTS.md) |
| Contribution・提供権限 | [CONTRIBUTING.md](../CONTRIBUTING.md) |
| 本体ライセンス | [LICENSE](../LICENSE) |
| 第三者資材・ライセンス通知 | [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md) |
| セキュリティ・脆弱性報告 | [SECURITY.md](../SECURITY.md) |
| リリース・公開・バージョン | [release.md](release.md) |
| 個別の設計判断 | [ADR](adr/README.md) |
| 変更履歴 | [CHANGELOG.md](../CHANGELOG.md) |
| 確定見本 v4.5・見本帳 v2 | [開き方と確認範囲](../prototype/README.md) |

## 変更時の扱い

要求、データ構造、セキュリティ、公開方式などの重要な変更は、Issueで理由・影響・受入条件を整理する。技術・設計上の判断はADRに残し、確定した内容を各正本に反映する。ADRは判断の経緯を保持し、現行仕様の代替とはしない。

技術方針案はADRとアーキテクチャ案に記録する。方針合意・検証後に実行環境・具体的なCI手順を確定する。実装と実証の進捗に合わせて配備、更新、バックアップ・復元、管理者・利用者向けガイドを整備する。未確定・未実装の事項を完成済みとして記載しない。

# FaciFolio（ファシフォリオ）

**施設の情報を、ひとつに。**

自治体向け公共施設・設備管理システム。Facility + Folio に由来する名称です。

> [!WARNING]
> **開発初期段階（正式リリース前）**
>
> [開発ガイド](docs/development.md#現在の起動方法)の手順で初期設定を行い、公園を登録・検索できます。架空データだけを使用してください。実業務での利用や配備の可否は未確認です。

## 目的

施設・設備の台帳から、点検、作業日誌、修繕、光熱費、予算、写真・図面をたどれるようにし、維持管理と業務引継ぎを支援します。
公園管理と施設管理の両方を初期設計に含め、まず公園管理の業務を優先します。

LGUG — Local Government Underground の共同開発プロジェクトです。

## 現在の状態

PHP + HTML/CSS + Vanilla JavaScript + SQLite を[開発に採用](docs/adr/0001-technology-stack.md)し、Windows Server/IIS 用 ZIP と Linux 用 Docker イメージを作成しています。正式な対応環境は[配布前の閉域試験](https://github.com/LGUG-jp/facifolio/issues/305)で判定します。

- [導入・更新・アンインストールの試験手順](docs/deployment-maintenance.md#公園台帳の導入試験)：IIS 用 ZIP は PowerShell、Linux 用イメージは Docker Compose で管理します。
- [本体の起動方法](docs/development.md#現在の起動方法)：現行 UI の仕様は [UI 設計](docs/ui-design.md) と [共通デザインシステム](docs/design-system/tokens-and-components.md)、本体の CSS・JavaScript は `public/assets/` を参照してください。
- [確定見本 v4.5](prototype/design-system/facifolio-v4.5.html) と [見本帳 v2](prototype/design-system/catalog.html)：本体を起動せずに配置・操作と部品の状態を確認できます（[開き方](prototype/README.md)）。
- [要求仕様](docs/requirements.md)
- [開発ロードマップ](docs/roadmap.md)
- [ドキュメント一覧・正本](docs/README.md)：設計、開発、品質、運用、公開の参照先

## 共同開発

自治体の現場課題・業務要件の共有、不具合報告、改善提案、実装、検証、ドキュメント改善を歓迎します。実業務データや非公開資料を含めず、架空の事例で共有してください。

[共同開発ガイド](CONTRIBUTING.md)、[リポジトリ運用](docs/repository-rules.md)、[AIエージェント向け指示](AGENTS.md)を参照してください。脆弱性の報告や実データの取り扱いは[セキュリティポリシー](SECURITY.md)に従ってください。

## ライセンス

FaciFolio本体は [MIT License](LICENSE) の下で提供します。著作権表示は LGUG - Local Government Underground contributors とし、個々の権利の帰属は変更しません。

Contribution の提供権限・AI生成物・第三者素材の扱いは [CONTRIBUTING.md](CONTRIBUTING.md)、同梱する第三者素材の通知は [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) を参照してください。リポジトリの公開や MIT License の採用は、正式リリースや本番利用の承認を意味しません。

# FaciFolio（ファシフォリオ）

**施設の情報を、ひとつに。**

自治体向け公共施設・設備管理システム。Facility + Folio に由来する名称です。

> [!WARNING]
> **開発初期段階（正式リリース前）**
>
> 現在は要求整理・設計・試作を進めており、開発過程を公開しています。仕様・画面・技術構成は今後変更される可能性があります。本番アプリケーションは未実装で、実業務での利用は想定していません。実業務データを入力しないでください。

## 目的

施設台帳、設備台帳、点検・修繕履歴、水道・電気料金、予算、写真・図面を一元管理し、維持管理と業務引継ぎを支援します。最初の対象は都市公園・児童遊園・農村公園です。将来的な公共施設への展開を考慮しますが、初期開発では公園管理の課題解決を優先します。

LGUG — Local Government Underground の共同開発プロジェクトです。

## 現在の状態

閉域Windows Server/IISでの導入・長期保守を優先し、PHP + HTML/CSS + Vanilla TypeScript + SQLiteを基本とする[技術方針案](docs/adr/0001-technology-stack.md)を検討しています。対応環境は実機検証後に確定します。

- [モックアップ v0.3](prototype/park-management-mockup-v3.html)：ダウンロードして Edge / Chrome で開く単一 HTML。架空データ、ブラウザ内保存、サーバー不要。画面・操作の参考資料であり、本番実装ではありません。
- [要求仕様](docs/requirements.md)
- [開発ロードマップ](docs/roadmap.md)
- [ドキュメント一覧・正本](docs/README.md)：設計、開発、品質、運用、公開の参照先

## 共同開発

自治体の現場課題・業務要件の共有、不具合報告、改善提案、実装、検証、ドキュメント改善を歓迎します。実業務データや非公開資料を含めず、架空の事例で共有してください。

[共同開発ガイド](CONTRIBUTING.md)、[リポジトリ運用](docs/repository-rules.md)、[AIエージェント向け指示](AGENTS.md)を参照してください。脆弱性の報告や実データの取り扱いは[セキュリティポリシー](SECURITY.md)に従ってください。

## ライセンス

FaciFolio本体は [MIT License](LICENSE) の下で提供します。著作権表示は LGUG - Local Government Underground contributors とし、個々の権利の帰属は変更しません。

Contribution の提供権限・AI生成物・第三者素材の扱いは [CONTRIBUTING.md](CONTRIBUTING.md)、同梱する第三者素材の通知は [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) を参照してください。リポジトリの公開や MIT License の採用は、正式リリースや本番利用の承認を意味しません。

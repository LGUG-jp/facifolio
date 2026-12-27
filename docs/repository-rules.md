# リポジトリ運用ルール

本書はGit/GitHub、ブランチ、レビュー、並行作業、権限に関する正本。開発・検証は [開発ガイド](development.md)、Contributionと権利関係は [CONTRIBUTING.md](../CONTRIBUTING.md)、公開・版管理は [リリース方針](release.md) を参照する。

## リポジトリ・作業管理

- 所有者：LGUG-jp、リポジトリ：facifolio、既定ブランチ：main、公開範囲：Public。文書はリポジトリ内で管理し、Wikiは原則使用しない。
- 不具合、機能追加、リファクタリング、運用変更は原則Issueを起点とする。誤字修正等の軽微な変更は、単独Issueを必須とせずPRに目的と確認結果を記載すればよい。
- Issueは該当テンプレートを用い、背景・目的・対象範囲・対象外・受入条件・確認方法を必要に応じて記載する。形式的な記入は求めない。
- **1 Issue は単独で受け入れられる成果物 1 つ**とする。機能なら「公園を登録し、再起動後に検索できる」のように、操作と結果で区切る。画面、API、DB、テストを工程別に分けない。1〜3 PR を目安に、独立して確認できる成果が複数あれば分ける。
- 親 Issue には順序、依存先、未決事項と子 Issue へのリンクを残す。直近の仕事から起票し、将来の機能を一括で細分化しない。1 PR に独立した複数の Issue をまとめない。
- 設計 Issue は設計の受入で閉じる。実装、実機確認、正式採用が別の成果なら、残る条件と確認時期を引継ぎ先の Issue に記し、相互にリンクする。必要な受入条件を満たさないまま、名称変更や分割だけで完了にしない。
- 実装 Issue は動作と必須検証の結果を確認して閉じる。担当課の事前判断や回答を開発・完了の条件にしない。操作後の改善は、受入条件の未達と区別する。重要な設計判断は [ADR](adr/README.md) に残す。

## ブランチとコミット

最新のmainを基点に作業ブランチを作る。Issueを起点にする場合は、番号と短い変更名を含める。

- `feature/<issue-number>-<short-name>`
- `fix/<issue-number>-<short-name>`
- `docs/<issue-number>-<short-name>`
- `refactor/<issue-number>-<short-name>`
- `chore/<issue-number>-<short-name>`

軽微な文書変更など単独Issueを要しない作業では `docs/<short-name>` 等を用いる。コミットメッセージの説明部分は日本語で、変更内容が分かるよう簡潔に記載する。feat:、fix:、docs:、refactor:、chore: 等の種別プレフィックスは任意。テキストのUTF-8/LFは .gitattributes と .editorconfig を基本とする。

## PRとレビュー

単独開発等で役割を兼務しても、必須条件、必要な判断根拠の記録、成果物の最終確認責任を省略しない。マージ・公開・例外承認等の最終受入判断は人が行う。

- mainへ直接pushせず、作業ブランチからPRを作成する。共有履歴の強制書換え、force push、main削除を行わない。
- 関連Issueが継続する場合は Refs #番号、PRのマージで完了する場合は Closes #番号 を使用する。
- [変更の影響度](development.md#変更の影響度)に応じて確認する。Tier 1・2 は本人レビューを認める。Tier 3 は作成者の確認に加え、独立した人または新規コンテキストの AI が対象版、受入条件、差分と検証根拠を読み取り専用で確認する。独立レビューを実施できない場合はマージを保留する。
- 指摘の根拠は対象版の仕様・コード・テスト等と照合し、確定した問題と未確認の懸念を区別する。AIの自己申告だけを品質保証としない。重大度に応じて対応する。
  - **マージ阻止**：重大なセキュリティ問題、データ損失、主要機能の破壊等は未解決のままマージしない。
  - **要修正**：原則修正。先送りは根拠・残存リスクを記録し、必須条件に反しないことを確認して責任者が承認する。
  - **改善提案**：原則マージ条件とせず、必要に応じ別Issueで管理する。
- マージ対象に対して有効なレビュー・検証結果と必須条件の充足を確認して責任者が受け入れる。レビュー後の変更が前提や結論に影響する場合は該当範囲を再確認する。詳細な計画書や別帳票は毎回作らない。
- 必要なレビュー観点は一つのレビューに統合できる。独立レビューと専門レビューの別工程・別エージェント化を一律に求めない。必要な修正と再確認が完了したら終了し、任意の改善提案や影響のない変更を理由に追加レビューを繰り返さない。
- Squash mergeを原則とする。マージ後の作業ブランチは自動削除を推奨する。リリース・公開・デプロイは別途承認を得る。

## 並行作業

並行タスクは原則別ブランチまたは別worktreeを使い、担当範囲を着手前に共有する。データモデル、共通機能等の変更競合を早期に調整し、他者の変更を上書きしない。並行作業のためだけに同じ目的のIssueを細分化する必要はない。

## 権限とレビュー担当

管理者権限は設定担当の最小人数に限定し、開発者には必要な範囲のWrite権限を付与する。外部協力者の追加は承認を得て対象範囲・期間を確認し、異動・退職・担当終了等で権限を見直す。

CODEOWNERSは実際のアカウント・チーム・責任範囲が確定してから設定する。仮の名前を置かない。設定時は認証、DB、添付、バックアップ、配備・公開等の重要領域を考慮する。

## 機密情報と誤登録

[SECURITY.md](../SECURITY.md) の情報管理方針に従う。実業務データ、非公開図面・写真、DB、バックアップ、ログ、環境固有設定、認証情報等をGitへ追加しない。コミット前に git status と差分を確認し、.gitignore のみに依存しない。

誤って機密情報をpushした場合、次のコミットで削除するだけでは不十分。直ちに管理者へ非公開で連絡し、拡散を抑え、必要に応じ認証情報の失効・ローテーション、影響調査、履歴からの除去、組織のインシデント対応を行う。履歴改変は管理者が関係者と調整し、明示的に承認した場合に限る。

## GitHub管理者向け設定チェックリスト

公開移行後の推奨設定を以下に示す。この文書は管理画面の設定値や検証結果を保証しない。管理者が実際の設定値を確認し、必要な変更を行う。

| 設定場所 | 推奨値 |
|---|---|
| About / Description | 自治体向け公共施設・設備管理システム。施設台帳、点検・修繕、光熱費、予算、写真・図面を一元管理。 |
| Topics | municipal, local-government, facility-management, asset-management, park-management, civic-tech, lgug |
| Settings / General | Issues 有効、Wiki 原則無効、Discussions は必要に応じて |
| Pull Requests | Allow squash merging のみ有効、merge commit・rebase 無効 |
| Pull Requests | Automatically delete head branches 有効、auto-merge 当初無効 |
| Default branch | main |
| Rules / Rulesets または Branches | 対応プランの場合、mainへのPR必須・会話解決必須、force push・削除禁止。承認レビュー数は必須にしない。必要なCI導入後にステータスチェックを必須化 |
| Actions / General | Workflow permissions は read-only を基本、ActionsによるPR作成・承認は原則無効、必要なActionのみ許可、外部コントリビューターのワークフロー実行は承認を要求 |
| Access / Collaborators and teams | 最小権限。追加・変更は別途承認 |
| Security | Dependency graph、Dependabot alerts/security updates、Secret scanning、Push protection、Private vulnerability reportingを利用可能な範囲で有効化。Code scanningは本実装に合わせて導入 |
| Pages | 当初無効。モックの公開は別途判断 |

[General settings](https://github.com/LGUG-jp/facifolio/settings) / [Rulesets](https://github.com/LGUG-jp/facifolio/settings/rules) / [Actions settings](https://github.com/LGUG-jp/facifolio/settings/actions)

公開移行に伴い、過去のコミット履歴・Issue・PR・Actionsログ等の公開範囲と機密情報の混入を確認する。公開前の検査結果が確認できない場合の扱いは [リリース方針](release.md) に従う。ローカルの旧origin URLは `git remote set-url origin https://github.com/LGUG-jp/facifolio.git` 等で利用中の認証方式に合わせて更新し、`git remote -v` で確認する。

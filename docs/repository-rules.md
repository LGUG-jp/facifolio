# リポジトリ運用と初期設定

## 開発ルール

- main はレビュー済みの状態を維持する。最新mainから feature/<issue>-<name>、fix/<issue>-<name>、docs/<name> 等のブランチを作成する。
- Issue で目的、対象範囲、受入条件を共有し、1 PR に関連する変更をまとめる。並行作業は担当範囲を明確にし、同じファイルやデータモデルの競合を避ける。
- Squash merge を原則とする。PRの変更・検証結果・未確認事項を記載し、レビューで確認する。マージ前に必要なチェックを通過させる。
- main への直接push、force push、履歴改変を避ける。マージ後は不要な作業ブランチを削除する。リリース・デプロイは別途承認する。
- 共有文書は日本語を基本とし、コミットメッセージは変更が分かる短い表現とする。バージョン付与・CHANGELOGはリリース開始後にSemVerを基本に運用する案。

## GitHub管理者向け設定チェックリスト

2026-11-26 の初期確認：private、main、MIT Licenseあり。Squash/Merge commit/Rebase の3方式有効、auto-merge無効、mainの保護なし。Rulesetsの取得は現在のプランの制約で403、branch protectionの詳細取得は接続権限により403。以下は推奨設定であり、管理画面への反映は未実施。公開範囲は変更しない。

| 設定場所 | 推奨値 |
|---|---|
| About / Description | 自治体向け公共施設・設備管理システム。施設台帳、点検・修繕、光熱費、予算、写真・図面を一元管理。 |
| Topics | municipal, facility-management, asset-management, civic-tech |
| Settings / General | Issues 有効、Wiki は原則無効（docsで管理）、Discussions は必要に応じて |
| Pull Requests | Allow squash merging のみ有効、merge commit・rebase 無効 |
| Pull Requests | Automatically delete head branches 有効、auto-merge は当初無効 |
| Default branch | main |
| Rules / Rulesets または Branches | プランが対応する場合、mainへのPR必須・レビュー1件（単独開発時は体制確認）、会話解決必須、force push・削除禁止、CI追加後に必須チェック設定 |
| Actions / General | Workflow permissions は read-only を基本、ActionsによるPR作成・承認は原則無効、必要なActionのみ許可 |
| Access / Collaborators and teams | 必要最小限の権限。メンバーやチームの追加は別途承認 |
| Security | 利用可能な依存関係・脆弱性・シークレット検出機能を有効化。プラン制限を確認 |
| Pages | 当初無効。モックの公開は別途判断 |

[General settings](https://github.com/LGUG-jp/facifolio-dev/settings) / [Rulesets](https://github.com/LGUG-jp/facifolio-dev/settings/rules) / [Actions settings](https://github.com/LGUG-jp/facifolio-dev/settings/actions)

プランの制約がある場合は、無理に公開化せず、PRベースのルールを運用で徹底する。管理設定を変更したら実際の値と日付を本書へ反映する。

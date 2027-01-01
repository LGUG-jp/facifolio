# Architecture Decision Records

重要な技術・設計判断を記録する。未決定事項を確定済みと扱わない。

ファイル名: NNNN-short-title.md（連番）。

記録項目: 状態（提案/採用/却下/廃止）、日付、背景、制約、選択肢、判断、理由、影響・トレードオフ、関連Issue。変更時は旧ADRを残し、後継ADRを参照する。

## 記録一覧

- [0001: 閉域運用・継続保守を優先する技術スタック](0001-technology-stack.md)（提案）
- [0002: パラメータ設計・設定管理と履歴保全方式](0002-parameter-and-history-preservation.md)（提案）
- [0003: 自治体内の DB 分離方式と管理範囲に基づく認可](0003-database-isolation-and-authorization.md)（提案）
- [0004: 公園管理・施設管理の業務領域境界と共通データモデル](0004-domain-boundaries-and-common-data-model.md)（提案）
- [0005: 共通レイアウトと配色テーマの分離](0005-shared-layout-and-themes.md)（採用・視覚と操作の設計）
- [0006: 年度予算の補正と実績の帰属](0006-annual-budget.md)（提案）
- [0007: 工事・委託の対象年度と支払実績](0007-contract-accounting.md)（採用・後続機能の設計）

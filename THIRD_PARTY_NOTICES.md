# Third-Party Notices

本書は、FaciFolioに同梱・再配布する第三者のソフトウェア、データ、画像、アイコン、フォント、ドキュメントその他の素材について、権利表示と配布条件を管理する台帳です。FaciFolio本体のライセンスは [LICENSE](LICENSE)、Contribution の提供権限は [CONTRIBUTING.md](CONTRIBUTING.md) を参照してください。

## 現在の登録状況

IIS 用 ZIP にはサーバーや PHP を同梱しません。各導入先が JPEG・PNG 対応の GD 拡張を含む PHP とサーバーを別途用意します。
公園管理モックアップ v0.7 は、図面・生成物を含めて MIT License で提供でき、追加の権利表示が不要であることを提供者に確認しています。
デザイン確定見本 v4.5 は架空データを使用し、素材・生成物を含めて MIT License で再配布でき、追加の権利表示が不要であることを提供者に確認しています。

### パスワード設定時の照合データ（PWDB）

初回設定、本人変更、再設定で頻出値を拒否するため、IIS 用 ZIP と Docker 用のアプリに `src/password-blocklist.sha256` を含めます。
ネットワークを使わずに照合し、利用者のパスワードや認証用ハッシュをこのファイルに追加しません。

- 原配布元は [PWDB の 100 万件版](https://github.com/ignis-sec/Pwdb-Public/blob/9b53917431ed5cd57cd6cbec8c3a19cf9a5cd8dd/wordlists/ignis-1M.txt)（[MIT](https://github.com/ignis-sec/Pwdb-Public/blob/9b53917431ed5cd57cd6cbec8c3a19cf9a5cd8dd/LICENSE)）です。
- [SecLists の再配布版](https://github.com/danielmiessler/SecLists/blob/3a5f62f0e18a1b8a36b25399aff0077f3706e5af/Passwords/Common-Credentials/Pwdb_top-1000000.txt)（[MIT](https://github.com/danielmiessler/SecLists/blob/3a5f62f0e18a1b8a36b25399aff0077f3706e5af/LICENSE)）と同じ原本を使います。原本の SHA-256 は `e9a88f67aafe65496682dc374559ee714e978bee50314767494c3e37a18c9fc8` です。
- 加工時は原本の行順を保ち、行末を除いて UTF-8 で 15 文字以上、72 バイト以内、NUL を含まない値を選びます。ASCII の英大文字を小文字にした値の SHA-256 を重複なく先頭から 3,000 件採用しました（第 660,563 行まで）。小文字の 16 進表記で昇順に並べ、各行を LF で終えます。
- 過去の公表資料を使った補助的な検査です。最新の漏えいや日本語の使用頻度を網羅しません。両配布元の MIT 表示は、元の各値に関する第三者の権利や個人情報の不存在を保証しません。元の値は同梱せず、照合値も匿名性を保証しません。
- 保守担当者は更新時に出典・利用条件と抽出範囲を再確認し、照合データ、アプリの整合性検査値、本書を同じ版で更新します。再配布時は次の著作権表示と許諾文を保持してください。

```text
MIT License

Copyright (c) 2020 Ata Hakçıl

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```

```text
MIT License

Copyright (c) 2018 Daniel Miessler

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```

### 非公開の Docker 導入試験

[Ubuntu 26.04 のパッケージ](https://packages.ubuntu.com/)から、ランナーに導入済みの Apache HTTP Server、PHP CLI・CGI と拡張、SQLite を含む共有ライブラリ、タイムゾーン情報を無改変で抽出します。
添付画像の検証・縮小には PHP の GD 拡張（`php8.5-gd`）を使います。GD と画像処理に必要な共有ライブラリも、次の一覧と権利表示の対象です。
アプリ側の設定は別途作成します。採用版の固定や第三者への再配布は行いません。

- 同梱物の正確な名称、版、ソースパッケージ、原本と配置先、直接・間接の区分、SHA-256 は、生成したイメージ内の `/usr/share/facifolio/runtime.tsv` と同時に出力する `runtime.tsv` を参照してください。
- 各行の `license` 列が指す `/usr/share/doc/<パッケージ>/copyright` に、配布元の著作権・ライセンス表示を原文で保持します。そこから参照する `/usr/share/common-licenses/` も同梱します。
- 再配布を検討する際は、一覧にある各版の通知、原典、改変条件、対応するソースの提供義務を個別に確認します。この検証用イメージは配布対象外です。

## 登録・更新のルール

- 依存関係・素材を導入するPRで、名称、バージョンまたはコミット、原配布元、ライセンス、著作権表示、利用・配布条件、改変の有無を確認します。
- 配布物に同梱するものは、直接・間接依存を含め実際の配布範囲と各ライセンスの要求を確認し、必要なライセンス本文・NOTICE・著作権表示を保持します。開発時のみの依存やOS側の資材も利用条件を確認し、必要な場合に記録します。
- 出典不明、提供権限不明、条件不適合の資材は採用・配布を保留します。
- 依存の更新・削除・配布形態の変更時に記録を見直し、リリース前に実際の配布物と照合します。
- AI生成物を一律に第三者OSSとみなすものではありませんが、生成元の利用条件・出典・権利関係に注意し、第三者資材が含まれる場合は記録します。

## 第三者素材の記録形式

| 項目 | 記載内容 |
|---|---|
| 名称・バージョン | パッケージ名、素材名、バージョンまたは参照コミット |
| 出典 | 原配布元と取得先URL |
| 対象 | 同梱ファイル、配布物、利用箇所 |
| 著作権表示 | 原文の著作権表示 |
| ライセンス | SPDX識別子（該当する場合）、原ライセンスURL |
| 条件・変更 | 再配布条件、必要なNOTICE、改変・留保事項 |
| ライセンス本文 | 本書または同梱ライセンスファイルへの参照 |

必要なライセンス本文等は原文で保持し、単に名称・リンクを記載しただけで必要な通知を満たしたものとは扱いません。

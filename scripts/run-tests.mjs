import { writeSync } from 'node:fs'
import { basename } from 'node:path'
import { run } from 'node:test'
import { fileURLToPath } from 'node:url'

// 空ファイルでも Node.js はファイル自体を 1 件の成功として報告することがある。
// 必須のテスト群と最低件数を、検出結果とは独立に管理する。
const required = new Map([
  ['check.test.mjs', 19],
  ['ci-scope.test.mjs', 7],
  ['check-secrets.test.mjs', 8],
  ['run-tests.test.mjs', 12],
].map(([name, minimum]) => [fileURLToPath(new URL(name, import.meta.url)), minimum]))
const files = [...required.keys()]
const passed = new Map()
let summary

// テスト内で process.exit(0) した場合も、集計が終わらなければ失敗とする。
process.on('exit', () => {
  if (!summary) {
    writeSync(2, '必須テストの集計が完了していません\n')
    process.exitCode = 1
  }
})

for await (const { type, data } of run({ files, isolation: 'none' })) {
  if (type === 'test:summary' && !data.file) summary = data
  if (type !== 'test:pass' && type !== 'test:fail') continue
  // グループ単位の skip / todo は Node.js の集計件数に含まれない。
  if (type === 'test:fail' || data.skip || data.todo) {
    const reason = data.skip ? 'スキップ' : data.todo ? '未実装' : '失敗または取消'
    writeSync(2, `${reason}: ${data.name}（${data.file}:${data.line}）\n`)
    process.exitCode = 1
  } else if (data.details.type === 'test') {
    passed.set(data.file, (passed.get(data.file) ?? 0) + 1)
  }
}

for (const [file, minimum] of required) {
  const count = passed.get(file) ?? 0
  writeSync(1, `${basename(file)} 成功 ${count} 件（必須 ${minimum} 件以上）\n`)
  if (count < minimum) process.exitCode = 1
}

if (summary) {
  const { tests, passed, failed, cancelled, skipped, todo } = summary.counts
  writeSync(1, `全 ${tests} 件、成功 ${passed}、失敗 ${failed}、取消 ${cancelled}、スキップ ${skipped}、未実装 ${todo}\n`)
  if (!summary.success || !tests || passed !== tests || failed || cancelled || skipped || todo) {
    process.exitCode = 1
  }
}

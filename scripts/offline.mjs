import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { createReadStream, readdirSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

export async function digest(file) {
  const hash = createHash('sha256')
  for await (const data of createReadStream(file)) hash.update(data)
  return hash.digest('hex')
}

// Windows CI の ZIP 単体試験でも、実際の搬入時と同じ一覧を使う。
export async function checkBundle(out, platform, env = process.env) {
  const hashes = []
  for (const file of readdirSync(out).sort()) hashes.push(`${await digest(join(out, file))}  ${file}`)
  writeFileSync(join(out, 'SHA256SUMS'), hashes.join('\n') + '\n')
  if (platform) {
    const test = `manage-${platform}`
    const result = execFileSync(process.execPath, [`tests/${test}.mjs`, out], {
      env, encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'],
    }).trim()
    assert.equal(result, `${test}: 1 件検証`, '保守操作の検証が完了していません')
    console.log(result)
  }
  console.log(hashes.join('\n'))
}

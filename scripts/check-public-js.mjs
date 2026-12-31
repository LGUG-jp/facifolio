import { execFileSync } from 'node:child_process'
import { readdirSync } from 'node:fs'
import { join } from 'node:path'

export function checkPublicJs(root) {
  const assets = join(root, 'public', 'assets')
  let count = 0
  for (const entry of readdirSync(assets, { recursive: true, withFileTypes: true })) {
    if (!entry.isFile() || !entry.name.endsWith('.js')) continue
    execFileSync(process.execPath, ['--check', join(entry.parentPath, entry.name)], { stdio: 'pipe' })
    count++
  }
  if (!count) throw Error(`${assets} に検査対象の JavaScript がありません`)
  return count
}

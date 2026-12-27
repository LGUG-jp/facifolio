import { createHash } from 'node:crypto'
import { createReadStream, readdirSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

export async function digest(file) {
  const hash = createHash('sha256')
  for await (const data of createReadStream(file)) hash.update(data)
  return hash.digest('hex')
}

export async function writeChecksums(out) {
  const hashes = []
  for (const file of readdirSync(out).sort()) hashes.push(`${await digest(join(out, file))}  ${file}`)
  writeFileSync(join(out, 'SHA256SUMS'), hashes.join('\n') + '\n')
  return hashes
}

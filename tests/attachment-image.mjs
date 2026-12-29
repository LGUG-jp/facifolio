// 末尾にごみを足さず、JPEG のコメント区間だけで指定サイズにする。
export function sizedJpeg(bytes, size) {
  const result = Buffer.alloc(size, 32)
  const padding = size - bytes.length
  bytes.copy(result, 0, 0, 2)
  for (let offset = 2; offset < padding + 2;) {
    const left = padding + 2 - offset
    const length = left > 65537 ? 65533 : left
    result.writeUInt16BE(0xfffe, offset)
    result.writeUInt16BE(length - 2, offset + 2)
    offset += length
  }
  bytes.copy(result, padding + 2, 2)
  return result
}

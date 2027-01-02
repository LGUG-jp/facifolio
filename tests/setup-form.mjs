import { loadAsset } from './asset-vm.mjs'

const run = loadAsset('setup.js')

export function verifySetupForm(check) {
  for (const credential of [false, true]) {
    const handlers = {}, timers = new Set()
    const addEventListener = (name, fn) => { handlers[name] = fn }
    const notice = { hidden: true, focus() { this.focused = true } }
    const button = { dataset: {}, textContent: '確定' }
    const form = { matches: () => true, querySelector: () => button,
      hasAttribute(name) { return name === 'data-credential' ? credential : name in this },
      setAttribute(name, value) { this[name] = value }, removeAttribute(name) { delete this[name] } }
    run({ addEventListener, document: { addEventListener, querySelector: () => notice,
      querySelectorAll: () => [], getElementById: () => null },
      setTimeout(fn) { timers.add(fn); return fn }, clearTimeout(fn) { timers.delete(fn) } })
    function submit() {
      const event = { target: form, preventDefault() { this.defaultPrevented = true } }
      handlers.submit(event)
      return !event.defaultPrevented
    }
    check(submit() && button.disabled && !submit(), '送信中は連打を抑止')
    for (const tick of timers) tick()
    check(!button.disabled && button.textContent === '確定' && !form['aria-busy'] && !notice.hidden && notice.focused,
      'Navigation API がなくても中断後に結果確認を案内しロックを解除')
    check(submit() && notice.hidden, '次の操作を開始可能')
    handlers.pagehide()
    check(!timers.size, '画面離脱後はタイムアウトを通知しない')
    handlers.pageshow()
    check(!button.disabled && notice.hidden, '履歴復帰で操作可能')
  }
}

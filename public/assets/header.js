// Tab で本文に出たとき、次のフォーカスをヘッダーのパネルで隠さない。
document.addEventListener('focusout', event => {
  const panel = event.target.closest('.app-bar')?.querySelector('.bar-panel:popover-open')
  const next = event.relatedTarget
  if (panel && next && next.popoverTargetElement !== panel && !panel.contains(next)) {
    panel.hidePopover()
  }
})

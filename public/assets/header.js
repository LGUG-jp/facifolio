// Tab で次の操作に移ったとき、開いたパネルで移動先を隠さない。
document.addEventListener('focusout', event => {
  const panel = event.target.closest('header')?.querySelector('.bar-panel:popover-open')
  const next = event.relatedTarget
  if (panel && next && next.popoverTargetElement !== panel && !panel.contains(next)) {
    panel.hidePopover()
  }
})

(() => {
  'use strict';

  function updateShareCount(form) {
    const count = form.querySelectorAll('input[type="checkbox"]:checked').length
    form.querySelector('output').value = `選択中 ${count.toLocaleString('ja-JP')} 件`
    form.querySelector('button:not(.secondary)').disabled = count === 0 || !!form.querySelector('#unknown:not([hidden])')
  }

  function refreshShareCounts() {
    for (const output of document.querySelectorAll('.sharing output, .share-diff output')) {
      updateShareCount(output.closest('form'))
    }
  }

  window.addEventListener('pageshow', refreshShareCounts)
  document.addEventListener('facifolio:form', refreshShareCounts)
  // 取消時は共通の確認処理が本文を差し替えるため、復帰後も変更を受け取る。
  document.addEventListener('change', event => {
    if (event.target.matches('.share-list input[type="checkbox"]')) updateShareCount(event.target.form)
  })
})()

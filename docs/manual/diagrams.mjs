// 図の文字も原稿から取り、画像が読めないときは同じ順序を読み上げる。
export function sequence(steps) {
  const rows = steps.map((step, i) => {
    const y = i * 64
    return `<g transform="translate(0 ${y})">
      ${i ? '<path class="connector" d="M150 -22v17m-5 -5 5 5 5-5"/>' : ''}
      <rect class="node" x="1" y="1" width="298" height="40" rx="6"/>
      <circle class="number" cx="24" cy="21" r="13"/>
      <text class="digit" x="24" y="26">${i + 1}</text>
      <text x="164" y="26">${step}</text></g>`
  })
  return `<figure class="flow"><figcaption>操作の流れ</figcaption>
    <svg role="img" aria-label="${steps.join(' → ')}" viewBox="0 0 300 ${steps.length * 64 - 22}">${rows.join('')}</svg><p>${steps.join(' → ')}</p></figure>`
}

export function comparison() {
  return `<figure><figcaption>西町の「みどり公園」を探す例</figcaption>
  <svg role="img" aria-label="東町の P-0001 と西町の P-0002 を比較。西町を選び、詳細で台帳 ID を確認する架空例。" viewBox="0 0 340 290">
    <rect class="node" x="1" y="1" width="338" height="174" rx="6"/>
    <rect class="query" x="12" y="12" width="316" height="32" rx="5"/>
    <use href="#i-search" class="icon" x="21" y="19" width="18" height="18"/>
    <text x="91" y="33">みどり公園</text>
    <text x="63" y="69" font-weight="bold">みどり公園</text>
    <text x="61" y="89">東町 1 番地</text><text x="248" y="79">P-0001</text>
    <rect class="selected" x="12" y="102" width="316" height="62"/>
    <rect class="number" x="12" y="102" width="3" height="62"/>
    <text x="63" y="128" font-weight="bold">みどり公園</text>
    <text x="61" y="149">西町 2 番地</text><text x="248" y="137" font-weight="bold">P-0002</text>
    <use href="#i-ok" class="icon" x="296" y="123" width="20" height="20"/>
    <path class="connector" d="M94 185v20m-5 -5 5 5 5-5"/>
    <text x="183" y="200">選んだ台帳の詳細</text>
    <rect class="node" x="1" y="216" width="338" height="73" rx="6"/>
    <text x="63" y="245" font-weight="bold">みどり公園</text>
    <text x="95" y="268">西町 2 番地　P-0002</text>
    <rect class="selected" x="203" y="235" width="120" height="36" rx="6"/>
    <text x="263" y="258" font-weight="bold">台帳 ID　102</text>
  </svg></figure>`
}

// 画面の配置を写す必要がない説明は、数値や関係だけを示す。
const examples = {
  U07: ['修繕の訂正と取消', '登録後は訂正して集計を更新するか、取り消して集計から除く。取消後は再編集できません。', `
    <rect class="node" x="85" y="1" width="130" height="36" rx="6"/><text x="150" y="24">登録済み</text>
    <path class="connector" d="M150 37v14H73v21m-5 -5 5 5 5-5M150 51h77v21m-5 -5 5 5 5-5"/>
    <rect class="selected" x="2" y="76" width="142" height="68" rx="6"/>
    <rect class="node" x="156" y="76" width="142" height="68" rx="6"/>
    <text x="73" y="101" font-weight="bold">訂正</text><text x="73" y="126">集計に反映</text>
    <text x="227" y="101" font-weight="bold">取消</text><text x="227" y="126">集計から除外</text>`],
  U08: ['図面の中央を指定する例', '図面左上を基準に、横と縦をそれぞれ 50% にします。', `
    <rect class="node" x="30" y="20" width="268" height="126" rx="4"/>
    <path class="connector" stroke-dasharray="4 3" d="M30 83h134V20"/>
    <circle class="number" cx="164" cy="83" r="6"/>
    <text x="39" y="14">左上</text><text x="110" y="72">横 50%</text>
    <text x="205" y="52">縦 50%</text><text x="164" y="111">中央</text>`],
  U10: ['変更後予算額 10 万円の例', '実績額 8 万円、実績残 2 万円。執行率は 80% です。', `
    <rect class="selected" x="10" y="30" width="280" height="45"/>
    <rect class="number" x="10" y="30" width="224" height="45"/>
    <text class="digit" x="122" y="58">実績 8 万円</text>
    <text x="262" y="58">2万円</text>
    <path class="connector" d="M262 76v22h-24"/>
    <text x="207" y="104">実績残</text><text x="105" y="138">執行率 80%</text>`],
  S03: ['台帳 ID と設備 ID の関係', '移行先で台帳 ID を確認し、公園の設備に新しい設備 ID を発行します。履歴で移行先の ID を参照します。', `
    <rect class="node" x="5" y="5" width="290" height="40" rx="6"/>
    <text x="150" y="30">公園台帳　台帳 ID</text>
    <path class="connector" d="M40 45v30h25m-5 -5 5 5-5 5M40 75v51h25m-5 -5 5 5-5 5"/>
    <rect class="selected" x="70" y="56" width="224" height="38" rx="6"/>
    <text x="181" y="80">設備　設備 ID を発行</text>
    <rect class="node" x="70" y="107" width="224" height="38" rx="6"/>
    <text x="181" y="131">履歴　移行先 ID を参照</text>`],
}

export function example(id) {
  if (!examples[id]) return ''
  const [title, description, drawing] = examples[id]
  return `<figure class="extra"><figcaption>${title}</figcaption>
    <svg role="img" aria-label="${description}" viewBox="0 0 300 150">${drawing}</svg></figure>`
}

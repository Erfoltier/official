/*
 * 生年月日の欄：数字で直接入力でき、横の「カレンダー」からも選べる（院長 12/17）。
 * 予約ページ・本人の確認（家族の予約）・問診票の紐付け・ゼオスキンの受付で共通。問診票の入力欄と同じ読み取り方
 * （19900403・1990/4/3・1990-04-03 など）。欄の値は「1990-04-03」の形にそろえるので、今までどおり .value で読める。
 * 使い方：<input data-birth> は読み込みで自動、あとから作る欄は window.birthInput(欄)
 */
(function () {
  function parse(value) {
    const s = String(value || '').normalize('NFKC').trim();
    const sep = s.match(/^(\d{4})\s*[\/.\-年]\s*(\d{1,2})\s*[\/.\-月]\s*(\d{1,2})\s*日?$/);
    const digits = s.replace(/\D/g, '');
    const parts = sep ? sep.slice(1).map(Number) : digits.length === 8 ? [Number(digits.slice(0, 4)), Number(digits.slice(4, 6)), Number(digits.slice(6, 8))] : null;
    if (!parts) return '';
    const [y, m, d] = parts;
    const iso = `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
    const dt = new Date(`${iso}T00:00:00`);
    return y >= 1900 && dt.getFullYear() === y && dt.getMonth() + 1 === m && dt.getDate() === d && dt <= new Date() ? iso : '';
  }
  function style() {
    if (document.getElementById('birth-input-style')) return;
    const st = document.createElement('style');
    st.id = 'birth-input-style';
    st.textContent = '.birth-wrap,.field>.birth-wrap{display:flex;gap:8px;align-items:stretch;margin:0;font-size:inherit;font-weight:400}.birth-wrap>input[type=text]{flex:1;min-width:0}'
      + '.birth-cal,.field .birth-cal{position:relative;display:flex;align-items:center;flex:none;padding:0 14px;border:1px solid #d9cfc5;border-radius:10px;background:#fff;color:#5a4630;font-size:.86rem;font-weight:700;cursor:pointer;white-space:nowrap}'
      + '.birth-cal input{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:pointer;border:0;padding:0;margin:0}';
    document.head.append(st);
  }
  function today() {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  }
  function upgrade(input) {
    if (!input || input.dataset.birthUp) return input;
    style();
    input.dataset.birthUp = '1';
    input.type = 'text';
    input.inputMode = 'numeric';
    input.autocomplete = 'bday';
    input.maxLength = 12;
    input.placeholder = '例：19900403（数字8けた）';
    input.removeAttribute('min');
    input.removeAttribute('max');
    const wrap = document.createElement('span');
    wrap.className = 'birth-wrap';
    input.parentNode.insertBefore(wrap, input);
    // カレンダーのボタン：上に透明の日付の欄を重ね、押すとその場で日付を選ぶ画面が出る（スマホ・パソコンとも）
    const btn = document.createElement('span');
    btn.className = 'birth-cal';
    btn.textContent = 'カレンダー';
    const pick = document.createElement('input');
    pick.type = 'date';
    pick.min = '1900-01-01';
    pick.max = today();
    pick.setAttribute('aria-label', '生年月日をカレンダーで選ぶ');
    btn.append(pick);
    wrap.append(input, btn);
    const norm = () => {
      const iso = parse(input.value);
      if (iso && iso !== input.value) input.value = iso;
    };
    input.addEventListener('change', norm);
    input.addEventListener('blur', norm);
    pick.addEventListener('focus', () => { pick.value = parse(input.value) || ''; });
    pick.addEventListener('click', () => { try { pick.showPicker(); } catch (_) { /* 開けない機種はそのまま */ } });
    pick.addEventListener('change', () => {
      if (!pick.value) return;
      input.value = pick.value;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    });
    return input;
  }
  window.birthInput = upgrade;
  window.birthParse = parse;
  const auto = () => document.querySelectorAll('input[data-birth]').forEach(upgrade);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', auto);
  else auto();
})();

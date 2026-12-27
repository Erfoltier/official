// 日曜の Web 予約ページ。希望施術（タトゥー・アートメイク除去、院が許可した日曜メニュー）を1つ以上選び、
// 当院の初診・再診と施術ごとの当日施術のご希望から、選べる日と来院の時刻を読み、予約する（院長 11/20：複数の施術・相談のみ）
const form = document.querySelector('#tt-form');
// 水曜・祝日のページでは「日曜日の」を付けない（院長 12/9）
const dayWord = form?.dataset.weekday ? '' : '日曜日の';
// ご相談・部位の記入から、保険診療などの案内をその場で出す（院長 11/28。言葉と文は php/lib/InsuranceGuard.php）
try {
  window.insuranceGuard?.attach(JSON.parse(document.querySelector('#guard-rules')?.textContent || '[]'), () => [...form.querySelectorAll('textarea[name="notes"], input[name="part"], input[name^="part__"], textarea[name^="wish"]')], document.querySelector('#guard-box'), form);
} catch (_) { /* 案内が出せなくても予約はできる */ }
const grid = document.querySelector('#calendar-grid');
const title = document.querySelector('#calendar-title');
const selectedLabel = document.querySelector('#selected-date');
const times = document.querySelector('#times');
const errorBox = document.querySelector('#error-summary');
const submit = document.querySelector('#submit-button');
const entriesBox = document.querySelector('#entries');
const tpl = document.querySelector('#entry-tpl');
const addButton = document.querySelector('#add-entry');
const WEEK = ['日', '月', '火', '水', '木', '金', '土'];
const MAX_ENTRIES = 6;
let slots = {};
let selected = '';
// その他（自由記載）の「日付未定」（院長 12/11）
let undecided = false;
let cursor = null;
let loadedKey = '';
let lineName = '';
let seq = 0;

const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const ja = (s) => {
  const [y, m, d] = s.split('-').map(Number);
  return `${y}年${m}月${d}日（${WEEK[new Date(y, m - 1, d).getDay()]}）`;
};
const val = (name) => String(new FormData(form).get(name) || '');
/** 中身を入れ替える。空の部品（null など）は入れない（replaceChildren は null を「null」の文字にしてしまう） */
const fill = (node, ...kids) => node.replaceChildren(...kids.flat().filter((k) => k !== null && k !== undefined && k !== false && k !== ''));
const half = (v) => String(v).replace(/[０-９．]/g, (c) => String.fromCharCode(c.charCodeAt(0) - 0xfee0));

// ---- 希望施術（1つずつの囲み）。囲みの中の入力の名前は「名前__番号」 ----
const entries = () => [...entriesBox.querySelectorAll('.tt-entry')];
const R = (en, r) => en.querySelector(`[data-r="${r}"]`);
const inputs = (en, name) => [...en.querySelectorAll(`[name="${name}__${en.dataset.n}"]`)];
/** 囲みの中の入力の値（ラジオは選んだもの） */
function ev(en, name) {
  const els = inputs(en, name);
  if (!els.length) return '';
  if (els[0].type === 'radio' || els[0].type === 'checkbox') return els.find((x) => x.checked)?.value || '';
  return String(els[0].value || '');
}
const numOf = (en, name) => {
  const n = Number(half(ev(en, name)));
  return Number.isFinite(n) && n > 0 && n <= 100 ? n : 0;
};
const intOf = (en, name) => {
  const n = Number(half(ev(en, name)));
  return Number.isInteger(n) && n >= 0 && n <= 5000 ? n : 0;
};
const countVal = (en) => {
  const n = intOf(en, 'count');
  return n >= 1 ? n : 0;
};
// 針脱毛の本数（希望本数だけ。院長 12/12：「無制限」はやめた）
const cntOf = (en, name) => intOf(en, name);
const needleTotal = (en) => intOf(en, 'countVio') + intOf(en, 'countOther');
const kindOf = (en) => ev(en, 'kind');
/** 選んだ日曜メニュー（タトゥー以外）のラジオボタン。タトゥー・アートメイク・未選択なら null */
const itemOf = (en) => {
  const el = inputs(en, 'kind').find((x) => x.checked);
  return el && el.value.startsWith('m:') ? el : null;
};
const isRemoval = (en) => ['tattoo', 'artmake'].includes(kindOf(en));
const groupsOf = (item) => JSON.parse(item?.dataset.groups || '[]');
const checkedParts = (en) => inputs(en, 'parts').filter((x) => x.checked).map((x) => x.value);
const areaOf = (rs) => Math.ceil(rs.reduce((s, [a, b]) => s + a * b, 0) * 10 - 1e-9) / 10;
const fmt = (n) => String(Math.round(n * 10) / 10);

/** 入力された長方形（タトゥーは1つ、眉は左右それぞれ。片方だけでもよい） */
function rects(en) {
  const out = [];
  const a0 = numOf(en, 'r0a'), b0 = numOf(en, 'r0b'), a1 = numOf(en, 'r1a'), b1 = numOf(en, 'r1b');
  if (a0 && b0) out.push([a0, b0]);
  if (kindOf(en) === 'artmake' && a1 && b1) out.push([a1, b1]);
  return out;
}

/** 区分を選んだら、その区分の部位のチェックを作り直す */
function renderParts(en) {
  const it = itemOf(en);
  const pl = R(en, 'parts-list');
  const g = groupsOf(it)[Number(ev(en, 'group'))];
  pl.replaceChildren();
  if (!g) return;
  // ほくろの個数など、1つだけ選ぶものはラジオ
  const one = !!it && it.dataset.one === '1';
  const lab = (it && it.dataset.pickLabel) || '部位';
  R(en, 'parts-legend').innerHTML = `ご希望の${lab.replace(/[<>&"]/g, '')} <em>必須</em>${one ? '' : '（いくつでも選べます）'}`;
  g.parts.forEach((name, i) => {
    const label = document.createElement('label');
    label.className = 'pill';
    const input = Object.assign(document.createElement('input'), { type: one ? 'radio' : 'checkbox', name: `parts__${en.dataset.n}`, value: String(i) });
    const span = document.createElement('span');
    span.textContent = name;
    label.append(input, span);
    pl.append(label);
  });
}

/** その施術の区分（初診の時間 first・再診の時間 repeat）。当院の初診 → first、再診は今回の治療内容で（麻酔つきの注入は再診なら repeat） */
function visitOf(en) {
  const cv = val('clinicVisit');
  const st = ev(en, 'status');
  const flow = itemOf(en)?.dataset.flow === '1';
  return cv === 'initial' ? 'first' : cv === 'returning' ? (flow ? 'repeat' : st === '' ? '' : st === 'new' ? 'first' : 'repeat') : '';
}
const sameDay = (en) => ev(en, 'sameDay');

/** デモ（スタッフ用のプレビュー）のときだけ、印を付けて送る（院長 12/8） */
function demoQuery() {
  return (form.dataset.preview ? `&preview=${encodeURIComponent(form.dataset.preview)}&all=${form.dataset.all || ''}` : '') + (form.dataset.sundayOnly ? '&sunday=1' : '');
}
// 「日曜日限定Web予約はこちら」から開いたページは、日曜メニュー限定日だけ（院長 12/9）
function demoBody() {
  return { ...(form.dataset.preview ? { preview: form.dataset.preview, all: form.dataset.all || '' } : {}), ...(form.dataset.sundayOnly ? { sunday: '1' } : {}) };
}


/** 施術ごとの内容がそろっているか（当日施術なしなら施術を選ぶだけ） */
function entryReady(en) {
  if (!kindOf(en) || !sameDay(en)) return false;
  if (sameDay(en) === '無') return !!val('clinicVisit');
  if (!visitOf(en) || en.dataset.ok !== '1') return false;
  if (val('clinicVisit') === 'returning' && !ev(en, 'status')) return false;
  const item = itemOf(en);
  if (!item) return rects(en).length > 0;
  const partsOk = !groupsOf(item).length || (ev(en, 'group') !== '' && checkedParts(en).length > 0);
  // 麻酔つきの注入：範囲（炭酸ガスの全顔・部分など）があれば、それも
  if (item.dataset.flow === '1') return visitOf(en) !== 'repeat' || (ev(en, 'status') !== '' && ev(en, 'anesthesiaType') !== '' && partsOk);
  // レーザー脱毛：麻酔クリームの有無も
  if (item.dataset.cream === '1' && !ev(en, 'cream')) return false;
  if (groupsOf(item).length) return partsOk;
  // 針脱毛：VIO・VIO以外の本数（どちらか）と、料金の概算のための性別・局所麻酔注射の有無
  if (item.dataset.needle === '1') return needleTotal(en) > 0 && !!ev(en, 'sex') && !!ev(en, 'needleAnes');
  if (item.dataset.count === '1') return countVal(en) > 0;
  return true;
}

/** 送るときの施術1つの内容 */
function entryBody(en) {
  const item = itemOf(en);
  const isoItem = itemOf(en)?.dataset.iso === '1' && visitOf(en) === 'first';
  const b = { kind: kindOf(en), sameDay: sameDay(en), status: ev(en, 'status'), part: isoItem || itemOf(en)?.dataset.free === '1' ? '' : ev(en, 'part'), ...(isoItem ? { weight: ev(en, 'weight'), lastBlood: ev(en, 'lastBlood') } : {}), ...(itemOf(en)?.dataset.free === '1' ? { wish: ev(en, 'wish') } : {}) };
  if (sameDay(en) !== '有') return b;
  if (!item) return { ...b, rects: rects(en), color: ev(en, 'color'), anesthesia: ev(en, 'anesthesia') };
  return {
    ...b, group: ev(en, 'group'), parts: checkedParts(en).map(Number), count: countVal(en), anesthesiaType: ev(en, 'anesthesiaType'),
    sex: ev(en, 'sex'), needleAnes: ev(en, 'needleAnes'), cream: ev(en, 'cream'), countVio: cntOf(en, 'countVio'), countOther: cntOf(en, 'countOther'),
  };
}

/** 針脱毛の料金の概算を出す（1行に1つずつ。「＋」「＝」の前で改行） */
/** 針脱毛の本数から所要時間の目安（予約の時間と同じ計算：本数÷1分の本数を切り上げ、初診は説明の分を足し、5分刻みに切り上げ） */
function needleTimeText(item, en) {
  if (!item || item.dataset.needle !== '1') return '';
  let t = null;
  try { t = JSON.parse(item.dataset.needleTime || 'null'); } catch (_) { t = null; }
  const n = needleTotal(en);
  if (!Array.isArray(t) || n < 1) return '';
  const [cpm, firstAdd, repeatAdd, max] = t;
  const first = visitOf(en) === 'first';
  const min = Math.ceil(((first ? firstAdd : repeatAdd) + Math.ceil(n / cpm)) / 5) * 5;
  const maxT = max % 60 === 0 ? `${max / 60}時間` : `${max}分`;
  if (min > max) return `1回のご予約は${maxT}までです。その中でできる限り施術いたします。${maxT}を超える枠をご希望の方は、別途 LINE のメッセージ（手入力）でご相談ください。お着替えなどで前後に少しお時間がかかります。`;
  // 案内は15分単位に切り上げ（院長 12/12：35分なら45分）。予約で押さえる時間は5分刻みのまま
  const show = Math.ceil(min / 15) * 15;
  const hm = show >= 60 ? `${Math.floor(show / 60)}時間${show % 60 ? `${show % 60}分` : ''}` : `${show}分`;
  return `所要時間の目安：約${hm}（ご来院の時刻から終了まで${first ? '。初診の説明を含みます' : ''}）。お着替えなどで前後に少しお時間がかかります。`;
}

function showEstimate(en, t) {
  const est = R(en, 'needle-est');
  est.textContent = t ? `料金の概算\n${t.replace(/＋/g, '\n＋').replace('＝', '\n＝').replace('（料金は', '\n（料金は')}` : '';
  est.hidden = !t;
}

/** 1つの囲みの表示を、選んだ施術に合わせる */
function syncEntry(en, index, total) {
  const kind = kindOf(en);
  const item = itemOf(en);
  const flow = !!item && item.dataset.flow === '1';
  const cv = val('clinicVisit');
  R(en, 'entry-title').textContent = total > 1 ? `ご希望の施術 ${index + 1}` : 'ご希望の施術';
  R(en, 'remove').hidden = total < 2;
  // 施術を選んだら、当日施術のご希望を聞く
  R(en, 'sameday-box').hidden = !kind;
  const sd = sameDay(en);
  // 再診の方は、施術ごとに今回の治療内容（当日施術ありのとき。院長 11/20）
  R(en, 'status-box').hidden = !(kind && sd === '有' && cv === 'returning');
  let visit = visitOf(en);
  // 日曜メニューは、受け付けている区分だけ（当日施術なしの相談は、どちらでも）
  const firstOk = !item || item.dataset.first === '1';
  const repeatOk = !item || item.dataset.repeat === '1';
  const note = R(en, 'visit-note');
  note.textContent = '';
  let ok = true;
  if (sd === '有' && visit === 'first' && !firstOk) {
    note.textContent = cv === 'initial'
      ? `この施術の${dayWord}ご予約は、当院の美容皮膚科を受診したことのある方のみ承っております`
      : `この施術の${dayWord}ご予約は、継続・コース消化・モニターの方のみ承っております`;
    ok = false;
  } else if (sd === '有' && visit === 'repeat' && !repeatOk) {
    note.textContent = `この施術の${dayWord}ご予約は、はじめての方のみ承っております`;
    ok = false;
  } else if (sd === '有' && visit === 'first' && isRemoval(en)) {
    note.textContent = 'はじめての方は、照射の前にご説明（10分）があります';
  } else if (sd === '有' && flow && visit === 'first') {
    note.textContent = '当院がはじめての方は、医師の診察（約20分）のご予約です。施術は診察のうえでご相談となります';
  }
  en.dataset.ok = ok ? '1' : '';
  note.hidden = note.textContent === '';
  const itemNote = R(en, 'item-note');
  itemNote.textContent = item && item.dataset.note ? `ご来院前のお願い：${item.dataset.note}` : '';
  itemNote.hidden = itemNote.textContent === '';
  // 選んだときの注意（ほくろ除去：盛り上がった・大きなほくろは保険診療へ。院長 12/8）
  const itemNotice = R(en, 'item-notice');
  if (itemNotice) {
    itemNotice.textContent = item?.dataset.notice || '';
    itemNotice.hidden = itemNotice.textContent === '';
  }
  // 当日施術なし（相談のみ）なら、施術の細かい内容は聞かない
  const opts = R(en, 'options');
  opts.hidden = sd !== '有';
  R(en, 'anes-box').hidden = !!item || !kind;
  // 部位ごとの時間のメニュー（脱毛など）：区分（男性・女性など）と部位。麻酔つきの注入の範囲は、受診したことのある方の施術のときだけ
  const groups = item && !(flow && visit !== 'repeat') ? groupsOf(item) : [];
  const pickKey = item ? `${item.value}|${groups.length}` : '';
  if (pickKey !== en.dataset.built) {
    en.dataset.built = pickKey;
    const gl = R(en, 'group-list');
    gl.replaceChildren();
    groups.forEach((g, i) => {
      const label = document.createElement('label');
      label.className = 'pill';
      const input = Object.assign(document.createElement('input'), { type: 'radio', name: `group__${en.dataset.n}`, value: String(i), checked: groups.length === 1 });
      const span = document.createElement('span');
      span.textContent = g.name;
      label.append(input, span);
      gl.append(label);
    });
    renderParts(en);
  }
  R(en, 'group-box').hidden = groups.length < 2;
  // 選んだ区分の部位が1つだけ（ハイフの「頬または顎下の脂肪集中」など）なら、選んだことにして部位の問いは出さない
  const g = groups[Number(ev(en, 'group'))];
  const onlyOne = !!g && g.parts.length === 1;
  if (onlyOne) inputs(en, 'parts').forEach((x) => { x.checked = true; });
  R(en, 'parts-box').hidden = groups.length === 0 || ev(en, 'group') === '' || onlyOne;
  // 針脱毛は VIO・VIO以外の本数を別々に入れる（ふつうの本数の欄は出さない）
  R(en, 'count-box').hidden = !(item && item.dataset.count === '1' && item.dataset.needle !== '1');
  R(en, 'needle-box').hidden = !(item && item.dataset.needle === '1');
  R(en, 'cream-box').hidden = !(item && item.dataset.cream === '1');
  // ルビーフラクショナル：麻酔クリームは別料金。希望したら、塗って1時間前後お待ちいただくことをその場で出す（院長 12/8）
  const creamWait = !!item && item.dataset.creamwait === '1';
  const fee = R(en, 'cream-fee');
  if (fee) fee.textContent = creamWait ? fee.dataset.wait : fee.dataset.hair;
  R(en, 'cream-wait-note').hidden = !(creamWait && ev(en, 'cream') === 'yes');
  // 針脱毛の所要時間の目安：本数を入れたらすぐ（院長 12/12：クリニックを出たい時間が決まっている方も）
  const nt = R(en, 'needle-time');
  if (nt) nt.textContent = needleTimeText(item, en);
  if (nt) nt.hidden = nt.textContent === '';
  // 針脱毛の料金の概算：性別・本数・局所麻酔注射がそろったら、日時を選べるかに関係なくすぐ出す（院長 11/20）
  const needleReady = !!item && item.dataset.needle === '1' && sd === '有' && needleTotal(en) > 0 && !!ev(en, 'sex') && !!ev(en, 'needleAnes');
  const estKey = needleReady ? `item=${encodeURIComponent(item.value.slice(2))}&visit=${visitOf(en) || 'repeat'}&countVio=${encodeURIComponent(cntOf(en, 'countVio'))}&countOther=${encodeURIComponent(cntOf(en, 'countOther'))}&sex=${encodeURIComponent(ev(en, 'sex'))}&needleAnes=${encodeURIComponent(ev(en, 'needleAnes'))}` : '';
  if (estKey !== (en.dataset.estKey || '')) {
    en.dataset.estKey = estKey;
    showEstimate(en, '');
    if (estKey) {
      fetch(`./api.php?${estKey}${demoQuery()}`, { cache: 'no-store' })
        .then((r) => r.json())
        .then((d) => { if (en.dataset.estKey === estKey) showEstimate(en, typeof d.estimate === 'string' ? d.estimate : ''); })
        .catch(() => {});
    }
  }
  // 麻酔つきの注入：当院がはじめての方は医師の診察だけ。受診したことのある方は麻酔も
  R(en, 'flow-box').hidden = !(flow && visit === 'repeat');
  // 麻酔クリームだけのメニュー（炭酸ガス・ダーマペン系）は「麻酔の注射」を出さない
  const noInj = flow && item.dataset.noinj === '1';
  const inj = R(en, 'anes-injection');
  if (inj) {
    inj.hidden = noInj;
    if (noInj) inj.querySelector('input').checked = false;
  }
  // モニタープログラム中（ネオボ撮影がある顔のメニュー）は、院内で撮影してから麻酔クリームを塗るので「ご自身で塗ってくる」を出さない（院長 12/17）
  const noSelf = flow && item.dataset.neobo === '1' && ev(en, 'status') === 'monitor';
  const selfPill = R(en, 'anes-self');
  if (selfPill) {
    selfPill.hidden = noSelf;
    if (noSelf) selfPill.querySelector('input').checked = false;
  }
  inputs(en, 'part')[0].placeholder = item ? '例：額・わき' : '例：左腕・眉';
  // イソトレチノイン：部位の代わりに体重と最後の採血の時期（院長 12/8）
  // 再診（この治療が初めてでない方）には聞かない（院長 12/9）
  const iso = !!item && item.dataset.iso === '1' && visitOf(en) === 'first';
  // その他：ご希望の内容（必須）をその他の直下に出し、部位の欄は出さない（院長 12/8）
  const free = !!item && item.dataset.free === '1';
  R(en, 'wish-box').hidden = !free;
  R(en, 'part-box').hidden = iso || free;
  R(en, 'iso-box').hidden = !iso;
  R(en, 'area-box').hidden = !isRemoval(en);
  R(en, 'color-box').hidden = kind !== 'tattoo';
  R(en, 'rect1').hidden = kind !== 'artmake';
  R(en, 'rect0-label').textContent = kind === 'artmake' ? '左眉' : '長方形';
  R(en, 'area-help').textContent = kind === 'artmake'
    ? '左右の眉を別々に、眉をすべて含めることのできる長方形の長い辺と短い辺をcmで入力してください（片方だけの場合は片方のみ）。'
    : 'タトゥーをすべて含めることのできる長方形を考え、その長い辺と短い辺をcmで入力してください。';
  const rs = isRemoval(en) ? rects(en) : [];
  const area = rs.length ? areaOf(rs) : 0;
  if (!en.dataset.priced || area === 0) R(en, 'area-result').textContent = area > 0 ? `希望照射面積：${fmt(area)}cm²` : '';
}

/** 施術が1つで当日施術ありなら、今までの1つずつの予約（細かい時間の決め方をそのまま使う）。それ以外は続けて取る予約 */
// ゼオスキンのカウンセリング（ご来院）（院長 12/11）：受診区分の3つ目。施術は選ばず、カウンセリングのメニューだけで日時を選ぶ
const zoItem = form.querySelector('input[name="clinicVisit"][value="counseling"]')?.dataset.zo || '';
const isZo = () => zoItem !== '' && val('clinicVisit') === 'counseling';
const singleMode = () => isZo() || (entries().length === 1 && sameDay(entries()[0]) === '有');

/** 1つずつの予約のときに空きを読む条件（今までと同じ） */
function singleQuery(en) {
  const item = itemOf(en);
  const visit = visitOf(en);
  if (!item) return `area=${encodeURIComponent(areaOf(rects(en)))}&visit=${visit}${visit === 'repeat' ? `&status=${encodeURIComponent(ev(en, 'status'))}` : ''}`;
  let q = `item=${encodeURIComponent(item.value.slice(2))}&visit=${visit}`;
  const parts = groupsOf(item).length ? `&group=${encodeURIComponent(ev(en, 'group'))}&parts=${checkedParts(en).join(',')}` : '';
  if (item.dataset.flow === '1') return visit === 'repeat' ? `${q}&status=${encodeURIComponent(ev(en, 'status'))}&anesthesia=${encodeURIComponent(ev(en, 'anesthesiaType'))}${parts}` : q;
  if (visit === 'repeat') q += `&status=${encodeURIComponent(ev(en, 'status'))}`;
  if (item.dataset.cream === '1') q += `&cream=${encodeURIComponent(ev(en, 'cream'))}`;
  if (parts) return q + parts;
  if (item.dataset.needle === '1') return `${q}&countVio=${encodeURIComponent(cntOf(en, 'countVio'))}&countOther=${encodeURIComponent(cntOf(en, 'countOther'))}&sex=${encodeURIComponent(ev(en, 'sex'))}&needleAnes=${encodeURIComponent(ev(en, 'needleAnes'))}`;
  if (item.dataset.count === '1') return `${q}&count=${countVal(en)}`;
  return q;
}
/** 続けて取る予約のときの空きを読む条件 */
const planBody = () => ({ clinicVisit: val('clinicVisit'), entries: entries().map(entryBody) });

function syncInputs() {
  const cv = val('clinicVisit');
  document.querySelector('#initial-box').hidden = cv !== 'initial';
  const zoBox = document.querySelector('#zo-box');
  if (zoBox) zoBox.hidden = !isZo();
  if (isZo()) {
    // ゼオスキンのカウンセリング：施術の選択は出さず、すぐにカレンダー
    document.querySelector('#entries-wrap').hidden = true;
    document.querySelector('#visit-hint').hidden = true;
    document.querySelector('#consult-note').hidden = true;
    document.querySelector('#date-card').hidden = false;
    document.querySelector('#date-hint').hidden = true;
    for (const id of ['#info-card', '#consent-card', '#submit-button']) document.querySelector(id).hidden = false;
    submit.textContent = changing ? 'この内容で変更する' : 'この内容で予約する';
    const key = `zo|${zoItem}`;
    if (key !== loadedKey) {
      loadedKey = key;
      selected = '';
      slots = {};
      load();
    }
    return;
  }
  // 初診・再診（初診なら保険通院歴も）に答えるまで、施術とカレンダーは出さない（院長 12/9）
  const answered = cv === 'returning' || (cv === 'initial' && !!val('insuranceHistory'));
  document.querySelector('#entries-wrap').hidden = !answered;
  document.querySelector('#visit-hint').hidden = answered;
  const list = entries();
  list.forEach((en, i) => syncEntry(en, i, list.length));
  addButton.disabled = list.length >= MAX_ENTRIES;
  // 当日施術なし（相談のみ）の施術があるときは、カウンセリング料と最大15分の注意（当日施術の希望が1つもないとき）
  const consultOnly = list.length > 0 && list.every((en) => sameDay(en) === '無');
  document.querySelector('#consult-note').hidden = !consultOnly;
  const ready = answered && list.length > 0 && list.every(entryReady);
  // その他（自由記載）を選んだときだけ「日付未定」を出す（院長 12/11）
  const freeChosen = list.some((en) => itemOf(en)?.dataset.free === '1');
  const ub = document.querySelector('#date-undecided');
  if (ub) ub.hidden = !freeChosen;
  if (!freeChosen && undecided) { undecided = false; render(); }
  document.querySelector('#date-card').hidden = !ready;
  document.querySelector('#date-hint').hidden = ready || !answered;
  // ①（ご希望の内容）がそろうまで、③（お客様の情報）・同意事項・予約するボタンも出さない（院長 12/9：入れ忘れに気づかず進まないように）
  for (const id of ['#info-card', '#consent-card', '#submit-button']) document.querySelector(id).hidden = !ready;
  submit.textContent = changing ? 'この内容で変更する' : 'この内容で予約する';
  const key = !ready ? '' : singleMode() ? `s|${singleQuery(list[0])}` : `m|${JSON.stringify(planBody())}`;
  if (key !== loadedKey) {
    loadedKey = key;
    selected = '';
    slots = {};
    if (key) load();
    else { showLoading(false); render(); } // 読み込みの途中で選択が未完了に戻ったら、探している表示も消す
  }
}

/** 今の選択で、選べる日時を読む */
/** 空いている日時を読んでいる間：0.3秒より長くかかるときだけ、回る印と「探しています…」を出し、カレンダーを薄くする（院長 12/10） */
let loadingTimer = 0;
function showLoading(on) {
  // カレンダーの中だけに出す（院長 12/17：画面の下にも出すと二か所で煩わしい）
  const boxes = [document.querySelector('#slots-loading')].filter(Boolean);
  const cal = document.querySelector('#calendar-grid');
  clearTimeout(loadingTimer);
  if (on) {
    loadingTimer = setTimeout(() => { boxes.forEach((b) => { b.hidden = false; }); cal?.classList.add('tt-dim'); }, 300);
  } else {
    boxes.forEach((b) => { b.hidden = true; });
    cal?.classList.remove('tt-dim');
  }
}

async function load() {
  const key = loadedKey;
  const list = entries();
  let price = 0;
  let duration = '';
  showLoading(true);
  try {
    const url = (isZo() ? `./api.php?item=${encodeURIComponent(zoItem)}&visit=first` : singleMode() ? `./api.php?${singleQuery(list[0])}` : `./api.php?plan=${encodeURIComponent(JSON.stringify(planBody()))}`) + demoQuery();
    // 変更中は、元の予約を空いているものとして読む（本人の LINE で）
    const data = changing
      ? await post({ action: 'changeQuery', bookingId: changing.id, query: url.split('?')[1] })
      : await (await fetch(url, { cache: 'no-store' })).json();
    if (key !== loadedKey) return;
    showLoading(false);
    slots = data.slots && typeof data.slots === 'object' ? data.slots : {};
    price = Number(data.price) || 0;
    duration = typeof data.duration === 'string' ? data.duration : '';
  } catch (_) {
    showLoading(false);
    slots = {};
  }
  const durationBox = document.querySelector('#duration-note');
  if (durationBox) {
    durationBox.textContent = !singleMode() && duration ? `所要時間の目安：${duration}` : '';
    durationBox.hidden = durationBox.textContent === '';
  }
  if (price && singleMode()) {
    const en = list[0];
    en.dataset.priced = '1';
    R(en, 'area-result').textContent = `希望照射面積：${fmt(areaOf(rects(en)))}cm²／1回の料金の目安：${price.toLocaleString('ja-JP')}円（税込・麻酔代別）${duration ? `／所要時間の目安：${duration}` : ''}`;
  }
  if (selected && !(slots[selected] || []).length) selected = '';
  const first = Object.keys(slots).sort()[0];
  document.querySelector('#no-slots').hidden = !!first;
  const base = first ? new Date(`${first}T00:00:00`) : new Date();
  cursor = new Date(base.getFullYear(), base.getMonth(), 1);
  // 今月に空きがなく先の月から出すときは、そう書く（院長 12/10：1月が出て12月に戻れず驚いた）
  const mn = document.querySelector('#month-note');
  if (mn) {
    const now = new Date();
    const skipped = first && (base.getFullYear() * 12 + base.getMonth()) > (now.getFullYear() * 12 + now.getMonth());
    const last = new Date(base.getFullYear(), base.getMonth() - 1, 1);
    const range = last.getMonth() === now.getMonth() && last.getFullYear() === now.getFullYear() ? `${now.getMonth() + 1}月` : `${now.getMonth() + 1}月〜${last.getMonth() + 1}月`;
    mn.textContent = skipped ? `この内容では、${range}にご予約いただける日時がありません。${base.getMonth() + 1}月から表示しています。` : '';
    mn.hidden = !skipped;
  }
  render();
}

/** 希望施術の囲みを1つ足す */
function addEntry() {
  if (entries().length >= MAX_ENTRIES) return;
  const n = seq++;
  const node = tpl.content.firstElementChild.cloneNode(true);
  node.dataset.n = String(n);
  node.querySelectorAll('[name]').forEach((el) => { el.name = `${el.name}__${n}`; });
  // 局所麻酔注射（タトゥー）は「希望しない」を最初から選んでおく
  node.querySelectorAll(`input[name="anesthesia__${n}"][value="no"]`).forEach((el) => { el.checked = true; });
  R(node, 'remove').addEventListener('click', () => { node.remove(); syncInputs(); });
  entriesBox.append(node);
  syncCats(node);
  syncInputs();
  return node;
}

const sundayDates = (() => { try { return JSON.parse(form.dataset.sundayDates || '[]'); } catch { return []; } })();
const tentativeDates = (() => { try { return JSON.parse(form.dataset.tentative || '[]'); } catch { return []; } })();

function render() {
  if (!cursor) cursor = new Date(new Date().getFullYear(), new Date().getMonth(), 1);
  title.textContent = `${cursor.getFullYear()}年 ${cursor.getMonth() + 1}月`;
  grid.replaceChildren();
  const firstDay = new Date(cursor.getFullYear(), cursor.getMonth(), 1).getDay();
  const days = new Date(cursor.getFullYear(), cursor.getMonth() + 1, 0).getDate();
  for (let i = 0; i < firstDay; i += 1) grid.append(document.createElement('span'));
  for (let day = 1; day <= days; day += 1) {
    const d = iso(new Date(cursor.getFullYear(), cursor.getMonth(), day));
    const b = document.createElement('button');
    const ok = (slots[d] || []).length > 0;
    b.type = 'button';
    b.textContent = String(day);
    b.disabled = !ok;
    b.className = d === selected ? 'selected' : '';
    // 仮の祝日（診療日未確定。水曜・祝日の予約ページ。院長 12/7）
    if (tentativeDates.includes(d)) b.dataset.tentative = 'true';
    b.setAttribute('aria-label', `${ja(d)}${ok ? '' : ' 選択不可'}`);
    b.addEventListener('click', () => { selected = d; undecided = false; render(); });
    grid.append(b);
  }
  const months = Object.keys(slots).map((d) => d.slice(0, 7)).sort();
  const cur = iso(cursor).slice(0, 7);
  document.querySelector('#prev-month').disabled = !months.some((m) => m < cur);
  document.querySelector('#next-month').disabled = !months.some((m) => m > cur);
  selectedLabel.textContent = undecided ? 'ご希望日：日付未定（内容を確認のうえ、当院からご連絡します）' : selected ? `ご希望日：${ja(selected)}${tentativeDates.includes(selected) ? ' 祝日（診療日未確定）' : ''}` : '日付を選んでください';
  document.querySelector('#date-undecided')?.classList.toggle('is-on', undecided);
  // 日曜日・限定メニュー日のご来院について（裏の扉・到着の連絡）は、日曜メニュー限定日を選んだときだけ（1本のページ。院長 12/9）
  if (form.dataset.weekday) {
    const sun = sundayDates.includes(selected);
    document.querySelector('#visit-agree')?.toggleAttribute('hidden', !sun);
    document.querySelector('#done-visit')?.toggleAttribute('hidden', !sun);
    const all = form.querySelector('[name="agreeAll"]');
    if (all) all.checked = agreeItems().every((y) => y.checked);
  }
  const tn = document.querySelector('#tentative-note');
  if (tn) {
    tn.textContent = form.dataset.tentativeNote || '';
    tn.hidden = !tentativeDates.includes(selected);
  }
  const checked = form.querySelector('input[name="time"]:checked')?.value;
  times.replaceChildren();
  for (const t of slots[selected] || []) {
    const label = document.createElement('label');
    label.className = 'pill';
    const input = document.createElement('input');
    Object.assign(input, { type: 'radio', name: 'time', value: t, checked: t === checked });
    const span = document.createElement('span');
    span.textContent = `${t} ご来院`;
    label.append(input, span);
    times.append(label);
  }
}

function move(n) {
  cursor = new Date(cursor.getFullYear(), cursor.getMonth() + n, 1);
  render();
}

function showErrors(list, heading = 'ご確認ください') {
  errorBox.hidden = false;
  errorBox.innerHTML = '';
  const strong = document.createElement('strong');
  strong.textContent = heading;
  const ul = document.createElement('ul');
  for (const e of list) {
    const li = document.createElement('li');
    li.textContent = e;
    ul.append(li);
  }
  errorBox.append(strong, ul);
  errorBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
}


const LABELS = {
  wish: 'その他を選んだ方は、ご希望の内容をお書きください',
  iso: '体重（数字）と最後の採血の時期を入力してください',
  kind: document.querySelector('#entry-tpl').content.querySelector('input[value^="m:"]') ? 'ご希望の施術を選んでください' : '除去したいものを選んでください', visit: 'はじめてか2回目以降かを選んでください', clinicVisit: '当院の美容皮膚科の初診・再診を選んでください', patientSex: '性別を選んでください', jointUseConsent: '個人情報の共同利用への同意にチェックしてください', initialInfo: '保険通院歴を選んでください', status: '今回の治療内容を選んでください', area: '希望照射面積（長い辺・短い辺）を入力してください',
  name: 'お名前は漢字で、姓と名の間にスペースを入れてフルネームで入力してください（例：山田 花子）', kana: 'フリガナはカタカナで、姓と名の間にスペースを入れてフルネームで入力してください（例：ヤマダ ハナコ）', birthDate: '生年月日を正しく入力してください', sameDay: '施術ごとに当日の施術/購入のご希望（有・無）を選んでください', entries: 'ご希望の施術を選び直してください',
  phone: '電話番号を半角数字で入力してください', parts: 'ご希望の部位を選んでください', flow: '今回の治療内容と麻酔を選んでください', count: '本数を入力してください', needle: '性別と局所麻酔注射の有無を選んでください', needleCount: 'VIO または VIO以外の本数を入力してください', cream: '麻酔クリームの有無を選んでください', agree: `同意事項（ご来院前のお願い・${dayWord ? '日曜日・限定メニュー日のご来院について・' : ''}料金規定）のすべてにチェックを入れてください`, email: 'メールアドレスを正しく入力してください', slot: 'ご希望の日時を選んでください',
};

form.addEventListener('input', (e) => { if (!['time', 'name', 'kana', 'birthDate', 'phone', 'email', 'notes', 'agreeBefore', 'agreeVisit', 'agreeCancel', 'agreeAll'].includes(e.target.name)) syncInputs(); });
form.addEventListener('change', (e) => {
  const en = e.target.closest('.tt-entry');
  const base = String(e.target.name || '').split('__')[0];
  if (en && base === 'group') renderParts(en);
  // 施術で聞いた性別（針脱毛の性別・レーザー脱毛の女性／男性の区分）を、ご本人の情報の性別に入れる（院長 12/11）
  if (en && (base === 'sex' || base === 'group')) {
    const v = base === 'sex' ? e.target.value : ({ 女性: 'female', 男性: 'male' })[groupsOf(itemOf(en))[Number(e.target.value)]?.name] || '';
    if (v === 'female' || v === 'male') setIn('patientSex', v);
  }
  if (en && base === 'cat') syncCats(en);
  // 初診・再診を変えたら、再診だけのメニュー（モニター終了後の経過診察など）を出し直す
  if (base === 'clinicVisit') entries().forEach(syncCats);
  syncInputs();
});
// 「すべてに同意しました」を入れると各項目にもチェック。各項目がそろえば「すべて」にもチェック
const agreeAll = form.querySelector('[name="agreeAll"]');
// 隠れている同意（日曜以外の日の「日曜日・限定メニュー日のご来院について」）は数えない
function agreeItems() { return [...form.querySelectorAll('[data-agree]')].filter((x) => !x.closest('[hidden]')); }
agreeAll.addEventListener('change', () => { agreeItems().forEach((x) => { x.checked = agreeAll.checked; }); });
form.querySelectorAll('[data-agree]').forEach((x) => x.addEventListener('change', () => { agreeAll.checked = agreeItems().every((y) => y.checked); }));
addButton.addEventListener('click', () => {
  const node = addEntry();
  node?.scrollIntoView({ behavior: 'smooth', block: 'start' });
});

let idToken = '';
/**
 * 本人の LINE から院へメッセージを送る（キャンセル・ご相談の申請のとき。チャットの一覧に未読で出て、スタッフが気づく。院長 12/10）。
 * LINE アプリの中で開いたときだけ。LIFF の「メッセージ送信」の許可（chat_message.write）がなければ黙って何もしない
 */
async function tellClinic(text) {
  if (!text || !window.liff || form.dataset.preview) return;
  try {
    if (!window.liff.isInClient()) return;
    await window.liff.sendMessages([{ type: 'text', text: String(text).slice(0, 4900) }]);
  } catch (_) { /* 送れなくても予約の処理は済んでいる */ }
}
const gate = document.querySelector('#line-gate');
const showGate = (mode) => {
  if (!gate) return;
  form.hidden = mode !== '';
  gate.hidden = mode === '';
  if (mode === 'open') {
    document.querySelector('#gate-title').textContent = 'LINE で開いてください';
    document.querySelector('#gate-text').textContent = `ご予約確定のご連絡や、ご予約の変更・キャンセルを LINE で行うため、${dayWord}ご予約は LINE からお願いしております。下のボタンから LINE で開き、当院の LINE 公式アカウントを友だち追加してください。`;
    document.querySelector('#gate-add').hidden = true;
    document.querySelector('#gate-again').hidden = true;
    document.querySelector('#gate-open').hidden = false;
    document.querySelector('#gate-note').hidden = true;
  } else if (mode === 'friend') {
    document.querySelector('#gate-again').hidden = false;
  }
};
/** 友だち追加しているか（確かめられなければ null） */
async function friendOk() {
  try {
    return (await window.liff.getFriendship()).friendFlag === true;
  } catch (_) {
    // LINE の中で確かめられないときは、予約アプリが本人の LINE で確かめる
    try {
      const r = await fetch('./api.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'friend', idToken }) });
      const d = await r.json();
      return typeof d.friend === 'boolean' ? d.friend : null;
    } catch (_) {
      return null;
    }
  }
}
async function startLine() {
  const id = document.querySelector('script[data-liff]')?.dataset.liff || '';
  if (!id) return;
  if (!window.liff) { showGate('open'); return; }
  try {
    await window.liff.init({ liffId: id });
    // 設定の確認（院長 12/10）：?check=scopes で開くと、この LIFF の許可（スコープ）とメッセージ送信の可否を画面の上に出す
    if (new URLSearchParams(location.search).get('check') === 'scopes') {
      let perm = '';
      try { perm = (await window.liff.permission.query('chat_message.write')).state; } catch (e) { perm = `確認できず（${e?.message || e}）`; }
      const box = document.createElement('div');
      box.className = 'notice';
      box.style.whiteSpace = 'pre-line';
      box.textContent = `【LIFF の設定の確認】\nLINE アプリの中：${window.liff.isInClient() ? 'はい' : 'いいえ'}\nスコープ：${(window.liff.getContext()?.scopes || []).join(', ') || '（なし）'}\nメッセージ送信（chat_message.write）：${perm}`;
      document.querySelector('main')?.prepend(box);
    }
    if (!window.liff.isInClient() && !window.liff.isLoggedIn()) { showGate('open'); return; }
    idToken = window.liff.getIDToken() || '';
  } catch (_) {
    idToken = '';
  }
  if (!idToken) { showGate('open'); return; }
  document.querySelector('#line-note').hidden = false;
  // LINE の表示名は入力してもらわず、LINE から読む（予約のメモに残す）
  try {
    lineName = (await window.liff.getProfile()).displayName || '';
  } catch (_) {
    lineName = '';
  }
  // 友だち追加がまだなら、追加してもらってから予約の画面へ（戻ってきたら確かめ直す）
  // 友だち追加がまだなら案内の画面だけを出す（友だちの方には何も出さない。送るときにサーバーでも確かめる）
  const friend = await friendOk();
  if (friend === false) {
    showGate('friend');
    const recheck = async () => { if ((await friendOk()) !== false) { showGate(''); syncInputs(); } };
    document.addEventListener('visibilitychange', () => { if (!document.hidden) recheck(); });
    window.addEventListener('focus', recheck);
    document.querySelector('#gate-again').addEventListener('click', recheck);
    return;
  }
  showGate('');
  if (form.dataset.mine) { form.hidden = true; loadVisits(); return; }
  loadMine();
  prefill();
}

// LINE が紐付いた患者は、氏名・フリガナ・生年月日・電話番号・メールを入力済みにする（院長 12/11）。家族で1つの LINE なら、どなたかを選ぶ
const PROFILE_KEYS = ['name', 'kana', 'birthDate', 'patientSex', 'phone', 'email'];
async function prefill() {
  if (!idToken || changing) return;
  const d = await post({ action: 'profiles' });
  const items = Array.isArray(d.items) ? d.items : [];
  if (!items.length) return;
  const put = (p) => PROFILE_KEYS.forEach((k) => setIn(k, p ? p[k] || '' : ''));
  const empty = PROFILE_KEYS.every((k) => !String(new FormData(form).get(k) || '').trim());
  if (items.length === 1) {
    if (empty) put(items[0]);
    return;
  }
  const card = document.querySelector('#info-card');
  const box = document.createElement('div');
  box.className = 'field tt-who';
  const title = document.createElement('span');
  title.textContent = 'どなたのご予約ですか？';
  const row = document.createElement('div');
  row.className = 'tt-mine-btns';
  const pick = (p, btn) => { put(p); row.querySelectorAll('button').forEach((b) => b.classList.toggle('is-on', b === btn)); };
  [...items.map((p) => [p.name, p]), ['ほかの方（入力する）', null]].forEach(([label, p]) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'secondary-button';
    b.textContent = label;
    b.addEventListener('click', () => pick(p, b));
    row.append(b);
  });
  box.append(title, row);
  card?.querySelector('.section-heading')?.after(box);
}
startLine();

// ---- ご予約の確認・日時の変更・取り消し（LINE で開いた本人の、Web で取った日曜の予約。院長 11/29） ----
const post = async (body) => {
  const r = await fetch('./api.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ...body, idToken }) });
  return r.json().catch(() => ({ ok: false }));
};
const dayJa = (d) => { const [y, m, dd] = d.split('-').map(Number); return `${m}月${dd}日(${'日月火水木金土'[new Date(Date.UTC(y, m - 1, dd)).getUTCDay()]})`; };
const el = (tag, attrs = {}, ...kids) => { const e = document.createElement(tag); for (const [k, v] of Object.entries(attrs)) { if (k === 'text') e.textContent = v ?? ''; else if (k.startsWith('on')) e.addEventListener(k.slice(2), v); else e.setAttribute(k, v); } kids.flat().forEach((k) => k !== null && k !== undefined && k !== false && k !== '' && e.append(k)); return e; };
const feeNote = (fee, what) => fee ? el('p', { class: 'tt-mine-fee', text: `ご予約の前々日14:00を過ぎているため、${what}の料金として${fee}がかかります（次回ご来院時にお支払いください）。` }) : null;
/**
 * キャンセル・日程変更の料金がかかるときは、文言と同意のチェックを出し、チェックするまで確定のボタンを押せない（院長 12/23）。
 * 料金がなければ null。btn の押せる・押せないは ok()（ほかの条件）とチェックの両方で決める
 */
function feeGate(fee, what, btn, ok = () => true) {
  const sync = () => { btn.disabled = !(ok() && (!fee || cb.checked)); };
  const cb = el('input', { type: 'checkbox' });
  cb.addEventListener('change', sync);
  btn.dataset.agreeFee = fee ? '1' : '';
  btn.feeOk = () => !fee || cb.checked;
  btn.feeSync = sync;
  sync();
  if (!fee) return null;
  return el('div', { class: 'tt-fee-gate' }, feeNote(fee, what), el('label', { class: 'tt-fee-agree' }, cb, el('span', { text: `${what}の料金（${fee}）がかかることに同意します` })));
}
async function loadMine() {
  const box = document.querySelector('#my-bookings');
  const list = document.querySelector('#my-list');
  if (!box || !idToken) return;
  const d = await post({ action: 'mine' });
  const items = Array.isArray(d.items) ? d.items : [];
  box.hidden = items.length === 0;
  fill(list, ...items.map(card));
}
const reloadList = () => (form.dataset.mine ? loadVisits() : loadMine());

// ---- リッチメニューの「予約の変更・キャンセル」（?mine=1。院長 12/10） ----
// Web の予約は今までどおり変更・取り消し、院内などほかの入口の予約は取り消しだけ。LINE が患者に紐付いていなければ、本人に確かめてもらう
async function loadVisits() {
  const box = document.querySelector('#my-bookings');
  const list = document.querySelector('#my-list');
  if (!box || !idToken) return;
  box.hidden = false;
  fill(list, el('p', { text: 'ご予約を確認しています…' }));
  const d = await post({ action: 'visits' });
  if (!d.ok) return fill(list, el('p', { class: 'tt-mine-err', text: d.message || '読み込めませんでした。お手数ですが、LINE のトークでご連絡ください。' }));
  const items = Array.isArray(d.items) ? d.items : [];
  const head = items.length ? null : el('p', { text: d.linked ? '現在、これからのご予約はありません。' : 'ご予約を表示するため、はじめに一度だけご本人の確認をお願いします。' });
  fill(list, head, ...items.map((it) => (it.kind === 'visit' ? visitCard(it) : card(it))), linkBox(!d.linked));
}
/** 本人の確認（カナ・生年月日・電話番号）。紐付けがなければ開いた形、あれば「表示されないご予約がある方」から開く */
function linkBox(open) {
  const area = el('div', { class: 'tt-mine-area' });
  const kana = el('input', { type: 'text', maxlength: '60', autocomplete: 'off', placeholder: '例：イシダ ハナコ' });
  const birth = el('input', { type: 'date', min: '1900-01-01' });
  const phone = el('input', { type: 'tel', maxlength: '20', inputmode: 'tel', placeholder: '例：09012345678' });
  // 診察券番号も（院長 12/17：家族の予約を探すときの確かめを1段階強く）
  const card = el('input', { type: 'text', maxlength: '12', inputmode: 'numeric', autocomplete: 'off', placeholder: '例：12345' });
  const go = el('button', { type: 'button', class: 'submit-button', text: '確認する', onclick: async (e) => {
    if (!kana.value.trim() || !birth.value || !phone.value.trim()) return fill(area, el('p', { class: 'tt-mine-err', text: 'カナ・生年月日・電話番号をご入力ください。' }));
    e.target.disabled = true;
    const r = await post({ action: 'linkSelf', kana: kana.value, birthDate: birth.value, phone: phone.value, cardNo: card.value });
    e.target.disabled = false;
    if (r.ok) { fill(area, el('p', { class: 'tt-mine-ok', text: `${r.name} 様のご登録を確認しました。` })); return setTimeout(loadVisits, 1500); }
    fill(area, el('p', { class: 'tt-mine-err', text: r.error === 'other_line'
      ? 'この方のご登録には、別の LINE が使われています。お手数ですが、LINE のトークでご連絡ください。'
      : r.error === 'needcard'
        ? '当院にご来院のことがある方は、診察券番号もご入力ください。'
        : r.error === 'nocard'
        ? '診察券番号がまだ登録されていないため、ここでは確認できません。お手数ですが、LINE のトークでご連絡ください。'
        : (r.message || 'ご登録の内容と一致しませんでした。カナ・生年月日・電話番号・診察券番号をお確かめください。分からないときは、LINE のトークでご連絡ください。') }));
  } });
  const fields = el('div', { class: 'tt-mine-link' },
    el('p', { class: 'tt-mine-note', text: 'ご来院時にご登録いただいた内容をご入力ください（はじめの一度だけです。次からは自動で表示されます）。' }),
    el('label', { class: 'field' }, el('span', { text: 'お名前（カナ）' }), kana),
    el('label', { class: 'field' }, el('span', { text: '生年月日' }), birth),
    el('label', { class: 'field' }, el('span', { text: '電話番号' }), phone),
    el('label', { class: 'field' }, el('span', { text: '診察券番号（はじめてご来院の方は空欄のままで）' }), card),
    go, area);
  window.birthInput?.(birth); // 数字で直接入力もできる（院長 12/17）
  if (open) return fields;
  fields.hidden = true;
  const more = el('button', { type: 'button', class: 'secondary-button', text: '表示されないご予約がある方（ご家族の分など）', onclick: () => { fields.hidden = false; more.hidden = true; } });
  return el('div', {}, more, fields);
}
/**
 * 日時の変更：空いている日をカレンダーで選び、時刻を選ぶ（院長 12/16）。skip(day, t) が true の時刻（今の予約）は出さない。
 * 選んだら onPick(day, t, confirmBox)
 */
function slotPicker(slots, skip, onPick) {
  const days = Object.keys(slots || {}).filter((d) => (slots[d] || []).some((t) => !skip(d, t))).sort();
  const box = el('div', { class: 'tt-mini' });
  if (!days.length) return null;
  const head = el('div', { class: 'tt-mini-head' });
  const grid = el('div', { class: 'tt-mini-grid' });
  const times = el('div', { class: 'tt-mine-times' });
  const confirm = el('div');
  let cur = new Date(`${days[0]}T00:00:00`);
  cur = new Date(cur.getFullYear(), cur.getMonth(), 1);
  let chosen = '';
  const isoOf = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const first = new Date(`${days[0]}T00:00:00`);
  const last = new Date(`${days[days.length - 1]}T00:00:00`);
  const pickDay = (day) => {
    chosen = day;
    draw();
    fill(times, ...(slots[day] || []).filter((t) => !skip(day, t)).map((t) => el('button', { type: 'button', class: 'pill-button', text: t, onclick: () => onPick(day, t, confirm) })));
    fill(confirm);
  };
  const draw = () => {
    const y = cur.getFullYear();
    const m = cur.getMonth();
    const prev = el('button', { type: 'button', class: 'tt-mini-nav', text: '‹', 'aria-label': '前の月', onclick: () => { cur = new Date(y, m - 1, 1); draw(); } });
    const next = el('button', { type: 'button', class: 'tt-mini-nav', text: '›', 'aria-label': '次の月', onclick: () => { cur = new Date(y, m + 1, 1); draw(); } });
    prev.disabled = y * 12 + m <= first.getFullYear() * 12 + first.getMonth();
    next.disabled = y * 12 + m >= last.getFullYear() * 12 + last.getMonth();
    fill(head, prev, el('strong', { text: `${y}年 ${m + 1}月` }), next);
    const cells = ['日', '月', '火', '水', '木', '金', '土'].map((w) => el('span', { class: 'tt-mini-w', text: w }));
    for (let i = 0; i < new Date(y, m, 1).getDay(); i += 1) cells.push(el('span'));
    for (let d = 1; d <= new Date(y, m + 1, 0).getDate(); d += 1) {
      const day = isoOf(new Date(y, m, d));
      const ok = days.includes(day);
      const b = el('button', { type: 'button', class: day === chosen ? 'selected' : '', text: String(d), onclick: () => pickDay(day) });
      b.disabled = !ok;
      cells.push(b);
    }
    fill(grid, ...cells);
  };
  draw();
  box.append(el('p', { class: 'tt-mine-note', text: '変更できる日を選んでください（色の付いた日がご予約いただける日です）。' }), head, grid, times, confirm);
  return box;
}

/** 院内・予約申請で入ったご予約：日時の変更（空きから選ぶ。院長 12/16）と取り消し */
function visitCard(it) {
  const area = el('div', { class: 'tt-mine-area' });
  const msg = (text, bad = false) => fill(area, el('p', { class: bad ? 'tt-mine-err' : 'tt-mine-ok', text }));
  const cancelBtn = el('button', { type: 'button', class: 'secondary-button', text: '取り消す', onclick: () => {
    const reason = el('textarea', { class: 'tt-mine-reason', maxlength: '200', rows: '3', placeholder: '例：体調不良のため、仕事の都合がつかなくなったため など' });
    const go = el('button', { type: 'button', class: 'submit-button tt-mine-danger', text: '取り消す', disabled: true, onclick: async (e) => {
      if (!reason.value.trim()) return msg('キャンセルの理由をご入力ください。', true);
      e.target.disabled = true;
      const r = await post({ action: 'cancelVisit', ids: it.ids, reason: reason.value.trim(), agreeFee: !!it.fee });
      if (!r.ok) { e.target.disabled = false; return msg(r.message || '取り消せませんでした。LINE のトークでご連絡ください。', true); }
      await tellClinic(r.chatText);
      msg('ご予約を取り消しました。LINE にご連絡をお送りしました。');
      setTimeout(reloadList, 2500);
    } });
    const gate = feeGate(it.fee, 'キャンセル', go, () => !!reason.value.trim());
    reason.addEventListener('input', () => go.feeSync());
    fill(area, el('p', { text: 'このご予約を取り消しますか？' }), el('label', { class: 'field' }, el('span', { text: 'キャンセルの理由（必須）' }), reason), gate, go);
  } });
  const changeBtn = el('button', { type: 'button', class: 'secondary-button', text: '日時を変更', onclick: async () => {
    fill(area, el('div', { class: 'tt-loading', role: 'status' }, el('span', { class: 'tt-spin', 'aria-hidden': 'true' }), el('span', { text: '空いている日時を探しています…' })));
    const d = await post({ action: 'visitSlots', ids: it.ids });
    if (!d.ok) return msg(d.message || 'ただいま日時の変更ができません。LINE のトークでご連絡ください。', true);
    const picker = slotPicker(d.slots, (day, t) => day === it.date && t === it.time, (day, t, confirm) => {
      const go = el('button', { type: 'button', class: 'submit-button', text: 'この日時に変更する', onclick: async (e) => {
          e.target.disabled = true;
          const r = await post({ action: 'moveVisit', ids: it.ids, date: day, time: t, agreeFee: !!it.fee && day !== it.date });
          if (!r.ok) { e.target.disabled = false; return msg(r.error === 'slot_taken' ? 'その時刻は埋まってしまいました。もう一度お選びください。' : (r.message || '変更できませんでした。LINE のトークでご連絡ください。'), true); }
          await tellClinic(r.chatText);
          msg(`${dayJa(day)} ${t} に変更しました。確定のご連絡を LINE にお送りしました。`);
          setTimeout(reloadList, 2500);
        } });
      fill(confirm, el('p', { text: `${dayJa(it.date)} ${it.time} → ${dayJa(day)} ${t} に変更します。` }), feeGate(day === it.date ? '' : it.fee, '日程変更', go), go);
    });
    if (!picker) return msg('ほかに選べる日時がありません。LINE のトークでご連絡ください。', true);
    fill(area, picker);
  } });
  return el('div', { class: 'tt-mine-card' },
    el('p', { class: 'tt-mine-when', text: `${dayJa(it.date)} ${it.time}〜${it.name ? `　${it.name} 様` : ''}` }),
    it.label ? el('p', { class: 'tt-mine-what', text: it.label }) : null,
    el('div', { class: 'tt-mine-btns' }, changeBtn, cancelBtn), area);
}
function card(it) {
  const area = el('div', { class: 'tt-mine-area' });
  const msg = (text, bad = false) => fill(area, el('p', { class: bad ? 'tt-mine-err' : 'tt-mine-ok', text }));
  const changeBtn = el('button', { type: 'button', class: 'secondary-button', text: '日時を変更', onclick: async () => {
    fill(area, el('div', { class: 'tt-loading', role: 'status' }, el('span', { class: 'tt-spin', 'aria-hidden': 'true' }), el('span', { text: '空いている日時を探しています…' })));
    const d = await post({ action: 'changeSlots', bookingId: it.id });
    if (!d.ok) return msg(d.message || 'ただいま日時の変更ができません。LINE でご連絡ください。', true);
    const picker = slotPicker(d.slots, (day, t) => day === it.date && t === it.time, (day, t, confirm) => {
      const go = el('button', { type: 'button', class: 'submit-button', text: 'この日時に変更する', onclick: async (e) => {
          e.target.disabled = true;
          const r = await post({ action: 'change', bookingId: it.id, date: day, time: t, agreeFee: !!it.fee && day !== it.date });
          if (!r.ok) { e.target.disabled = false; return msg(r.error === 'slot_taken' ? 'その時刻は埋まってしまいました。もう一度お選びください。' : (r.message || '変更できませんでした。LINE でご連絡ください。'), true); }
          await tellClinic(r.chatText);
          msg(`${dayJa(day)} ${t} に変更しました。確定のご連絡を LINE にお送りしました。`);
          setTimeout(reloadList, 2500);
        } });
      fill(confirm, el('p', { text: `${dayJa(it.date)} ${it.time} → ${dayJa(day)} ${t} に変更します。` }), feeGate(day === it.date ? '' : it.fee, '日程変更', go), go);
    });
    if (!picker) return msg('ほかに選べる日時がありません。LINE でご連絡ください。', true);
    fill(area, picker);
  } });
  const cancelBtn = el('button', { type: 'button', class: 'secondary-button', text: '取り消す', onclick: () => {
    // キャンセルの理由は必須（院長 12/10）
    const reason = el('textarea', { class: 'tt-mine-reason', maxlength: '200', rows: '3', placeholder: '例：体調不良のため、仕事の都合がつかなくなったため など' });
    const go = el('button', { type: 'button', class: 'submit-button tt-mine-danger', text: '取り消す', disabled: true, onclick: async (e) => {
        if (!reason.value.trim()) return msg('キャンセルの理由をご入力ください。', true);
        e.target.disabled = true;
        const r = await post({ action: 'cancel', bookingId: it.id, reason: reason.value.trim(), agreeFee: !!it.fee });
        if (!r.ok) { e.target.disabled = false; return msg(r.message || '取り消せませんでした。LINE でご連絡ください。', true); }
        await tellClinic(r.chatText);
        msg('ご予約を取り消しました。LINE にご連絡をお送りしました。');
        setTimeout(reloadList, 2500);
      } });
    const gate = feeGate(it.fee, 'キャンセル', go, () => !!reason.value.trim());
    reason.addEventListener('input', () => go.feeSync());
    fill(area,
      el('p', { text: 'このご予約を取り消しますか？' }),
      el('label', { class: 'field' }, el('span', { text: 'キャンセルの理由（必須）' }), reason),
      gate,
      go,
    );
  } });
  // 内容も変える：元の予約の内容を入れて下のフォームを開く（院長 11/29）
  const fullBtn = el('button', { type: 'button', class: 'secondary-button', text: '内容も変更', onclick: async () => {
    fill(area, el('p', { text: 'ご予約の内容を読み込んでいます…' }));
    const d = await post({ action: 'changeLoad', bookingId: it.id });
    if (!d.ok) return msg(d.message || '読み込めませんでした。LINE でご連絡ください。', true);
    fill(area);
    startChange(it, d);
  } });
  // ?mine=1 で、予約の受け付けを止めているとき（フォームが使えない）は「内容も変更」を出さない
  const full = form.dataset.mine && !form.dataset.canBook ? null : fullBtn;
  return el('div', { class: 'tt-mine-card' }, el('p', { class: 'tt-mine-when', text: `${dayJa(it.date)} ${it.time}〜` }), el('p', { class: 'tt-mine-what', text: it.label }), el('div', { class: 'tt-mine-btns' }, changeBtn, full, cancelBtn), area);
}

// ---- 内容も変える（院長 11/29）：フォームに元の内容を入れ、空き時刻は元の予約を空いているものとして読む ----
let changing = null;
function setIn(name, value, root = form) {
  const els = [...root.querySelectorAll(`[name="${name}"]`)];
  if (!els.length || value === undefined || value === null) return;
  els.forEach((x) => {
    if (x.type === 'radio') x.checked = String(x.value) === String(value);
    else if (x.type === 'checkbox') x.checked = Array.isArray(value) ? value.map(String).includes(x.value) : String(x.value) === String(value);
    else x.value = String(value);
  });
  els[0].dispatchEvent(new Event('change', { bubbles: true }));
}
function fillFrom(input) {
  ['clinicVisit', 'insuranceHistory', 'referrer', 'name', 'kana', 'birthDate', 'patientSex', 'phone', 'email', 'notes'].forEach((k) => setIn(k, input[k] ?? ''));
  entries().forEach((en) => en.remove());
  const list = Array.isArray(input.entries) ? input.entries : [{ ...input, kind: input.item ? `m:${input.item}` : input.kind, sameDay: '有' }];
  for (const e of list) {
    const en = addEntry();
    if (!en) break;
    const nm = (k) => `${k}__${en.dataset.n}`;
    const kindInput = [...en.querySelectorAll(`input[name="${nm('kind')}"]`)].find((x) => x.value === String(e.kind || ''));
    const cat = kindInput?.closest('label[data-cat]')?.dataset.cat;
    if (cat) setIn(nm('cat'), cat, en);
    setIn(nm('kind'), e.kind, en);
    setIn(nm('sameDay'), e.sameDay, en);
    if (e.status) setIn(nm('status'), e.status, en);
    if (e.group !== undefined && e.group !== null && e.group !== '') setIn(nm('group'), e.group, en);
    if (Array.isArray(e.parts)) setIn(nm('parts'), e.parts.map(String), en);
    for (const k of ['anesthesiaType', 'cream', 'sex', 'needleAnes', 'color', 'anesthesia', 'part']) if (e[k]) setIn(nm(k), e[k], en);
    for (const k of ['count', 'countVio', 'countOther']) if (Number(e[k]) > 0) setIn(nm(k), e[k], en);
    (Array.isArray(e.rects) ? e.rects : []).forEach(([a, b], i) => { setIn(nm(`r${i}a`), a, en); setIn(nm(`r${i}b`), b, en); });
  }
  syncInputs();
}
function startChange(it, d) {
  changing = { id: it.id };
  form.hidden = false;
  fillFrom(d.input || {});
  document.querySelector('#change-text').textContent = `${dayJa(d.date)} ${d.time}〜 ${d.label} のご予約を変更します。内容と日時を選び直して、いちばん下の「この内容で変更する」を押してください。元のご予約は、変更が確定したときに取り消されます。`;
  const fee = document.querySelector('#change-fee');
  fee.textContent = d.fee ? `ご予約の前々日14:00を過ぎているため、別の日への変更は日程変更の料金として${d.fee}がかかります（次回ご来院時にお支払いください）。同じ日の中で時間だけ変える場合はかかりません。` : '';
  fee.hidden = !d.fee;
  // 料金がかかるときは同意のチェック（院長 12/23）
  changing.fee = d.fee || '';
  changing.date = d.date;
  const fa = document.querySelector('#change-fee-agree');
  if (fa) {
    fa.hidden = !d.fee;
    fa.querySelector('span').textContent = `日程変更の料金（${d.fee}）がかかることに同意します`;
    fa.querySelector('input').checked = false;
  }
  document.querySelector('#change-banner').hidden = false;
  submit.textContent = 'この内容で変更する';
  form.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
document.querySelector('#change-stop')?.addEventListener('click', () => location.reload());
document.querySelector('#date-undecided')?.addEventListener('click', () => {
  undecided = !undecided;
  if (undecided) {
    selected = '';
    form.querySelectorAll('input[name="time"]').forEach((x) => { x.checked = false; });
  }
  render();
});

// 分類を選ぶと、その分類の施術だけを出す（ほかの分類で選んでいた施術は外す）
function syncCats(en) {
  // 初診の方には、再診だけのメニュー（モニター終了後の経過診察・お薬の再診など）を出さない（院長 12/8）
  const initial = val('clinicVisit') === 'initial';
  const repeatOnly = (l) => { const i = l.querySelector('input'); return i?.value.startsWith('m:') && i.dataset.first !== '1'; };
  const cats = R(en, 'cats');
  if (!cats) {
    R(en, 'kinds').querySelectorAll('label[data-cat]').forEach((l) => {
      l.hidden = initial && repeatOnly(l);
      const input = l.querySelector('input');
      if (l.hidden && input.checked) input.checked = false;
    });
    return;
  }
  const cat = ev(en, 'cat');
  const sub = R(en, 'sub');
  sub.hidden = !cat;
  R(en, 'cat-note').hidden = !!cat;
  if (cat) {
    R(en, 'sub-title').textContent = `「${cat}」の施術を選んでください`;
    // 囲みの上の三角を、押した分類の下に合わせる（どこから開いたか分かるように）
    const lab = inputs(en, 'cat').find((x) => x.checked)?.closest('label');
    if (lab) sub.style.setProperty('--arrow', `${lab.offsetLeft - sub.offsetLeft + lab.offsetWidth / 2 - 8}px`);
  }
  R(en, 'kinds').querySelectorAll('label[data-cat]').forEach((l) => {
    const show = l.dataset.cat === cat && !(initial && repeatOnly(l));
    l.hidden = !show;
    const input = l.querySelector('input');
    if (!show && input.checked) input.checked = false;
  });
}

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  const fd = new FormData(form);
  const body = Object.fromEntries(['clinicVisit', 'insuranceHistory', 'referrer', 'name', 'kana', 'birthDate', 'patientSex', 'phone', 'email', 'notes', 'website'].map((k) => [k, String(fd.get(k) || '')]));
  body.lineName = lineName;
  // 同意事項：3つの項目すべてにチェック（院長 11/21）
  body.agree = agreeItems().every((x) => x.checked);
  const list = entries();
  // 初診の方の「当日施術の希望」は、施術ごとの希望から（1つでも有なら有）
  body.sameDayTreatment = list.some((en) => sameDay(en) === '有') ? '有' : '無';
  if (isZo()) {
    // ゼオスキンのカウンセリング（ご来院）：カウンセリングのメニュー1つ。注文番号・ご相談内容・共同利用の同意
    Object.assign(body, { item: zoItem, visit: 'first', kind: '', anesthesia: '', color: '', rects: [], sameDayTreatment: '無',
      orderNo: String(fd.get('orderNo') || ''), counselingNotes: String(fd.get('counselingNotes') || ''), jointUseConsent: fd.get('jointUseConsent') === 'agreed' ? 'agreed' : '' });
  } else if (singleMode()) {
    // 施術が1つで当日施術あり：今までどおりの形で送る
    const en = list[0];
    const item = itemOf(en);
    const eb = entryBody(en);
    Object.assign(body, eb, { visit: visitOf(en), anesthesiaType: eb.anesthesiaType || '' });
    if (item) {
      body.item = item.value.slice(2);
      body.kind = '';
      body.anesthesia = '';
      body.color = '';
      body.rects = [];
    } else {
      body.item = '';
    }
  } else {
    body.entries = list.map(entryBody);
  }
  body.date = undecided ? '' : selected;
  body.time = undecided ? '' : String(fd.get('time') || '');
  if (undecided) body.dateUndecided = '1';
  if (idToken) body.idToken = idToken;
  if (changing) { body.action = 'changeFull'; body.bookingId = changing.id; body.agreeFee = !!document.querySelector('#change-fee-agree input')?.checked; }
  const local = [];
  if (!body.clinicVisit) local.push(LABELS.clinicVisit);
  else if (body.clinicVisit === 'initial' && !body.insuranceHistory) local.push(LABELS.initialInfo);
  if (isZo() && body.jointUseConsent !== 'agreed') local.push(LABELS.jointUseConsent);
  if (!isZo()) list.forEach((en, i) => {
    const head = list.length > 1 ? `施術${i + 1}：` : '';
    const item = itemOf(en);
    if (!kindOf(en)) { local.push(head + LABELS.kind); return; }
    if (!sameDay(en)) { local.push(head + LABELS.sameDay); return; }
    if (sameDay(en) === '有' && body.clinicVisit === 'returning' && !ev(en, 'status')) { local.push(head + LABELS.status); return; }
    if (en.dataset.ok !== '1') { local.push(head + (R(en, 'visit-note').textContent || LABELS.visit)); return; }
    if (item?.dataset.free === '1' && !ev(en, 'wish').trim()) { local.push(head + LABELS.wish); return; }
    if (item?.dataset.iso === '1' && visitOf(en) === 'first' && (!/^\d{2,3}(\.\d)?$/.test(ev(en, 'weight').normalize('NFKC').trim()) || !ev(en, 'lastBlood').trim())) { local.push(head + LABELS.iso); return; }
    if (sameDay(en) === '無' || !body.clinicVisit) return;
    if (!item && !rects(en).length) local.push(head + LABELS.area);
    else if (item && !entryReady(en)) local.push(head + (item.dataset.flow === '1' ? LABELS.flow : item.dataset.needle === '1' ? (needleTotal(en) > 0 ? LABELS.needle : LABELS.needleCount) : item.dataset.cream === '1' && !ev(en, 'cream') ? LABELS.cream : item.dataset.count === '1' ? LABELS.count : LABELS.parts));
  });
  if (!undecided && (!body.date || !body.time)) local.push(LABELS.slot);
  // 姓と名の間にスペースのあるフルネーム・カタカナのフリガナ（院長 12/24）。前の予約の日時だけ変えるときはサーバーが判断
  const parts = (v) => v.replace(/\u3000/g, ' ').trim().split(/\s+/).filter(Boolean);
  const kanaOk = (v) => parts(v).length >= 2 && parts(v).every((p) => /^[\u30A1-\u30F6\u30FC\u30FB\u3041-\u3096\uFF66-\uFF9F]+$/.test(p));
  if (parts(body.name).length < 2) local.push(LABELS.name);
  if (!kanaOk(body.kana)) local.push(LABELS.kana);
  if (!body.birthDate) local.push(LABELS.birthDate);
  if (changing?.fee && body.date !== changing.date && !document.querySelector('#change-fee-agree input')?.checked) local.push(`日程変更の料金（${changing.fee}）がかかることへの同意のチェックを入れてください`);
  if (!body.patientSex) local.push(LABELS.patientSex);
  if (!/^0\d{9,10}$/.test(body.phone.replace(/[-ー\s]/g, ''))) local.push(LABELS.phone);
  if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(body.email.trim())) local.push(LABELS.email);
  if (!body.agree) local.push(LABELS.agree);
  // 必須の項目が足りなければ送らない（院長 11/20）
  if (local.length) { showErrors(local, '入力されていない必須項目があります'); return; }
  errorBox.hidden = true;
  submit.disabled = true;
  submit.textContent = '送信中…';
  try {
    const res = await fetch('./api.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ...body, ...demoBody() }) });
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.ok) {
      form.hidden = true;
      document.querySelector('#done').hidden = false;
      document.querySelector('#my-bookings').hidden = true;
      if (changing) document.querySelector('#done-title').textContent = 'ご予約を変更しました';
      // その他（水曜・祝日）：予約ではなくご相談の申請として受け付けた（院長 12/8）
      if (data.request) {
        tellClinic(data.chatText);
        document.querySelector('#done-title').textContent = 'ご相談の申請を受け付けました';
        // まだ予約ではないことを、ワインレッドの太字で（院長 12/11）。ご来院前のお願い・キャンセル規定は出さない（予約が取れたと勘違いしないように）
        const when = document.querySelector('#done-when');
        const pending = document.createElement('strong');
        pending.className = 'tt-pending';
        pending.textContent = 'まだご予約は確定していません。内容を確認のうえ、当院からご連絡いたします。';
        when.replaceChildren(`ご希望の日時：${undecided ? '日付未定' : `${ja(body.date)} ${body.time}`}`, document.createElement('br'), pending);
        document.querySelector('#done-mail').textContent = '';
        const visitBox = document.querySelector('#done .tt-visit');
        if (visitBox) visitBox.hidden = true;
        if (data.demo) {
          const box = document.querySelector('#demo-result');
          box.querySelector('[data-r="segs"]').textContent = '（予約表には入れず、予約申請の受付箱に入ります）';
          box.querySelector('[data-r="msg"]').textContent = data.demoMessage || '';
          box.hidden = false;
        }
        window.scrollTo({ top: 0, behavior: 'smooth' });
        return;
      }
      // 本人の LINE から院へ【予約しました】（未読になり、トークの一覧の上に来る。院長 12/11）。院からの確定の連絡は数秒あとに届く
      await tellClinic(data.chatText);
      // ご来院前のお願い：選んだ日曜メニューの案内（タトゥー・アートメイクは産毛の案内）
      const before = document.querySelector('#done-before');
      const notes = isZo() ? [] : [...new Set(list.map((en) => (isRemoval(en) ? before?.dataset.shave || '' : itemOf(en)?.dataset.note || '')).filter(Boolean))];
      if (before) {
        before.textContent = notes.join('\n');
        before.hidden = notes.length === 0;
      }
      document.querySelector('#done-when').textContent = `${ja(body.date)} ${body.time}〜${data.end || ''}（${data.duration || ''}）。${body.time} にご来院ください`;
      document.querySelector('#done-mail').textContent = data.lined
        ? 'LINE に、ご予約の内容をお送りしました。'
        : data.mailed
          ? 'ご入力のメールアドレスに、ご予約の内容をお送りしました。'
          : 'ご予約の内容をお送りできませんでした。ご予約は承っております。';
      if (data.questionnaire) {
        document.querySelector('#done-q-link').href = data.questionnaire;
        document.querySelector('#done-q').hidden = false;
      }
      // デモ：入るはずだった枠と、患者さんに届くはずの文を出す（予約表には入っていない）
      if (data.demo) {
        document.querySelector('#done-title').textContent = 'デモ：ここまでで予約は完了の画面です（予約表には入っていません）';
        document.querySelector('#done-mail').textContent = '';
        const box = document.querySelector('#demo-result');
        box.querySelector('[data-r="segs"]').textContent = (data.demoSegments || []).join('\n') || '（枠なし）';
        box.querySelector('[data-r="msg"]').textContent = data.demoMessage || '（連絡の文なし）';
        box.hidden = false;
      }
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }
    if (data.error === 'slot_taken') {
      await load();
      showErrors(['選んだ時刻は、先にご予約が入りました。別の日時をお選びください']);
    } else if (data.error === 'invalid') {
      showErrors((data.fields || []).map((f) => LABELS[f]).filter(Boolean), '入力されていない必須項目があります');
    } else if (data.error === 'rate_limited') {
      showErrors(['送信が続いたため、しばらく受け付けられません。時間をおいてお試しください']);
    } else if (data.error === 'insurance') {
      showErrors(['ご相談の内容が保険診療にあたる可能性があるため、このご予約はお受けできません。保険診療（予約不可、当日受付順）をご受診ください。ご不明な点は当院の LINE にお送りください']);
    } else if (data.error === 'contact_us') {
      showErrors(['ご予約を受け付けられませんでした。お手数ですが、当院の LINE からご連絡ください']);
    } else if (data.error === 'friend_required') {
      showErrors(['当院の LINE 公式アカウントの友だち追加をお願いします。追加してから、もう一度「この内容で予約する」を押してください']);
    } else if (data.error === 'line_required') {
      showErrors([`${dayWord}ご予約は LINE からお願いしております。LINE で開き直してください`]);
    } else if (data.error === 'line_auth') {
      showErrors(['LINE の確認ができませんでした。お手数ですが、LINE で開き直してください']);
    } else if (data.error === 'closed') {
      showErrors(['現在、ご予約は受け付けておりません']);
    } else {
      showErrors(['送信できませんでした。時間をおいてお試しください']);
    }
  } catch (_) {
    showErrors(['送信できませんでした。通信の状態をご確認ください']);
  } finally {
    submit.disabled = false;
    submit.textContent = changing ? 'この内容で変更する' : 'この内容で予約する';
  }
});

document.querySelector('#prev-month').addEventListener('click', () => move(-1));
document.querySelector('#next-month').addEventListener('click', () => move(1));
document.querySelector('[name="birthDate"]').max = iso(new Date());
addEntry();

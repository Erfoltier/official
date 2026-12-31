// LINE 公式アカウントの管理画面（chat.line.biz）で開いたチャットを、LANE RESERVE の患者に結びつける手がかりを送る。
// 送るのは「チャットの番号・トークに出ている予約申請ID・見出しの名前・プロフィール画像の見た目の指紋」だけ。トークの本文は送らない。
// 管理画面の作りに左右されにくいよう、チャット一覧の列より右（トーク欄）にあるものだけを見る
let lastKey = "";

const PIC = /profile\.line-scdn\.net\/([A-Za-z0-9_-]{10,200})/;
function collect() {
  const m = location.pathname.match(/^\/(U[0-9a-f]{32})\/chat\/(U[0-9a-f]{32})/i);
  if (!m) return null;
  // 相手のアイコン：左のチャット一覧はいろいろな人のアイコンが縦に並ぶ列、その右がトーク欄で、相手の発言の横に
  // 相手のアイコンが出る。チャット一覧の列の右側で、いちばん左にあるアイコンを使う（右側の情報欄や院のアイコンは拾わない）。
  // 指紋は background.js で作る
  const all = [...document.querySelectorAll("img")].filter((i) => PIC.test(i.src) && i.getBoundingClientRect().width > 0);
  const cols = {};
  for (const i of all) {
    const k = Math.round(i.getBoundingClientRect().left / 50);
    (cols[k] = cols[k] || new Set()).add(i.src);
  }
  const listCol = Object.keys(cols).sort((x, y) => cols[y].size - cols[x].size)[0];
  // チャット一覧の右端：アイコンの列だけでなく、その横の名前・最後のメッセージ（ほかの患者の申請IDが出る）まで含む枠の右端。
  // 一覧のアイコンをすべて含むいちばん内側の枠を一覧とみなす
  let listRight = window.innerWidth * 0.3;
  if (listCol !== undefined && cols[listCol].size >= 3) {
    const listIcons = all.filter((i) => Math.round(i.getBoundingClientRect().left / 50) === +listCol);
    listRight = Math.max(...listIcons.map((i) => i.getBoundingClientRect().right));
    let box = listIcons[0].parentElement;
    while (box && box !== document.body && !listIcons.every((i) => box.contains(i))) box = box.parentElement;
    if (box && box !== document.body) {
      const r = box.getBoundingClientRect().right;
      if (r < window.innerWidth * 0.6) listRight = Math.max(listRight, r);
    }
  }
  const icons = all.filter((i) => i.getBoundingClientRect().left > listRight + 10);
  const minLeft = Math.min(...icons.map((i) => i.getBoundingClientRect().left));
  const count = {};
  for (const i of icons) if (i.getBoundingClientRect().left <= minLeft + 40 && i.getBoundingClientRect().left < window.innerWidth * 0.6) count[i.src] = (count[i.src] || 0) + 1;
  const iconUrl = Object.keys(count).sort((a, b) => count[b] - count[a])[0] || "";
  // 名前は、確実に読める場所がわかるまで送らない（画面上部の院のアカウント名を読まないように）
  const name = "";
  // トーク欄に出ている予約申請ID（相手のアイコンが見えていれば、その左端より右だけ。トークの吹き出しはアイコンの右に出る）
  const talkLeft = iconUrl ? Math.max(listRight + 10, minLeft - 20) : listRight + 10;
  const ids = new Set();
  const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  for (let n = walk.nextNode(); n; n = walk.nextNode()) {
    const found = n.nodeValue.match(/R\d{14}[0-9A-F]{8}/gi);
    const r = found && n.parentElement ? n.parentElement.getBoundingClientRect() : null;
    if (r && r.width > 0 && r.left > talkLeft) found.forEach((s) => ids.add(s.toUpperCase()));
  }
  return { account: m[1], chatId: m[2], name: name.slice(0, 60), iconUrl, requestIds: [...ids].slice(0, 10) };
}

// 管理画面はチャットを切り替えても、ページは読み込み直さず（F5 にならず）、URL が先に変わって中身があとから入れ替わる。
// 1秒ごとに読み、同じ内容が2回続いた（画面が落ち着いた）ときだけ送る。切り替えの途中で前の人のアイコンを送らないように
// 前のチャットで読めたアイコン・予約申請IDが新しいチャットでも見えたら、入れ替わる前の画面の残りとみなして使わない
// （1人に1チャットなので、別のチャットに同じ人のものは出ない）
let pendingKey = "";
let curChat = "";
let prev = { chatId: "", iconUrl: "", ids: [] };
let shown = { chatId: "", iconUrl: "", ids: [] };
// 拡張機能を更新・再読み込みすると、開いたままのタブに前の版のこのプログラムが残り、chrome.runtime が使えなくなる
// （「Cannot read properties of undefined (reading 'sendMessage')」）。そうなったら黙って止まる（タブを開き直すと新しい版が動く）
const alive = () => {
  try {
    return !!chrome.runtime?.id;
  } catch {
    return false;
  }
};
const send = (msg) => {
  try {
    chrome.runtime.sendMessage(msg);
  } catch {
    /* 拡張機能が入れ替わった後 */
  }
};
// 「LINEで連絡」から開いた一覧：一覧の検索欄でその人を探し、1人に決まればその行を押してチャットを開く（院長 12/31）。
// 開いたチャットは、だれを探して開いたか（expectUid）を添えて送る。サーバーは、1人だけだったとき・写真が近いときだけ結びつける
// （次からは「LINEで連絡」で直接開く）。管理画面の作りが変わって検索欄・一覧が見つからなくても、何もしないだけ
const FIND_MS = 3 * 60 * 1000;
const readFind = () => {
  try {
    const f = JSON.parse(sessionStorage.getItem("laneFind") || "null");
    return f && Date.now() - f.at < FIND_MS ? f : null;
  } catch {
    return null;
  }
};
const saveFind = (f) => sessionStorage.setItem("laneFind", JSON.stringify(f));
const norm = (t) => String(t || "").normalize("NFKC").toLowerCase().replace(/\s+/g, "");
const visible = (e) => {
  const r = e.getBoundingClientRect();
  return r.width > 0 && r.height > 0;
};
const chatOf = (href) => (String(href || "").match(/\/chat\/(U[0-9a-f]{32})/i) || [])[1] || "";
const curChatId = () => chatOf(location.pathname);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
// 何をしたかを拡張機能の画面に出す（名前は出さない）
const note = (result, extra = {}) => {
  try {
    chrome.storage.local.set({ find: { at: new Date().toISOString(), result, ...extra } });
  } catch {
    /* 拡張機能が入れ替わった後 */
  }
};

async function findChat() {
  const f = readFind();
  if (!f || f.pick) return;
  f.startChat = curChatId();
  saveFind(f);
  let box = null;
  for (let i = 0; i < 30 && !box; i++) {
    box =
      [...document.querySelectorAll("input")].find(
        (x) => visible(x) && x.getBoundingClientRect().left < window.innerWidth * 0.5 && /検索|search/i.test(`${x.placeholder || ""} ${x.getAttribute("aria-label") || ""} ${x.type}`),
      ) || null;
    if (!box) await sleep(500);
  }
  if (!box) return note("no_search_box");
  // 院で LINE の名前を患者のフルネーム（スペースはあったりなかったり）に変えていることがあるので、フルネームの人を先に選ぶ。
  // 名前を変えても一覧には元の LINE の表示名も出るので、フルネームの人が2人以上なら表示名も合う人に絞る。
  // 検索は1回で済むよう姓だけで探す（スペースの書き方が違っても出る）。出なければ先頭2文字、それでも出なければ表示名
  const full = String(f.f || "").trim();
  const disp = String(f.n || "").trim();
  const want = { full: norm(full), disp: norm(disp) };
  const family = full.split(/[\s\u3000]+/)[0];
  const qs = [...new Set([family && family !== full ? family : full, full.replace(/[\s\u3000]+/g, "").slice(0, 2), disp].filter(Boolean))];
  let rows = [];
  let n = 0;
  for (const q of qs) {
    n++;
    rows = await searchOnce(box, q, want);
    if (!readFind()) return;
    if (rows.some((r) => r.full || r.disp)) break;
  }
  const one = decide(rows);
  const g = readFind();
  if (!g) return;
  if (!one) {
    // 1人に決まらない：出ている一覧から、スタッフが選ぶ（写真が近いときだけ結びつく）
    g.pick = "manual";
    saveFind(g);
    return note(rows.some((r) => r.full || r.disp) ? "many" : "none", { searches: n, rows: rows.length });
  }
  g.pick = "single";
  saveFind(g);
  const before = curChatId();
  press(one.el);
  for (let i = 0; i < 16 && curChatId() === before; i++) await sleep(250);
  const h = readFind();
  if (!h) return;
  // 押してもチャットが変わらない：探す前から開いていたのがその人（または押せなかった）
  h.target = curChatId() !== before ? curChatId() : one.id || before;
  saveFind(h);
  note(curChatId() !== before || one.id === before ? "opened" : "click_failed", { searches: n, rows: rows.length });
}

/** フルネームの合う行が1つ → その行。2つ以上なら、表示名も合う行が1つならその行。フルネームの行がなければ、表示名の合う行が1つならその行 */
function decide(rows) {
  const fulls = rows.filter((r) => r.full);
  const both = fulls.filter((r) => r.disp);
  const disps = rows.filter((r) => r.disp);
  return fulls.length === 1 ? fulls[0] : both.length === 1 ? both[0] : !fulls.length && disps.length === 1 ? disps[0] : null;
}

function typeInto(box, q) {
  box.focus();
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value").set.call(box, q);
  box.dispatchEvent(new Event("input", { bubbles: true }));
  box.dispatchEvent(new Event("change", { bubbles: true }));
  for (const t of ["keydown", "keypress", "keyup"]) box.dispatchEvent(new KeyboardEvent(t, { key: "Enter", code: "Enter", keyCode: 13, bubbles: true }));
}

/** 人が押したのと同じ順にマウスの出来事を送る（管理画面は a のリンクでなく、行を押すとチャットが開く作り） */
function press(el) {
  const r = el.getBoundingClientRect();
  const o = { bubbles: true, cancelable: true, view: window, clientX: r.left + r.width / 2, clientY: r.top + r.height / 2, button: 0 };
  el.dispatchEvent(new PointerEvent("pointerdown", o));
  el.dispatchEvent(new MouseEvent("mousedown", o));
  el.dispatchEvent(new PointerEvent("pointerup", o));
  el.dispatchEvent(new MouseEvent("mouseup", o));
  el.dispatchEvent(new MouseEvent("click", o));
}

/**
 * 一覧（画面の左半分）の行を読む。リンクの作りに頼らず、名前の文字がある所から上へ、高さ 140px までの枠を1行とみなす。
 * 行ごとに、フルネーム・表示名が（スペースを除いて）含まれるか
 */
function listRows(want, box) {
  const half = window.innerWidth * 0.5;
  const seen = new Map();
  const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  for (let t = walk.nextNode(); t; t = walk.nextNode()) {
    const el = t.parentElement;
    if (!el || !t.nodeValue.trim()) continue;
    const r = el.getBoundingClientRect();
    if (!r.width || r.left >= half || r.top < 0 || r.top > window.innerHeight) continue;
    let row = el;
    // アイコン（img）を含むところまで上がれば、それが一覧の1行（アイコンを2つ含む枠＝2行分には上がらない）
    while (
      !row.querySelector("img") &&
      row.parentElement &&
      row.parentElement !== document.body &&
      row.parentElement.getBoundingClientRect().height <= 140 &&
      row.parentElement.querySelectorAll("img").length <= 1 &&
      !row.parentElement.contains(box)
    )
      row = row.parentElement;
    if (row.contains(box) || seen.has(row)) continue;
    const text = norm(row.textContent);
    const a = row.closest('a[href*="/chat/U"]') || row.querySelector('a[href*="/chat/U"]');
    seen.set(row, { el: row, id: a ? chatOf(a.getAttribute("href")) : "", full: !!want.full && text.includes(want.full), disp: !!want.disp && text.includes(want.disp), key: text.slice(0, 40) });
  }
  // 中に別の行を含む枠（一覧全体に近いもの）は外す
  const all = [...seen.values()];
  return all.filter((x) => !all.some((y) => y !== x && x.el.contains(y.el)));
}

/** 1回検索して、一覧が落ち着く（同じ結果が2回続く）のを待ち、行を返す */
async function searchOnce(box, q, want) {
  typeInto(box, q);
  let last = "";
  for (let i = 0; i < 20; i++) {
    await sleep(500);
    const rows = listRows(want, box);
    const key = rows.map((r) => `${r.key}${+r.full}${+r.disp}`).join(",");
    if (i < 2 || key !== last) {
      last = key;
      continue;
    }
    return rows;
  }
  return [];
}

findChat();

const timer = setInterval(() => {
  if (!alive()) {
    clearInterval(timer);
    return;
  }
  const d = collect();
  if (!d) return;
  if (d.chatId !== curChat) {
    // 別の患者のチャットに移った：読み取り中の印を出し、前のチャットの読み取り結果を覚えておく
    if (curChat) prev = shown.chatId === curChat ? shown : { chatId: curChat, iconUrl: "", ids: [] };
    curChat = d.chatId;
    send({ type: "switch" });
  }
  if (prev.chatId && prev.chatId !== d.chatId) {
    if (d.iconUrl && d.iconUrl === prev.iconUrl) d.iconUrl = "";
    d.requestIds = d.requestIds.filter((x) => !prev.ids.includes(x));
  }
  shown = { chatId: d.chatId, iconUrl: d.iconUrl || (shown.chatId === d.chatId ? shown.iconUrl : ""), ids: d.requestIds };
  const key = [d.chatId, d.requestIds.join(","), d.iconUrl, d.name].join("|");
  if (key !== pendingKey) {
    pendingKey = key;
    return;
  }
  // 探して開いたチャットなら、だれを探したかを添える（探す前に開いていたチャットには付けない）
  const f = readFind();
  if (f && f.pick && (f.pick === "single" ? f.target && d.chatId === f.target : d.chatId !== f.startChat)) {
    d.expectUid = f.u;
    d.pick = f.pick === "single" ? "single" : "manual";
  }
  if (key === lastKey && !d.expectUid) return;
  lastKey = key;
  if (d.expectUid) sessionStorage.removeItem("laneFind");
  // 何が読めたか（中身ではなく、あるかないか）を拡張機能の画面に出す
  try {
    chrome.storage.local.set({ scan: { at: new Date().toISOString(), ids: d.requestIds.length, icon: !!d.iconUrl, name: !!d.name } });
  } catch {
    /* 拡張機能が入れ替わった後 */
  }
  send({ type: "learn", data: d });
}, 1000);

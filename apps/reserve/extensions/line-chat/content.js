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
// 「LINEで連絡」から開いた一覧：その人の表示名を一覧の検索欄に入れ、1人だけ出ればそのチャットを開く（院長 12/31）。
// 開いたチャットは、だれを探して開いたか（expectUid）を添えて送る。サーバーは、1人だけだったとき・写真が近いときだけ結びつける。
// 管理画面の作りが変わって検索欄・一覧が見つからなくても、何もしないだけ（表示名は LANE RESERVE がコピー済み）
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
async function findChat() {
  const f = readFind();
  if (!f || f.pick) return;
  f.startChat = curChatId();
  saveFind(f);
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  let box = null;
  for (let i = 0; i < 30 && !box; i++) {
    box =
      [...document.querySelectorAll("input")].find(
        (x) => visible(x) && x.getBoundingClientRect().left < window.innerWidth * 0.5 && /検索|search/i.test(`${x.placeholder || ""} ${x.getAttribute("aria-label") || ""} ${x.type}`),
      ) || null;
    if (!box) await sleep(500);
  }
  if (!box) return;
  // 院で LINE の名前を患者のフルネーム（スペースはあったりなかったり）に変えていることがあるので、フルネームを先に探す。
  // 名前を変えても一覧には元の LINE の表示名も出るので、フルネームで2人以上出たときは表示名も合う人に絞る（院長 12/31）
  const full = String(f.f || "").trim();
  const disp = String(f.n || "").trim();
  const wantFull = norm(full);
  const wantDisp = norm(disp);
  const fullQs = [...new Set([full.replace(/[\s\u3000]+/g, ""), full.replace(/[\s\u3000]+/g, " "), full.replace(/[\s\u3000]+/g, "\u3000")].filter(Boolean))];
  // フルネームは書き方（スペースのあり・なし）ごとに検索し、出た人を合わせてから決める（検索は書き方が違うと出ないため）。
  // それでも出なければ姓だけ（スペースがなければ先頭2文字）で探し、スペースを除いてフルネームが合うかを見る
  const rows = {};
  const run = async (q) => {
    const got = await searchOnce(box, q, wantFull, wantDisp);
    for (const [id, r] of Object.entries(got)) {
      if (!r.full && !r.disp) continue;
      const row = (rows[id] = rows[id] || { full: false, disp: false, q });
      if (r.full && !row.full) row.q = q;
      row.full ||= r.full;
      row.disp ||= r.disp;
    }
    return !!readFind();
  };
  const hasFull = () => Object.values(rows).some((r) => r.full);
  for (const q of fullQs) if (!(await run(q))) return;
  const family = full.split(/[\s\u3000]+/)[0];
  const head = family && family !== full ? family : full.slice(0, 2);
  if (!hasFull() && head && !fullQs.includes(head) && !(await run(head))) return;
  // フルネームでは出ない：LINE の表示名で探す
  if (!hasFull() && disp && !decide(rows) && !(await run(disp))) return;
  const one = decide(rows);
  const g = readFind();
  if (!g) return;
  if (one) {
    g.pick = "single";
    g.target = one;
    saveFind(g);
    // 決めた人が出る検索に戻してから開く
    const q = rows[one].q;
    if (curChatId() !== one) {
      if (box.value !== q) await searchOnce(box, q, wantFull, wantDisp);
      const a = [...document.querySelectorAll('a[href*="/chat/U"]')].find((x) => chatOf(x.getAttribute("href")) === one);
      if (a) a.click();
    }
    return;
  }
  // 1人に決まらない：フルネーム（なければ表示名）で出た一覧から、スタッフが選ぶ（写真が近いときだけ結びつく）
  const back = Object.values(rows)[0]?.q || "";
  if (back && box.value !== back) await searchOnce(box, back, wantFull, wantDisp);
  g.pick = "manual";
  saveFind(g);
}

/** フルネームの合う人が1人 → その人。2人以上なら、表示名も合う人が1人ならその人。フルネームの人がいなければ、表示名の合う人が1人ならその人 */
function decide(rows) {
  const all = Object.entries(rows);
  const fulls = all.filter(([, r]) => r.full);
  const both = fulls.filter(([, r]) => r.disp);
  const disps = all.filter(([, r]) => r.disp);
  const one = fulls.length === 1 ? fulls[0] : both.length === 1 ? both[0] : !fulls.length && disps.length === 1 ? disps[0] : null;
  return one ? one[0] : "";
}

function typeInto(box, q) {
  box.focus();
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value").set.call(box, q);
  box.dispatchEvent(new Event("input", { bubbles: true }));
  box.dispatchEvent(new Event("change", { bubbles: true }));
  for (const t of ["keydown", "keypress", "keyup"]) box.dispatchEvent(new KeyboardEvent(t, { key: "Enter", code: "Enter", keyCode: 13, bubbles: true }));
}

/** 1回検索して、一覧が落ち着く（同じ結果が2回続く）のを待ち、出たチャットごとにフルネーム・表示名が合うかを返す */
async function searchOnce(box, q, wantFull, wantDisp) {
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  typeInto(box, q);
  let last = "";
  for (let i = 0; i < 20; i++) {
    await sleep(500);
    const rows = {};
    for (const a of document.querySelectorAll('a[href*="/chat/U"]')) {
      if (!visible(a) || a.getBoundingClientRect().left >= window.innerWidth * 0.5) continue;
      const id = chatOf(a.getAttribute("href"));
      const t = norm(a.textContent);
      if (!id) continue;
      const row = (rows[id] = rows[id] || { full: false, disp: false });
      row.full ||= !!wantFull && t.includes(wantFull);
      row.disp ||= !!wantDisp && t.includes(wantDisp);
    }
    const key = Object.entries(rows).map(([id, r]) => `${id}${+r.full}${+r.disp}`).join(",");
    if (i < 2 || key !== last) {
      last = key;
      continue;
    }
    return rows;
  }
  return {};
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
  if (f && f.pick && (f.pick === "single" ? d.chatId === f.target : d.chatId !== f.startChat)) {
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

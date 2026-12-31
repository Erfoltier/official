// 拡張機能から LANE RESERVE へ送る（管理画面のページからは直接送れないため、ここで送る）
// 送り先（院の LANE RESERVE のアドレス）は拡張機能の画面で入れる。Chrome の同期で院のパソコンに配る
const LEGACY_SERVER = "https://reserve.ishidahihuka.jp"; // 1.0.9 まで送り先が決め打ちだった院（鍵だけ入っていて送り先が空ならここ）
async function server() {
  const { server, token } = await chrome.storage.sync.get(["server", "token"]);
  if (server) return server;
  if (token) {
    await chrome.storage.sync.set({ server: LEGACY_SERVER });
    return LEGACY_SERVER;
  }
  return "";
}

// 1.0.8 までこのパソコンだけに保存していた鍵を、同期の保存場所へ移す（入れ直し不要）
chrome.storage.local.get(["token"], ({ token }) => {
  if (!token) return;
  chrome.storage.sync.get(["token"], (cur) => {
    if (!cur.token) chrome.storage.sync.set({ token });
    chrome.storage.local.remove("token");
  });
});

function badge(text, color) {
  chrome.action.setBadgeText({ text });
  chrome.action.setBadgeBackgroundColor({ color });
}

/**
 * プロフィール画像の見た目の指紋（dHash）。LANE RESERVE の LineLink::dhash と同じ計算：
 * 64×64 → 9×8 に縮め、各行でとなりより明るいかの 8 ビット × 8 行を16進に。画像そのものは送らない
 */
async function dhash(url) {
  const blob = await (await fetch(url)).blob();
  const bmp = await createImageBitmap(blob);
  const mid = new OffscreenCanvas(64, 64);
  const mc = mid.getContext("2d");
  mc.imageSmoothingQuality = "high";
  mc.drawImage(bmp, 0, 0, 64, 64);
  const small = new OffscreenCanvas(9, 8);
  const sc = small.getContext("2d");
  sc.imageSmoothingQuality = "high";
  sc.drawImage(mid, 0, 0, 9, 8);
  const px = sc.getImageData(0, 0, 9, 8).data;
  let hex = "";
  for (let y = 0; y < 8; y++) {
    const row = [];
    for (let x = 0; x < 9; x++) {
      const i = (y * 9 + x) * 4;
      row.push(0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2]);
    }
    let bits = 0;
    for (let x = 0; x < 8; x++) bits = (bits << 1) | (row[x] < row[x + 1] ? 1 : 0);
    hex += bits.toString(16).padStart(2, "0");
  }
  return hex;
}

// ログイン中の LANE RESERVE のタブ（いま見ているもの・最近見たものから）を通して送る。眠っているタブは飛ばす
async function viaLane(data) {
  const tabs = (await chrome.tabs.query({ url: LEGACY_SERVER + "/*" })).filter((t) => !t.discarded);
  tabs.sort((a, b) => Number(b.active) - Number(a.active) || (b.lastAccessed ?? 0) - (a.lastAccessed ?? 0));
  for (const t of tabs) {
    let r = await chrome.tabs.sendMessage(t.id, { type: "lane-line-learn", data }).catch(() => null);
    if (!r) {
      // 拡張機能を入れる前から開いていたタブには、まだ入っていない
      await chrome.scripting.executeScript({ target: { tabId: t.id }, files: ["lane.js"] }).catch(() => null);
      r = await chrome.tabs.sendMessage(t.id, { type: "lane-line-learn", data }).catch(() => null);
    }
    if (r && r.status !== 401 && r.status !== 0) return r;
  }
  return { status: tabs.length ? 401 : 0, data: { reason: tabs.length ? "login" : "no_lane" } };
}

chrome.runtime.onMessage.addListener((msg) => {
  if (msg && msg.type === "switch") {
    badge("…", "#888888");
    return;
  }
  if (!msg || msg.type !== "learn") return;
  // 送り方：鍵が保存されていればその鍵で（ほかの院・前からの入れ方）。なければ、このパソコンで開いている
  // ログイン中の LANE RESERVE のタブを通して送る（鍵は不要。院長 12/31）
  chrome.storage.sync.get(["token"], async ({ token }) => {
    let last;
    // アイコンの印で、いまの状態を見せる（…＝読み取り中、✓＝結びつけた、？＝特定できない、鍵＝鍵の問題、LANE＝LANE RESERVE を開いてログイン）
    badge("…", "#888888");
    const { iconUrl, ...data } = msg.data;
    if (iconUrl) data.iconDhash = await dhash(iconUrl).catch(() => "");
    if (!token) {
      const r = await viaLane(data);
      last = { at: new Date().toISOString(), status: r.status, ok: !!r.data?.ok, how: r.data?.how || "", reason: r.data?.reason || "", via: "lane" };
      chrome.storage.local.set({ last });
      if (last.ok) badge("✓", "#1a7f37");
      else if (last.status === 0 || last.status === 401) badge("LANE", "#c0392b");
      else badge("？", "#d97706");
      return;
    }
    const SERVER = await server();
    try {
      const r = await fetch(`${SERVER}/api/v1/integration/line-chats`, {
        method: "POST",
        headers: { "Content-Type": "application/json", "X-Device-Token": token },
        body: JSON.stringify(data),
      });
      const j = await r.json().catch(() => ({}));
      last = { at: new Date().toISOString(), status: r.status, ok: !!j.ok, how: j.how || "", reason: j.reason || "" };
    } catch (e) {
      last = { at: new Date().toISOString(), status: 0, ok: false, reason: String(e).slice(0, 80) };
    }
    chrome.storage.local.set({ last });
    if (last.ok) badge("✓", "#1a7f37");
    else if (last.status === 401) badge("鍵", "#c0392b");
    else badge("？", "#d97706");
  });
});

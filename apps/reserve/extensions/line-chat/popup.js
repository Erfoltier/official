const HOW = { request: "予約申請IDで結びつけました", picture: "プロフィール画像で結びつけました", search: "「LINEで連絡」の検索で結びつけました", name: "表示名で結びつけました" };
const WHY = { not_found: "この人は LANE RESERVE でまだ特定できません", ambiguous: "別々の人の予約申請IDが見えたので結びつけませんでした", picture_mismatch: "プロフィール画像が合わないので結びつけませんでした", other_account: "別の公式アカウントです", invalid: "読み取れませんでした" };

// 送り先は、ふつうは いしだ皮フ科の LANE RESERVE（入れなくてよい。ほかの院は「送り先のアドレス」で変える）
const DEFAULT_SERVER = "https://reserve.ishidahihuka.jp";
let savedServer = "";

function show() {
  chrome.storage.sync.get(["token", "server"], ({ token, server }) => chrome.storage.local.get(["last", "scan", "find"], ({ last, scan, find }) => {
    const el = document.getElementById("state");
    savedServer = server || DEFAULT_SERVER;
    document.getElementById("server").value = savedServer;
    const FIND = { opened: "その人のチャットを開きました", many: "候補が2人以上で決められませんでした（一覧から選んでください）", none: "検索しても見つかりませんでした", click_failed: "見つけましたが、開けませんでした", no_search_box: "一覧の検索欄が見つかりませんでした" };
    const found = find ? `<br><small>「LINEで連絡」の検索（${new Date(find.at).toLocaleString("ja-JP")}）：${FIND[find.result] || find.result}${find.searches ? `（検索${find.searches}回・一覧${find.rows}行）` : ""}</small>` : "";
    const seen = found + (scan
      ? `<br><small>読み取れたもの：予約申請ID ${scan.ids}件・プロフィール画像 ${scan.icon ? "あり" : "なし"}・見出しの名前 ${scan.name ? "あり" : "なし"}</small>`
      : "<br><small>まだチャットを読み取っていません。管理画面のタブを再読み込み（F5）してから、チャットを開いてください</small>");
    const how = token ? "鍵で送ります" : "このパソコンで開いている LANE RESERVE（ログイン中）を通して送ります。鍵は不要です";
    if (!last) return (el.innerHTML = `<small>${how}。管理画面でチャットを開くと、自動で送ります</small>` + seen);
    const t = new Date(last.at).toLocaleString("ja-JP");
    const msg = last.via === "lane" && (last.status === 0 || last.status === 401) ? (last.reason === "no_lane" ? "LANE RESERVE が開いていません。このパソコンで LANE RESERVE を開いてログインしておいてください" : "LANE RESERVE にログインしてください") : last.status === 401 ? "鍵が正しくないか、止められています" : last.ok ? HOW[last.how] || "結びつけました" : WHY[last.reason] || `送れませんでした（${last.reason || last.status}）`;
    el.innerHTML = `<small>最後に開いたチャット（${t}）：${msg}</small>` + seen;
  }));
}

async function save() {
  const token = document.getElementById("token").value.trim();
  // 確認の画面（permissions.request）は押した直後に出す必要があるので、その前に待ち合わせをしない
  const server = document.getElementById("server").value.trim().replace(/\/+$/, "") || savedServer;
  if (!/^https:\/\/[^\s/]+(\/[^\s]*)?$/.test(server)) return alert("LANE RESERVE のアドレス（https:// で始まる）を入れてください");
  if (token && !/^lc_[0-9a-f]{40}$/.test(token)) return alert("lc_ で始まる鍵を貼ってください");
  // 院のアドレスへ送ってよいかを Chrome に確かめる（初めてのアドレスのときだけ確認の画面が出る）
  const origin = new URL(server).origin + "/*";
  // いしだ皮フ科のアドレスは最初から許可済み（確認の画面は出ない）
  const ok = server === DEFAULT_SERVER || (await chrome.permissions.request({ origins: [origin] }).catch(() => false));
  if (!ok) return alert("このアドレスへの送信が許可されませんでした");
  await chrome.storage.local.set({ last: null });
  await chrome.storage.sync.set(token ? { server, token } : { server });
  document.getElementById("token").value = "";
  show();
}
document.getElementById("save").addEventListener("click", save);
// 鍵は貼った時点で保存する（ほかのウインドウに切り替えるとこの小窓が閉じるため、ボタンを押す前に消えないように）
document.getElementById("token").addEventListener("input", (e) => {
  if (/^lc_[0-9a-f]{40}$/.test(e.target.value.trim())) save();
});
show();

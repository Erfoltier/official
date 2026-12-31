// 予約詳細の「LINEで連絡」から開いたチャット一覧（…#lane-find=…）：管理画面のプログラムが URL を書き換える前に、
// 探す人（LINE の利用者と表示名）をこのタブの中だけに覚え、URL から消す。探すのは content.js
(() => {
  const m = location.hash.match(/lane-find=([^&]+)/);
  if (!m) return;
  try {
    const f = JSON.parse(decodeURIComponent(m[1]));
    const n = typeof f.n === "string" ? f.n.slice(0, 60) : "";
    const full = typeof f.f === "string" ? f.f.slice(0, 60) : "";
    if (/^U[0-9a-f]{32}$/.test(f.u) && (n || full)) {
      // n＝LINE の表示名、f＝患者のフルネーム（院で LINE の名前をフルネームに変えていることがある）
      sessionStorage.setItem("laneFind", JSON.stringify({ u: f.u, n, f: full, at: Date.now() }));
    }
  } catch {
    /* 形が違う */
  }
  history.replaceState(history.state, "", location.pathname + location.search);
})();

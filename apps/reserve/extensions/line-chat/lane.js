// LANE RESERVE の画面に入り、ログイン中のスタッフとして、開いたチャットの手がかりを送る（鍵は使わない。1.3.0〜）
if (!globalThis.__laneLineBridge) {
  globalThis.__laneLineBridge = true;
  chrome.runtime.onMessage.addListener((msg, _sender, reply) => {
    if (msg?.type !== "lane-line-learn") return false;
    (async () => {
      try {
        const res = await fetch(location.origin + "/api/v1/line-chats/learn", {
          method: "POST",
          credentials: "same-origin",
          cache: "no-store",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(msg.data),
        });
        reply({ status: res.status, data: await res.json().catch(() => ({})) });
      } catch (e) {
        reply({ status: 0, data: { reason: String(e).slice(0, 80) } });
      }
    })();
    return true;
  });
}

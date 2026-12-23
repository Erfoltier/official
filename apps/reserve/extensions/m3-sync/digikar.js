// デジカルの受付画面を操作する（院内パソコンで確かめた手順。docs/M3-SYNC.md「練習用の患者で試した結果」）
// 1件ごとに画面を読み直して確かめ、確かめられなければ review（要確認）で返す。推測で押さない。
(() => {
  // 2回入れられても1回分だけ動く（拡張機能を入れる前から開いていたタブに後から入れるため）
  if (globalThis.__laneM3Digikar) return;
  globalThis.__laneM3Digikar = true;

  /**
   * 裏のタブ（写し専用のタブ）では Chrome がアニメーションと requestAnimationFrame を止める。
   * デジカルのステータスのメニューは閉じるアニメーションの後に動くらしく、裏では「取消」が効かなかった（11/21 試運転：
   * vis=hidden・Enter/クリック/押して離す のどれも変わらず）。写し専用のタブの中だけ、アニメーションを切り、
   * requestAnimationFrame をふつうのタイマーで動かす（スタッフが使うタブには入れない）
   */
  function wakeHiddenTab() {
    if (document.getElementById("lane-m3-noanim")) return;
    const st = document.createElement("style");
    st.id = "lane-m3-noanim";
    st.textContent = "*,*::before,*::after{animation:none!important;animation-duration:0s!important;transition:none!important}";
    document.head.appendChild(st);
    const raf = window.requestAnimationFrame.bind(window);
    const caf = window.cancelAnimationFrame.bind(window);
    const timers = new Map();
    let n = 1e9;
    window.requestAnimationFrame = (cb) => {
      if (document.visibilityState !== "hidden") return raf(cb);
      const id = ++n;
      timers.set(id, setTimeout(() => {
        timers.delete(id);
        cb(performance.now());
      }, 16));
      return id;
    };
    window.cancelAnimationFrame = (id) => {
      if (timers.has(id)) {
        clearTimeout(timers.get(id));
        timers.delete(id);
      } else caf(id);
    };
  }
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  const visible = (el) => !!el && el.offsetParent !== null;
  const text = (el) => (el?.innerText ?? "").trim();

  async function waitFor(fn, timeout = 10000, step = 200) {
    const end = Date.now() + timeout;
    for (;;) {
      const v = fn();
      if (v) return v;
      if (Date.now() > end) return null;
      await sleep(step);
    }
  }

  function setValue(el, v) {
    const proto = el.tagName === "TEXTAREA" ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(proto, "value").set.call(el, v);
    el.dispatchEvent(new Event("input", { bubbles: true }));
    el.dispatchEvent(new Event("change", { bubbles: true }));
  }

  /** カナを比べる形に（ひらがな→カタカナ、小さい字→大きい字、空白を除く） */
  function kanaKey(s) {
    const small = { ァ: "ア", ィ: "イ", ゥ: "ウ", ェ: "エ", ォ: "オ", ャ: "ヤ", ュ: "ユ", ョ: "ヨ", ッ: "ツ", ヮ: "ワ" };
    return (s || "")
      .normalize("NFKC")
      .replace(/[ぁ-ゖ]/g, (c) => String.fromCharCode(c.charCodeAt(0) + 0x60))
      .replace(/[ァィゥェォャュョッヮ]/g, (c) => small[c])
      .replace(/[\s　・･]/g, "");
  }

  const hhmm = (t) => `${t.slice(0, 2)}:${t.slice(2)}`; // "1020" → "10:20"
  const HAS_TIME = /\d{1,2}:\d{2}/;
  /** 一覧の行の時刻を4桁で。スタッフが時刻を入れずに入れた予約（一覧では「-」）は空 */
  const rowTimeOf = (r) => (HAS_TIME.test(r.time) ? r.time.replace(":", "").padStart(4, "0") : "");
  const slashDate = (d) => d.replace(/-/g, "/"); // "2026-11-24" → "2026/11/24"

  /** 画面の状態：デジカルを使えるか */
  function pageState() {
    const body = text(document.body);
    if (body.includes("有効な証明書が選択されていない")) return "no-cert";
    if (/ログイン/.test(document.title) || document.querySelector("input[type=password]")) return "login";
    if (!location.pathname.startsWith("/reception/")) return "other";
    return "ok";
  }

  /** 受付一覧（患者検索の表ではないもの）の行 */
  function receptionRows() {
    const table = [...document.querySelectorAll("table")].find((t) => {
      const hs = [...t.querySelectorAll("th")].map(text);
      return hs.includes("患者番号") && hs.includes("受付メモ") && !hs.includes("生年月日") && !t.closest("[data-m3sync-panel]");
    });
    if (!table) return null;
    const hs = [...table.querySelectorAll("th")].map(text);
    const col = (r, h) => text(r.querySelectorAll("td")[hs.indexOf(h)]);
    return [...table.querySelectorAll("tr")]
      .filter((r) => r.querySelectorAll("td").length > 3)
      .map((r) => ({ el: r, patientNo: col(r, "患者番号"), time: col(r, "予約"), status: col(r, "ステータス"), memo: col(r, "受付メモ"), statusCell: r.querySelectorAll("td")[hs.indexOf("ステータス")] }));
  }

  /**
   * 見出しの件数。もとは「全 N 件」、12/03 からは「表示 / 全部 件」（絞り込みの印つき）。
   * 絞り込みで隠れている行があるとき（表示 < 全部）は、一覧を信じない（null）
   */
  function listCount() {
    const body = text(document.body);
    const s = body.match(/(\d+)\s*\/\s*(\d+)\s*件/);
    if (s) return Number(s[1]) === Number(s[2]) ? Number(s[1]) : null;
    const m = body.match(/全\s*(\d+)\s*件/);
    return m ? Number(m[1]) : null;
  }

  /** 一覧の受付メモの表示は長いと「...」で切られる（12/03 確認）。切られていれば頭の部分だけ比べる */
  function sameMemo(shown, line) {
    const a = shown.replace(/\s+/g, "");
    const b = line.replace(/\s+/g, "");
    if (a.endsWith("...")) return b.startsWith(a.slice(0, -3));
    return a === b;
  }

  /** 一覧の行は画面に出たときにボタンが作られる（12/03 確認）。行を画面に出し、ボタンができるのを待つ */
  async function rowButton(row, pathPrefix) {
    row.scrollIntoView({ block: "center" });
    return waitFor(() => [...row.querySelectorAll("button")].find((b) => (b.querySelector("path")?.getAttribute("d") || "").startsWith(pathPrefix)) || null, 5000);
  }

  /** 今見えている一覧（読み込み中なら null） */
  function snapshot() {
    if (text(document.body).includes("loading...")) return null;
    const rows = receptionRows() ?? [];
    const n = listCount();
    if (n === null) return null;
    if (n === 0 && !text(document.body).includes("受付が登録されていません")) return null;
    if (rows.length !== n) return null;
    return rows;
  }

  /**
   * 一覧が読み終わるのを待つ。開いた直後は前の日の表示や「受付が登録されていません」が先に出ることがあるので、
   * 「全 N 件」と行の数が合い、1.5秒おいても同じになってから使う（同じ日の予約を見落とさないため）
   */
  let lastList = "";
  async function waitList() {
    const end = Date.now() + 40000;
    while (Date.now() < end) {
      const a = snapshot();
      if (a) {
        await sleep(1500);
        const b = snapshot();
        if (b && b.length === a.length) return b;
      } else {
        await sleep(300);
      }
    }
    // 読めなかったときの様子（原因を調べるため。患者の情報は入れない）
    const body = text(document.body);
    lastList = `全${listCount() ?? "?"}件・行${receptionRows()?.length ?? "?"}${body.includes("loading...") ? "・読み込み中" : ""}・${document.visibilityState}`;
    return null;
  }
  const listNotReady = () => ({ result: "not-ready", state: "list", detail: lastList });

  /** 見出しの文字でパネル（患者検索・予約登録など）を探す */
  function panelByTitle(title) {
    const h = [...document.querySelectorAll("*")].find((e) => e.childElementCount === 0 && e.textContent.trim() === title && visible(e));
    return h || null;
  }

  function closeSearchPanel() {
    const t = panelByTitle("患者検索");
    if (!t) return;
    let bar = t;
    while (bar && !bar.querySelector("button")) bar = bar.parentElement;
    bar?.querySelector("button")?.click();
  }

  async function openSearch() {
    const btn = [...document.querySelectorAll("button")].find((b) => (b.querySelector("path")?.getAttribute("d") || "").startsWith("M15.357 6.33a6.383"));
    if (!btn) throw new Error("検索のボタンが見つかりません");
    btn.click();
    const box = await waitFor(() => [...document.querySelectorAll('input[placeholder^="患者番号"]')].find(visible));
    if (!box) throw new Error("患者検索が開きません");
    return box;
  }

  /** 患者番号がちょうど同じ行（部分一致の検索なので、番号を必ず照合する） */
  async function findPatientRow(patientNo) {
    const box = await openSearch();
    box.focus();
    setValue(box, patientNo);
    box.dispatchEvent(new KeyboardEvent("keydown", { key: "Enter", code: "Enter", keyCode: 13, bubbles: true }));
    return waitFor(() => {
      const rows = [...document.querySelectorAll("tr")].filter((r) => visible(r) && r.querySelector("td") && [...(r.closest("table")?.querySelectorAll("th") ?? [])].some((th) => text(th) === "生年月日"));
      return rows.find((r) => text(r.querySelector("td")) === patientNo) || null;
    }, 10000);
  }

  function formFields() {
    const date = [...document.querySelectorAll('input[placeholder="yyyy/mm/dd"]')].find(visible);
    const time = [...document.querySelectorAll("input")].find((i) => visible(i) && /^\d{1,2}:\d{2}$/.test(i.placeholder || ""));
    const memo = [...document.querySelectorAll("textarea")].find(visible);
    return { date, time, memo };
  }

  /** 予約日・予約時間・受付メモを入れ、入ったことを確かめる */
  async function fillForm({ date, time, memoLine, keepMemo = false }) {
    const f = await waitFor(() => {
      const x = formFields();
      return x.date && x.time && x.memo ? x : null;
    });
    if (!f) throw new Error("予約の画面が開きません");
    // スタッフの受付メモを残し、先頭の4桁の時刻だけ直す（写し始める前からある予約）
    if (keepMemo) memoLine = /^\s*\d{4}(?!\d)/.test(f.memo.value) ? f.memo.value.replace(/^\s*\d{4}/, time) : `${time} ${f.memo.value}`.trim();
    f.date.focus();
    setValue(f.date, slashDate(date));
    f.date.dispatchEvent(new KeyboardEvent("keydown", { key: "Enter", keyCode: 13, bubbles: true }));
    f.date.blur();
    await sleep(300);
    f.time.focus();
    f.time.click();
    await sleep(200);
    setValue(f.time, hhmm(time));
    await sleep(200);
    f.time.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", keyCode: 9, bubbles: true }));
    f.time.blur();
    await sleep(300);
    f.memo.focus();
    setValue(f.memo, memoLine);
    f.memo.blur();
    await sleep(500);
    const g = formFields();
    if (g.date?.value !== slashDate(date) || g.time?.value !== hhmm(time) || g.memo?.value !== memoLine) {
      throw new Error(`入力を確かめられません（予約日 ${g.date?.value}・予約時間 ${g.time?.value}）`);
    }
  }

  async function pressAndWaitClose(label) {
    const btn = [...document.querySelectorAll("button")].filter((b) => visible(b) && text(b) === label).pop();
    if (!btn) throw new Error(`「${label}」のボタンが見つかりません`);
    btn.click();
    const closed = await waitFor(() => !formFields().date, 10000);
    if (!closed) throw new Error(`「${label}」の後に画面が閉じません（デジカルの画面のメッセージを確かめてください）`);
  }

  const review = (reason) => ({ result: "review", reason });

  // ---- 登録（新しい予約） ----
  async function create({ patientNo, kana, date, time, memoLine, sameDay = [], merge = false, rewrite = false }) {
    const rows = await waitList();
    if (rows === null) return listNotReady();
    const same = rows.filter((r) => r.patientNo === patientNo);
    // 変更なのに前に写した行の記録がない（スタッフが「対応済み」にした予約など）：その日のこの患者の1件を直す
    if (rewrite && same.length === 1) return { result: "move", rowTime: rowTimeOf(same[0]) };
    if (rewrite && same.length > 1) return review(`変更する予約をデジカルで1件に決められません（この日にこの患者の予約が${same.length}件）`);
    // 同じ患者・同じ時刻の予約が1件あれば、すでに入っているものとする（前の回で確かめが間に合わなかった・手で入れた）
    const sameTime = same.filter((r) => r.time === hhmm(time));
    // 2件以上（二重）でも、すでにあるときは LANE RESERVE からは何もしない（院長 11/24）
    if (sameTime.length >= 1) {
      const memoSame = sameTime.some((r) => sameMemo(r.memo, memoLine));
      return { result: "synced", note: sameTime.length > 1 ? `デジカルにすでに同じ時刻の予約が${sameTime.length}件あります（何もしない）` : memoSame ? "デジカルにすでに同じ予約がありました" : "デジカルにすでに同じ時刻の予約がありました（受付メモはデジカルのまま）" };
    }
    // デジカルは同じ患者の同じ日の予約を1件にまとめて持つ。その日のほかの予約（LANE RESERVE）の時刻の行が1件あれば、そこにまとめる
    if (same.length === 1 && rowTimeOf(same[0]) && (merge || sameDay.some((t) => hhmm(t) === same[0].time))) {
      return { result: "synced", merged: true, rowTime: rowTimeOf(same[0]), note: `同じ日の ${same[0].time} の予約にまとめました` };
    }
    // 時刻のない予約には、その日の最初の予約が時刻とメモを入れる。2件目以降はその後でまとめる
    if (merge && (same.length === 0 || (same.length === 1 && !rowTimeOf(same[0])))) return { result: "skip" };
    // （時刻のない予約も、LANE RESERVE の時刻・受付メモを入れる。院長 12/11）
    // 同じ患者の予約が1件だけ違う時刻である：時刻は LANE RESERVE を優先し、その1件を LANE RESERVE の時刻・受付メモに直す（院長 11/24）
    if (same.length === 1 && !merge) return { result: "move", rowTime: rowTimeOf(same[0]) };
    if (same.length) return review(`この日にこの患者の予約がデジカルにすでにあります（${same.map((r) => r.time).join("・")}）`);
    const row = await findPatientRow(patientNo);
    if (!row) {
      closeSearchPanel();
      return review(`デジカルに患者番号 ${patientNo} の患者が見つかりません`);
    }
    // フリガナが違っても、デジカルを優先してそのまま写す（院長 11/24）。違ったことだけ記録に残す
    const dkKana = text(row.querySelectorAll("td")[1]);
    const kanaNote = kana && kanaKey(kana) !== kanaKey(dkKana) ? "フリガナが LANE RESERVE と違います（デジカルを優先）" : null;
    const yoyaku = [...row.querySelectorAll("button")].find((b) => text(b) === "予約");
    if (!yoyaku) {
      closeSearchPanel();
      return review("患者検索の「予約」ボタンが見つかりません");
    }
    yoyaku.click();
    await fillForm({ date, time, memoLine });
    await pressAndWaitClose("登録");
    closeSearchPanel();
    return { result: "pending-verify", ...(kanaNote && { note: kanaNote }) };
  }

  // ---- 変更（前に写した予約を直す） ----
  async function edit({ patientNo, oldDate, oldTime, date, time, memoLine, keepMemo = false }) {
    const rows = await waitList();
    if (rows === null) return listNotReady();
    // oldTime が空：時刻のない予約（院長 12/11）
    const hits = rows.filter((r) => r.patientNo === patientNo && rowTimeOf(r) === oldTime);
    if (hits.length !== 1) return review(`変更する予約をデジカルで1件に決められません（${hits.length}件）`);
    // 行の右端（予約の画面）のボタン。画面外の行はボタンがまだないので、行を画面に出してから
    // 裏のタブでは画面外の行のボタンが作られないことがある（12/03）。そのときは患者検索の「予約」から同じ予約の画面を開く
    const rb = await rowButton(hits[0].el, "M13.813");
    let viaSearch = false;
    if (rb) rb.click();
    else {
      const prow = await findPatientRow(patientNo);
      const yo = prow && [...prow.querySelectorAll("button")].find((b) => text(b) === "予約");
      if (!yo) {
        closeSearchPanel();
        return review("予約の画面を開くボタンが見つかりません");
      }
      yo.click();
      viaSearch = true;
    }
    // 予約一覧の1件は「2026/11/24(火)」と「10:00」が別々の要素で、同じ箱に 編集・削除・カルテ表示 のボタンがある
    // 予約一覧の日付は月・日に0を付けない（「2026/12/9(水)」。11/24 の 12/09 で見つからなかった）。どちらの形でも探す
    const [oy, om, od] = oldDate.split("-");
    const wants = [`${slashDate(oldDate)}(`, `${oy}/${Number(om)}/${Number(od)}(`];
    const entry = await waitFor(() => {
      const hits = [...document.querySelectorAll("div,li")].filter((e) => visible(e) && wants.some((w) => (e.innerText || "").includes(w)) && (oldTime ? (e.innerText || "").includes(hhmm(oldTime)) : !HAS_TIME.test(e.innerText || "")) && e.querySelectorAll("button").length >= 2);
      return hits.sort((a, b) => a.innerText.length - b.innerText.length)[0] || null;
    });
    if (!entry) return review("予約一覧に変更する予約が見つかりません");
    // 「編集」は鉛筆の印のボタン（並び順では選ばない＝「削除」を押さないため）
    const editBtn = [...entry.querySelectorAll("button")].find((b) => (b.querySelector("path")?.getAttribute("d") || "").startsWith("M19.575 9.326"));
    if (!editBtn) return review("予約一覧の「編集」ボタンが見つかりません");
    editBtn.click();
    const titled = await waitFor(() => panelByTitle("予約編集"));
    if (!titled) return review("「予約編集」の画面になりません");
    await fillForm({ date, time, memoLine, keepMemo });
    await pressAndWaitClose("更新");
    if (viaSearch) closeSearchPanel();
    return { result: "pending-verify" };
  }

  // ---- 取消（ステータスを「取消」に。一覧から消え、受付編集履歴に残る） ----
  // ---- 完全初診の新規患者登録（docs/M3-SYNC.md「完全初診の方」） ----

  /** 全角カナに（ひらがな→カタカナ、半角→全角、空白は全角の空白1つ） */
  function toZenKana(s) {
    return (s || "")
      .normalize("NFKC")
      .replace(/[ぁ-ゖ]/g, (c) => String.fromCharCode(c.charCodeAt(0) + 0x60))
      .trim()
      .replace(/[\s　]+/g, "　");
  }

  /** 患者検索の結果の行（番号・フリガナ・生年月日） */
  async function searchRows(keyword) {
    const box = [...document.querySelectorAll('input[placeholder^="患者番号"]')].find(visible) || (await openSearch());
    box.focus();
    setValue(box, keyword);
    box.dispatchEvent(new KeyboardEvent("keydown", { key: "Enter", code: "Enter", keyCode: 13, bubbles: true }));
    await sleep(2500);
    const table = [...document.querySelectorAll("table")].find((t) => visible(t) && [...t.querySelectorAll("th")].some((th) => text(th) === "生年月日"));
    if (!table) return [];
    const hs = [...table.querySelectorAll("th")].map(text);
    return [...table.querySelectorAll("tr")]
      .filter((r) => r.querySelector("td"))
      .map((r) => {
        const c = [...r.querySelectorAll("td")].map(text);
        return { no: c[hs.indexOf("患者番号")], kana: c[hs.indexOf("フリガナ")], birth: c[hs.indexOf("生年月日")], el: r };
      });
  }

  /** "1943(S18)/04/20" → "1943-04-20" */
  const birthKey = (s) => {
    // 和暦のかっこの中にも数字がある（「(S18)」）。前は \D*? で読めず、生年月日の照合がいつも外れていた（12/16 に気づいた）
    const m = (s || "").match(/(\d{4})\s*(?:\([^)]*\))?\s*\/\s*(\d{1,2})\s*\/\s*(\d{1,2})/);
    return m ? `${m[1]}-${m[2].padStart(2, "0")}-${m[3].padStart(2, "0")}` : "";
  };

  async function registerPatient({ name, kana, sex, birthDate, phone, postalCode, notSame = [] }) {
    const zen = toZenKana(kana);
    const family = kanaKey(zen.split("　")[0]);
    // 二重登録を防ぐ：同じフリガナ、または同じ生年月日で同じ姓（カナ）の方がいれば登録しない
    // （スタッフが別の方と確かめた番号 notSame は除く。院長 12/11）
    await openSearch();
    const byKana = (await searchRows(zen.replace("　", " "))).filter((r) => kanaKey(r.kana) === kanaKey(zen) && !notSame.includes(r.no));
    // 同じフリガナで生年月日も同じ方が1人だけなら同じ方（院長 12/16：要確認にせず、その番号を LANE RESERVE に書き戻す）。
    // 前の回に登録したのに確かめが間に合わなかった方（「登録したかもしれません」）も、ここで見つかって書き戻される
    const sameBirth = byKana.filter((r) => birthKey(r.birth) === birthDate);
    if (sameBirth.length === 1 && byKana.length === sameBirth.length) {
      closeSearchPanel();
      return { result: "registered", patientNo: sameBirth[0].no, existing: true };
    }
    if (byKana.length) {
      closeSearchPanel();
      return review(`同じフリガナの患者がデジカルにいます（患者番号 ${byKana.map((r) => r.no).join("・")}）。同じ方ならカルテ番号を LANE RESERVE に入れてください`);
    }
    const [y, m, d] = birthDate.split("-");
    const byBirth = (await searchRows(`${y}/${Number(m)}/${Number(d)}`)).filter((r) => birthKey(r.birth) === birthDate && kanaKey(r.kana).startsWith(family) && !notSame.includes(r.no));
    if (byBirth.length) {
      closeSearchPanel();
      return review(`同じ生年月日・同じ姓の患者がデジカルにいます（患者番号 ${byBirth.map((r) => r.no).join("・")}）`);
    }
    const nb = [...document.querySelectorAll("button")].find((b) => visible(b) && text(b) === "新規患者登録");
    if (!nb) throw new Error("「新規患者登録」のボタンが見つかりません");
    nb.click();
    const f = await waitFor(() => {
      const no = document.querySelector('input[name="orca-patient-id"]');
      const kanji = document.querySelector('input[name="kanji-name"]');
      const kanaIn = document.querySelector('input[name="kana-name"]');
      return no && kanji && kanaIn && visible(kanji) ? { no, kanji, kanaIn } : null;
    });
    if (!f) throw new Error("患者情報登録の画面が開きません");
    // 患者番号は画面が開いた少し後に入る（11/21 試運転：開いた直後は空だった）
    const newNo = (await waitFor(() => (/^\d{1,12}$/.test(f.no.value.trim()) ? f.no.value.trim() : null), 10000)) || f.no.value.trim();
    if (!/^\d{1,12}$/.test(newNo)) throw new Error(`新しい患者番号を読めません（${newNo}）`);
    setValue(f.kanji, name);
    setValue(f.kanaIn, zen);
    const radio = document.querySelector(`input[name="性別"][value="${sex === "male" ? "1" : "2"}"]`);
    radio.click();
    const inputs = [...document.querySelectorAll("input")].filter(visible);
    const i = inputs.indexOf(document.querySelector('input[name="性別"][value="2"]'));
    const [yi, mi, di] = inputs.slice(i + 1, i + 4);
    for (const [el, v] of [[yi, y], [mi, String(Number(m))], [di, String(Number(d))]]) {
      el.focus();
      setValue(el, v);
      el.blur();
    }
    if (postalCode) {
      // 郵便番号は半角数字7文字（ハイフンなし）。入れて欄を離れると住所（市区町村）が自動で入る
      const zip = document.querySelector('input[name="zip-code"]');
      zip.focus();
      setValue(zip, postalCode.replace(/\D/g, ""));
      zip.blur();
      await sleep(1000);
    }
    if (phone) setValue(document.querySelector('input[name="phone-number"]'), phone);
    await sleep(600);
    // 入ったことを確かめる（性別は選ばれたか、生年月日の年は「1990(平成2)」の形になる）
    const okSex = document.querySelector(`input[name="性別"][value="${sex === "male" ? "1" : "2"}"]`)?.checked;
    if (f.kanji.value !== name || f.kanaIn.value !== zen || !okSex || !yi.value.startsWith(y) || mi.value !== String(Number(m)) || di.value !== String(Number(d))) {
      throw new Error("患者情報の入力を確かめられません");
    }
    const save = [...document.querySelectorAll("button")].filter((b) => visible(b) && text(b) === "登録").pop();
    if (!save) throw new Error("「登録」のボタンが見つかりません");
    save.click();
    const closed = await waitFor(() => !document.querySelector('input[name="kanji-name"]'), 10000);
    if (!closed) {
      // 閉じない理由を残す（12/02 の要確認。入力欄の段階ではデジカルは何もはじかないので、「登録」の後に出るメッセージを読む）
      const form = document.querySelector('input[name="kanji-name"]')?.closest("[role=dialog]");
      // どの欄のメッセージか（欄の名前だけ。入れた中身は書かない）
      const fieldOf = (e) => {
        let box = e;
        for (let k = 0; k < 4 && box && !box.querySelector("input"); k++) box = box.parentElement;
        return box?.querySelector("input")?.name || "";
      };
      const bad = [...(form?.querySelectorAll("*") || [])].filter((e) => e.childElementCount === 0 && visible(e) && /不正な値|正しく|入力して/.test(text(e))).map((e) => `欄 ${fieldOf(e) || "?"}`);
      const msgs = [
        ...new Set(bad),
        // 患者検索の結果（ほかの患者の氏名など）が入った画面は読まない
        ...[...document.querySelectorAll("[role=dialog],[role=alertdialog],[role=alert]")].filter((d) => visible(d) && d !== form && !d.contains(form) && !d.querySelector("table") && !text(d).includes("患者検索")).map((d) => text(d)),
        ...(form ? text(form).split("\n").filter((l) => /です|ください|できません|エラー|既に|すでに|重複|正しく/.test(l)) : []),
      ]
        .join("／")
        .replace(/\s+/g, " ")
        .slice(0, 200);
      throw new Error(`患者情報登録の画面が閉じません（デジカル：${msgs || "メッセージなし"}）`);
    }
    // 登録できたか：新しい番号で探し、フリガナが同じこと。
    // 検索は 2.5 秒で読んでいたため、デジカルが遅いと前の検索（生年月日）の表のまま読んで「確かめられません」になっていた（12/13・12/16 の3件）。
    // 新しい番号の行が出るまで、検索し直しながら最大30秒待つ
    let after = [];
    for (let i = 0; i < 6 && !after.length; i++) {
      if (i) await sleep(2500);
      after = (await searchRows(newNo)).filter((r) => r.no === newNo);
    }
    closeSearchPanel();
    if (after.length !== 1) {
      return review(`デジカルに患者番号 ${newNo} で登録したかもしれませんが、検索で見つかりません。デジカルで確かめてください`);
    }
    if (kanaKey(after[0].kana) !== kanaKey(zen)) {
      return review(`デジカルに患者番号 ${newNo} で登録しましたが、フリガナが入れたものと違って見えます。デジカルで確かめてください`);
    }
    return { result: "registered", patientNo: newNo };
  }

  // ---- 氏名の直し（院長 12/16：0.3.8 までに新規登録した患者の姓と名の間を全角スペースに。docs/M3-SYNC.md「デジカルの氏名の直し」） ----
  // デジカルの患者情報の編集画面は実機で確かめていない（12/16、クラウドで作成）。開き方は候補を順に試し、
  // 開いた画面の患者番号が同じで、今の氏名・フリガナがスペースの違いだけのときにだけ書き換える。それ以外は何もせず要確認

  const noSpace = (s) => (s || "").normalize("NFKC").replace(/[\s　]/g, "");
  const nameForm = () => {
    const kanji = [...document.querySelectorAll('input[name="kanji-name"]')].find(visible);
    const kanaIn = [...document.querySelectorAll('input[name="kana-name"]')].find(visible);
    const no = document.querySelector('input[name="orca-patient-id"]');
    return kanji && kanaIn ? { kanji, kanaIn, no } : null;
  };
  /** 画面のボタンの名前（原因を調べるため。短い名前だけ・数字を含むものは除く＝患者の情報を入れない） */
  const buttonLabels = (root = document) =>
    [...new Set([...root.querySelectorAll("button")].filter(visible).map((b) => text(b) || `印${(b.querySelector("path")?.getAttribute("d") || "").slice(0, 9)}`).filter((t) => t.length <= 9 && !/\d{2,}/.test(t)))].slice(0, 20).join("・");
  const EDIT_PEN = "M19.575 9.326";
  const isEditButton = (b) => visible(b) && (["編集", "患者情報", "患者情報編集", "患者編集", "詳細"].includes(text(b)) || (b.querySelector("path")?.getAttribute("d") || "").startsWith(EDIT_PEN));

  /** 患者検索で番号の行を探す（検索がもう開いていればそのまま使う。検索のボタンをもう一度押して閉じないため） */
  async function searchRow(patientNo) {
    const box = [...document.querySelectorAll('input[placeholder^="患者番号"]')].find(visible) || (await openSearch());
    box.focus();
    setValue(box, patientNo);
    box.dispatchEvent(new KeyboardEvent("keydown", { key: "Enter", code: "Enter", keyCode: 13, bubbles: true }));
    await sleep(1500);
    return waitFor(() => {
      const rows = [...document.querySelectorAll("tr")].filter((r) => visible(r) && r.querySelector("td") && [...(r.closest("table")?.querySelectorAll("th") ?? [])].some((th) => text(th) === "生年月日"));
      return rows.find((r) => text(r.querySelector("td")) === patientNo) || null;
    }, 10000);
  }

  /** 患者検索の行から、患者情報の編集画面（漢字氏名・カナ氏名の欄）を開く */
  async function openNameForm(patientNo) {
    const tried = [];
    const steps = [
      // ① 行の中の「編集」「患者情報」などのボタン
      async (row) => {
        const b = [...row.querySelectorAll("button")].find(isEditButton);
        if (!b) return false;
        tried.push(`行のボタン「${text(b) || "鉛筆"}」`);
        b.click();
        return true;
      },
      // ② 行（フリガナの欄）を押す
      async (row) => {
        const td = row.querySelectorAll("td")[1] || row.querySelector("td");
        tried.push("行を押す");
        td.click();
        return true;
      },
      // ③ 行を2回押す
      async (row) => {
        const td = row.querySelectorAll("td")[1] || row.querySelector("td");
        tried.push("行を2回押す");
        td.dispatchEvent(new MouseEvent("dblclick", { bubbles: true }));
        return true;
      },
    ];
    for (const step of steps) {
      const row = await searchRow(patientNo);
      if (!row) return { reason: `デジカルに患者番号 ${patientNo} の患者が見つかりません` };
      if (!(await step(row))) continue;
      // 編集の画面がそのまま開くか、患者情報の画面が開いてそこに「編集」があるか
      let f = await waitFor(nameForm, 4000);
      if (!f) {
        const eb = await waitFor(() => [...document.querySelectorAll("button")].find((b) => isEditButton(b) && !b.closest("tr")) || null, 3000);
        if (eb) {
          tried.push(`開いた画面のボタン「${text(eb) || "鉛筆"}」`);
          eb.click();
          f = await waitFor(nameForm, 5000);
        }
      }
      if (f) return { form: f, how: tried.join("→") };
      // 開いたものを閉じてから次を試す
      [...document.querySelectorAll("button")].filter((b) => visible(b) && ["キャンセル", "閉じる"].includes(text(b))).pop()?.click();
      await sleep(500);
    }
    return { reason: `患者情報の編集画面を開けません（試したこと：${tried.join("・")}／見えているボタン：${buttonLabels()}）` };
  }

  async function fixName({ patientNo, name, kana }) {
    const want = (name || "").trim().replace(/[\s　]+/g, "　");
    const zen = toZenKana(kana);
    if (!/^\d{1,12}$/.test(patientNo) || !/　/.test(want) || !/　/.test(zen)) return review("直す氏名・フリガナの形が違います");
    const opened = await openNameForm(patientNo);
    if (!opened.form) {
      closeSearchPanel();
      return review(opened.reason);
    }
    const f = opened.form;
    const cancelForm = async () => {
      [...document.querySelectorAll("button")].filter((b) => visible(b) && text(b) === "キャンセル").pop()?.click();
      await sleep(500);
      closeSearchPanel();
    };
    // 開いた画面がこの患者か（患者番号の欄）。欄がない・違うときは触らない
    const shownNo = (f.no?.value || "").trim();
    if (shownNo !== patientNo) {
      await cancelForm();
      return review(`開いた画面の患者番号を確かめられません（${shownNo ? "番号が違う" : "番号の欄がない"}。開き方：${opened.how}）`);
    }
    // 今の氏名・フリガナが、スペースを除いて同じときだけ（デジカルで別の字に直されていたら触らない）
    if (noSpace(f.kanji.value) !== noSpace(want) || kanaKey(f.kanaIn.value) !== kanaKey(zen)) {
      await cancelForm();
      return review("デジカルの氏名かフリガナが、スペース以外も LANE RESERVE と違います（手で確かめてください）");
    }
    if (f.kanji.value === want && f.kanaIn.value === zen) {
      await cancelForm();
      return { result: "done", note: "すでに直っていました" };
    }
    setValue(f.kanji, want);
    setValue(f.kanaIn, zen);
    await sleep(500);
    if (f.kanji.value !== want || f.kanaIn.value !== zen) {
      await cancelForm();
      return review("氏名・フリガナの入力を確かめられません");
    }
    // 保存のボタン（「登録して受付」は押さない）
    const dialog = f.kanji.closest("[role=dialog]") || document;
    const labels = ["更新", "保存", "登録"];
    const save = labels.map((l) => [...dialog.querySelectorAll("button")].filter((b) => visible(b) && text(b) === l).pop()).find(Boolean);
    if (!save) {
      await cancelForm();
      return review(`保存のボタンが見つかりません（見えているボタン：${buttonLabels(dialog)}）`);
    }
    save.click();
    const closed = await waitFor(() => !nameForm(), 10000);
    if (!closed) {
      const msgs = text(dialog)
        .split("\n")
        .filter((l) => /です|ください|できません|エラー|正しく|不正/.test(l) && !l.includes(want) && !/\d{3,}/.test(l))
        .join("／")
        .slice(0, 150);
      await cancelForm();
      return review(`「${text(save)}」の後に画面が閉じません（デジカル：${msgs || "メッセージなし"}）`);
    }
    await sleep(800);
    // 読み直して確かめる（同じ開き方でもう一度開き、値を見て、保存せずに閉じる）
    const again = await openNameForm(patientNo);
    if (!again.form) {
      closeSearchPanel();
      return review(`保存しましたが、読み直して確かめられません（${again.reason}）`);
    }
    const ok = again.form.kanji.value === want && again.form.kanaIn.value === zen && (again.form.no?.value || "").trim() === patientNo;
    await cancelForm();
    return ok ? { result: "done", note: `開き方：${opened.how}` } : review("保存しましたが、読み直した氏名・フリガナが直っていません");
  }

  // ---- 取消（デバッグの仕組みで本物のクリックを送るための位置を返す。background.js の cancelByDebugger） ----
  const center = (el) => {
    el.scrollIntoView({ block: "center", inline: "center" });
    const r = el.getBoundingClientRect();
    return { x: Math.round(r.left + r.width / 2), y: Math.round(r.top + r.height / 2) };
  };

  /** 取り消す行のステータスのボタンの位置。なければ gone、1件に決まらなければ review */
  async function locateCancel({ patientNo, time, requireMemoTime }) {
    const rows = await waitList();
    if (rows === null) return listNotReady();
    let hits = rows.filter((r) => r.patientNo === patientNo && r.time === hhmm(time));
    if (requireMemoTime) hits = hits.filter((r) => r.memo.startsWith(time));
    // LANE RESERVE ではその日の予約がなくなったのに、時刻のない・時刻の違う予約がデジカルに残っている：「もうない」とはしない
    if (hits.length === 0 && rows.some((r) => r.patientNo === patientNo)) return review("取り消す時刻の予約はデジカルにありませんが、同じ日に同じ患者の別の時刻（または時刻なし）の予約が残っています");
    if (hits.length === 0) return { result: "gone", count: listCount() };
    if (hits.length !== 1) return review(`取り消す予約をデジカルで1件に決められません（${hits.length}件）`);
    const sbtn = (await rowButton(hits[0].el, "M7 9h10")) || hits[0].statusCell?.querySelector("button");
    if (!sbtn) return review("ステータスのボタンが見つかりません");
    return { result: "at", point: center(sbtn), count: listCount(), vis: document.visibilityState };
  }

  /** 開いたメニューの「取消」の位置 */
  async function locateCancelItem() {
    const item = await waitFor(() => [...document.querySelectorAll("[role=menuitem]")].find((i) => text(i) === "取消"), 5000);
    if (!item) return { result: "none" };
    return { result: "at", point: center(item) };
  }

  /** 取消のあと：その行が消えたか */
  async function checkGone({ patientNo, time, before }) {
    const ok = await waitFor(() => {
      const n = listCount();
      return n !== null && n < before ? true : null;
    }, 8000, 300);
    const rows = (await waitList()) || [];
    const still = rows.filter((r) => r.patientNo === patientNo && r.time === hhmm(time)).length;
    return { result: ok && still === 0 ? "cancelled" : "still", count: listCount() };
  }

  async function cancel({ patientNo, time, requireMemoTime }) {
    const rows = await waitList();
    if (rows === null) return listNotReady();
    let hits = rows.filter((r) => r.patientNo === patientNo && r.time === hhmm(time));
    if (requireMemoTime) hits = hits.filter((r) => r.memo.startsWith(time));
    if (hits.length === 0) return { result: "cancelled", note: "デジカルにはすでにありませんでした" };
    if (hits.length !== 1) return review(`取り消す予約をデジカルで1件に決められません（${hits.length}件）`);
    const sbtn = (await rowButton(hits[0].el, "M7 9h10")) || hits[0].statusCell?.querySelector("button");
    if (!sbtn) return review("ステータスのボタンが見つかりません");
    const n0 = listCount();
    const gone = () => {
      const n = listCount();
      return n !== null && n0 !== null && n < n0;
    };
    const trail = [`vis=${document.visibilityState}`];
    // 「取消」の選び方を順に試し、一覧の件数が減ったらやめる（裏のタブでも通る方法を探すため、何をしたかを残す）
    const ways = [
      ["enter", (item) => {
        item.focus();
        item.dispatchEvent(new KeyboardEvent("keydown", { key: "Enter", code: "Enter", keyCode: 13, which: 13, bubbles: true, cancelable: true }));
      }],
      ["click", (item) => item.click()],
      ["pointer", (item) => {
        const o = { bubbles: true, cancelable: true, button: 0, buttons: 1, pointerType: "mouse", isPrimary: true };
        item.dispatchEvent(new PointerEvent("pointermove", o));
        item.dispatchEvent(new PointerEvent("pointerdown", o));
        item.dispatchEvent(new MouseEvent("mousedown", o));
        item.dispatchEvent(new PointerEvent("pointerup", { ...o, buttons: 0 }));
        item.dispatchEvent(new MouseEvent("mouseup", { ...o, buttons: 0 }));
        item.dispatchEvent(new MouseEvent("click", { ...o, buttons: 0 }));
      }],
    ];
    for (const [name, act] of ways) {
      if (sbtn.getAttribute("aria-expanded") !== "true" && sbtn.parentElement?.getAttribute("aria-expanded") !== "true") {
        sbtn.dispatchEvent(new PointerEvent("pointerdown", { bubbles: true, cancelable: true, button: 0, pointerType: "mouse", isPrimary: true }));
      }
      const item = await waitFor(() => [...document.querySelectorAll("[role=menuitem]")].find((i) => text(i) === "取消"), 5000);
      if (!item) {
        trail.push(`${name}:メニューが開かない`);
        continue;
      }
      act(item);
      const ok = await waitFor(gone, 6000, 300);
      trail.push(`${name}:${ok ? "減った" : "変わらず"}`);
      if (ok) break;
    }
    await sleep(1000);
    const after = (await waitList()) || [];
    const still = after.filter((r) => r.patientNo === patientNo && r.time === hhmm(time));
    if (still.length >= hits.length) return review(`取消にしたあとも一覧に残っています（${trail.join("、")}）`);
    return { result: "cancelled", note: trail.join("、") };
  }

  /**
   * 写したあと：その日の一覧に、患者番号・時刻の行がちょうど1件あるか。
   * 0件のときは not-found を返し、background.js がページを開き直して確かめ直す（開いたままのページの一覧は新しくならないため）
   */
  async function verify({ patientNo, time, memoLine }) {
    const rows = await waitList();
    if (rows === null) return listNotReady();
    const hits = rows.filter((r) => r.patientNo === patientNo && r.time === hhmm(time));
    if (hits.length === 0) return { result: "not-found" };
    if (hits.length !== 1) return review(`写したあと一覧で確かめられません（同じ時刻に${hits.length}件）`);
    const memoSame = memoLine === undefined || sameMemo(hits[0].memo, memoLine);
    return { result: "synced", ...(memoSame ? {} : { note: "受付メモがデジカルの表示と違います" }) };
  }

  // ページ自身の世界（MAIN）で動かす。拡張機能の別世界（isolated）から送った操作では、
  // ステータスのメニューの「取消」が選ばれなかったため（11/21 の試運転）。background.js が executeScript で呼ぶ
  let busy = false;
  globalThis.__laneM3Run = async (op, args) => {
    if (busy) return review("前の操作がまだ終わっていません");
    busy = true;
    try {
      if (args?.dedicated) wakeHiddenTab();
      const state = pageState();
      // 開いている受付一覧の日付が、操作する日と同じか（違う日の一覧を読んで判断しないため）
      if (state === "ok" && args?.pageDate) {
        const shown = await waitFor(() => {
          const b = [...document.querySelectorAll("button")].find((x) => visible(x) && /^\d{4}\/\d{2}\/\d{2}\s*\(.\)$/.test(text(x)));
          return b ? text(b).slice(0, 10) : null;
        }, 10000);
        if (shown !== slashDate(args.pageDate)) return review(`デジカルの受付一覧の日付が違います（画面 ${shown ?? "不明"}・予約 ${slashDate(args.pageDate)}）`);
      }
      if (op === "state") return { state };
      if (state !== "ok") return { result: "not-ready", state };
      const fn = { create, edit, cancel, verify, locateCancel, locateCancelItem, checkGone, registerPatient, fixName }[op];
      if (!fn) return review("知らない操作です");
      return await fn(args);
    } catch (e) {
      try {
        // 途中で止まったら、保存せずに閉じる（キャンセル）
        [...document.querySelectorAll("button")].filter((b) => visible(b) && text(b) === "キャンセル").pop()?.click();
        await sleep(500);
        closeSearchPanel();
      } catch {
        /* 閉じられなくても続けない */
      }
      return review(String(e?.message || e));
    } finally {
      busy = false;
    }
  };
})();

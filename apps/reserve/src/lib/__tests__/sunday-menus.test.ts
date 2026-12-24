/* eslint-disable @typescript-eslint/no-explicit-any -- テストでは応答の JSON をそのまま調べる */
import { writeFileSync } from "node:fs";
import { describe, expect, it } from "vitest";
import { addDays, nowInClinic, toIso } from "@/lib/domain/time";
import { withPhp } from "./php/server";

// 日曜の Web 予約（monshin/tattoo/）で、タトゥー以外に院が日曜の受付を許可したメニュー（日曜メニュー）を選んで予約する。
// 初診・再診それぞれの時間・レーン・予約に付けるメニュー・機器の名前を設定で決める。選べる時刻の決め方はタトゥーと同じ
const h = withPhp({ each: true });
const MAIN = "lane-main";
const L1 = "lane-1";
const L3 = "lane-3";
const TATTOO = "menu-s000099DC1";
const BOTOX_RE = "menu-s00009A18E"; // ボトックス【再診】
const CONSULT = "menu-s0000BB7B7"; // 完全初診
const PEEL = "menu-s00009A18A"; // マッサージピール

/** 今日から3日以上先の日曜 */
function nextSunday(offset = 0): string {
  let d = addDays(nowInClinic().date, 3 + offset * 7);
  while (new Date(`${d}T00:00:00Z`).getUTCDay() !== 0) d = addDays(d, 1);
  return d;
}
const botox = { id: "botox01", name: "ボトックス注射", firstMinutes: 20, firstLaneIds: [MAIN], firstMenuId: CONSULT, repeatMinutes: 10, repeatLaneIds: [MAIN], repeatMenuId: BOTOX_RE, machine: "", note: "" };
const peel = { id: "peel0001", name: "マッサージピール", firstMinutes: 0, firstLaneIds: [], firstMenuId: "", repeatMinutes: 20, repeatLaneIds: [L1, L3], repeatMenuId: PEEL, machine: "", note: "当日はメイクを落としやすい状態でお越しください。" };

/** 受付日時の日の、全部のレーンの Todaysメモに出勤スタッフを入れる（メイン以外は名前がないと日曜の予約を入れないため） */
async function staffAll(slots: string[]) {
  const days = [...new Set(slots.map((x) => x.slice(0, 10)))];
  await h.srv.php(`
    foreach (${JSON.stringify(days)} as $d) foreach (Store::laneAndMenuIds()[0] as $l) Db::i()->put('dayStaff', "$d|$l", ['date' => $d, 'laneId' => $l, 'text' => 'スタッフ' . $l, 'updatedAt' => now_iso()]);
    return true;
  `);
}

async function open(day: string, extra: object = {}) {
  const c = await h.srv.as("staff-admin");
  await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooExplainLaneId: "", tattooSlots: [`${day} 10:00-12:00`], sundayMenus: [botox, peel], ...extra });
  await staffAll(((extra as { tattooSlots?: string[] }).tattooSlots) ?? [`${day} 10:00-12:00`]);
  return c;
}
const addMin = (hm: string, m: number) => { const t = Number(hm.slice(0, 2)) * 60 + Number(hm.slice(3)) + m; return `${String(Math.floor(t / 60)).padStart(2, "0")}:${String(t % 60).padStart(2, "0")}`; };
const slots = async (q: string) => (await (await fetch(`${h.srv.base}/monshin/tattoo/api.php?${q}`)).json()) as any;
const book = async (body: object) => {
  const res = await fetch(`${h.srv.base}/monshin/tattoo/api.php`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
  return { status: res.status, data: (await res.json()) as any };
};
const person = (day: string, time: string, extra: object = {}, phone = "09011112222") => ({
  item: "peel0001",
  agree: true, patientSex: "female",
  visit: "repeat",
  name: "日曜 花子",
  kana: "ニチヨウ ハナコ",
  birthDate: "1990-01-01",
  phone,
  email: "hanako@example.jp",
  date: day,
  time,
  ...extra,
});
const lanesOn = async (c: any, day: string, lane: string) =>
  (await c.get(`/day?date=${day}`)).reservations
    .filter((r: any) => r.laneId === lane && r.status !== "cancelled")
    .map((r: any) => [r.startAt, r.endAt])
    .sort();

describe("日曜メニュー（タトゥー以外の日曜の Web 予約）", () => {
  it("設定：名前・レーン・メニュー・時間を確かめ、id は保存し直しても変わらない", async () => {
    const day = nextSunday();
    const c = await open(day);
    await expect(c.patch("/clinic", { sundayMenus: [{ ...botox, name: " " }] })).rejects.toThrow(/名前を入れて/);
    await expect(c.patch("/clinic", { sundayMenus: [{ ...botox, repeatLaneIds: ["lane-x"] }] })).rejects.toThrow(/レーンが見つかりません/);
    await expect(c.patch("/clinic", { sundayMenus: [{ ...botox, repeatMenuId: "menu-x" }] })).rejects.toThrow(/メニューが見つかりません/);
    await expect(c.patch("/clinic", { sundayMenus: [{ ...botox, repeatMinutes: 12 }] })).rejects.toThrow(/5分刻み/);
    await expect(c.patch("/clinic", { sundayMenus: [{ ...botox, firstMinutes: 0, repeatMinutes: 0 }] })).rejects.toThrow(/初診か再診の時間/);
    await expect(c.patch("/clinic", { sundayMenus: [{ ...botox, repeatMenuId: "" }] })).rejects.toThrow(/レーンと予約に付けるメニュー/);
    const saved = (await c.get("/settings")).clinic.sundayMenus;
    expect(saved.map((x: any) => x.id)).toEqual(["botox01", "peel0001"]);
    // id がない行には作る
    await c.patch("/clinic", { sundayMenus: [{ ...botox, id: "" }] });
    expect((await c.get("/settings")).clinic.sundayMenus[0].id).toMatch(/^[a-z0-9]{10}$/);
  });

  it("まだ保存していなければ、予約枠時間一覧から作ったプリセット（すべてオフ）を出す。オンにしたものだけが予約ページに出る", async () => {
    const day = nextSunday();
    const c = await h.srv.as("staff-admin");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`] });
    await staffAll([`${day} 10:00-12:00`]);
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    expect(presets.length).toBeGreaterThan(10);
    expect(presets.every((x: any) => x.enabled === false)).toBe(true);
    expect(presets.find((x: any) => x.id === "botox")).toMatchObject({ name: "ボトックス注射", firstMinutes: 20, firstLaneIds: [MAIN], repeatMinutes: 10, repeatMenuId: BOTOX_RE });
    expect(presets.find((x: any) => x.id === "massagepeel")).toMatchObject({ repeatMinutes: 20, repeatLaneIds: [L1, L3], repeatMenuId: PEEL });
    let html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).not.toContain('value="m:');
    expect(html).toContain("タトゥー・アートメイク除去のご予約");
    // マッサージピールだけオンにして保存（ほかはオフのまま残る。オフのものはレーン・メニューが空でも保存できる）
    const next = presets.map((x: any) => (x.id === "massagepeel" ? { ...x, enabled: true, repeatMinutes: 25 } : x.id === "botox" ? { ...x, repeatLaneIds: [] } : x));
    await c.patch("/clinic", { sundayMenus: next });
    const saved = (await c.get("/settings")).clinic.sundayMenus;
    expect(saved.length).toBe(presets.length);
    expect(saved.filter((x: any) => x.enabled).map((x: any) => x.id)).toEqual(["massagepeel"]);
    html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).toContain('value="m:massagepeel"');
    expect(html).not.toContain('value="m:botox"');
    expect(await slots("item=massagepeel&visit=repeat")).toMatchObject({ slots: { [day]: ["10:00"] }, duration: "約25分" });
    expect((await slots("item=botox&visit=repeat")).slots).toEqual({});
    expect((await book(person(day, "10:00", { item: "botox" }))).data.fields).toContain("visit");
    // オンにするなら、レーンとメニューが要る
    await expect(c.patch("/clinic", { sundayMenus: next.map((x: any) => (x.id === "botox" ? { ...x, enabled: true } : x)) })).rejects.toThrow(/レーンと予約に付けるメニュー/);
  });

  it("脱毛：レーザーはホームページの部位分け（女性・男性）で、時間は予約枠時間一覧（スプレッドシートが送ると更新。鼻下＋顎などはまとめの時間）。麻酔クリームの有無を聞く。針は性別・VIO と VIO以外の本数・局所麻酔注射で料金の概算", async () => {
    const day = nextSunday();
    const c = await h.srv.as("staff-admin");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`] });
    await staffAll([`${day} 10:00-12:00`]);
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    const laser = presets.find((x: any) => x.id === "laserhair");
    expect(laser.partGroups.map((g: any) => g.name)).toEqual(["女性", "男性"]);
    const women = laser.partGroups[0].parts.map((x: any) => x.name);
    expect(women.slice(0, 5)).toEqual(["眉上・眉間", "鼻下", "顎", "顎下", "両ワキ"]);
    expect(women.at(-1)).toBe("足甲～指先");
    expect(laser.partGroups[1].parts.map((x: any) => x.name)).toContain("両頬");
    expect(women.some((x: string) => x.includes("+顎"))).toBe(false);
    expect(laser).toMatchObject({ neobo: false, creamAsk: true });
    expect(presets.find((x: any) => x.id === "needlehair")).toMatchObject({ name: "針脱毛", countPerMinute: 4, maxMinutes: 180, firstMinutes: 15, firstLaneIds: [L3, L1], firstMenuId: "menu-s0000A43A3", needle: true, machine: "針脱毛の機器" });
    // 針脱毛は確定の連絡に、約14日前に一度剃って伸ばしてくる案内（院長 11/28）
    expect(presets.find((x: any) => x.id === "needlehair").note).toContain("約14日前");
    await c.patch("/clinic", { sundayMenus: presets.map((x: any) => (["laserhair", "needlehair"].includes(x.id) ? { ...x, enabled: true } : x)) });
    // 予約枠時間一覧（スプレッドシート）を Google 連携の鍵で受け取ると、保存済みのレーザー脱毛の時間が入れ替わる
    const rows = [["主に看護師レーン", ""], ["", ""], ["レーザー脱毛", "施術後の掃除とカルテ記載込み"], ["初診説明", "15分"], ["男", ""], ["下肢全部", "90"], ["大腿", "40"], ["下腿～足先", "40"], ["膝", "10"], ["下腿", "30"], ["両頬", "5"], ["鼻下", "10"], ["顎", "10"], ["顎下", "10"], ["鼻下+顎+顎下", "15"], ["鼻下+顎", "10"], ["眉", "10"], ["前腕", "20"], ["前腕～手先", "25"], ["へそ回り", "5"], ["V", "5"], ["IO", "20"], ["VIO", "30"], ["両ワキ", "5"], ["乳輪", "5"], ["肘上10cm", "5"], ["手＋指", "5"], ["足甲～指先", "5"], ["", ""], ["", ""], ["女", ""], ["下肢全部", "60"], ["大腿", "30"], ["下腿～足先", "30"], ["膝", "10"], ["下腿", "20"], ["", ""], ["鼻下", "5"], ["顎", "5"], ["顎下", "5"], ["鼻下+顎+顎下", "10"], ["鼻下+顎", "10"], ["眉", "10"], ["前腕", "20"], ["前腕～手先", "25"], ["へそ回り", "5"], ["V", "5"], ["IO", "15"], ["VIO", "20"], ["両ワキ", "5"], ["乳輪", "5"], ["肘上10cm", "5"], ["手＋指", "5"], ["足甲～指先", "5"]];
    const { token } = await c.post("/device-links", { source: "google" });
    expect((await h.srv.client().raw("POST", "/api/v1/integration/time-sheet", { rows }, {})).status).toBe(401);
    const sent = await h.srv.client().raw("POST", "/api/v1/integration/time-sheet", { rows }, { "X-Integration-Token": token });
    expect(sent.data).toMatchObject({ ok: true, changed: 1 });
    const saved = (await c.get("/settings")).clinic.sundayMenus.find((x: any) => x.id === "laserhair");
    const minOf = (g: number, name: string) => saved.partGroups[g].parts.find((x: any) => x.name === name).minutes;
    expect([minOf(0, "鼻下"), minOf(1, "鼻下"), minOf(1, "両頬"), minOf(0, "太もも"), minOf(1, "太もも")]).toEqual([5, 10, 5, 30, 40]);
    // シートが消された・壊れたときは取り込まず、前の時間のまま（院長 11/20）
    const send = (r: unknown) => h.srv.client().raw("POST", "/api/v1/integration/time-sheet", { rows: r }, { "X-Integration-Token": token });
    const emptied = await send([["主に看護師レーン"], [""], ["レーザー脱毛"]]);
    expect(emptied.status).toBeGreaterThanOrEqual(400);
    const broken = rows.map((r: string[]) => (r[0] === "鼻下" ? ["鼻下", ""] : r));
    expect((await send(broken)).status).toBeGreaterThanOrEqual(400);
    const noCombo = rows.filter((r: string[]) => r[0] !== "鼻下+顎");
    expect((await send(noCombo)).status).toBeGreaterThanOrEqual(400);
    const after = (await c.get("/settings")).clinic.sundayMenus.find((x: any) => x.id === "laserhair");
    expect(after.partGroups).toEqual(saved.partGroups);
    expect(after.firstMinutes).toBe(saved.firstMinutes);
    const st = (await c.get("/settings")).tattoo.sheet;
    expect(st.error).toContain("女の鼻下");
    // 直したシートが届けば取り込み、断った記録は消す
    expect((await send(rows)).status).toBe(200);
    expect((await c.get("/settings")).tattoo.sheet.error).toBe("");
    const idx = (g: number, name: string) => saved.partGroups[g].parts.findIndex((x: any) => x.name === name);
    const q = (g: number, names: string[]) => `item=laserhair&visit=repeat&cream=no&group=${g}&parts=${names.map((n) => idx(g, n)).join(",")}`;
    // 女性 鼻下＋顎＋顎下：ばらなら15分だが、まとめの10分。男性 鼻下＋顎：20分 → まとめの10分。男性 V＋IO：25分 → VIO の30分
    expect((await slots(q(0, ["鼻下", "顎", "顎下"]))).duration).toBe("約10分");
    expect((await slots(q(1, ["鼻下", "顎"]))).duration).toBe("約10分");
    expect((await slots(q(1, ["鼻下", "顎", "両頬"]))).duration).toBe("約15分");
    expect((await slots(q(1, ["Vライン前面", "I+Oライン"]))).duration).toBe("約30分");
    // 初診は説明15分を足す。脱毛は顔以外なので、モニターでもネオボ撮影の枠を取らない
    expect((await slots(q(0, ["Vライン前面", "へそ周り(濃い毛のみ)"]).replace("repeat", "first"))).duration).toBe("約25分");
    expect((await slots(`${q(0, ["Vライン前面"])}&status=monitor`)).duration).toBe("約5分");
    const v = idx(0, "Vライン前面");
    const navel = idx(0, "へそ周り(濃い毛のみ)");
    expect((await book(person(day, "10:00", { item: "laserhair", visit: "first", group: "0", parts: [], cream: "no" }, "09070000001"))).data.fields).toContain("parts");
    expect((await book(person(day, "10:00", { item: "laserhair", visit: "first", group: "0", parts: [v] }, "09070000002"))).data.fields).toContain("cream");
    // 「ご来院前のお願い」〜料金規定の了承がなければ送れない
    expect((await book(person(day, "10:00", { item: "laserhair", visit: "first", group: "0", parts: [v], cream: "no", agree: false }, "09070000003"))).data.fields).toContain("agree");
    expect((await book(person(day, "10:00", { item: "laserhair", visit: "first", group: "0", parts: [v, navel], cream: "yes" }))).status).toBe(201);
    const r = (await c.get(`/day?date=${day}`)).reservations.find((x: any) => x.laneId === L1);
    expect([r.startAt, r.endAt]).toEqual([toIso(day, 600), toIso(day, 625)]);
    expect(r.menuIds).toEqual(["menu-s0000A43A3", "menu-s0000A1344"]);
    expect(r.memo).toContain("部位：女性：Vライン前面・へそ周り(濃い毛のみ)");
    expect(r.memo).toContain("初診の説明：15分");
    expect(r.memo).toContain("麻酔クリーム：希望する");
    // 予約で選んだ「女性」の部位から、患者情報の性別を入れる（問診票で入力済みにする。院長 11/21）
    expect((await c.get(`/patients/${r.patientId}`)).patient.sex).toBe("female");
    // 針の料金（ホームページの料金表から取り込んだもの。税込）
    await h.srv.php(`
      $rows = [['一般部位（男女共通） 20本まで', 12100], ['一般部位（男女共通） 21本以上', 220], ['女性VIO 20本まで', 18150], ['女性VIO 21本以上', 330], ['男性VIO 20本まで', 24200], ['男性VIO 21本以上', 770], ['針代', 4400]];
      foreach ($rows as $i => [$n, $y]) Db::i()->put('price', "hp-needle{$i}", ['id' => "hp-needle{$i}", 'source' => 'homepage', 'category' => '医療ニードル脱毛', 'name' => $n, 'priceYen' => $y, 'priceText' => '', 'order' => $i, 'url' => '']);
      // 送信の回数の制限（1時間に5回）を空にする（この試験は同じところから続けて送るため）
      foreach (Db::i()->all('tattooRate') as $k => $v) Db::i()->delete('tattooRate', (string) $k);
      return true;
    `);
    // 針：VIO 200本＋VIO以外 100本 → 300本で75分。料金は VIO・VIO以外を別々に計算（20本までの料金＋21本目から）
    // 初診も受ける：説明15分＋本数（VIO 20本＋VIO以外 20本 → 10分）で25分
    expect((await slots("item=needlehair&visit=first&countVio=20&countOther=20&sex=female&needleAnes=no")).duration).toBe("約25分");
    const nq = "item=needlehair&visit=repeat&countVio=200&countOther=100&sex=male&needleAnes=yes";
    expect(await slots(nq)).toMatchObject({
      duration: "約75分",
      // 再診は、同じ部位で劣化していなければお持ちの脱毛針を使えるので、脱毛針は合計に入れない（院長 12/12）
      estimate: "VIO以外（100本） 29,700円＋VIO（200本） 162,800円＋局所麻酔注射（約両手面積1つ分） 5,500円＝合計 198,000円（税込）。脱毛針は、同じ部位で劣化していなければお持ちの脱毛針をお使いいただけます（新しく購入する場合は1本 4,400円）（料金は仮の概算です。当日の診察によって異なる場合があります。）",
    });
    expect((await slots("item=needlehair&visit=repeat&countOther=30&sex=female&needleAnes=no")).estimate).toContain("VIO以外（30本） 14,300円＝合計 14,300円（税込）");
    // 初診は脱毛針を最低1本ご購入
    expect((await slots("item=needlehair&visit=first&countOther=30&sex=female&needleAnes=no")).estimate).toContain("VIO以外（30本） 14,300円＋脱毛針（1本） 4,400円＝合計 18,700円（税込）");
    // 「無制限」はやめた（院長 12/12：3時間押さえて100本だと枠がむだになる）。希望本数だけ
    expect((await slots(`item=needlehair&visit=repeat&countVio=${encodeURIComponent("無制限")}&sex=female&needleAnes=no`)).slots).toEqual({});
    // 1回の上限は180分（院長 12/12）：800本（200分）は取れない
    // 超える本数（800本＝200分）は3時間の枠で、その中でできる限り施術（院長 12/12）
    expect((await slots("item=needlehair&visit=repeat&countVio=500&countOther=300&sex=female&needleAnes=no")).duration).toBe("約180分");
    const needle = (extra: object) => person(day, "10:00", { item: "needlehair", ...extra }, "09088889999");
    // 上限いっぱいの720本（180分）で予約（3時間入る日で）
    const day2 = addDays(day, 7);
    await c.patch("/clinic", { tattooSlots: [`${day} 10:00-12:00`, `${day2} 10:00-18:00`] });
    await staffAll([`${day2} 10:00-18:00`]);
    const u = await book({ ...needle({ countVio: 720, countOther: "", sex: "female", needleAnes: "no" }), phone: "09070000005", date: day2, time: "10:00" });
    expect(u.status).toBe(201);
    const um = (await c.get(`/day?date=${day2}`)).reservations.find((x: any) => String(x.memo).includes("VIO：720本"));
    expect(um.memo).toContain("本数：720本");
    expect([um.startAt, um.endAt]).toEqual([toIso(day2, 600), toIso(day2, 780)]);
    // 看護師が2人の日：3時間の枠のすぐ後（13:00）にも別の針脱毛を取れる
    const short = "item=needlehair&visit=repeat&countOther=120&sex=female&needleAnes=no";
    const two = (await slots(short)).slots[day2] ?? [];
    expect(two).toContain("13:00");
    // 看護師が1人の日（1番・3番が同じ人）：3時間の枠の前後30分には別の針脱毛を入れない（院長 12/12：腰の負担）
    await h.srv.php(`Db::i()->put('dayStaff', '${day2}|lane-3', ['date' => '${day2}', 'laneId' => 'lane-3', 'text' => 'スタッフlane-1', 'updatedAt' => now_iso()]); return true;`);
    const one = (await slots(short)).slots[day2] ?? [];
    const tooClose = one.filter((t: string) => t > "12:30" && t < "13:30");
    expect(tooClose).toEqual([]);
    expect(one.length).toBeGreaterThan(0);
    // あとの確かめのため、この予約は消す
    await h.srv.php(`Db::i()->delete('reservation', '${um.id}'); foreach (Db::i()->all('tattooRate') as $k => $v) Db::i()->delete('tattooRate', (string) $k); return true;`);
    const over = await book({ ...needle({ countVio: 500, countOther: 300, sex: "male", needleAnes: "no" }), phone: "09070000007", date: day2, time: "10:00" });
    expect(over.status).toBe(201);
    expect(over.data.end).toBe("13:00");
    const om = (await c.get(`/day?date=${day2}`)).reservations.find((x: any) => String(x.memo).includes("VIO：500本"));
    expect(om.memo).toContain("1回のご予約は3時間までです。その中でできる限り施術いたします");
    await h.srv.php(`Db::i()->delete('reservation', '${om.id}'); foreach (Db::i()->all('tattooRate') as $k => $v) Db::i()->delete('tattooRate', (string) $k); return true;`);
    expect((await book({ ...needle({ countVio: 200, countOther: 100 }), phone: "09070000004" })).data.fields).toContain("needle");
    expect((await book(needle({ countVio: 200, countOther: 100, sex: "male", needleAnes: "yes" }))).status).toBe(201);
    const n = (await c.get(`/day?date=${day}`)).reservations.find((x: any) => x.laneId === L3);
    expect([n.startAt, n.endAt]).toEqual([toIso(day, 600), toIso(day, 675)]);
    expect(n.memo).toContain("本数：300本");
    expect(n.memo).toContain("性別：男性／VIO：200本／VIO以外：100本／局所麻酔注射：希望する");
    expect(n.memo).toContain("料金の概算：");
    expect(n.memo).toContain("当日の診察によって異なる場合があります");
  });

  it("麻酔つきの注入：モニターの有無と麻酔で、4番の麻酔・撮影、40〜60分後の1・3番の施術、医師の診察を分けて取る", async () => {
    const day = nextSunday();
    const c = await h.srv.as("staff-admin");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-13:00`] });
    await staffAll([`${day} 10:00-13:00`]);
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    expect(presets.find((x: any) => x.id === "fillroad")).toMatchObject({ flow: true, creamMinutes: 20, injectionMinutes: 20, anesLaneIds: ["lane-4"], repeatLaneIds: [L1, L3], machine: "インナーフィル" });
    expect(presets.find((x: any) => x.id === "pinkglow")).toMatchObject({ creamMinutes: 20, injectionMinutes: 20 }); // トラネキサム酸スタンプは載せない（12/8）。同じスタンプ注射のピンクグローで確かめる
    expect(presets.find((x: any) => x.id === "juveacell")).toMatchObject({ creamMinutes: 30, injectionMinutes: 30 });
    expect(presets.find((x: any) => x.id === "re2o")).toMatchObject({ creamMinutes: 30, injectionMinutes: 30, repeatLaneIds: [MAIN] });
    // 施術の時間が空ならオンにできない
    await expect(c.patch("/clinic", { sundayMenus: presets.map((x: any) => (x.id === "juveacell" ? { ...x, enabled: true, creamMinutes: 0 } : x)) })).rejects.toThrow(/施術の時間/);
    await c.patch("/clinic", { sundayMenus: presets.map((x: any) => (["fillroad", "pinkglow"].includes(x.id) ? { ...x, enabled: true } : x)) });
    const html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).toContain('value="m:fillroad"');
    expect(html).toContain("モニタープログラム中");
    const q = (st: string, an: string) => `item=fillroad&visit=repeat&status=${st}&anesthesia=${an}`;
    // 院内の麻酔クリーム：施術は 1番の 10:55〜（麻酔 10:00〜10:10 の45分後）。受付の始まりより前に麻酔は取れない
    expect((await slots(q("continue", "cream"))).slots[day]).toEqual(["10:00"]);
    expect((await slots(q("continue", "cream"))).duration).toBe("麻酔クリームのあと約45分お待ちいただき施術（施術は約20分）");
    // 麻酔の注射：待ちなし・注射の時間
    expect(await slots(q("continue", "injection"))).toMatchObject({ slots: { [day]: ["10:00"] }, duration: "約20分" });
    expect((await book(person(day, "10:00", { item: "fillroad", status: "continue", anesthesiaType: "" }))).data.fields).toContain("flow");
    expect((await book(person(day, "10:00", { item: "fillroad", status: "monitor", anesthesiaType: "cream" }))).status).toBe(201);
    const on = async () => (await c.get(`/day?date=${day}`)).reservations.filter((r: any) => r.status !== "cancelled");
    let rs = await on();
    const neobo = rs.find((r: any) => r.laneId === "lane-4");
    const treat = rs.find((r: any) => r.laneId === L1);
    expect([neobo.startAt, neobo.endAt, neobo.menuIds]).toEqual([toIso(day, 600), toIso(day, 615), ["menu-s0000B6B52"]]);
    expect([treat.startAt, treat.endAt, treat.menuIds]).toEqual([toIso(day, 660), toIso(day, 680), ["menu-s0000B6EB7"]]);
    expect(treat.memo).toContain("モニター");
    expect(treat.memo).toContain("麻酔：院内の麻酔クリーム");
    // この治療は初めて・麻酔の注射：待ちなしで施術、最初の10分にメインで医師の診察。インナーフィルは1番と3番で同じ時刻に入れない（1番 11:00〜11:20 と重ならない）
    expect((await book(person(day, "10:00", { item: "pinkglow", status: "new", anesthesiaType: "injection" }, "09012120000"))).status).toBe(201);
    rs = await on();
    const doc = rs.find((r: any) => r.laneId === MAIN);
    const glow = rs.filter((r: any) => r.laneId === L1 || r.laneId === L3).find((r: any) => r.memo.includes("ピンクグロー"));
    expect([glow.startAt, glow.endAt]).toEqual([toIso(day, 600), toIso(day, 620)]);
    expect([doc.startAt, doc.endAt]).toEqual([toIso(day, 600), toIso(day, 610)]);
    // 1番で 11:00〜11:20 にフィルロードがあるので、3番の空きでも 11:00 からの施術は出さない
    const next = (await slots(q("continue", "injection"))).slots[day];
    expect(next).not.toContain("11:00");
  });

  it("タトゥー除去・アートメイク除去も日曜メニューとしてそれぞれオン・オフできる", async () => {
    const day = nextSunday();
    const c = await open(day, { sundayMenus: [] });
    const tattoo = { kind: "tattoo", agree: true, patientSex: "female", visit: "repeat", rects: [[2, 2]], anesthesia: "no", name: "除去 花子", kana: "ジョキョ ハナコ", birthDate: "1990-01-01", phone: "09031310000", email: "t@example.jp", date: day, time: "10:00" };
    await c.patch("/clinic", { tattooKindOn: false });
    let html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).not.toContain('value="tattoo"');
    expect(html).toContain('value="artmake"');
    expect((await book(tattoo)).data.error).toBe("closed");
    expect((await book({ ...tattoo, kind: "artmake", rects: [[1, 3]] })).status).toBe(201);
    // 両方オフで日曜メニューもなければ、予約ページは閉じる
    await c.patch("/clinic", { artmakeKindOn: false });
    html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).toContain("現在、日曜日のご予約は受け付けておりません");
    // 日曜メニューだけでも開く
    await c.patch("/clinic", { sundayMenus: [peel] });
    html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).toContain('value="m:peel0001"');
    expect(html).not.toContain('value="artmake"');
    expect((await c.get("/settings")).clinic).toMatchObject({ tattooKindOn: false, artmakeKindOn: false });
  });

  it("予約ページに許可したメニューが出て、受け付ける区分だけを選べる。空きはタトゥーと同じ決め方で、レーンは空いているほうへ", async () => {
    const day = nextSunday();
    const c = await open(day);
    const html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).toContain("日曜日のご予約");
    expect(html).toContain('value="m:botox01"');
    expect(html).toContain('value="m:peel0001" data-first="" data-repeat="1"');
    expect(html).toContain("タトゥー・刺青の除去");
    // マッサージピールは再診だけ（初診は時刻を出さず、送っても断る）
    expect((await slots("item=peel0001&visit=first")).slots).toEqual({});
    expect((await book(person(day, "10:00", { visit: "first" }))).data.fields).toContain("visit");
    expect(await slots("item=peel0001&visit=repeat")).toMatchObject({ slots: { [day]: ["10:00"] }, duration: "約20分" });
    expect((await book(person(day, "10:00"))).status).toBe(201);
    // 1番が 10:00〜10:20 で埋まった：3番の 10:00 と、1番の続き 10:20
    expect((await slots("item=peel0001&visit=repeat")).slots).toEqual({ [day]: ["10:00", "10:20"] }); // 受付の終わりに合わせた 11:40 は出さない（日曜・限定メニュー日は、後ろに予約がないのに受付の終わりに合わせた時刻は出さない。院長 12/17）
    expect((await book(person(day, "10:00", {}, "09022223333"))).status).toBe(201);
    expect(await lanesOn(c, day, L1)).toEqual([[toIso(day, 600), toIso(day, 620)]]);
    expect(await lanesOn(c, day, L3)).toEqual([[toIso(day, 600), toIso(day, 620)]]);
    const memo = (await c.get(`/day?date=${day}`)).reservations.find((r: any) => r.laneId === L1).memo;
    expect(memo).toContain("マッサージピール（Web予約・日曜）再診");
    // ボトックスの初診はメインに20分（予約に付けるメニューは初診の分）
    expect((await book(person(day, "10:00", { item: "botox01", visit: "first" }, "09033334444"))).status).toBe(201);
    const main = (await c.get(`/day?date=${day}`)).reservations.find((r: any) => r.laneId === MAIN);
    expect([main.startAt, main.endAt, main.menuIds]).toEqual([toIso(day, 600), toIso(day, 620), [CONSULT]]);
    // タトゥーの照射も同じメインの空きから（ボトックスのすぐ後ろ）
    expect((await slots("area=5&visit=repeat")).slots).toEqual({ [day]: ["10:20"] }); // 受付の終わりに合わせた時刻は出さない（日曜・限定メニュー日。院長 12/17）
    // 知らないメニュー
    expect((await book(person(day, "10:40", { item: "nothing" }))).data.fields).toContain("kind");
  });

  it("同じ機器の名前のメニュー同士（タトゥーの照射を含む）は、レーンが違っても同じ時刻に入れない", async () => {
    const day = nextSunday();
    await open(day, { tattooMachine: "ピコ", sundayMenus: [botox, { ...peel, machine: "ピコ" }] });
    const tattoo = { kind: "tattoo", agree: true, patientSex: "female", visit: "repeat", rects: [[2, 2.5]], anesthesia: "no", name: "除去 花子", kana: "ジョキョ ハナコ", birthDate: "1990-01-01", phone: "09044445555", email: "t@example.jp", date: day, time: "10:00" };
    expect((await book(tattoo)).status).toBe(201); // メイン 10:00〜10:05
    // ピールは 1番・3番とも 10:00 は機器が使用中。機器が空いた後（10:05。来院は 00・10・15… 分なので 10:10）からなら入る（院長 11/21・12/10）
    expect((await slots("item=peel0001&visit=repeat")).slots).toEqual({ [day]: ["10:10"] });
    // 機器の名前がなければ入れる
    const c = await h.srv.as("staff-admin");
    await c.patch("/clinic", { tattooMachine: "" });
    expect((await slots("item=peel0001&visit=repeat")).slots).toEqual({ [day]: ["10:00"] });
  });

  it("メイン以外のレーンは、その日の Todaysメモに出勤スタッフの名前がなければ日曜の予約を入れない。メインは名前がなくても入れる（院長 11/27）", async () => {
    const day = nextSunday(5);
    await open(day);
    const note = (lane: string, text: string) => h.srv.php(`Store::setDayStaff('${day}', '${lane}', '${text}'); return true;`);
    // Todaysメモは判定に使わない（院長 12/7：出勤スタッフの行とは別）
    await h.srv.php(`foreach (Store::laneAndMenuIds()[0] as $l) Store::setDayNote('${day}', $l, '休み・連絡事項'); return true;`);
    await h.srv.php(`foreach (Store::laneAndMenuIds()[0] as $l) Db::i()->delete('dayStaff', '${day}|' . $l); return true;`);
    // 1番・3番ともに名前なし → ピール（1番・3番）は出ない。ボトックス（メイン）は出る
    expect((await slots("item=peel0001&visit=repeat")).slots).toEqual({});
    expect((await slots("item=botox01&visit=repeat")).slots).toEqual({ [day]: ["10:00"] });
    // 3番にだけ名前 → 3番に入る
    await note(L3, "山田");
    expect((await slots("item=peel0001&visit=repeat")).slots).toEqual({ [day]: ["10:00"] });
    expect((await book(person(day, "10:00", { item: "peel0001", visit: "repeat" }, "09033334444"))).status).toBe(201);
    const c = await h.srv.as("staff-admin");
    const r = (await c.get(`/day?date=${day}`)).reservations.find((x: any) => x.menuIds.includes(PEEL));
    expect(r.laneId).toBe(L3);
  });

  it("同じ機器（ピコ）のメニューは、Web で受け付けていないもの（シミ取り）でも、院内で入れた予約と同じ時刻に入れない（院長 11/27）", async () => {
    const day = nextSunday(6);
    const spot = { ...peel, id: "spot0001", name: "シミ取り", enabled: false, repeatLaneIds: [MAIN], repeatMenuId: BOTOX_RE, machine: "ピコ", note: "" };
    const c = await open(day, { tattooMachine: "ピコ", sundayMenus: [botox, { ...peel, machine: "ピコ" }, spot] });
    // 院内でシミ取り（メイン 10:00〜10:20）を入れた
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09012120000" });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [BOTOX_RE], startAt: toIso(day, 600), endAt: toIso(day, 620) });
    // ピール（ピコ）は 10:20 から
    expect((await slots("item=peel0001&visit=repeat")).slots).toEqual({ [day]: ["10:20"] });
  });

  it("タトゥーを受け付けない設定でも、日曜メニューだけで予約ページを開ける。確定の連絡にそのメニューの案内と日曜の案内", async () => {
    const day = nextSunday();
    await open(day, { tattooMenuId: "", accessUrl: "https://example.jp/clinic/access/" });
    const html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).toContain("日曜日のご予約");
    expect(html).not.toContain('value="tattoo"');
    expect(html).not.toContain("照射部位の産毛");
    const tattoo = await book({ kind: "tattoo", agree: true, patientSex: "female", visit: "repeat", rects: [[2, 2]], name: "a", kana: "a", birthDate: "1990-01-01", phone: "09011110000", email: "a@example.jp", date: day, time: "10:00" });
    expect(tattoo.data.error).toBe("closed");
    const out = await h.srv.php(`
      Db::i()->setMeta('reminderSettings', [...Reminder::defaults(), 'fromEmail' => 'info@example.jp']);
      $sent = [];
      Reminder::$transport = function ($m, $to, $headers, $body) use (&$sent) { $sent[] = [$to, $body]; return [200, '']; };
      $r = TattooBooking::book(['agree' => true, 'patientSex' => 'female', 'item' => 'peel0001', 'visit' => 'repeat', 'name' => 'ピール 花子', 'kana' => 'ピール ハナコ', 'birthDate' => '1990-01-01', 'phone' => '09055556666', 'email' => 'peel@example.jp', 'date' => '${day}', 'time' => '10:00'], '127.0.0.9');
      return ['r' => $r, 'sent' => $sent];
    `);
    expect(out.r).toMatchObject({ ok: true, mailed: true, time: "10:00", end: "10:20", duration: "約20分" });
    const body = out.sent[0][1];
    expect(body).toContain("マッサージピールのご予約を承りました");
    expect(body).not.toContain("（日曜日）");
    expect(body).not.toContain("所要時間：");
    expect(body).not.toContain("までにお願いします");
    expect(body).toContain("【ご来院前のお願い】\nお顔の診察や施術を受ける方は、当日はノーメイクでお越しください。化粧水や色のつかないスキンケアは可能です。ファンデーションを軽く拭き取っても残りがあると、レーザーの照射に悪影響があります。\n当日はメイクを落としやすい状態でお越しください。");
    expect(body).toContain("美容皮膚科予約済の方専用入口");
    expect(body).toContain("【キャンセル・日程変更にかかる料金規定】");
    expect(body).toContain("アクセス：https://example.jp/clinic/access/");
    expect(body).not.toContain("産毛");
    expect(body).not.toContain("照射する部分");
  });

  it("リマインドの日曜の案内は、日曜メニューの予約なら日曜の来院のときだけ足す（同じメニューを平日にも使うため）", async () => {
    const day = nextSunday();
    await open(day);
    const monday = addDays(day, 1);
    const out = await h.srv.php(`
      $p = ['name' => '日曜 花子'];
      return [
        Reminder::compose(['patient' => $p, 'date' => '${day}', 'arrivalAt' => '${day}T10:00:00+09:00', 'menuNames' => [], 'menuIds' => ['${PEEL}']], 'd1', 'line')['text'],
        Reminder::compose(['patient' => $p, 'date' => '${monday}', 'arrivalAt' => '${monday}T10:00:00+09:00', 'menuNames' => [], 'menuIds' => ['${PEEL}']], 'd1', 'line')['text'],
      ];
    `);
    expect(out[0]).toContain("【日曜日・限定メニュー日のご来院について】");
    expect(out[1]).not.toContain("限定メニュー日のご来院");
  });
  it("予約ページは設定の並び順。メニューが7つ以上で分類が2つ以上なら、まず分類を選ぶ", async () => {
    const day = nextSunday();
    const c = await open(day);
    // 少ないうち（タトゥー・アートメイク・2つ）は分類を出さない
    let html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).not.toContain('name="cat"');
    const shots = ["inj01", "inj02", "inj03", "inj04"].map((id, k) => ({ ...botox, id, name: `注射${k + 1}`, category: "注射・注入" }));
    await c.patch("/clinic", {
      sundayMenus: [{ ...botox, category: "注射・注入" }, { ...peel, category: "ピーリング" }, ...shots],
      sundayOrder: ["peel0001", "inj02", "tattoo", "botox01"],
      removalCategory: "タトゥー・アートメイク除去",
    });
    const got = await c.get("/settings");
    expect(got.clinic.sundayOrder).toEqual(["peel0001", "inj02", "tattoo", "botox01"]);
    expect(got.clinic.sundayMenus.find((m: any) => m.id === "inj01").category).toBe("注射・注入");
    html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    // 分類は、いちばん上にあるメニューの分類から：ピーリング → 注射・注入 → 除去
    const cats = [...html.matchAll(/name="cat" value="([^"]+)"/g)].map((m) => m[1]);
    expect(cats).toEqual(["ピーリング", "注射・注入", "タトゥー・アートメイク除去"]);
    // 施術は並び順どおり。並び順にないものは、設定の一覧ですぐ上のメニューのすぐ下に（院長 12/14）
    const kinds = [...html.matchAll(/name="kind" value="([^"]+)"/g)].map((m) => m[1]);
    expect(kinds).toEqual(["m:peel0001", "m:inj01", "m:inj02", "m:inj03", "m:inj04", "tattoo", "artmake", "m:botox01"]);
    expect(html).toContain('data-cat="注射・注入"');
  });

  it("分類を入れる前に保存したメニューは、見本の分類を使う", async () => {
    const day = nextSunday();
    await open(day);
    const out = await h.srv.php(`
      $c = Store::clinic();
      $c['sundayMenus'] = array_map(function ($it) { unset($it['category']); $it['id'] = 'botox'; return $it; }, array_slice($c['sundayMenus'], 0, 1));
      Db::i()->setMeta('clinic', $c);
      return TattooBooking::settings()['items'][0]['category'] ?? null;
    `);
    expect(out).toBe("注射・注入");
  });
  it("日曜メニューを全部（見本の全件・説明つき）並べ替えて保存しても、大きすぎると断られない", async () => {
    const day = nextSunday();
    const c = await h.srv.as("staff-admin");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`] });
    await staffAll([`${day} 10:00-12:00`]);
    const presets = (await c.get("/settings")).clinic.sundayMenus as any[];
    const all = [...presets].reverse().map((x: any) => ({ ...x, note: "ご来院前のお願い：".padEnd(150, "あ") }));
    expect(JSON.stringify({ sundayMenus: all }).length).toBeGreaterThan(16_384);
    await c.patch("/clinic", { sundayMenus: all });
    expect((await c.get("/settings")).clinic.sundayMenus.map((x: any) => x.id)).toEqual(all.map((x: any) => x.id));
  });
  it("見本（すべてオフ）は、そのまま保存できる。分類も入っている", async () => {
    const day = nextSunday();
    await open(day);
    const out = await h.srv.php(`
      $p = TattooBooking::presets();
      [$lanes, $menus] = Store::laneAndMenuIds();
      $n = TattooBooking::normalizeItems($p, $lanes, $menus);
      return ['count' => count($n), 'on' => count(array_filter($n, fn($x) => $x['enabled'])), 'noCat' => array_values(array_map(fn($x) => $x['id'], array_filter($n, fn($x) => $x['category'] === ''))), 'cats' => array_values(array_unique(array_column($n, 'category'))), 'oral' => in_array('oral', array_column($n, 'id'), true), 'qruby' => in_array('qruby', array_column($n, 'id'), true)];
    `);
    expect(out.count).toBe(41); // 12/8：トラネキサム酸スタンプ・ミラクルL・TCA を載せない // 12/8：ジュブアセル医師施術・ミケランジェロ・モニター終了後の経過診察を足した
    expect(out.on).toBe(0);
    expect(out.noCat).toEqual([]);
    expect(out.oral).toBe(false);
    expect(out.qruby).toBe(false);
    expect(out.cats).toEqual(expect.arrayContaining(["注射・注入", "除去・美白・レーザー", "ピーリング", "ダーマペン", "脱毛", "たるみ", "薄毛", "ゼオスキン", "内服"]));
  });
  it("プレビュー：設定を読めるスタッフに渡す印で、受け付けがオフでも患者の画面を開ける。オフのメニューも出せる。デモで最後まで操作できる（何も残さない）", async () => {
    const day = nextSunday();
    const c = await open(day, { tattooEnabled: false, sundayMenus: [botox, { ...peel, enabled: false }] });
    // 設定の画面には、予約ページのアドレスがあるときだけプレビューのアドレスを渡す（この試験の環境にはない）
    expect((await c.get("/settings")).tattoo.preview).toBe("");
    const page = async (q: string) => (await fetch(`${h.srv.base}/monshin/tattoo/${q}`)).text();
    const token = (await h.srv.php(`return TattooBooking::previewToken();`)) as string;
    expect(token).toMatch(/^\d{10}\.[A-Za-z0-9_-]+$/);
    // 印がないと、受け付けオフの画面
    expect(await page("")).toContain("受け付けておりません");
    expect(await page("?preview=1234567890.abcdefghijklmnopqrstuvwxyz")).toContain("受け付けておりません");
    // 印があれば、オンのメニューで開く
    const on = await page(`?preview=${token}`);
    expect(on).toContain("プレビュー（院のスタッフ用）");
    expect(on).toContain('value="m:botox01"');
    expect(on).not.toContain('value="m:peel0001"');
    expect(on).toContain('data-preview="'); // 12/8 からはデモ（最後まで操作でき、何も残さない）
    // オフも含めて
    const all = await page(`?preview=${token}&all=1`);
    expect(all).toContain('value="m:peel0001"');
    // 期限切れは開かない
    const out = await h.srv.php(`return [TattooBooking::previewValid(TattooBooking::previewToken(time() - 8000)), TattooBooking::previewValid(TattooBooking::previewToken())];`);
    expect(out).toEqual([false, true]);
  });
  it("当院の美容皮膚科の初診・再診と今回の治療内容から区分を決め、メモに残す。初診の方には確定の連絡で問診票を案内する", async () => {
    const day = nextSunday();
    const c = await open(day);
    // 初診：保険通院歴・当日施術の希望がないと送れない
    const base = { ...person(day, "10:00"), item: "botox01", visit: "", email: "shoshin@example.jp" };
    const bad = await book({ ...base, clinicVisit: "initial" });
    expect(bad.status).toBe(422);
    expect(bad.data.fields).toContain("initialInfo");
    // 再診は今回の治療内容がないと送れない
    expect((await book({ ...base, clinicVisit: "returning" })).data.fields).toContain("status");
    const out = await h.srv.php(`
      Db::i()->setMeta('reminderSettings', [...Reminder::defaults(), 'fromEmail' => 'info@example.jp']);
      Db::i()->setMeta('lineLink', ['liffId' => '1234567890-QuEsTiOn', 'loginChannelId' => '1234567890']);
      $sent = [];
      Reminder::$transport = function ($m, $to, $headers, $body) use (&$sent) { $sent[] = (string) $body; return [200, '']; };
      $r = TattooBooking::book(json_decode('${JSON.stringify({ ...base, clinicVisit: "initial", insuranceHistory: "無", sameDayTreatment: "有", referrer: "山田さん" })}', true), '127.0.0.31');
      $res = array_values(array_filter(Db::i()->all('reservation'), fn($x) => str_contains((string) ($x['memo'] ?? ''), '当院の美容皮膚科')));
      return ['r' => $r, 'memo' => $res[0]['memo'] ?? '', 'mail' => $sent[0] ?? ''];
    `);
    // 初診 → 初めての時間（ボトックスの初診20分）
    expect(out.r).toMatchObject({ ok: true, time: "10:00", end: "10:20" });
    expect(out.memo).toContain("当院の美容皮膚科：初診（保険通院歴：無、当日施術の希望：有）");
    expect(out.memo).toContain("紹介者：山田さん");
    expect(out.mail).toMatch(/のご予約を承りました。\nアレルギーや内服など事前問診票をご回答ください。\nhttps:\/\/liff\.line\.me\/1234567890-QuEsTiOn/);
    expect(out.mail).toContain("https://liff.line.me/1234567890-QuEsTiOn");
    expect(out.r.questionnaire).toBe("https://liff.line.me/1234567890-QuEsTiOn");
    // 再診で継続 → 再診の時間（10分）。問診票の記録がなければ案内する
    const r2 = await h.srv.php(`
      $sent = [];
      Reminder::$transport = function ($m, $to, $headers, $body) use (&$sent) { $sent[] = (string) $body; return [200, '']; };
      Db::i()->setMeta('reminderSettings', [...Reminder::defaults(), 'fromEmail' => 'info@example.jp']);
      $r = TattooBooking::book(json_decode('${JSON.stringify({ ...base, time: "10:20", phone: "09088887777", name: "再診 太郎", kana: "サイシン タロウ", clinicVisit: "returning", status: "continue" })}', true), '127.0.0.32');
      return ['r' => $r, 'mail' => $sent[0] ?? ''];
    `);
    expect(r2.r).toMatchObject({ ok: true, questionnaire: "https://liff.line.me/1234567890-QuEsTiOn" });
    expect(r2.r.end).toBe(addMin(r2.r.time, 10));
    // 問診票の記録がない再診の方には案内する（院長 11/21：最後の問診票から1年たっていれば再診でも）
    expect(r2.mail).toContain("アレルギーや内服など事前問診票をご回答ください。");
    const q = await h.srv.php(`
      $day = '${day}';
      $put = fn($id, $pid, $at) => Db::i()->put('questionnaire', $id, ['id' => $id, 'patientId' => $pid, 'submittedAt' => $at, 'receivedAt' => '2026-10-06T00:00:00Z']);
      $put('q-old', 'pat-old', str_replace('-', '/', add_days($day, -400)) . ' 10:00:00');
      $put('q-new', 'pat-new', str_replace('-', '/', add_days($day, -300)) . ' 10:00:00');
      $ret = ['clinicReturning' => true, 'date' => $day];
      return [
        TattooBooking::askQuestionnaire($ret, 'pat-old'),
        TattooBooking::askQuestionnaire($ret, 'pat-new'),
        TattooBooking::askQuestionnaire($ret, 'pat-none'),
        TattooBooking::askQuestionnaire(['clinicInitial' => true, 'date' => $day], 'pat-new'),
        TattooBooking::askQuestionnaire(['date' => $day], 'pat-none'),
      ];
    `);
    expect(q).toEqual([true, false, true, true, false]);
    void c;
  });
  it("ほくろ除去は個数を1つだけ選ぶ（顔1〜4個 15分・15個まで 20分・20個以上 30分）。色素レーザーは範囲（どれも10分、初診は20分）", async () => {
    const day = nextSunday();
    const out = await h.srv.php(`
      $h = TattooBooking::hokuroParts(['id' => 'hokuro', 'name' => 'ほくろ除去', 'enabled' => true, 'firstMinutes' => 20, 'firstLaneIds' => ['lane-main'], 'firstMenuId' => '', 'repeatMinutes' => 0, 'repeatLaneIds' => [], 'repeatMenuId' => '', 'machine' => '', 'note' => '']);
      return [
        TattooBooking::itemMinutes($h, true, ['group' => 0, 'parts' => [0]]),
        TattooBooking::itemMinutes($h, true, ['group' => 0, 'parts' => [2]]),
        TattooBooking::itemMinutes($h, true, ['group' => 0, 'parts' => [0, 1]]),
        TattooBooking::accepts($h, false),
        TattooBooking::pickText($h, ['group' => 0, 'parts' => [1]]),
        TattooBooking::pickLabel($h),
        TattooBooking::itemMinutes(TattooBooking::dyeParts(['id' => 'dyelaser', 'firstMinutes' => 20, 'repeatMinutes' => 10]), true, ['group' => 0, 'parts' => [0]]),
        TattooBooking::itemMinutes(TattooBooking::dyeParts(['id' => 'dyelaser', 'firstMinutes' => 20, 'repeatMinutes' => 10]), false, ['group' => 0, 'parts' => [3]]),
      ];
    `);
    expect(out).toEqual([15, 30, null, false, "顔15個までまとめ", "個数", 20, 10]);
    void day;
  });
  it("たるみは ハイフ → マリオネットのセット → 首のしわ → その他（自由記載）。口元たるみ・ぽにょりんはセットにまとめる。脂肪溶解注射は注射・注入のまま", async () => {
    const day = nextSunday();
    await open(day);
    const out = await h.srv.php(`
      $p = TattooBooking::presets();
      $sag = array_values(array_filter($p, fn($x) => $x['category'] === 'たるみ'));
      $fat = array_values(array_filter($p, fn($x) => $x['id'] === 'fatx'))[0];
      $ids = array_column($p, 'id');
      return ['sag' => array_column($sag, 'name'), 'fat' => [$fat['name'], $fat['category']], 'gone' => array_values(array_intersect(['mouthsag', 'ponyorin'], $ids))];
    `);
    expect(out.sag).toEqual(["ハイフ", "たるみマリオネットライン集中治療（ハイフ＋ヒアルロン酸＋ぽにょりん割引セット）", "首のしわ（ヒアルロン酸か肌育注射）"]); // 12/8 名前を変えた。その他は「その他」の分類へ（院長 12/8）
    expect(out.fat).toEqual(["Fat X（脂肪溶解注射）", "注射・注入"]);
    expect(out.gone).toEqual([]);
  });
  it("炭酸ガスは範囲で施術の時間（全顔15分・部分10分、麻酔の種類によらない）。4番で麻酔クリーム10分→40〜60分後にメインで施術。ぴったり入らなければ出さない", async () => {
    const day = nextSunday();
    const c = await h.srv.as("staff-admin");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`] });
    await staffAll([`${day} 10:00-12:00`]);
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    const co2 = presets.find((x: any) => x.id === "co2frac");
    expect(co2).toMatchObject({ flow: true, injectionMinutes: 0, pickOne: true, pickLabel: "範囲", repeatLaneIds: [MAIN] });
    const out = await h.srv.php(`
      $co2 = json_decode('${JSON.stringify(co2)}', true);
      $co2 = [...$co2, 'enabled' => true];
      return [
        TattooBooking::accepts($co2, false),
        TattooBooking::itemMinutes($co2, false, ['status' => 'continue', 'anesthesia' => 'cream', 'group' => 0, 'parts' => [0]]),
        TattooBooking::itemMinutes($co2, false, ['status' => 'continue', 'anesthesia' => 'self', 'group' => 0, 'parts' => [1]]),
        TattooBooking::itemMinutes($co2, false, ['status' => 'continue', 'anesthesia' => 'cream']),
        TattooBooking::itemMinutes($co2, false, ['status' => 'continue', 'anesthesia' => 'injection', 'group' => 0, 'parts' => [0]]),
        TattooBooking::pickText($co2, ['status' => 'continue', 'anesthesia' => 'cream', 'group' => 0, 'parts' => [1]]),
      ];
    `);
    expect(out).toEqual([true, 15, 10, null, null, "範囲：部分／今回：継続／コース消化／麻酔：院内の麻酔クリーム"]);
    await c.patch("/clinic", { sundayMenus: presets.map((x: any) => (x.id === "co2frac" ? { ...x, enabled: true } : x)) });
    const q = "item=co2frac&visit=repeat&status=continue&anesthesia=cream&group=0&parts=0";
    expect((await slots(q)).slots[day]).toEqual(["10:00"]);
    expect((await book(person(day, "10:00", { item: "co2frac", status: "continue", anesthesiaType: "cream", group: 0, parts: [0] }))).status).toBe(201);
    expect(await lanesOn(c, day, "lane-4")).toEqual([[toIso(day, 600), toIso(day, 610)]]);
    expect(await lanesOn(c, day, MAIN)).toEqual([[toIso(day, 660), toIso(day, 675)]]); // 施術はキリのよい 11:00、待ち50分（院長 12/10）
    // メインが 10:40〜12:00 埋まっていると、麻酔の40〜60分後に施術が入らないので出さない
    const p = await c.post("/patients", { name: "院内 太郎", kana: "インナイ タロウ", birthDate: "1980-01-01" });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 670), endAt: toIso(day, 720) });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 600), endAt: toIso(day, 655) });
    expect((await slots(q)).slots[day] ?? []).toEqual([]);
  });
  it("受付日時が 10:00-11:00・11:00-12:00 と分かれていても1つの時間帯として計算する（11:00 の予約の手前にくっつく時刻も出す。院長 12/10）", async () => {
    const day = nextSunday(11);
    const c = await open(day, { tattooSlots: [`${day} 10:00-11:00`, `${day} 11:00-12:00`] });
    const p = await c.post("/patients", { name: "院内 三郎", kana: "インナイ サブロウ", birthDate: "1980-01-01" });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 600), endAt: toIso(day, 620) });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 660), endAt: toIso(day, 720) });
    expect((await slots("item=botox01&visit=repeat&status=continue")).slots[day]).toEqual(["10:20", "10:50"]);
  });
  it("日曜・限定メニュー日は、後ろに予約がないのに受付の終わりに合わせた枠（麻酔を1時間前に始めて受付の終わりに終わる形）は出さない（院長 12/17：予約が入らなければ閉めて帰る日。12/10 の決まりを取りやめ）", async () => {
    const day = nextSunday(13);
    const c = await h.srv.as("staff-admin");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`] });
    await staffAll([`${day} 10:00-12:00`]);
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    await c.patch("/clinic", { sundayMenus: presets.map((x: any) => (x.id === "co2frac" ? { ...x, enabled: true } : x)) });
    const p = await c.post("/patients", { name: "院内 四郎", kana: "インナイ シロウ", birthDate: "1980-01-01" });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 600), endAt: toIso(day, 680) });
    // メインは 11:20〜12:00 が空き。受付の終わり（12:00）に合わせて 11:50 から施術する形（麻酔 11:00）は出さない
    const s = (await slots("item=co2frac&visit=repeat&status=continue&anesthesia=cream&group=0&parts=1")).slots[day] ?? [];
    expect(s).not.toContain("11:00");
  });
  it("麻酔クリームは4番が出勤していれば4番。4番が埋まっている時刻は、待ち時間を変えて4番でできる時刻を出し、1番・3番は使わない（院長 12/10）", async () => {
    const day = nextSunday(9);
    const c = await h.srv.as("staff-admin");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`] });
    await staffAll([`${day} 10:00-12:00`]);
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    await c.patch("/clinic", { sundayMenus: presets.map((x: any) => (x.id === "co2frac" ? { ...x, enabled: true } : x)) });
    const p = await c.post("/patients", { name: "院内 次郎", kana: "インナイ ジロウ", birthDate: "1980-01-01" });
    // 4番は 10:00〜10:10 埋まっている（今までは同じ 10:00 に1番で麻酔をしていた）
    await c.post("/reservations", { patientId: p.id, laneId: "lane-4", menuIds: [CONSULT], startAt: toIso(day, 600), endAt: toIso(day, 610) });
    const q = "item=co2frac&visit=repeat&status=continue&anesthesia=cream&group=0&parts=0";
    const s = (await slots(q)).slots[day];
    expect(s).toContain("10:10");
    expect(s).not.toContain("10:00");
    // 麻酔クリームから始まる来院は 00・10・15・20・30・40・45・50 分だけ（院長 12/10）
    for (const t of s) expect([0, 10, 15, 20, 30, 40, 45, 50]).toContain(Number(t.slice(3)));
    expect((await book(person(day, "10:10", { item: "co2frac", status: "continue", anesthesiaType: "cream", group: 0, parts: [0] }, "09077770009"))).status).toBe(201);
    expect(await lanesOn(c, day, "lane-4")).toEqual([[toIso(day, 600), toIso(day, 610)], [toIso(day, 610), toIso(day, 620)]]);
    expect(await lanesOn(c, day, L1)).toEqual([]);
  });
  it("ピコは2番ベッド（メイン）にあるので、ピコを使っている間の炭酸ガスは3番へ（医師の枠をメインに）。メインで炭酸ガスの間はピコを使わない。シミの名のメニューもピコ（院長 11/27）", async () => {
    const day = nextSunday(7);
    const c = await h.srv.as("staff-admin");
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    const co2 = { ...presets.find((x: any) => x.id === "co2frac"), enabled: true, machine: "炭酸ガス" };
    const toning = { ...peel, machine: "ディスカバリーピコプラス" }; // 1番・3番でピコ
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooMachine: "ディスカバリーピコプラス", tattooSlots: [`${day} 10:00-12:00`], sundayMenus: [botox, toning, co2] });
    await staffAll([`${day} 10:00-12:00`]);
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09012121212" });
    // 1番でピコ 10:00〜10:20
    await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: [PEEL], startAt: toIso(day, 600), endAt: toIso(day, 620) });
    const q = "item=co2frac&visit=repeat&status=continue&anesthesia=self&group=0&parts=0";
    expect((await slots(q)).slots[day]).toContain("10:00");
    expect((await book(person(day, "10:00", { item: "co2frac", status: "continue", anesthesiaType: "self", group: 0, parts: [0] }, "09077770001"))).status).toBe(201);
    // 炭酸ガスは3番、医師はメイン（同じ時間）
    expect(await lanesOn(c, day, L3)).toEqual([[toIso(day, 600), toIso(day, 615)]]);
    expect(await lanesOn(c, day, MAIN)).toEqual([[toIso(day, 600), toIso(day, 615)]]);
    // メインで炭酸ガス 11:00〜11:15、シミの名のメニュー 11:30〜11:50（メイン）→ ピコ（20分）はその間に重ねない
    const spotMenu = await h.srv.php(`foreach (Db::i()->all('menu') as $m) if (empty($m['deleted']) && str_contains((string) $m['name'], 'シミ')) return $m['id']; return '';`);
    expect(spotMenu).not.toBe("");
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [co2.repeatMenuId], startAt: toIso(day, 660), endAt: toIso(day, 675) });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [spotMenu], startAt: toIso(day, 690), endAt: toIso(day, 710) });
    const toMin = (hm: string) => Number(hm.slice(0, 2)) * 60 + Number(hm.slice(3));
    const starts = ((await slots("item=peel0001&visit=repeat")).slots[day] ?? []).map(toMin);
    expect(starts.length).toBeGreaterThan(0);
    for (const t of starts) {
      expect(t + 20 <= 660 || t >= 675).toBe(true);
      expect(t + 20 <= 690 || t >= 710).toBe(true);
    }
  });
  it("ほくろ除去も炭酸ガスレーザー。2番ベッドが使えない時（ピコ・2番ベッドの炭酸ガス）は1番ベッドの炭酸ガス（フラクショナルなし）で、医師の枠をメインに（院長 11/27・12/8）", async () => {
    const day = nextSunday(4);
    const c = await h.srv.as("staff-admin");
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    const hokuro = { ...presets.find((x: any) => x.id === "hokuro"), enabled: true };
    const co2 = { ...presets.find((x: any) => x.id === "co2frac"), enabled: true };
    expect(hokuro.machine).toBe("炭酸ガス");
    const toning = { ...peel, machine: "ディスカバリーピコプラス" };
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooMachine: "ディスカバリーピコプラス", tattooSlots: [`${day} 10:00-12:00`], sundayMenus: [botox, toning, hokuro, co2] });
    await staffAll([`${day} 10:00-12:00`]);
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09013131313" });
    // 3番の看護師がピコ（2番ベッド）10:00〜10:20 → ほくろ除去は1番（1番ベッドの炭酸ガス）、医師はメイン
    await c.post("/reservations", { patientId: p.id, laneId: L3, menuIds: [PEEL], startAt: toIso(day, 600), endAt: toIso(day, 620) });
    expect((await slots("item=hokuro&visit=first&group=0&parts=0")).slots[day]).toContain("10:00");
    expect((await book(person(day, "10:00", { item: "hokuro", visit: "first", group: "0", parts: [0] }, "09077770002"))).status).toBe(201);
    expect(await lanesOn(c, day, L1)).toEqual([[toIso(day, 600), toIso(day, 615)]]);
    expect(await lanesOn(c, day, MAIN)).toEqual([[toIso(day, 600), toIso(day, 615)]]);
    // 2番ベッドで炭酸ガスフラクショナル 11:00〜11:15（メイン）→ ほくろ除去は1番ベッドで同じ時刻に（別の機器）。医師はメインが埋まっているので、メインと重ならない時刻だけ
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [co2.repeatMenuId], startAt: toIso(day, 660), endAt: toIso(day, 675) });
    const toMin = (hm: string) => Number(hm.slice(0, 2)) * 60 + Number(hm.slice(3));
    for (const t of ((await slots("item=hokuro&visit=first&group=0&parts=0")).slots[day] ?? []).map(toMin)) {
      expect(t + 15 <= 660 || t >= 675).toBe(true);
    }
    // 1番ベッドの炭酸ガスでのほくろ除去（1番）は、2番ベッドの炭酸ガスフラクショナルを止めない
    await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: [hokuro.firstMenuId], startAt: toIso(day, 675), endAt: toIso(day, 690) });
    expect((await slots("item=co2frac&visit=repeat&status=continue&anesthesia=self&group=0&parts=0")).slots[day]).toContain("11:15");
    // モニタープログラム中（ネオボ撮影がある顔のメニュー）は、院内で撮影してから麻酔クリームを塗るので「ご自身で塗ってくる」は選べない（院長 12/17）
    expect((await slots("item=co2frac&visit=repeat&status=monitor&anesthesia=self&group=0&parts=0")).slots).toEqual({});
    expect((await slots("item=co2frac&visit=repeat&status=monitor&anesthesia=cream&group=0&parts=0")).duration).not.toBe("");
    const page = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(page).toMatch(/value="m:co2frac"[^>]*data-neobo="1"/);
    expect(await h.srv.php(`return [ClinicRules::lanes(['lane-main'], ClinicRules::CO2, 'ほくろ除去'), ClinicRules::machineAt(ClinicRules::CO2, 'ほくろ除去', 'lane-1'), ClinicRules::machineAt(ClinicRules::CO2, '炭酸ガスフラクショナル', 'lane-1')];`)).toEqual([["lane-main", "lane-1"], "炭酸ガス（1番ベッド）", "炭酸ガス"]);
  });

  it("その他（自由記載・治療機器が未決定）：たるみ治療もここ。初診と再診（この治療は初めて）だけ、メイン20分、ご希望の内容は必須。日曜の予約ページには出さない（見本はオフ）。外用剤のみの選択肢はない（院長 12/8）", async () => {
    const day = nextSunday(5);
    const c = await h.srv.as("staff-admin");
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    const other = presets.find((x: any) => x.id === "sagging");
    expect(other).toMatchObject({ name: "その他（自由記載・ご希望の治療機器が未決定の方）", category: "その他", freeText: true, enabled: false, firstMinutes: 20, partGroups: [], repeatLaneIds: [] });
    expect(JSON.stringify(other)).not.toContain("外用剤");
    // 日曜スイッチをオンにしたとき：その他は予約を取らずにご相談の申請（日にかかわらず。院長 12/8・12/11）
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`], sundayMenus: [botox, { ...other, enabled: true, firstMenuId: other.firstMenuId || CONSULT }] });
    await staffAll([`${day} 10:00-12:00`]);
    expect((await slots("item=sagging&visit=first")).slots[day]).toBeDefined();
    const base = { ...person(day, "10:00", {}, "09031313131"), item: "sagging", visit: "", clinicVisit: "initial", insuranceHistory: "無", sameDayTreatment: "有", wish: "たるみが気になる" };
    const noWish = await book({ ...base, wish: "" });
    expect(noWish.data.fields).toContain("wish");
    expect((await book(base)).data.request).toBe(true);
    expect(await lanesOn(c, day, MAIN)).toEqual([]);
    expect((await book({ ...base, phone: "09033333333", email: "o3@example.jp", wish: "盛り上がったほくろを取りたい" })).data.error).toBe("insurance");
    // オフ（見本のまま）なら予約ページに出ず、案内は LINE のまま
    await c.patch("/clinic", { sundayMenus: [botox, other] });
    const page = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(page).not.toContain("その他（自由記載");
    // その他を受け付けるときは、その他の直下に「ご希望の内容」の欄（院長 12/8）
    expect(page).not.toContain("メニューにないご希望"); // 決まったメニューだけ受ける（院長 12/8）
  });

  it("院長 12/8 のメニューの直し：表示名・首のしわ・ジュブアセル医師／看護師・ミケランジェロ・集中治療モニター（再診はスタンプ注射、終了後の経過診察は別）。トラネキサム酸スタンプはオフ", async () => {
    const out = await h.srv.php(`
      $p = array_column(TattooBooking::presets(), null, 'id');
      $again = array_column(TattooBooking::menus1208(TattooBooking::presets()), null, 'id');
      return ['names' => [$p['tapink']['name'], $p['sunekos']['name'], $p['juveacell']['name'], $p['juveacelldr']['name'], $p['michelangelo']['name'], $p['spotmonitorend']['name'], $p['neckwrinkle']['name']],
        'neck' => [$p['neckwrinkle']['firstMinutes'], $p['neckwrinkle']['firstLaneIds'], $p['neckwrinkle']['repeatMinutes'], $p['neckwrinkle']['repeatLaneIds']],
        'dr' => [$p['juveacelldr']['repeatLaneIds'], $p['juveacelldr']['machine'], $p['juveacell']['repeatLaneIds'], $p['juveacell']['machine']],
        'mich' => [$p['michelangelo']['firstMinutes'], $p['michelangelo']['repeatMinutes'], $p['michelangelo']['firstMenuId'] === $p['fatx']['firstMenuId'], $p['michelangelo']['repeatMenuId'] === $p['fatx']['repeatMenuId']],
        'mon' => [$p['spotmonitor']['flow'], $p['spotmonitor']['firstMinutes'], $p['spotmonitor']['firstLaneIds'], $p['spotmonitor']['repeatLaneIds'] === ['lane-1', 'lane-3'], $p['spotmonitor']['machine']],
        'end' => [$p['spotmonitorend']['firstLaneIds'], $p['spotmonitorend']['repeatMinutes'], $p['spotmonitorend']['repeatLaneIds'], $p['spotmonitorend']['flow']],
        'trane' => isset($p['tranestamp']) || isset($p['miraclel']), 'same' => count($again) === count($p),
        'ids' => array_column(TattooBooking::presets(), 'id'), 'hokuro' => $p['hokuro']['notice'],
        'ord' => TattooBooking::order1208(['botox', 'sunekos', 'fatx', 'miraclel', 'hyperhidrosis', 'tranestamp', 'tcapeel', 'amalfi', 'juveacell', 'spotmonitor']),
        'peel' => array_values(array_map(fn($x) => $x['name'], array_filter(TattooBooking::presets(), fn($x) => $x['category'] === 'ピーリング')))];
    `);
    expect(out.names).toEqual(["美白のスタンプ注射", "スネコスパフォルマ", "ジュブアセル（看護師施術）", "ジュブアセル（医師施術）", "ミケランジェロ（脂肪溶解注射）", "モニター終了後の経過診察", "首のしわ（ヒアルロン酸か肌育注射）"]);
    expect(out.neck).toEqual([20, ["lane-main"], 20, ["lane-main"]]);
    expect(out.dr).toEqual([["lane-main"], "", ["lane-1", "lane-3"], "インナーフィル"]);
    expect(out.mich).toEqual([20, 15, true, true]);
    expect(out.mon).toEqual([true, 20, ["lane-main"], true, "インナーフィル"]);
    expect(out.end).toEqual([[], 15, ["lane-main"], false]);
    expect(out.trane).toBe(false); // トラネキサム酸スタンプ・ミラクルLは載せない
    expect(out.hokuro).toBe("盛り上がった・大きなほくろは保険診療の方をご受診ください。");
    const at = (id: string) => out.ids.indexOf(id);
    expect([at("hyperhidrosis") - at("botox"), at("michelangelo") - at("fatx")]).toEqual([1, 1]);
    // 注射・注入は院長の順（12/8）、一覧にない Fat X・ミケランジェロ・ピンクグローはその後ろ
    expect(out.ord).toEqual(["tapink", "fillroad", "sunekos", "re2o", "juveacelldr", "juveacell", "botox", "hyperhidrosis", "babycollagen", "hyaluronic", "juvelook", "fatx", "michelangelo", "pinkglow", "amalfisal", "amalfi", "spotmonitor", "rubyfrac", "darktoning"]); // 黒ずみ美白トーニングはルビーフラクショナル/トーニングのすぐ下。経過診察はその他の分類へ（院長 12/10）
    expect(out.same).toBe(true);
    // TCAピーリングはなし、ピーリングの一番上は アマルフィー＋サリチル酸ピーリング
    expect(out.peel[0]).toBe("アマルフィー＋サリチル酸ピーリング");
    expect(out.peel).not.toContain("TCAピーリング");
  });

  it("ルビーフラクショナル：ピコ（2番ベッドの機械）。初診は看護師で30分、再診15分、モニターは4番で写真10分の後、麻酔クリームの希望は塗って40〜60分後に照射。Fat X・ミケランジェロは初診20分（院長 12/8）", async () => {
    const day = nextSunday(6);
    const c = await h.srv.as("staff-admin");
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    const p0 = presets.find((x: any) => x.id === "rubyfrac");
    expect(p0).toMatchObject({ firstMinutes: 30, firstLaneIds: [L1, L3], repeatMinutes: 15, machine: "ディスカバリーピコプラス", creamAsk: true, creamWait: true, neoboMinutes: 10, firstMachine: true });
    expect([presets.find((x: any) => x.id === "fatx").firstMinutes, presets.find((x: any) => x.id === "michelangelo").firstMinutes]).toEqual([20, 20]);
    const memo = "menu-s000099DC1";
    const ruby = { ...p0, enabled: true, firstMenuId: CONSULT, repeatMenuId: PEEL, creamMenuId: memo, neoboMenuId: "" };
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooMachine: "ディスカバリーピコプラス", tattooSlots: [`${day} 10:00-13:00`], sundayMenus: [botox, ruby] });
    await staffAll([`${day} 10:00-13:00`]);
    // 初診：看護師のレーンで30分
    expect((await book({ ...person(day, "10:00", {}, "09051515151"), item: "rubyfrac", visit: "first", cream: "no" })).status).toBe(201);
    expect(await lanesOn(c, day, L1)).toEqual([[toIso(day, 600), toIso(day, 630)]]);
    // ピコを使っている間（初診の30分）は、3番でも照射を入れない
    const rs = ((await slots("item=rubyfrac&visit=repeat&status=continue&cream=no")).slots[day] ?? []);
    for (const t of rs) expect(t >= "10:30").toBe(true);
    // 麻酔クリームの希望：来院（塗る時刻）から照射まで40〜60分あく
    const at = ((await slots("item=rubyfrac&visit=repeat&status=continue&cream=yes")).slots[day] ?? [])[0];
    expect(at).toBeTruthy();
    const r = await book({ ...person(day, at, {}, "09051515152"), item: "rubyfrac", visit: "", clinicVisit: "returning", status: "continue", cream: "yes" });
    expect(r.status).toBe(201);
    const four = await lanesOn(c, day, "lane-4");
    expect(four.length).toBe(1);
    const creamEnd = four[0][1];
    const treat = [...(await lanesOn(c, day, L1)), ...(await lanesOn(c, day, L3))].map((x) => x[0]).filter((x) => x >= creamEnd).sort();
    const gap = (Date.parse(treat[0]) - Date.parse(creamEnd)) / 60000;
    expect(gap >= 40 && gap <= 60).toBe(true);
    // ページ：麻酔クリームの料金と、待合室でお待ちいただく案内
    const page = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(page).toContain("1時間前後、待合室でお待ちいただく");
    expect(page).toContain('data-creamwait="1"');
  });

  it("ルビーフラクショナル/トーニングの初めての方は最初の10分が説明なので、その間はピコが使えない時間と重なってよい（院長 12/10）", async () => {
    const day = nextSunday(2); // 初診は先の月までしか取れないので近い日
    const c = await h.srv.as("staff-admin");
    const p0 = (await c.get("/settings")).clinic.sundayMenus.find((x: any) => x.id === "rubyfrac");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooMachine: p0.machine, tattooSlots: [`${day} 10:00-12:00`], sundayMenus: [botox, { ...p0, enabled: true, firstMenuId: CONSULT, repeatMenuId: PEEL }] });
    await staffAll([`${day} 10:00-12:00`]);
    // メインでタトゥーの照射（ピコ）10:00〜10:15 → 初めての方は 10:10 から（説明 10:10〜10:20 は重なってよく、照射は 10:20 から）。再診（すぐ照射）は 10:15 から
    expect((await book({ kind: "tattoo", agree: true, patientSex: "female", visit: "repeat", rects: [[5, 7]], anesthesia: "no", name: "除去 花子", kana: "ジョキョ ハナコ", birthDate: "1990-01-01", phone: "09044440001", email: "t@example.jp", date: day, time: "10:00" })).status).toBe(201);
    const first = (await slots("item=rubyfrac&visit=first")).slots[day];
    expect(first[0]).toBe("10:10");
    const repeat = (await slots("item=rubyfrac&visit=repeat&status=continue&cream=no")).slots[day];
    expect(repeat[0]).toBe("10:15");
  });
  it("ルビーフラクショナルのモニター：照射の前に4番で写真撮影10分（院長 12/8）", async () => {
    const day = nextSunday(7);
    const c = await h.srv.as("staff-admin");
    const p0 = (await c.get("/settings")).clinic.sundayMenus.find((x: any) => x.id === "rubyfrac");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`], sundayMenus: [botox, { ...p0, enabled: true, firstMenuId: CONSULT, repeatMenuId: PEEL, creamMenuId: "menu-s000099DC1", neoboMenuId: "" }] });
    await staffAll([`${day} 10:00-12:00`]);
    expect((await book({ ...person(day, "10:00", {}, "09061616161"), item: "rubyfrac", visit: "", clinicVisit: "returning", status: "monitor", cream: "no" })).status).toBe(201);
    expect(await lanesOn(c, day, "lane-4")).toEqual([[toIso(day, 600), toIso(day, 610)]]);
    expect(await lanesOn(c, day, L1)).toEqual([[toIso(day, 610), toIso(day, 625)]]);
  });

  it("日曜の確定の連絡：【重要：予約時刻について】は1回だけで、【日曜日・限定メニュー日のご来院について】に予約時刻の一文は重ねない（院長 12/11）", async () => {
    const day = nextSunday(2);
    const c = await h.srv.as("staff-admin");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`], sundayMenus: [botox, peel] });
    await staffAll([`${day} 10:00-12:00`]);
    const body = Buffer.from(JSON.stringify(person(day, "10:00", {}, "09071710001"))).toString("base64");
    const r = (await h.srv.php(`TattooBooking::$demo = true; return TattooBooking::demoBook(json_decode(base64_decode('${body}'), true), '127.0.0.6');`)) as any;
    const msg: string = r.demoMessage;
    expect(msg).toContain("【日曜日・限定メニュー日のご来院について】");
    expect(msg.split("【重要：予約時刻について】").length).toBe(2);
    expect(msg).not.toContain("ご来院時間のご予約");
  });

  it("イソトレチノイン：部位の代わりに体重と最後の採血の時期を聞く（必須）。予約メモに残し、確定の連絡には書かない（院長 12/8）", async () => {
    const day = nextSunday(6); // 初診は2か月先まで（FIRST_VISIT_MONTHS）なので、それより近い日曜
    const c = await h.srv.as("staff-admin");
    const iso = (await c.get("/settings")).clinic.sundayMenus.find((x: any) => x.id === "isotretinoin");
    expect(iso.askIso).toBe(true);
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`], sundayMenus: [botox, { ...iso, enabled: true, firstMenuId: CONSULT, repeatMenuId: BOTOX_RE }] });
    await staffAll([`${day} 10:00-12:00`]);
    const base = { ...person(day, "10:00", {}, "09071717171"), item: "isotretinoin", visit: "", clinicVisit: "initial", insuranceHistory: "無", sameDayTreatment: "有" };
    const no = await book(base);
    expect(no.status).toBe(422);
    expect(no.data.fields).toContain("iso");
    expect((await book({ ...base, weight: "52", lastBlood: "2026年10月頃" })).status).toBe(201);
    const memo = await h.srv.php(`foreach (Db::i()->all('reservation') as $r) if (str_contains((string) ($r['memo'] ?? ''), 'イソトレ')) return $r['memo']; return '';`);
    expect(memo).toContain("体重：52kg");
    expect(memo).toContain("最後の採血：2026年10月頃");
    // 再診（この治療が初めてでない方）には聞かない（院長 12/9）
    const rt = ((await slots("item=isotretinoin&visit=repeat&status=continue")).slots[day] ?? [])[0];
    const rr = await book({ ...base, clinicVisit: "returning", status: "continue", time: rt, phone: "09071717173", email: "iso3@example.jp" });
    expect(rr.data.fields ?? []).not.toContain("iso");
    expect(rr.status).toBe(201);
    // 当日施術なし（相談のみ）でも、初診なら聞く
    const consult = { ...person(day, "10:30", {}, "09071717172"), item: "", clinicVisit: "initial", insuranceHistory: "無", sameDayTreatment: "無", entries: [{ kind: "m:isotretinoin", sameDay: "無" }] };
    expect((await book(consult)).data.fields).toContain("iso");
    const page = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(page).toContain('data-iso="1"');
    expect(page).toContain("最後の採血の時期");
  });

  it("デモ（スタッフ用のプレビューの印）：オフのメニューも選べ、最後まで予約できるが、予約表に入らず LINE・メールも送らない（院長 12/8）", async () => {
    const day = nextSunday(5);
    const c = await open(day, { sundayMenus: [botox, { ...peel, enabled: false }] });
    const token = await h.srv.php(`return TattooBooking::previewToken();`);
    // 印がないと、オフのメニューは選べない
    expect((await slots("item=peel0001&visit=repeat")).slots[day]).toBeUndefined();
    const demoSlots = (await slots(`item=peel0001&visit=repeat&preview=${token}&all=1`)).slots[day];
    expect(demoSlots).toContain("10:00");
    const before = (await c.get(`/day?date=${day}`)).reservations.length;
    const r = await book({ ...person(day, "10:00", {}, "09041414141"), preview: token, all: "1" });
    expect(r.status).toBe(201);
    expect(r.data).toMatchObject({ ok: true, demo: true });
    expect(r.data.demoSegments.length).toBeGreaterThan(0);
    expect((await c.get(`/day?date=${day}`)).reservations.length).toBe(before);
    // 偽の印では動かない
    expect((await book({ ...person(day, "10:00", {}, "09041414142"), preview: "1999999999.abcdefghijklmnopqrstuvwx", all: "1" })).status).not.toBe(201);
    // ページ：プレビューの印があればデモの案内
    expect(await (await fetch(`${h.srv.base}/monshin/tattoo/?preview=${token}&all=1`)).text()).toContain("予約表には入らず");
  });

  it("タトゥーは、ピコが空いたすぐ後（トーニングが終わる時刻）から取れる。ただし半端な空きを残す時刻は出さない（院長 12/10。11/28 の『隙間が残ってもよい』はやめた）。初診の説明はピコを使っている時間に重ねてよい（院長 11/28）", async () => {
    const day = nextSunday(2);
    const c = await h.srv.as("staff-admin");
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooExplainLaneId: L1, tattooExplainMenuId: TATTOO, tattooMachine: "ディスカバリーピコプラス", tattooSlots: [`${day} 10:00-12:00`, `${day} 12:00-15:00`], sundayMenus: [botox, { ...peel, machine: "ディスカバリーピコプラス" }] });
    await staffAll([`${day} 10:00-12:00`]);
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09014141414" });
    // 1番でピコ（トーニング）10:15〜11:00、メイン 10:20〜10:50、1番 12:00〜12:20
    await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: [PEEL], startAt: toIso(day, 615), endAt: toIso(day, 660) });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 620), endAt: toIso(day, 650) });
    await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: [CONSULT], startAt: toIso(day, 720), endAt: toIso(day, 740) });
    // 再診（照射5分）：ピコが空く 11:00 からだとメインの 10:50〜11:00 に10分の半端が残るので出さない（院長 12/10）
    expect((await slots("area=4&visit=repeat")).slots[day]).not.toContain("11:00");
    // 初診：説明 10:50〜11:00（メイン。トーニング中でよい）→ 照射 11:00 から
    expect((await slots("area=4&visit=first")).slots[day]).toContain("10:50");
    const tattoo = { kind: "tattoo", agree: true, patientSex: "female", visit: "first", rects: [[2, 2]], anesthesia: "no", name: "除去 花子", kana: "ジョキョ ハナコ", birthDate: "1990-01-01", phone: "09044445556", email: "t2@example.jp", date: day, time: "10:50" };
    expect((await book(tattoo)).status).toBe(201);
    expect((await lanesOn(c, day, MAIN)).slice(-1)).toEqual([[toIso(day, 650), toIso(day, 665)]]);
  });

  it("1番・3番どちらでもよい予約は、反対のレーンへ動かして長い枠を取れるようにする（院長 12/10：ハイフなど長い枠）", async () => {
    const day = nextSunday(3);
    const longOne = { ...peel, id: "long0001", name: "長い施術", repeatMinutes: 80, repeatLaneIds: [L1, L3], machine: "" };
    const c = await open(day, { sundayMenus: [botox, peel, longOne] });
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09017170001" });
    // 1番 10:50〜11:10、3番 10:30〜10:50（どちらもピーリング）→ どちらのレーンにも80分の空きはない
    await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: [PEEL], startAt: toIso(day, 650), endAt: toIso(day, 670) });
    const moved = await c.post("/reservations", { patientId: p.id, laneId: L3, menuIds: [PEEL], startAt: toIso(day, 630), endAt: toIso(day, 650) });
    // 3番のピーリングを同じ時刻のまま1番へ動かせば、3番が 10:00〜12:00 まるごと空く
    const s = (await slots("item=long0001&visit=repeat")).slots[day];
    expect(s).toContain("10:00");
    expect((await book(person(day, "10:00", { item: "long0001" }, "09017170002"))).status).toBe(201);
    // どちらかのピーリングが同じ時刻のまま反対のレーンへ動き、空いたレーンに 10:00〜11:20
    const rs = (await c.get(`/day?date=${day}`)).reservations.filter((r: any) => r.status !== "cancelled");
    const long = rs.filter((r: any) => r.startAt === toIso(day, 600) && r.endAt === toIso(day, 680));
    expect(long.length).toBe(1);
    expect(rs.filter((r: any) => r.laneId === long[0].laneId).length).toBe(1);
    expect(rs.find((r: any) => r.id === moved.id).startAt).toBe(toIso(day, 630));
    expect(rs.filter((r: any) => r.laneId === (long[0].laneId === L1 ? L3 : L1)).length).toBe(2);
  });

  it("複数メニューでも、1番・3番どちらでもよい予約を反対のレーンへ動かして長い枠を取る（院長 12/10）", async () => {
    const day = nextSunday(5);
    const longOne = { ...peel, id: "long0001", name: "長い施術", category: "ピーリング", repeatMinutes: 80, repeatLaneIds: [L1, L3], machine: "" };
    const c = await open(day, { sundayMenus: [botox, { ...peel, category: "ピーリング" }, longOne] });
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09017170011" });
    await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: [PEEL], startAt: toIso(day, 650), endAt: toIso(day, 670) });
    await c.post("/reservations", { patientId: p.id, laneId: L3, menuIds: [PEEL], startAt: toIso(day, 630), endAt: toIso(day, 650) });
    // 長い施術（80分）→ ボトックス（メイン10分）
    const body = { clinicVisit: "returning", status: "continue", entries: [{ kind: "m:long0001", sameDay: "有" }, { kind: "m:botox01", sameDay: "有" }] };
    const r = await (await fetch(`${h.srv.base}/monshin/tattoo/api.php?plan=${encodeURIComponent(JSON.stringify(body))}`)).json() as any;
    expect(r.slots[day]).toContain("10:00");
    const res = await book({ ...person(day, "10:00", {}, "09017170012"), item: undefined, visit: "", clinicVisit: "returning", status: "continue", entries: body.entries });
    expect(res.status).toBe(201);
    const rs = (await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.status !== "cancelled");
    const long = rs.filter((x: any) => x.startAt === toIso(day, 600) && x.endAt === toIso(day, 680));
    expect(long.length).toBe(1);
    // 長い施術のレーンには、ほかの予約がない（もう片方へ動いた）
    expect(rs.filter((x: any) => x.laneId === long[0].laneId).length).toBe(1);
    expect(rs.filter((x: any) => x.laneId === (long[0].laneId === L1 ? L3 : L1)).length).toBe(2);
  });

  it("同じ時刻に1番・3番のどちらにも入るときは、長い空きが残るほうのレーンに入れる（院長 12/10）", async () => {
    const day = nextSunday(4);
    const c = await open(day, { sundayMenus: [botox, peel] });
    const p = await c.post("/patients", { name: "院内 次郎", kana: "インナイ ジロウ", birthDate: "1980-01-01", phone: "09017170003" });
    // 1番は 10:20〜12:00 が埋まり、3番は空いている。10:00〜10:20 のピーリングは1番に入れる（3番の2時間を丸ごと残す）
    await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: [PEEL], startAt: toIso(day, 620), endAt: toIso(day, 720) });
    expect((await book(person(day, "10:00", { item: "peel0001", visit: "repeat" }, "09017170004"))).status).toBe(201);
    expect(await lanesOn(c, day, L3)).toEqual([]);
  });

  it("ジェントルマックスプロのメニューは、レーンを1番・3番にしても1番だけ（機器の置き場所。院長 11/28）。ルールは ClinicRules にまとめる", async () => {
    const day = nextSunday();
    const shower = { ...peel, id: "shower01", name: "レーザーシャワー", machine: "ジェントルマックスプロ", repeatLaneIds: [L1, L3] };
    const c = await open(day, { sundayMenus: [botox, shower] });
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09015151515" });
    // 1番が 10:00〜10:30 埋まっている（3番へ入れ替えられないメニュー）→ 3番は空いていても 10:00 には入れない
    const fixedMenu = await h.srv.php(`foreach (Db::i()->all('menu') as $m) if (empty($m['deleted']) && in_array('lane-1', $m['laneIds'] ?? [], true) && !in_array('lane-3', $m['laneIds'] ?? [], true)) return $m['id']; return '';`);
    expect(fixedMenu).not.toBe("");
    await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: [fixedMenu], startAt: toIso(day, 600), endAt: toIso(day, 630) });
    expect((await slots("item=shower01&visit=repeat")).slots[day]?.[0]).toBe("10:30");
    const out = await h.srv.php(`return [
      ClinicRules::lanes(['lane-1', 'lane-3'], ClinicRules::GENTLEMAX),
      ClinicRules::lanes(['lane-main'], ClinicRules::CO2),
      ClinicRules::lanes(['lane-1', 'lane-3'], ClinicRules::PICO),
      ClinicRules::usesMachine('レーザー脱毛（女性） VIO', ClinicRules::GENTLEMAX),
      ClinicRules::usesMachine('針脱毛 初診説明（レーザー脱毛と両方の希望もまとめて15分）', ClinicRules::GENTLEMAX),
      ClinicRules::usesMachine('炭酸ガスフラクショナル麻酔', ClinicRules::CO2),
      ClinicRules::usesMachine('Qスイッチルビーレーザー（シミ）', ClinicRules::PICO),
      // インナーフィル（院長 11/28）：機械打ちは麻酔の種類によらず使う。手打ちは使わない
      ClinicRules::usesMachine('フィル・TAピンク 機械打ち（麻酔注射）', ClinicRules::INNERFILL),
      ClinicRules::usesMachine('フィル・TAピンク 手打ち（麻酔注射）', ClinicRules::INNERFILL),
      ClinicRules::usesMachine('ジュブアセル看護師施術', ClinicRules::INNERFILL),
      ClinicRules::usesMachine('ジュブアセル医師施術', ClinicRules::INNERFILL),
      ClinicRules::usesMachine('トラネ注射', ClinicRules::INNERFILL),
    ];`);
    expect(out).toEqual([["lane-1"], ["lane-main", "lane-3"], ["lane-1", "lane-3"], true, false, false, true, true, false, true, false, true]);
  });

  it("針脱毛はなるべく3番、3番が埋まっていれば1番（1番にレーザー脱毛の余力を残す。院長 11/28）", async () => {
    const day = nextSunday();
    const c = await h.srv.as("staff-admin");
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`], sundayMenus: presets.map((x: any) => (x.id === "needlehair" ? { ...x, enabled: true } : x)) });
    await staffAll([`${day} 10:00-12:00`]);
    await h.srv.php(`foreach (Db::i()->all('tattooRate') as $k => $v) Db::i()->delete('tattooRate', (string) $k); return true;`);
    const needle = (phone: string) => person(day, "10:00", { item: "needlehair", visit: "repeat", countVio: 20, countOther: 20, sex: "female", needleAnes: "no" }, phone);
    expect((await book(needle("09016160001"))).status).toBe(201);
    expect((await lanesOn(c, day, L3)).length).toBe(1);
    expect((await lanesOn(c, day, L1)).length).toBe(0);
    // 3番が埋まった（機器も使用中）→ 同じ時刻は取れず、機器が空いたあと。3番が埋まって1番が空いていれば1番へ
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09016160009" });
    await c.post("/reservations", { patientId: p.id, laneId: L3, menuIds: [CONSULT], startAt: toIso(day, 610), endAt: toIso(day, 720) });
    // 機器が空いたすぐ後でも、1番に半端な空きを残す時刻は出さない（院長 12/10）。出た時刻で1番に入る
    const t2 = (await slots("item=needlehair&visit=repeat&countVio=20&countOther=20&sex=female&needleAnes=no")).slots[day][0];
    const second = await book(person(day, t2, { item: "needlehair", visit: "repeat", countVio: 20, countOther: 20, sex: "female", needleAnes: "no" }, "09016160002"));
    expect(second.status).toBe(201);
    expect((await lanesOn(c, day, L1)).length).toBe(1);
  });

  it("1番・3番どちらでもよい予約は同じ時刻のまま入れ替えて、レーザー脱毛を1番・針脱毛を3番に入れる。看護師が片方だけの日はそのレーンに（院長 11/28）", async () => {
    const day = nextSunday();
    const c = await h.srv.as("staff-admin");
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`], sundayMenus: presets.map((x: any) => (["laserhair", "needlehair"].includes(x.id) ? { ...x, enabled: true } : x)) });
    await staffAll([`${day} 10:00-12:00`]);
    await h.srv.php(`foreach (Db::i()->all('tattooRate') as $k => $v) Db::i()->delete('tattooRate', (string) $k); return true;`);
    const laneIdx = presets.find((x: any) => x.id === "laserhair").partGroups[0].parts.findIndex((x: any) => x.name === "Vライン前面");
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09017170009" });
    // 1番にピール（1番・3番どちらでもよい）10:00〜10:20
    const peelR = await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: [PEEL], startAt: toIso(day, 600), endAt: toIso(day, 620) });
    // レーザー脱毛（1番だけ）は、ピールを3番へ入れ替えれば 10:00 に入る
    expect((await slots(`item=laserhair&visit=repeat&cream=no&group=0&parts=${laneIdx}`)).slots[day]).toContain("10:00");
    expect((await book(person(day, "10:00", { item: "laserhair", visit: "repeat", group: "0", parts: [laneIdx], cream: "no" }, "09017170001"))).status).toBe(201);
    const rs = (await c.get(`/day?date=${day}`)).reservations;
    expect(rs.find((x: any) => x.id === peelR.id).laneId).toBe(L3);
    expect(rs.find((x: any) => x.menuIds.includes("menu-s0000A1344")).laneId).toBe(L1);
    // 看護師が3番だけの日は、レーザー脱毛も3番に
    const day2 = nextSunday(1);
    await c.patch("/clinic", { tattooSlots: [`${day2} 10:00-12:00`] });
    await staffAll([`${day2} 10:00-12:00`]);
    await h.srv.php(`Db::i()->delete('dayStaff', '${day2}|lane-1'); return true;`);
    expect((await book(person(day2, "10:00", { item: "laserhair", visit: "repeat", group: "0", parts: [laneIdx], cream: "no" }, "09017170002"))).status).toBe(201);
    const r2 = (await c.get(`/day?date=${day2}`)).reservations.find((x: any) => x.menuIds.includes("menu-s0000A1344"));
    expect(r2.laneId).toBe(L3);
  });

  it("ご相談に保険診療の内容・大きなほくろ・子連れがあれば、その場と確定の連絡で案内し、予約メモに印（予約は止めない。院長 11/28）", async () => {
    const out = await h.srv.php(`return [
      InsuranceGuard::check('腕の湿疹がかゆいです'),
      InsuranceGuard::check('顔の盛り上がったほくろを取りたい'),
      InsuranceGuard::check('ほくろ除去をしたい'),
      InsuranceGuard::check('ニキビの塗り薬がほしい'),
      InsuranceGuard::check('ニキビ跡の治療'),
      InsuranceGuard::check('子連れで行ってもいいですか'),
      InsuranceGuard::check('シミが気になります'),
    ];`);
    expect(out).toEqual([["insurance"], ["maybe"], [], ["acne"], [], ["child"], []]);
    const day = nextSunday();
    await open(day);
    // ページに言葉と文が渡り、案内の入れ物がある
    const html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).toContain('id="guard-box"');
    expect(html).toContain("insurance-guard.js");
    expect((await (await fetch(`${h.srv.base}/monshin/assets/insurance-guard.js`)).text())).toContain("window.insuranceGuard");
    expect((await (await fetch(`${h.srv.base}/monshin/intake-config.php`)).json()).guard.map((r: any) => r.key)).toEqual(["insurance", "acne", "maybe", "child"]);
    const r = await h.srv.php(`
      Db::i()->setMeta('reminderSettings', [...Reminder::defaults(), 'fromEmail' => 'info@example.jp']);
      $sent = [];
      Reminder::$transport = function ($m, $to, $headers, $body) use (&$sent) { $sent[] = (string) $body; return [200, '']; };
      $r = TattooBooking::book(['agree' => true, 'patientSex' => 'female', 'item' => 'botox01', 'visit' => 'repeat', 'name' => '保険 花子', 'kana' => 'ホケン ハナコ', 'birthDate' => '1990-01-01', 'phone' => '09018180001', 'email' => 'hoken@example.jp', 'notes' => '首の湿疹がかゆいのも診てほしい', 'date' => '${day}', 'time' => '10:00'], '127.0.0.41');
      $res = array_values(array_filter(Db::i()->all('reservation'), fn($x) => str_contains((string) ($x['memo'] ?? ''), '首の湿疹')));
      return ['r' => $r, 'memo' => $res[0]['memo'] ?? '', 'mail' => $sent[0] ?? ''];
    `);
    expect(r.r).toMatchObject({ ok: true });
    expect(r.memo).toContain("※ご相談に案内対象の記載あり：保険診療の内容");
    expect(r.mail).toContain("【ご相談の内容について】");
    expect(r.mail).toContain("水曜日以外の保険診療");
  });

  it("予約のルール（ClinicRules）を Google 連携の鍵でスプレッドシートへ出す。Air の言葉は入らない（院長 11/28）", async () => {
    const c = await h.srv.as("staff-admin");
    const { token } = await c.post("/device-links", { source: "google" });
    expect((await h.srv.client().raw("GET", "/api/v1/integration/rules", undefined, {})).status).toBe(401);
    const res = await h.srv.client().raw("GET", "/api/v1/integration/rules", undefined, { "X-Integration-Token": token });
    expect(res.status).toBe(200);
    const body = (res as any).data ?? (await (res as any).json?.());
    const names = body.sheets.map((x: any) => x.name);
    expect(names).toEqual(["LANE RESERVE｜予約のルール", "LANE RESERVE｜機器とレーン", "LANE RESERVE｜日曜メニュー", "LANE RESERVE｜メニュー別の枠とレーン", "LANE RESERVE｜メニュー別の時間の流れ", "LANE RESERVE｜メニュー照合", "LANE RESERVE｜LINE対応マニュアル"]);
    const all = JSON.stringify(body.sheets);
    expect(all).not.toMatch(/Air/);
    expect(all).toContain("ハイフと脱毛は別の機械");
    expect(body.sheets[6].rows.length).toBeGreaterThan(100);
    // メニュー別の枠とレーン・時間の流れ（院長 12/8）：全メニューの行があり、レーンの印と5分のマスが入る
    const [table, chart] = [body.sheets[3].rows, body.sheets[4].rows];
    expect(table.find((r: string[]) => r[1] === "ボトックス注射" && r[3] === "初診")?.slice(4, 7)).toEqual(["20分", "0〜20分：メイン＝診察＋施術", "◎"]);
    expect(chart.find((r: string[]) => r[1] === "ボトックス注射" && r[3] === "初診")?.slice(4, 9)).toEqual(["メ", "メ", "メ", "メ", ""]);
    if (process.env.CHART_OUT) writeFileSync(process.env.CHART_OUT, JSON.stringify([table, chart]));
  });

  it("点検 12/7：この治療が初めての炭酸ガス・リトゥオは送れる（診察は施術の中）。脱毛の予約は入れ替えで3番へ動かさない。初診のタイトニングは診察の枠が取れる", async () => {
    const day = nextSunday(2);
    const c = await h.srv.as("staff-admin");
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooSlots: [`${day} 10:00-12:00`, `${day} 13:00-15:00`], sundayMenus: presets.map((x: any) => (["co2frac", "re2o", "needlehair", "laserhair", "tightening"].includes(x.id) ? { ...x, enabled: true } : x)) });
    await staffAll([`${day} 10:00-12:00`]);
    await h.srv.php(`foreach (Db::i()->all('tattooRate') as $k => $v) Db::i()->delete('tattooRate', (string) $k); return true;`);
    const co2 = await book(person(day, (await slots("item=co2frac&visit=repeat&status=new&anesthesia=self&group=0&parts=0")).slots[day][0], { item: "co2frac", status: "new", anesthesiaType: "self", group: 0, parts: [0] }, "09019190001"));
    expect(co2.status).toBe(201);
    const re2o = await book(person(day, (await slots("item=re2o&visit=repeat&status=new&anesthesia=injection")).slots[day][0], { item: "re2o", status: "new", anesthesiaType: "injection" }, "09019190002"));
    expect(re2o.status).toBe(201);
    // 1番にレーザー脱毛 13:00〜13:30、3番は 13:30 から埋まっている → 針脱毛のために脱毛を3番へ動かさない
    const p = await c.post("/patients", { name: "院内 太郎", kana: "インナイ タロウ", birthDate: "1980-01-01" });
    const laser = await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: ["menu-s0000A1344"], startAt: toIso(day, 780), endAt: toIso(day, 810) });
    await c.post("/reservations", { patientId: p.id, laneId: L3, menuIds: ["menu-s00009A192"], startAt: toIso(day, 810), endAt: toIso(day, 900) });
    const ns = (await slots("item=needlehair&visit=repeat&countVio=0&countOther=240&sex=female&needleAnes=no")).slots[day] ?? [];
    expect(ns).not.toContain("13:00");
    expect((await c.get(`/day?date=${day}`)).reservations.find((x: any) => x.id === laser.id).laneId).toBe(L1);
    // 初診のタイトニング（医師の診察だけ・メイン）
    expect((await slots("item=tightening&visit=first")).slots[day]?.length ?? 0).toBeGreaterThan(0);
  });

  it("水曜・祝日は出勤スタッフが誰も入っていなくてもメインと1番は取れる（シフト未定）。誰か入ったら名前どおり。日曜は名前どおり（院長 12/7）", async () => {
    const out = await h.srv.php(`
      $wed = '2026-12-16'; $sun = '2026-12-13';
      return [
        ClinicRules::laneOpen($wed, 'lane-main', []), ClinicRules::laneOpen($wed, 'lane-1', []), ClinicRules::laneOpen($wed, 'lane-3', []), ClinicRules::laneOpen($wed, 'lane-4', []),
        ClinicRules::laneOpen($wed, 'lane-1', ['lane-main' => '増員']),
        ClinicRules::laneOpen($wed, 'lane-1', ['lane-3' => '山田']), ClinicRules::laneOpen($wed, 'lane-3', ['lane-3' => '山田']),
        ClinicRules::laneOpen($sun, 'lane-1', []), ClinicRules::laneOpen($sun, 'lane-main', []), ClinicRules::laneOpen($sun, 'lane-4', []),
      ];
    `);
    // 4番は基本出勤するので、名前がなくても取れる（院長 12/10）。ただし日曜メニュー限定日は名前が入るまで取らない（4番なしの日もある）
    expect(out).toEqual([true, true, false, true, true, false, true, false, true, false]);
  });

  it("日曜メニューは、モニターの方はまず4番でネオボ撮影（＋麻酔クリーム）15分、続けて施術。4番が埋まっていれば1番・3番で。タトゥーは撮影なし", async () => {
    const day = nextSunday();
    const c = await open(day);
    const q = "item=botox01&visit=repeat&status=monitor";
    expect(await slots(q)).toMatchObject({ slots: { [day]: ["10:00"] }, duration: "約25分（ネオボ撮影15分・施術10分）" });
    const mon = (time: string, phone: string) => person(day, time, { item: "botox01", visit: "", clinicVisit: "returning", status: "monitor" }, phone);
    expect((await book(mon("10:00", "09040000001"))).status).toBe(201);
    expect(await lanesOn(c, day, "lane-4")).toEqual([[toIso(day, 600), toIso(day, 615)]]);
    expect(await lanesOn(c, day, MAIN)).toEqual([[toIso(day, 615), toIso(day, 625)]]);
    const rs = (await c.get(`/day?date=${day}`)).reservations;
    expect(rs.find((r: any) => r.laneId === "lane-4")).toMatchObject({ menuIds: ["menu-s0000B6B52"] });
    expect(rs.find((r: any) => r.laneId === MAIN).memo).toContain("モニター");
    // 継続の方は撮影なし（メインの空き 10:00〜10:15 は20分未満。5分違いの時刻は並べず早いほう。院長 12/9）
    expect((await slots("item=botox01&visit=repeat&status=continue")).slots[day]).toEqual(["10:00", "10:30"]); // 来院は 00・10・15… 分（日曜・限定メニュー日は、後ろに予約がないのに受付の終わりに合わせた時刻は出さない。院長 12/17）
    // 4番が予約不可（埋まっている）なら1番で
    const p = await c.post("/patients", { name: "院内 太郎", kana: "インナイ タロウ", birthDate: "1980-01-01" });
    await c.post("/reservations", { patientId: p.id, laneId: "lane-4", menuIds: [CONSULT], startAt: toIso(day, 615), endAt: toIso(day, 720) });
    expect((await slots(q)).slots[day]).toEqual(["10:10"]);
    expect((await book(mon("10:10", "09040000002"))).status).toBe(201);
    expect(await lanesOn(c, day, L1)).toEqual([[toIso(day, 610), toIso(day, 625)]]);
    expect(await lanesOn(c, day, MAIN)).toEqual([[toIso(day, 615), toIso(day, 625)], [toIso(day, 625), toIso(day, 635)]]);
    // タトゥー除去はネオボ（顔だけ）を使わないので、モニターでも撮影の枠は取らない（院長 11/20）
    const t = await slots(`area=5&visit=repeat&status=monitor`);
    expect(t.duration).toBe("約5分（照射）");
    expect(t.slots[day]).toEqual(["10:00", "10:40"]); // 10分違いは並べない（院長 12/9）。来院は 00・10・15… 分（日曜・限定メニュー日は、後ろに予約がないのに受付の終わりに合わせた時刻は出さない。院長 12/17）
    expect((await book({ ...person(day, "10:00", { item: "", kind: "tattoo", visit: "", clinicVisit: "returning", status: "monitor", rects: [[1, 5]] }, "09040000003") })).status).toBe(201);
    expect(await lanesOn(c, day, "lane-4")).toEqual([[toIso(day, 600), toIso(day, 615)], [toIso(day, 615), toIso(day, 720)]]);
    expect((await c.get(`/day?date=${day}`)).reservations.find((r: any) => r.memo.startsWith("タトゥー除去")).memo).toContain("モニター");
  });
  it("20分以上の空きを虫食いにして10分未満の半端な隙間を残す時刻は出さない。20分未満の空きは自由に埋めてよい。1つも残らない日は隙間のいちばん小さい時刻を1つ", async () => {
    const day = nextSunday();
    const c = await open(day);
    const p = await c.post("/patients", { name: "院内 太郎", kana: "インナイ タロウ", birthDate: "1980-01-01" });
    const at = (a: number, b: number) => c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, a), endAt: toIso(day, b) });
    // メインの空き：10:00〜10:15（15分）、10:30〜10:55（25分）、11:10〜12:00
    await at(615, 630);
    await at(655, 670);
    // 再診10分：15分の空きは始まりに（10:00）。25分の空き（1つしか入らない）も始まりにつめる（10:30。10:45 は前に15分残るので出さない。院長 12/10）
    expect((await slots("item=botox01&visit=repeat&status=continue")).slots[day]).toEqual(["10:00", "10:30", "11:10"]);
    // 初診20分：25分の空きに入れると5分の半端が残るが、前後に予約があって医師がどのみち院内にいる時間（10:15〜11:10）の中なので出す（院長 11/28）
    expect((await slots("item=botox01&visit=first")).slots[day]).toEqual(["10:30", "11:10"]); // 5分違いの 10:35 は並べない（院長 12/9）（日曜・限定メニュー日は、後ろに予約がないのに受付の終わりに合わせた時刻は出さない。院長 12/17）
    // 11:40〜12:00 も埋まると、11:10〜11:40 の空きも医師がいる時間の中：空きの最初（11:10）。10分違いの最後（11:20）は並べない（院長 12/9）
    await at(700, 720);
    expect((await slots("item=botox01&visit=first")).slots[day]).toEqual(["10:30", "11:10"]);
  });

  it("医師がいる時間（最初〜最後の予約）の外に半端な隙間を残す時刻は、今までどおり出さない", async () => {
    const day = nextSunday(3);
    const c = await open(day);
    const p = await c.post("/patients", { name: "院内 次郎", kana: "インナイ ジロウ", birthDate: "1980-01-01" });
    // 10:00〜10:10 だけ予約。その後ろ（11:00 までの空き）に20分を入れて5分残す時刻（10:15）は出さない
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 600), endAt: toIso(day, 610) });
    const got = (await slots("item=botox01&visit=first")).slots[day];
    expect(got).toContain("10:10");
    expect(got).not.toContain("10:15");
  });
});

describe("体・唇の黒ずみ美白トーニング（院長 11/21）", () => {
  it("部位を複数選べる。初診は1番・3番で説明10分＋照射（1部位10分・追加ごとに5分）、再診は1部位10分・追加ごとに5分。タトゥー・シミ取りと同じ機器なので同じ時刻に重ねない", async () => {
    const day = nextSunday();
    const c = await h.srv.as("staff-admin");
    const menu = await c.post("/menus", { name: "黒ずみトーニング", duration: { kind: "range", min: 5, max: 60, step: 5 }, defaultMinutes: 15, startStepMin: 5, laneIds: [L1, L3] });
    await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: TATTOO, tattooMachine: "ディスカバリーピコプラス", tattooSlots: [`${day} 10:00-12:00`] });
    await staffAll([`${day} 10:00-12:00`]);
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    const t = presets.find((x: any) => x.id === "darktoning");
    expect(t).toMatchObject({ name: "体・唇の黒ずみ美白トーニング", category: "除去・美白・レーザー", machine: "ディスカバリーピコプラス", firstMinutes: 10, firstBase: 5, firstLaneIds: [L1, L3], firstMenuId: menu.id, repeatMinutes: 5, repeatLaneIds: [L1, L3], repeatMenuId: menu.id, neobo: false });
    expect(t.partGroups[0].parts.map((p: any) => p.name)).toEqual(["リップ（唇・口角。アートメイク不可）", "両脇", "ニップル（乳首＋乳輪）", "デリケートゾーン（V・I）", "臀部（Oライン不可）"]);
    await c.patch("/clinic", { sundayMenus: presets.map((x: any) => (x.id === "darktoning" ? { ...x, enabled: true } : x)) });
    // 再診：1部位10分、3部位20分
    expect((await slots("item=darktoning&visit=repeat&status=continue&group=0&parts=1")).duration).toBe("約10分");
    expect((await slots("item=darktoning&visit=repeat&status=continue&group=0&parts=1,2,3")).duration).toBe("約20分");
    // 初診：説明10分＋照射（1部位10分）＝20分、3部位なら説明10分＋20分＝30分
    expect((await slots("item=darktoning&visit=first&group=0&parts=1")).duration).toBe("約20分");
    expect((await slots("item=darktoning&visit=first&group=0&parts=1,2,3")).duration).toBe("約30分");
    // タトゥーの照射（メイン 10:00〜10:05、同じ機器）と同じ時刻には入れない
    expect((await book({ kind: "tattoo", agree: true, patientSex: "female", visit: "repeat", rects: [[2, 2.5]], anesthesia: "no", name: "除去 花子", kana: "ジョキョ ハナコ", birthDate: "1990-01-01", phone: "09061610000", email: "t@example.jp", date: day, time: "10:00" })).status).toBe(201);
    const r = await slots("item=darktoning&visit=repeat&status=continue&group=0&parts=1");
    expect(r.slots[day]).not.toContain("10:00");
    expect(r.slots[day][0]).toBe("10:10"); // 来院は 00・10・15… 分（院長 12/10）
    // 初診の予約メモには説明10分
    expect((await book(person(day, "10:10", { item: "darktoning", visit: "first", group: "0", parts: [1] }, "09061610001"))).status).toBe(201);
    const memo = (await c.get(`/day?date=${day}`)).reservations.find((x: any) => x.memo.startsWith("体・唇の黒ずみ")).memo;
    expect(memo).toContain("初診の説明：10分");
  });
});

describe("日曜の予約：希望施術を複数・当日施術なし（相談のみ）", () => {
  const PEEL_LASER = "menu-s0000A1344"; // レーザー脱毛（機器を使う施術として）
  const laser = { id: "laser01", name: "顔のレーザー", category: "除去・美白・レーザー", firstMinutes: 20, firstLaneIds: [MAIN], firstMenuId: CONSULT, repeatMinutes: 15, repeatLaneIds: [L1], repeatMenuId: PEEL_LASER, machine: "ジェントルマックスプロ", note: "" };
  const plan = async (body: object) => (await (await fetch(`${h.srv.base}/monshin/tattoo/api.php?plan=${encodeURIComponent(JSON.stringify(body))}`)).json()) as any;
  const multi = (day: string, time: string, entries: object[], extra: object = {}, phone = "09050000001") => ({
    ...person(day, time, {}, phone), item: undefined, visit: "", clinicVisit: "returning", status: "continue", entries, ...extra,
  });
  it("選んだ順に続けて取る（レーンをまたいでよい）。ピーリングは同じ日のレーザーの後", async () => {
    const day = nextSunday();
    const c = await open(day, { sundayMenus: [botox, { ...peel, category: "ピーリング" }, laser] });
    // ピーリング → ボトックス：1番でピーリング 10:00〜10:20、続けてメインでボトックス 10:20〜10:30
    const r1 = await plan({ clinicVisit: "returning", status: "continue", entries: [{ kind: "m:peel0001", sameDay: "有" }, { kind: "m:botox01", sameDay: "有" }] });
    expect(r1.slots[day]).toEqual(["10:00"]);
    expect(r1.duration).toContain("約30分");
    expect((await book(multi(day, "10:00", [{ kind: "m:peel0001", sameDay: "有" }, { kind: "m:botox01", sameDay: "有" }]))).status).toBe(201);
    expect(await lanesOn(c, day, L1)).toEqual([[toIso(day, 600), toIso(day, 620)]]);
    expect(await lanesOn(c, day, MAIN)).toEqual([[toIso(day, 620), toIso(day, 630)]]);
    const rs = (await c.get(`/day?date=${day}`)).reservations;
    expect(rs.find((x: any) => x.laneId === MAIN).memo).toContain("この日のご予約：マッサージピール／ボトックス注射");
    // ピーリングを先に選んでも、顔のレーザーが先（レーザー 15分 → ピーリング 20分）
    const r2 = await plan({ clinicVisit: "returning", status: "continue", entries: [{ kind: "m:peel0001", sameDay: "有" }, { kind: "m:laser01", sameDay: "有" }] });
    expect(r2.duration).toMatch(/^約35分〜（顔のレーザー15分・マッサージピール20分/);
  });
  it("炭酸ガス（ほくろ除去）を含む複数の施術でも、選べる時刻を出す（12/18・12/19 本番でエラーになっていた）", async () => {
    const day = nextSunday();
    const presets = (await (await h.srv.as("staff-admin")).get("/settings")).clinic.sundayMenus;
    await open(day, { sundayMenus: [{ ...presets.find((x: any) => x.id === "hokuro"), enabled: true }, botox] });
    const r = await plan({ clinicVisit: "returning", entries: [{ kind: "m:hokuro", sameDay: "有", status: "new", group: "0", parts: [0] }, { kind: "m:botox01", sameDay: "有", status: "continue" }] });
    expect(r.ok).toBe(true);
    expect(Object.keys(r.slots)).toContain(day);
  });
  it("今回の治療内容は施術ごと（この治療は初めて → 初診の時間、継続 → 再診の時間）。再診で当日施術ありなら必須", async () => {
    const day = nextSunday();
    const c = await open(day, { sundayMenus: [botox, laser] });
    const base = { clinicVisit: "returning" };
    // 施術ごとの今回の治療内容がないと選べる時刻を出さない
    expect((await plan({ ...base, entries: [{ kind: "m:botox01", sameDay: "有" }, { kind: "m:laser01", sameDay: "有" }] })).error).toBe("status");
    // ボトックスは継続（再診10分）、顔のレーザーはこの治療は初めて（初診20分・医師レーン）
    const entries = [{ kind: "m:botox01", sameDay: "有", status: "continue" }, { kind: "m:laser01", sameDay: "有", status: "new" }];
    const r = await plan({ ...base, entries });
    expect(r.duration).toMatch(/^約30分〜（ボトックス注射10分・顔のレーザー20分/);
    expect((await book(multi(day, r.slots[day][0], entries, { status: "" }))).status).toBe(201);
    const rs = (await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.laneId === MAIN).sort((a: any, b: any) => a.startAt.localeCompare(b.startAt));
    expect(rs.map((x: any) => [x.startAt, x.endAt])).toEqual([[toIso(day, 600), toIso(day, 610)], [toIso(day, 610), toIso(day, 630)]]);
    expect(rs[0].memo).toContain("今回の治療内容：継続／コース消化");
    expect(rs[1].memo).toContain("顔のレーザー（Web予約・日曜）初診");
    expect(rs[1].memo).toContain("今回の治療内容：この治療は初めて");
  });
  it("当日施術なしの相談は、いくつあってもまとめて15分（脱毛の相談があれば看護師レーン、なければ医師レーン）", async () => {
    const day = nextSunday();
    const hair = { id: "laserhair", name: "医療レーザー脱毛", category: "脱毛", firstMinutes: 15, firstLaneIds: [L1], firstMenuId: PEEL, repeatMinutes: 0, repeatLaneIds: [L1], repeatMenuId: PEEL, machine: "", note: "", partGroups: [{ name: "女性", parts: [{ name: "両ワキ", minutes: 5 }] }] };
    const c = await open(day, { sundayMenus: [botox, hair] });
    const r = await plan({ clinicVisit: "initial", entries: [{ kind: "m:botox01", sameDay: "無" }] });
    expect(r.slots[day]).toEqual(["10:00"]);
    expect(r.duration).toBe("約15分（ご相談15分）");
    expect((await book(multi(day, "10:00", [{ kind: "m:botox01", sameDay: "無" }], { clinicVisit: "initial", insuranceHistory: "無", sameDayTreatment: "無" }))).status).toBe(201);
    expect(await lanesOn(c, day, MAIN)).toEqual([[toIso(day, 600), toIso(day, 615)]]);
    // 脱毛とボトックスの相談 → 看護師レーンに15分だけ
    expect((await book(multi(day, "10:00", [{ kind: "m:botox01", sameDay: "無" }, { kind: "m:laserhair", sameDay: "無" }], { clinicVisit: "initial", insuranceHistory: "無", sameDayTreatment: "無" }, "09050000002"))).status).toBe(201);
    const n = (await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.laneId === L1 || x.laneId === L3);
    expect(n.map((x: any) => [x.startAt, x.endAt])).toEqual([[toIso(day, 600), toIso(day, 615)]]);
    expect(n[0].memo).toContain("ご相談のみ（当日施術なし）：ボトックス注射・医療レーザー脱毛");
    // 当日施術の希望が1つでもあれば、相談の枠は別に取らず、施術の予約のメモにだけ書く（患者への連絡には出さない）
    const out = await h.srv.php(`
      Db::i()->setMeta('reminderSettings', [...Reminder::defaults(), 'fromEmail' => 'info@example.jp']);
      $sent = [];
      Reminder::$transport = function ($m, $to, $headers, $body) use (&$sent) { $sent[] = (string) $body; return [200, '']; };
      $r = TattooBooking::book(json_decode('${JSON.stringify(multi(day, "10:15", [{ kind: "m:botox01", sameDay: "有" }, { kind: "m:laserhair", sameDay: "無" }], {}, "09050000003"))}', true), '127.0.0.41');
      return ['r' => $r, 'mail' => $sent[0] ?? ''];
    `);
    expect(out.r).toMatchObject({ ok: true, time: "10:15", end: "10:25" });
    expect(out.mail).not.toContain("相談");
    const b = (await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.startAt === toIso(day, 615));
    expect(b.length).toBe(1);
    expect(b[0].memo).toContain("ほかにご相談（当日施術なし。施術の間に伺う）：医療レーザー脱毛");
  });
  it("同じ機器は、レーンが違っても同じ時刻に入れない。続けて取れなければ20分までの待ちを入れる", async () => {
    const day = nextSunday();
    const c = await open(day, { sundayMenus: [botox, laser, { ...peel, category: "ピーリング" }] });
    const p = await c.post("/patients", { name: "院内 太郎", kana: "インナイ タロウ", birthDate: "1980-01-01" });
    const entries = [{ kind: "m:botox01", sameDay: "有" }, { kind: "m:laser01", sameDay: "有" }];
    // 3番で 10:15〜10:30 に同じ機器（レーザーの施術）を使う予約
    await c.post("/reservations", { patientId: p.id, laneId: L3, menuIds: [PEEL_LASER], startAt: toIso(day, 615), endAt: toIso(day, 630) });
    // ボトックス 10:00〜10:10 → レーザーは機器が空く 10:30 から（待ち20分まではよい）
    expect((await plan({ clinicVisit: "returning", status: "continue", entries })).slots[day]).toContain("10:00");
    expect((await book(multi(day, "10:00", entries))).status).toBe(201);
    expect(await lanesOn(c, day, L1)).toEqual([[toIso(day, 630), toIso(day, 645)]]);
    // さらに 1番が 10:45〜11:10 埋まると、ボトックスの後の待ちが20分を超えるので、その組み合わせは取らない
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 610), endAt: toIso(day, 720) });
    await c.post("/reservations", { patientId: p.id, laneId: L1, menuIds: [PEEL], startAt: toIso(day, 645), endAt: toIso(day, 720) });
    expect((await plan({ clinicVisit: "returning", status: "continue", entries })).slots[day] ?? []).toEqual([]);
  });
});

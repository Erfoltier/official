/* eslint-disable @typescript-eslint/no-explicit-any -- テストでは応答の JSON をそのまま調べる */
import { describe, expect, it } from "vitest";
import { addDays, nowInClinic, toIso } from "@/lib/domain/time";
import { withPhp } from "./php/server";

// 水曜・祝日の予約ページ（院長 12/8・12/9）：日曜と同じ予約の決め方で、日付・受付時間・メニューのスイッチ・時間の候補の出し方が違う
const h = withPhp({ each: true });
const MAIN = "lane-main";
const CONSULT = "menu-s0000BB7B7";
const BOTOX_RE = "menu-s00009A18E";
const botox = { id: "botox01", name: "ボトックス注射", firstMinutes: 20, firstLaneIds: [MAIN], firstMenuId: CONSULT, repeatMinutes: 15, repeatLaneIds: [MAIN], repeatMenuId: BOTOX_RE, machine: "", note: "", enabled: false, weekdayEnabled: true };

function nextWed(offset = 0): string {
  let d = addDays(nowInClinic().date, 3 + offset * 7);
  while (new Date(`${d}T00:00:00Z`).getUTCDay() !== 3) d = addDays(d, 1);
  return d;
}
const api = (q: string) => fetch(`${h.srv.base}/monshin/weekday/api.php?${q}`).then((r) => r.json()) as Promise<any>;
// 予約は直接（公開すると LINE で開いた方だけになるため、公開前の形で水曜・祝日の決め方を使う）
const post = async (body: object) => {
  const data = (await h.srv.php(`TattooBooking::$weekday = true; return TattooBooking::book(json_decode(base64_decode('${Buffer.from(JSON.stringify(body)).toString("base64")}'), true), '127.0.0.' . random_int(2, 250));`)) as any;
  return { status: data.ok ? 201 : 409, data };
};
const person = (day: string, time: string, extra: object = {}, phone = "09080808080") => ({
  item: "botox01", agree: true, patientSex: "female", visit: "", clinicVisit: "initial", insuranceHistory: "無", sameDayTreatment: "有",
  name: "水曜 花子", kana: "スイヨウ ハナコ", birthDate: "1990-01-01", phone, email: "wed@example.jp", date: day, time, ...extra,
});

async function setup(extra: object = {}) {
  const c = await h.srv.as("staff-admin");
  await c.patch("/clinic", { intakeWeekdays: [3], weekdayHours: "10:00-12:00", sundayMenus: [botox], ...extra });
  return c;
}

describe("水曜・祝日の予約ページ", () => {
  it("公開前はスタッフのデモ（プレビューの印）でしか開かない", async () => {
    await setup();
    const page = await (await fetch(`${h.srv.base}/monshin/weekday/`)).text();
    expect(page).toContain("このページではご予約を受け付けておりません");
    expect((await fetch(`${h.srv.base}/monshin/weekday/api.php?item=botox01&visit=first`)).status).toBe(403);
    const token = await h.srv.php(`return TattooBooking::previewToken();`);
    const demo = await (await fetch(`${h.srv.base}/monshin/weekday/?preview=${token}`)).text();
    expect(demo).toContain("美容皮膚科のご予約");
    // 日曜日・限定メニュー日のご来院について（裏の扉）は、日曜メニュー限定日を選ぶまで隠す
    expect(demo).toContain('id="visit-agree" hidden');
    expect(demo).toContain('id="done-visit" hidden');
    expect(demo).toContain("当日の施術/購入のご希望");
  });

  it("1本のページ：選んだメニューを受け付ける日だけ出す。日曜メニュー限定日は日曜の決め方、水曜は水曜の決め方で予約（院長 12/9）", async () => {
    const sun = (() => { let d = addDays(nowInClinic().date, 3); while (new Date(`${d}T00:00:00Z`).getUTCDay() !== 0) d = addDays(d, 1); return d; })();
    const wed = nextWed();
    const both = { ...botox, enabled: true, weekdayEnabled: true };
    const sundayOnly = { ...botox, id: "sunonly1", name: "日曜だけ", enabled: true, weekdayEnabled: false };
    const wedOnly = { ...botox, id: "wedonly1", name: "水曜だけ", enabled: false, weekdayEnabled: true };
    const c = await setup({ tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: CONSULT, tattooSlots: [`${sun} 10:00-12:00`], sundayMenus: [both, sundayOnly, wedOnly] });
    await h.srv.php(`foreach (Store::laneAndMenuIds()[0] as $l) Db::i()->put('dayStaff', "${sun}|$l", ['date' => '${sun}', 'laneId' => $l, 'text' => 'スタッフ' . $l, 'updatedAt' => now_iso()]); return true;`);
    const tt = (q: string) => fetch(`${h.srv.base}/monshin/tattoo/api.php?${q}`).then((r) => r.json()) as Promise<any>;
    // 公開前：/tattoo/ は日曜だけ（今までどおり）
    expect(Object.keys((await tt("item=botox01&visit=first")).slots)).toEqual([sun]);
    expect(Object.keys((await tt("item=wedonly1&visit=first")).slots)).toEqual([]);
    await c.patch("/clinic", { weekdayLive: true });
    // 公開後：両方でオンなら日曜と水曜、片方だけならその日だけ
    const bd = Object.keys((await tt("item=botox01&visit=first")).slots);
    expect(bd).toContain(sun);
    expect(bd).toContain(wed);
    expect(Object.keys((await tt("item=sunonly1&visit=first")).slots)).toEqual([sun]);
    const wd = Object.keys((await tt("item=wedonly1&visit=first")).slots);
    expect(wd).toContain(wed);
    expect(wd).not.toContain(sun);
    // 予約は日の形で：日曜は日曜の印、水曜は水曜祝日の印
    const tag = async (day: string) => {
      const r = await h.srv.php(`TattooBooking::$entryLiff = ''; return TattooBooking::under(TattooBooking::modeOfDate('${day}'), fn() => TattooBooking::book(json_decode(base64_decode('${Buffer.from(JSON.stringify(person(day, (await tt("item=botox01&visit=first")).slots[day][0], {}, day === sun ? "09011112222" : "09033334444"))).toString("base64")}'), true), '127.0.0.9'));`) as any;
      expect(r).toMatchObject({ ok: true });
      return (await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.status !== "cancelled")[0].memo as string;
    };
    expect(await tag(sun)).toContain("（Web予約・日曜）");
    expect(await tag(wed)).toContain("（Web予約・水曜祝日）");
    // ページ：両方のメニューを出し、日曜日限定の案内のリンクはない
    const page = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(page).toContain("美容皮膚科のご予約");
    expect(page).toContain("水曜だけ");
    expect(page).toContain("日曜だけ");
    // 冒頭の「日曜日限定Web予約はこちら」は残す。押すと日曜メニュー限定日だけの形（?sunday=1。院長 12/9）
    expect(page).toContain('href="?sunday=1"');
    const sp = await (await fetch(`${h.srv.base}/monshin/tattoo/?sunday=1`)).text();
    expect(sp).toContain("日曜日のご予約");
    expect(sp).toContain("日曜だけ");
    expect(sp).not.toContain("水曜だけ");
    expect(sp).not.toContain("日曜日限定Web予約はこちら");
    expect(Object.keys((await tt("item=botox01&visit=first&sunday=1")).slots)).toEqual([sun]);
  });

  it("時間の候補：空きの端にくっつく時刻と、毎時ちょうどの時刻だけ。前後の空きが0分か30分以上（院長 12/8・12/10：虫食いにしない）", async () => {
    const c = await setup({ weekdayLive: true, weekdayHours: "10:00-18:30" });
    const day = nextWed();
    // 空いた日：受付の始まりと毎時ちょうど（10:20・10:40 などの虫食いは出さない）
    expect((await api("item=botox01&visit=first")).slots[day]).toEqual(["10:00", "11:00", "12:00", "13:00", "14:00", "15:00", "16:00", "17:00"]); // 18:30 を越える枠は、医師レーンの 15:00〜18:30 が埋まるまで出さない（院長 12/10）
    // 14時まで埋まっていて次が16時（2時間の空き）に初診20分：14:00（前にくっつく）・15:00（キリのよい時刻）・15:40（後ろにくっつく）だけ
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09012120000" });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 600), endAt: toIso(day, 840) });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 960), endAt: toIso(day, 1130) }); // 医師レーンの延長（18:50 まで）も埋める
    expect((await api("item=botox01&visit=first")).slots[day]).toEqual(["14:00", "15:00", "15:40"]);
    // 14:00〜14:20 が埋まると、次は 14:20（くっつく）・15:00・15:40。14:40 などは出さない
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 840), endAt: toIso(day, 860) });
    expect((await api("item=botox01&visit=first")).slots[day]).toEqual(["14:20", "15:00", "15:40"]);
    // 短い空き（15:40〜16:00 の20分に15分）は始まりの時刻だけ。5分違いの時刻を並べない（院長 12/9）
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 860), endAt: toIso(day, 940) });
    const z = (await api("item=botox01&visit=repeat&status=continue")).slots[day] ?? [];
    expect(z).toEqual(["15:40"]);
  });

  it("前に予約がある空きが受付の終わりまで続くときは、受付の終わりにぴったり終わる時刻も出す（院長 12/10：17:40〜18:30 で 18:10）", async () => {
    const c = await setup({ weekdayLive: true, weekdayHours: "10:00-18:30" });
    const day = nextWed(3);
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09012120002" });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 600), endAt: toIso(day, 1060) });
    expect((await api("item=botox01&visit=first")).slots[day]).toEqual(["17:40", "18:10"]);
  });

  it("受付時間に日付を付けた行は、その日だけの受付時間（院長 12/11：ときどき17時に閉める）", async () => {
    const day = nextWed(2);
    const other = nextWed(3);
    const c = await setup({ weekdayLive: true, weekdayHours: `10:00-18:30\n${day.replace(/-/g, "/")} 10:00～17:00` });
    expect((await c.get("/settings")).clinic.weekdayHours).toBe(`10:00-18:30\n${day} 10:00-17:00`);
    const sl = (await api("item=botox01&visit=first")).slots;
    expect(sl[day]).toEqual(["10:00", "11:00", "12:00", "13:00", "14:00", "15:00", "16:00"]);
    expect(sl[other]).toContain("17:00");
    await expect(c.patch("/clinic", { weekdayHours: "2026-02-30 10:00-17:00" })).rejects.toThrow();
  });

  it("院内で重ねて入れた予約のあとの短い空きで、来院の分にそろえた時刻が前の予約に重ならない（点検 12/11）", async () => {
    const c = await setup({ weekdayLive: true, weekdayHours: "10:00-18:30" });
    const day = nextWed(6);
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09012120006" });
    for (const [a, b] of [[600, 850], [850, 870], [860, 875], [890, 1110]]) {
      await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, a), endAt: toIso(day, b) });
    }
    // 14:35〜14:50 の15分の空き：14:30（前の予約 14:20〜14:35 に重なる）は出さない
    const z = (await api("item=botox01&visit=repeat&status=continue")).slots[day] ?? [];
    expect(z).not.toContain("14:30");
    expect(z).not.toContain("14:20");
  });

  it("医師レーンの 18:30 開始（18:50 まで）は、15:00〜18:30 が埋まった日の再診（時間どおり終わるもの）だけ。設定のスイッチで空いていても出せる（院長 12/10）", async () => {
    const c = await setup({ weekdayLive: true, weekdayHours: "10:00-18:30" });
    const day = nextWed(4);
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09012120003" });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 900), endAt: toIso(day, 1080) });
    const repeat = "item=botox01&visit=repeat&status=continue";
    // 15:00〜18:00 が埋まっても、18:00〜18:30 が空いているうちは 18:30 は出さない
    expect((await api(repeat)).slots[day] ?? []).not.toContain("18:30");
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 1080), endAt: toIso(day, 1110) });
    // 15:00〜18:30 が全部埋まった：再診は 18:30 も出す。初診・この治療は初めては出さない
    expect((await api(repeat)).slots[day] ?? []).toContain("18:30");
    expect((await api("item=botox01&visit=first")).slots[day] ?? []).not.toContain("18:30");
    expect((await api("item=botox01&visit=repeat&status=new")).slots[day] ?? []).not.toContain("18:30");
    // スイッチ（空いていても出す）：別の空いた日でも再診は 18:30 を出す。初診は出さない
    await c.patch("/clinic", { weekdayDoctorLateAlways: true });
    const day2 = nextWed(5);
    // 空いた日は毎時ちょうどの 18:00（18:20 に終わり、18:50 まで30分残る）が出る。初診は 18:30 を越えて使えないので出ない
    expect((await api(repeat)).slots[day2]).toContain("18:00");
    expect((await api("item=botox01&visit=first")).slots[day2]).not.toContain("18:00");
    expect((await api(repeat)).slots[day] ?? []).toContain("18:30");
  });

  it("20分の空きに15分の予約は取れる。空きが :35 からなら来院は 00・10・15… 分にそろえて :40（院長 12/10）", async () => {
    const c = await setup({ weekdayLive: true });
    const day = nextWed(2);
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09012120001" });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 600), endAt: toIso(day, 635) });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 655), endAt: toIso(day, 720) });
    expect((await api("item=botox01&visit=repeat&status=continue")).slots[day]).toEqual(["10:40", "12:00"]); // 12:00〜12:15 は医師レーンの延長（受付の終わりから20分まで）
  });

  it("日曜メニュー限定日は水曜・祝日のページに出さない。日曜のスイッチとは別（院長 12/9）", async () => {
    await setup({ weekdayLive: true, sundayMenus: [{ ...botox, enabled: true, weekdayEnabled: false }] });
    expect(Object.keys((await api("item=botox01&visit=first")).slots ?? {})).toEqual([]);
    // 水曜は入り、日曜の受付日時の日は外す
    const dates = await h.srv.php(`return TattooBooking::weekdayDates([], '2026-12-07');`);
    expect(dates).toContain("2026-12-09");
    const sun = await h.srv.php(`return TattooBooking::weekdayDates(['2026-12-16 10:00-12:00'], '2026-12-07');`);
    expect(sun).not.toContain("2026-12-16");
  });

  it("確定の連絡は、日時の段落の直後に【重要：予約時刻について】（1回だけ。院長 12/11）", async () => {
    await setup();
    const day = nextWed(1);
    const body = Buffer.from(JSON.stringify(person(day, "10:00", {}, "09080808091"))).toString("base64");
    const r = (await h.srv.php(`TattooBooking::$weekday = true; TattooBooking::$demo = true; return TattooBooking::demoBook(json_decode(base64_decode('${body}'), true), '127.0.0.5');`)) as any;
    const msg: string = r.demoMessage;
    expect(msg.split("【重要：予約時刻について】").length).toBe(2);
    expect(msg.indexOf("日時：")).toBeLessThan(msg.indexOf("【重要：予約時刻について】"));
    expect(msg.indexOf("【重要：予約時刻について】")).toBeLessThan(msg.indexOf("【ご来院前のお願い】"));
    expect(msg).toContain("ご予約時刻は「診療開始時刻」ではなく「ご来院目安時刻」です。");
  });

  it("性別はすべての予約で必須。選んだ性別は患者情報に入る（院長 12/11）", async () => {
    const c = await setup();
    const day = nextWed(1);
    const no = await post({ ...person(day, "10:00", {}, "09080808090"), patientSex: "" });
    expect(no.data.fields).toContain("patientSex");
    const r = await post({ ...person(day, "10:00", {}, "09080808090"), patientSex: "male" });
    expect(r.data.ok).toBe(true);
    const res = (await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.status !== "cancelled");
    expect(await h.srv.php(`return Db::i()->get('patient', '${res[0].patientId}')['sex'] ?? null;`)).toBe("male");
  });

  it("予約すると予約表に入り、連絡の文に日曜の言葉・裏の扉の案内がない", async () => {
    const c = await setup();
    const day = nextWed(1);
    const r = await post(person(day, "10:00"));
    expect(r.data).toMatchObject({ ok: true });
    // 本人の LINE から院へ送る文（院長 12/11：院からの確定の連絡は未読にならないため）
    expect(r.data.chatText).toContain("【予約しました（予約ページから）】");
    expect(r.data.chatText).toContain("内容：ボトックス注射");
    const res = (await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.status !== "cancelled");
    expect(res.length).toBe(1);
    expect(res[0].memo).toContain("（Web予約・水曜祝日）");
    const body = await h.srv.php(`TattooBooking::$weekday = true; return TattooBooking::forDay("日曜日のご予約を承りました。\\n日時：x\\n\\n【日曜日・限定メニュー日のご来院について】\\n・裏\\n・表\\n\\n【キャンセル】");`);
    expect(body).not.toContain("日曜");
    expect(body).toContain("【キャンセル】");
  });

  it("ゼオスキンのカウンセリング（ご来院）：受診区分の3つ目のボタン。施術の一覧には出さず、共同利用の同意が必須。予約メモに料金・注文番号・ご相談内容・同意（院長 12/11）", async () => {
    const zo = { ...botox, id: "zoskin", name: "ゼオスキンヘルス（カウンセリング）", category: "ゼオスキン", firstMinutes: 15, repeatMinutes: 15, weekdayEnabled: true, enabled: false };
    const c = await setup({ weekdayLive: true, weekdayHours: "10:00-18:30", sundayMenus: [botox, zo] });
    const page = await (await fetch(`${h.srv.base}/monshin/weekday/`)).text();
    expect(page).toContain('value="counseling" data-zo="zoskin"');
    expect(page).toContain("ゼオスキンのカウンセリング（オンラインショップからの方用・ご来院）");
    expect(page).not.toContain('value="m:zoskin"');
    expect(page).toContain('name="jointUseConsent"');
    const day = nextWed(7);
    expect(Object.keys((await api("item=zoskin&visit=first")).slots)).toContain(day);
    // 予約は公開前の形で（公開すると LINE で開いた方だけになるため）
    await c.patch("/clinic", { weekdayLive: false });
    const base = { ...person(day, "10:00", {}, "09012129999"), item: "zoskin", clinicVisit: "counseling", insuranceHistory: "", sameDayTreatment: "", orderNo: "#1234", counselingNotes: "赤みが出た" };
    const no = await post(base);
    expect(no.data.fields).toContain("jointUseConsent");
    // カウンセリング以外のメニューを送っても受けない
    expect((await post({ ...base, item: "botox01", jointUseConsent: "agreed" })).data.ok).toBe(false);
    const r = await post({ ...base, jointUseConsent: "agreed" });
    expect(r.data).toMatchObject({ ok: true });
    const res = (await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.status !== "cancelled");
    expect(res).toHaveLength(1);
    expect(res[0].memo).toContain("ゼオスキンのカウンセリング（オンラインショップからの方用・ご来院）：カウンセリング料 3,300円");
    expect(res[0].memo).toContain("シミクレールの注文番号：#1234");
    expect(res[0].memo).toContain("ご相談内容：赤みが出た");
    expect(res[0].memo).toContain("共同利用の同意：あり");
    // ボタンを出さない設定（水祝オフ）なら、受診区分は2つだけ
    await c.patch("/clinic", { weekdayLive: true, sundayMenus: [botox, { ...zo, weekdayEnabled: false }] });
    expect(await (await fetch(`${h.srv.base}/monshin/weekday/`)).text()).not.toContain('value="counseling"');
  });

  it("その他は予約を取らず、ご相談の申請として受付箱に入る（院長 12/8）", async () => {
    const c = await h.srv.as("staff-admin");
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    const other = { ...presets.find((x: any) => x.id === "sagging"), weekdayEnabled: true, firstMenuId: CONSULT };
    await setup({ sundayMenus: [botox, other] });
    const day = nextWed(2);
    const r = await post(person(day, "10:00", { item: "sagging", wish: "たるみが気になる" }, "09080808081"));
    expect(r.status).toBe(201);
    expect(r.data.request).toBe(true);
    // 本人の LINE から院へ送る文（院長 12/10）
    expect(r.data.chatText).toContain("【その他のご相談の申請】");
    expect(r.data.chatText).toContain("ご希望の内容：たるみが気になる");
    expect((await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.status !== "cancelled").length).toBe(0);
    const rec = await h.srv.php(`return Db::i()->get('intake', '${r.data.requestId}');`);
    expect(rec.intake.initialTreatment).toBe("その他：たるみが気になる");
    expect(rec.intake.preferredDate).toBe(day);
    // 保険診療の言葉があれば申請も受けない
    expect((await post(person(day, "10:20", { item: "sagging", wish: "湿疹がかゆい" }, "09080808082"))).data.error).toBe("insurance");
  });

  it("その他は「日付未定」でも申請できる。ほかのメニューは日付が要る（院長 12/11）", async () => {
    const c = await h.srv.as("staff-admin");
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    const other = { ...presets.find((x: any) => x.id === "sagging"), weekdayEnabled: true, firstMenuId: CONSULT };
    await setup({ sundayMenus: [botox, other] });
    const r = await post(person("", "", { item: "sagging", wish: "相談したい", dateUndecided: "1" }, "09080808084"));
    expect(r.data).toMatchObject({ ok: true, request: true });
    expect(r.data.chatText).toContain("希望日時：日付未定");
    const rec = await h.srv.php(`return Db::i()->get('intake', '${r.data.requestId}');`);
    expect(rec.intake.preferredDate).toBe("");
    expect(rec.intake.timeNote).toContain("日付未定");
    // その他でなければ、日付未定は受けない
    expect((await post(person("", "", { dateUndecided: "1" }, "09080808085"))).data.fields).toContain("slot");
  });

  it("日曜スイッチがオフのメニューは、当日施術なしのご相談でも日曜に予約を入れない。カレンダーにも日曜は出ない（院長 12/11：設定のスイッチで決める）", async () => {
    const c = await h.srv.as("staff-admin");
    const presets = (await c.get("/settings")).clinic.sundayMenus;
    const other = { ...presets.find((x: any) => x.id === "sagging"), enabled: false, weekdayEnabled: true, firstMenuId: CONSULT };
    const sun = (() => { let d = addDays(nowInClinic().date, 3); while (new Date(`${d}T00:00:00Z`).getUTCDay() !== 0) d = addDays(d, 1); return d; })();
    await setup({ tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: CONSULT, tattooSlots: [`${sun} 10:00-12:00`], sundayMenus: [botox, other] });
    const r = (await h.srv.php(`TattooBooking::$weekday = false; return TattooBooking::book(json_decode(base64_decode('${Buffer.from(JSON.stringify({ ...person(sun, "10:00", {}, "09080808083"), item: "", entries: [{ kind: "m:sagging", sameDay: "無", wish: "相談したい" }] })).toString("base64")}'), true), '127.0.0.9');`)) as any;
    expect(r.ok).toBe(false);
    expect(r.request).toBeUndefined();
    // 公開後のカレンダー：その他（当日施術なし・あり）は水曜・祝日の日だけ（日曜の日は出ない・エラーにならない）
    await c.patch("/clinic", { weekdayLive: true, weekdayHours: "10:00-18:30" });
    const plan = encodeURIComponent(JSON.stringify({ clinicVisit: "initial", entries: [{ kind: "m:sagging", sameDay: "無" }] }));
    const res = await fetch(`${h.srv.base}/monshin/tattoo/api.php?plan=${plan}`);
    expect(res.status).toBe(200);
    const days = Object.keys(((await res.json()) as any).slots);
    expect(days).not.toContain(sun);
    expect(days.length).toBeGreaterThan(0);
    const single = Object.keys(((await (await fetch(`${h.srv.base}/monshin/tattoo/api.php?item=sagging&visit=first`)).json()) as any).slots);
    expect(single).not.toContain(sun);
    expect(single.length).toBeGreaterThan(0);
    expect((await c.get(`/day?date=${sun}`)).reservations.filter((x: any) => x.status !== "cancelled").length).toBe(0);
  });

  it("日曜の受付日時に書いた日曜以外の日（12/31 など）は、日曜メニュー限定日と同じ扱い：裏の扉の案内・日曜の決め方（院長 12/14）", async () => {
    let thu = addDays(nowInClinic().date, 3);
    while (new Date(`${thu}T00:00:00Z`).getUTCDay() !== 4) thu = addDays(thu, 1);
    const both = { ...botox, enabled: true, weekdayEnabled: true };
    await setup({ tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: CONSULT, tattooSlots: [`${thu} 10:00-12:00`], sundayMenus: [both] });
    const r = (await h.srv.php(`return [ClinicRules::sundayMenuDay('${thu}'), TattooBooking::inVisit(['date' => '${thu}', 'menuIds' => ['${CONSULT}']]), TattooBooking::modeOfDate('${thu}'), TattooBooking::under(false, fn() => TattooBooking::openDates())];`)) as any;
    expect(r[0]).toBe(true);
    expect(r[1]).toBe(true);
    expect(r[2]).toBe(false);
    expect(r[3]).toContain(thu);
  });

  it("並び順にまだないメニュー（あとから足したもの）は、設定の一覧ですぐ上のメニューのすぐ下に出す（院長 12/14）", async () => {
    const a = { ...botox, id: "aaa01", name: "A" };
    const a2 = { ...botox, id: "aaa02", name: "A＋追加" };
    const b = { ...botox, id: "bbb01", name: "B" };
    await setup({ sundayMenus: [a, a2, b] });
    await h.srv.php(`$c = Db::i()->meta('clinic'); $c['sundayOrder'] = ['bbb01', 'aaa01']; Db::i()->setMeta('clinic', $c); return true;`);
    const keys = (await h.srv.php(`return array_column(TattooBooking::under(true, fn() => TattooBooking::publicMenus()), 'key');`)) as string[];
    expect(keys.filter((k) => k.startsWith("m:"))).toEqual(["m:bbb01", "m:aaa01", "m:aaa02"]);
  });

  it("予約申請・院内で入れた予約も、本人が LINE の予約の確認で空きから日時を変えられる。同じ形（レーン・長さ・間隔）のまま動かす（院長 12/16）", async () => {
    const c = await setup({ weekdayLive: true, weekdayHours: "10:00-12:00", tattooLiffId: "1234567890-AbCdEfGh" });
    const USER = "U" + "e".repeat(32);
    const tt = async (body: object) => {
      const res = await fetch(`${h.srv.base}/monshin/tattoo/api.php`, { method: "POST", headers: { "Content-Type": "application/json", Origin: h.srv.base }, body: JSON.stringify({ idToken: `test:${USER}`, ...body }) });
      return { status: res.status, data: (await res.json()) as any };
    };
    const day = nextWed();
    const day2 = nextWed(1);
    const p = await c.post("/patients", { name: "申請 花子", kana: "シンセイ ハナコ", birthDate: "1985-05-05", phone: "09031313131", chartNo: "3131" });
    const other = await c.post("/patients", { name: "ほか 太郎", kana: "ホカ タロウ", birthDate: "1970-01-01", phone: "09032323232" });
    const r1 = await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 600), endAt: toIso(day, 620) });
    const r2 = await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [BOTOX_RE], startAt: toIso(day, 620), endAt: toIso(day, 640) });
    await c.post("/reservations", { patientId: other.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 660), endAt: toIso(day, 680) });
    expect((await tt({ action: "linkSelf", kana: "シンセイ ハナコ", birthDate: "1985-05-05", phone: "09031313131", cardNo: "3131" })).data.ok).toBe(true);
    const it0 = (await tt({ action: "visits" })).data.items[0];
    expect(it0.ids.sort()).toEqual([r1.id, r2.id].sort());
    const sl = (await tt({ action: "visitSlots", ids: it0.ids })).data.slots;
    // 自分の予約は空いているものとして、ほかの方の予約（11:00〜11:20）とは重ならない時刻だけ。今の時刻（10:00）は出さない
    expect(sl[day]).toEqual(["10:20", "11:20"]);
    expect(sl[day2]).toContain("10:00");
    // 埋まっている時刻には変えられない
    expect((await tt({ action: "moveVisit", ids: it0.ids, date: day, time: "10:40" })).status).toBe(409);
    const done = await tt({ action: "moveVisit", ids: it0.ids, date: day, time: "10:20" });
    expect(done.data).toMatchObject({ ok: true, fee: "" });
    expect(done.data.chatText).toContain("【予約を変更しました（予約ページから）】");
    const got = (await h.srv.php(`return [Db::i()->get('reservation', '${r1.id}'), Db::i()->get('reservation', '${r2.id}')];`)) as any[];
    expect(got.map((x) => [x.laneId, x.startAt, x.endAt, x.status])).toEqual([[MAIN, toIso(day, 620), toIso(day, 640), "booked"], [MAIN, toIso(day, 640), toIso(day, 660), "booked"]]);
    expect(got[0].memo).toContain("予約の変更（変更前：");
    // 別の日へ
    const it1 = (await tt({ action: "visits" })).data.items[0];
    expect(it1).toMatchObject({ date: day, time: "10:20" });
    expect((await tt({ action: "moveVisit", ids: it1.ids, date: day2, time: "10:00" })).data.ok).toBe(true);
    expect((await tt({ action: "visits" })).data.items[0]).toMatchObject({ date: day2, time: "10:00" });
  });

  it("美容皮膚科の予約ページから送る文面の院名は設定で変えられる（空なら正式な院名。院長 12/19）", async () => {
    const c = await setup({ publicName: "テスト皮フ科／美容皮膚科" });
    expect(await h.srv.php(`return Store::publicInfo()['bookingName'];`)).toBe("テスト皮フ科／美容皮膚科");
    await c.patch("/clinic", { bookingName: "テスト美容皮膚科" });
    expect((await c.get("/settings")).clinic.bookingName).toBe("テスト美容皮膚科");
    expect(await h.srv.php(`return [Store::publicInfo()['bookingName'], Store::publicInfo()['publicName']];`)).toEqual(["テスト美容皮膚科", "テスト皮フ科／美容皮膚科"]);
    expect(await h.srv.php(`$m = new ReflectionMethod('TattooBooking', 'mailSubject'); return $m->invoke(null, 'multi');`)).toBe("【テスト美容皮膚科】ご予約を承りました");
  });

  it("お名前は姓と名の間にスペースのあるフルネーム、フリガナはカタカナのフルネームでないと予約できない（院長 12/24）", async () => {
    await setup({ weekdayHours: "10:00-18:30" });
    const day = nextWed();
    const fields = async (extra: object) => ((await post(person(day, "10:00", extra))).data.fields ?? []) as string[];
    expect(await fields({ name: "山田" })).toContain("name");
    expect(await fields({ kana: "花子" })).toContain("kana");
    expect(await fields({ kana: "ヤマダハナコ" })).toContain("kana");
    expect(await fields({ kana: "山田 ハナコ" })).toContain("kana");
    // 全角スペース・ひらがな・半角カナはそろえて受ける
    const ok = await post(person(day, "10:00", { name: "山田　花子", kana: "やまだ　はなこ" }, "09012121212"));
    expect(ok.status).toBe(201);
    const pt = (await h.srv.php(`foreach (Db::i()->all('patient') as $p) if (($p['phone'] ?? '') === '09012121212') return [$p['name'], $p['kana']]; return null;`)) as any;
    expect(pt).toEqual(["山田 花子", "ヤマダ ハナコ"]);
  });
});

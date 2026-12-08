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
  item: "botox01", agree: true, visit: "", clinicVisit: "initial", insuranceHistory: "無", sameDayTreatment: "有",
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
    expect(demo).toContain("水曜・祝日のご予約");
    expect(demo).not.toContain("日曜日のご来院について");
    expect(demo).not.toContain("シャッター");
  });

  it("時間の候補：前づめでなく、受付の始まりから20分ごと。前後の空きが0分か30分以上の時刻だけ（院長 12/8）", async () => {
    const c = await setup({ weekdayLive: true });
    const day = nextWed();
    // 空いた日（10:00〜12:00）：10:20・11:20 は前か後ろに20分の半端な空きが残るので出さない
    expect((await api("item=botox01&visit=first")).slots[day]).toEqual(["10:00", "10:40", "11:00", "11:40"]);
    // 10:00〜10:20 に予約 → 10:20（くっつく）・10:50 以降は空きが残っても30分以上。10:40 は前に20分残るので出さない
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1980-01-01", phone: "09012120000" });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 600), endAt: toIso(day, 620) });
    const s = (await api("item=botox01&visit=first")).slots[day];
    expect(s).toContain("10:20");
    expect(s).not.toContain("10:40");
    expect(s).toContain("11:00");
    expect(s).toContain("11:40");
    // 短い空き（11:40〜12:00 の20分に15分）は始まりの時刻だけ。5分違いの時刻を並べない（院長 12/9）
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [CONSULT], startAt: toIso(day, 620), endAt: toIso(day, 700) });
    const z = (await api("item=botox01&visit=repeat&status=continue")).slots[day] ?? [];
    expect(z).toContain("11:40");
    expect(z).not.toContain("11:45");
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

  it("予約すると予約表に入り、連絡の文に日曜の言葉・裏の扉の案内がない", async () => {
    const c = await setup();
    const day = nextWed(1);
    const r = await post(person(day, "10:00"));
    expect(r.data).toMatchObject({ ok: true });
    const res = (await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.status !== "cancelled");
    expect(res.length).toBe(1);
    expect(res[0].memo).toContain("（Web予約・水曜祝日）");
    const body = await h.srv.php(`TattooBooking::$weekday = true; return TattooBooking::forDay("日曜日のご予約を承りました。\\n日時：x\\n\\n【日曜日のご来院について】\\n・裏\\n・表\\n\\n【キャンセル】");`);
    expect(body).not.toContain("日曜");
    expect(body).toContain("【キャンセル】");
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
    expect((await c.get(`/day?date=${day}`)).reservations.filter((x: any) => x.status !== "cancelled").length).toBe(0);
    const rec = await h.srv.php(`return Db::i()->get('intake', '${r.data.requestId}');`);
    expect(rec.intake.initialTreatment).toBe("その他：たるみが気になる");
    expect(rec.intake.preferredDate).toBe(day);
    // 保険診療の言葉があれば申請も受けない
    expect((await post(person(day, "10:20", { item: "sagging", wish: "湿疹がかゆい" }, "09080808082"))).data.error).toBe("insurance");
  });
});

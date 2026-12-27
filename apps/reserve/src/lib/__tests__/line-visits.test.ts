/* eslint-disable @typescript-eslint/no-explicit-any -- テストでは応答の JSON をそのまま調べる */
import { mkdirSync, writeFileSync } from "node:fs";
import path from "node:path";
import { describe, expect, it } from "vitest";
import { addDays, nowInClinic, toIso } from "@/lib/domain/time";
import { withPhp } from "./php/server";

// リッチメニューの「予約の変更・キャンセル」（院長 12/10）：LINE が紐付いた患者の、どの入口の予約も出す。
// 紐付けがなければ本人がカナ・生年月日・電話番号で確かめる。申請IDのない予約でも、LINE の予約申請の記録と合えば自動で紐付ける
const h = withPhp({ each: true });
const USER = "U" + "e".repeat(32);
const OTHER = "U" + "f".repeat(32);
const MENU = "menu-s00009A18E";

async function setup() {
  const c = await h.srv.as("staff-admin");
  await c.patch("/clinic", { tattooLiffId: "1234567890-AbCdEfGh" });
  return c;
}
async function tt(body: object, user = USER) {
  const res = await fetch(`${h.srv.base}/monshin/tattoo/api.php`, { method: "POST", headers: { "Content-Type": "application/json", Origin: h.srv.base }, body: JSON.stringify({ idToken: `test:${user}`, ...body }) });
  return { status: res.status, data: (await res.json()) as any };
}
const lineOf = async (c: any, id: string) => {
  const p = await c.get(`/patients/${id}`);
  return p.patient?.lineUserId ?? p.lineUserId;
};

describe("予約の変更・キャンセル（どの入口の予約も）", () => {
  it("紐付けがないと本人の確認を求め、カナ・生年月日・電話番号が合えば紐付けて院内で入れた予約も出す。取り消しは理由が必須で、予約は取り消しになる", async () => {
    const c = await setup();
    const p = await c.post("/patients", { name: "院内 花子", kana: "インナイ ハナコ", birthDate: "1988-08-08", phone: "09011112222", chartNo: "1201" });
    const day = addDays(nowInClinic().date, 10);
    const r1 = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 620) });
    const r2 = await c.post("/reservations", { patientId: p.id, laneId: "lane-1", menuIds: [MENU], startAt: toIso(day, 620), endAt: toIso(day, 650) });

    let v = await tt({ action: "visits" });
    expect(v.data).toMatchObject({ ok: true, linked: false, items: [] });
    // 合わない（電話が違う）・足りないは紐付けない
    expect((await tt({ action: "linkSelf", kana: "インナイ ハナコ", birthDate: "1988-08-08", phone: "09099999999", cardNo: "1201" })).data).toMatchObject({ ok: false, error: "notfound" });
    expect((await tt({ action: "linkSelf", kana: "", birthDate: "1988-08-08", phone: "09011112222", cardNo: "1201" })).status).toBe(409);
    expect(await lineOf(c, p.id)).toBeUndefined();
    await h.srv.php(`Db::i()->put('reservation', 'r-past1', ['id' => 'r-past1', 'patientId' => '${p.id}', 'laneId' => 'lane-main', 'menuIds' => ['${MENU}'], 'startAt' => '${toIso(addDays(nowInClinic().date, -30), 600)}', 'endAt' => '${toIso(addDays(nowInClinic().date, -30), 620)}', 'status' => 'booked', 'version' => 1, 'createdAt' => '2026-01-01T00:00:00.000Z', 'updatedAt' => '2026-01-01T00:00:00.000Z']); return true;`);
    // ご来院のある方は診察券番号も要る（院長 12/17・12/27）
    expect((await tt({ action: "linkSelf", kana: "インナイ ハナコ", birthDate: "1988-08-08", phone: "09011112222" })).data).toMatchObject({ ok: false, error: "needcard" });
    // 診察券番号が違えば紐付けない（院長 12/17：もう1段階の確かめ）
    expect((await tt({ action: "linkSelf", kana: "インナイ ハナコ", birthDate: "1988-08-08", phone: "09011112222", cardNo: "9999" })).data).toMatchObject({ ok: false, error: "notfound" });
    expect(await lineOf(c, p.id)).toBeUndefined();
    expect((await tt({ action: "linkSelf", kana: "ｲﾝﾅｲﾊﾅｺ", birthDate: "1988-08-08", phone: "090-1111-2222", cardNo: "００１２０１" })).data).toMatchObject({ ok: true, name: "院内 花子" });
    expect(await lineOf(c, p.id)).toBe(USER);
    // ほかの LINE からは、同じ人に紐付けられない
    expect((await tt({ action: "linkSelf", kana: "インナイ ハナコ", birthDate: "1988-08-08", phone: "09011112222", cardNo: "1201" }, OTHER)).data).toMatchObject({ ok: false, error: "other_line" });

    v = await tt({ action: "visits" });
    expect(v.data.linked).toBe(true);
    expect(v.data.items).toHaveLength(1);
    expect(v.data.items[0]).toMatchObject({ kind: "visit", date: day, time: "10:00", fee: "" });
    expect(v.data.items[0].ids.sort()).toEqual([r1.id, r2.id].sort());
    expect(v.data.items[0].name).toBeUndefined();
    // ほかの LINE には出ず、取り消せない
    expect((await tt({ action: "visits" }, OTHER)).data.items).toEqual([]);
    expect((await tt({ action: "cancelVisit", ids: v.data.items[0].ids, reason: "都合" }, OTHER)).status).toBe(409);
    // 理由なしは取り消せない
    expect((await tt({ action: "cancelVisit", ids: v.data.items[0].ids, reason: " " })).status).toBe(409);
    const done = await tt({ action: "cancelVisit", ids: v.data.items[0].ids, reason: "仕事の都合" });
    expect(done.data).toMatchObject({ ok: true, reason: "仕事の都合", fee: "" });
    expect(done.data.chatText).toContain("【キャンセルしました（予約ページから）】");
    expect(await h.srv.php(`return [Db::i()->get('reservation', '${r1.id}')['status'], Db::i()->get('reservation', '${r2.id}')['status']];`)).toEqual(["cancelled", "cancelled"]);
    expect((await tt({ action: "visits" })).data.items).toEqual([]);
  });

  it("?mine=1 のページは予約の確認だけの見出し。問診票の LIFF でも同じ確かめで紐付けられる", async () => {
    const c = await setup();
    const page = await (await fetch(`${h.srv.base}/monshin/tattoo/?mine=1`)).text();
    expect(page).toContain("<h1>ご予約の確認・変更・キャンセル</h1>");
    expect(page).toContain('data-mine="1"');
    expect(await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text()).not.toContain('data-mine="1"');
    const p = await c.post("/patients", { name: "問診 花子", kana: "モンシン ハナコ", birthDate: "1977-07-07", phone: "09044440000", chartNo: "1202" });
    const res = await fetch(`${h.srv.base}/monshin/liff/api.php`, { method: "POST", headers: { "Content-Type": "application/json", Origin: h.srv.base }, body: JSON.stringify({ idToken: `test:${USER}`, action: "link", kana: "モンシン ハナコ", birthDate: "1977-07-07", phone: "09044440000", cardNo: "1202" }) });
    expect(await res.json()).toMatchObject({ ok: true, name: "問診 花子" });
    expect(await lineOf(c, p.id)).toBe(USER);
  });

  it("取り消しは画面の1件（同じ患者・同じ日）ずつ。別の日の予約をまとめて送っても取り消さない（点検 12/11）", async () => {
    const c = await setup();
    const p = await c.post("/patients", { name: "二日 花子", kana: "フツカ ハナコ", birthDate: "1966-06-06", phone: "09055556666", chartNo: "1203" });
    const d1 = addDays(nowInClinic().date, 8);
    const d2 = addDays(nowInClinic().date, 9);
    await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(d1, 600), endAt: toIso(d1, 620) });
    await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(d2, 600), endAt: toIso(d2, 620) });
    expect((await tt({ action: "linkSelf", kana: "フツカ ハナコ", birthDate: "1966-06-06", phone: "09055556666", cardNo: "1203" })).data.ok).toBe(true);
    const v = (await tt({ action: "visits" })).data.items;
    expect(v).toHaveLength(2);
    expect((await tt({ action: "cancelVisit", ids: [...v[0].ids, ...v[1].ids], reason: "都合" })).status).toBe(409);
    expect((await tt({ action: "visits" })).data.items).toHaveLength(2);
  });

  it("LINE が紐付いた患者は、予約ページで氏名などを入力済みにする（本人の LINE にだけ返す。院長 12/11）", async () => {
    const c = await setup();
    await c.post("/patients", { name: "入力 花子", kana: "ニュウリョク ハナコ", birthDate: "1981-01-01", phone: "09077778888", email: "h@example.jp", chartNo: "1204" });
    expect((await tt({ action: "profiles" })).data.items).toEqual([]);
    expect((await tt({ action: "linkSelf", kana: "ニュウリョク ハナコ", birthDate: "1981-01-01", phone: "09077778888", cardNo: "1204" })).data.ok).toBe(true);
    expect((await tt({ action: "profiles" })).data.items).toEqual([{ name: "入力 花子", kana: "ニュウリョク ハナコ", birthDate: "1981-01-01", phone: "09077778888", email: "h@example.jp", patientSex: "" }]);
    expect((await tt({ action: "profiles" }, OTHER)).data.items).toEqual([]);
  });

  it("Web 予約で入れたメールアドレスは、患者情報が空のときだけ保存する（次から入力済み。院長 12/11）", async () => {
    const c = await h.srv.as("staff-admin");
    const a = await c.post("/patients", { name: "空欄 花子", kana: "クウラン ハナコ", birthDate: "1982-02-02", phone: "09011110000" });
    const b = await c.post("/patients", { name: "既存 花子", kana: "キソン ハナコ", birthDate: "1983-03-03", phone: "09011110001", email: "old@example.jp" });
    const out = await h.srv.php(`
      $by = ['id' => 't', 'name' => 't'];
      Store::bookingEnsurePatient(['name' => '空欄 花子', 'kana' => 'クウラン ハナコ', 'birthDate' => '1982-02-02', 'phone' => '09011110000', 'email' => 'new@example.jp'], $by);
      Store::bookingEnsurePatient(['name' => '既存 花子', 'kana' => 'キソン ハナコ', 'birthDate' => '1983-03-03', 'phone' => '09011110001', 'email' => 'other@example.jp'], $by);
      return [Db::i()->get('patient', '${a.id}')['email'] ?? null, Db::i()->get('patient', '${b.id}')['email'] ?? null];`);
    expect(out).toEqual(["new@example.jp", "old@example.jp"]);
  });

  it("診察券番号がまだない方は、本人の画面では紐付けず LINE のトークへ（院長 12/17）。照らすのはデジカルの患者番号（診察券に印字）、ない方だけ院の番号", async () => {
    const c = await setup();
    const a = await c.post("/patients", { name: "番号 なし", kana: "バンゴウ ナシ", birthDate: "1990-09-09", phone: "09012340000" });
    await h.srv.php(`Db::i()->put('reservation', 'r-past2', ['id' => 'r-past2', 'patientId' => '${a.id}', 'laneId' => 'lane-main', 'menuIds' => ['${MENU}'], 'startAt' => '${toIso(addDays(nowInClinic().date, -30), 600)}', 'endAt' => '${toIso(addDays(nowInClinic().date, -30), 620)}', 'status' => 'booked', 'version' => 1, 'createdAt' => '2026-01-01T00:00:00.000Z', 'updatedAt' => '2026-01-01T00:00:00.000Z']); return true;`);
    expect((await tt({ action: "linkSelf", kana: "バンゴウ ナシ", birthDate: "1990-09-09", phone: "09012340000", cardNo: "1" })).data).toMatchObject({ ok: false, error: "nocard" });
    expect(await lineOf(c, a.id)).toBeUndefined();
    await h.srv.php(`$p = Db::i()->get('patient', '${a.id}'); Db::i()->put('patient', '${a.id}', [...$p, 'm3ChartNo' => '00777']); return true;`);
    // デジカルの番号があれば、院の番号（食い違っているもの）では通さない
    await h.srv.php(`$p = Db::i()->get('patient', '${a.id}'); Db::i()->put('patient', '${a.id}', [...$p, 'chartNo' => '555']); return true;`);
    expect((await tt({ action: "linkSelf", kana: "バンゴウ ナシ", birthDate: "1990-09-09", phone: "09012340000", cardNo: "555" })).data).toMatchObject({ ok: false, error: "notfound" });
    expect((await tt({ action: "linkSelf", kana: "バンゴウ ナシ", birthDate: "1990-09-09", phone: "09012340000", cardNo: "777" })).data.ok).toBe(true);
  });

  it("キャンセル料がかかる期間は、料金への同意のチェックがないと取り消し・日時の変更ができない（院長 12/23）", async () => {
    const c = await setup();
    const p = await c.post("/patients", { name: "料金 花子", kana: "リョウキン ハナコ", birthDate: "1979-09-09", phone: "09045454545", chartNo: "4545" });
    const day = addDays(nowInClinic().date, 1);
    await h.srv.php(`Db::i()->put('reservation', 'r-fee1', ['id' => 'r-fee1', 'patientId' => '${p.id}', 'laneId' => 'lane-main', 'menuIds' => ['${MENU}'], 'startAt' => '${toIso(day, 1000)}', 'endAt' => '${toIso(day, 1020)}', 'status' => 'booked', 'version' => 1, 'createdAt' => '2026-01-01T00:00:00.000Z', 'updatedAt' => '2026-01-01T00:00:00.000Z']); return true;`);
    expect((await tt({ action: "linkSelf", kana: "リョウキン ハナコ", birthDate: "1979-09-09", phone: "09045454545", cardNo: "4545" })).data.ok).toBe(true);
    const it = (await tt({ action: "visits" })).data.items[0];
    expect(it.fee).not.toBe("");
    const no = await tt({ action: "cancelVisit", ids: it.ids, reason: "都合" });
    expect(no.status).toBe(409);
    expect(no.data.error).toBe("fee_agree");
    expect(await h.srv.php(`return Db::i()->get('reservation', 'r-fee1')['status'];`)).toBe("booked");
    expect((await tt({ action: "moveVisit", ids: it.ids, date: addDays(day, 1), time: "10:00" })).data.error).toBe("fee_agree");
    // 同じ日の中で時間だけ変えるときは料金がかからないので、同意のチェックは要らない（院長 12/26。この試験では空きがないので時刻の誤りになる）
    expect((await tt({ action: "moveVisit", ids: it.ids, date: day, time: "10:00" })).data.error).toBe("slot_taken");
    const ok = await tt({ action: "cancelVisit", ids: it.ids, reason: "都合", agreeFee: true });
    expect(ok.data.ok).toBe(true);
    expect(await h.srv.php(`return Db::i()->get('reservation', 'r-fee1')['status'];`)).toBe("cancelled");
  });

  it("まだご来院のない初めての方は、診察券番号なしでカナ・生年月日・電話番号だけで確認できる（院長 12/27）", async () => {
    const c = await setup();
    const a = await c.post("/patients", { name: "初回 花子", kana: "ショカイ ハナコ", birthDate: "1995-05-05", phone: "09056565656", chartNo: "5656" });
    const day = addDays(nowInClinic().date, 10);
    await c.post("/reservations", { patientId: a.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 620) });
    // 番号を入れて間違っていれば断る。空欄なら通す
    expect((await tt({ action: "linkSelf", kana: "ショカイ ハナコ", birthDate: "1995-05-05", phone: "09056565656", cardNo: "1111" })).data).toMatchObject({ ok: false, error: "notfound" });
    expect((await tt({ action: "linkSelf", kana: "ショカイ ハナコ", birthDate: "1995-05-05", phone: "09056565656" })).data).toMatchObject({ ok: true, name: "初回 花子" });
    expect((await tt({ action: "visits" })).data.items).toHaveLength(1);
  });

  it("家族で1つの LINE のときは、どなたの予約かを出す", async () => {
    const c = await setup();
    const day = addDays(nowInClinic().date, 12);
    for (const [name, kana, birth, phone, min] of [["家族 一郎", "カゾク イチロウ", "1970-01-01", "09033330001", 600], ["家族 二郎", "カゾク ジロウ", "2000-02-02", "09033330002", 700]] as const) {
      const p = await c.post("/patients", { name, kana, birthDate: birth, phone, chartNo: phone.slice(-4) });
      await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, min), endAt: toIso(day, min + 20) });
      expect((await tt({ action: "linkSelf", kana, birthDate: birth, phone, cardNo: phone.slice(-4) })).data.ok).toBe(true);
    }
    const v = await tt({ action: "visits" });
    expect(v.data.items.map((x: any) => x.name)).toEqual(["家族 一郎", "家族 二郎"]);
  });

  it("申請IDのない予約でも、LINE の予約申請の記録と生年月日＋氏名・カナ・電話が合えば自動で紐付ける（合う LINE が1つのときだけ）", async () => {
    const c = await setup();
    const a = await c.post("/patients", { name: "申請 花子", kana: "シンセイ ハナコ", birthDate: "1992-03-04", phone: "09055550000" });
    const b = await c.post("/patients", { name: "申請 次郎", kana: "シンセイ ジロウ", birthDate: "1993-03-04" });
    const dir = path.join(h.srv.dir, "intake");
    mkdirSync(dir, { recursive: true });
    const put = (rid: string, uid: string, intake: object) => writeFileSync(path.join(dir, `${rid}.json`), JSON.stringify({ requestId: rid, type: "reservation_intake", source: { userId: uid }, intake }));
    put("R20261101100000AB12CD01", USER, { name: "別名", kana: "ベツ", birthDate: "1992-03-04", phone: "090-5555-0000" });
    // 次郎は生年月日の同じ申請が2つの LINE にあるので決めない
    put("R20261101100000AB12CD02", "U" + "1".repeat(32), { name: "申請 次郎", birthDate: "1993-03-04" });
    put("R20261101100000AB12CD03", "U" + "2".repeat(32), { kana: "シンセイジロウ", birthDate: "1993-03-04" });
    expect((await c.post("/admin/reminders/link-lines", {})).linked).toBe(1);
    expect(await lineOf(c, a.id)).toBe(USER);
    expect(await lineOf(c, b.id)).toBeUndefined();
  });
});

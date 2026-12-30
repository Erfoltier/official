/* eslint-disable @typescript-eslint/no-explicit-any -- テストでは API の応答（JSON）の中身をそのまま調べる */
import { describe, expect, it } from "vitest";
import { addDays, nowInClinic, toIso } from "@/lib/domain/time";
import { withPhp } from "./php/server";

// デジカル（M3）の受付画面への予約の写し（docs/M3-SYNC.md、院長 11/21）
const h = withPhp({ each: true });
const MENU = "menu-s00009A18E";
const integration = (method: string, p: string, body?: unknown) =>
  h.srv.client().raw(method, `/api/v1/integration/m3-sync${p}`, body, { Authorization: `Bearer ${h.srv.integrationToken}` });
const queue = async () => (await integration("GET", "")).data as any;
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

async function setup() {
  const c = await h.srv.as("staff-admin");
  const day = addDays(nowInClinic().date, 3);
  const book = async (patientId: string, min: number, memo?: string) =>
    c.post("/reservations", { patientId, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, min), endAt: toIso(day, min + 30), ...(memo && { memo }) });
  return { c, day, book };
}

describe("デジカルへの予約の写し", () => {
  it("連携トークンがなければ読めない。始める前は何も写さない。始めた時刻は変わらない", async () => {
    expect((await h.srv.client().raw("GET", "/api/v1/integration/m3-sync")).status).toBe(401);
    expect(await queue()).toEqual({ startAt: null, items: [], review: [] });
    const s1 = (await integration("POST", "/start")).data as any;
    await sleep(5);
    const s2 = (await integration("POST", "/start")).data as any;
    expect(s2.startAt).toBe(s1.startAt);
  });

  it("写し始めた後に作られた予約だけを写す（今ある予約には触らない）。中身・カルテ番号を渡す", async () => {
    const { c, day, book } = await setup();
    const old = await c.post("/patients", { name: "前から 花子", kana: "マエカラ ハナコ" });
    await book(old.id, 600);
    await sleep(5);
    await integration("POST", "/start");
    await sleep(5);
    const p = await c.post("/patients", { name: "新規 太郎", kana: "シンキ タロウ", sex: "male", birthDate: "1990-04-01", m3ChartNo: "76758" });
    const r = await book(p.id, 630, "同伴で受診します");
    const q = await queue();
    expect(q.items).toHaveLength(1);
    const it0 = q.items[0];
    expect(it0.action).toBe("create");
    expect(it0.reservation).toMatchObject({ id: r.id, date: day, time: "1030", minutes: 30, memo: "同伴で受診します", preexisting: false, status: "booked" });
    expect(it0.reservation.menus[0].id).toBe(MENU);
    expect(it0.reservation.lane.id).toBe("lane-main");
    expect(it0.patient).toMatchObject({ id: p.id, m3ChartNo: "76758", kana: "シンキ タロウ", sex: "male", birthDate: "1990-04-01" });
    expect(it0.previous).toBeNull();
  });

  it("写した結果を記録すると一覧から消え、中身が変わったら写し直す。中身に関係ない更新では写し直さない", async () => {
    const { c, book } = await setup();
    await integration("POST", "/start");
    await sleep(5);
    const p = await c.post("/patients", { name: "写し 一郎", m3ChartNo: "1234" });
    const r = await book(p.id, 600);
    const it0 = (await queue()).items[0];
    // 写している間に変わっていたら断る
    const bad = await integration("POST", `/reservations/${r.id}`, { result: "synced", fingerprint: "0".repeat(20) });
    expect(bad.status).toBe(409);
    const ok = await integration("POST", `/reservations/${r.id}`, {
      result: "synced",
      fingerprint: it0.reservation.fingerprint,
      digikar: { patientNo: "1234", date: it0.reservation.date, time: "1000", memoLine: "1000シミ初診" },
    });
    expect(ok.status).toBe(200);
    expect(ok.data).toMatchObject({ state: "synced", written: "synced", digikar: { patientNo: "1234", time: "1000" } });
    expect((await queue()).items).toEqual([]);
    // 予約申請IDだけを付けても写し直さない
    const r2 = await c.patch(`/reservations/${r.id}`, { version: r.version, requestId: "R20261005ABC" });
    expect((await queue()).items).toEqual([]);
    // メモが変われば写し直す（前に写した内容も渡す）
    const r3 = await c.patch(`/reservations/${r.id}`, { version: r2.version, memo: "局麻で" });
    const up = (await queue()).items;
    expect(up.map((x: any) => x.action)).toEqual(["update"]);
    expect(up[0].previous.digikar.memoLine).toBe("1000シミ初診");
    await integration("POST", `/reservations/${r.id}`, { result: "synced", fingerprint: up[0].reservation.fingerprint });
    expect((await queue()).items).toEqual([]);
    // 取り消したら取消を写す → 予約に戻したら戻す
    const r4 = await c.patch(`/reservations/${r.id}`, { version: r3.version, status: "cancelled" });
    const cx = (await queue()).items;
    expect(cx.map((x: any) => x.action)).toEqual(["cancel"]);
    // 取消でない結果は受け付けない
    expect((await integration("POST", `/reservations/${r.id}`, { result: "synced", fingerprint: cx[0].reservation.fingerprint })).status).toBe(400);
    expect((await integration("POST", `/reservations/${r.id}`, { result: "cancelled", fingerprint: cx[0].reservation.fingerprint })).status).toBe(200);
    expect((await queue()).items).toEqual([]);
    await c.patch(`/reservations/${r.id}`, { version: r4.version, status: "booked" });
    expect((await queue()).items.map((x: any) => x.action)).toEqual(["restore"]);
  });

  it("写し始める前からある予約を動かしたら、動かす前の場所つきで変更を写す。元に戻せば写さない。動かして取り消したら前の場所で取消（院長 12/23）", async () => {
    const { c, day, book } = await setup();
    const p = await c.post("/patients", { name: "前から 動子", kana: "マエカラ ウゴコ", m3ChartNo: "777" });
    let r = await book(p.id, 600);
    const q = await c.post("/patients", { name: "前から 二件", kana: "マエカラ ニケン", m3ChartNo: "778" });
    let two = await book(q.id, 700);
    await book(q.id, 760);
    await sleep(5);
    await integration("POST", "/start");
    await sleep(5);
    const move = async (x: any, d: string, min: number) => c.patch(`/reservations/${x.id}`, { version: x.version, startAt: toIso(d, min), endAt: toIso(d, min + 30) });
    const item = async (id: string) => (await queue()).items.find((x: any) => x.reservation.id === id);
    // メモだけの変更では写さない
    r = await c.patch(`/reservations/${r.id}`, { version: r.version, memo: "メモ" });
    expect(await item(r.id)).toBeUndefined();
    r = await move(r, day, 660);
    r = await move(r, addDays(day, 1), 690);
    expect(await item(r.id)).toMatchObject({ action: "update", reservation: { preexisting: true, time: "1130" }, place: { memo: "keep", from: { patientNo: "777", date: day, time: "1000" }, fromStays: false } });
    r = await move(r, day, 600);
    expect(await item(r.id)).toBeUndefined();
    r = await move(r, day, 660);
    const it1 = await item(r.id);
    await integration("POST", `/reservations/${r.id}`, { result: "synced", fingerprint: it1.reservation.fingerprint, digikar: { patientNo: "777", date: day, time: "1100" } });
    expect(await item(r.id)).toBeUndefined();
    // 写した後にまた動かしたら、写した場所から。スタッフの受付メモを残す印も続く
    r = await move(r, day, 720);
    expect(await item(r.id)).toMatchObject({ action: "update", place: { memo: "keep", hint: "1100", from: null } });
    // 同じ日にほかの予約が残るなら、元の1件は動かさず（fromStays）、残る予約が引き継ぐ（受付メモは作り直す）
    two = await move(two, addDays(day, 1), 700);
    expect(await item(two.id)).toMatchObject({ action: "update", leader: true, place: { memo: "write", from: { date: day, time: "1140" }, fromStays: true } });
    expect((await queue()).items.find((x: any) => x.reservation.time === "1240")).toMatchObject({ action: "update", leader: true, place: { hint: "1140", memo: "write", from: null } });
    // 写す前に取り消したら、ほかの予約が残る元の日の1件は取り消さない
    two = await c.patch(`/reservations/${two.id}`, { version: two.version, status: "cancelled" });
    expect(await item(two.id)).toMatchObject({ action: "cancel", cancel: { place: { date: day, time: "1140" }, stays: true } });
  });

  it("写し始める前からある予約も、始めた後に取り消されたら取消を写す（院長 11/21）。始める前の取消は写さない", async () => {
    const { c, book } = await setup();
    const p = await c.post("/patients", { name: "手入力 さん", m3ChartNo: "555" });
    const a = await book(p.id, 600);
    const b = await book(p.id, 700);
    await c.patch(`/reservations/${b.id}`, { version: b.version, status: "cancelled" });
    await sleep(5);
    await integration("POST", "/start");
    await sleep(5);
    expect((await queue()).items).toEqual([]);
    await c.patch(`/reservations/${a.id}`, { version: a.version, status: "cancelled" });
    const items = (await queue()).items;
    expect(items).toHaveLength(1);
    expect(items[0]).toMatchObject({ action: "cancel", reservation: { id: a.id, preexisting: true, time: "1000" }, patient: { m3ChartNo: "555" } });
  });

  it("要確認にすると一覧から外れて要確認に並ぶ。理由は必須。予約が直されたら写し直す", async () => {
    const { c, book } = await setup();
    await integration("POST", "/start");
    await sleep(5);
    const p = await c.post("/patients", { name: "番号 なし" });
    const r = await book(p.id, 600);
    const fp = (await queue()).items[0].reservation.fingerprint;
    expect((await integration("POST", `/reservations/${r.id}`, { result: "review", fingerprint: fp })).status).toBe(400);
    expect((await integration("POST", `/reservations/${r.id}`, { result: "review", fingerprint: fp, reason: "カルテ番号がなく、同じ名前の候補が2人" })).status).toBe(200);
    const q = await queue();
    expect(q.items).toEqual([]);
    expect(q.review).toHaveLength(1);
    expect(q.review[0]).toMatchObject({ action: "review", previous: { reason: "カルテ番号がなく、同じ名前の候補が2人" } });
    await c.patch(`/reservations/${r.id}`, { version: r.version, memo: "直した" });
    const q2 = await queue();
    expect(q2.items.map((x: any) => x.action)).toEqual(["create"]);
    expect(q2.review).toEqual([]);
  });

  it("予約不可の枠は写さない。from より前の日は出さない", async () => {
    const { c, day, book } = await setup();
    await integration("POST", "/start");
    await sleep(5);
    const blk = await c.post("/patients", { name: "予約不可" });
    await book(blk.id, 600);
    const p = await c.post("/patients", { name: "ふつう さん" });
    await book(p.id, 700);
    expect((await queue()).items).toHaveLength(1);
    expect(((await integration("GET", `?from=${addDays(day, 1)}`)).data as any).items).toEqual([]);
  });
});

// ---- Chrome 拡張機能がスタッフのログインで使う口（院長 11/21：拡張機能にする、要約は LANE RESERVE のサーバーで Claude に） ----

/** Claude の API の代わり（受け取った中身を覚え、決めた1行を返す） */
async function fakeClaude(reply: (text: string) => string, usage: () => { input_tokens: number; output_tokens: number } = () => ({ input_tokens: 10, output_tokens: 5 })) {
  const { createServer } = await import("node:http");
  const bodies: any[] = [];
  const srv = createServer((req, res) => {
    let b = "";
    req.on("data", (d) => (b += d));
    req.on("end", () => {
      bodies.push({ url: req.url, body: JSON.parse(b || "{}"), headers: req.headers });
      res.writeHead(200, { "content-type": "application/json", "request-id": "req_test" });
      res.end(
        JSON.stringify({
          id: "msg_test",
          type: "message",
          role: "assistant",
          model: "claude-opus-5-5",
          content: [{ type: "text", text: reply(JSON.stringify(JSON.parse(b || "{}").messages)) }],
          stop_reason: "end_turn",
          stop_sequence: null,
          usage: usage(),
        }),
      );
    });
  });
  await new Promise<void>((r) => srv.listen(0, "127.0.0.1", () => r()));
  const port = (srv.address() as { port: number }).port;
  // 設定ファイルの最後に Claude の行き先を足す（リクエストごとに読み直される）
  const { readFileSync, writeFileSync } = await import("node:fs");
  const conf = readFileSync(h.srv.config, "utf8");
  writeFileSync(h.srv.config, conf.replace(/\]\;\s*$/, `, 'm3_claude_base_url' => 'http://127.0.0.1:${port}'];\n`));
  return { bodies, close: () => new Promise((r) => srv.close(r)) };
}

const KEY = "sk-ant-test-" + "a".repeat(40);

describe("デジカルへの写し：拡張機能の口", () => {
  it("写す札は1台だけが持てる。持ち主は延長でき、返すか期限が切れたら別のパソコンが取れる", async () => {
    const c = await h.srv.as("staff-admin");
    expect(await c.post("/m3-sync/lock", { clientId: "pc-aaaaaaaa", label: "受付PC", version: "0.4.3" })).toMatchObject({ ok: true, holder: "受付PC" });
    expect(await c.post("/m3-sync/lock", { clientId: "pc-bbbbbbbb", label: "診察室PC", version: "0.4.3" })).toMatchObject({ ok: false, holder: "受付PC" });
    expect(await c.post("/m3-sync/lock", { clientId: "pc-aaaaaaaa", label: "受付PC", version: "0.4.3" })).toMatchObject({ ok: true });
    expect((await c.get("/m3-sync/status")).lock).toMatchObject({ holder: "受付PC" });
    await c.post("/m3-sync/unlock", { clientId: "pc-aaaaaaaa" });
    expect(await c.post("/m3-sync/lock", { clientId: "pc-bbbbbbbb", label: "診察室PC", version: "0.4.3" })).toMatchObject({ ok: true, holder: "診察室PC" });
    expect((await c.get("/m3-sync/status")).last).toMatchObject({ holder: "診察室PC", version: "0.4.3" });
    // 古い拡張機能（版を送らない・0.4.3 より前）には写させない（12/23）
    await expect(c.post("/m3-sync/lock", { clientId: "pc-bbbbbbbb", label: "診察室PC" })).rejects.toThrow(/拡張機能が古い/);
    await expect(c.post("/m3-sync/lock", { clientId: "pc-bbbbbbbb", version: "0.4.2" })).rejects.toThrow(/拡張機能が古い/);
    expect(await c.post("/m3-sync/lock", { clientId: "pc-bbbbbbbb", version: "0.10.0" })).toMatchObject({ ok: true });
    // ログインしていなければ使えない
    expect([401, 403]).toContain((await h.srv.client().raw("POST", "/api/v1/m3-sync/lock", { clientId: "pc-cccccccc" })).status);
  });

  it("Claude の利用キーは院長だけが入れられ、画面には「設定済み」しか返さない", async () => {
    const c = await h.srv.as("staff-admin");
    expect((await c.get("/m3-sync/settings")).hasKey).toBe(false);
    await expect(c.put("/m3-sync/settings", { apiKey: "abc" })).rejects.toThrow(/sk-ant-/);
    const s = await c.put("/m3-sync/settings", { apiKey: KEY });
    expect(s).toMatchObject({ hasKey: true, model: "claude-opus-5-5" });
    expect(JSON.stringify(s)).not.toContain(KEY);
    expect(JSON.stringify(await c.get("/m3-sync/status"))).not.toContain(KEY);
    // 保存したデータにもそのままは残らない（暗号化）
    expect(h.srv.rawData().includes(Buffer.from(KEY))).toBe(false);
  });

  it("受付メモの1行を Claude に作らせる。氏名・電話は送らず、同じ中身なら作り直さない。先頭が時刻でなければ断る", async () => {
    const c = await h.srv.as("staff-admin");
    let reply = "1030トラネピンク3/5　局麻で　山田さん同伴";
    const fake = await fakeClaude(() => reply);
    try {
      await c.post("/m3-sync/start", {});
      await sleep(5);
      const day = addDays(nowInClinic().date, 3);
      const p = await c.post("/patients", { name: "要約 花子", kana: "ヨウヤク ハナコ", phone: "09011112222", m3ChartNo: "4321" });
      const r = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 630), endAt: toIso(day, 660), memo: "トラネピンク5回コースの3回目。注射の麻酔希望。山田さんと一緒に来ます" });
      // キーがなければ作れない
      await expect(c.post(`/m3-sync/reservations/${r.id}/memo`, {})).rejects.toThrow(/利用キー/);
      await c.put("/m3-sync/settings", { apiKey: KEY });
      const m = await c.post(`/m3-sync/reservations/${r.id}/memo`, {});
      expect(m).toMatchObject({ memoLine: "1030トラネピンク3/5　局麻で　山田さん同伴", cached: false });
      expect(fake.bodies).toHaveLength(1);
      const sent = JSON.stringify(fake.bodies[0].body);
      expect(sent).toContain("時刻：1030");
      expect(sent).toContain("注射の麻酔希望");
      expect(sent).not.toContain("要約 花子");
      expect(sent).not.toContain("09011112222");
      expect(fake.bodies[0].body.model).toBe("claude-opus-5-5");
      expect(String(fake.bodies[0].headers.authorization ?? fake.bodies[0].headers["x-api-key"])).toContain(KEY);
      expect(String(fake.bodies[0].headers["anthropic-beta"])).toContain("server-side-fallback-2026-07-01");
      expect(fake.bodies[0].body.fallbacks).toBe("default");
      // 同じ中身なら Claude を呼ばない
      expect((await c.post(`/m3-sync/reservations/${r.id}/memo`, {})).cached).toBe(true);
      expect(fake.bodies).toHaveLength(1);
      // 中身が変わり、Claude の答えの先頭が時刻でなければ断る（要確認にする）
      await c.patch(`/reservations/${r.id}`, { version: r.version, memo: "変更" });
      reply = "トラネピンク再診";
      await expect(c.post(`/m3-sync/reservations/${r.id}/memo`, {})).rejects.toThrow(/時刻/);
    } finally {
      await fake.close();
    }
  });

  it("スタッフのログインで一覧を読み、結果を記録できる（記録上は「（デジカル写し）」）", async () => {
    const c = await h.srv.as("staff-admin");
    await c.post("/m3-sync/start", {});
    await sleep(5);
    const day = addDays(nowInClinic().date, 3);
    const p = await c.post("/patients", { name: "拡張 一郎", m3ChartNo: "777" });
    const r = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 630) });
    const q = await c.get("/m3-sync");
    expect(q.items.map((x: any) => x.reservation.id)).toEqual([r.id]);
    const rec = await c.post(`/m3-sync/reservations/${r.id}`, { result: "synced", fingerprint: q.items[0].reservation.fingerprint, digikar: { patientNo: "777", date: day, time: "1000", memoLine: "1000シミ初診" } });
    expect(rec.state).toBe("synced");
    expect((await c.get("/m3-sync")).items).toEqual([]);
  });
});

describe("デジカルへの写し：試運転", () => {
  it("試運転の間は決めた患者番号の予約だけを写す。試運転を終えると、写し始めがその時刻になり、試運転中の予約は写さない", async () => {
    const c = await h.srv.as("staff-admin");
    const day = addDays(nowInClinic().date, 3);
    const book = (patientId: string, min: number) => c.post("/reservations", { patientId, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, min), endAt: toIso(day, min + 30) });
    await expect(c.put("/m3-sync/settings", { trialChartNos: "2,abc" })).rejects.toThrow(/数字/);
    expect((await c.put("/m3-sync/settings", { trialChartNos: "2" })).trialChartNos).toEqual(["2"]);
    await c.post("/m3-sync/start", {});
    await sleep(5);
    const practice = await c.post("/patients", { name: "レンシュウ ハナコ", m3ChartNo: "2" });
    const real = await c.post("/patients", { name: "本物 さん", m3ChartNo: "5000" });
    const a = await book(practice.id, 600);
    await book(real.id, 630);
    const q = await c.get("/m3-sync");
    expect(q.trial).toEqual(["2"]);
    expect(q.items.map((x: any) => x.reservation.id)).toEqual([a.id]);
    // 本番にする（試運転の患者を空に）→ 写し始めが今になり、試運転中に入った本物の予約は写さない
    const before = (await c.get("/m3-sync/status")).startAt;
    await sleep(5);
    expect((await c.put("/m3-sync/settings", { trialChartNos: "" })).trialChartNos).toEqual([]);
    const after = (await c.get("/m3-sync/status")).startAt;
    expect(after > before).toBe(true);
    expect((await c.get("/m3-sync")).items).toEqual([]);
    await sleep(5);
    const b = await book(real.id, 700);
    // 前からある予約の日に新しい予約が入ったので、デジカルの1件の受付メモを2件分にまとめ直す（先頭の予約が写す）
    expect((await c.get("/m3-sync")).items.map((x: any) => [x.reservation.id === b.id, x.action, x.leader])).toEqual([[false, "update", true], [true, "create", false]]);
  });
});

describe("デジカルへの写し：試運転（カルテ番号のない患者）", () => {
  it("試運転に LANE RESERVE の患者ID（p-）を入れると、カルテ番号のない完全初診の患者の予約も写す一覧に出る（患者の情報つき）", async () => {
    const c = await h.srv.as("staff-admin");
    const day = addDays(nowInClinic().date, 3);
    const p = await c.post("/patients", { name: "初診 花子", kana: "ショシン ハナコ", sex: "female", birthDate: "1990-04-01", phone: "090-1111-2222" });
    const other = await c.post("/patients", { name: "別の 人", kana: "ベツノ ヒト" });
    expect((await c.put("/m3-sync/settings", { trialChartNos: `2,${p.id}` })).trialChartNos).toEqual(["2", p.id]);
    await c.post("/m3-sync/start", {});
    await sleep(5);
    const r = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 630) });
    await c.post("/reservations", { patientId: other.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 700), endAt: toIso(day, 730) });
    const q = await c.get("/m3-sync");
    expect(q.items.map((x: any) => x.reservation.id)).toEqual([r.id]);
    expect(q.items[0].patient).toMatchObject({ id: p.id, name: "初診 花子", kana: "ショシン ハナコ", sex: "female", birthDate: "1990-04-01" });
    expect(q.items[0].patient.m3ChartNo).toBeUndefined();
    // 番号を書き戻す（拡張機能がスタッフとして PATCH する）
    const cur = (await c.get(`/patients/${p.id}`)).patient;
    const u = (await c.patch(`/patients/${p.id}`, { version: cur.version, m3ChartNo: "76760" })).patient;
    expect(u.m3ChartNo).toBe("76760");
  });

  it("患者情報が足りない要確認は、患者に性別・生年月日（またはM3カルテ番号）を入れると押さなくても写し直す。片方だけなら要確認のまま（院長 12/04）", async () => {
    const { c, book } = await setup();
    await integration("POST", "/start");
    await sleep(5);
    const reason = "カルテ番号がなく、デジカルに新規患者登録するための 性別（男性か女性）・生年月日 が LANE RESERVE にありません";
    const toReview = async (id: string) => {
      const it0 = (await queue()).items.find((x: any) => x.reservation.id === id);
      expect(it0.action).toBe("create");
      await integration("POST", `/reservations/${id}`, { result: "review", fingerprint: it0.reservation.fingerprint, reason });
      const q = await queue();
      expect(q.items.find((x: any) => x.reservation.id === id)).toBeUndefined();
      expect(q.review.find((x: any) => x.reservation.id === id).previous).toMatchObject({ needsPatient: true });
    };
    const patch = async (id: string, body: any) => c.patch(`/patients/${id}`, { version: (await c.get(`/patients/${id}`)).patient.version, ...body });
    const where = async (id: string) => {
      const q = await queue();
      return q.items.find((x: any) => x.reservation.id === id)?.action ?? (q.review.some((x: any) => x.reservation.id === id) ? "review" : null);
    };
    // 性別・生年月日を入れる（片方だけなら要確認のまま）
    const p1 = await c.post("/patients", { name: "情報 花子", kana: "ジョウホウ ハナコ" });
    const r1 = await book(p1.id, 600);
    await toReview(r1.id);
    await patch(p1.id, { sex: "female" });
    expect(await where(r1.id)).toBe("review");
    await patch(p1.id, { birthDate: "1990-04-01" });
    expect(await where(r1.id)).toBe("create");
    // M3カルテ番号を入れる
    const p2 = await c.post("/patients", { name: "番号 太郎", kana: "バンゴウ タロウ" });
    const r2 = await book(p2.id, 700);
    await toReview(r2.id);
    await patch(p2.id, { m3ChartNo: "76999" });
    expect(await where(r2.id)).toBe("create");
    // ほかの理由の要確認は、患者がそろっていても要確認のまま
    const p3 = await c.post("/patients", { name: "別理由 一郎", kana: "ベツリユウ イチロウ", sex: "male", birthDate: "1980-01-01", m3ChartNo: "76998" });
    const r3 = await book(p3.id, 800);
    const it3 = (await queue()).items.find((x: any) => x.reservation.id === r3.id);
    await integration("POST", `/reservations/${r3.id}`, { result: "review", fingerprint: it3.reservation.fingerprint, reason: "テスト" });
    expect(await where(r3.id)).toBe("review");
  });
});

describe("デジカルへの写し：Claude の使いすぎの歯止め（院長 11/21）", () => {
  async function prepared(c: any) {
    await c.post("/m3-sync/start", {});
    await sleep(5);
    await c.put("/m3-sync/settings", { apiKey: KEY });
    const day = addDays(nowInClinic().date, 3);
    const p = await c.post("/patients", { name: "歯止め 花子", m3ChartNo: "9001" });
    return c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 630), memo: "1" });
  }

  it("月の上限に達していたら Claude を呼ばずに止める", async () => {
    const c = await h.srv.as("staff-admin");
    const fake = await fakeClaude(() => "1000シミ初診");
    try {
      const r = await prepared(c);
      expect((await c.put("/m3-sync/settings", { capYen: 0 })).capYen).toBe(0);
      await expect(c.post(`/m3-sync/reservations/${r.id}/memo`, {})).rejects.toThrow(/上限/);
      expect(fake.bodies).toHaveLength(0);
      expect((await c.get("/m3-sync/status")).claude.usage.paused).toBe(true);
    } finally {
      await fake.close();
    }
  });

  it("使ったトークンから円を見積もって足し、1,000円をまたいだら警告を残す。上限を超えたら次から止める", async () => {
    const c = await h.srv.as("staff-admin");
    // 出力 40万トークン＝ 0.4 × 20ドル × 155円 ＝ 1,240円（作りの値）
    const fake = await fakeClaude(() => "1000シミ初診", () => ({ input_tokens: 1000, output_tokens: 400000 }));
    try {
      const r = await prepared(c);
      await c.put("/m3-sync/settings", { capYen: 1200 });
      const m = await c.post(`/m3-sync/reservations/${r.id}/memo`, {});
      expect(m.usage.calls).toBe(1);
      expect(m.usage.yen).toBeGreaterThan(1200);
      expect(m.usage.warnings.map((w: any) => w.yen)).toEqual([1000]);
      expect(m.usage.paused).toBe(true);
      // 次の予約の中身では呼ばない
      const cur = (await c.get(`/day?date=${r.startAt.slice(0, 10)}`)).reservations.find((x: any) => x.id === r.id);
      await c.patch(`/reservations/${r.id}`, { version: cur.version, memo: "2" });
      await expect(c.post(`/m3-sync/reservations/${r.id}/memo`, {})).rejects.toThrow(/上限/);
      expect(fake.bodies).toHaveLength(1);
    } finally {
      await fake.close();
    }
  });

  it("同じ予約で1日に5回呼んだら6回目は止める（くり返しの歯止め）", async () => {
    const c = await h.srv.as("staff-admin");
    const fake = await fakeClaude(() => "1000シミ初診");
    try {
      let r = await prepared(c);
      for (let i = 1; i <= 6; i++) {
        if (i > 1) r = await c.patch(`/reservations/${r.id}`, { version: r.version, memo: `memo${i}` });
        const call = c.post(`/m3-sync/reservations/${r.id}/memo`, {});
        if (i <= 5) await call;
        else await expect(call).rejects.toThrow(/くり返し/);
      }
      expect(fake.bodies).toHaveLength(5);
    } finally {
      await fake.close();
    }
  });
});

describe("デジカルへの写し：もう一度写す", () => {
  it("要確認の予約を、要確認になる前の状態から写し直す（まだ写していない→新しく入れる、写した→写し直す）。要確認でない予約は断る", async () => {
    const c = await h.srv.as("staff-admin");
    await c.post("/m3-sync/start", {});
    await sleep(5);
    const day = addDays(nowInClinic().date, 3);
    const p = await c.post("/patients", { name: "再試 花子", m3ChartNo: "9100" });
    const a = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 630) });
    // b は別の日（同じ日だと a の指紋に b の中身が入り、b を直すと a も写し直しになるため）
    const b = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(addDays(day, 1), 700), endAt: toIso(addDays(day, 1), 730) });
    const fp = async (id: string) => (await c.get("/m3-sync")).items.find((x: any) => x.reservation.id === id).reservation.fingerprint;
    // a：まだ写していないうちに要確認
    await c.post(`/m3-sync/reservations/${a.id}`, { result: "review", fingerprint: await fp(a.id), reason: "テスト" });
    // b：写したあと、変更を写すときに要確認
    await c.post(`/m3-sync/reservations/${b.id}`, { result: "synced", fingerprint: await fp(b.id), digikar: { patientNo: "9100", date: addDays(day, 1), time: "1100" } });
    await c.patch(`/reservations/${b.id}`, { version: b.version, memo: "変更" });
    await c.post(`/m3-sync/reservations/${b.id}`, { result: "review", fingerprint: await fp(b.id), reason: "テスト" });
    let q = await c.get("/m3-sync");
    expect(q.items).toEqual([]);
    expect(q.review).toHaveLength(2);
    await expect(c.post(`/m3-sync/reservations/${a.id}/retry`, {})).resolves.toMatchObject({ ok: true });
    await c.post(`/m3-sync/reservations/${b.id}/retry`, {});
    q = await c.get("/m3-sync");
    expect(q.review).toEqual([]);
    expect(Object.fromEntries(q.items.map((x: any) => [x.reservation.id, x.action]))).toEqual({ [a.id]: "create", [b.id]: "update" });
    // 要確認でない予約は断る
    await expect(c.post(`/m3-sync/reservations/${a.id}/retry`, {})).rejects.toThrow(/要確認ではありません/);
  });

  it("同じフリガナの患者がいる要確認を「別の方として新規登録」にすると、確かめた番号（notSame）つきで写し直す。番号は次の要確認・もう一度写すでも残る。ほかの理由では断る（院長 12/11）", async () => {
    const c = await h.srv.as("staff-admin");
    await c.post("/m3-sync/start", {});
    await sleep(5);
    const day = addDays(nowInClinic().date, 3);
    const p = await c.post("/patients", { name: "同名 花子", kana: "ドウメイ ハナコ", sex: "female", birthDate: "1990-04-01" });
    const a = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 630) });
    const item = async () => (await c.get("/m3-sync")).items.find((x: any) => x.reservation.id === a.id);
    const review = async (reason: string) => c.post(`/m3-sync/reservations/${a.id}`, { result: "review", fingerprint: (await item()).reservation.fingerprint, reason });
    await review("テスト");
    await expect(c.post(`/m3-sync/reservations/${a.id}/new-patient`, {})).rejects.toThrow(/ための要確認ではありません/);
    await c.post(`/m3-sync/reservations/${a.id}/retry`, {});
    await review("同じフリガナの患者がデジカルにいます（患者番号 101・102）。同じ方ならカルテ番号を LANE RESERVE に入れてください");
    await c.post(`/m3-sync/reservations/${a.id}/new-patient`, {});
    expect(await item()).toMatchObject({ action: "create", previous: { notSame: ["101", "102"] } });
    await review("同じ生年月日・同じ姓の患者がデジカルにいます（患者番号 103）");
    await c.post(`/m3-sync/reservations/${a.id}/new-patient`, {});
    expect(await item()).toMatchObject({ action: "create", previous: { notSame: ["101", "102", "103"] } });
    await review("テスト");
    await c.post(`/m3-sync/reservations/${a.id}/retry`, {});
    expect(await item()).toMatchObject({ action: "create", previous: { notSame: ["101", "102", "103"] } });
  });
});

describe("デジカルへの写し：対応済み", () => {
  it("要確認の予約を一覧から外し、写し直さない。その後に予約が変われば写す。取り消された予約は取消済みとして扱う", async () => {
    const c = await h.srv.as("staff-admin");
    await c.post("/m3-sync/start", {});
    await sleep(5);
    const day = addDays(nowInClinic().date, 4);
    const p = await c.post("/patients", { name: "対応 太郎", m3ChartNo: "9200" });
    const a = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 630) });
    const fp = async (id: string) => (await c.get("/m3-sync")).items.find((x: any) => x.reservation.id === id).reservation.fingerprint;
    await c.post(`/m3-sync/reservations/${a.id}`, { result: "review", fingerprint: await fp(a.id), reason: "テスト" });
    expect((await c.get("/m3-sync")).review).toHaveLength(1);
    await expect(c.post(`/m3-sync/reservations/${a.id}/resolve`, {})).resolves.toMatchObject({ ok: true });
    let q = await c.get("/m3-sync");
    expect(q.review).toEqual([]);
    expect(q.items.filter((x: any) => x.reservation.id === a.id)).toEqual([]);
    await expect(c.post(`/m3-sync/reservations/${a.id}/resolve`, {})).rejects.toThrow(/要確認ではありません/);
    // その後に変われば写す
    const a2 = await c.patch(`/reservations/${a.id}`, { version: a.version, memo: "変更" });
    q = await c.get("/m3-sync");
    expect(q.items.find((x: any) => x.reservation.id === a.id)?.action).toBe("update");
    // 取り消された予約の要確認を対応済みにすると、取消済みとして扱う
    await c.patch(`/reservations/${a.id}`, { version: a2.version, status: "cancelled" });
    await c.post(`/m3-sync/reservations/${a.id}`, { result: "review", fingerprint: await fp(a.id), reason: "テスト" });
    await c.post(`/m3-sync/reservations/${a.id}/resolve`, {});
    q = await c.get("/m3-sync");
    expect(q.review).toEqual([]);
    expect(q.items.filter((x: any) => x.reservation.id === a.id)).toEqual([]);
  });
});

describe("デジカルへの写し：同じ日の予約は1件にまとめる", () => {
  it("同じ患者・同じ日の有効な予約の時刻（sameDay）と、その日の最初か（firstOfDay）を渡す。まとめた記録（merged）を受け取る", async () => {
    const c = await h.srv.as("staff-admin");
    await c.post("/m3-sync/start", {});
    await sleep(5);
    const day = addDays(nowInClinic().date, 5);
    const p = await c.post("/patients", { name: "同日 次郎", m3ChartNo: "9300" });
    const a = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 610) });
    const b = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 660), endAt: toIso(day, 675) });
    let q = await c.get("/m3-sync");
    const ia = q.items.find((x: any) => x.reservation.id === a.id).reservation;
    const ib = q.items.find((x: any) => x.reservation.id === b.id).reservation;
    expect([ia.firstOfDay, ia.sameDay]).toEqual([true, ["1100"]]);
    expect([ib.firstOfDay, ib.sameDay]).toEqual([false, ["1000"]]);
    await c.post(`/m3-sync/reservations/${a.id}`, { result: "synced", fingerprint: ia.fingerprint, digikar: { patientNo: "9300", date: day, time: "1000" } });
    await c.post(`/m3-sync/reservations/${b.id}`, { result: "synced", fingerprint: ib.fingerprint, digikar: { patientNo: "9300", date: day, time: "1000", merged: true } });
    // 最初の予約を取り消すと、残る予約が sameDay に出る（デジカルの1件はそのままにできる）
    await c.patch(`/reservations/${a.id}`, { version: a.version, status: "cancelled" });
    q = await c.get("/m3-sync");
    const ca = q.items.find((x: any) => x.reservation.id === a.id);
    expect([ca.action, ca.reservation.sameDay]).toEqual(["cancel", ["1100"]]);
    expect(ca.cancel.stays).toBe(true);
    // 残る予約が先頭になり、デジカルの1件（10:00）を自分の時刻に直して引き継ぐ（12/24）
    expect(q.items.find((x: any) => x.reservation.id === b.id)).toMatchObject({ action: "update", leader: true, place: { hint: "1000", memo: "write", from: null }, previous: { digikar: { merged: true } } });
  });
});

describe("デジカルへの写し：同じ日の2件目以降のメニューも受付メモに", () => {
  it("最初の予約の受付メモに、同じ日のほかの予約の中身も送る。ほかの予約が増えたら最初の予約を写し直す（指紋が変わる）", async () => {
    const c = await h.srv.as("staff-admin");
    const fake = await fakeClaude(() => "1000モニター　ネオボ・シミまとめ初診");
    try {
      await c.put("/m3-sync/settings", { apiKey: KEY });
      await c.post("/m3-sync/start", {});
      await sleep(5);
      const day = addDays(nowInClinic().date, 6);
      const p = await c.post("/patients", { name: "合算 三郎", m3ChartNo: "9400" });
      const a = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 615), memo: "撮影から" });
      let q = await c.get("/m3-sync");
      const fp1 = q.items.find((x: any) => x.reservation.id === a.id).reservation.fingerprint;
      await c.post(`/m3-sync/reservations/${a.id}`, { result: "synced", fingerprint: fp1, digikar: { patientNo: "9400", date: day, time: "1000" } });
      // 同じ日に2件目が入ると、最初の予約は「変更」として写し直す
      await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 630), endAt: toIso(day, 660), memo: "シミ取り相談" });
      q = await c.get("/m3-sync");
      const ia = q.items.find((x: any) => x.reservation.id === a.id);
      expect(ia.action).toBe("update");
      expect(ia.reservation.fingerprint).not.toBe(fp1);
      expect(ia.reservation.sameDayParts).toHaveLength(1);
      expect(ia.reservation.sameDayParts[0]).toMatchObject({ time: "1030", minutes: 30, memo: "シミ取り相談" });
      const m = await c.post(`/m3-sync/reservations/${a.id}/memo`, {});
      expect(m.memoLine).toBe("1000モニター　ネオボ・シミまとめ初診");
      const sent = JSON.stringify(fake.bodies[fake.bodies.length - 1].body);
      expect(sent).toContain("同じ日のほかの予約1：時刻 1030");
      expect(sent).toContain("シミ取り相談");
    } finally {
      await fake.close();
    }
  });
});

describe("デジカルへの写し：シミ・ほくろの旧料金（院長 12/03）", () => {
  it("料金を変えた時より前に入ったシミ・ほくろの予約は、受付メモの最後に「旧料金」を付ける。後に入った予約・ほかの施術には付けない", async () => {
    const c = await h.srv.as("staff-admin");
    const reply = "1000シミまとめ初診";
    const fake = await fakeClaude(() => reply);
    try {
      await c.put("/m3-sync/settings", { apiKey: KEY });
      await c.post("/m3-sync/start", {});
      await sleep(5);
      const day = addDays(nowInClinic().date, 7);
      const p = await c.post("/patients", { name: "旧料 金子", m3ChartNo: "9500" });
      // テストの予約は今入る（料金を変えた時より後）ので付かない
      const r = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 620) });
      expect((await c.post(`/m3-sync/reservations/${r.id}/memo`, {})).memoLine).toBe("1000シミまとめ初診");
    } finally {
      await fake.close();
    }
  });
});

describe("デジカルへの写し：キャンセル料のかかる期間の変更（院長 12/30）", () => {
  it("前々日14時を過ぎてから別の日へ変更した予約は、移動先の受付メモの最初に「キャンセル料徴収あり」。期間の前・同じ日の中・元の日へ戻したときは付けない", async () => {
    const c: any = await h.srv.as("staff-admin");
    const fake = await fakeClaude((text: string) => `${text.match(/時刻：(\d{4})/)?.[1] ?? "1000"}シミ初診`);
    try {
      await c.put("/m3-sync/settings", { apiKey: KEY });
      await c.post("/m3-sync/start", {});
      await sleep(5);
      const today = nowInClinic().date;
      const [soon, far, far2] = [1, 8, 9].map((n) => addDays(today, n));
      let n = 0;
      const patient = async () => c.post("/patients", { name: `料金 ${++n}`, m3ChartNo: String(9700 + n) });
      const book = async (p: any, day: string, min: number, memo = "") => c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, min), endAt: toIso(day, min + 20), memo });
      const move = async (r: any, day: string, min: number) => c.patch(`/reservations/${r.id}`, { version: r.version, startAt: toIso(day, min), endAt: toIso(day, min + 20) });
      const memo = async (r: any) => (await c.post(`/m3-sync/reservations/${r.id}/memo`, {})).memoLine;
      const item = async (r: any) => (await c.get("/m3-sync")).items.find((x: any) => x.reservation.id === r.id);

      // 期間の中で別の日へ：付く。受付メモは必ず書き直す
      let a = await book(await patient(), soon, 600);
      expect(await memo(a)).toBe("1000シミ初診");
      a = await move(a, far, 600);
      expect(await memo(a)).toBe("キャンセル料徴収あり　1000シミ初診");
      expect((await item(a)).place.memo).toBe("write");
      // 移動先でさらに動かしても（期間の前でも・同じ日の中でも）残る
      a = await move(a, far2, 600);
      a = await move(a, far2, 630);
      expect(await memo(a)).toBe("キャンセル料徴収あり　1030シミ初診");
      // 元の日へ戻したら消える
      a = await move(a, soon, 600);
      expect(await memo(a)).toBe("1000シミ初診");

      // 期間の前の変更・同じ日の中の時間の変更：付かない
      let b = await book(await patient(), far, 660);
      b = await move(b, far2, 660);
      expect(await memo(b)).toBe("1100シミ初診");
      expect((await item(b)).place.memo).toBe("soft");
      let d = await book(await patient(), soon, 720);
      d = await move(d, soon, 780);
      expect(await memo(d)).toBe("1300シミ初診");

      // 同じ日のほかの予約（1件にまとめる）にあっても、先頭の予約の受付メモに付く。その前に写していても写し直す
      const p = await patient();
      const first = await book(p, far, 800);
      const other = await book(p, soon, 840);
      const before = (await item(first)).reservation.fingerprint;
      await move(other, far, 840);
      expect((await item(first)).reservation.fingerprint).not.toBe(before);
      expect(await memo(first)).toMatch(/^キャンセル料徴収あり　1320/);

      // 予約ページで内容ごと取り直した変更：メモに残した料金で見分ける
      const w = await book(await patient(), far, 900, "予約の変更（変更前：…）\n変更の料金：施術料金の20％");
      expect(await memo(w)).toBe("キャンセル料徴収あり　1500シミ初診");
    } finally {
      await fake.close();
    }
  });
});

describe("デジカルへの写し：抜けていた予約を写す対象にする（院長 11/25・12/03）", () => {
  it("写し始めの前に入った予約は写さないが、対象にすると新しく入れる。要確認からもう一度写しても対象のまま", async () => {
    const c = await h.srv.as("staff-admin");
    const day = addDays(nowInClinic().date, 8);
    const p = await c.post("/patients", { name: "抜け 一郎", m3ChartNo: "9600" });
    const r = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(day, 600), endAt: toIso(day, 620) });
    await sleep(5);
    await c.post("/m3-sync/start", {});
    let q = await c.get("/m3-sync");
    expect(q.items.find((x: any) => x.reservation.id === r.id)).toBeUndefined();
    expect(await h.srv.php(`return Store::markM3Backfill(['${r.id}'], ['id' => 'test', 'name' => 'test']);`)).toEqual([r.id]);
    q = await c.get("/m3-sync");
    const it1 = q.items.find((x: any) => x.reservation.id === r.id);
    expect(it1.action).toBe("create");
    await c.post(`/m3-sync/reservations/${r.id}`, { result: "review", fingerprint: it1.reservation.fingerprint, reason: "テスト" });
    await c.post(`/m3-sync/reservations/${r.id}/retry`, {});
    q = await c.get("/m3-sync");
    expect(q.items.find((x: any) => x.reservation.id === r.id)?.action).toBe("create");
    // 2回目は何もしない（記録があるため）
    expect(await h.srv.php(`return Store::markM3Backfill(['${r.id}'], ['id' => 'test', 'name' => 'test']);`)).toEqual([]);
  });
});

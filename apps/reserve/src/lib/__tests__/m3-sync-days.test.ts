/* eslint-disable @typescript-eslint/no-explicit-any -- テストでは API の応答（JSON）の中身をそのまま調べる */
import { readFileSync } from "node:fs";
import vm from "node:vm";
import { describe, expect, it } from "vitest";
import { addDays, nowInClinic, toIso } from "@/lib/domain/time";
import { withPhp } from "./php/server";

// 同じ患者・同じ日の予約はデジカルでは1件（何件あっても。院長 12/24）。
// 本物のサーバーの一覧と本物の拡張機能の判断を、模擬のデジカル（行の一覧）につないで、最後の姿を確かめる
const h = withPhp({ each: true });
const MENU = "menu-s00009A18E";
const NO = "4321";
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const hm = (min: number) => `${String(Math.floor(min / 60)).padStart(2, "0")}${String(min % 60).padStart(2, "0")}`;
type Row = { patientNo: string; date: string; t: string; memo: string };

/** 拡張機能（background.js）を、模擬のデジカルと LANE RESERVE の API につないで動かす */
function extension(c: any, rows: Row[], opts: { hiddenPast?: (r: Row) => boolean; now?: string } = {}) {
  const log: string[] = [];
  const reviews: string[] = [];
  const ev = { addListener() {} };
  const chrome = {
    runtime: { onInstalled: ev, onStartup: ev, onMessage: ev, getManifest: () => JSON.parse(readFileSync("extensions/m3-sync/manifest.json", "utf8")) },
    alarms: { onAlarm: ev, create() {} },
    storage: { local: { get: async () => ({ enabled: true, clientId: "pc-aaaaaaaa", label: "試し" }), set: async () => {} } },
  };
  const dk = vm.createContext({});
  vm.runInContext(readFileSync("extensions/m3-sync/digikar.js", "utf8"), dk);
  const pick = (dk as any).__laneM3Pick;
  const list = (date: string) => rows.filter((r) => r.date === date).map((r) => ({ patientNo: r.patientNo, time: r.t ? `${r.t.slice(0, 2)}:${r.t.slice(2)}` : "-", memo: r.memo, row: r }));
  let current: any[] = [];
  const digikar = async (_tab: unknown, op: string, a: any) => {
    log.push(`${op} ${a.pageDate} ${a.oldTime ?? a.time}`);
    if (op === "create") {
      const p = pick.pickRow(list(a.pageDate), a);
      if (p) return p;
      rows.push({ patientNo: a.patientNo, date: a.date, t: a.time, memo: a.memoLine });
      return { result: "pending-verify" };
    }
    if (op === "edit") {
      const hit = rows.filter((r) => r.patientNo === a.patientNo && r.date === a.oldDate && r.t === a.oldTime);
      if (hit.length !== 1) return { result: "review", reason: `変更する予約をデジカルで1件に決められません（${hit.length}件）` };
      if (opts.hiddenPast?.(hit[0])) return { result: "review", reason: "予約一覧に変更する予約が見つかりません" };
      Object.assign(hit[0], { date: a.date, t: a.time, memo: a.keepMemo ? hit[0].memo.replace(/^\d{4}/, a.time) : a.memoLine });
      return { result: "pending-verify" };
    }
    if (op === "verify") {
      const n = rows.filter((r) => r.patientNo === a.patientNo && r.date === a.pageDate && r.t === a.time).length;
      return n === 1 ? { result: "synced" } : n ? { result: "review", reason: `同じ時刻に${n}件` } : { result: "not-found" };
    }
    throw new Error(op);
  };
  const cancelByDebugger = async (_tab: unknown, a: any) => {
    log.push(`cancel ${a.pageDate} ${a.time}`);
    const p = pick.pickCancel(list(a.pageDate), a);
    if (p.result === "gone") return { result: "cancelled", gone: true };
    if (p.result !== "at") return p;
    rows.splice(rows.indexOf(p.hit.row), 1);
    return { result: "cancelled" };
  };
  const lane = async (_tab: unknown, method: string, path: string, body: any) => {
    const p = path.replace("/api/v1", "");
    const memo = p.match(/^\/m3-sync\/reservations\/(.+)\/memo$/);
    if (memo) {
      // Claude の代わり：まとめる予約の時刻を並べる
      const r = current.find((x) => x.reservation.id === memo[1]).reservation;
      return { ok: true, status: 200, data: { memoLine: `${r.time}写し:${[r.time, ...r.sameDay].sort().join(",")}`, fingerprint: r.fingerprint } };
    }
    const res = method === "GET" ? await c.raw("GET", path) : await c.raw(method, path, body);
    if (p === "/m3-sync") current = res.data.items;
    if (body?.result === "review") reviews.push(body.reason);
    return { ok: res.status < 400, status: res.status, data: res.data };
  };
  const ctx: any = vm.createContext({ chrome, console, crypto, URL, setTimeout: (f: () => void) => setTimeout(f, 0) });
  vm.runInContext(readFileSync("extensions/m3-sync/background.js", "utf8") + ";globalThis.__set=(o)=>{digikarTab=async(u)=>u;closeDigikarTabs=async()=>{};laneTab=async()=>({id:1});lane=o.lane;digikar=o.digikar;cancelByDebugger=o.cancelByDebugger;setStatus=async(s)=>{globalThis.__status=s}};globalThis.__run=run;", ctx);
  ctx.__set({ lane, digikar, cancelByDebugger });
  return {
    log,
    reviews,
    once: async () => {
      await ctx.__run(false);
      if (ctx.__status?.state === "error") throw new Error(ctx.__status.message);
      return ctx.__status;
    },
    /** 写すものがなくなるまで（2分ごとの写しをくり返す） */
    settle: async () => {
      for (let i = 0; i < 12; i++) {
        const q = (await c.raw("GET", "/api/v1/m3-sync")).data;
        if (!q.items.length) return i;
        await ctx.__run(false);
        if (ctx.__status?.state === "error") throw new Error(ctx.__status.message);
      }
      const q = (await c.raw("GET", "/api/v1/m3-sync")).data;
      throw new Error("写し終わりません：" + JSON.stringify(q.items.map((x: any) => [x.action, x.reservation.time, x.reservation.date])));
    },
  };
}

type B = { id: string; date: string; min: number; on: boolean; version: number };
async function world() {
  const c: any = await h.srv.as("staff-admin");
  const d0 = addDays(nowInClinic().date, 8);
  const days = [0, 1, 2].map((i) => addDays(d0, i));
  const p = await c.post("/patients", { name: "同日 五郎", kana: "ドウジツ ゴロウ", m3ChartNo: NO });
  const bs: B[] = [];
  const rows: Row[] = [];
  const add = async (date: string, min: number) => {
    const r = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: [MENU], startAt: toIso(date, min), endAt: toIso(date, min + 20) });
    const b = { id: r.id, date, min, on: true, version: r.version };
    bs.push(b);
    return b;
  };
  const patch = async (b: B, body: any) => {
    b.version = (await c.patch(`/reservations/${b.id}`, { version: b.version, ...body })).version;
  };
  const move = async (b: B, date: string, min: number) => {
    await patch(b, { startAt: toIso(date, min), endAt: toIso(date, min + 20) });
    Object.assign(b, { date, min });
  };
  const cancel = async (b: B) => {
    await patch(b, { status: "cancelled" });
    b.on = false;
  };
  const restore = async (b: B) => {
    await patch(b, { status: "booked" });
    b.on = true;
  };
  const day = (date: string) => bs.filter((b) => b.on && b.date === date).sort((x, y) => x.min - y.min);
  /** スタッフが手で入れた1件（その日の最初の時刻。受付メモに顔ぶれを書いておく） */
  const byHand = (date: string) => rows.push({ patientNo: NO, date, t: hm(day(date)[0].min), memo: `${hm(day(date)[0].min)}手書き:${day(date).map((b) => b.id).sort().join(",")}` });
  const start = async () => {
    await sleep(5);
    await c.post("/m3-sync/start", {});
    await sleep(5);
  };
  const check = (why: string) => {
    for (const date of days) {
      const live = day(date);
      const got = rows.filter((r) => r.date === date);
      expect(got.map((r) => r.t), `${why} ${date}`).toEqual(live.length ? [hm(live[0].min)] : []);
      if (!live.length) continue;
      const [head, body] = got[0].memo.split(":");
      expect(head.slice(0, 4), `${why} ${date} メモの時刻`).toBe(hm(live[0].min));
      const want = head.endsWith("手書き") ? live.map((b) => b.id).sort().join(",") : live.map((b) => hm(b.min)).join(",");
      expect(body, `${why} ${date} メモの顔ぶれ`).toBe(want);
    }
  };
  return { c, p, days, bs, rows, add, move, cancel, restore, day, byHand, start, check, patch };
}

describe("デジカルへの写し：同じ日に何件あっても、デジカルは最初の時刻の1件（院長 12/24）", { timeout: 120_000 }, () => {
  it("5件のうち早い方だけを別の日に動かすと、残る4件の1件が残り、動かした分は新しい日に入る。取消・早い時刻への移動・全部の移動も", async () => {
    const w = await world();
    await w.start();
    const [x, y] = w.days;
    const x5: B[] = [];
    for (const m of [600, 630, 660, 690, 720]) x5.push(await w.add(x, m));
    const ext = extension(w.c, w.rows);
    await ext.settle();
    w.check("5件");
    await w.move(x5[0], y, 700);
    await ext.settle();
    w.check("早い方だけ移動");
    await w.cancel(x5[1]);
    await ext.settle();
    w.check("最初の1件を取消");
    await w.move(x5[4], x, 570);
    await ext.settle();
    w.check("最後の1件が最初に");
    await w.move(x5[4], x, 800);
    await ext.settle();
    w.check("最初の1件が最後に");
    // 残る3件をそろって、もう予約のある日へ
    for (const [i, b] of [x5[2], x5[3], x5[4]].entries()) await w.move(b, y, 610 + i * 30);
    await ext.settle();
    w.check("全部を移動");
    expect(ext.reviews).toEqual([]);
    expect(w.rows).toHaveLength(1);
  });

  it("前からある予約（スタッフの手入力）：顔ぶれが同じなら受付メモを残して時刻だけ直す。1件だけ動いたら、残る方も動いた方も受付メモを作り直す", async () => {
    const w = await world();
    const [x, y, z] = w.days;
    const a = await w.add(x, 600);
    const b = await w.add(x, 660);
    w.byHand(x);
    await w.start();
    const ext = extension(w.c, w.rows);
    expect(await ext.settle()).toBe(0);
    // 2件そろって移動：1件を動かし、受付メモは手書きのまま
    await w.move(a, y, 630);
    await w.move(b, y, 690);
    await ext.settle();
    w.check("そろって移動");
    expect(w.rows[0].memo).toContain("0手書き:");
    // 早い方だけ移動
    await w.move(a, z, 600);
    await ext.settle();
    w.check("早い方だけ移動");
    expect(w.rows.every((r) => r.memo.includes("写し:"))).toBe(true);
    await w.cancel(b);
    await w.cancel(a);
    await ext.settle();
    w.check("両方取消");
    expect(ext.reviews).toEqual([]);
  });

  it("前からある予約の日に新しい予約が早い時刻で入り、すぐ取り消されても、元の時刻に戻る", async () => {
    const w = await world();
    const a = await w.add(w.days[0], 660);
    w.byHand(w.days[0]);
    await w.start();
    const ext = extension(w.c, w.rows);
    const n = await w.add(w.days[0], 600);
    await ext.once();
    await w.cancel(n);
    await ext.settle();
    w.check("新しい予約の取消");
    await w.cancel(a);
    await ext.settle();
    w.check("前からある予約の取消");
    expect(ext.reviews).toEqual([]);
  });

  it("予約一覧に出ない元の予約（過ぎた時刻など）は、新しい日に登録してから元の1件を取り消す。元の1件がもうなければ登録だけ", async () => {
    const w = await world();
    await w.start();
    const [x, y] = w.days;
    const a = await w.add(x, 600);
    const ext = extension(w.c, w.rows, { hiddenPast: (r) => r.date === x });
    await ext.settle();
    await w.move(a, y, 600);
    await ext.settle();
    w.check("動かせない行");
    w.rows.length = 0;
    await w.move(a, w.days[2], 640);
    await ext.settle();
    w.check("消えていた行");
    expect(ext.reviews).toEqual([]);
  });

  it("デジカルに同じ患者の別の時刻の予約が残っているのに「取消済み」とはしない（要確認）", async () => {
    const w = await world();
    await w.start();
    const a = await w.add(w.days[0], 600);
    const ext = extension(w.c, w.rows);
    await ext.settle();
    w.rows[0].t = "1500";
    await w.cancel(a);
    await ext.settle();
    expect(w.rows).toHaveLength(1);
    expect(ext.reviews.join()).toContain("別の時刻");
  });

  // でたらめな操作（登録・移動・取消・戻す）を、途中で写しをはさみながらくり返す
  for (let seed = 1; seed <= Number(process.env.M3_SEEDS ?? 4); seed++) {
    const from = Number(process.env.M3_SEED_FROM ?? 0);
    it(`でたらめな操作のあとも1日1件・最初の時刻・顔ぶれが合う（${seed + from}）`, async () => {
      let s = (seed + from) * 7919;
      const rnd = (n: number) => (s = (s * 48271) % 2147483647) % n;
      const w = await world();
      const free = (date: string) => {
        for (;;) {
          const m = 540 + rnd(16) * 30;
          if (!w.bs.some((b) => b.date === date && b.min === m)) return m;
        }
      };
      const some = () => w.days[rnd(3)];
      for (let i = 0; i < rnd(5); i++) {
        const d = some();
        await w.add(d, free(d));
      }
      for (const d of w.days) if (w.day(d).length) w.byHand(d);
      await w.start();
      const ext = extension(w.c, w.rows);
      const did: string[] = [];
      for (let round = 0; round < 4; round++) {
        for (let k = 0; k <= rnd(5); k++) {
          const op = rnd(10);
          const live = w.bs.filter((b) => b.on);
          const dead = w.bs.filter((b) => !b.on);
          if (op < 3 && live.length < 9) {
            const d = some();
            const b = await w.add(d, free(d));
            did.push(`add ${b.date} ${hm(b.min)}`);
          } else if (op < 7 && live.length) {
            const b = live[rnd(live.length)];
            const d = some();
            const m = free(d);
            did.push(`move ${b.date} ${hm(b.min)}→${d} ${hm(m)}`);
            await w.move(b, d, m);
          } else if (op < 9 && live.length) {
            const b = live[rnd(live.length)];
            did.push(`cancel ${b.date} ${hm(b.min)}`);
            await w.cancel(b);
          } else if (dead.length) {
            const b = dead[rnd(dead.length)];
            did.push(`restore ${b.date} ${hm(b.min)}`);
            await w.restore(b);
          }
          if (rnd(4) === 0) {
            await ext.once();
            did.push("-- sync");
          }
        }
        await ext.settle();
        did.push("== settle");
        w.check(did.join("\n"));
        expect(ext.reviews, did.join("\n")).toEqual([]);
      }
    });
  }
});

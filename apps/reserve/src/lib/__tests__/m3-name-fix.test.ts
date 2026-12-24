/* eslint-disable @typescript-eslint/no-explicit-any -- テストでは応答の JSON をそのまま調べる */
import { describe, expect, it } from "vitest";
import { withPhp } from "./php/server";

// デジカルの氏名の直し（院長 12/16）：デジカルに新規登録して M3カルテ番号だけが書き戻された患者を一覧にし、
// スタッフが姓名の区切りを確かめる → 拡張機能が直す（結果を返す）
const h = withPhp({ each: true });

describe("デジカルの氏名の直し", () => {
  it("書き戻された患者を一覧にし、確かめると LANE の氏名も直り、拡張機能に渡る", async () => {
    const c = await h.srv.as("staff-admin");
    const a = await c.post("/patients", { name: "山田花子", kana: "ヤマダハナコ" });
    const b = await c.post("/patients", { name: "佐藤 太郎", kana: "サトウ タロウ" });
    const old = await c.post("/patients", { name: "古い 患者", kana: "フルイ カンジャ" });
    for (const [p, no] of [[a, "77001"], [b, "77002"], [old, "3789"]] as const) {
      const cur = await c.get(`/patients/${p.id}`);
      await c.patch(`/patients/${p.id}`, { version: cur.patient.version, m3ChartNo: no });
    }
    expect(await h.srv.php(`return Store::seedM3NameFixes('2000-01-01', 70000);`)).toBe(2);
    expect(await h.srv.php(`return Store::seedM3NameFixes('2000-01-01', 70000);`)).toBe(0);
    const list = (await c.get("/m3-sync/name-fixes")).items;
    expect(list.map((x: any) => [x.chartNo, x.state, x.name])).toEqual([
      ["77001", "todo", "山田花子"],
      ["77002", "todo", "佐藤 太郎"],
    ]);
    // 区切りがないと断る
    await expect(c.post(`/m3-sync/name-fixes/${a.id}`, { name: "山田花子", kana: "ヤマダ ハナコ" })).rejects.toThrow();
    await c.post(`/m3-sync/name-fixes/${a.id}`, { name: "山田 花子", kana: "やまだ ﾊﾅｺ" });
    const pa = (await c.get(`/patients/${a.id}`)).patient;
    // LANE RESERVE の氏名は半角スペースで持つ（デジカルに入れるのは全角スペース）
    expect([pa.name, pa.kana]).toEqual(["山田 花子", "ヤマダ ハナコ"]);
    await c.post(`/m3-sync/name-fixes/${b.id}/skip`, {});
    const after = (await c.get("/m3-sync/name-fixes")).items;
    expect(after.map((x: any) => [x.chartNo, x.state, x.name, x.kana])).toEqual([["77001", "ready", "山田　花子", "ヤマダ　ハナコ"]]);
    // 拡張機能が受け取る（写しの一覧の nameFixes）。直す待ちのときだけ結果を受け付ける
    await h.srv.php(`Store::startM3Sync(); return true;`);
    const q = await c.get("/m3-sync");
    expect(q.nameFixes.map((x: any) => x.chartNo)).toEqual(["77001"]);
    await c.post(`/m3-sync/name-fixes/${a.id}/result`, { result: "review", reason: "患者情報の画面が開きません" });
    await expect(c.post(`/m3-sync/name-fixes/${a.id}/result`, { result: "done" })).rejects.toThrow();
    expect((await c.get("/m3-sync")).nameFixes).toEqual([]);
    await c.post(`/m3-sync/name-fixes/${a.id}`, { name: "山田　花子", kana: "ヤマダ　ハナコ" });
    await c.post(`/m3-sync/name-fixes/${a.id}/result`, { result: "done" });
    expect((await c.get("/m3-sync/name-fixes")).items.map((x: any) => x.state)).toEqual(["done"]);
  });
});

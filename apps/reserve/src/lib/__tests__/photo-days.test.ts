/* eslint-disable @typescript-eslint/no-explicit-any -- テストでは応答の JSON をそのまま調べる */
import { describe, expect, it } from "vitest";
import { addDays, nowInClinic } from "@/lib/domain/time";
import { withPhp } from "./php/server";

// 写真を撮った日の数で患者を探す：同じ日に何枚撮っても1日、削除した写真は数えない、直近○か月で絞れる
const h = withPhp({ each: true });

describe("写真を撮った日の数で探す", () => {
  it("撮った日の数が多い順に、全期間と直近○か月で数える", async () => {
    const c = await h.srv.as("staff-admin");
    const a = await c.post("/patients", { name: "写真 多子", kana: "シャシン オオコ" });
    const b = await c.post("/patients", { name: "写真 少子", kana: "シャシン スクコ" });
    const today = nowInClinic().date;
    const old = addDays(today, -400);
    await h.srv.php(`
      $put = function ($pid, $date, $kind = 'image', $deleted = false) {
        $id = new_id('f');
        Db::i()->put('file', $id, array_filter(['id' => $id, 'patientId' => $pid, 'date' => $date, 'name' => 'x', 'type' => 'image/jpeg', 'kind' => $kind, 'size' => 1, 'createdAt' => now_iso(), 'deleted' => $deleted ? ['at' => now_iso()] : null]));
      };
      foreach (['${today}', '${today}', '${addDays(today, -10)}', '${old}'] as $d) $put('${a.id}', $d);
      $put('${a.id}', '${addDays(today, -20)}', 'pdf');
      $put('${a.id}', '${addDays(today, -30)}', 'image', true);
      foreach (['${today}', '${addDays(today, -5)}'] as $d) $put('${b.id}', $d);
      return true;
    `);
    const all = (await c.get("/patients/photo-days?min=2&months=0")).items;
    expect(all.map((x: any) => [x.patient.name, x.days])).toEqual([["写真 多子", 3], ["写真 少子", 2]]);
    expect(all[0].firstDate).toBe(old);
    const recent = (await c.get("/patients/photo-days?min=2&months=12")).items;
    expect(recent.map((x: any) => [x.patient.name, x.days])).toEqual([["写真 多子", 2], ["写真 少子", 2]]);
    expect((await c.get("/patients/photo-days?min=3&months=12")).items).toEqual([]);
  });
});

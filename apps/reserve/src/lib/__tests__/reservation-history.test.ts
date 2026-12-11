/* eslint-disable @typescript-eslint/no-explicit-any -- テストでは応答の JSON をそのまま調べる */
import { describe, expect, it } from "vitest";
import { addDays, nowInClinic, toIso } from "@/lib/domain/time";
import { withPhp } from "./php/server";

// 予約の変更履歴：いつ・だれ（＋端末名）・何を（前→後）。キャンセルも残り、メモの中身は残さない
const h = withPhp({ each: true });

describe("予約の変更履歴", () => {
  it("登録・時間とレーンの変更・キャンセルが新しい順に残る", async () => {
    const c = await h.srv.as("staff-admin");
    const day = addDays(nowInClinic().date, 5);
    const p = await c.post("/patients", { name: "履歴 花子", kana: "リレキ ハナコ" });
    let r = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: ["menu-s00009A18E"], startAt: toIso(day, 600), endAt: toIso(day, 610) });
    const lanes = (await c.get("/settings")).lanes;
    const other = lanes.find((l: any) => l.id !== "lane-main" && l.active);
    r = await c.patch(`/reservations/${r.id}`, { version: r.version, startAt: toIso(day, 660), endAt: toIso(day, 670), laneId: other.id, memo: "秘密のメモ" });
    r = await c.patch(`/reservations/${r.id}`, { version: r.version, status: "cancelled", cancelReason: "体調不良" });
    const items = (await c.get(`/reservations/${r.id}/history`)).items;
    expect(items.map((x: any) => x.action)).toEqual(["cancel", "update", "create"]);
    expect(items[2].by.name).toBeTruthy();
    expect(items[1].changes).toEqual(
      expect.arrayContaining([
        expect.objectContaining({ label: "日時", from: expect.stringContaining("10:00–10:10"), to: expect.stringContaining("11:00–11:10") }),
        expect.objectContaining({ label: "レーン", to: other.name }),
        { label: "予約メモ", to: "変更" },
      ]),
    );
    expect(JSON.stringify(items)).not.toContain("秘密のメモ");
    expect(items[0].changes).toEqual(expect.arrayContaining([expect.objectContaining({ label: "状態", to: "キャンセル" }), { label: "キャンセルの理由", to: "体調不良" }]));
  });
});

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

  it("日時かレーンを動かすと、その日の予約表に変更前の場所が出る（同じ場所に戻せば出ない）", async () => {
    const c = await h.srv.as("staff-admin");
    const day = addDays(nowInClinic().date, 6);
    const day2 = addDays(day, 7);
    const p = await c.post("/patients", { name: "移動 花子", kana: "イドウ ハナコ" });
    let r = await c.post("/reservations", { patientId: p.id, laneId: "lane-main", menuIds: ["menu-s00009A18E"], startAt: toIso(day, 600), endAt: toIso(day, 610) });
    r = await c.patch(`/reservations/${r.id}`, { version: r.version, startAt: toIso(day2, 600), endAt: toIso(day2, 610) });
    const b = await c.get(`/day?date=${day}`);
    expect(b.movedFrom).toHaveLength(1);
    expect(b.movedFrom[0]).toMatchObject({ reservationId: r.id, laneId: "lane-main", startAt: toIso(day, 600), to: { startAt: toIso(day2, 600) } });
    expect(b.patients.some((x: any) => x.id === p.id)).toBe(true);
    r = await c.patch(`/reservations/${r.id}`, { version: r.version, startAt: toIso(day, 600), endAt: toIso(day, 610) });
    expect((await c.get(`/day?date=${day}`)).movedFrom).toHaveLength(0);
    expect((await c.get(`/day?date=${day2}`)).movedFrom).toHaveLength(1);
  });
});

/* eslint-disable @typescript-eslint/no-explicit-any -- テストでは応答の JSON をそのまま調べる */
import { describe, expect, it } from "vitest";
import { addDays, nowInClinic, toIso } from "@/lib/domain/time";
import { withPhp } from "./php/server";

// タトゥー・アートメイク除去（日曜）の Web 予約（monshin/tattoo/）：
// 面積で照射の時間が決まり、初診は説明10分。選べる時刻は空きの最初と最後だけ（予約の間に半端な空きを作らない）
const h = withPhp({ each: true });
const MAIN = "lane-main";
const NURSE = "lane-4";
const MENU = "menu-s000099DC1";

/** 受付日時の日の、全部のレーンの Todaysメモに出勤スタッフを入れる（メイン以外は名前がないと日曜の予約を入れないため） */
async function staffAll(slots: string[]) {
  const days = [...new Set(slots.map((x) => x.slice(0, 10)))];
  await h.srv.php(`
    foreach (${JSON.stringify(days)} as $d) foreach (Store::laneAndMenuIds()[0] as $l) Db::i()->put('dayNote', "$d|$l", ['date' => $d, 'laneId' => $l, 'text' => 'スタッフ', 'updatedAt' => now_iso()]);
    return true;
  `);
}

async function open(day: string, extra: object = {}) {
  const c = await h.srv.as("staff-admin");
  await c.patch("/clinic", { tattooEnabled: true, tattooLaneId: MAIN, tattooMenuId: MENU, tattooExplainLaneId: "", tattooSlots: [`${day} 10:00-12:00`], ...extra });
  await staffAll(((extra as { tattooSlots?: string[] }).tattooSlots) ?? [`${day} 10:00-12:00`]);
  return c;
}
const slots = async (area: number, visit: "first" | "repeat") => (await (await fetch(`${h.srv.base}/monshin/tattoo/api.php?area=${area}&visit=${visit}`)).json()) as any;
const book = async (body: object) => {
  const res = await fetch(`${h.srv.base}/monshin/tattoo/api.php`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
  return { status: res.status, data: (await res.json()) as any };
};
const person = (day: string, time: string, extra: object = {}, phone = "09011112222") => ({
  kind: "tattoo",
  agree: true,
  visit: "repeat",
  rects: [[2, 2.5]],
  color: "black",
  part: "左腕",
  anesthesia: "no",
  name: "除去 花子",
  kana: "ジョキョ ハナコ",
  birthDate: "1990-01-01",
  phone,
  email: "hanako@example.jp",
  date: day,
  time,
  ...extra,
});
const mainOn = async (c: any, day: string) =>
  (await c.get(`/day?date=${day}`)).reservations
    .filter((r: any) => r.laneId === MAIN && r.status !== "cancelled")
    .map((r: any) => [r.startAt, r.endAt])
    .sort();

describe("タトゥー除去（日曜）の Web 予約", () => {
  it("照射の時間と料金は面積で決まる", async () => {
    const out = await h.srv.php(`
      return [
        array_map(fn($a) => TattooBooking::treatMinutes($a), [5, 10, 10.1, 30, 50, 150, 300, 301, 310, 400]),
        array_map(fn($a) => TattooBooking::price($a), [5, 10, 30, 50, 60, 76, 100, 150]),
        TattooBooking::areaOf([[1.5, 6], [1.5, 6]]), TattooBooking::areaOf([[0, 6]]), TattooBooking::areaOf([[1, 1], [1, 1], [1, 1]]),
      ];
    `);
    expect(out[0]).toEqual([5, 5, 10, 10, 15, 20, 30, 31, 31, 40]);
    expect(out[1]).toEqual([29700, 38500, 49500, 59400, 70400, 92400, 114400, 169400]);
    expect(out[2]).toBe(18);
    expect(out[3]).toBeNull();
    expect(out[4]).toBeNull();
  });

  it("選べる時刻は空きの最初と、後ろに予約がある空きの最後だけ。空いた日は受付の最初の時刻だけ", async () => {
    const day = addDays(nowInClinic().date, 3);
    const c = await open(day);
    await expect(c.patch("/clinic", { tattooSlots: ["2026-12-06 10時から"] })).rejects.toThrow(/受付日時の形/);
    // 空いた日は 10:00 だけ（受付の終わりから逆算した 11:55 は出さない）
    expect((await slots(5, "repeat")).slots).toEqual({ [day]: ["10:00"] });
    expect((await slots(20, "first")).duration).toBe("約20分（ご説明10分・照射10分）");
    expect((await slots(5, "repeat")).duration).toBe("約5分（照射）");
    expect((await book(person(day, "11:55"))).data.error).toBe("slot_taken");
    expect((await book(person(day, "10:00"))).status).toBe(201);
    // 前の予約のすぐ後ろから（〜50cm²・15分）
    expect((await slots(40, "repeat")).slots).toEqual({ [day]: ["10:05"] });
    expect((await book(person(day, "10:05", { rects: [[5, 8]] }, "09022223333"))).status).toBe(201);
    // スタッフが 11:30〜12:00 に入れた予約があると、その前の空きは最初（10:20）と最後（初診20分なら 11:10）の両方
    const p = await c.post("/patients", { name: "院内 太郎", kana: "インナイ タロウ", birthDate: "1980-01-01" });
    await c.post("/reservations", { patientId: p.id, laneId: MAIN, menuIds: [MENU], startAt: toIso(day, 690), endAt: toIso(day, 720) });
    expect((await slots(20, "first")).slots).toEqual({ [day]: ["10:20", "11:10"] });
    expect((await book(person(day, "11:10", { visit: "first", rects: [[4, 5]] }, "09033334444"))).status).toBe(201);
    expect(await mainOn(c, day)).toEqual([
      [toIso(day, 600), toIso(day, 605)],
      [toIso(day, 605), toIso(day, 620)],
      [toIso(day, 670), toIso(day, 690)],
      [toIso(day, 690), toIso(day, 720)],
    ]);
    // 大きすぎて入らない面積は出さない（空きは 10:20〜11:10 の50分）
    expect((await slots(1000, "repeat")).slots).toEqual({});
  });

  it("初診の説明は説明のレーン（1番）で、照射はその後ろのメインレーンで取る。説明のレーンが埋まっていれば照射のレーンに続けて取る", async () => {
    const day = addDays(nowInClinic().date, 4);
    const c = await open(day, { tattooExplainLaneId: NURSE });
    // 空いた日の最初：10:00 来院、説明は説明のレーンで 10:00〜10:10、照射はメインで 10:10〜（メインの最初の10分は空く）
    expect((await slots(5, "first")).slots).toEqual({ [day]: ["10:00"] });
    expect((await book(person(day, "10:00", { visit: "first" }))).status).toBe(201);
    let bundle = await c.get(`/day?date=${day}`);
    const nurse = bundle.reservations.find((r: any) => r.laneId === NURSE);
    expect([nurse.startAt, nurse.endAt]).toEqual([toIso(day, 600), toIso(day, 610)]);
    const main = bundle.reservations.find((r: any) => r.laneId === MAIN);
    expect([main.startAt, main.endAt]).toEqual([toIso(day, 610), toIso(day, 615)]);
    expect(main.memo).toContain("初診説明：10分（説明のレーン）");
    expect(main.memo).toContain("面積：5cm²（照射5分）");
    expect(main.memo).toContain("料金の目安：29,700円");
    // メインの空いた 10:00〜10:10 には再診（〜10分）が入れる（20分未満の空きは5分の照射で埋めてもよい。院長 11/20）
    expect((await slots(5, "repeat")).slots[day]).toContain("10:00");
    // 次の初診は照射 10:15〜。説明は直前 10:05〜が説明のレーンで埋まっているので、説明 10:15〜10:25（説明のレーン）・照射 10:25〜
    expect((await slots(5, "first")).slots[day][0]).toBe("10:15");
    expect((await book(person(day, "10:15", { visit: "first" }, "09066667777"))).status).toBe(201);
    bundle = await c.get(`/day?date=${day}`);
    expect(bundle.reservations.filter((r: any) => r.laneId === NURSE).map((r: any) => [r.startAt, r.endAt])).toContainEqual([toIso(day, 615), toIso(day, 625)]);
    expect(await mainOn(c, day)).toContainEqual([toIso(day, 625), toIso(day, 630)]);
    // 説明のレーンが空いていなければ、照射のレーンに説明＋照射をまとめて取る
    const p = await c.post("/patients", { name: "看護 太郎", kana: "カンゴ タロウ", birthDate: "1980-01-01" });
    await c.post("/reservations", { patientId: p.id, laneId: NURSE, menuIds: [MENU], startAt: toIso(day, 625), endAt: toIso(day, 720) });
    expect((await slots(5, "first")).slots[day][0]).toBe("10:30");
    expect((await book(person(day, "10:30", { visit: "first" }, "09077778888"))).status).toBe(201);
    expect(await mainOn(c, day)).toContainEqual([toIso(day, 630), toIso(day, 645)]);
  });

  it("初診は2か月先まで。再診は開けた日すべて", async () => {
    const near = addDays(nowInClinic().date, 6);
    const far = addDays(nowInClinic().date, 70);
    await open(near, { tattooSlots: [`${near} 10:00-12:00`, `${far} 10:00-12:00`] });
    expect(Object.keys((await slots(5, "first")).slots)).toEqual([near]);
    expect(Object.keys((await slots(5, "repeat")).slots)).toEqual([near, far]);
    expect((await book(person(far, "10:00", { visit: "first" }))).data.error).toBe("slot_taken");
  });

  it("受け付けないときは時刻を出さず、送っても断る。画面と文面に仕組みの言葉を出さない", async () => {
    const day = addDays(nowInClinic().date, 5);
    const c = await open(day, { tattooEnabled: false, accessUrl: "https://example.jp/clinic/access/" });
    expect((await slots(5, "repeat")).slots).toEqual({});
    expect((await book(person(day, "10:00"))).status).toBe(403);
    await c.patch("/clinic", { tattooEnabled: true });
    const html = await (await fetch(`${h.srv.base}/monshin/tattoo/`)).text();
    expect(html).toContain("タトゥー・アートメイク除去のご予約");
    expect(html).toContain("照射する部分の毛は、ご来院前にご自身で剃ってきてください（眉のアートメイクの方は、照射する部分の眉毛も剃ってください）。");
    expect(html).toContain("お顔の診察や施術を受ける方は、当日はノーメイクでお越しください。ファンデーションを軽く拭き取っても残りがあると、レーザーの照射に悪影響があります。");
    // 同意事項：3つの項目それぞれにチェック（必須）と「すべてに同意しました」
    expect(html).toContain("同意事項");
    expect(html).toContain("<strong>デリケートゾーンやお尻の施術を受ける方</strong>は");
    expect(html).toContain("<strong>「ご来院時間のご予約」であり、診療開始時刻ではございません</strong>");
    expect((html.match(/data-agree/g) || []).length).toBe(3);
    expect(html).toContain("すべてに同意しました");
    expect(html).not.toContain("眉毛そのもの");
    expect(html).not.toMatch(/詰め|空きの最初|最後だけ/);
    expect(html).toContain("美容皮膚科予約済の方専用入口");
    expect(html).toContain("「到着済」");
    const bad = await book({ ...person(day, "10:00"), rects: [[0, 1]], email: "x" });
    expect(bad.status).toBe(422);
    expect(bad.data.fields).toEqual(expect.arrayContaining(["area", "email"]));
    const out = await h.srv.php(`
      Db::i()->setMeta('reminderSettings', [...Reminder::defaults(), 'fromEmail' => 'info@example.jp']);
      $sent = [];
      Reminder::$transport = function ($m, $to, $headers, $body) use (&$sent) { $sent[] = [$to, $body]; return [200, '']; };
      $r = TattooBooking::book(['agree' => true, 'kind' => 'artmake', 'visit' => 'first', 'rects' => [[1.5, 6], [1.5, 6]], 'anesthesia' => 'yes', 'name' => '眉 花子', 'kana' => 'マユ ハナコ', 'birthDate' => '1990-01-01', 'phone' => '09055556666', 'email' => 'mayu@example.jp', 'date' => '${day}', 'time' => '10:00'], '127.0.0.9');
      return ['r' => $r, 'sent' => $sent];
    `);
    expect(out.r).toMatchObject({ ok: true, mailed: true, time: "10:00", end: "10:20", duration: "約20分（ご説明10分・照射10分）" });
    expect(out.sent[0][1]).toContain("10:00\n");
    expect(out.sent[0][1]).not.toContain("10:00〜10:20");
    expect(out.sent[0][1]).not.toContain("所要時間：");
    expect(out.sent[0][1]).toContain("アートメイク除去のご予約を承りました");
    expect(out.sent[0][1]).toContain("希望照射面積：18cm²");
    expect(out.sent[0][1]).toContain("49,500円");
    expect(out.sent[0][1]).toContain("日曜日の診療");
    expect(out.sent[0][1]).toContain("【ご来院前のお願い】\nお顔の診察や施術を受ける方は、当日はノーメイクでお越しください。ファンデーションを軽く拭き取っても残りがあると、レーザーの照射に悪影響があります。\n照射する部分は、眉毛も含めて、ご来院前にご自身で剃ってきてください。");
    expect(out.sent[0][1]).not.toMatch(/詰め/);
    expect(out.sent[0][1]).toContain("美容皮膚科予約済の方専用入口");
    expect(out.sent[0][1]).toContain("「到着済」");
    expect(out.sent[0][1]).toContain("【キャンセル・日程変更にかかる料金規定】");
    expect(out.sent[0][1]).toContain("前々日の14時まで：無料");
    expect(html).toContain("キャンセル・日程変更にかかる料金規定");
    expect(out.sent[0][1]).toContain("アクセス：https://example.jp/clinic/access/");
    expect(html).toContain("https://example.jp/clinic/access/");
  });

  it("本人が予約ページで日時を変更・取り消しできる（元の予約は空いているものとして候補を出し、取れなければ元のまま。院長 11/29）", async () => {
    const day = addDays(nowInClinic().date, 5);
    const c = await open(day);
    const day2 = addDays(day, 7);
    await c.patch("/clinic", { tattooLiffId: "1234567890-TaTtOo01", tattooSlots: [`${day} 10:00-12:00`, `${day2} 10:00-12:00`] });
    const uid = "U" + "b".repeat(32);
    const other = "U" + "c".repeat(32);
    const out = await h.srv.php(`
      $s = Db::i()->meta('reminderSecrets'); Db::i()->setMeta('reminderSecrets', [...(is_array($s) ? $s : []), 'lineToken' => 'x']);
      foreach (Db::i()->all('tattooRate') as $k => $v) Db::i()->delete('tattooRate', (string) $k);
      $sent = [];
      Reminder::$transport = function ($m, $to, $headers, $body) use (&$sent) { $sent[] = (string) $body; return [200, '{}']; };
      LineLink::$transport = function ($m, $url, $headers, $body) {
        parse_str((string) $body, $q);
        return match ($q['id_token'] ?? '') { 'me' => [200, json_encode(['sub' => '${uid}'])], 'other' => [200, json_encode(['sub' => '${other}'])], default => [400, '{}'] };
      };
      $r = TattooBooking::book(['agree' => true, 'kind' => 'tattoo', 'visit' => 'repeat', 'rects' => [[2, 2.5]], 'anesthesia' => 'no', 'name' => '変更 花子', 'kana' => 'ヘンコウ ハナコ', 'birthDate' => '1991-02-03', 'phone' => '09012349999', 'email' => 'h@example.jp', 'date' => '${day}', 'time' => '10:00', 'idToken' => 'me'], '127.0.0.51');
      $mine = TattooBooking::mine('me');
      $mineOther = TattooBooking::mine('other');
      $slots = TattooBooking::changeSlots('me', $r['bookingId']);
      try { TattooBooking::change('other', $r['bookingId'], '${day2}', '10:00', ''); $stolen = 'changed'; } catch (StoreError $e) { $stolen = $e->codeName; }
      $bad = TattooBooking::change('me', $r['bookingId'], '${day}', '23:00', '');
      $still = TattooBooking::mine('me');
      $sent = [];
      $ch = TattooBooking::change('me', $r['bookingId'], '${day2}', '10:00', '');
      $after = TattooBooking::mine('me');
      $active = array_values(array_map(fn($x) => substr($x['startAt'], 0, 16), array_filter(Db::i()->all('reservation'), fn($x) => ($x['lineUserId'] ?? '') === '${uid}' && $x['status'] === 'booked')));
      $txt = fn($list) => implode("\n", array_map(fn($b) => is_array(json_decode($b, true)) ? json_encode(json_decode($b, true), JSON_UNESCAPED_UNICODE) : $b, $list));
      $msg = $txt($sent);
      $cancel = TattooBooking::cancel('me', $after[0]['id']);
      return ['r' => $r, 'mine' => $mine, 'mineOther' => $mineOther, 'slots' => $slots, 'stolen' => $stolen, 'bad' => $bad, 'still' => $still, 'ch' => $ch, 'after' => $after, 'active' => $active, 'msg' => $msg, 'cancel' => $cancel, 'end' => TattooBooking::mine('me'), 'cancelMsg' => $txt($sent)];
    `);
    expect(out.r).toMatchObject({ ok: true, time: "10:00" });
    expect(out.mine).toHaveLength(1);
    expect(out.mine[0]).toMatchObject({ date: day, time: "10:00", fee: "" });
    expect(out.mineOther).toEqual([]);
    // 候補には元の 10:00 も入る（元の予約は空いているものとして計算）
    expect(out.slots.ok).toBe(true);
    expect(out.slots.slots[day]).toContain("10:00");
    expect(out.stolen).toBe("not_found");
    // 取れない時刻なら元のまま
    expect(out.bad).toMatchObject({ ok: false });
    expect(out.still[0].time).toBe("10:00");
    expect(out.slots.slots[day2]).toContain("10:00");
    expect(out.ch).toMatchObject({ ok: true, date: day2, time: "10:00" });
    expect(out.after[0]).toMatchObject({ date: day2, time: "10:00" });
    expect(out.active).toEqual([`${day2}T10:00`]);
    expect(out.msg).toContain("ご予約の日時を変更しました");
    expect(out.cancel).toMatchObject({ ok: true });
    expect(out.end).toEqual([]);
    expect(out.cancelMsg).toContain("取り消しました");
    // 料金：前々日14:00まで無料、前日まで20％、当日50％、当日に取った予約は2時間以内なら無料
    const fee = await h.srv.php(`
      $ms = fn($iso) => (int) (new DateTimeImmutable($iso))->format('U') * 1000;
      return [
        TattooBooking::feeText('2026-12-13', 0, $ms('2026-12-11T14:00:00+09:00')),
        TattooBooking::feeText('2026-12-13', 0, $ms('2026-12-11T14:01:00+09:00')),
        TattooBooking::feeText('2026-12-13', 0, $ms('2026-12-13T09:00:00+09:00')),
        TattooBooking::feeText('2026-12-13', $ms('2026-12-13T08:00:00+09:00'), $ms('2026-12-13T09:30:00+09:00')),
      ];
    `);
    expect(fee[0]).toBe("");
    expect(fee[1]).toContain("20％");
    expect(fee[2]).toContain("50％");
    expect(fee[3]).toBe("");
  });

  it("内容も変更できる：元の内容を読み、元の予約を空いているものとして空き時刻を出し、新しい内容で取り直す（院長 11/29）", async () => {
    const day = addDays(nowInClinic().date, 6);
    const c = await open(day);
    await c.patch("/clinic", { tattooLiffId: "1234567890-TaTtOo01" });
    const uid = "U" + "d".repeat(32);
    const out = await h.srv.php(`
      $s = Db::i()->meta('reminderSecrets'); Db::i()->setMeta('reminderSecrets', [...(is_array($s) ? $s : []), 'lineToken' => 'x']);
      foreach (Db::i()->all('tattooRate') as $k => $v) Db::i()->delete('tattooRate', (string) $k);
      Reminder::$transport = fn() => [200, '{}'];
      LineLink::$transport = fn($m, $url, $headers, $body) => [200, json_encode(['sub' => '${uid}'])];
      $base = ['agree' => true, 'kind' => 'tattoo', 'visit' => 'repeat', 'rects' => [[2, 2.5]], 'anesthesia' => 'no', 'name' => '内容 花子', 'kana' => 'ナイヨウ ハナコ', 'birthDate' => '1991-02-03', 'phone' => '09012348888', 'email' => 'n@example.jp', 'date' => '${day}', 'time' => '10:00', 'idToken' => 'me'];
      $r = TattooBooking::book($base, '127.0.0.61');
      $load = TattooBooking::changeLoad('me', $r['bookingId']);
      // 自分の 10:00〜10:05 を空いているものとして、照射20分の空きを数える（元のままだと 10:05 から）
      $free = TattooBooking::withoutBooking('me', $r['bookingId'], fn() => ['slots' => TattooBooking::openTimes(20, false)]);
      $plain = TattooBooking::openTimes(20, false);
      // 内容を変えて（アートメイク・面積を大きく）取り直す
      $ch = TattooBooking::changeFull('me', $r['bookingId'], [...$load['input'], 'kind' => 'artmake', 'rects' => [[5, 6]], 'action' => 'changeFull', 'bookingId' => $r['bookingId'], 'idToken' => 'me'], '');
      $active = array_values(array_map(fn($x) => [$x['memo'], substr($x['startAt'], 11, 5), substr($x['endAt'], 11, 5)], array_filter(Db::i()->all('reservation'), fn($x) => ($x['lineUserId'] ?? '') === '${uid}' && $x['status'] === 'booked')));
      return ['load' => $load, 'free' => $free, 'plain' => $plain, 'ch' => $ch, 'active' => $active, 'mine' => TattooBooking::mine('me')];
    `);
    expect(out.load).toMatchObject({ ok: true, time: "10:00", input: { kind: "tattoo", name: "内容 花子" } });
    expect(out.load.input.idToken).toBeUndefined();
    expect(out.free.slots[day]).toEqual(["10:00"]);
    expect(out.plain[day]).not.toContain("10:00");
    expect(out.ch).toMatchObject({ ok: true, time: "10:00" });
    expect(out.active).toHaveLength(1);
    expect(out.active[0][0]).toContain("アートメイク除去");
    expect(out.active[0][0]).toContain("予約の変更（変更前：");
    expect(out.mine).toHaveLength(1);
  });

  it("メニューにないご希望（その他）は予約にせず、予約申請の受付箱へ入れて手動対応に（院長 12/7）", async () => {
    const day = addDays(nowInClinic().date, 8);
    const c = await open(day);
    await c.patch("/clinic", { tattooLiffId: "1234567890-TaTtOo01" });
    const uid = "U" + "e".repeat(32);
    const out = await h.srv.php(`
      $s = Db::i()->meta('reminderSecrets'); Db::i()->setMeta('reminderSecrets', [...(is_array($s) ? $s : []), 'lineToken' => 'x']);
      foreach (Db::i()->all('tattooRate') as $k => $v) Db::i()->delete('tattooRate', (string) $k);
      $sent = [];
      Reminder::$transport = function ($m, $to, $headers, $body) use (&$sent) { $sent[] = (string) $body; return [200, '{}']; };
      LineLink::$transport = fn() => [200, json_encode(['sub' => '${uid}'])];
      $before = count(Db::i()->all('reservation'));
      $base = ['agree' => true, 'clinicVisit' => 'returning', 'name' => '相談 花子', 'kana' => 'ソウダン ハナコ', 'birthDate' => '1990-01-01', 'phone' => '09012347777', 'email' => 's@example.jp', 'idToken' => 'me', 'requestDate' => '${day}', 'requestTime' => '午前'];
      $noOther = TattooBooking::request([...$base, 'entries' => [['kind' => 'tattoo', 'sameDay' => '有']]], '127.0.0.71');
      $badDay = TattooBooking::request([...$base, 'requestDate' => '2020-01-05', 'entries' => [['kind' => 'other', 'text' => '首のイボ']]], '127.0.0.72');
      $r = TattooBooking::request([...$base, 'entries' => [['kind' => 'other', 'text' => '首のイボを取りたい'], ['kind' => 'tattoo', 'sameDay' => '無', 'part' => '左腕']]], '127.0.0.73');
      $list = Intake::list(30)['items'];
      $mine = array_values(array_filter($list, fn($x) => $x['requestId'] === ($r['requestId'] ?? '')));
      return ['noOther' => $noOther, 'badDay' => $badDay, 'r' => $r, 'resv' => count(Db::i()->all('reservation')) - $before, 'item' => $mine[0] ?? null, 'sent' => implode("\n", $sent)];
    `);
    expect(out.noOther).toMatchObject({ ok: false, error: "invalid" });
    expect(out.noOther.fields).toContain("kind");
    expect(out.badDay.fields).toContain("slot");
    expect(out.r).toMatchObject({ ok: true, lined: true });
    expect(out.resv).toBe(0);
    expect(out.item).toMatchObject({ state: "new", preferredDate: day, name: "相談 花子", visitType: "returning" });
    expect(out.item.wish).toContain("その他：首のイボを取りたい");
    expect(out.item.wish).toContain("タトゥー除去（ご相談のみ）（部位：左腕）");
    expect(out.sent).toContain("ご予約はまだ確定していません");
  });

  it("LINE の中で開いた予約は、本人の LINE を予約と患者に結びつけ、確定の連絡を LINE に送る（メールアドレスも必須）", async () => {
    const day = addDays(nowInClinic().date, 5);
    const c = await open(day);
    await expect(c.patch("/clinic", { tattooLiffId: "abc" })).rejects.toThrow(/LIFF ID の形/);
    await c.patch("/clinic", { tattooLiffId: "1234567890-TaTtOo01" });
    expect((await c.get("/settings")).tattoo.lineUrl).toBe("https://liff.line.me/1234567890-TaTtOo01");
    const uid = "U" + "a".repeat(32);
    const out = await h.srv.php(`
      $s = Db::i()->meta('reminderSecrets'); Db::i()->setMeta('reminderSecrets', [...(is_array($s) ? $s : []), 'lineToken' => 'x']);
      $sent = [];
      Reminder::$transport = function ($m, $to, $headers, $body) use (&$sent) { $sent[] = [$to, (string) $body]; return [200, '{}']; };
      // LINE の ID トークンの確認：予約ページの LIFF のチャネル（1234567890）で、good だけ通す
      LineLink::$transport = function ($m, $url, $headers, $body) use (&$sent) {
        parse_str((string) $body, $q); $sent[] = [$url, 'client=' . ($q['client_id'] ?? '')];
        return ($q['id_token'] ?? '') === 'good' && ($q['client_id'] ?? '') === '1234567890' ? [200, json_encode(['sub' => '${uid}'])] : [400, '{}'];
      };
      $base = ['agree' => true, 'kind' => 'tattoo', 'visit' => 'repeat', 'rects' => [[2, 2.5]], 'anesthesia' => 'no', 'name' => '線 花子', 'kana' => 'セン ハナコ', 'birthDate' => '1991-02-03', 'phone' => '09012340000', 'email' => '', 'date' => '${day}', 'time' => '10:00'];
      $noLine = TattooBooking::book($base, '127.0.0.21');
      $bad = TattooBooking::book([...$base, 'idToken' => 'bad'], '127.0.0.22');
      $r = TattooBooking::book([...$base, 'idToken' => 'good', 'email' => 'sen@example.jp'], '127.0.0.23');
      $res = array_values(array_filter(Db::i()->all('reservation'), fn($x) => ($x['lineUserId'] ?? '') === '${uid}'));
      $pat = Db::i()->get('patient', $res[0]['patientId'] ?? '') ?? [];
      // ページが聞く「友だち追加しているか」：本人の ID トークンで確かめる（確かめられなければ null）
      $friendGood = TattooBooking::friendOf('good');
      $friendBad = TattooBooking::friendOf('bad');
      return ['noLine' => $noLine, 'bad' => $bad, 'r' => $r, 'sent' => $sent, 'resCount' => count($res), 'patLine' => $pat['lineUserId'] ?? null, 'friend' => [$friendGood, $friendBad]];
    `);
    expect(out.noLine).toMatchObject({ ok: false, error: "line_required" });
    expect(out.friend).toEqual([true, null]);
    expect(out.bad).toMatchObject({ ok: false, error: "line_auth" });
    expect(out.r).toMatchObject({ ok: true, lined: true, mailed: false, time: "10:00" });
    expect(out.resCount).toBe(1);
    expect(out.patLine).toBe(uid);
    const push = out.sent.find((x: any) => String(x[0]).includes("/message/push"));
    expect(push[1]).toContain(uid);
    expect(push[1]).toContain("タトゥー除去のご予約を承りました");
    expect(out.sent.some((x: any) => String(x[0]).startsWith("smtp") || String(x[0]).includes("@"))).toBe(false);
  });

  it("リマインドは、タトゥー除去のメニューが入った来院にだけ日曜のご来院の案内を足す", async () => {
    const day = addDays(nowInClinic().date, 5);
    await open(day);
    const out = await h.srv.php(`
      $p = ['name' => '除去 花子'];
      $at = '${day}T10:00:00+09:00';
      return [
        Reminder::compose(['patient' => $p, 'arrivalAt' => $at, 'menuNames' => [], 'menuIds' => ['${MENU}']], 'd1', 'line')['text'],
        Reminder::compose(['patient' => $p, 'arrivalAt' => $at, 'menuNames' => [], 'menuIds' => ['menu-other']], 'd1', 'line')['text'],
      ];
    `);
    expect(out[0]).toContain("【日曜日のご来院について】");
    expect(out[0]).toContain("美容皮膚科予約済の方専用入口");
    expect(out[1]).not.toContain("日曜日のご来院");
  });
});

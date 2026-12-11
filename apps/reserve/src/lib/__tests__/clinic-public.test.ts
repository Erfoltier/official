import { describe, expect, it } from "vitest";
import { withPhp } from "./php/server";

// 他院でも使えるよう、患者向けの表示（院名・診療科・受付日・プライバシーポリシー）は設定から読む
const h = withPhp({ each: true });

describe("患者向けの表示の設定", () => {
  it("保存した院名・診療科・受付曜日・特別診療日が、予約申請フォームの設定と問診票の見出しに出る", async () => {
    const c = await h.srv.as("staff-admin");
    const saved = await c.patch("/clinic", {
      publicName: "テスト皮フ科／美容皮膚科",
      publicNameEn: "Test Dermatology",
      department: "美容皮膚科",
      privacyUrl: "https://example.com/privacy",
      intakeHours: "水曜日\n10:00〜18:30",
      intakeWeekdays: [3, 3],
      intakeSpecialDates: ["2026-11-03"],
    });
    expect(saved.intakeWeekdays).toEqual([3]);
    const page = await fetch(`${h.srv.base}/monshin/`).then((r) => r.text());
    expect(page).toContain("テスト皮フ科／美容皮膚科");
    expect(page).toContain("Test Dermatology");
    expect(await h.srv.php(`return Store::publicInfo()['intakeSpecialDates'];`)).toEqual(["2026-11-03"]);
    // ホームページの月より先の祝日は「仮」で選べる（水曜は入れない・年末年始は入れない・5か月先の月末まで）
    const t = (await h.srv.php(`return HomepageDays::tentativeDates('2026-12-07');`)) as string[];
    expect(t[0]).toBe("2027-01-11");
    expect(t).toContain("2027-02-23");
    expect(t).not.toContain("2027-01-01");
    expect(t).toContain("2027-03-22"); // 春分の日（日曜）の振替休日
    expect(t).not.toContain("2027-03-21"); // 日曜は日曜の予約の仕組み
    // ホームページの「特別診療日の設定」に WordPress の追加機能が書く3か月分（祝日の候補＋手入力の日）
    expect(await h.srv.php(`return HomepageDays::homepageMonths('2026-11-07');`)).toEqual({
      "2026-11": ["2026-11-03", "2026-11-23"], "2026-12": [], "2027-01": ["2027-01-11"],
    });
    const sd = await (await fetch(`${h.srv.base}/monshin/intake-special-days.php`)).json();
    expect(sd.ok).toBe(true);
    expect(Object.keys(sd.months)).toHaveLength(3);
    expect(t.every((d) => ![0, 3].includes(new Date(`${d}T12:00:00+09:00`).getDay()) && d <= "2027-05-31")).toBe(true);
  });

  it("https 以外のアドレスは断る", async () => {
    const c = await h.srv.as("staff-admin");
    await expect(c.patch("/clinic", { privacyUrl: "http://example.com" })).rejects.toThrow();
  });
});

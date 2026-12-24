"use client";

import { useEffect, useState } from "react";
import { CalendarApp } from "@/components/calendar/CalendarApp";
import { isDateString, nowInClinic } from "@/lib/domain/time";

/**
 * 表示する日付は URL の ?date= か今日（日本時間）。
 * 静的書き出しでも動くよう、ブラウザ側で決める
 */
export default function Page() {
  const [date, setDate] = useState<string | null>(null);
  const [bookFor, setBookFor] = useState<string | null>(null);
  useEffect(() => {
    const sp = new URLSearchParams(window.location.search);
    const q = sp.get("date");
    const b = sp.get("book");
    // URL を読めるのは表示後のため、ここで初期化する
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setDate(q && isDateString(q) ? q : nowInClinic().date);
    // 患者画面の「予約を追加」から：この患者の予約を入れる
    if (b && /^[A-Za-z0-9_-]{1,64}$/.test(b)) setBookFor(b);
  }, []);
  return date ? <CalendarApp initialDate={date} bookFor={bookFor} /> : null;
}

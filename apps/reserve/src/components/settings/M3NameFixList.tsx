"use client";

import { useCallback, useEffect, useState } from "react";
import { confirmM3NameFix, fetchM3NameFixes, skipM3NameFix, type M3NameFix } from "@/components/calendar/api";
import styles from "./settings.module.css";

/** 姓と名の間を全角スペース1つに（区切りがなければそのまま） */
const zen = (s: string) => s.trim().replace(/[\s　]+/g, "　");
const split = (s: string) => /^[^　]+　[^　]+$/.test(zen(s));

/**
 * デジカルの氏名の直し（院長 12/16）。拡張機能がデジカルに新規登録した患者は、姓と名の間に全角スペースがなかった。
 * スタッフが姓と名の区切りを確かめて「この氏名で直す」を押すと、LANE RESERVE の氏名・フリガナも直し、拡張機能が次の写しのときにデジカルの氏名を直す
 */
export function M3NameFixList({ notify, fail }: { notify: (t: string) => void; fail: (e: unknown) => void }) {
  const [items, setItems] = useState<M3NameFix[] | null>(null);
  const [edit, setEdit] = useState<Record<string, { name: string; kana: string }>>({});
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    try {
      setItems((await fetchM3NameFixes()).items);
    } catch (e) {
      fail(e);
    }
  }, [fail]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  if (!items || items.length === 0) return null;
  const open = items.filter((x) => x.state === "todo" || x.state === "review");
  const ready = items.filter((x) => x.state === "ready").length;
  const done = items.filter((x) => x.state === "done").length;

  const run = async (fn: () => Promise<unknown>, msg: string) => {
    setBusy(true);
    try {
      await fn();
      notify(msg);
      await load();
    } catch (e) {
      fail(e);
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className={styles.prefRow}>
      <b>デジカルの氏名の直し（確かめる {open.length}人・直す待ち {ready}人・直した {done}人）</b>
      <small>
        拡張機能がデジカルに新規登録した患者は、姓と名の間に全角スペースがありませんでした。姓と名の間にスペースを入れて「この氏名で直す」を押すと、LANE RESERVE の氏名・フリガナも同じに直し、次の写しのときに拡張機能がデジカルの氏名・フリガナを直します。デジカルで手で直した方・直さなくてよい方は「外す」。
      </small>
      {open.length > 0 && (
        <ul className={styles.steps}>
          {open.map((x) => {
            const v = edit[x.patientId] ?? { name: zen(x.name), kana: zen(x.kana) };
            const ok = split(v.name) && split(v.kana);
            const set = (k: "name" | "kana", s: string) => setEdit((m) => ({ ...m, [x.patientId]: { ...v, [k]: s } }));
            return (
              <li key={x.patientId}>
                <span>患者番号 {x.chartNo}</span>{" "}
                <input className={styles.input} style={{ width: "auto", flex: "0 1 10em" }} value={v.name} onChange={(e) => set("name", e.target.value)} aria-label="氏名" />{" "}
                <input className={styles.input} style={{ width: "auto", flex: "0 1 12em" }} value={v.kana} onChange={(e) => set("kana", e.target.value)} aria-label="フリガナ" />{" "}
                <button className={styles.btn} disabled={busy || !ok} onClick={() => void run(() => confirmM3NameFix(x.patientId, v.name, v.kana), "直す待ちにしました")}>
                  この氏名で直す
                </button>{" "}
                <button
                  className={styles.btn}
                  disabled={busy}
                  onClick={() => {
                    if (window.confirm("この患者を一覧から外します（デジカルには何もしません）。よろしいですか？")) void run(() => skipM3NameFix(x.patientId), "一覧から外しました");
                  }}
                >
                  外す
                </button>
                {!ok && <small> 姓と名の間にスペースを入れてください</small>}
                {x.state === "review" && x.reason && <small> 前回直せませんでした：{x.reason}</small>}
              </li>
            );
          })}
        </ul>
      )}
    </div>
  );
}

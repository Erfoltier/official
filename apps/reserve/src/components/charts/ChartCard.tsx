"use client";

import type { ReactNode } from "react";
import type { ChartEntry } from "@/lib/domain/types";
import { RichText } from "@/components/richtext/RichText";
import styles from "./charts.module.css";

const stamp = (iso: string) =>
  new Date(iso).toLocaleString("ja-JP", { timeZone: "Asia/Tokyo", month: "numeric", day: "numeric", hour: "2-digit", minute: "2-digit" });

/** カルテ1件の表示 */
export function ChartCard({ entry: c, actions, compact }: { entry: ChartEntry; actions?: ReactNode; compact?: boolean }) {
  // 施術歴の表の中：書いた中身をぱっと見られるように全部出す（院長 12/24。押すとカルテの画面）
  if (compact) {
    const drugs = c.drugs.map((d) => `${d.name}${d.amount ? ` ${d.amount}` : ""}${d.lot ? `（Lot ${d.lot}）` : ""}`).join("、");
    const lines: [string, ReactNode][] = [];
    if (c.settings) lines.push(["条件", <span key="s" className={styles.pre}>{c.settings}</span>]);
    if (drugs) lines.push(["薬剤", drugs]);
    if (c.anesthesia) lines.push(["麻酔", c.anesthesia]);
    if (c.findings) lines.push(["所見", <RichText key="f" value={c.findings} />]);
    if (c.nextPlan) lines.push(["次回", c.nextPlan]);
    return (
      <article className={styles.card} data-compact>
        <strong>🩺 {c.treatment}</strong>
        {c.area && <span className={styles.muted}>　{c.area}</span>}
        {c.operator && <span className={styles.muted}>　施術：{c.operator}</span>}
        {lines.length > 0 && (
          <dl className={styles.facts}>
            {lines.map(([k, v]) => (
              <div key={k}>
                <dt>{k}</dt>
                <dd>{v}</dd>
              </div>
            ))}
          </dl>
        )}
      </article>
    );
  }
  const rows: [string, ReactNode][] = [];
  if (c.area) rows.push(["部位", c.area]);
  if (c.settings) rows.push(["条件", <span key="s" className={styles.pre}>{c.settings}</span>]);
  if (c.drugs.length > 0)
    rows.push([
      "薬剤",
      <ul key="d" className={styles.drugs}>
        {c.drugs.map((d, i) => (
          <li key={i}>
            {d.name}
            {d.amount && <span>　{d.amount}</span>}
            {d.lot && <span className={styles.lot}>　Lot {d.lot}</span>}
          </li>
        ))}
      </ul>,
    ]);
  if (c.anesthesia) rows.push(["麻酔", c.anesthesia]);
  if (c.findings) rows.push(["所見・経過", <RichText key="f" value={c.findings} />]);
  if (c.nextPlan) rows.push(["次回", c.nextPlan]);
  return (
    <article className={styles.card} data-compact={compact || undefined}>
      <div className={styles.cardHead}>
        <strong>{c.treatment}</strong>
        {c.operator && <span className={styles.muted}>施術：{c.operator}</span>}
        {actions && <span className={styles.cardActions}>{actions}</span>}
      </div>
      {rows.length > 0 && (
        <dl className={styles.facts}>
          {rows.map(([k, v]) => (
            <div key={k}>
              <dt>{k}</dt>
              <dd>{v}</dd>
            </div>
          ))}
        </dl>
      )}
      {!compact && (
        <p className={styles.byline}>
          記入：{c.createdBy?.name ?? "—"}（{stamp(c.createdAt)}）
          {c.updatedAt && `　変更：${c.updatedBy?.name ?? "—"}（${stamp(c.updatedAt)}）`}
        </p>
      )}
    </article>
  );
}

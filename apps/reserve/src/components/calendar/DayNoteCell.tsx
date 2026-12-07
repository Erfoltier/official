"use client";

import { useState } from "react";
import styles from "./calendar.module.css";

/** Todaysメモ・出勤スタッフの1マス（タップで書く。枠の外に出るか Ctrl+Enter で保存、Esc で取り消し） */
export function DayNoteCell({ laneName, text, onSave, kind = "note" }: { laneName: string; text: string; onSave?: (text: string) => Promise<boolean>; kind?: "note" | "staff" }) {
  const label = kind === "staff" ? "出勤スタッフ" : "Todaysメモ";
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState(text);
  const [saving, setSaving] = useState(false);
  const save = async () => {
    if (!onSave || draft.trim() === text.trim()) {
      setEditing(false);
      return;
    }
    setSaving(true);
    const ok = await onSave(draft);
    setSaving(false);
    if (ok) setEditing(false);
  };
  if (editing) {
    return (
      <div className={styles.noteCell}>
        <textarea
          className={styles.noteInput}
          value={draft}
          autoFocus
          disabled={saving}
          maxLength={kind === "staff" ? 100 : 1000}
          rows={kind === "staff" ? 1 : 3}
          aria-label={`${laneName}の${label}`}
          placeholder={kind === "staff" ? "出勤するスタッフの名前（休みの日は空のまま）" : "今日の注意点など"}
          onChange={(e) => setDraft(e.target.value)}
          onBlur={save}
          onKeyDown={(e) => {
            if (e.key === "Escape") {
              setDraft(text);
              setEditing(false);
            } else if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) {
              e.preventDefault();
              void save();
            }
          }}
        />
      </div>
    );
  }
  return (
    <div className={styles.noteCell}>
      <button
        type="button"
        className={styles.noteText}
        data-kind={kind}
        data-empty={!text || undefined}
        disabled={!onSave}
        title={text || undefined}
        aria-label={`${laneName}の${label}${text ? "を編集" : "を入力"}`}
        onClick={() => {
          setDraft(text);
          setEditing(true);
        }}
      >
        {text || "＋"}
      </button>
    </div>
  );
}

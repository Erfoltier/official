"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import type { Patient } from "@/lib/domain/types";
import { ApiError, createPatient, fetchPatientsByPhotoDays, searchPatients, type PhotoDaysItem } from "@/components/calendar/api";
import styles from "./patients.module.css";
import { patientPath } from "@/lib/paths";

/** 患者の検索・一覧。検索語が空のときは最近登録・更新した患者を出す */
export function PatientsApp() {
  const [query, setQuery] = useState("");
  const [items, setItems] = useState<Patient[] | null>(null);
  const router = useRouter();
  /** 新規登録の入力（開いているときだけ） */
  const [draft, setDraft] = useState<{ name: string; kana: string; birthDate: string; phone: string } | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  /** 経過写真回数絞り込み（開いているときだけ）。回数＝写真を撮った日の数。期間は全期間か直近○か月 */
  const [photo, setPhoto] = useState<{ min: string; all: boolean; months: string } | null>(null);
  const [photoItems, setPhotoItems] = useState<PhotoDaysItem[] | null>(null);
  const [photoBusy, setPhotoBusy] = useState(false);
  const photoMin = Number(photo?.min);
  const photoMonths = Number(photo?.months);
  const photoValid = !!photo && Number.isInteger(photoMin) && photoMin >= 1 && (photo.all || (Number.isInteger(photoMonths) && photoMonths >= 1 && photoMonths <= 600));
  const runPhoto = async () => {
    if (!photo || !photoValid) return;
    setPhotoBusy(true);
    try {
      setPhotoItems(await fetchPatientsByPhotoDays(photoMin, photo.all ? 0 : photoMonths));
    } catch {
      setPhotoItems([]);
    } finally {
      setPhotoBusy(false);
    }
  };

  const register = async () => {
    if (!draft || !draft.name.trim()) return;
    setSaving(true);
    setError(null);
    try {
      const p = await createPatient({
        name: draft.name.trim(),
        kana: draft.kana.trim() || undefined,
        birthDate: draft.birthDate || undefined,
        phone: draft.phone.trim() || undefined,
      });
      // 登録したら患者画面へ（住所・メモ・注意事項などはそこで入れる）
      router.push(patientPath(p.id));
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "登録できませんでした");
      setSaving(false);
    }
  };

  useEffect(() => {
    const ac = new AbortController();
    const t = setTimeout(() => searchPatients(query, ac.signal).then(setItems, () => {}), query ? 200 : 0);
    return () => {
      clearTimeout(t);
      ac.abort();
    };
  }, [query]);

  return (
    <div className={styles.page} data-ui-zoom>
      <header className={styles.pageHead}>
        <Link href="/" className={styles.back}>
          ← カレンダーへ
        </Link>
        <h1>患者</h1>
        <button
          type="button"
          className={draft ? styles.btn : styles.primary}
          style={{ marginLeft: "auto" }}
          onClick={() => {
            // 検索欄に名前を入れていたら、それを氏名に入れておく（番号・電話での検索のときは空）
            const q = query.trim();
            setDraft(draft ? null : { name: /\d/.test(q) ? "" : q, kana: "", birthDate: "", phone: "" });
            setError(null);
          }}
        >
          {draft ? "キャンセル" : "＋新規登録"}
        </button>
      </header>
      {draft && (
        <form
          className={styles.newPatientBox}
          onSubmit={(e) => {
            e.preventDefault();
            void register();
          }}
        >
          <div className={styles.grid2}>
            <label className={styles.field}>
              <span>氏名（必須）</span>
              <input className={styles.input} value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} autoFocus required />
            </label>
            <label className={styles.field}>
              <span>フリガナ</span>
              <input className={styles.input} value={draft.kana} onChange={(e) => setDraft({ ...draft, kana: e.target.value })} />
            </label>
            <label className={styles.field}>
              <span>生年月日</span>
              <input className={styles.input} type="date" value={draft.birthDate} onChange={(e) => setDraft({ ...draft, birthDate: e.target.value })} />
            </label>
            <label className={styles.field}>
              <span>電話番号</span>
              <input className={styles.input} type="tel" value={draft.phone} onChange={(e) => setDraft({ ...draft, phone: e.target.value })} />
            </label>
          </div>
          {error && <div className={styles.alert}>{error}</div>}
          <div className={styles.newPatientActions}>
            <span className={styles.muted}>登録すると患者画面が開きます。住所・メモ・注意事項などはそこで入力できます。</span>
            <button type="submit" className={styles.primary} disabled={saving || !draft.name.trim()}>
              {saving ? "登録中…" : "登録"}
            </button>
          </div>
        </form>
      )}
      <input
        className={styles.input}
        value={query}
        onChange={(e) => setQuery(e.target.value)}
        placeholder="氏名・フリガナ・ローマ字・診察券／M3番号・電話・予約申請IDで検索"
        aria-label="患者を検索"
        autoFocus
      />
      <div className={styles.photoSearch}>
        {photo ? (
          <form
            className={styles.photoForm}
            onSubmit={(e) => {
              e.preventDefault();
              void runPhoto();
            }}
          >
            <span>経過写真</span>
            <input className={styles.input} style={{ width: "5em" }} type="number" min={1} inputMode="numeric" value={photo.min} onChange={(e) => setPhoto({ ...photo, min: e.target.value })} aria-label="経過写真の回数" />
            <span>回以上</span>
            <select className={styles.input} style={{ width: "auto" }} value={photo.all ? "all" : "recent"} onChange={(e) => setPhoto({ ...photo, all: e.target.value === "all" })} aria-label="期間">
              <option value="all">全期間</option>
              <option value="recent">直近</option>
            </select>
            {!photo.all && (
              <>
                <input className={styles.input} style={{ width: "5em" }} type="number" min={1} max={600} inputMode="numeric" value={photo.months} onChange={(e) => setPhoto({ ...photo, months: e.target.value })} aria-label="直近の月数" />
                <span>か月</span>
              </>
            )}
            <button type="submit" className={styles.primary} disabled={!photoValid || photoBusy}>
              {photoBusy ? "探しています…" : "探す"}
            </button>
            <button
              type="button"
              className={styles.btn}
              onClick={() => {
                setPhoto(null);
                setPhotoItems(null);
              }}
            >
              閉じる
            </button>
          </form>
        ) : (
          <button type="button" className={styles.btn} onClick={() => setPhoto({ min: "3", all: true, months: "12" })}>
            経過写真回数絞り込み
          </button>
        )}
      </div>
      {photoItems ? (
        <>
          <p className={styles.muted}>
            経過写真が{photoMin}回以上の患者（{photo?.all ? "全期間" : `直近${photoMonths}か月`}・多い順・{photoItems.length}人）。同じ日に何枚撮っても1回と数えます
          </p>
          <ul className={styles.list}>
            {photoItems.map(({ patient: p, days, firstDate, lastDate }) => (
              <li key={p.id}>
                {/* 絞り込んだ一覧を残したまま見比べられるよう、患者は新しいタブで開く */}
                <Link href={patientPath(p.id)} target="_blank" rel="noopener">
                  <span className={styles.listName}>
                    {p.caution && <span className={styles.caution}>!</span>}
                    {p.name}
                  </span>
                  <span className={styles.muted}>{p.kana}</span>
                  <span className={styles.photoDays}>{days}回</span>
                  <span className={styles.muted}>
                    {firstDate.replace(/-/g, "/")}〜{lastDate.replace(/-/g, "/")}
                  </span>
                </Link>
              </li>
            ))}
            {photoItems.length === 0 && <li className={styles.muted}>該当する患者がいません</li>}
          </ul>
        </>
      ) : (
      <>
      <p className={styles.muted}>{query ? "検索結果" : "最近登録・更新した患者"}</p>
      <ul className={styles.list}>
        {items?.map((p) => (
          <li key={p.id}>
            <Link href={patientPath(p.id)}>
              <span className={styles.listName}>
                {p.caution && <span className={styles.caution}>!</span>}
                {p.name}
              </span>
              <span className={styles.muted}>
                {p.kana}
                {p.nameAlt && ` / ${p.nameAlt}`}
              </span>
              <span className={styles.muted}>
                診察券 {p.chartNo}
                {p.m3ChartNo && `・M3 ${p.m3ChartNo}`}
              </span>
              {p.lineUserId && <span className={styles.lineBadge}>LINE</span>}
            </Link>
          </li>
        ))}
        {items && items.length === 0 && <li className={styles.muted}>該当する患者がいません</li>}
      </ul>
      </>
      )}
    </div>
  );
}

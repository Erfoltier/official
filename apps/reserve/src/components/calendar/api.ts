import type { DeviceLink, DeviceLinksStatus, DeviceOptions, PhotoInboxItem, AuditEntry, ChartEntry, Questionnaire, ConsentRecord, ConsentTemplate, ConsentTemplateWithHtml, ConsentView, DayBundle, Estimate, EstimateLine, EstimateView, Lane, PriceItem, PriceList, MergePreview, Menu, Patient, PatientDetail, PatientFile, Product, Reservation, Stage, StaffPublic, StaffRole } from "@/lib/domain/types";
import { METHOD_OVERRIDE, apiUrl, withBase } from "@/lib/paths";
import { applyTheme } from "@/lib/theme";
import { loadDay, saveDay, type OfflineBundle } from "@/lib/offline";

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string,
    message: string,
  ) {
    super(message);
  }
}

async function call<T>(path: string, init?: RequestInit): Promise<T> {
  const method = (init?.method ?? "GET").toUpperCase();
  const override = METHOD_OVERRIDE && ["PUT", "PATCH", "DELETE"].includes(method);
  if (method !== "GET" && offlinePreview() && !path.startsWith("/api/v1/auth/")) {
    throw new ApiError(409, "offline_preview", "確認用の表示（ダウンロードした予約表）では変更できません。「通常の予約表に戻る」を押してください");
  }
  const res = await fetch(apiUrl(path), {
    ...init,
    method: override ? "POST" : method,
    cache: "no-store",
    credentials: "same-origin",
    headers: {
      "Content-Type": "application/json",
      ...(override && { "X-HTTP-Method-Override": method }),
      ...init?.headers,
    },
  });
  const body = res.status === 204 ? {} : await res.json().catch(() => ({}));
  if ((res.status === 401 || res.status === 403) && body.error === "login_required") {
    // ログインが切れていたらログイン画面へ（戻り先を付ける）
    const next = window.location.pathname + window.location.search;
    window.location.replace(withBase(`/login/?next=${encodeURIComponent(next)}`));
    return new Promise<T>(() => {});
  }
  if (!res.ok) {
    throw new ApiError(res.status, body.error ?? "error", body.message ?? "通信に失敗しました");
  }
  return body as T;
}

/** 受付メモ（その日の進行状況など。患者情報のメモとは別）を書き換える（空で消す） */
export function putReceptionNote(date: string, patientId: string, text: string): Promise<{ text: string }> {
  return call(`/api/v1/reception-notes/${encodeURIComponent(date)}/${encodeURIComponent(patientId)}`, { method: "PUT", body: JSON.stringify({ text }) });
}

/** Todaysメモを書き換える（空で消す） */
export function putDayNote(date: string, laneId: string, text: string): Promise<{ text: string }> {
  return call(`/api/v1/day-notes/${encodeURIComponent(date)}/${encodeURIComponent(laneId)}`, { method: "PUT", body: JSON.stringify({ text }) });
}

/** 出勤スタッフを書き換える（空で消す）。名前があるレーンだけ自動の予約で使う */
export function putDayStaff(date: string, laneId: string, text: string): Promise<{ text: string }> {
  return call(`/api/v1/day-staff/${encodeURIComponent(date)}/${encodeURIComponent(laneId)}`, { method: "PUT", body: JSON.stringify({ text }) });
}

/** 整った控え（バックアップ）をサーバーに作る（院長・管理者） */
export function createBackup(): Promise<{ file: string; bytes: number; integrity: string }> {
  return call(`/api/v1/admin/backup`, { method: "POST", body: JSON.stringify({ confirm: "BACKUP" }) });
}

export interface LocalBackupStatus {
  dataAt: string | null;
  /** 最後にデータを保存してから何日たったか */
  dataDays: number | null;
  photosAt: string | null;
  photos: { count: number; bytes: number; newCount: number; newBytes: number };
}

export interface DayPdfSettings {
  enabled: boolean;
  to: string;
  weekdays: number[];
  holidays: boolean;
  passwordSet: boolean;
  qpdf: boolean;
  lastSent: { date: string; at: string; count: number } | null;
}

export interface BackupStatus {
  aws: { label: string; count?: number; latest?: string | null; latestStatus?: string | null; oldest?: string | null; error?: boolean }[] | null;
  server: { count: number; latest: string | null; oldest: string | null };
  /** 手動で作ったバックアップの履歴（新しい順） */
  manual: { at: string; kind: "server" | "pc"; by: string; detail: string }[];
}

/** バックアップの状況：AWS の毎日の控え（東京・大阪）とサーバー内の控え（院長・管理者） */
export function fetchBackupStatus(refresh = false): Promise<BackupStatus> {
  return call(`/api/v1/admin/backups${refresh ? "?refresh=1" : ""}`);
}

/** 診療日の予約表 PDF（院長・管理者） */
export function fetchDayPdf(): Promise<DayPdfSettings> {
  return call(`/api/v1/admin/day-pdf`);
}

export function saveDayPdf(body: { enabled?: boolean; to?: string; password?: string }): Promise<DayPdfSettings> {
  return call(`/api/v1/admin/day-pdf`, { method: "PUT", body: JSON.stringify(body) });
}

export function testDayPdf(): Promise<{ sent: boolean; reason: string | null; count?: number }> {
  return call(`/api/v1/admin/day-pdf/test`, { method: "POST", body: "{}" });
}

/** 院のパソコンに保存した控えの状況（院長・管理者） */
export function fetchLocalBackup(): Promise<LocalBackupStatus> {
  return call(`/api/v1/admin/local-backup`);
}

/** 予約・患者などの控えを、合言葉で暗号化したファイルとしてパソコンに保存する（ブラウザのダウンロード） */
export async function downloadLocalBackup(passphrase: string): Promise<void> {
  const res = await fetch(apiUrl(`/api/v1/admin/local-backup/data`), {
    method: "POST",
    cache: "no-store",
    credentials: "same-origin",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ passphrase }),
  });
  if (!res.ok) {
    const body = await res.json().catch(() => ({}));
    throw new ApiError(res.status, body.error ?? "error", body.message ?? "バックアップを作成できませんでした");
  }
  const name = /filename="([^"]+)"/.exec(res.headers.get("content-disposition") ?? "")?.[1] ?? "lane-reserve.lrbk";
  const url = URL.createObjectURL(await res.blob());
  const a = document.createElement("a");
  a.href = url;
  a.download = name;
  a.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

/** 写真などの控え（tar）のダウンロード先。onlyNew で前回の保存から増えた分だけ */
export function localPhotosUrl(onlyNew: boolean): string {
  return apiUrl(`/api/v1/admin/local-backup/photos${onlyNew ? "?new=1" : ""}`);
}

export interface StorageStats {
  external: boolean;
  inDb: number;
  inDbBytes: number;
  files: number;
  fileBytes: number;
  dbBytes: number | null;
}

/** 写真などの置き場所の状況（院長・管理者） */
export function fetchStorage(): Promise<StorageStats> {
  return call(`/api/v1/admin/storage`);
}

/** DB の表に残っている写真などを、data/blobs/ のファイルへ少し移す（1回15秒まで。残りがあれば繰り返し呼ぶ） */
export function moveStorage(): Promise<{ moved: number; movedBytes: number; left: number; stats: StorageStats }> {
  return call(`/api/v1/admin/storage/move`, { method: "POST", body: JSON.stringify({ confirm: "MOVE" }) });
}

/** 写真を移したあとの空き領域を詰めて、DB ファイルを小さくする */
export function compactStorage(): Promise<{ before: number; after: number; stats: StorageStats }> {
  return call(`/api/v1/admin/storage/compact`, { method: "POST", body: JSON.stringify({ confirm: "COMPACT" }) });
}

/** 結びついている問診票を、患者の空いている欄へ写し直す（院長・管理者） */
export type MonshinType = "text" | "textarea" | "date" | "tel" | "email" | "choice" | "multi";
export interface MonshinQuestion {
  id?: string;
  label: string;
  type: MonshinType;
  required: boolean;
  options: string[];
}
export interface MonshinForm {
  title: string;
  intro: string;
  done: string;
  questions: MonshinQuestion[];
}

/** 患者が入力する問診票の質問（院長・管理者） */
export function fetchMonshinForm(): Promise<{ form: MonshinForm; defaults: MonshinForm; enabled: boolean; url: string }> {
  return call(`/api/v1/monshin/form`);
}

export function saveMonshinForm(form: MonshinForm): Promise<MonshinForm> {
  return call(`/api/v1/monshin/form`, { method: "POST", body: JSON.stringify(form) });
}

export interface LineLinkSettings {
  liffId: string;
  loginChannelId: string;
  secretConfigured: boolean;
  tokenConfigured: boolean;
  liffUrl: string;
}

/** LINE の問診票連携（院長・管理者）。チャネルシークレットは送るだけで、読み出せない */
export function fetchLineLink(): Promise<LineLinkSettings> {
  return call(`/api/v1/line-link`);
}

export function saveLineLink(body: { liffId?: string; loginChannelId?: string; channelSecret?: string }): Promise<LineLinkSettings> {
  return call(`/api/v1/line-link`, { method: "POST", body: JSON.stringify(body) });
}

export interface AccessLogEntry {
  at: string;
  staffId?: string;
  staffName: string;
  action: string;
  target: string;
  patientId?: string;
  patientName?: string;
  chartNo?: string;
}

/** 閲覧の記録（院長・管理者）。見たことも操作の記録に残る */
export function fetchAccessLog(from: string, to: string): Promise<{ items: AccessLogEntry[]; total: number }> {
  return call(`/api/v1/access-log?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`);
}

/** これまでに取り込んだ問診票の質問の見出し（回答の中身は含まない） */
export function fetchMonshinHeadings(): Promise<{ items: { label: string; count: number; type: MonshinType }[] }> {
  return call(`/api/v1/monshin/headings`);
}

/** 問診票の回答の CSV の取り出し口（院長・管理者。開くとダウンロードされ、操作の記録に残る） */
export function questionnaireCsvUrl(from: string, to: string): string {
  return apiUrl(`/api/v1/questionnaires/export?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`);
}

export function refillQuestionnaires(): Promise<{ questionnaires: number; patients: number }> {
  return call(`/api/v1/questionnaires/refill`, { method: "POST", body: "{}" });
}

export function relinkQuestionnaires(): Promise<{ checked: number; linked: number; patients: number }> {
  return call(`/api/v1/questionnaires/relink`, { method: "POST", body: "{}" });
}

/**
 * 1日の予約表。つながらないとき（ネット・サーバーの停止）は、許可された端末に置いた控えを返す（offlineSavedAt 付き。見るだけ）
 */
export async function fetchDay(date: string, signal?: AbortSignal): Promise<OfflineBundle> {
  if (offlinePreview()) {
    const cached = await loadDay(date).catch(() => null);
    if (!cached) throw new ApiError(404, "offline_missing", `${date.slice(5).replace("-", "/")} の予約表は、この端末にダウンロードしていません（今日〜7日先だけ）`);
    return { ...cached, offlinePreview: true };
  }
  try {
    const d = await fetchDayRaw(date, signal);
    applyTheme(d.clinic.theme);
    void saveDay(d).catch(() => {});
    return d;
  } catch (err) {
    const down = err instanceof TypeError || (err instanceof ApiError && (err.status >= 500 || err.status === 0));
    if (down) {
      const cached = await loadDay(date).catch(() => null);
      if (cached) return cached;
    }
    throw err;
  }
}

/** 設定 → バックアップ の「ダウンロードした予約表を見る」から開いたとき（?offline=1）：つながっていても端末の予約表だけを見せる */
export function offlinePreview(): boolean {
  return typeof window !== "undefined" && new URLSearchParams(window.location.search).get("offline") === "1";
}

/** 控えを使わず、サーバーから読む（端末に置く控えの読み直し用） */
export function fetchDayOnline(date: string): Promise<DayBundle> {
  return fetchDayRaw(date);
}

function fetchDayRaw(date: string, signal?: AbortSignal): Promise<DayBundle> {
  return call(`/api/v1/day?date=${encodeURIComponent(date)}`, { signal });
}

export function patchReservation(
  id: string,
  body: Partial<Pick<Reservation, "laneId" | "startAt" | "endAt" | "status" | "memo" | "menuIds" | "requestId" | "stageId" | "stageText">> & {
    version: number;
    /** 状態を変えた時刻（その日の0時からの分）。省略すると今の時刻 */
    stageMin?: number;
  },
): Promise<Reservation> {
  return call(`/api/v1/reservations/${encodeURIComponent(id)}`, {
    method: "PATCH",
    body: JSON.stringify(body),
  });
}

export function postReservation(body: {
  patientId: string;
  laneId: string;
  menuIds: string[];
  startAt: string;
  endAt: string;
  memo?: string;
  requestId?: string;
}): Promise<Reservation> {
  return call(`/api/v1/reservations`, { method: "POST", body: JSON.stringify(body) });
}

export async function searchPatients(q: string, signal?: AbortSignal): Promise<Patient[]> {
  const r = await call<{ items: Patient[] }>(`/api/v1/patients?q=${encodeURIComponent(q)}`, { signal });
  return r.items;
}

export interface PhotoDaysItem {
  patient: Patient;
  /** 写真を撮った日の数（同じ日に何枚撮っても1日） */
  days: number;
  firstDate: string;
  lastDate: string;
}

/** 写真を撮った日が min 日以上の患者（多い順）。months=0 は全期間、1 以上は直近 months か月 */
export async function fetchPatientsByPhotoDays(min: number, months: number, signal?: AbortSignal): Promise<PhotoDaysItem[]> {
  const r = await call<{ items: PhotoDaysItem[] }>(`/api/v1/patients/photo-days?min=${min}&months=${months}`, { signal });
  return r.items;
}

export interface ReservationHistoryItem {
  at: string;
  /** create＝登録、update＝変更、cancel＝キャンセル・来院なし、restore＝予約に戻す、legacy＝この仕組みより前の記録（前後の値なし） */
  action: "create" | "update" | "cancel" | "restore" | "legacy";
  by?: { id: string; name: string };
  /** 変えた端末の名前（設定 → スタッフ → 登録した端末） */
  device?: string;
  changes?: { label: string; from?: string; to?: string }[];
  /** legacy のときの記録の文（例：予約を変更（時間・レーン）） */
  note?: string;
}

/** 予約の変更履歴（新しい順） */
export async function fetchReservationHistory(id: string): Promise<ReservationHistoryItem[]> {
  return (await call<{ items: ReservationHistoryItem[] }>(`/api/v1/reservations/${encodeURIComponent(id)}/history`)).items;
}

export function createPatient(body: {
  name: string;
  kana?: string;
  nameAlt?: string;
  phone?: string;
  chartNo?: string;
  m3ChartNo?: string;
  birthDate?: string;
  sex?: "female" | "male" | "other";
}): Promise<Patient> {
  return call(`/api/v1/patients`, { method: "POST", body: JSON.stringify(body) });
}

export interface SettingsData {
  clinic: DayBundle["clinic"];
  lanes: Lane[];
  menus: Menu[];
  products: Product[];
  stages: Stage[];
  /** ホームページの「特別診療日」から読んだ日（1日1回、サーバーが読む） */
  homepageDays?: HomepageDays;
  /** オンラインカウンセリングの Web 予約ページのアドレス・メールを送れるか */
  onlineCs?: { url: string; mail: boolean };
  /** タトゥー・アートメイク除去（日曜）の Web 予約ページのアドレス */
  tattoo?: { url: string; lineUrl?: string; preview?: string; sheet?: { at: string; errorAt: string; error: string } };
}

export interface HomepageDays {
  url?: string;
  at?: string;
  checkedAt?: string;
  dates?: string[];
  upcoming?: string[];
  skipped?: string[];
  error?: string;
}

export function fetchSettings(): Promise<SettingsData> {
  return call<SettingsData>(`/api/v1/settings`).then((s) => {
    applyTheme(s.clinic.theme);
    return s;
  });
}

export function saveLane(id: string | null, body: Partial<Pick<Lane, "name" | "shortName" | "active">>): Promise<Lane> {
  return id
    ? call(`/api/v1/lanes/${encodeURIComponent(id)}`, { method: "PATCH", body: JSON.stringify(body) })
    : call(`/api/v1/lanes`, { method: "POST", body: JSON.stringify(body) });
}

export function saveMenu(id: string | null, body: Partial<Omit<Menu, "id" | "order">>): Promise<Menu> {
  return id
    ? call(`/api/v1/menus/${encodeURIComponent(id)}`, { method: "PATCH", body: JSON.stringify(body) })
    : call(`/api/v1/menus`, { method: "POST", body: JSON.stringify(body) });
}

export async function reorder(kind: "lanes" | "menus" | "products" | "stages", ids: string[]): Promise<void> {
  await call(`/api/v1/${kind}/reorder`, { method: "POST", body: JSON.stringify({ ids }) });
}

export type PatientUpdate = Partial<
  Pick<
    Patient,
    "name" | "kana" | "nameAlt" | "phone" | "email" | "postalCode" | "address" | "sex" | "chartNo" | "m3ChartNo" | "birthDate" | "caution" | "cautionNote" | "memo" | "history" | "medications" | "questionnaireOther" | "reminderOptOut"
  >
> & { contactPref?: "auto" | "line" | "email" | "none" };

// ---- リマインド ----

export interface IntakeItem {
  requestId: string;
  receivedAt: string;
  visitType: "initial" | "returning" | "counseling";
  /** カウンセリング（ゼオスキン）のときのシミクレールの注文番号 */
  orderNo?: string;
  email?: string;
  preferredDate: string;
  timePreference: string;
  timeNote: string;
  name: string;
  kana: string;
  birthDate: string;
  gender: string;
  phone: string;
  wish: string;
  area: string;
  notes: string;
  /** 予約登録の画面に流し込む文面 */
  message: string;
  /** new＝未対応・booked＝カレンダーに予約あり・done＝済み（Airなど）・skip＝見送り */
  state: "new" | "booked" | "cancelled" | "done" | "skip";
  reservation: { id: string; startAt: string } | null;
  handledBy: string | null;
  /** 申請IDのメモはないが、カナ（氏名）と電話（生年月日）が合う予約があった（推定） */
  guessed?: boolean;
}

/** LINE 予約フォームの申請の受付箱 */
export function fetchIntake(days = 30): Promise<{ items: IntakeItem[]; days: number; available: boolean }> {
  return call(`/api/v1/intake?days=${days}`);
}

export function markIntake(requestId: string, action: "done" | "skip" | null): Promise<{ requestId: string; state: string }> {
  return call(`/api/v1/intake/${encodeURIComponent(requestId)}/mark`, { method: "POST", body: JSON.stringify({ action }) });
}

export interface ReviewPatient {
  id: string;
  name: string;
  kana: string;
  similar?: { id: string; name: string; kana?: string; chartNo?: string }[];
}

/** 要確認の患者（自動予約などで新しく登録し、似た患者がほかにいる人） */
export function fetchReviewPatients(): Promise<{ items: ReviewPatient[] }> {
  return call("/api/v1/admin/review-patients");
}

/** 「要確認」の印を外す */
export function markPatientReviewed(id: string): Promise<Patient> {
  return call(`/api/v1/patients/${encodeURIComponent(id)}/reviewed`, { method: "POST", body: "{}" });
}

export interface ReminderSettings {
  enabled: boolean;
  /** 送る回：何日前（0＝当日）の何時。最大3回 */
  rounds: { daysBefore: number; time: string }[];
  useLine: boolean;
  useEmail: boolean;
  fromEmail: string;
  fromName: string;
  replyTo: string;
  /** メールの送信サーバー（SMTP）。空ならメールは送れない */
  smtpHost: string;
  smtpPort: number;
  smtpUser: string;
  smtpPasswordSet: boolean;
  lineReserve: number;
  template: string;
  defaultTemplate: string;
  lineConfigured: boolean;
  lineRemaining: number | null;
  lastRun: { at: string; rounds: Record<string, Record<string, number>> } | null;
  /** サーバーの cron が最後に動いた日時（なければ cron が未設定） */
  cronSeenAt: string | null;
}

export function fetchReminderSettings(): Promise<ReminderSettings> {
  return call("/api/v1/admin/reminders");
}

export function testReminderMail(to: string): Promise<{ ok: boolean }> {
  return call("/api/v1/admin/reminders/test-mail", { method: "POST", body: JSON.stringify({ to }) });
}

export function linkLinesFromRequests(): Promise<{ linked: number }> {
  return call("/api/v1/admin/reminders/link-lines", { method: "POST", body: "{}" });
}

export function saveReminderSettings(body: Partial<Omit<ReminderSettings, "defaultTemplate" | "lineConfigured" | "lineRemaining" | "lastRun" | "cronSeenAt" | "smtpPasswordSet">> & { lineToken?: string; smtpPassword?: string }): Promise<ReminderSettings> {
  return call("/api/v1/admin/reminders", { method: "PUT", body: JSON.stringify(body) });
}

export interface ReminderPreview {
  date: string;
  lineRemaining: number | null;
  count: { sent: number; pending: number; failed: number; noMethod: number };
  items: { time: string; patientId: string; name: string; status: "sent" | "pending" | "failed"; method: "line" | "email" | null; at: string | null; line: boolean; email: string | null; why: string[] }[];
}

/** 送らずに、その日の来院ごとの送り先（LINE・メール・なし）を見る */
export function previewReminders(date: string): Promise<ReminderPreview> {
  return call(`/api/v1/admin/reminders/preview?date=${encodeURIComponent(date)}`);
}

export function runRemindersNow(): Promise<{ ran: boolean; reason?: string; rounds?: Record<string, Record<string, number>> }> {
  return call("/api/v1/admin/reminders/run", { method: "POST", body: "{}" });
}

export function remindNow(reservationId: string): Promise<{ status: string; channel: "line" | "email" | null }> {
  return call(`/api/v1/reservations/${encodeURIComponent(reservationId)}/remind`, { method: "POST", body: "{}" });
}

/** 予約の申請で見つかった LINE を患者に紐付ける */
export function linkLineFromReservation(reservationId: string): Promise<Patient> {
  return call(`/api/v1/reservations/${encodeURIComponent(reservationId)}/link-line`, { method: "POST", body: "{}" });
}

export function fetchPatient(id: string): Promise<PatientDetail> {
  return call(`/api/v1/patients/${encodeURIComponent(id)}`);
}

export function updatePatient(id: string, body: PatientUpdate & { version: number }): Promise<PatientDetail> {
  return call(`/api/v1/patients/${encodeURIComponent(id)}`, { method: "PATCH", body: JSON.stringify(body) });
}

export interface LineCandidate {
  userId: string;
  /** LINE のプロフィールの表示名（公式アカウントとやりとりした人） */
  displayName: string;
  /** 予約申請に書かれた氏名 */
  names: string[];
  lastAt: string;
  /** 患者が送った文で見つかったとき、その文（の初め） */
  matchedText?: string;
  /** 院で付けた名前（管理画面のチャットの見出し。拡張機能が見たもの） */
  chatName?: string;
  /** 管理画面のチャットの URL を貼って見つけたとき、そのチャットの番号（連携すると開き先も覚える） */
  chatId?: string;
  /** すでにこの LINE が紐付いている患者 */
  patients: { id: string; name: string }[];
}

export function fetchLineCandidates(patientId: string, q: string): Promise<{ items: LineCandidate[] }> {
  return call(`/api/v1/patients/${encodeURIComponent(patientId)}/line-candidates?q=${encodeURIComponent(q)}`);
}

/** 患者の LINE のチャット（管理画面）を開く先。chatUrl がなければ一覧を開いて表示名で探す */
export function fetchLineChat(patientId: string): Promise<{ displayName: string; chatUrl: string | null; listUrl: string }> {
  return call(`/api/v1/patients/${encodeURIComponent(patientId)}/line-chat`);
}

/** chatId（管理画面のチャットの URL から）を付けると、チャットの開き先も同時に覚える */
export function linkLine(patientId: string, userId: string, version: number, chatId?: string): Promise<unknown> {
  return call(`/api/v1/patients/${encodeURIComponent(patientId)}/link-line`, { method: "POST", body: JSON.stringify({ userId, version, ...(chatId && { chatId }) }) });
}

export function unlinkLine(id: string, version: number): Promise<PatientDetail> {
  return call(`/api/v1/patients/${encodeURIComponent(id)}/unlink-line`, {
    method: "POST",
    body: JSON.stringify({ version }),
  });
}

export function saveVisit(
  patientId: string,
  date: string,
  body: { note: string; skincare: string[]; version: number },
): Promise<PatientDetail> {
  return call(`/api/v1/patients/${encodeURIComponent(patientId)}/visits/${encodeURIComponent(date)}`, {
    method: "PUT",
    body: JSON.stringify(body),
  });
}

// ---- ログイン・スタッフ ----

export async function fetchLoginStaff(): Promise<Pick<StaffPublic, "id" | "name" | "role">[]> {
  return (await call<{ items: Pick<StaffPublic, "id" | "name" | "role">[] }>(`/api/v1/auth/staff`)).items;
}

/** PIN が合ったあと、二要素認証が要るときの返事（need があればまだログインしていない） */
export interface SecondStep {
  need: "totp" | "enroll";
  ticket: string;
  /** 初めての登録のときだけ：認証アプリに入れる鍵と、読み取り用の内容 */
  secret?: string;
  otpauth?: string;
}

export function login(staffId: string, pin: string): Promise<StaffPublic | SecondStep> {
  return call(`/api/v1/auth/login`, { method: "POST", body: JSON.stringify({ staffId, pin }) });
}

export function loginSecondFactor(ticket: string, code: string): Promise<StaffPublic> {
  return call(`/api/v1/auth/login/2fa`, { method: "POST", body: JSON.stringify({ ticket, code }) });
}

export interface SecuritySettings {
  require2fa: boolean;
  requireDevice: boolean;
}

export function fetchSecurity(): Promise<SecuritySettings> {
  return call(`/api/v1/security`);
}

export function saveSecurity(body: Partial<SecuritySettings>): Promise<SecuritySettings> {
  return call(`/api/v1/security`, { method: "POST", body: JSON.stringify(body) });
}

export interface DeviceEntry {
  id: string;
  label: string;
  status: "pending" | "approved" | "blocked";
  firstSeen?: string;
  lastSeen?: string;
  lastStaff?: { id: string; name: string };
  approvedBy?: { id: string; name: string };
  current: boolean;
}

/** 登録した端末（院長・管理者） */
export function fetchDevices(): Promise<{ items: DeviceEntry[] }> {
  return call(`/api/v1/devices`);
}

export function setDeviceStatus(id: string, action: "approve" | "block" | "pending" | "delete", label?: string): Promise<unknown> {
  return call(`/api/v1/devices/${id}/${action}`, { method: "POST", body: JSON.stringify(label ? { label } : {}) });
}

/** スマホを替えた・なくしたスタッフの二要素認証の登録を消す（次のログインで登録し直す） */
export function resetStaffTwoFactor(staffId: string): Promise<StaffPublic> {
  return call(`/api/v1/staff/${encodeURIComponent(staffId)}/reset-2fa`, { method: "POST" });
}

export async function logout(): Promise<void> {
  await call(`/api/v1/auth/logout`, { method: "POST" });
}

export function fetchMe(): Promise<StaffPublic> {
  return call(`/api/v1/auth/me`);
}

export async function fetchStaff(): Promise<StaffPublic[]> {
  return (await call<{ items: StaffPublic[] }>(`/api/v1/staff`)).items;
}

export function saveStaff(
  id: string | null,
  body: { name?: string; role?: StaffRole; active?: boolean; pin?: string; canManage?: boolean },
): Promise<StaffPublic> {
  return id
    ? call(`/api/v1/staff/${encodeURIComponent(id)}`, { method: "PATCH", body: JSON.stringify(body) })
    : call(`/api/v1/staff`, { method: "POST", body: JSON.stringify(body) });
}

export async function fetchAudit(): Promise<AuditEntry[]> {
  return (await call<{ items: AuditEntry[] }>(`/api/v1/audit`)).items;
}

// ---- 患者の削除・復元・統合 ----

export function deletePatient(id: string, version: number, reason: string): Promise<PatientDetail> {
  return call(`/api/v1/patients/${encodeURIComponent(id)}/delete`, { method: "POST", body: JSON.stringify({ version, reason }) });
}

export function restorePatient(id: string, version: number): Promise<PatientDetail> {
  return call(`/api/v1/patients/${encodeURIComponent(id)}/restore`, { method: "POST", body: JSON.stringify({ version }) });
}

export function unmergePatient(id: string, version: number): Promise<PatientDetail> {
  return call(`/api/v1/patients/${encodeURIComponent(id)}/unmerge`, { method: "POST", body: JSON.stringify({ version }) });
}

export function previewMerge(keepId: string, dupId: string): Promise<MergePreview> {
  return call(`/api/v1/patients/merge?keep=${encodeURIComponent(keepId)}&dup=${encodeURIComponent(dupId)}`);
}

export function mergePatients(body: { keepId: string; dupId: string; keepVersion: number; dupVersion: number }): Promise<PatientDetail> {
  return call(`/api/v1/patients/merge`, { method: "POST", body: JSON.stringify(body) });
}

export async function deleteMenu(id: string): Promise<void> {
  await call(`/api/v1/menus/${encodeURIComponent(id)}`, { method: "DELETE" });
}

export async function deleteLane(id: string): Promise<void> {
  await call(`/api/v1/lanes/${encodeURIComponent(id)}`, { method: "DELETE" });
}

/** 日付ジャンプ用：月の日ごとの予約数（"2026-10-07": 12） */
export async function fetchMonthCounts(month: string, signal?: AbortSignal): Promise<Record<string, number>> {
  const r = await call<{ month: string; days: Record<string, number> }>(`/api/v1/month?month=${encodeURIComponent(month)}`, { signal });
  return r.days;
}

export function saveClinic(
  body: Partial<
    Pick<
      DayBundle["clinic"],
      | "name"
      | "dayStartMin"
      | "dayEndMin"
      | "slotMin"
      | "docName"
      | "address"
      | "phone"
      | "issuer"
      | "estimateNote"
      | "estimateValidDays"
      | "estimatePaper"
      | "theme"
      | "publicName"
      | "publicNameEn"
      | "bookingName"
      | "department"
      | "privacyUrl"
      | "homepageUrl"
      | "accessUrl"
      | "intakeHours"
      | "intakeWeekdays"
      | "intakeSpecialDates"
      | "intakeCounseling"
      | "onlineCsEnabled"
      | "onlineCsLaneId"
      | "onlineCsSlots"
      | "tattooEnabled"
      | "tattooLaneId"
      | "tattooMenuId"
      | "tattooExplainLaneId"
      | "tattooExplainMenuId"
      | "tattooSlots"
      | "tattooLiffId"
      | "tattooMachine"
      | "tattooKindOn"
      | "artmakeKindOn"
      | "sundayMenus"
      | "sundayOrder"
      | "removalCategory"
      | "sundayIntakeLink"
      | "weekdayTattooOn"
      | "weekdayArtmakeOn"
      | "weekdayDoctorLateAlways"
      | "weekdayHours"
    >
  >,
): Promise<DayBundle["clinic"]> {
  return call(`/api/v1/clinic`, { method: "PATCH", body: JSON.stringify(body) });
}

export function saveProduct(
  id: string | null,
  body: Partial<Pick<Product, "name" | "category" | "priceYen" | "active">>,
): Promise<Product> {
  return id
    ? call(`/api/v1/products/${encodeURIComponent(id)}`, { method: "PATCH", body: JSON.stringify(body) })
    : call(`/api/v1/products`, { method: "POST", body: JSON.stringify(body) });
}

// ---- ファイル（同意書のスキャン・写真・PDF・Word） ----

export async function fetchFiles(patientId: string, date?: string): Promise<PatientFile[]> {
  const q = date ? `?date=${encodeURIComponent(date)}` : "";
  return (await call<{ items: PatientFile[] }>(`/api/v1/patients/${encodeURIComponent(patientId)}/files${q}`)).items;
}

/** ファイルを1つ送る（本文はファイルそのもの） */
export async function uploadFile(
  patientId: string,
  params: { date: string; reservationId?: string },
  file: Blob,
  name: string,
): Promise<PatientFile> {
  const q = new URLSearchParams({ date: params.date, ...(params.reservationId && { reservationId: params.reservationId }) });
  const res = await fetch(apiUrl(`/api/v1/patients/${encodeURIComponent(patientId)}/files?${q}`), {
    method: "POST",
    body: file,
    cache: "no-store",
    credentials: "same-origin",
    headers: { "Content-Type": file.type || "application/octet-stream", "X-File-Name": encodeURIComponent(name) },
  });
  const body = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(res.status, body.error ?? "error", body.message ?? "アップロードできませんでした");
  return body as PatientFile;
}

export async function deleteFile(id: string): Promise<void> {
  await call(`/api/v1/files/${encodeURIComponent(id)}/delete`, { method: "POST" });
}

export function fileUrl(id: string): string {
  return apiUrl(`/api/v1/files/${encodeURIComponent(id)}`);
}

export function saveStage(
  id: string | null,
  body: Partial<Pick<Stage, "label" | "color" | "phase" | "free" | "active">>,
): Promise<Stage> {
  return id
    ? call(`/api/v1/stages/${encodeURIComponent(id)}`, { method: "PATCH", body: JSON.stringify(body) })
    : call(`/api/v1/stages`, { method: "POST", body: JSON.stringify(body) });
}

export async function deleteStage(id: string): Promise<void> {
  await call(`/api/v1/stages/${encodeURIComponent(id)}/delete`, { method: "POST" });
}

export async function deleteProduct(id: string): Promise<void> {
  await call(`/api/v1/products/${encodeURIComponent(id)}/delete`, { method: "POST" });
}

export interface RestoreSummary {
  clinic: string;
  lanes: number;
  menus: number;
  stages: number;
  products: number;
}

export interface RestorePoints {
  current: RestoreSummary;
  points: { key: string; label: string; at: string | null; available: boolean; oldest: boolean; summary: RestoreSummary | null }[];
}

export function fetchRestorePoints(): Promise<RestorePoints> {
  return call(`/api/v1/settings/restore`);
}

export function restoreSettings(key: string): Promise<RestorePoints> {
  return call(`/api/v1/settings/restore`, { method: "POST", body: JSON.stringify({ key }) });
}

// ---- 見積書 ----

export async function fetchEstimates(patientId: string): Promise<Estimate[]> {
  const r = await call<{ items: Estimate[] }>(`/api/v1/patients/${encodeURIComponent(patientId)}/estimates`);
  return r.items;
}

export interface EstimateBody {
  date?: string;
  validUntil?: string;
  lines: EstimateLine[];
  note?: string;
}

export function createEstimate(patientId: string, body: EstimateBody & { reservationId?: string }): Promise<Estimate> {
  return call(`/api/v1/patients/${encodeURIComponent(patientId)}/estimates`, { method: "POST", body: JSON.stringify(body) });
}

export function updateEstimate(id: string, body: Partial<EstimateBody> & { version: number }): Promise<Estimate> {
  return call(`/api/v1/estimates/${encodeURIComponent(id)}`, { method: "PATCH", body: JSON.stringify(body) });
}

export function fetchEstimate(id: string): Promise<EstimateView> {
  return call(`/api/v1/estimates/${encodeURIComponent(id)}`);
}

export async function deleteEstimate(id: string, version: number): Promise<void> {
  await call(`/api/v1/estimates/${encodeURIComponent(id)}/delete`, { method: "POST", body: JSON.stringify({ version }) });
}

// ---- 取り込み（ファイル・Googleの共有リンク） ----

export function importFetch(url: string): Promise<{ kind: "sheet" | "doc"; text: string }> {
  return call(`/api/v1/imports/fetch`, { method: "POST", body: JSON.stringify({ url }) });
}

export function importPrices(
  sheet: string,
  items: { category: string; name: string; priceYen: number | null; priceText?: string; kind?: "treatment" | "product" }[],
): Promise<{ sheet: string; count: number }> {
  return call(`/api/v1/imports/prices`, { method: "POST", body: JSON.stringify({ sheet, items }) });
}

export function importConsentTemplates(templates: { title: string; html: string }[]): Promise<{ count: number }> {
  return call(`/api/v1/imports/consent-templates`, { method: "POST", body: JSON.stringify({ templates }) });
}

export async function deleteConsentTemplate(id: string): Promise<void> {
  await call(`/api/v1/consent-templates/${encodeURIComponent(id)}/delete`, { method: "POST" });
}

// ---- 問診票 ----

export async function fetchQuestionnaires(patientId: string): Promise<Questionnaire[]> {
  return (await call<{ items: Questionnaire[] }>(`/api/v1/patients/${encodeURIComponent(patientId)}/questionnaires`)).items;
}

export async function fetchUnmatchedQuestionnaires(): Promise<Questionnaire[]> {
  return (await call<{ items: Questionnaire[] }>(`/api/v1/questionnaires/unmatched`)).items;
}

/** 問診票の一覧の1行（回答の全文は含まない） */
export interface QuestionnaireRow {
  id: string;
  /** 受付日 YYYY-MM-DD */
  day: string;
  submittedAt: string;
  name: string;
  kana?: string;
  birthDate?: string;
  phone?: string;
  patientId?: string;
  patientName?: string;
  chartNo?: string;
  /** line＝LINE の問診票、web＝来院前の問診票ページ、form＝Google フォーム（2026-11 に廃止。過去の回答のみ） */
  source: "line" | "web" | "form";
}

export function searchQuestionnaires(from: string, to: string, q: string, signal?: AbortSignal): Promise<{ items: QuestionnaireRow[]; total: number }> {
  const qs = new URLSearchParams({ from, to, q });
  return call(`/api/v1/questionnaires/list?${qs}`, { signal });
}

export function fetchQuestionnaire(id: string): Promise<Questionnaire & { patientName?: string; chartNo?: string }> {
  return call(`/api/v1/questionnaires/${encodeURIComponent(id)}`);
}

export function linkQuestionnaire(id: string, chartNo: string): Promise<Questionnaire> {
  return call(`/api/v1/questionnaires/${encodeURIComponent(id)}/link`, { method: "POST", body: JSON.stringify({ chartNo }) });
}

export async function deleteQuestionnaire(id: string): Promise<void> {
  await call(`/api/v1/questionnaires/${encodeURIComponent(id)}/delete`, { method: "POST" });
}

// ---- カルテ（施術記録） ----

export async function fetchCharts(patientId: string): Promise<ChartEntry[]> {
  return (await call<{ items: ChartEntry[] }>(`/api/v1/patients/${encodeURIComponent(patientId)}/charts`)).items;
}

export type ChartBody = Partial<Pick<ChartEntry, "treatment" | "area" | "settings" | "drugs" | "anesthesia" | "findings" | "nextPlan" | "operator" | "date">>;

export function createChart(patientId: string, body: ChartBody & { date: string; treatment: string; reservationId?: string }): Promise<ChartEntry> {
  return call(`/api/v1/patients/${encodeURIComponent(patientId)}/charts`, { method: "POST", body: JSON.stringify(body) });
}

export function updateChart(id: string, body: ChartBody & { version: number }): Promise<ChartEntry> {
  return call(`/api/v1/charts/${encodeURIComponent(id)}`, { method: "PATCH", body: JSON.stringify(body) });
}

export async function deleteChart(id: string, version: number): Promise<void> {
  await call(`/api/v1/charts/${encodeURIComponent(id)}/delete`, { method: "POST", body: JSON.stringify({ version }) });
}

/** 印刷用ページのURL */
export function estimatePrintUrl(id: string, kind: "estimate" | "bill" = "estimate"): string {
  return withBase(`/estimates/print/?id=${encodeURIComponent(id)}${kind === "bill" ? "&type=bill" : ""}`);
}

// ---- 料金表 ----

export function fetchPrices(): Promise<PriceList> {
  return call(`/api/v1/prices`);
}

export function syncPricesNow(): Promise<PriceList> {
  return call(`/api/v1/prices/sync`, { method: "POST" });
}

/** 料金表（スプレッドシート）の読み込み元。url を空にすると止める。key は変えるときだけ送る */
export function savePriceSheetSource(url: string, key?: string): Promise<{ url: string; hasKey: boolean }> {
  return call(`/api/v1/price-sheet-source`, { method: "POST", body: JSON.stringify({ url, ...(key ? { key } : {}) }) });
}

export function savePriceUrls(urls: string[]): Promise<PriceList> {
  return call(`/api/v1/prices/urls`, { method: "POST", body: JSON.stringify({ urls }) });
}

export function savePriceItem(id: string | null, body: { category?: string; name?: string; priceYen?: number | null }): Promise<PriceItem> {
  return id
    ? call(`/api/v1/prices/${encodeURIComponent(id)}`, { method: "PATCH", body: JSON.stringify(body) })
    : call(`/api/v1/prices`, { method: "POST", body: JSON.stringify(body) });
}

export async function deletePriceItem(id: string): Promise<void> {
  await call(`/api/v1/prices/${encodeURIComponent(id)}/delete`, { method: "POST" });
}

// ---- 同意書 ----

export type ConsentTemplateList = { items: ConsentTemplate[]; receivedAt: string | null; live: boolean; source: boolean };

/** cached: ドライブを見に行かずに、前回の内容をすぐ受け取る */
export function fetchConsentTemplates(opts: { cached?: boolean } = {}): Promise<ConsentTemplateList> {
  return call(`/api/v1/consent-templates${opts.cached ? "?cached=1" : ""}`);
}

export function fetchConsentTemplate(id: string, opts: { cached?: boolean } = {}): Promise<ConsentTemplateWithHtml & { stale?: boolean }> {
  return call(`/api/v1/consent-templates/${encodeURIComponent(id)}${opts.cached ? "?cached=1" : ""}`);
}

export function saveConsentTemplateMenus(id: string, menuIds: string[]): Promise<ConsentTemplate> {
  return call(`/api/v1/consent-templates/${encodeURIComponent(id)}/menus`, { method: "POST", body: JSON.stringify({ menuIds }) });
}

export async function fetchConsents(patientId: string): Promise<ConsentRecord[]> {
  const r = await call<{ items: ConsentRecord[] }>(`/api/v1/patients/${encodeURIComponent(patientId)}/consents`);
  return r.items;
}

export function createConsent(
  patientId: string,
  body: { templateId: string; reservationId?: string; date?: string; treatment?: string; signature?: string },
): Promise<ConsentRecord> {
  return call(`/api/v1/patients/${encodeURIComponent(patientId)}/consents`, { method: "POST", body: JSON.stringify(body) });
}

export function fetchConsent(id: string): Promise<ConsentView> {
  return call(`/api/v1/consents/${encodeURIComponent(id)}`);
}

export async function deleteConsent(id: string): Promise<void> {
  await call(`/api/v1/consents/${encodeURIComponent(id)}/delete`, { method: "POST" });
}

export function consentPrintUrl(id: string): string {
  return withBase(`/consents/print/?id=${encodeURIComponent(id)}`);
}

export function fetchConsentSource(): Promise<{ url: string; hasKey: boolean }> {
  return call(`/api/v1/consent-source`);
}

export function saveConsentSource(body: { url: string; key?: string }): Promise<{ url: string; hasKey: boolean }> {
  return call(`/api/v1/consent-source`, { method: "POST", body: JSON.stringify(body) });
}

// ---- 機器の連携（ネオボワールなど）と照合待ちの写真 ----

export function fetchDeviceLinks(): Promise<DeviceLinksStatus> {
  return call(`/api/v1/device-links`);
}

export function createDeviceLink(name: string, source: DeviceLink["source"] = "neovoir"): Promise<{ link: DeviceLink; token: string }> {
  return call(`/api/v1/device-links`, { method: "POST", body: JSON.stringify({ source, ...(name.trim() && { name: name.trim() }) }) });
}

export function revokeDeviceLink(id: string): Promise<DeviceLink> {
  return call(`/api/v1/device-links/${encodeURIComponent(id)}/revoke`, { method: "POST" });
}

export async function fetchPhotoInbox(): Promise<PhotoInboxItem[]> {
  return (await call<{ items: PhotoInboxItem[] }>(`/api/v1/photo-inbox`)).items;
}

export function photoInboxUrl(id: string): string {
  return apiUrl(`/api/v1/photo-inbox/${encodeURIComponent(id)}/content`);
}

export function assignPhotoInbox(id: string, patientId: string): Promise<PatientFile> {
  return call(`/api/v1/photo-inbox/${encodeURIComponent(id)}/assign`, { method: "POST", body: JSON.stringify({ patientId }) });
}

export async function deletePhotoInbox(id: string): Promise<void> {
  await call(`/api/v1/photo-inbox/${encodeURIComponent(id)}/delete`, { method: "POST" });
}

export function rematchPhotoInbox(): Promise<{ matched: number; remaining: number }> {
  return call(`/api/v1/photo-inbox/rematch`, { method: "POST" });
}

export function saveDeviceOptions(id: string, options: DeviceOptions): Promise<DeviceLink> {
  return call(`/api/v1/device-links/${encodeURIComponent(id)}/options`, { method: "POST", body: JSON.stringify(options) });
}

// ---- M3 の患者一覧との照合（院長・管理者） ----

export async function fetchM3FillCandidates(): Promise<import("@/lib/domain/m3match").M3Candidate[]> {
  return (await call<{ items: import("@/lib/domain/m3match").M3Candidate[] }>("/api/v1/admin/m3-fill")).items;
}

export function fetchM3QuestionnaireCandidates(): Promise<{ questionnaires: import("@/lib/domain/m3match").M3Questionnaire[]; patients: import("@/lib/domain/m3match").M3Candidate[] }> {
  return call("/api/v1/admin/m3-questionnaires");
}

export function applyM3Questionnaires(items: Omit<import("@/lib/domain/m3match").M3QuestionnaireLink, "label" | "duplicates">[], backup = true): Promise<{ linked: number; created: number; skipped: number; backup: string | null }> {
  return call("/api/v1/admin/m3-questionnaires", { method: "POST", body: JSON.stringify({ confirm: "APPLY", items, backup }) });
}

/** backup=false は分けて送る2回目以降（控えは最初の1回で取る） */
export function applyM3Fill(items: Omit<import("@/lib/domain/m3match").M3Fill, "before">[], backup = true): Promise<{ updated: number; skipped: number; backup: string | null }> {
  return call("/api/v1/admin/m3-fill", { method: "POST", body: JSON.stringify({ confirm: "APPLY", items, backup }) });
}

// ---- デジカルへの写し（docs/M3-SYNC.md） ----

export interface M3SyncStatus {
  startAt: string | null;
  lock: { holder: string; until: number; since?: number } | null;
  last: { holder: string; version: string | null; at: number | null } | null;
  claude: {
    hasKey: boolean;
    model: string;
    updatedAt: string | null;
    trialChartNos: string[];
    capYen: number;
    usage: { month: string; calls: number; yen: number; warnings: { yen: number; at: string }[]; paused: boolean; capYen: number };
  };
}

export interface M3SyncReviewItem {
  action: string;
  reservation: { id: string; date: string; time: string; menus: { name: string }[] };
  patient: { id: string; name?: string; m3ChartNo?: string } | null;
  previous: { reason?: string; at?: string } | null;
}

export function fetchM3SyncStatus(): Promise<M3SyncStatus> {
  return call(`/api/v1/m3-sync/status`);
}

export function fetchM3SyncQueue(): Promise<{ startAt: string | null; items: M3SyncReviewItem[]; review: M3SyncReviewItem[] }> {
  return call(`/api/v1/m3-sync`);
}

export function saveM3SyncSettings(input: { apiKey?: string; model?: string; trialChartNos?: string; capYen?: number }): Promise<M3SyncStatus["claude"]> {
  return call(`/api/v1/m3-sync/settings`, { method: "PUT", body: JSON.stringify(input) });
}

export function startM3Sync(): Promise<{ startAt: string }> {
  return call(`/api/v1/m3-sync/start`, { method: "POST", body: "{}" });
}

/** 要確認の予約を、もう一度写す（次の写しで考え直す） */
export function resolveM3Sync(reservationId: string): Promise<{ ok: boolean }> {
  return call(`/api/v1/m3-sync/reservations/${encodeURIComponent(reservationId)}/resolve`, { method: "POST", body: "{}" });
}

/** 同じフリガナなどの患者がデジカルにいても、別の方として新規患者登録して写す */
export function newPatientM3Sync(reservationId: string): Promise<{ ok: boolean }> {
  return call(`/api/v1/m3-sync/reservations/${encodeURIComponent(reservationId)}/new-patient`, { method: "POST", body: "{}" });
}

export interface M3NameFix {
  patientId: string;
  chartNo: string;
  state: "todo" | "ready" | "done" | "review";
  name: string;
  kana: string;
  reason: string | null;
  at: string | null;
}

/** デジカルの氏名の直し（姓と名の間を全角スペースに。院長 12/16） */
export function fetchM3NameFixes(): Promise<{ items: M3NameFix[] }> {
  return call(`/api/v1/m3-sync/name-fixes`);
}

export function confirmM3NameFix(patientId: string, name: string, kana: string): Promise<{ ok: boolean }> {
  return call(`/api/v1/m3-sync/name-fixes/${encodeURIComponent(patientId)}`, { method: "POST", body: JSON.stringify({ name, kana }) });
}

export function skipM3NameFix(patientId: string): Promise<{ ok: boolean }> {
  return call(`/api/v1/m3-sync/name-fixes/${encodeURIComponent(patientId)}/skip`, { method: "POST", body: "{}" });
}

export function retryM3Sync(reservationId: string): Promise<{ ok: boolean }> {
  return call(`/api/v1/m3-sync/reservations/${encodeURIComponent(reservationId)}/retry`, { method: "POST", body: "{}" });
}

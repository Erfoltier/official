/**
 * 予約管理のドメインモデル。
 *
 * 日時は常に「タイムゾーン付きのISO 8601文字列」（例: 2026-10-07T10:00:00+09:00）で持つ。
 * 外部連携（前日リマインド等）がそのまま読める形にするため、表示用の分単位の値は
 * 画面側で都度計算し、保存はしない。
 */

export type LaneId = string;
export type MenuId = string;
export type PatientId = string;
export type ReservationId = string;

/** 予約カレンダーの列（施術レーン・部屋・機器）。Airリザーブの「リソース」にあたる。 */
export interface Lane {
  id: LaneId;
  name: string;
  /** 狭い画面用の短い名前 */
  shortName: string;
  order: number;
  /** false ならカレンダーに出さない（過去の予約のために削除はしない） */
  active: boolean;
}

/**
 * 所要時間の決め方。Airリザーブの「提供時間」と同じ2種類。
 * - fixed: 固定（例: 20分）
 * - range: 最小〜最大の間で、刻みごとに予約ごとに決める（例: 5〜60分・5分刻み）
 */
export type MenuDuration =
  | { kind: "fixed"; minutes: number }
  | { kind: "range"; min: number; max: number; step: number };

/** 予約メニュー（施術内容）。Airリザーブの「メニュー」にあたる。 */
export interface Menu {
  id: MenuId;
  name: string;
  /** 短い枠に表示する略称（例: ボトックス【再診】 → BTX再） */
  abbr: string;
  /** 患者に見せる名前（リマインドなど。空なら メニュー名）。院内の略称や【再診】などを出さないため */
  publicName?: string;
  /** 来院前の案内（リマインドの本文に入る。例：当日はメイクを落としやすい状態でお越しください） */
  preVisitNote?: string;
  duration: MenuDuration;
  /** 予約登録時に最初に入る時間（分）。range のときは min〜max の範囲内 */
  defaultMinutes: number;
  /** 開始時刻の刻み（分）。Airリザーブの「開始時間単位」 */
  startStepMin: number;
  /** 税込料金（円）。設定しない場合は null */
  priceYen: number | null;
  /** 同時に受け付けられる予約数。設定しない場合は null */
  capacity: number | null;
  /** このメニューを行えるレーン。空ならどのレーンでも可 */
  laneIds: LaneId[];
  /** カレンダー上の色（#rrggbb） */
  color: string;
  order: number;
  /** false なら予約登録の選択肢に出さない（過去の予約の表示には使う） */
  active: boolean;
  /** 削除した（設定の一覧から消える。過去の予約の表示のため記録は残す） */
  deleted?: boolean;
}

/** メニューの所要時間の候補（分） */
export function menuDurationOptions(d: MenuDuration): number[] {
  if (d.kind === "fixed") return [d.minutes];
  const out: number[] = [];
  for (let m = d.min; m <= d.max; m += d.step) out.push(m);
  return out;
}

export interface Patient {
  id: PatientId;
  /** 診察券番号など院内の番号 */
  chartNo: string;
  /** 電子カルテ（M3）のカルテ番号。カルテと予約を突き合わせるのに使う */
  m3ChartNo?: string;
  /**
   * 氏名。漢字・ひらがな・カタカナ・ローマ字を自由に混ぜてよい
   * （例: 「山田 Anna」「さくら 田中」「LEE Min」）。
   */
  name: string;
  /** フリガナ（ひらがな・カタカナどちらでも可） */
  kana: string;
  /** 別の表記（ローマ字、旧姓、通称など）。検索に使う */
  nameAlt?: string;
  phone?: string;
  email?: string;
  /** 郵便番号（123-4567） */
  postalCode?: string;
  /** 住所（都道府県から） */
  address?: string;
  /** 性別 */
  sex?: "female" | "male" | "other";
  /** その他の問診票情報（既往歴・内服歴・アレルギー・連絡先に当てはまらない問診票の回答。回答ごとに日付付きで足す） */
  questionnaireOther?: string;
  /**
   * LINEのユーザーID。患者本人がQRコードで紐付けを完了したときだけ入る。
   * 電話番号や氏名の一致で自動的に入れてはいけない（誤送信防止）。
   */
  lineUserId?: string;
  /** リマインドなどの連絡の受け取り先。なし＝自動（LINE がつながっていれば LINE、なければメール） */
  contactPref?: "line" | "email" | "none";
  /** 「リマインド不要」と言われた */
  reminderOptOut?: boolean;
  /** Airリザーブの取り込みで、既存の患者と結びつけられずに新しく作った患者（スタッフが確かめたら外す） */
  needsReview?: "air" | "booking";
  /** 生年月日（YYYY-MM-DD） */
  birthDate?: string;
  /** 注意事項（アレルギー等）がある患者。予約表に「!」を出す */
  caution?: boolean;
  /** 注意事項の内容 */
  cautionNote?: string;
  /** 院内メモ（施術の好み・対応の注意など） */
  memo?: string;
  /** 既往歴（自由記載。問診票からも入る） */
  history?: string;
  /** 内服歴・服用中の薬 */
  medications?: string;
  /** 楽観的排他制御用。更新のたびに増える */
  version: number;
  updatedAt?: string;
  /**
   * 削除（論理削除）。診療の記録は保存義務があるため消さずに残し、検索や一覧から外す。
   * 復元できる。統合された側は mergedInto に統合先が入る
   */
  deleted?: { at: string; by?: Actor; reason: string };
  mergedInto?: PatientId;
}

/** 重複の可能性がある患者 */
/** スキンケア・内服のプリセット（設定で登録し、施術歴でタップして追加する） */
export const PRODUCT_CATEGORIES = ["skincare", "oral"] as const;
export type ProductCategory = (typeof PRODUCT_CATEGORIES)[number];
export const PRODUCT_CATEGORY_LABEL: Record<ProductCategory, string> = { skincare: "スキンケア", oral: "内服" };

export interface Product {
  id: string;
  name: string;
  category: ProductCategory;
  /** 税込の価格（円）。未設定は null */
  priceYen: number | null;
  order: number;
  active: boolean;
  /** 削除した（過去の記録の価格表示のため記録は残す） */
  deleted?: boolean;
}

/**
 * 料金表の1項目。ホームページ（正本）から自動で取り込んだものと、院で自由に足したものがある。
 * 値段は税込（税抜のページは取り込むときに税込へ直す）
 */
export interface PriceItem {
  id: string;
  source: "homepage" | "sheet" | "manual";
  category: string;
  name: string;
  /** 種類：施術か商品（スキンケア・内服など）か。取り込むときに決めたもの（なければ分類の言葉で見分ける） */
  kind?: "treatment" | "product";
  /** 1つに決まらない値段（「〜」付き・ASK など）は null */
  priceYen: number | null;
  /** 元の表記（例：33,000円～49500円、税抜 5,000円） */
  priceText: string;
  /** 取り込み元のページ */
  url?: string;
  order: number;
  /** ホームページから消えた（見積の候補に出さない） */
  removed?: boolean;
  updatedAt: string;
}

export interface PriceSyncResult {
  url: string;
  ok: boolean;
  count: number;
  error?: string;
}

export interface PriceList {
  items: PriceItem[];
  /** 取り込むホームページ */
  urls: string[];
  syncedAt?: string;
  results: PriceSyncResult[];
  /** スプレッドシートから送られてきた料金（シート名・受け取った日時・件数） */
  sheets: { name: string; at: string; count: number }[];
  /** スプレッドシートの読み込み元（「今すぐ取り込む」でこちらから読みに行く。キーは出さない） */
  sheetSource?: { url: string; hasKey: boolean };
  /** 最後にスプレッドシートを読みに行った結果 */
  sheetPull?: { at: string; ok: boolean; count: number; error?: string };
}

/**
 * 同意書のひな形。Google ドキュメント（同意書フォルダ）が正本で、Apps Script が HTML にして送ってくる。
 * 患者の情報は Google に送らず、差し込みはこのソフトの中で行う
 */
export interface ConsentTemplate {
  id: string;
  /** Google ドライブのファイルID */
  driveId: string;
  title: string;
  /** Google ドキュメントの最終更新日時 */
  modifiedTime: string;
  /** この同意書を候補の先頭に出すメニュー */
  menuIds: string[];
  /** 受け取った日時 */
  receivedAt: string;
  /** フォルダから消えた */
  removed?: boolean;
}

export interface ConsentTemplateWithHtml extends ConsentTemplate {
  /** Google ドキュメントの HTML（表示するときに決まった形だけを取り出す） */
  html: string;
}

/** 発行した同意書（署名の控え）。発行時のひな形の中身ごと残す */
export interface ConsentRecord {
  id: string;
  patientId: PatientId;
  reservationId?: ReservationId;
  templateId: string;
  title: string;
  /** 発行時のひな形の最終更新日時（どの版に同意したか） */
  templateModifiedTime: string;
  /** 同意日（YYYY-MM-DD） */
  date: string;
  /** 施術名（予約のメニューなど。用紙に載る） */
  treatment?: string;
  /** 画面で署名したか（false なら紙に署名する用に印刷した） */
  signed: boolean;
  /** 署名画像（PNG の data URL）。一覧では省く */
  signature?: string;
  createdAt: string;
  createdBy?: Actor;
  deleted?: { at: string; by?: Actor };
}

export interface ConsentView {
  record: ConsentRecord;
  html: string;
  patient: Pick<Patient, "id" | "name" | "kana" | "chartNo" | "birthDate">;
  clinic: ClinicSettings;
}

/** 見積書の1行。値段は税込。割引はマイナスの値段の行で表す */
export type EstimateLineKind = "menu" | "product" | "custom";

export interface EstimateLine {
  kind: EstimateLineKind;
  /** メニュー・スキンケア・内服のID（自由入力の行はなし） */
  refId?: string;
  name: string;
  unitYen: number;
  qty: number;
}

export interface Estimate {
  id: string;
  /** 見積番号（例: 2026-0012）。年ごとの通し番号 */
  no: string;
  patientId: PatientId;
  reservationId?: ReservationId;
  /** 発行日（YYYY-MM-DD） */
  date: string;
  validUntil: string;
  lines: EstimateLine[];
  /** 合計（税込） */
  totalYen: number;
  note?: string;
  createdAt: string;
  createdBy?: Actor;
  updatedAt?: string;
  updatedBy?: Actor;
  version: number;
  deleted?: { at: string; by?: Actor };
}

/** 問診票（来院前の問診票ページ・LINE。過去の Google フォーム分を含む）の回答。氏名＋生年月日か電話番号で患者に結びつける */
export interface Questionnaire {
  id: string;
  /** 送り元での回答の識別（同じ回答を二重に取り込まないため） */
  key: string;
  /** 結びついた患者。見つからなかった回答は空（設定 → 問診票 で結びつける） */
  patientId?: PatientId;
  /** 回答日時（送り元の値） */
  submittedAt: string;
  name: string;
  kana?: string;
  birthDate?: string;
  phone?: string;
  history?: string;
  medications?: string;
  allergies?: string;
  /** すべての質問と回答 */
  answers: { q: string; a: string }[];
  receivedAt: string;
  linkedBy?: Actor;
  deleted?: { at: string; by?: Actor };
}

/** カルテ（施術記録）で使った薬剤 */
export interface ChartDrug {
  name: string;
  /** ロット番号 */
  lot?: string;
  /** 使用量（例: 1cc、50単位） */
  amount?: string;
}

/**
 * カルテ（施術記録）。日付ごとに施術1件ずつ。写真はその日のファイルを使う。
 * 所見・経過は文字装飾つき（メモと同じ形）
 */
export interface ChartEntry {
  id: string;
  patientId: PatientId;
  /** 施術日（YYYY-MM-DD） */
  date: string;
  reservationId?: ReservationId;
  /** 施術名 */
  treatment: string;
  /** 部位 */
  area?: string;
  /** 条件（機器・出力・ショット数・深さなど） */
  settings?: string;
  drugs: ChartDrug[];
  /** 麻酔 */
  anesthesia?: string;
  /** 所見・経過 */
  findings?: string;
  /** 次回の予定 */
  nextPlan?: string;
  /** 施術者 */
  operator?: string;
  createdAt: string;
  createdBy?: Actor;
  updatedAt?: string;
  updatedBy?: Actor;
  version: number;
  deleted?: { at: string; by?: Actor };
}

/** 見積書の印刷用（患者は書類に載せる項目だけ） */
export interface EstimateView {
  estimate: Estimate;
  patient: Pick<Patient, "id" | "name" | "kana" | "chartNo" | "birthDate">;
  clinic: ClinicSettings;
}

/** 税込の金額に含まれる消費税（10%） */
export function taxIncluded(totalYen: number): number {
  return Math.floor((totalYen * 10) / 110);
}

/** 患者のファイル（同意書のスキャン・写真・PDF・Word）。中身は暗号化して別に保存する */
export type FileKind = "image" | "pdf" | "doc";

export interface PatientFile {
  id: string;
  patientId: string;
  /** どの日の記録か（YYYY-MM-DD） */
  date: string;
  reservationId?: string;
  name: string;
  type: string;
  kind: FileKind;
  size: number;
  createdAt: string;
  createdBy?: Actor;
  /** 機器から届いた写真（ネオボワールなど） */
  source?: DeviceSource;
  deleted?: { at: string; by?: Actor };
}

/** 写真を送ってくる機器（院のパソコンに置いた取り込み係から） */
export type DeviceSource = "neovoir" | "google" | "booking" | "linechat";
export const DEVICE_SOURCE_LABEL: Record<DeviceSource, string> = { neovoir: "ネオボワール", google: "Google連携", booking: "自動予約", linechat: "LINE チャット連携" };

/** 機器の連携（鍵そのものは保存せず、作ったときに1回だけ見せる） */
/** ネオボワールの4つの光源（NL 通常光・PL 偏光・SL・UV 紫外線） */
export const NEOVOIR_LIGHTS = ["NL", "PL", "SL", "UV"] as const;
export type NeovoirLight = (typeof NEOVOIR_LIGHTS)[number];

/** 取り込み方（院ごとに設定で選ぶ。取り込み係が毎回読みにくる） */
export interface DeviceOptions {
  /** 取り込む光源 */
  lights: NeovoirLight[];
  /** 長い辺をこのピクセルまで縮小して送る。0 は原寸のまま */
  maxSide: number;
}
export const DEFAULT_DEVICE_OPTIONS: DeviceOptions = { lights: ["NL", "SL"], maxSide: 2000 };

export interface DeviceLink {
  id: string;
  source: DeviceSource;
  name: string;
  /** なければ DEFAULT_DEVICE_OPTIONS */
  options?: DeviceOptions;
  createdAt: string;
  createdBy: Actor;
  received: number;
  lastUsedAt?: string;
  revoked?: { at: string; by: Actor };
}

export interface DeviceLinksStatus {
  links: DeviceLink[];
  /** 照合待ちの写真の枚数 */
  inbox: number;
  received: number;
  lastReceivedAt?: string;
}

/** 名前で患者が1人に決まらなかった写真（照合待ち） */
export interface PhotoInboxItem {
  id: string;
  source: DeviceSource;
  patientName: string;
  /** 機器の顧客番号（ネオボワールのファイル名の先頭の番号など） */
  ref?: string;
  date: string;
  takenAt?: string;
  name: string;
  type: string;
  size: number;
  receivedAt: string;
  /** not_found：その名前の患者がいない／ambiguous：同じ名前が2人以上 */
  reason: "not_found" | "ambiguous";
}

/** 予約の大まかな段階（キャンセル・無断キャンセル以外） */
export const STAGE_PHASES = ["booked", "arrived", "in_treatment", "checkout", "done"] as const;
export type StagePhase = (typeof STAGE_PHASES)[number];
export const STAGE_PHASE_LABEL: Record<StagePhase, string> = {
  booked: "来院前",
  arrived: "来院・待ち",
  in_treatment: "診察・施術中",
  checkout: "会計",
  done: "終了",
};

/** 院ごとに増減できる「状態」（予約・来院済・医師待ち…） */
export interface Stage {
  id: string;
  label: string;
  /** 予約枠の右端に出す色 */
  color: string;
  phase: StagePhase;
  /** 押したときに文字を自由に入れる状態 */
  free: boolean;
  order: number;
  /** 予約の詳細（カルテ画面）にボタンを出す。しばらく使わないときは false */
  active: boolean;
  /** 削除した（過去の予約の表示のために記録は残す） */
  deleted?: boolean;
}

export interface DuplicateCandidate {
  patient: Patient;
  reasons: string[];
  /** 姓名・セイメイ・生年月日がすべて一致し、統合できる */
  identical: boolean;
  /** 一致しない（または未入力の）項目。統合できない理由 */
  mismatch: string[];
}

/** 統合した場合に何が起きるかの事前確認 */
export interface MergePreview {
  keep: Patient;
  dup: Patient;
  reservations: number;
  visitNotes: number;
  /** 両方に記録がある日（メモをつなげ、スキンケアを合わせる） */
  sameDayNotes: string[];
  /** 統合先が空欄で、統合元の値で埋める項目 */
  filledFields: string[];
  /** 両方がLINEと紐付いている（統合先の紐付けを残す） */
  lineConflict: boolean;
  /** 姓名・セイメイ・生年月日がすべて一致し、統合できる */
  identical: boolean;
  /** 一致しない（または未入力の）項目 */
  mismatch: string[];
}

/** 患者情報の変更履歴。値そのものは残さず、いつ・誰が・どの項目を変えたかだけ記録する */
export interface PatientChange {
  at: string;
  fields: string[];
  /** 変更したスタッフ（ログイン導入前の記録・外部連携では空） */
  by?: Actor;
}

export const STAFF_ROLES = ["admin", "doctor", "nurse", "reception"] as const;
export type StaffRole = (typeof STAFF_ROLES)[number];

export const ROLE_LABEL: Record<StaffRole, string> = {
  admin: "院長・管理者",
  doctor: "医師",
  nurse: "看護師",
  reception: "受付",
};

/** 画面に出してよいスタッフ情報（PINのハッシュ等は含まない） */
export interface StaffPublic {
  id: string;
  name: string;
  role: StaffRole;
  active: boolean;
  /** 設定の変更・削除などの管理操作ができるか（役割の既定に、院長がスタッフごとに上書きできる） */
  canManage: boolean;
  /** 二要素認証（認証アプリ）を登録しているか */
  twoFactor?: boolean;
}

/** 管理操作の既定：院長・管理者と受付。院長・管理者は常にできる */
export function staffCanManage(role: StaffRole, manage?: boolean): boolean {
  if (role === "admin") return true;
  return manage ?? role === "reception";
}

/** 操作したスタッフ。名前は操作時点のものを残す */
export interface Actor {
  id: string;
  name: string;
}

/** 操作ログ（監査用）。患者情報の値そのものは含めない */
export interface AuditEntry {
  at: string;
  actor: Actor;
  action: string;
  /** 対象（患者ID・予約IDなど） */
  target?: string;
}

/**
 * 来院日ごとの記録（簡易カルテ）。1患者・1日につき1件。
 * 予約がない日にも自由に書ける。
 */
export interface VisitNote {
  patientId: PatientId;
  /** YYYY-MM-DD（日本時間） */
  date: string;
  /** 自由記載のメモ（施術の様子・出力・反応・次回の方針など） */
  note: string;
  /** その日の時点で使っているスキンケアアイテム */
  skincare: string[];
  version: number;
  updatedAt: string;
  updatedBy?: Actor;
}

/** 施術歴の1行（1日分） */
export interface VisitRow {
  date: string;
  /** その日の予約（キャンセル含む） */
  reservations: {
    id: string;
    startAt: string;
    endAt: string;
    status: ReservationStatus;
    menuNames: string[];
    laneName: string;
    /** 予約の変更に使う */
    laneId: string;
    version: number;
    memo?: string;
    requestId?: string;
    /** メニューの色分け・回数の数え上げに使う */
    menuIds: string[];
    /** 状態の表示名（院で決めた状態。自由入力ならその文字） */
    stageLabel?: string;
    cancelReason?: string;
    cancelledAt?: string;
    /** キャンセルにした人の名前 */
    cancelledBy?: string;
  }[];
  note: string;
  skincare: string[];
  /** その日のファイル（同意書・写真など） */
  files: PatientFile[];
  /** 記録がまだない日は 0 */
  noteVersion: number;
  noteUpdatedAt?: string;
  noteUpdatedBy?: Actor;
}

/** 患者の画面に渡すデータ */
export interface PatientDetail {
  patient: Patient;
  /** 今日までの施術歴（新しい順）。予約のある日と、記録だけある日 */
  visits: VisitRow[];
  /** 明日以降の予約（近い順） */
  upcoming: VisitRow["reservations"];
  /** キャンセル・無断キャンセルした予約（新しい順） */
  cancellations?: VisitRow["reservations"];
  /** スキンケア入力の候補（この患者が使ったことのあるもの → 院でよく使うもの） */
  skincareSuggestions: string[];
  /** スキンケア・内服のプリセット（有効なもの、並び順） */
  products: Product[];
  /** メニューの名前と色（施術歴の色分け用。非表示のメニューも含む） */
  menuInfo: Record<string, { name: string; color: string }>;
  history: PatientChange[];
  /** 重複の可能性がある患者（削除済みの患者では空） */
  duplicates: DuplicateCandidate[];
  /** この患者へ統合した患者（統合の取り消しの入口） */
  mergedFrom?: { id: PatientId; chartNo: string; name: string }[];
  /** 統合を取り消したときの結果（取り消した直後だけ） */
  unmerge?: { counts: Record<string, number>; notes: string[] };
}

export const RESERVATION_STATUSES = [
  "booked", // 予約済み
  "arrived", // 来院済み
  "in_treatment", // 施術中
  "checkout", // 会計待ち
  "done", // 完了
  "cancelled", // キャンセル
  "no_show", // 無断キャンセル
] as const;

export type ReservationStatus = (typeof RESERVATION_STATUSES)[number];

export const STATUS_LABEL: Record<ReservationStatus, string> = {
  booked: "予約",
  arrived: "来院",
  in_treatment: "施術中",
  checkout: "会計待ち",
  done: "完了",
  cancelled: "キャンセル",
  no_show: "無断キャンセル",
};

/** カレンダー上に枠を占有しない状態 */
export const INACTIVE_STATUSES: ReadonlySet<ReservationStatus> = new Set([
  "cancelled",
  "no_show",
]);

/** リマインド送信の状態。外部の送信プログラムが更新する。 */
export type ReminderStatus = "pending" | "sent" | "skipped" | "failed";

export interface Reservation {
  id: ReservationId;
  patientId: PatientId;
  laneId: LaneId;
  menuIds: MenuId[];
  /** 開始日時（ISO 8601、オフセット付き） */
  startAt: string;
  /** 終了日時（ISO 8601、オフセット付き） */
  endAt: string;
  status: ReservationStatus;
  /** 院で決めた状態（医師待ち・撮影待ちなど）。status はその大まかな段階 */
  stageId?: string;
  /** 状態を変えた日時（カレンダーに「16:15 診察待ち」と出す） */
  stageAt?: string;
  /** 自由入力の文字（「15時までに出たい」など）。状態とは別に、同時に出せる */
  stageText?: string;
  memo?: string;
  /** キャンセル・無断キャンセルの理由（スタッフのコメント）・した日時・した人。予約に戻すと消える */
  cancelReason?: string;
  cancelledAt?: string;
  cancelledBy?: Actor;
  /** LINE予約フォームの予約申請ID（例：R2026100506574020A34A8B） */
  requestId?: string;
  /** 申請IDから申し込んだ LINE が見つかったか（ok＝リマインドをその LINE へ／mismatch＝申請の名前・生年月日が患者と合わない／notfound＝見つからない）。サーバーが付ける */
  requestLine?: "ok" | "mismatch" | "notfound";
  /** 問診票の状況（done＝届いている／missing＝初めての来院で、まだ届いていない）。再診で問診票がなければ付かない。サーバーが付ける */
  questionnaire?: "done" | "missing";
  /** 登録・最終更新したスタッフ */
  createdBy?: Actor;
  updatedBy?: Actor;
  reminder: {
    status: ReminderStatus;
    /** 送信・スキップした日時 */
    updatedAt?: string;
    /** 送った先（line／email） */
    channel?: "line" | "email";
    /** 何日前の回か（d1＝前日、d0＝当日） */
    round?: string;
    /** 送らなかった・送れなかった理由（optout・no_contact・line_quota など） */
    reason?: string;
  };
  /** 同じ来院の予約枠をまとめる番号（なし＝同じ患者・同じ日を1回の来院とみなす） */
  visitId?: string;
  /** 患者に伝える来院目安時刻（なし＝最初の枠の開始時刻） */
  arrivalAt?: string;
  /** 院の承認待ち（pending）はリマインドを送らない。なし＝確定 */
  confirmation?: "confirmed" | "pending";
  /** 楽観的排他制御用。更新のたびに増える */
  version: number;
  createdAt: string;
  updatedAt: string;
}

export interface ClinicSettings {
  name: string;
  /** IANAタイムゾーン。現状は Asia/Tokyo のみ対応 */
  timeZone: "Asia/Tokyo";
  /** カレンダーに表示する時間帯（その日の0時からの分） */
  dayStartMin: number;
  dayEndMin: number;
  /** ドラッグ・入力時の刻み（分） */
  slotMin: number;
  /** 書類（見積書・同意書）に載せる院名（なければ院名）・住所・電話・発行者（院長名など） */
  docName?: string;
  address?: string;
  phone?: string;
  issuer?: string;
  /** 見積書の下に入れる説明（リスク・副作用・個人差など） */
  estimateNote?: string;
  /** 見積書の有効期限（発行日から何日） */
  estimateValidDays?: number;
  /** 見積書の用紙（既定 A4）。印刷画面でも切り替えられる */
  estimatePaper?: PaperSize;
  /** 画面の配色（なければ標準の「華やか」） */
  theme?: ThemeId;
  /** 患者向けの表示（LINE の予約申請フォーム・問診票の見出し）。正式な院名・英語の院名・診療科の名前 */
  publicName?: string;
  publicNameEn?: string;
  /** 美容皮膚科の予約ページから送る文面の院名（空なら publicName） */
  bookingName?: string;
  department?: string;
  /** プライバシーポリシー・ホームページのアドレス（https://） */
  privacyUrl?: string;
  homepageUrl?: string;
  /** アクセス（地図・道順）のページ（https://）。予約確定の案内で住所の代わりに出す */
  accessUrl?: string;
  /** 予約申請フォームの見出しに出す受付日時の案内（改行可） */
  intakeHours?: string;
  /** 予約申請フォームで選べる曜日（0=日〜6=土。なければ毎日）と、それ以外に選べる特別診療日 */
  intakeWeekdays?: number[];
  intakeSpecialDates?: string[];
  /** 予約申請フォームに「カウンセリング（ゼオスキン）」の区分を出す */
  intakeCounseling?: boolean;
  /** オンラインカウンセリングの Web 予約を受け付けるか */
  onlineCsEnabled?: boolean;
  /** オンラインカウンセリングのレーン（予約表ではふだん畳んでおく） */
  onlineCsLaneId?: string;
  /** オンラインカウンセリングの受付日時（1つずつ「2026-11-20 14:00-16:00」）。この中のレーンの空き15分枠を Web 予約で選べる */
  onlineCsSlots?: string[];
  /** タトゥー・アートメイク除去（日曜）の Web 予約を受け付けるか */
  tattooEnabled?: boolean;
  /** 照射のレーン（ふつうはメイン）とメニュー */
  tattooLaneId?: string;
  tattooMenuId?: string;
  /** 初診の説明10分を取るレーン（看護師など）とメニュー。空なら説明も照射のレーンに続けて取る */
  tattooExplainLaneId?: string;
  tattooExplainMenuId?: string;
  /** 受付日時（1つずつ「2026-12-06 10:00-13:00」） */
  tattooSlots?: string[];
  /** タトゥーの予約ページを LINE の中で開く LIFF アプリの ID。あれば確定の連絡を LINE に送る */
  tattooLiffId?: string;
  /** 日曜メニューのうち、タトゥー除去・アートメイク除去をそれぞれ受け付けるか（省くとオン） */
  tattooKindOn?: boolean;
  /** 予約申請フォームの希望日時に、日曜の予約ページへの案内を出す */
  sundayIntakeLink?: boolean;
  artmakeKindOn?: boolean;
  /** 水曜・祝日の予約ページ（院長 12/9）：タトゥー・アートメイク除去を受けるか、受付時間（1行に 10:00-18:30）、公開しているか */
  weekdayTattooOn?: boolean;
  weekdayArtmakeOn?: boolean;
  weekdayHours?: string;
  weekdayLive?: boolean;
  /** 水曜・祝日の医師レーンで 18:30 を越える枠を、空いていても出す（オフなら 15:00〜18:30 が埋まったときだけ） */
  weekdayDoctorLateAlways?: boolean;
  /** タトゥーの照射に使う機器の名前。同じ名前の日曜メニューと同じ時刻に入れない */
  tattooMachine?: string;
  /** 日曜の予約ページで、タトゥー以外に患者が選べるメニュー（院が日曜の受付を許可したもの） */
  sundayMenus?: SundayMenu[];
  /** 日曜の予約ページに出す順（"tattoo"・"artmake"・日曜メニューの id）。分類の順は、いちばん上にあるメニューの分類から */
  sundayOrder?: string[];
  /** タトゥー除去・アートメイク除去の分類（空なら「除去・レーザー」） */
  removalCategory?: string;
}

/**
 * 日曜の予約ページで選べるメニュー（タトゥー以外）。初診・再診それぞれに時間（分。0 なら受けない）・レーン（複数なら空いているほう）・予約に付けるメニュー。
 * 機器の名前が同じもの同士（タトゥーの照射を含む）は、レーンが違っても同じ時刻に入れない
 */
export interface SundayMenu {
  id: string;
  /** 日曜に受け付けるか（オフなら予約ページに出さない。プリセットは最初すべてオフ） */
  enabled: boolean;
  /** 患者に見せる名前 */
  name: string;
  firstMinutes: number;
  firstLaneIds: LaneId[];
  firstMenuId: MenuId | "";
  repeatMinutes: number;
  repeatLaneIds: LaneId[];
  repeatMenuId: MenuId | "";
  machine: string;
  /** ご来院前のお願い（予約ページ・確定の連絡に出す。任意） */
  note: string;
  /** 分類（予約ページで、まず分類を選んでもらう。例：注射・注入、ピーリング、脱毛） */
  category?: string;
  /**
   * 部位ごとの時間（区分〈男性・女性など〉→ 部位と分）。患者が選んだ部位の合計＋初診・再診の時間（説明など）。空なら使わない
   */
  /** 部位の区分。combos：まとめて選んだときの時間（予約枠時間一覧の 鼻下+顎 など。部位の番号と分） */
  partGroups?: { name: string; parts: { name: string; minutes: number }[]; combos?: { parts: number[]; minutes: number }[] }[];
  /** 部位ごとの時間で、1つだけ選ばせる（ほくろの個数など） */
  pickOne?: boolean;
  /** その問いの見出し（例：個数）。空なら「部位」 */
  pickLabel?: string;
  /** モニターのときネオボ撮影の枠を取るか（顔のメニュー。省くと見本の分け方） */
  neobo?: boolean;
  /** 針脱毛の料金の概算を出すか（性別・部位・麻酔を聞く。本数で決まるメニューだけ） */
  needle?: boolean;
  /** 麻酔クリームの有無を聞くか（レーザー脱毛） */
  creamAsk?: boolean;
  /** 水曜・祝日の予約ページで受け付けるか（日曜とは別のスイッチ。院長 12/9） */
  weekdayEnabled?: boolean;
  /** 初診は医師の診察だけ（部位・本数によらず初診の時間） */
  firstFixed?: boolean;
  /** 初診の施術に足す土台の時間（分。説明とは別） */
  firstBase?: number;
  /** 本数で時間が決まるとき、1分あたりの本数（針脱毛は4）。0 なら使わない */
  countPerMinute?: number;
  /** 1回の時間の上限（分）。0 なら180分 */
  maxMinutes?: number;
  /**
   * 麻酔つきの注入（フィルロード・ピンクグローなど）。受診したことのある方は、今回の治療内容（この治療は初めて・継続・モニター）と麻酔（院内クリーム・注射・自分で塗る・なし）で、
   * 麻酔のレーンの麻酔10分／ネオボ撮影＋頬麻酔15分 → 40〜60分後に施術、この治療が初めてなら施術の最初の10分に医師の診察、と枠を分ける
   */
  flow?: boolean;
  /** 施術の時間：麻酔クリーム（院内・自分で塗る・なし）のとき／麻酔の注射のとき */
  creamMinutes?: number;
  injectionMinutes?: number;
  /** 麻酔・撮影のレーン（4番） */
  anesLaneIds?: LaneId[];
  creamMenuId?: MenuId | "";
  neoboMenuId?: MenuId | "";
  /** この治療が初めての方の医師の診察（レーンが空なら初診のレーン） */
  doctorMenuId?: MenuId | "";
  doctorLaneId?: LaneId | "";
}

/** 画面の配色プリセット（色そのものは globals.css） */
export const THEMES = [
  { id: "default", label: "華やか（標準）", note: "すみれ色からローズのグラデーション", swatch: ["#7c3aed", "#ec4899"] },
  { id: "blush", label: "ピンクベージュ", note: "ファンデのようなベージュの升目、エトープの枠、ピンクベージュの彩り", swatch: ["#b98f95", "#ead9d6"] },
  { id: "calm", label: "爽やか", note: "涼しい水色の濃淡に、くすんだ青と紺", swatch: ["#2778a8", "#b3e0f1"] },
  { id: "seiji", label: "青白磁とリネン", note: "リネンの生成りに、青白磁の淡い水色と白磁の器", swatch: ["#8fb5b2", "#e6e0d4"] },
  { id: "hakuji", label: "ホワイト", note: "白一色を、つやの陶器・さらさらの素焼き・白い石の質感で見せる", swatch: ["#d9d8d4", "#ffffff"] },
  { id: "solemn", label: "厳か", note: "濃紺と墨に、控えめな金", swatch: ["#18264a", "#9c8250"] },
  { id: "luxe", label: "ゴールド", note: "アイボリーとミルクティーベージュに金の線。ホテルのロビーのような配色", swatch: ["#a88860", "#efdfb9"] },
  { id: "natural", label: "シェル", note: "白蝶貝の地に、黒蝶貝のピンク・緑の干渉色とつや", swatch: ["#7a6c86", "#cfe6dd"] },
] as const;

export type ThemeId = (typeof THEMES)[number]["id"];
export const THEME_IDS = THEMES.map((t) => t.id) as [ThemeId, ...ThemeId[]];

export type PaperSize = "A4" | "A5";

/** 見積書の有効期限の既定（日） */
export const DEFAULT_ESTIMATE_VALID_DAYS = 30;

/** 見積書の注意書きの既定（設定で院ごとに書き換える） */
export const DEFAULT_ESTIMATE_NOTE = [
  "・表示の金額はすべて税込です。自由診療のため健康保険は適用されません。",
  "・施術の効果には個人差があり、効果を保証するものではありません。",
  "・赤み・腫れ・内出血・色素沈着などの副作用が生じることがあります。詳しくは医師の説明・同意書をご確認ください。",
  "・回数・内容は診察の結果により変わることがあります。",
].join("\n");

/** 画面に渡す1日分のデータ */
export interface DayBundle {
  date: string;
  clinic: ClinicSettings;
  lanes: Lane[];
  menus: Menu[];
  reservations: Reservation[];
  /** その日の予約に登場する患者だけ */
  patients: Patient[];
  /** 状態の一覧（非表示も含む。並び順） */
  stages: Stage[];
  /** Todaysメモ（レーンID → 本文）。書いてあるレーンだけ */
  dayNotes: Record<string, string>;
  /** 出勤スタッフ（レーンID → 名前）。名前があるレーンだけ自動の予約で使う */
  dayStaff?: Record<string, string>;
  /** 受付メモ（患者ID → 本文）。その日の進行状況など。患者情報のメモとは別 */
  receptionNotes: Record<string, string>;
  /** LINE の中で開く問診票の入口（予約確定の連絡文に入れる）。設定していなければ空 */
  questionnaireUrl?: string;
  /** この日に入っていた予約を、日時かレーンを変えて動かした「変更前」の場所（キャンセル表示のときに薄く出す） */
  movedFrom?: MovedFrom[];
}

export interface MovedFrom {
  id: string;
  reservationId: string;
  patientId: PatientId;
  laneId: LaneId;
  menuIds: MenuId[];
  startAt: string;
  endAt: string;
  movedAt: string;
  to: { startAt: string; endAt: string; laneId: LaneId };
  by?: Actor;
  device?: string;
}

/** Todaysメモ：日付×レーンごとの自由記載（担当スタッフ・その日の注意点など。患者の情報とは別） */
export interface DayNote {
  date: string;
  laneId: string;
  text: string;
  updatedAt: string;
  updatedBy?: string;
}

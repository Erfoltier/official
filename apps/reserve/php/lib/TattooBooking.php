<?php
/**
 * タトゥー・アートメイク除去（日曜の不定期診療）の Web 予約。オンラインカウンセリング（OnlineCs）と同じ作り。
 * 院が開けた受付日時（設定 → 院の情報、1行に1つ「2026-12-06 10:00-13:00」）の中で、
 * 照射面積から決まる時間の枠を、予約の前後に隙間ができる時刻だけ出す（受付時間帯の空きの「最初」と、後ろに予約がある空きの「最後」だけ）。
 * 初診は照射の前に説明10分を取る。説明は隣のレーン（看護師）で照射の直前に取り、空いていなければ照射のレーンに続けて取る。
 * 患者向けの画面・文言に「詰める」などの仕組みは出さない。選べる時刻だけを見せる。
 *
 * 日曜メニュー（sundayMenus）：タトゥー以外にも、院が日曜の受付を許可したメニューを同じ予約ページで選べる（院長 11/19）。
 * 1つごとに、受け付けるか（オン・オフ）・患者に見せる名前・初診と再診それぞれの時間（分。0 なら受けない）・レーン（複数なら空いているほう）・予約に付けるメニュー・機器の名前。
 * 一度も保存していないときは、予約枠時間一覧（スプレッドシート）から作ったプリセット（PRESETS。すべてオフ）を出す。
 * 選べる時刻の決め方はタトゥーと同じ（空きの最初と、後ろに予約がある空きの最後）。同じ機器の名前のメニュー同士は、レーンが違っても同じ時刻に入れない。
 */
declare(strict_types=1);

final class TattooBooking
{
    /** 初診の説明の時間（分） */
    public const EXPLAIN_MINUTES = 10;
    /** 初診の予約を受ける先の期間（か月）。再診は受付日時を開けた分だけ */
    public const FIRST_VISIT_MONTHS = 2;
    public const ACTOR = ['id' => 'web-tattoo', 'name' => 'Web予約（タトゥー除去・日曜）'];
    /** 1辺の上限（cm）と、1か所の面積の上限（cm²） */
    private const MAX_SIDE = 100.0;
    /** 日曜メニューの数の上限と、1回の時間の上限（分） */
    public const MAX_ITEMS = 60;
    private const MAX_ITEM_MINUTES = 180;
    /** 日曜のご来院の案内（院長の文面 11/18）。予約ページ・確定メール・リマインド（タトゥー除去のメニューの予約）で同じ文を出す */
    /** 確定の連絡の【日曜日・限定メニュー日のご来院について】：予約時刻の一文は【重要：予約時刻について】と重なるので除く（院長 12/11。予約ページ・リマインドはそのまま） */
    private static function visitNoticeMail(): array
    {
        return array_values(array_filter(self::VISIT_NOTICE, fn($l) => !str_contains($l, 'ご来院時間のご予約')));
    }

    /** 予約の確定の連絡で、日時の段落のすぐ後に入れる（院長 12/11） */
    public const TIME_NOTICE = [
        '【重要：予約時刻について】',
        'ご予約時刻は「診療開始時刻」ではなく「ご来院目安時刻」です。お一人おひとりの診察・質問・施術に丁寧に向き合うよう心掛けており、その内容によりご案内が前後したり、申し訳ございませんが長らくお待たせしてしまう事がございます。後のお時間に余裕をもってご来院ください。',
    ];

    public const VISIT_NOTICE = [
        '日曜日・限定メニュー日は表のシャッターが閉まっております。建物左側面の駐車場に沿った奥に「美容皮膚科予約済の方専用入口」と掲示された扉がございますので、そちらからお入りください。',
        'この日は受付がおりませんので、到着されましたら当院の LINE に「到着済」とご送信いただき、待合室におかけになってお待ちください。',
        'ご予約の時間は「ご来院時間のご予約」であり、診療開始時刻ではございません。前の方の処置の状況や混雑により、お呼び出しが遅れる場合がございます。後のご予定には十分に余裕をもってお越しください。',
    ];

    /** ご来院前のお願い（院長の指示 11/19）：照射する部分の毛は剃ってくる。眉のアートメイクも、照射する部分は眉毛ごと剃る（院長「打ってほしい部分は眉毛だろうが剃る」） */
    public const SHAVE_NOTICE = [
        'tattoo' => '照射部位の産毛は、ご来院前にご自身で剃ってきてください。',
        'artmake' => '照射する部分は、眉毛も含めて、ご来院前にご自身で剃ってきてください。',
    ];
    /** 日曜のご予約すべてのご来院前のお願い（施術によらない。院長 11/19） */
    public const NO_MAKEUP = 'お顔の診察や施術を受ける方は、当日はノーメイクでお越しください。化粧水や色のつかないスキンケアは可能です。ファンデーションを軽く拭き取っても残りがあると、レーザーの照射に悪影響があります。';
    /** 予約ページの同意事項で太字にする語句（院長 11/21） */
    public const CONSENT_STRONG = ['ノーメイク', 'デリケートゾーンやお尻の施術を受ける方', 'タトゥー・アートメイク除去の方', '最大15分の枠', '「美容皮膚科予約済の方専用入口」と掲示された扉', 'LINE に「到着済」', '「ご来院時間のご予約」であり、診療開始時刻ではございません'];

    /** 予約ページに出す文（HTML）。決めた語句を太字に */
    public static function strongHtml(string $text): string
    {
        $out = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        foreach (self::CONSENT_STRONG as $w) {
            $e = htmlspecialchars($w, ENT_QUOTES, 'UTF-8');
            $out = str_replace($e, '<strong>' . $e . '</strong>', $out);
        }
        return $out;
    }

    /** デリケートゾーン・お尻の施術の方へ（院長 11/21） */
    public const DELICATE_NOTICE = 'デリケートゾーンやお尻の施術を受ける方は、受診前にお尻拭きでの拭き取り、またはウォッシュレットでの洗浄を必ずお願いします。';
    /** キャンセル・日程変更にかかる料金規定（ホームページの料金ページ https://ishidahihuka.jp/service/price/ の「注意事項」と同じ文。院長 11/19） */
    public const CANCEL_POLICY = [
        '前々日の14時まで：無料',
        '前々日14時～前日：施術料金の20％、または施術予定メニューが決まっていない方は3,000円',
        '当日：施術料金の50％、または施術予定メニューが決まっていない方は8,000円。コース契約中の方は1回分消化',
        '悪質なキャンセルや無断キャンセルは、次回以降のご予約をお断りします。',
        'キャンセル料は次回来院時にお支払いください。',
    ];
    /** 予約ページ（除去するものを選ぶ前にも出す）の文 */
    public const SHAVE_NOTICE_PAGE = '照射する部分の毛は、ご来院前にご自身で剃ってきてください（眉のアートメイクの方は、照射する部分の眉毛も剃ってください）。';

    /**
     * デモ（院長 12/8）：スタッフ用のプレビューの印があるときだけ。オフのメニューも受け付けたことにし、予約は最後まで進めるが、
     * 書いたものはすべて元に戻し、LINE・メールは送らない（demoBook）。LINE で開く決まりも外す
     */
    public static bool $demo = false;
    /** 姓と名の間にスペースのあるフルネーム（スペースは1つにそろえる）。そうでなければ空 */
    public static function fullNameOf(string $s): string
    {
        $parts = preg_split('/[\s\x{3000}]+/u', trim((string) preg_replace('/\x{3000}/u', ' ', $s)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return count($parts) >= 2 ? implode(' ', $parts) : '';
    }

    /** カタカナで姓と名の間にスペースのあるフリガナ（ひらがな・半角カナはカタカナに直す）。そうでなければ空 */
    public static function fullKanaOf(string $s): string
    {
        $k = self::fullNameOf(mb_convert_kana($s, 'KVC', 'UTF-8'));
        return preg_match('/^[ァ-ヶー・]+( [ァ-ヶー・]+)+$/u', $k) ? $k : '';
    }

    /** 本人が「キャンセル・日程変更の料金がかかること」に同意したか（予約の確認の画面のチェック。院長 12/23） */
    public static bool $feeAgreed = false;

    /** 料金がかかるのに同意のチェックがなければ止める（変更・取り消しの前に） */
    private static function requireFeeAgree(string $fee, string $what): void
    {
        if ($fee !== '' && !self::$feeAgreed) {
            throw new StoreError('fee_agree', "{$what}の料金（{$fee}）がかかることへの同意のチェックを入れてください");
        }
    }
    public static bool $demoAll = true;
    private static string $demoMessage = '';

    /** 水曜・祝日の予約ページ（院長 12/9）。予約の決め方は日曜と同じで、日付・受付時間・メニューのオンオフ・時間の候補の出し方が違う */
    public static bool $weekday = false;
    public const WEEKDAY_HOURS = '10:00-18:30';

    /**
     * 開いた入口の LIFF（院長 12/9：1本のページ）。日曜の日も水曜・祝日の日も、開いた入口（/tattoo/ か /weekday/）の LIFF で本人を確かめる。
     * null ならその形の LIFF（今までどおり）
     */
    public static ?string $entryLiff = null;

    public static function settings(): array
    {
        $s = self::baseSettings();
        if (self::$weekday) {
            $s = self::weekdayOf($s);
        }
        if (self::$entryLiff !== null) {
            $s['liffId'] = self::$entryLiff;
        }
        if (self::$demo) {
            $s = self::previewOf($s, self::$demoAll);
            $s['liffId'] = '';
        }
        return $s;
    }

    /** 水曜・祝日の形：日付は受付曜日（水曜）・特別診療日・仮の祝日（日曜メニュー限定日を除く）、受付時間は設定、メニューは水曜・祝日のスイッチ */
    private static function weekdayOf(array $s): array
    {
        $c = Store::clinic();
        $s['weekday'] = true;
        $s['enabled'] = true;
        $s['tattooOn'] = !empty($c['weekdayTattooOn']);
        $s['artmakeOn'] = !empty($c['weekdayArtmakeOn']);
        $s['items'] = array_map(fn($it) => ['enabled' => !empty($it['weekdayEnabled'])] + array_diff_key($it, ['enabled' => 1]), $s['items']);
        $s['slots'] = self::weekdaySlots($s['slots']);
        // 公開（予約申請フォームと入れ替え）したら、予約申請フォームの LIFF で開く
        $s['liffId'] = !empty($c['weekdayLive']) ? (string) (config()['intake']['liff_id'] ?? '') : '';
        return $s;
    }

    /**
     * 1本のページ（院長 12/9）：日曜メニュー限定日と水曜・祝日を同じページで受ける。水曜・祝日は公開（weekdayLive）後か、スタッフのデモのときだけ。
     * 日付ごとに、その日の形（日曜か水曜・祝日か）の決め方で計算する
     */
    /** 「日曜日限定Web予約はこちら」から開いたとき（?sunday=1）：日曜メニュー限定日だけ（院長 12/9） */
    public static bool $sundayOnly = false;

    public static function modes(bool $preview = false): array
    {
        if (self::$sundayOnly) {
            return [false];
        }
        return self::$demo || $preview || !empty(Store::clinic()['weekdayLive']) ? [false, true] : [false];
    }

    /** $wd の形（true：水曜・祝日）で $fn を計算する */
    public static function under(bool $wd, callable $fn): mixed
    {
        $old = self::$weekday;
        self::$weekday = $wd;
        try {
            return $fn();
        } finally {
            self::$weekday = $old;
        }
    }

    /** 選べる時刻を、受け付ける形ごとに計算してまとめる（日付は形ごとに分かれている）。所要時間などは時刻の出た形のもの */
    public static function across(callable $fn): array
    {
        $out = null;
        $slots = [];
        $open = false;
        foreach (self::modes() as $wd) {
            $r = self::under($wd, $fn);
            $sl = (array) ($r['slots'] ?? []);
            if ($out === null || ($slots === [] && $sl !== [])) {
                $out = $r;
            }
            $slots += $sl;
            $open = $open || !empty($r['open']);
        }
        ksort($slots);
        if ($slots !== []) {
            unset($out['error']);
            $out['ok'] = true;
        }
        if (array_key_exists('open', $out)) {
            $out['open'] = $open;
        }
        $out['slots'] = (object) $slots;
        return $out;
    }

    /** 予約の日の形（true：水曜・祝日）。日曜メニュー限定日（日曜の受付日時の日）は日曜 */
    public static function modeOfDate(string $date): bool
    {
        if (!in_array(true, self::modes(), true)) {
            return false;
        }
        $sunday = self::under(false, fn() => self::openDates());
        return !in_array($date, $sunday, true) && in_array($date, self::under(true, fn() => self::weekdayDates(self::baseSettings()['slots'])), true);
    }

    /** 予約ページに出す設定：受け付ける形のどれかでオンのメニュー・区分を出す */
    public static function pageSettings(bool $preview = false, bool $all = false): array
    {
        $one = fn(bool $wd) => self::under($wd, fn() => $preview ? self::previewSettings($all) : self::settings());
        $s = $one(false);
        if (!in_array(true, self::modes($preview), true)) {
            return $s;
        }
        $w = $one(true);
        $sOn = (bool) $s['enabled'];
        $wOn = array_column($w['items'], 'enabled', 'id');
        $s['items'] = array_map(fn($it) => ['enabled' => ($sOn && ($it['enabled'] ?? true) !== false) || ($wOn[$it['id']] ?? false) !== false] + $it, $s['items']);
        $s['tattooOn'] = ($sOn && $s['tattooOn']) || $w['tattooOn'];
        $s['artmakeOn'] = ($sOn && $s['artmakeOn']) || $w['artmakeOn'];
        $s['enabled'] = true;
        $s['weekday'] = true;
        return $s;
    }

    /** 水曜・祝日の受付時間帯（[[開始分, 終了分], ...]） */
    public static function weekdayWindows(?string $date = null): array
    {
        $lines = preg_split('/\R/', (string) (Store::clinic()['weekdayHours'] ?? '') ?: self::WEEKDAY_HOURS);
        // 日付を付けた行（例：2026-12-23 10:00-17:00）は、その日だけの受付時間（院長 12/11：ときどき17時に閉める日がある）
        $dated = $date === null ? [] : array_values(array_filter(array_map(fn($l) => str_starts_with(trim($l), $date . ' ') ? trim(substr(trim($l), 11)) : null, $lines)));
        $out = [];
        foreach ($dated ?: array_filter($lines, fn($l) => !preg_match('/^\d{4}-/', trim($l))) as $l) {
            if (preg_match('/^(\d{1,2}):(\d{2})-(\d{1,2}):(\d{2})$/', trim($l), $m)) {
                $a = (int) $m[1] * 60 + (int) $m[2];
                $b = (int) $m[3] * 60 + (int) $m[4];
                if ($b > $a) {
                    $out[] = [$a, $b];
                }
            }
        }
        return $out ?: [[600, 1110]];
    }

    /** 水曜・祝日の受付日：今日から5か月先の月末まで。日曜メニュー限定日（日曜の受付日時の日）は除く */
    public static function weekdayDates(array $sundaySlots = [], ?string $today = null): array
    {
        $today ??= now_in_clinic()['date'];
        $until = (new DateTimeImmutable(substr($today, 0, 7) . '-01'))->modify('+5 months')->modify('last day of this month')->format('Y-m-d');
        $sunday = array_map(fn($l) => substr((string) $l, 0, 10), $sundaySlots);
        $weekdays = Store::publicInfo()['intakeWeekdays'] ?? [3];
        $dates = [...HomepageDays::intakeDates(), ...HomepageDays::tentativeDates($today)];
        for ($d = new DateTimeImmutable($today); $d->format('Y-m-d') <= $until; $d = $d->modify('+1 day')) {
            if (in_array((int) $d->format('w'), $weekdays, true)) {
                $dates[] = $d->format('Y-m-d');
            }
        }
        $dates = array_values(array_unique(array_filter($dates, fn($x) => $x >= $today && $x <= $until && !in_array($x, $sunday, true))));
        sort($dates);
        return $dates;
    }

    private static function weekdaySlots(array $sundaySlots): array
    {
        $hm = fn(int $m) => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $out = [];
        foreach (self::weekdayDates($sundaySlots) as $d) {
            foreach (self::weekdayWindows($d) as [$a, $b]) {
                $out[] = "{$d} {$hm($a)}-{$hm($b)}";
            }
        }
        return $out;
    }

    private static function baseSettings(): array
    {
        $c = Store::clinic();
        return [
            'enabled' => (bool) ($c['tattooEnabled'] ?? false),
            'laneId' => (string) ($c['tattooLaneId'] ?? ''),
            'menuId' => (string) ($c['tattooMenuId'] ?? ''),
            'explainLaneId' => (string) ($c['tattooExplainLaneId'] ?? ''),
            'explainMenuId' => (string) ($c['tattooExplainMenuId'] ?? ''),
            'slots' => array_values(array_filter((array) ($c['tattooSlots'] ?? []), 'is_string')),
            // LINE の中でこのページを開く LIFF アプリの ID（LINE Developers で作る。エンドポイントは …/tattoo/）。空なら LINE を使わない
            'liffId' => (string) ($c['tattooLiffId'] ?? ''),
            'machine' => (string) ($c['tattooMachine'] ?? ''),
            // 日曜メニューのうち、タトゥー除去・アートメイク除去をそれぞれ受け付けるか（省くとオン）
            'tattooOn' => ($c['tattooKindOn'] ?? true) !== false,
            'artmakeOn' => ($c['artmakeKindOn'] ?? true) !== false,
            // タトゥー除去・アートメイク除去の分類（予約ページで分類を選ぶときの名前）
            'removalCategory' => (string) ($c['removalCategory'] ?? '') !== '' ? (string) $c['removalCategory'] : self::REMOVAL_CATEGORY,
            // 予約ページに出す順（"tattoo"・"artmake"・日曜メニューの id）。ないものは後ろに今の順で
            'order' => array_values(array_filter((array) ($c['sundayOrder'] ?? []), 'is_string')),
            // タトゥー以外に日曜に受け付けるメニュー（normalizeItems の形）。まだ保存していなければプリセット
            // 分類を入れる前（11/19）に保存したものは、見本の分類を使う
            'items' => array_key_exists('sundayMenus', $c)
                ? array_map(
                    // 顔のメニューか（11/20 より前に保存したものは見本の分け方）
                    fn($it) => (array_key_exists('category', $it) ? $it : $it + ['category' => self::PRESET_CATEGORY[$it['id']] ?? '']) + ['neobo' => self::face($it)],
                    array_values(array_filter((array) $c['sundayMenus'], fn($it) => is_array($it) && !empty($it['id'])))
                )
                : self::presets(),
        ];
    }

    // 11/21 に「除去・レーザー」から改名（院長：体・唇の黒ずみ美白トーニングを入れるため）
    public const REMOVAL_CATEGORY = '除去・美白・レーザー';
    /** プリセットの分類（院長 11/19：まず分類を選び、次にメニュー） */
    private const PRESET_CATEGORY = [
        'botox' => '注射・注入', 'hyperhidrosis' => '注射・注入', 'hyaluronic' => '注射・注入', 'juvelook' => '注射・注入', 'babycollagen' => '注射・注入',
        'miraclel' => '注射・注入', 'fatx' => '注射・注入', 'sunekos' => '注射・注入', 'fillroad' => '注射・注入', 'rejuran' => '注射・注入', 'tapink' => '注射・注入',
        'pinkglow' => '注射・注入', 'tranestamp' => '注射・注入', 'juveacell' => '注射・注入', 're2o' => '注射・注入',
        'hokuro' => '除去・美白・レーザー', 'spot' => '除去・美白・レーザー', 'dyelaser' => '除去・美白・レーザー', 'isotretinoin' => '内服', 'zoskin' => 'ゼオスキン',
        'tcapeel' => 'ピーリング', 'amalfi' => 'ピーリング', 'massagepeel' => 'ピーリング', 'milano' => 'ピーリング', 'salicylic' => 'ピーリング',
        'laserhair' => '脱毛', 'needlehair' => '脱毛',
        // 11/19 追加（院長「全部日曜に入れて。オンオフはこっちで」。すべてオフ）
        'dermapen' => 'ダーマペン', 'velvet' => 'ダーマペン', 'supervelvet' => 'ダーマペン',
        'co2frac' => '除去・美白・レーザー', 'darktoning' => '除去・美白・レーザー', 'tightening' => '除去・美白・レーザー', 'spotmonitor' => '除去・美白・レーザー',
        'hifu' => 'たるみ', 'mouthsag' => 'たるみ', 'sagging' => 'たるみ', 'marionette' => 'たるみ', 'neckwrinkle' => 'たるみ', 'ponyorin' => 'たるみ',
        'scalp' => '薄毛', 'agafaga' => '薄毛',
    ];
    private const M = 'lane-main';
    private const N = ['lane-1', 'lane-3'];
    private const MEMO = 'menu-s000099DC1'; // 予約（メモに自由記載）
    /** 機器・ベッド・レーンのルールは ClinicRules にまとめてある（院長 11/28） */
    public const GENTLEMAX = ClinicRules::GENTLEMAX;
    public const PICO = ClinicRules::PICO;
    public const CO2 = ClinicRules::CO2;
    public const CO2_SMALL = ClinicRules::CO2_SMALL;
    public const BED2_LANE = ClinicRules::MAIN;
    public const CO2_MOVE_LANE = ClinicRules::MACHINES[ClinicRules::CO2]['moveTo'];
    /** 針脱毛の確定の連絡・予約ページの「ご来院前のお願い」（院長 11/28） */
    public const NEEDLE_NOTICE = '施術の約14日前を目安に、施術をご希望の部位の毛を一度剃り、その後は剃らずに伸ばした状態でお越しください。';
    /** 黒ずみ美白トーニング（院長 11/21） */
    public const TONING_MENU = '黒ずみトーニング';
    private const TONING_PARTS = ['リップ（唇・口角。アートメイク不可）', '両脇', 'ニップル（乳首＋乳輪）', 'デリケートゾーン（V・I）', '臀部（Oライン不可）'];
    private const TONING_NOTE = 'リップは口紅、脇は制汗剤を落としてお越しください。VI・お尻は受診前に拭き取りまたは洗浄をお願いします。毛の自己処理は前日までに済ませてください。';

    /** 名前で予約のメニューを探す（なければ空） */
    private static function menuByName(string $name): string
    {
        foreach (Db::i()->all('menu') as $m) {
            if (($m['name'] ?? '') === $name && !empty($m['active']) && empty($m['deleted'])) {
                return $m['id'];
            }
        }
        return '';
    }
    private const CONSULT = 'menu-s0000BB7B7'; // 完全初診
    /**
     * 日曜メニューのプリセット（11/19、スプレッドシート「予約枠時間一覧」のシート1・公開治療メニュー照合_20260820・予約エンジンルールから）。すべてオフ。
     * [id, 名前, 初診の分, 初診のレーン, 初診のメニュー, 再診の分, 再診のレーン, 再診のメニュー, ご来院前のお願い]
     * 初診は医師の診察の枠だけ（メイン）。看護師の施術は1番・3番。
     * 入れていないもの：麻酔の後に施術が続くもの（ダーマペン・ヴェルヴェット・炭酸ガス・モニター）、時間が部位や方式で決まるもの（脱毛・ハイフ・トラネ・ピンクグロー・フィルロード）、
     * 「要承認」のもの（Qスイッチルビー・リトゥオ／ジュブアセル・たるみ・外用剤）、予約の要らない商品購入
     */
    private const PRESETS = [
        ['botox', 'ボトックス注射', 20, [self::M], 'menu-s0000C1A4E', 10, [self::M], 'menu-s00009A18E', ''],
        ['hyperhidrosis', '多汗症ボトックス', 20, [self::M], 'menu-s0000C1A4E', 15, [self::M], 'menu-s00009A18E', ''],
        ['hyaluronic', 'ヒアルロン酸注射', 30, [self::M], 'menu-s00009A0D8', 20, [self::M], 'menu-s00009A0D8', ''],
        ['juvelook', 'ジュベルックボリューム', 30, [self::M], self::MEMO, 20, [self::M], self::MEMO, ''],
        ['babycollagen', 'ベビーコラーゲン', 30, [self::M], self::MEMO, 20, [self::M], self::MEMO, ''],
        ['miraclel', 'ミラクルL注射', 30, [self::M], 'menu-s00009A0D8', 20, [self::M], 'menu-s00009A0D8', ''],
        ['fatx', 'Fat X（脂肪溶解注射）', 30, [self::M], 'menu-s00009A18F', 15, [self::M], 'menu-s00009A191', ''],
        ['sunekos', 'スネコス', 30, [self::M], 'menu-s00009E6B7', 15, [self::M], 'menu-s000099E63', ''],
        ['hokuro', 'ほくろ除去', 20, [self::M], 'menu-s00009A192', 0, [], '', ''],
        // ほくろ除去：個数を1つ選ぶ（院長 11/19。時間は時間表「初診ほくろまとめ15」20分・「20以上」30分。1〜4個は表にないので20分）。初診のみ・医師レーン
        // （PRESETS の 'hokuro' は下で部位の形に置き換える）
        // シミ取り（時間表「初診シミ」20分・登録「シミまとめ標準20分」。どちらも医師レーン。院長 11/19）
        ['spot', 'シミ取り', 20, [self::M], 'menu-x003', 20, [self::M], 'menu-s000099B91', ''],
        ['dyelaser', '色素レーザー（ダイレーザー）', 20, [self::M], self::CONSULT, 10, [self::M], 'menu-s00009A3AE', ''],
        ['isotretinoin', 'イソトレチノイン', 15, [self::M], self::MEMO, 10, [self::M], self::MEMO, ''],
        ['tcapeel', 'TCAピーリング', 15, [self::M], self::MEMO, 10, [self::M], self::MEMO, ''],
        ['amalfi', 'アマルフィーピール', 15, [self::M], self::MEMO, 20, self::N, self::MEMO, ''],
        ['zoskin', 'ゼオスキンヘルス（カウンセリング）', 15, [self::M], self::MEMO, 15, [self::M], self::MEMO, ''],
        ['massagepeel', 'マッサージピール', 15, [self::M], self::CONSULT, 20, self::N, 'menu-s00009A18A', ''],
        ['milano', 'ミラノリピール', 15, [self::M], self::CONSULT, 20, self::N, 'menu-s00009A18B', ''],
        ['salicylic', 'サリチル酸ピーリング', 15, [self::M], self::CONSULT, 20, self::N, 'menu-s00009A18C', ''],
    ];

    /** レーザー脱毛の部位ごとの時間（シート1「レーザー脱毛」。施術後の掃除とカルテ記載込み）。[部位, 男性の分, 女性の分] */
    /**
     * レーザー脱毛の部位（ホームページ「医療脱毛」の料金表の部位分け・並び。院長 11/20）。[部位, 女性の分, 男性の分]。男性だけの部位は女性を null。
     * 鼻下＋顎・鼻下＋顎＋顎下のセットは入れない（ばらの部位を複数選ぶ。まとめて選んだときは予約枠時間一覧のまとめの時間）。
     * 時間は予約枠時間一覧（11/20 時点）。スプレッドシートから受け取ったら、そちらに合わせる（applyLaserSheet）
     */
    private const LASER_HAIR_PARTS = [
        ['眉上・眉間', 10, 10], ['鼻下', 5, 10], ['顎', 5, 10], ['顎下', 5, 10], ['両頬', null, 5],
        ['両ワキ', 5, 5], ['乳輪(太い毛のみ)', 5, 5], ['へそ周り(濃い毛のみ)', 5, 5],
        ['肘上10cm', 5, 5], ['肘～指先', 25, 25], ['Vライン前面', 5, 5], ['I+Oライン', 15, 20], ['手+指', 5, 5],
        ['太もも', 30, 40], ['膝', 10, 10], ['スネ', 20, 30], ['足甲～指先', 5, 5],
    ];

    /** レーザー脱毛の部位（$col 1：女性、2：男性） */
    private static function laserParts(int $col): array
    {
        return array_values(array_map(fn($r) => ['name' => $r[0], 'minutes' => $r[$col]], array_filter(self::LASER_HAIR_PARTS, fn($r) => $r[$col] !== null)));
    }

    /** 保存済みのレーザー脱毛を、ホームページの部位分けに置き換える（本番の一覧の入れ替え用）。予約枠時間一覧を受け取っていれば、その時間 */
    public static function laserHairParts(array $it): array
    {
        return self::applyLaserSheet([...$it, 'partGroups' => [['name' => '女性', 'parts' => self::laserParts(1)], ['name' => '男性', 'parts' => self::laserParts(2)]], 'pickOne' => false]);
    }

    /**
     * 予約枠時間一覧（スプレッドシート「シート1」のA・B列）の名前と、ホームページの部位の対応。
     * まとめの行（鼻下+顎 など）は、その部位をすべて選んだときにまとめの時間を使う（院長 11/20）
     */
    private const LASER_SHEET_NAME = [
        '眉上・眉間' => '眉', '乳輪(太い毛のみ)' => '乳輪', 'へそ周り(濃い毛のみ)' => 'へそ回り', '肘～指先' => '前腕～手先',
        'Vライン前面' => 'V', 'I+Oライン' => 'IO', '太もも' => '大腿', 'スネ' => '下腿',
    ];
    private const LASER_SHEET_COMBOS = [
        '下肢全部' => ['大腿', '膝', '下腿', '足甲～指先'],
        '鼻下+顎+顎下' => ['鼻下', '顎', '顎下'],
        '下腿～足先' => ['下腿', '足甲～指先'],
        '鼻下+顎' => ['鼻下', '顎'],
        'VIO' => ['V', 'IO'],
    ];

    /** 部位の名前をくらべるときの形（全角・半角と、波線 ～ 〜 ~ の違いをそろえる） */
    private static function sheetKey(string $name): string
    {
        return str_replace(['~', '〜', '∼'], '～', normalize_width(js_trim($name)));
    }

    /** ホームページの部位の名前 → 予約枠時間一覧の名前 */
    private static function sheetNameOf(string $name): string
    {
        $k = self::sheetKey($name);
        foreach (self::LASER_SHEET_NAME as $from => $to) {
            if (self::sheetKey($from) === $k) {
                return self::sheetKey($to);
            }
        }
        return $k;
    }

    /**
     * 予約枠時間一覧のセルの値（行ごとの配列）から、レーザー脱毛の時間を読む。
     * ['女' => [名前 => 分], '男' => [...], 'explain' => 初診説明の分]。読めなければ null
     */
    public static function parseTimeSheet(array $rows): ?array
    {
        $out = ['女' => [], '男' => [], 'explain' => 0];
        $sex = '';
        $num = fn($v) => preg_match('/^(\d{1,3})\s*分?$/u', normalize_width(js_trim((string) $v)), $m) ? (int) $m[1] : null;
        foreach ($rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $a = self::sheetKey((string) ($r[0] ?? ''));
            $b = $num($r[1] ?? '');
            if ($a === '男' || $a === '女') {
                $sex = $a;
            } elseif ($a === '初診説明' && $b !== null) {
                $out['explain'] = $b;
            } elseif ($sex !== '' && $a !== '' && $b !== null && $b >= 5 && $b <= self::MAX_ITEM_MINUTES && $b % 5 === 0) {
                $out[$sex][$a] = $b;
            }
        }
        return $out['女'] !== [] && $out['男'] !== [] ? $out : null;
    }

    /** レーザー脱毛の部位の時間と、まとめの時間・初診説明を、受け取った予約枠時間一覧に合わせる（なければそのまま） */
    public static function applyLaserSheet(array $it, ?array $sheet = null): array
    {
        $sheet ??= Db::i()->meta('laserHairSheet');
        if (!is_array($sheet) || ($it['partGroups'] ?? []) === []) {
            return $it;
        }
        foreach ($it['partGroups'] as &$g) {
            $times = $sheet[$g['name'] === '男性' ? '男' : ($g['name'] === '女性' ? '女' : '')] ?? null;
            if (!is_array($times)) {
                continue;
            }
            // 前に受け取った時間も、名前の形をそろえて使う
            $times = array_combine(array_map(fn($k) => self::sheetKey((string) $k), array_keys($times)), array_values($times));
            $idx = [];
            foreach ($g['parts'] as $i => &$pt) {
                $key = self::sheetNameOf($pt['name']);
                $idx[$key] = $i;
                if (isset($times[$key])) {
                    $pt['minutes'] = $times[$key];
                }
            }
            unset($pt);
            $g['combos'] = [];
            foreach (self::LASER_SHEET_COMBOS as $name => $parts) {
                $name = self::sheetKey($name);
                $parts = array_map(fn($p) => self::sheetKey($p), $parts);
                if (isset($times[$name]) && array_diff($parts, array_keys($idx)) === []) {
                    $g['combos'][] = ['parts' => array_map(fn($p) => $idx[$p], $parts), 'minutes' => $times[$name]];
                }
            }
        }
        unset($g);
        if (($sheet['explain'] ?? 0) >= 5) {
            $it['firstMinutes'] = $sheet['explain'];
        }
        return $it;
    }

    /**
     * 予約枠時間一覧を受け取る（スプレッドシートの Apps Script から）。保存して、日曜メニューのレーザー脱毛の時間を合わせる。
     * シートが消された・壊れた（部位やまとめの行・初診説明が足りない、時間が数字でない）ときは何も変えず、前に受け取った時間のまま動く。
     * 断った理由は meta laserHairSheetError に残し、Apps Script には失敗を返す（院長 11/20）
     */
    public static function receiveTimeSheet(array $rows): array
    {
        $sheet = self::parseTimeSheet($rows);
        $missing = $sheet === null ? ['男・女の表'] : self::sheetMissing($sheet);
        if ($missing !== []) {
            $reason = '予約枠時間一覧が足りないため、取り込みませんでした（前の時間のまま）：' . implode('、', array_slice($missing, 0, 10)) . (count($missing) > 10 ? ' ほか' : '');
            Db::i()->setMeta('laserHairSheetError', ['at' => now_iso(), 'reason' => $reason]);
            throw new StoreError('invalid', $reason);
        }
        $prev = Db::i()->meta('laserHairSheet');
        if (is_array($prev)) {
            Db::i()->setMeta('laserHairSheetPrev', $prev);
        }
        Db::i()->setMeta('laserHairSheet', [...$sheet, 'at' => now_iso()]);
        Db::i()->setMeta('laserHairSheetError', null);
        $c = Store::clinic();
        $changed = 0;
        if (array_key_exists('sundayMenus', $c)) {
            $items = self::settings()['items'];
            foreach ($items as &$it) {
                if (($it['id'] ?? '') === 'laserhair') {
                    $next = self::applyLaserSheet($it, $sheet);
                    $changed += (int) ($next !== $it);
                    $it = $next;
                }
            }
            unset($it);
            if ($changed) {
                Store::updateClinic(['sundayMenus' => $items], ['id' => 'system', 'name' => '予約枠時間一覧（スプレッドシート）']);
            }
        }
        return ['ok' => true, 'female' => count($sheet['女']), 'male' => count($sheet['男']), 'changed' => $changed];
    }

    /** 受け取ったシートに足りないもの（予約ページの部位・まとめの行・初診説明）。全部そろっていれば空 */
    private static function sheetMissing(array $sheet): array
    {
        $missing = [];
        if (($sheet['explain'] ?? 0) < 5) {
            $missing[] = '初診説明';
        }
        foreach ([1 => '女', 2 => '男'] as $col => $sex) {
            $need = [];
            foreach (self::LASER_HAIR_PARTS as $r) {
                if ($r[$col] !== null) {
                    $need[] = self::sheetNameOf($r[0]);
                }
            }
            foreach (self::LASER_SHEET_COMBOS as $name => $parts) {
                if (array_diff(array_map(fn($p) => self::sheetKey($p), $parts), $need) === []) {
                    $need[] = self::sheetKey($name);
                }
            }
            foreach ($need as $n) {
                if (!isset($sheet[$sex][$n])) {
                    $missing[] = "{$sex}の{$n}";
                }
            }
        }
        return $missing;
    }

    /** 予約枠時間一覧の取り込みの状況（設定の画面に出す） */
    public static function sheetStatus(): array
    {
        $ok = Db::i()->meta('laserHairSheet');
        $err = Db::i()->meta('laserHairSheetError');
        return ['at' => is_array($ok) ? (string) ($ok['at'] ?? '') : '', 'errorAt' => is_array($err) ? (string) $err['at'] : '', 'error' => is_array($err) ? (string) $err['reason'] : ''];
    }

    /** プリセットを今の設定に合わせて出す（ないレーン・使えないメニューは空にする。オフなので、オンにするときに選び直す） */
    public static function presets(): array
    {
        [$lanes, $menus] = Store::laneAndMenuIds();
        $out = [];
        foreach (self::PRESETS as [$id, $name, $fm, $fl, $fmenu, $rm, $rl, $rmenu, $note]) {
            $out[] = [
                'id' => $id, 'name' => $name, 'enabled' => false,
                'firstMinutes' => $fm, 'firstLaneIds' => array_values(array_intersect($fl, $lanes)), 'firstMenuId' => in_array($fmenu, $menus, true) ? $fmenu : '',
                'repeatMinutes' => $rm, 'repeatLaneIds' => array_values(array_intersect($rl, $lanes)), 'repeatMenuId' => in_array($rmenu, $menus, true) ? $rmenu : '',
                'machine' => '', 'note' => $note, 'partGroups' => [], 'countPerMinute' => 0, 'maxMinutes' => 0,
            ];
        }
        $lane = fn(array $ids) => array_values(array_intersect($ids, $lanes));
        $menu = fn(string $id) => in_array($id, $menus, true) ? $id : '';
        // 医療脱毛（シート1・予約エンジンルール「複合/脱毛初回」）：初回は看護師レーンで説明15分を先に取り、続けて部位の照射。
        // 針脱毛は4本で1分。初診は説明15分を足す（1件の上限は180分。院長 12/12：最大3時間まで）
        $out[] = [
            'id' => 'laserhair', 'name' => '医療レーザー脱毛', 'enabled' => false,
            // 機器（ジェントルマックスプロ）は1台で1番レーンだけ（院長 11/20）
            'firstMinutes' => 15, 'firstLaneIds' => $lane(['lane-1']), 'firstMenuId' => $menu('menu-s0000A43A3'),
            'repeatMinutes' => 0, 'repeatLaneIds' => $lane(['lane-1']), 'repeatMenuId' => $menu('menu-s0000A1344'),
            'machine' => self::GENTLEMAX, 'note' => '',
            'partGroups' => [
                ['name' => '女性', 'parts' => self::laserParts(1)],
                ['name' => '男性', 'parts' => self::laserParts(2)],
            ],
            'countPerMinute' => 0, 'maxMinutes' => 0, 'creamAsk' => true,
        ];
        $out[count($out) - 1] = self::applyLaserSheet($out[count($out) - 1]);
        // 麻酔つきの注入（院長 11/19：スタンプ系〈フィルロード・TAピンク・ピンクグロー・トラネキサム酸スタンプ〉の施術は麻酔によらず20分、ジュブアセル・リトゥオは30分。リトゥオは医師のみ）
        $flow = fn(string $id, string $name, array $treatLanes, string $treatMenu, int $cream, int $inj, string $machine) => [
            'id' => $id, 'name' => $name, 'enabled' => false,
            'firstMinutes' => 20, 'firstLaneIds' => $lane([self::M]), 'firstMenuId' => $menu(self::CONSULT),
            'repeatMinutes' => 0, 'repeatLaneIds' => $lane($treatLanes), 'repeatMenuId' => $menu($treatMenu),
            'machine' => $machine, 'note' => '', 'partGroups' => [], 'countPerMinute' => 0, 'maxMinutes' => 0,
            'flow' => true, 'creamMinutes' => $cream, 'injectionMinutes' => $inj, 'anesLaneIds' => $lane(['lane-4']),
            'creamMenuId' => $menu(self::MEMO), 'neoboMenuId' => $menu('menu-s0000B6B52'), 'doctorMenuId' => $menu(self::MEMO), 'doctorLaneId' => in_array(self::M, $lanes, true) ? self::M : '',
        ];
        $out[] = $flow('fillroad', 'フィルロード', self::N, 'menu-s0000B6EB7', 20, 20, ClinicRules::INNERFILL);
        $out[] = $flow('tapink', 'トラネ＋ピンク（TAピンク）', self::N, 'menu-s0000B6EB5', 20, 20, ClinicRules::INNERFILL);
        $out[] = $flow('pinkglow', 'ピンクグロー', self::N, 'menu-s0000B6EB5', 20, 20, ClinicRules::INNERFILL);
        $out[] = $flow('tranestamp', 'トラネキサム酸スタンプ注射', self::N, 'menu-s0000B6EB5', 20, 20, ClinicRules::INNERFILL);
        $out[] = $flow('juveacell', 'ジュブアセル', self::N, 'menu-s0000D0B81', 30, 30, ClinicRules::INNERFILL);
        $out[] = $flow('re2o', 'リトゥオ', [self::M], 'menu-s0000D14AA', 30, 30, '');
        // ダーマペン系・炭酸ガス（予約エンジンルール「複合/麻酔施術」：麻酔クリーム10分の40〜60分後に施術。ダーマペン系は共通機器でレーン横断の重複禁止。炭酸ガスの施術はメイン）。
        // 施術時間：ヴェルヴェット・スーパーヴェルヴェットは時間表の20分、ダーマペンは30分（自由10〜90分のため仮。オンにする前に確かめる）、炭酸ガスは全顔15分
        // 麻酔は麻酔クリームだけなので、麻酔の注射の時間は0（予約ページで麻酔の注射を選べない。院長 11/20）
        // 並びはヴェルヴェット・スーパーヴェルヴェット・ダーマペン（院長 12/10）
        $out[] = $flow('velvet', 'ヴェルヴェットスキン', self::N, 'menu-x036', 20, 0, 'ダーマペン');
        $out[] = $flow('supervelvet', 'スーパーヴェルヴェットスキン', self::N, 'menu-x037', 20, 0, 'ダーマペン');
        $out[] = $flow('dermapen', 'ダーマペン', self::N, 'menu-x093', 20, 0, 'ダーマペン'); // 施術20分（院長 12/10。もとは30分）
        // 炭酸ガスは範囲で施術の時間：全顔15分・部分10分（麻酔の種類によらない。院長 11/20）
        $out[] = [...$flow('co2frac', '炭酸ガスフラクショナル', [self::M], 'menu-s0000A7D2D', 15, 0, '炭酸ガス'),
            'partGroups' => [['name' => '範囲', 'parts' => [['name' => '全顔', 'minutes' => 15], ['name' => '部分', 'minutes' => 10]]]], 'pickOne' => true, 'pickLabel' => '範囲'];
        // 決まった時間のもの（時間表・公開治療メニュー照合から。初診は医師の診察だけ）
        $fixed = fn(string $id, string $name, int $fm, string $fmenu, int $rm, array $rl, string $rmenu, string $machine = '') => [
            'id' => $id, 'name' => $name, 'enabled' => false,
            'firstMinutes' => $fm, 'firstLaneIds' => $fm > 0 ? $lane([self::M]) : [], 'firstMenuId' => $fm > 0 ? $menu($fmenu) : '',
            'repeatMinutes' => $rm, 'repeatLaneIds' => $rm > 0 ? $lane($rl) : [], 'repeatMenuId' => $rm > 0 ? $menu($rmenu) : '',
            'machine' => $machine, 'note' => '', 'partGroups' => [], 'countPerMinute' => 0, 'maxMinutes' => 0,
        ];
        // Qスイッチルビーレーザーはシミ取りと同じなので、シミ取りに統合（院長 11/20）
        $out[] = $fixed('tightening', 'レーザーシャワー・タイトニングレーザー', 20, self::CONSULT, 15, ['lane-1'], 'menu-x030', self::GENTLEMAX);
        $out[] = $fixed('spotmonitor', 'シミ・くすみ・肝斑の集中治療モニター', 20, 'menu-x018', 15, [self::M], 'menu-x028');
        $out[] = $fixed('mouthsag', '口元たるみ集中治療', 20, 'menu-mw7qa5ak-95be93', 30, [self::M], 'menu-x099');
        $out[] = $fixed('sagging', 'たるみ治療', 20, 'menu-mw7qa5ak-95be93', 0, [], '');
        $out[] = $fixed('marionette', 'マリオネットライン治療', 30, 'menu-s00009A0D8', 20, [self::M], 'menu-s00009A0D8');
        $out[] = $fixed('neckwrinkle', '首のしわ治療', 20, 'menu-mw7qa5ak-95be93', 0, [], '');
        $out[] = $fixed('ponyorin', 'ぽにょりん', 20, self::CONSULT, 0, [], '');
        $out[] = $fixed('scalp', '頭皮注射（毛髪成長因子）', 20, 'menu-x013', 15, [self::M], 'menu-x027');
        // AGA・FAGA：初診は「保険の日に案内」（時間表）なので受けない。再診の薬の相談15分だけ
        $out[] = $fixed('agafaga', 'AGA・FAGA（お薬の再診）', 0, '', 15, [self::M], 'menu-x101');
        // ハイフ（時間表）：初めては看護師のカウンセリング15分を足す。コース×部位の時間。オーダーメイドは各部位＋15分。脱毛とは別機械
        $hifu = [['顔＋顎下', 45, 30], ['顔', 30, 20], ['頬', 15, 10], ['顎下', 15, 10], ['首', 15, 10]];
        $out[] = [
            'id' => 'hifu', 'name' => 'ハイフ', 'enabled' => false,
            'firstMinutes' => 15, 'firstLaneIds' => $lane(self::N), 'firstMenuId' => $menu('menu-x041'),
            'repeatMinutes' => 0, 'repeatLaneIds' => $lane(self::N), 'repeatMenuId' => $menu('menu-s0000C0E47'),
            'machine' => 'ハイフ', 'note' => '',
            'partGroups' => [
                ['name' => 'スタンダード・引き締め', 'parts' => array_map(fn($r) => ['name' => $r[0], 'minutes' => $r[1]], $hifu)],
                ['name' => 'オーダーメイド', 'parts' => array_map(fn($r) => ['name' => $r[0], 'minutes' => $r[1] + 15], $hifu)],
                ['name' => 'ライト', 'parts' => array_map(fn($r) => ['name' => $r[0], 'minutes' => $r[2]], $hifu)],
                ['name' => '頬または顎下の脂肪集中', 'parts' => [['name' => '1部位', 'minutes' => 15]]],
            ],
            'countPerMinute' => 0, 'maxMinutes' => 0,
        ];
        $out[] = [
            // 初診も受ける（院長 11/20）：説明15分に続けて本数の施術（3番レーン）
            'id' => 'needlehair', 'name' => '針脱毛', 'enabled' => false,
            'firstMinutes' => 15, 'firstLaneIds' => $lane(['lane-3', 'lane-1']), 'firstMenuId' => $menu('menu-s0000A43A3'),
            // 針脱毛の機器は1台。なるべく3番、だめなら1番（院長 11/28）
            'repeatMinutes' => 0, 'repeatLaneIds' => $lane(['lane-3', 'lane-1']), 'repeatMenuId' => $menu('menu-s0000B6B1C'),
            'machine' => ClinicRules::NEEDLE, 'note' => self::NEEDLE_NOTICE, 'partGroups' => [], 'countPerMinute' => 4, 'maxMinutes' => 180, 'needle' => true,
        ];
        // 体・唇の黒ずみ美白トーニング（女性看護師が照射。機器はディスカバリーピコプラス：タトゥー・シミ取りと同じ。院長 11/21）
        // 初診：脱毛と同じく1番・3番で説明10分＋照射（1部位10分、追加1部位ごとに5分）。再診：1部位10分、追加1部位ごとに5分（院長 11/21）
        $tone = self::menuByName(self::TONING_MENU);
        $out[] = [
            'id' => 'darktoning', 'name' => '体・唇の黒ずみ美白トーニング', 'enabled' => false,
            'firstMinutes' => 10, 'firstBase' => 5, 'firstLaneIds' => $lane(self::N), 'firstMenuId' => $tone,
            'repeatMinutes' => 5, 'repeatLaneIds' => $lane(self::N), 'repeatMenuId' => $tone,
            'machine' => self::PICO, 'note' => self::TONING_NOTE,
            'partGroups' => [['name' => '部位', 'parts' => array_map(fn($n) => ['name' => $n, 'minutes' => 5], self::TONING_PARTS)]],
            'countPerMinute' => 0, 'maxMinutes' => 0, 'pickLabel' => '照射する部位',
        ];
        // ほくろ除去は個数を1つ選ぶ（院長 11/19）。ネオボは顔だけなので、顔以外のメニューはモニターでも撮影の枠を取らない（院長 11/20）
        foreach ($out as &$it) {
            $it['neobo'] = !in_array($it['id'], self::NOT_FACE, true);
            // シミ取りはタトゥー除去と同じ機器（ピコ）
            if ($it['id'] === 'spot') {
                $it['machine'] = self::PICO;
            }
            if ($it['id'] === 'hokuro') {
                // ほくろ除去は炭酸ガスレーザー（院長 11/27）
                $it['machine'] = self::CO2;
                $it = self::hokuroParts($it);
            } elseif ($it['id'] === 'dyelaser') {
                $it = self::dyeParts($it);
            }
        }
        unset($it);
        return self::menus1208(self::reshapeSagging(array_map(fn($it) => $it + ['category' => self::PRESET_CATEGORY[$it['id']] ?? ''], $out)));
    }

    /**
     * たるみの分類を院長の指示どおりに（11/19）：ハイフ → たるみマリオネットライン集中治療（ハイフ＋ヒアルロン酸＋ぽにょりん割引セット）
     * → 首のしわ治療（ヒアルロン酸・肌育注射など）→ その他（自由記載）。口元たるみ集中治療・ぽにょりんはセットにまとめて消す。
     * オン・オフとレーンは今の設定のまま。見本と本番の保存済みの一覧の両方に使う
     */
    /**
     * その他（自由記載・ご希望の治療機器が未決定の方）。たるみ治療もここ（院長 12/8）。
     * 当院の初診と、再診で「この治療は初めて」の方だけ（再診の時間なし）。メイン20分。ご希望の内容は必須。
     * 日曜の予約ページには出さない（院長 12/8。受付オフ）。外用剤のみの予約は取らない方針なので選択肢にしない
     */
    public const OTHER_ITEM = [
        'name' => 'その他（自由記載・ご希望の治療機器が未決定の方）',
        'firstMinutes' => 20, 'firstLaneIds' => ['lane-main'], 'repeatMinutes' => 0, 'repeatLaneIds' => [], 'repeatMenuId' => '',
        'partGroups' => [], 'pickOne' => false, 'pickLabel' => '', 'freeText' => true, 'enabled' => false, 'firstFixed' => false, 'firstBase' => 0, 'countPerMinute' => 0, 'machine' => '', 'note' => '',
    ];

    /**
     * 院長 12/8 のメニューの直し（見本と本番の保存済みの一覧の両方に使う。何度かけても同じ。オン・オフは足したものだけオフ）：
     * - TAピンク → 美白のスタンプ注射、スネコス → スネコスパフォルマ（表示名）
     * - 首のしわ（ヒアルロン酸か肌育注射）：初診 医師20分、再診 医師20分
     * - ジュブアセルは看護師施術（1番・3番、インナーフィル）と医師施術（メイン、機械なし）
     * - ミケランジェロ（脂肪溶解注射）：Fat X と同じ決まり
     * - シミ・くすみ・肝斑の集中治療モニター：初診 メイン20分、再診は残りのスタンプ注射（トラネキサム酸スタンプと同じ：ネオボ・麻酔・看護師施術）。
     *   モニター終了後の経過診察はメイン医師15分（別のメニュー）
     * - トラネキサム酸スタンプ注射は患者の選択肢に出さない（オフのまま）
     * - TCAピーリングはなし。ピーリングの一番上は アマルフィー＋サリチル酸ピーリング（初診 メイン15分、再診 看護師20分）
     */
    public static function menus1208(array $items): array
    {
        [, $menus] = Store::laneAndMenuIds();
        $m = fn(string $id) => in_array($id, $menus, true) ? $id : '';
        $byId = array_column($items, null, 'id');
        $out = [];
        // ルビーフラクショナルは、すでにあれば（院長が直したものも）そのまま。なければ集中治療モニターの後に足す
        $rubyDone = false;
        $amalfiDone = false;
        $menuByName = function (string $name) {
            foreach (Db::i()->all('menu') as $x) {
                if (empty($x['deleted']) && ($x['name'] ?? '') === $name) {
                    return (string) $x['id'];
                }
            }
            return '';
        };
        foreach ($items as $it) {
            $id = $it['id'];
            if (in_array($id, ['juveacelldr', 'michelangelo', 'spotmonitorend'], true) || ($id === 'rubyfrac' && $rubyDone)) {
                continue; // 下で作り直す
            }
            // TCAピーリングはなし（院長 12/8）
            if ($id === 'tcapeel') {
                continue;
            }
            // ピーリングの一番上は アマルフィー＋サリチル酸ピーリング（院長 12/8）。すでにあればそのまま
            if (!isset($byId['amalfisal']) && !$amalfiDone && ($it['category'] ?? '') === 'ピーリング') {
                $amalfiDone = true;
                $out[] = [...($byId['salicylic'] ?? $it), 'id' => 'amalfisal', 'name' => 'アマルフィー＋サリチル酸ピーリング', 'enabled' => false, 'category' => 'ピーリング',
                    'firstMinutes' => 15, 'firstLaneIds' => ['lane-main'], 'firstMenuId' => $menuByName('ピーリング【初診】') ?: (($byId['salicylic'] ?? $it)['firstMenuId'] ?? ''),
                    'repeatMinutes' => 20, 'repeatLaneIds' => ['lane-1', 'lane-3'], 'repeatMenuId' => $menuByName('アマルフィーピール') ?: (($byId['salicylic'] ?? $it)['repeatMenuId'] ?? ''), 'machine' => '', 'note' => ''];
            }
            if ($id === 'isotretinoin') {
                $it['askIso'] = true;
            }
            if ($id === 'hokuro') {
                $it['notice'] = self::HOKURO_NOTICE;
            } elseif ($id === 'tapink') {
                $it['name'] = '美白のスタンプ注射';
            } elseif ($id === 'sunekos') {
                $it['name'] = 'スネコスパフォルマ';
            } elseif ($id === 'neckwrinkle') {
                $it = [...$it, 'name' => '首のしわ（ヒアルロン酸か肌育注射）', 'firstMinutes' => 20, 'firstLaneIds' => ['lane-main'],
                    'repeatMinutes' => 20, 'repeatLaneIds' => ['lane-main'], 'repeatMenuId' => $it['repeatMenuId'] ?? '' ?: $m('menu-s00009A0D8')];
            } elseif ($id === 'juveacell') {
                $it['name'] = 'ジュブアセル（看護師施術）';
            } elseif ($id === 'tranestamp') {
                $it['enabled'] = false;
            } elseif ($id === 'fatx') {
                $it['firstMinutes'] = 20; // Fat X・ミケランジェロとも初診20分（院長 12/8）
            } elseif ($id === 'spotmonitor' && isset($byId['tranestamp'])) {
                $t = $byId['tranestamp'];
                $it = [...$it, 'flow' => true, 'repeatMinutes' => 0, 'repeatLaneIds' => $t['repeatLaneIds'], 'repeatMenuId' => $t['repeatMenuId'], 'machine' => $t['machine'],
                    'creamMinutes' => $t['creamMinutes'], 'injectionMinutes' => $t['injectionMinutes'], 'anesLaneIds' => $t['anesLaneIds'],
                    'creamMenuId' => $t['creamMenuId'], 'neoboMenuId' => $t['neoboMenuId'], 'doctorMenuId' => $t['doctorMenuId'], 'doctorLaneId' => $t['doctorLaneId']];
            }
            $out[] = $it;
            if ($id === 'juveacell') {
                $out[] = [...$it, 'id' => 'juveacelldr', 'name' => 'ジュブアセル（医師施術）', 'enabled' => false, 'repeatLaneIds' => ['lane-main'], 'repeatMenuId' => $m('menu-s0000D14AA'), 'machine' => ''];
            } elseif ($id === 'fatx') {
                $out[] = [...$it, 'id' => 'michelangelo', 'name' => 'ミケランジェロ（脂肪溶解注射）', 'enabled' => false];
            } elseif ($id === 'spotmonitor' && !isset($byId['rubyfrac'])) {
                $rubyDone = true;
                $out[] = self::rubyFrac($m, $menuByName);
            }
            if ($id === 'spotmonitor') {
                // シミ・くすみのモニターだけではないので分類は「その他」（院長 12/10。予約はふつうに取る。手動の申請はその他のご相談だけ）
                $out[] = [...$it, 'id' => 'spotmonitorend', 'name' => 'モニター終了後の経過診察', 'category' => 'その他', 'enabled' => false, 'flow' => false,
                    'firstMinutes' => 0, 'firstLaneIds' => [], 'firstMenuId' => '', 'repeatMinutes' => 15, 'repeatLaneIds' => ['lane-main'], 'repeatMenuId' => $m('menu-x028'), 'machine' => ''];
            }
        }
        // トラネキサム酸スタンプ注射・ミラクルL注射は載せない（院長 12/8。モニターの再診の流れはトラネキサム酸スタンプから写したあと）
        $out = array_values(array_filter($out, fn($x) => !in_array($x['id'], self::NOT_LISTED, true)));
        // 並び：多汗症ボトックスはボトックスのすぐ下、ミケランジェロは Fat X のすぐ下（院長 12/8）
        return self::placeAfter($out, ['hyperhidrosis' => 'botox', 'michelangelo' => 'fatx'], fn($x) => $x['id']);
    }

    /** その他でこれが書かれていたら予約しない（保険診療・保険適用の可能性。院長 12/8） */
    public const GUARD_STOP = ['insurance', 'acne', 'maybe'];

    /** ほくろ除去を選んだときに出す（院長 12/8） */
    public const HOKURO_NOTICE = '盛り上がった・大きなほくろは保険診療の方をご受診ください。';

    /** 載せないメニュー（院長 12/8） */
    public const NOT_LISTED = ['tranestamp', 'miraclel'];

    /**
     * 予約ページの並び順（設定の sundayOrder）を 12/8 の決まりに合わせる：載せないものを外し、
     * 多汗症ボトックスはボトックスの下、ミケランジェロは Fat X の下、足したメニューは元のメニューの下に
     */
    public static function order1208(array $order): array
    {
        $order = array_values(array_filter($order, fn($k) => !in_array($k, self::NOT_LISTED, true) && $k !== 'tcapeel'));
        $order = self::placeAfter($order, ['hyperhidrosis' => 'botox', 'michelangelo' => 'fatx', 'rubyfrac' => 'spotmonitor', 'darktoning' => 'rubyfrac', 'amalfisal' => '@peel'], fn($x) => $x);
        // 注射・注入は院長の決めた順（12/8）。院長の一覧にないもの（Fat X・ミケランジェロ・ピンクグロー）はその後ろ
        $seq = [...self::INJECTION_ORDER, 'fatx', 'michelangelo', 'pinkglow'];
        $at = null;
        foreach ($order as $i => $k) {
            if (in_array($k, $seq, true)) {
                $at ??= $i;
            }
        }
        $rest = array_values(array_filter($order, fn($k) => !in_array($k, $seq, true)));
        $at = $at === null ? count($rest) : count(array_filter(array_slice($order, 0, $at), fn($k) => !in_array($k, $seq, true)));
        array_splice($rest, $at, 0, $seq);
        return $rest;
    }

    /** 注射・注入の並び（院長 12/8） */
    public const INJECTION_ORDER = ['tapink', 'fillroad', 'sunekos', 're2o', 'juveacelldr', 'juveacell', 'botox', 'hyperhidrosis', 'babycollagen', 'hyaluronic', 'juvelook'];

    /** $list の中で、$moves の各キーを値のすぐ下へ動かす（なければその位置に足す。'@peel' はピーリングの先頭＝アマルフィーの前） */
    private static function placeAfter(array $list, array $moves, callable $key): array
    {
        foreach ($moves as $k => $after) {
            $cur = null;
            foreach ($list as $i => $x) {
                if ($key($x) === $k) {
                    $cur = $x;
                    unset($list[$i]);
                }
            }
            $list = array_values($list);
            if ($cur === null) {
                if (!is_string($list[0] ?? null)) {
                    continue; // メニューの一覧で、ないものは足さない
                }
                $cur = $k;
            }
            $keys = array_map($key, $list);
            if ($after === '@peel') {
                $pos = array_search('amalfi', $keys, true);
                if ($pos === false) {
                    $list[] = $cur;
                    continue;
                }
                array_splice($list, $pos, 0, [$cur]);
                continue;
            }
            $pos = array_search($after, $keys, true);
            if ($pos === false) {
                $list[] = $cur;
                continue;
            }
            array_splice($list, $pos + 1, 0, [$cur]);
        }
        return $list;
    }

    /**
     * ルビーフラクショナル（院長 12/8）：ディスカバリーピコプラス（Qスイッチルビーと同じ機械・2番ベッド）。
     * 初診は看護師のレーン（1番・3番）で診察15分＋照射15分＝30分（機械は30分押さえる）、再診は看護師の照射15分。
     * モニターの方は照射の前に4番（閉まっていれば1番・3番）で写真撮影10分。麻酔クリームは希望の方だけ（1回2,750円別途）、塗って40〜60分後に照射
     */
    private static function rubyFrac(callable $m, callable $byName): array
    {
        return [
            'id' => 'rubyfrac', 'name' => 'ルビーフラクショナル/トーニング', 'enabled' => false, 'category' => '除去・美白・レーザー',
            'firstMinutes' => 30, 'firstLaneIds' => ['lane-1', 'lane-3'], 'firstMenuId' => $byName('ルビーフラクショナル/トーニング【初診】') ?: $byName('ルビーフラクショナル【初診】'), 'firstMachine' => true,
            'repeatMinutes' => 15, 'repeatLaneIds' => ['lane-1', 'lane-3'], 'repeatMenuId' => $byName('ルビーフラクショナル/トーニング') ?: $byName('ルビーフラクショナル'), // 予約メニューの名前も12/10に改名
            'machine' => self::PICO, 'note' => '', 'partGroups' => [], 'countPerMinute' => 0, 'maxMinutes' => 0, 'flow' => false,
            'creamAsk' => true, 'creamWait' => true, 'creamMenuId' => $m(self::MEMO), 'anesLaneIds' => ['lane-4'],
            'neoboMinutes' => 10, 'neoboMenuId' => $m('menu-mwx5fmxh-af0877'),
        ];
    }

    public static function reshapeSagging(array $items): array
    {
        [, $menus] = Store::laneAndMenuIds();
        $set = [
            // セット：初診30分（ヒアルロン酸の初診の枠）、再診30分（口元たるみ集中治療〈部分HIFU＋…〉の枠）。どちらも医師レーン（院長 11/20 確認）
            'marionette' => ['name' => 'たるみマリオネットライン集中治療（ハイフ＋ヒアルロン酸＋ぽにょりん割引セット）', 'repeatMinutes' => 30, 'repeatMenuId' => in_array('menu-x099', $menus, true) ? 'menu-x099' : ''],
            'neckwrinkle' => ['name' => '首のしわ治療（ヒアルロン酸・肌育注射など）'],
            'sagging' => self::OTHER_ITEM,
        ];
        $byId = [];
        foreach ($items as $it) {
            if (in_array($it['id'], ['mouthsag', 'ponyorin'], true)) {
                continue;
            }
            if (isset($set[$it['id']])) {
                $it = [...$it, ...$set[$it['id']], 'category' => $it['id'] === 'sagging' ? 'その他' : 'たるみ'];
                if ($it['id'] === 'marionette' && ($it['repeatLaneIds'] ?? []) === []) {
                    $it['repeatLaneIds'] = ['lane-main'];
                }
            }
            $byId[$it['id']] = $it;
        }
        // 脂肪溶解注射（Fat X）は注射・注入のまま（院長「移さない」）
        $order = ['hifu', 'marionette', 'neckwrinkle', 'sagging'];
        $out = [];
        foreach ($byId as $id => $it) {
            if (in_array($id, $order, true)) {
                if ($id === 'hifu' || !isset($byId['hifu'])) {
                    foreach ($order as $k) {
                        if (isset($byId[$k]) && !in_array($k, array_column($out, 'id'), true)) {
                            $out[] = $byId[$k];
                        }
                    }
                }
                continue;
            }
            $out[] = $it;
        }
        return $out;
    }

    /**
     * 色素レーザーの範囲（全顔・頬・顎・ポイント照射〈1か所から。1か所2,200円のメニュー〉）。どれも10分（院長 11/19）。
     * 初診は医師の診察20分＝説明10分＋範囲10分、再診は範囲の10分
     */
    public static function dyeParts(array $it): array
    {
        return [
            ...$it,
            'firstMinutes' => 10,
            'repeatMinutes' => 0,
            'partGroups' => [['name' => '範囲', 'parts' => [['name' => '全顔', 'minutes' => 10], ['name' => '頬', 'minutes' => 10], ['name' => '顎', 'minutes' => 10], ['name' => 'ポイント照射（1か所から）', 'minutes' => 10]]]],
            'pickOne' => true, 'pickLabel' => '範囲',
        ];
    }

    /** ほくろ除去の個数（顔1〜4個 15分・顔15個までまとめ 20分・顔20個以上まとめ 30分。院長 11/19）。初診のみ（再診はレーンなし） */
    public static function hokuroParts(array $it): array
    {
        return [
            ...$it,
            'firstMinutes' => 0,
            'repeatMinutes' => 0, 'repeatLaneIds' => [], 'repeatMenuId' => '',
            'partGroups' => [['name' => '顔', 'parts' => [['name' => '顔1〜4個', 'minutes' => 15], ['name' => '顔15個までまとめ', 'minutes' => 20], ['name' => '顔20個以上まとめ', 'minutes' => 30]]]],
            'pickOne' => true, 'pickLabel' => '個数',
        ];
    }

    /** 予約ページを開けるか（受け付けがオンで、タトゥーか日曜メニューのどちらかを受けられる） */
    public static function open(?array $s = null): bool
    {
        $s ??= self::settings();
        return $s['enabled'] && (self::ready($s) || array_filter($s['items'], fn($it) => self::accepts($it, true) || self::accepts($it, false)) !== []);
    }

    /** 日曜メニューを id で探す */
    public static function item(string $id, ?array $s = null): ?array
    {
        $s ??= self::settings();
        foreach ($s['items'] as $it) {
            if ($it['id'] === $id) {
                return $it;
            }
        }
        return null;
    }

    /** 部位ごと（partGroups）か本数（countPerMinute）で時間が変わるメニューか。そのときの初診・再診の時間は「足す時間」（初診の説明など。0でもよい） */
    public static function variable(array $it): bool
    {
        return ($it['partGroups'] ?? []) !== [] || ($it['countPerMinute'] ?? 0) > 0;
    }

    /** その日曜メニューで初診（$first）または再診を受けるか（時間・レーン・メニューがそろっている。時間が変わるメニューは、レーンを選んだ区分を受ける） */
    public static function accepts(array $it, bool $first): bool
    {
        if (!$first && self::isFlow($it)) {
            return ($it['enabled'] ?? true) !== false && ($it['repeatLaneIds'] ?? []) !== [] && ($it['repeatMenuId'] ?? '') !== ''
                && (($it['creamMinutes'] ?? 0) > 0 || ($it['partGroups'] ?? []) !== [])
                && ($it['anesLaneIds'] ?? []) !== [] && ($it['creamMenuId'] ?? '') !== '' && ($it['neoboMenuId'] ?? '') !== '';
        }
        $k = $first ? 'first' : 'repeat';
        return ($it['enabled'] ?? true) !== false && (self::variable($it) || ($it[$k . 'Minutes'] ?? 0) > 0) && ($it[$k . 'LaneIds'] ?? []) !== [] && ($it[$k . 'MenuId'] ?? '') !== '';
    }

    /**
     * 麻酔つきの注入（フィルロード・ピンクグロー・トラネ・ジュブアセルなど。予約枠時間一覧の「麻酔連動」「複合/モニター注入」「麻酔／現在の指示」）。
     * 当院がはじめての方は医師の診察だけ（初診の時間）。受診したことのある方は、今回の治療内容と麻酔を選び、次のように枠を続けて取る：
     * - モニタープログラム中：麻酔のレーン（4番）でネオボ撮影＋頬麻酔 → 麻酔クリームなら40〜60分後、それ以外は直後に施術
     * - 院内の麻酔クリーム：麻酔のレーンで麻酔10分 → 40〜60分後に施術（なるべく45分後）
     * - 麻酔の注射・ご自身で塗ってくる・なし：施術だけ（麻酔の注射のときは注射の時間）
     * - この治療は初めて：施術の最初の10分にメインで医師の診察を重ねる
     */
    /** ゼオスキンのカウンセリング（オンラインショップからの方用・ご来院）に使うメニュー（受診区分の3つ目のボタン。院長 12/11）と、カウンセリング料（予約申請フォームと同じ） */
    public const ZO_ITEM = 'zoskin';
    public const ZO_FEE = 3300;

    public const STATUSES = ['new' => 'この治療は初めて', 'continue' => '継続／コース消化', 'monitor' => 'モニタープログラム中'];
    public const ANESTHESIA = ['cream' => '院内の麻酔クリーム', 'injection' => '麻酔の注射', 'self' => 'ご自身で麻酔クリームを塗ってくる', 'none' => '麻酔なし'];
    private const CREAM_SLOT = 10;
    private const NEOBO_SLOT = 15;
    /** モニターのネオボ撮影（＋麻酔クリーム）・麻酔クリームの枠を取るレーン。4番が埋まっている・予約不可のときは1番・3番で（院長 11/20） */
    private const FOUR_LANES = ['lane-4', 'lane-1', 'lane-3'];
    private const NEOBO_MENU = 'menu-s0000B6B52';
    /** 顔以外のメニュー（モニターでもネオボ撮影の枠を取らない。院長 11/20） */
    public const NOT_FACE = ['hyperhidrosis', 'isotretinoin', 'zoskin', 'laserhair', 'needlehair', 'scalp', 'agafaga', 'neckwrinkle', 'darktoning'];
    private const DOCTOR_SLOT = 10;
    /** 麻酔の後、施術までの待ち（分）。試す順 */
    private const WAITS = [45, 40, 50, 55, 60];

    public static function isFlow(array $it): bool
    {
        return !empty($it['flow']);
    }

    /** 麻酔つきの注入の、今回の治療内容と麻酔（選び方がおかしければ null） */
    private static function flowPick(array $pick): ?array
    {
        $st = (string) ($pick['status'] ?? '');
        $an = (string) ($pick['anesthesia'] ?? '');
        return isset(self::STATUSES[$st], self::ANESTHESIA[$an]) ? [$st, $an] : null;
    }

    /** 本数の上限（入力の誤りを防ぐ） */
    private const MAX_COUNT = 5000;

    /**
     * 患者の選んだ内容（部位・本数）からの時間（分、5分刻みに切り上げ）。選び方がおかしい・上限を超えるときは null。
     * $pick：['group' => 何番目の区分, 'parts' => [何番目の部位, ...], 'count' => 本数]
     */
    public static function itemMinutes(array $it, bool $first, array $pick = []): ?int
    {
        // 麻酔つきの注入：施術の時間（麻酔の注射なら注射の時間、それ以外はクリームの時間）
        if (!$first && self::isFlow($it)) {
            $fp = self::flowPick($pick);
            // 麻酔の注射の時間が0のメニュー（炭酸ガス・ダーマペン系は麻酔クリームだけ。院長 11/20）は、麻酔の注射を選べない
            if ($fp === null || ($fp[1] === 'injection' && (int) ($it['injectionMinutes'] ?? 0) === 0)) {
                return null;
            }
            // モニタープログラム中（顔のメニュー）は院内でネオボ撮影をしてから麻酔クリームを塗るので、ご自身で塗ってくるは選べない（院長 12/17）
            if ($fp[0] === 'monitor' && $fp[1] === 'self' && self::face($it)) {
                return null;
            }
            // 範囲で施術の時間が決まるもの（炭酸ガス：全顔15分・部分10分。麻酔の種類によらない。院長 11/20）
            if (($it['partGroups'] ?? []) !== []) {
                return self::partsMinutes($it, $pick, 0);
            }
            return (int) ($fp[1] === 'injection' ? $it['injectionMinutes'] : $it['creamMinutes']);
        }
        // 初診は医師の診察だけのもの（黒ずみトーニング）：部位によらず初診の時間
        if ($first && !empty($it['firstFixed'])) {
            $m = (int) ($it['firstMinutes'] ?? 0);
            return $m >= 5 ? $m : null;
        }
        // 初診は説明（firstMinutes）に加えて、施術の土台の時間（firstBase。黒ずみトーニングは照射が1部位10分＝土台5分＋部位5分）
        return self::partsMinutes($it, $pick, (int) ($it[($first ? 'first' : 'repeat') . 'Minutes'] ?? 0) + ($first ? (int) ($it['firstBase'] ?? 0) : 0));
    }

    /** 足す時間 $min に、選んだ部位・本数の時間を足す（5分刻みに切り上げ）。選び方がおかしい・上限を超えるときは null */
    private static function partsMinutes(array $it, array $pick, int $min): ?int
    {
        if (($it['partGroups'] ?? []) !== []) {
            $g = $it['partGroups'][(int) ($pick['group'] ?? -1)] ?? null;
            $idx = array_values(array_unique(array_map('intval', array_filter((array) ($pick['parts'] ?? []), 'is_numeric'))));
            if (!is_numeric($pick['group'] ?? null) || $g === null || $idx === [] || (!empty($it['pickOne']) && count($idx) !== 1)) {
                return null;
            }
            foreach ($idx as $i) {
                if (!isset($g['parts'][$i])) {
                    return null;
                }
            }
            // まとめの時間（鼻下＋顎 など）：その部位をすべて選んだら、ばらの合計の代わりにまとめの時間（大きいまとめから）
            $left = $idx;
            $combos = $g['combos'] ?? [];
            usort($combos, fn($x, $y) => count($y['parts']) <=> count($x['parts']));
            foreach ($combos as $cb) {
                if (array_diff($cb['parts'], $left) === []) {
                    $min += (int) $cb['minutes'];
                    $left = array_diff($left, $cb['parts']);
                }
            }
            foreach ($left as $i) {
                $min += (int) $g['parts'][$i]['minutes'];
            }
        } elseif (($it['countPerMinute'] ?? 0) > 0) {
            $n = is_numeric($pick['count'] ?? null) ? (int) $pick['count'] : 0;
            if ($n < 1 || $n > self::MAX_COUNT) {
                return null;
            }
            $min += (int) ceil($n / $it['countPerMinute']);
        }
        $min = (int) (ceil($min / 5) * 5);
        $max = (int) ($it['maxMinutes'] ?? 0) ?: self::MAX_ITEM_MINUTES;
        // 針脱毛：上限（3時間）を超える本数は、3時間の枠でその中でできる限り施術（院長 12/12）
        if (!empty($it['needle']) && $min > $max) {
            return $max;
        }
        return $min >= 5 && $min <= $max ? $min : null;
    }

    /** 予約メモ・確定の連絡に書く、選んだ内容（「女性：VIO・へそ回り」「300本」）。なければ空 */
    /** 部位ごとの時間のメニューの問いの見出し（ほくろなら「個数」）。なければ「部位」 */
    public static function pickLabel(array $it): string
    {
        $l = trim((string) ($it['pickLabel'] ?? ''));
        return $l !== '' ? $l : '部位';
    }

    public static function pickText(array $it, array $pick): string
    {
        if (self::isFlow($it)) {
            $fp = self::flowPick($pick);
            $range = ($it['partGroups'] ?? []) !== [] ? self::partsText($it, $pick) : '';
            return $fp === null ? '' : ($range !== '' ? self::pickLabel($it) . '：' . $range . '／' : '') . '今回：' . self::STATUSES[$fp[0]] . '／麻酔：' . self::ANESTHESIA[$fp[1]];
        }
        return self::partsText($it, $pick);
    }

    private static function partsText(array $it, array $pick): string
    {
        if (($it['partGroups'] ?? []) !== []) {
            $g = $it['partGroups'][(int) ($pick['group'] ?? 0)] ?? ['name' => '', 'parts' => []];
            $names = [];
            foreach (array_unique(array_map('intval', (array) ($pick['parts'] ?? []))) as $i) {
                if (isset($g['parts'][$i])) {
                    $names[] = $g['parts'][$i]['name'];
                }
            }
            // 部位が1つだけの区分（ハイフの「頬または顎下の脂肪集中」など）は区分の名前だけ
            if (count($g['parts']) === 1 && count($it['partGroups']) > 1) {
                return $g['name'];
            }
            return (count($it['partGroups']) > 1 ? $g['name'] . '：' : '') . implode('・', $names);
        }
        if (($it['countPerMinute'] ?? 0) > 0) {
            return (int) ($pick['count'] ?? 0) . '本';
        }
        return '';
    }

    /** 針脱毛の料金の概算に使う、性別と局所麻酔注射の有無（院長 11/20。針脱毛の麻酔は局所麻酔注射だけ） */
    public const NEEDLE_SEX = ['female' => '女性', 'male' => '男性'];
    public const YES_NO = ['no' => '希望しない', 'yes' => '希望する'];
    /** 麻酔は約両手面積あたり（ホームページ「医療脱毛」：麻酔クリーム〈レーザー脱毛のみ〉税抜2,500円・局所麻酔注射〈針脱毛のみ〉税抜5,000円）。税込 */
    public const CREAM_YEN = 2750;
    /** 麻酔クリームを塗って待つメニュー（ルビーフラクショナル）で、希望したときにその場で出す（院長 12/8） */
    public const CREAM_WAIT_NOTICE = '麻酔クリームをご希望の方は、ご来院後に麻酔クリームを塗り、効いてくるまで1時間前後、待合室でお待ちいただく必要があります。ご来院の時刻は麻酔クリームを塗る時刻です。麻酔クリームは1回2,750円（税込）が別途かかります。';
    public const INJECTION_YEN = 5500;
    /** 針脱毛で上限を超える本数のとき（院長 12/12） */
    private static function needleOverText(int $max): string
    {
        $t = $max % 60 === 0 ? ($max / 60) . '時間' : "{$max}分";
        return "1回のご予約は{$t}までです。その中でできる限り施術いたします（{$t}を超える枠をご希望の方は、別途 LINE のメッセージ〈手入力〉でご相談ください）。";
    }

    public const ESTIMATE_NOTE = '料金は仮の概算です。当日の診察によって異なる場合があります。';

    /** 針脱毛の本数（VIO・VIO以外。同じ日に両方受ける方もいる）。[VIO, VIO以外]。数でなければ 0 */
    public static function needleCounts(array $pick): array
    {
        $n = fn($k) => is_numeric($pick[$k] ?? null) ? max(0, (int) $pick[$k]) : 0;
        return [$n('countVio'), $n('countOther')];
    }

    /**
     * 針脱毛の料金の概算（税込）。ホームページの料金表（取り込み済みの「医療ニードル脱毛」）から：VIO・VIO以外それぞれ 20本までの料金＋21本目からの1本ごと、針代1本、局所麻酔注射（約両手面積1つ分）。
     * 選び方が足りない・料金表にないときは null。['lines' => [[名前, 円], ...], 'total' => 円, 'text' => 1行の文]
     */
    public static function needleEstimate(array $pick, bool $first = true): ?array
    {
        $sex = (string) ($pick['sex'] ?? '');
        $anes = (string) ($pick['needleAnes'] ?? '');
        [$vio, $other] = self::needleCounts($pick);
        if (!isset(self::NEEDLE_SEX[$sex], self::YES_NO[$anes]) || $vio + $other < 1 || $vio + $other > self::MAX_COUNT) {
            return null;
        }
        $yen = [];
        foreach (Store::getPriceList()['items'] as $x) {
            if (($x['source'] ?? '') === 'homepage' && ($x['category'] ?? '') === '医療ニードル脱毛' && is_int($x['priceYen'] ?? null)) {
                $yen[(string) $x['name']] = $x['priceYen'];
            }
        }
        $lines = [];
        foreach ([['VIO以外', $other, '一般部位（男女共通）'], ['VIO', $vio, $sex === 'male' ? '男性VIO' : '女性VIO']] as [$label, $n, $row]) {
            if ($n < 1) {
                continue;
            }
            $base = $yen["{$row} 20本まで"] ?? null;
            $per = $yen["{$row} 21本以上"] ?? null;
            if ($base === null || $per === null) {
                return null;
            }
            $lines[] = ["{$label}（{$n}本）", $base + max(0, $n - 20) * $per];
        }
        if (!isset($yen['針代'])) {
            return null;
        }
        // 脱毛針：初診の方は最低1本ご購入。再診の方は、同じ部位なら劣化しない限りご自身の脱毛針を使える（院長 12/11）
        if ($first) {
            $lines[] = ['脱毛針（1本）', $yen['針代']];
        }
        if ($anes === 'yes') {
            $lines[] = ['局所麻酔注射（約両手面積1つ分）', self::INJECTION_YEN];
        }
        $total = array_sum(array_column($lines, 1));
        $text = implode('＋', array_map(fn($l) => $l[0] . ' ' . number_format($l[1]) . '円', $lines)) . '＝合計 ' . number_format($total) . '円（税込）'
            . ($first ? '' : '。脱毛針は、同じ部位で劣化していなければお持ちの脱毛針をお使いいただけます（新しく購入する場合は1本 ' . number_format($yen['針代']) . '円）');
        return ['lines' => $lines, 'total' => $total, 'text' => $text];
    }

    /** 希望施術の一覧の予約（入力は book で確かめ済み）。仕事ごと・枠ごとに予約を作る */
    private static function bookChain(array $entries, array $f, array $s, ?string $uid): array
    {
        $jobs = self::jobsOf($entries, $s);
        $anyFirst = (bool) array_filter($entries, fn($e) => $e['first']);
        $result = Db::i()->transaction(function () use ($jobs, $anyFirst, $entries, $f, $s, $uid) {
            // 送る直前にもう一度、その時刻が選べるか確かめる（書き込みの鍵を持ったまま）
            $slot = null;
            $planAll = self::probe(self::planChain($jobs, $anyFirst, $s));
            foreach ($planAll[$f['date']] ?? [] as $c) {
                if ($c[0] === $f['time']) {
                    $slot = $c;
                }
            }
            if (!$slot) {
                return ['ok' => false, 'error' => 'slot_taken'];
            }
            try {
                $pat = Store::bookingEnsurePatient(['name' => $f['name'], 'kana' => $f['kana'], 'birthDate' => $f['birthDate'], 'phone' => $f['phone'], 'email' => $f['email'], 'sex' => $f['sex'] !== '' ? $f['sex'] : self::chainSex($jobs)], self::ACTOR);
            } catch (StoreError $e) {
                return ['ok' => false, 'error' => 'contact_us'];
            }
            $patientId = $pat['patient']['id'];
            // 1番・3番どちらでもよい予約を、同じ時刻のまま反対のレーンへ動かして場所を空ける（院長 12/10：複数メニューでも）
            foreach ($slot[4] ?? [] as [$mid, , , $mver, $mto]) {
                Store::bookingUpdate($mid, ['laneId' => $mto, 'version' => $mver], ['id' => 'web-tattoo', 'name' => '日曜Web予約（1番・3番の入れ替え）']);
            }
            $segs = $slot[3];
            usort($segs, fn($x, $y) => $x[2] <=> $y[2]);
            $whole = implode('／', array_map(fn($j) => $j['label'], $jobs));
            $r = null;
            foreach ($segs as $i => [$lane, $menus, $a, $b, $role, $j]) {
                $job = $jobs[$j];
                $e = $job['entry'];
                $memo = implode("\n", array_filter([
                    $job['label'] . self::webTag() . ($job['consult'] ? '' : ($e['first'] ? '初診' : (($e['pick']['status'] ?? '') === 'monitor' ? 'モニター' : '再診'))),
                    $role . '（' . self::hm($a) . '〜' . self::hm($b) . '）',
                    $e !== null ? self::entryText($e) : null,
                    ($job['note'] ?? '') !== '' ? $job['note'] : null,
                    count($jobs) > 1 ? 'この日のご予約：' . $whole : null,
                    ...($i === 0 ? ($f['clinicLines'] ?? []) : []),
                    $f['email'] !== '' ? 'メール：' . $f['email'] : null,
                    $uid !== null ? '確定の連絡：LINE（予約ページを LINE で開いて予約）' : null,
                    $f['lineName'] !== '' ? 'LINEの表示名：' . $f['lineName'] : null,
                    ($f['wish'] ?? '') !== '' ? 'ご希望の内容（その他）：' . $f['wish'] : null,
                    $f['notes'] !== '' ? 'ご相談：' . $f['notes'] : null,
                    self::guardMemo($f),
                ], fn($l) => $l !== null && $l !== ''));
                $made = self::created([
                    'patientId' => $patientId,
                    'laneId' => $lane,
                    'menuIds' => $menus,
                    'startAt' => to_iso($f['date'], $a),
                    'endAt' => to_iso($f['date'], $b),
                    'memo' => $memo,
                    'lineUserId' => $uid,
                ], self::ACTOR);
                $r ??= $made;
            }
            if ($uid !== null) {
                Store::bookingLinkLine($patientId, $uid, 'LINE紐付け（日曜の予約を LINE で）', self::ACTOR, (string) ($f['phone'] ?? ''));
            }
            return ['ok' => true, 'end' => self::hm($slot[2]), 'id' => $r['id'], 'segs' => $segs, 'patientId' => $patientId];
        });
        if (!$result['ok']) {
            return $result;
        }
        $f += ['kind' => 'multi', 'jobs' => $jobs, 'segs' => $result['segs'], 'end' => $result['end']];
        $f['askQuestionnaire'] = self::askQuestionnaire($f, (string) $result['patientId']);
        [$lined, $sent] = self::sendConfirm($uid, $f, self::mailSubject('multi'));
        return ['ok' => true, 'date' => $f['date'], 'time' => $f['time'], 'end' => $result['end'], 'duration' => self::chainDurationText($jobs), 'lined' => $lined, 'mailed' => $sent, 'questionnaire' => $f['askQuestionnaire'] ? self::questionnaireUrl($uid !== null ? 'line' : 'mail') : '', 'chatText' => self::bookedChat($f)];
    }

    /** 希望施術1つの選んだ内容（部位・本数・面積・麻酔など）。予約メモ・確定の連絡に書く */
    private static function entryText(array $e, bool $memo = true): string
    {
        $it = $e['item'];
        $pick = $e['pick'];
        $iso = $memo && $it !== null ? self::isoLines($it, $pick) : [];
        if (!$e['sameDay']) {
            return implode('／', ['当日施術の希望：無（ご相談のみ）', ...($pick['part'] !== '' ? ['部位：' . $pick['part']] : []), ...$iso]);
        }
        if ($it === null) {
            return implode('／', array_filter([
                isset(self::STATUSES[(string) ($pick['status'] ?? '')]) ? '今回の治療内容：' . self::STATUSES[$pick['status']] : null,
                '面積：' . self::num((float) $e['area']) . 'cm²（照射' . self::treatMinutes((float) $e['area']) . '分）',
                $e['kind'] === 'tattoo' && ($pick['color'] ?? '') !== '' ? '色：' . ($pick['color'] === 'black' ? '黒のみ' : 'カラーあり') : null,
                '料金の目安：' . number_format(self::price((float) $e['area'])) . '円（税込・麻酔代別）',
                '局所麻酔注射：' . (!empty($pick['anesthesia']) ? '希望あり' : '希望なし'),
                $pick['part'] !== '' ? '部位：' . $pick['part'] : null,
            ]));
        }
        $what = self::pickText($it, $pick);
        return implode('／', array_filter([
            !self::isFlow($it) && isset(self::STATUSES[(string) ($pick['status'] ?? '')]) ? '今回の治療内容：' . self::STATUSES[$pick['status']] : null,
            $what !== '' ? ((($it['countPerMinute'] ?? 0) > 0 && !self::isFlow($it)) ? '本数：' : (self::isFlow($it) ? '' : self::pickLabel($it) . '：')) . $what : null,
            ...self::needleLines($it, $pick, (bool) ($e['first'] ?? true)),
            ...self::creamLines($it, $pick),
            $pick['part'] !== '' ? '部位：' . $pick['part'] : null,
            ...$iso,
        ]));
    }

    /** 予約で聞いた性別（female／male、聞いていなければ空）：針脱毛は性別の欄、レーザー脱毛などは「女性」「男性」の部位の区分 */
    public static function sexOfPick(?array $it, array $pick): string
    {
        if ($it === null) {
            return '';
        }
        if (!empty($it['needle'])) {
            return isset(self::NEEDLE_SEX[(string) ($pick['sex'] ?? '')]) ? (string) $pick['sex'] : '';
        }
        if (($it['partGroups'] ?? []) === [] || empty($pick['parts'])) {
            return '';
        }
        return ['女性' => 'female', '男性' => 'male'][$it['partGroups'][(int) ($pick['group'] ?? 0)]['name'] ?? ''] ?? '';
    }

    /** 複数の施術のうち、性別が分かる最初のもの */
    private static function chainSex(array $jobs): string
    {
        foreach ($jobs as $job) {
            $e = $job['entry'] ?? null;
            if ($e !== null && ($x = self::sexOfPick($e['item'] ?? null, (array) ($e['pick'] ?? []))) !== '') {
                return $x;
            }
        }
        return '';
    }

    /** 予約メモ・確定の連絡に書く、針脱毛の性別・部位・麻酔と料金の概算 */
    private static function needleLines(array $it, array $pick, bool $first = true): array
    {
        if (empty($it['needle'])) {
            return [];
        }
        $e = self::needleEstimate($pick, $first);
        [$vio, $other] = self::needleCounts($pick);
        $cnt = fn($k, $n) => "{$n}本";
        $max = (int) ($it['maxMinutes'] ?? 0) ?: self::MAX_ITEM_MINUTES;
        $cpm = (int) ($it['countPerMinute'] ?? 0);
        $raw = $cpm > 0 ? ($first ? (int) ($it['firstMinutes'] ?? 0) + (int) ($it['firstBase'] ?? 0) : (int) ($it['repeatMinutes'] ?? 0)) + (int) ceil(($vio + $other) / $cpm) : 0;
        return [
            $raw > $max ? self::needleOverText($max) : null,
            '性別：' . (self::NEEDLE_SEX[(string) ($pick['sex'] ?? '')] ?? '') . '／VIO：' . $cnt('countVio', $vio) . '／VIO以外：' . $cnt('countOther', $other) . '／局所麻酔注射：' . (self::YES_NO[(string) ($pick['needleAnes'] ?? '')] ?? ''),
            $e !== null ? '料金の概算：' . $e['text'] . '（' . self::ESTIMATE_NOTE . '）' : null,
        ];
    }

    /** イソトレチノイン：体重（kg）と最後の採血の時期。そろっていなければ null（院長 12/8） */
    public static function isoPick(array $src): ?array
    {
        $w = normalize_width(js_trim((string) ($src['weight'] ?? '')));
        $b = mb_substr(js_trim(normalize_width((string) ($src['lastBlood'] ?? ''))), 0, 40);
        if (!preg_match('/^\d{2,3}(\.\d)?$/', $w) || (float) $w < 20 || (float) $w > 250 || $b === '') {
            return null;
        }
        return ['weight' => $w, 'lastBlood' => $b];
    }

    /** 予約メモに書く、イソトレチノインの体重・最後の採血（確定の連絡には書かない） */
    private static function isoLines(array $it, array $pick): array
    {
        if (empty($it['askIso']) || !isset($pick['iso'])) {
            return [];
        }
        return ['体重：' . $pick['iso']['weight'] . 'kg', '最後の採血：' . $pick['iso']['lastBlood']];
    }

    /** 予約メモ・確定の連絡に書く、レーザー脱毛の麻酔クリームの希望 */
    private static function creamLines(array $it, array $pick): array
    {
        if (empty($it['creamAsk'])) {
            return [];
        }
        $yes = ($pick['cream'] ?? '') === 'yes';
        if (!empty($it['creamWait'])) {
            return ['麻酔クリーム：' . ($yes ? '希望する（1回' . number_format(self::CREAM_YEN) . '円・税込。塗って1時間前後お待ちいただいてから施術）' : '希望しない')];
        }
        return ['麻酔クリーム：' . ($yes ? '希望する（約両手面積あたり' . number_format(self::CREAM_YEN) . '円・税込）' : '希望しない')];
    }

    /** 予約ページに出す日曜メニューの一覧（患者に見せてよい項目だけ） */
    public static function publicItems(?array $s = null): array
    {
        $s ??= self::settings();
        $out = [];
        foreach ($s['items'] as $it) {
            $first = self::accepts($it, true);
            $repeat = self::accepts($it, false);
            if ($first || $repeat) {
                $out[] = [
                    'id' => $it['id'], 'name' => $it['name'], 'first' => $first, 'repeat' => $repeat, 'note' => $it['note'] ?? '',
                    'category' => (string) ($it['category'] ?? ''),
                    // 部位ごとの時間のメニューは区分（男性・女性など）と部位の名前だけ（時間は出さない）。本数で決まるメニューは本数を入れてもらう
                    'groups' => array_map(fn($g) => ['name' => $g['name'], 'parts' => array_column($g['parts'], 'name')], $it['partGroups'] ?? []),
                    'count' => ($it['countPerMinute'] ?? 0) > 0,
                    'one' => !empty($it['pickOne']),
                    'pickLabel' => self::pickLabel($it),
                    'flow' => self::isFlow($it),
                    'noInjection' => self::isFlow($it) && (int) ($it['injectionMinutes'] ?? 0) === 0,
                    'needle' => !empty($it['needle']),
                    // モニターの方はネオボ撮影が要る（顔のメニュー）：「ご自身で麻酔クリームを塗ってくる」は選べない（院長 12/17）
                    'neobo' => self::face($it),
                    // 本数から所要時間の目安をその場で出す（院長 12/12：クリニックを出たい時間が決まっている方も）。[1分の本数, 初診の足す分, 再診の足す分, 上限]
                    'needleTime' => !empty($it['needle']) && ($it['countPerMinute'] ?? 0) > 0 ? [(int) $it['countPerMinute'], (int) ($it['firstMinutes'] ?? 0) + (int) ($it['firstBase'] ?? 0), (int) ($it['repeatMinutes'] ?? 0), (int) ($it['maxMinutes'] ?? 0) ?: self::MAX_ITEM_MINUTES] : null,
                    'creamAsk' => !empty($it['creamAsk']),
                    'freeText' => !empty($it['freeText']),
                    'creamWait' => !empty($it['creamWait']),
                    'notice' => (string) ($it['notice'] ?? ''),
                    'askIso' => !empty($it['askIso']),
                ];
            }
        }
        return $out;
    }

    /**
     * 予約ページに出すメニューを、設定の並び順で。タトゥー除去・アートメイク除去（受け付けるとき）と日曜メニュー（publicItems）。
     * @return list<array{key:string,category:string,item:?array}> key は "tattoo"・"artmake"・"m:<id>"
     */
    public static function publicMenus(?array $s = null): array
    {
        $s ??= self::settings();
        $all = [];
        if (self::ready($s) && $s['tattooOn']) {
            $all['tattoo'] = ['key' => 'tattoo', 'category' => $s['removalCategory'], 'item' => null];
        }
        if (self::ready($s) && $s['artmakeOn']) {
            $all['artmake'] = ['key' => 'artmake', 'category' => $s['removalCategory'], 'item' => null];
        }
        foreach (self::publicItems($s) as $it) {
            $all[$it['id']] = ['key' => 'm:' . $it['id'], 'category' => $it['category'] !== '' ? $it['category'] : 'その他', 'item' => $it];
        }
        $out = [];
        $prev = [];
        $last = null;
        foreach (array_keys($all) as $k) {
            $prev[$k] = $last;
            $last = $k;
        }
        foreach ($s['order'] as $k) {
            if (isset($all[$k])) {
                $out[] = $all[$k];
                unset($all[$k]);
            }
        }
        // 並び順にまだないメニュー（あとから足したもの）は、設定の一覧ですぐ上にあるメニューのすぐ下に（院長 12/14：
        // ベビーコラーゲン＋バイリズンはベビーコラーゲンのすぐ下。言われなくても見やすく並べる）
        foreach ($all as $k => $e) {
            $at = count($out);
            for ($p = $prev[$k]; $p !== null; $p = $prev[$p]) {
                $i = array_search('m:' . $p, array_column($out, 'key'), true);
                if ($i === false && in_array($p, ['tattoo', 'artmake'], true)) {
                    $i = array_search($p, array_column($out, 'key'), true);
                }
                if ($i !== false) {
                    $at = $i + 1;
                    break;
                }
            }
            array_splice($out, $at, 0, [$e]);
        }
        return $out;
    }

    /** 分類を選ばせるか：分類が2つ以上で、メニューが7つ以上あるとき（少なければ一覧のまま） */
    public static function useCategories(array $menus): bool
    {
        return count($menus) >= 7 && count(array_unique(array_column($menus, 'category'))) >= 2;
    }

    /**
     * 設定で送られた日曜メニューの一覧をそろえる。レーン・メニューは今あるものだけ。
     * id は保存のたびに変わらないよう、送られた id（英数字）を使い、なければ作る
     * @param list<string> $laneIds
     * @param list<string> $menuIds
     */
    public static function normalizeItems(array $items, array $laneIds, array $menuIds): array
    {
        if (count($items) > self::MAX_ITEMS) {
            throw new StoreError('invalid', '日曜に受け付けるメニューは' . self::MAX_ITEMS . '件までです');
        }
        $out = [];
        $seen = [];
        foreach ($items as $i => $it) {
            $n = $i + 1;
            $name = mb_substr(js_trim(normalize_width((string) ($it['name'] ?? ''))), 0, 40);
            if ($name === '') {
                throw new StoreError('invalid', "日曜に受け付けるメニューの{$n}行目：患者に見せる名前を入れてください");
            }
            $id = (string) ($it['id'] ?? '');
            if (!preg_match('/^[a-z0-9]{4,20}$/', $id) || isset($seen[$id])) {
                $id = bin2hex(random_bytes(5));
            }
            $seen[$id] = true;
            // オフのものは、足りない項目があっても残せる（オンにするときにそろえる）
            $on = ($it['enabled'] ?? true) !== false;
            $row = ['id' => $id, 'name' => $name, 'enabled' => $on];
            // 部位ごとの時間（区分 → 部位と分）。区分は4つ、部位は区分ごとに60まで
            $groups = [];
            foreach (array_slice(array_values((array) ($it['partGroups'] ?? [])), 0, 4) as $g) {
                $gname = mb_substr(js_trim(normalize_width((string) ($g['name'] ?? ''))), 0, 20);
                $parts = [];
                foreach (array_slice(array_values((array) ($g['parts'] ?? [])), 0, 60) as $pt) {
                    $pname = mb_substr(js_trim(normalize_width((string) ($pt['name'] ?? ''))), 0, 30);
                    $pm = (int) ($pt['minutes'] ?? 0);
                    if ($pname === '') {
                        throw new StoreError('invalid', "「{$name}」の部位の名前を入れてください");
                    }
                    if ($pm < 5 || $pm > self::MAX_ITEM_MINUTES || $pm % 5 !== 0) {
                        throw new StoreError('invalid', "「{$name}」の部位「{$pname}」の時間は5〜" . self::MAX_ITEM_MINUTES . '分（5分刻み）で入れてください');
                    }
                    $parts[] = ['name' => $pname, 'minutes' => $pm];
                }
                // まとめの時間（予約枠時間一覧の 鼻下+顎 など。部位の番号と分）
                $combos = [];
                foreach (array_slice(array_values((array) ($g['combos'] ?? [])), 0, 20) as $cb) {
                    $ci = array_values(array_unique(array_map('intval', array_filter((array) ($cb['parts'] ?? []), 'is_numeric'))));
                    $cm = (int) ($cb['minutes'] ?? 0);
                    if (count($ci) >= 2 && max($ci) < count($parts) && min($ci) >= 0 && $cm >= 5 && $cm <= self::MAX_ITEM_MINUTES && $cm % 5 === 0) {
                        $combos[] = ['parts' => $ci, 'minutes' => $cm];
                    }
                }
                if ($parts !== []) {
                    $groups[] = ['name' => $gname !== '' ? $gname : '部位', 'parts' => $parts] + ($combos !== [] ? ['combos' => $combos] : []);
                }
            }
            $cpm = $groups === [] ? (int) ($it['countPerMinute'] ?? 0) : 0;
            if ($cpm < 0 || $cpm > 100) {
                throw new StoreError('invalid', "「{$name}」の1分あたりの本数は0〜100で入れてください");
            }
            $maxMin = (int) ($it['maxMinutes'] ?? 0);
            if ($maxMin < 0 || $maxMin > self::MAX_ITEM_MINUTES || $maxMin % 5 !== 0) {
                throw new StoreError('invalid', "「{$name}」の時間の上限は0〜" . self::MAX_ITEM_MINUTES . '分（5分刻み。0は上限なし）で入れてください');
            }
            $row += ['partGroups' => $groups, 'countPerMinute' => $cpm, 'maxMinutes' => $maxMin];
            // 部位ごとの時間で、1つだけ選ぶもの（ほくろの個数など）と、その問いの見出し（空なら「部位」）
            $row['pickOne'] = $groups !== [] && !empty($it['pickOne']);
            $row['pickLabel'] = $groups !== [] ? mb_substr(js_trim(normalize_width((string) ($it['pickLabel'] ?? ''))), 0, 10) : '';
            // 麻酔つきの注入（本数とは一緒に使わない。範囲〈全顔・部分など〉で施術の時間を分けるときは部位の区分を使う）
            $flow = !empty($it['flow']) && $cpm === 0;
            $row['flow'] = $flow;
            foreach (['creamMinutes' => 'クリームのときの施術', 'injectionMinutes' => '麻酔の注射のときの施術'] as $fk => $flabel) {
                $v = (int) ($it[$fk] ?? 0);
                if ($v < 0 || $v > self::MAX_ITEM_MINUTES || $v % 5 !== 0) {
                    throw new StoreError('invalid', "「{$name}」の{$flabel}の時間は0〜" . self::MAX_ITEM_MINUTES . '分（5分刻み）で入れてください');
                }
                $row[$fk] = $v;
            }
            $anes = array_values(array_unique(array_map('strval', (array) ($it['anesLaneIds'] ?? []))));
            foreach ($anes as $l) {
                if (!in_array($l, $laneIds, true)) {
                    throw new StoreError('invalid', "「{$name}」の麻酔のレーンが見つかりません");
                }
            }
            $row['anesLaneIds'] = $anes;
            foreach (['creamMenuId' => '麻酔クリーム', 'neoboMenuId' => 'ネオボ撮影＋頬麻酔', 'doctorMenuId' => '医師の診察'] as $fk => $flabel) {
                $v = (string) ($it[$fk] ?? '');
                if ($v !== '' && !in_array($v, $menuIds, true)) {
                    throw new StoreError('invalid', "「{$name}」の{$flabel}のメニューが見つかりません");
                }
                $row[$fk] = $v;
            }
            $dl = (string) ($it['doctorLaneId'] ?? '');
            if ($dl !== '' && !in_array($dl, $laneIds, true)) {
                throw new StoreError('invalid', "「{$name}」の医師の診察のレーンが見つかりません");
            }
            $row['doctorLaneId'] = $dl;
            if ($on && $flow && ($it['repeatLaneIds'] ?? []) !== [] && (($row['creamMinutes'] === 0 && $groups === []) || $anes === [] || $row['creamMenuId'] === '' || $row['neoboMenuId'] === '')) {
                throw new StoreError('invalid', "「{$name}」は、施術の時間（クリーム・注射）、麻酔のレーン、麻酔クリームとネオボのメニューを入れてください（受診したことのある方を受けないときは再診のレーンを外す）");
            }
            $variable = $groups !== [] || $cpm > 0 || $flow;
            foreach (['first' => '初診', 'repeat' => '再診'] as $k => $label) {
                $min = (int) ($it[$k . 'Minutes'] ?? 0);
                if ($min < 0 || $min > self::MAX_ITEM_MINUTES || $min % 5 !== 0) {
                    throw new StoreError('invalid', "「{$name}」の{$label}の時間は0〜" . self::MAX_ITEM_MINUTES . '分（5分刻み）で入れてください');
                }
                $lanes = array_values(array_unique(array_map('strval', (array) ($it[$k . 'LaneIds'] ?? []))));
                foreach ($lanes as $l) {
                    if (!in_array($l, $laneIds, true)) {
                        throw new StoreError('invalid', "「{$name}」の{$label}のレーンが見つかりません");
                    }
                }
                $menu = (string) ($it[$k . 'MenuId'] ?? '');
                if ($menu !== '' && !in_array($menu, $menuIds, true)) {
                    throw new StoreError('invalid', "「{$name}」の{$label}のメニューが見つかりません");
                }
                if ($on && !$variable && $min > 0 && ($lanes === [] || $menu === '')) {
                    throw new StoreError('invalid', "「{$name}」の{$label}は、レーンと予約に付けるメニューを選んでください（受けないときは時間を0に）");
                }
                // 時間が変わるメニューは、レーンを選んだ区分を受ける（メニューも要る）
                if ($on && $variable && $lanes !== [] && $menu === '') {
                    throw new StoreError('invalid', "「{$name}」の{$label}の予約に付けるメニューを選んでください（受けないときはレーンを外す）");
                }
                $row += [$k . 'Minutes' => $min, $k . 'LaneIds' => $lanes, $k . 'MenuId' => $menu];
            }
            if ($on && !$variable && $row['firstMinutes'] === 0 && $row['repeatMinutes'] === 0) {
                throw new StoreError('invalid', "「{$name}」は、初診か再診の時間を入れてください");
            }
            if ($on && $variable && $row['firstLaneIds'] === [] && $row['repeatLaneIds'] === []) {
                throw new StoreError('invalid', "「{$name}」は、初診か再診のレーンを選んでください");
            }
            $row['machine'] = mb_substr(js_trim((string) ($it['machine'] ?? '')), 0, 30);
            $row['note'] = mb_substr(js_trim(normalize_width((string) ($it['note'] ?? ''))), 0, 200);
            // 選んだときに出す注意（ほくろ除去：盛り上がった・大きなほくろは保険診療へ。院長 12/8）
            $row['notice'] = mb_substr(js_trim(normalize_width((string) ($it['notice'] ?? ''))), 0, 200);
            // 部位の代わりに体重と最後の採血の時期を聞く（イソトレチノイン。院長 12/8）
            $row['askIso'] = !empty($it['askIso']);
            // 水曜・祝日の予約ページで受け付けるか（日曜とは別のスイッチ。院長 12/9）
            $row['weekdayEnabled'] = !empty($it['weekdayEnabled']);
            $row['category'] = mb_substr(js_trim(normalize_width((string) ($it['category'] ?? ''))), 0, 20);
            // モニターのときネオボ撮影の枠を取るか（顔のメニュー）。針脱毛の料金の概算を出すか（本数で決まるメニューだけ）
            $row['neobo'] = self::face([...$it, 'id' => $id]);
            $row['needle'] = $cpm > 0 && !empty($it['needle']);
            // 麻酔クリームの有無を聞くか（レーザー脱毛。院長 11/20）
            $row['creamAsk'] = !empty($it['creamAsk']);
            // ご希望の内容を「ご相談・お伝えしたいこと」に必ず書いてもらう（その他。院長 12/8）
            $row['freeText'] = !empty($it['freeText']);
            // 初診でも機器を使う（ルビーフラクショナル：看護師の診察に続けて照射。院長 12/8）
            $row['firstMachine'] = !empty($it['firstMachine']);
            // モニターの写真撮影の時間（0 ならネオボ撮影＋頬麻酔の15分。ルビーフラクショナルは10分）
            $nm = (int) ($it['neoboMinutes'] ?? 0);
            $row['neoboMinutes'] = $nm > 0 && $nm <= 60 && $nm % 5 === 0 ? $nm : 0;
            // 麻酔クリームを希望したら、塗って40〜60分後に施術（ルビーフラクショナル。院長 12/8）
            $row['creamWait'] = !empty($it['creamAsk']) && !empty($it['creamWait']);
            // 初診は医師の診察だけ（部位・本数によらず初診の時間。黒ずみトーニング。院長 11/21）
            $row['firstFixed'] = !empty($it['firstFixed']);
            // 初診の施術に足す土台の時間（説明とは別。黒ずみトーニング：照射は1部位10分＝土台5分＋部位5分）
            $fb = (int) ($it['firstBase'] ?? 0);
            if ($fb < 0 || $fb > self::MAX_ITEM_MINUTES || $fb % 5 !== 0) {
                throw new StoreError('invalid', "「{$name}」の初診の施術に足す時間は0〜" . self::MAX_ITEM_MINUTES . '分（5分刻み）で入れてください');
            }
            $row['firstBase'] = $fb;
            $out[] = $row;
        }
        return $out;
    }

    public const STAFF_FREE_LANES = ClinicRules::STAFF_FREE_LANES;

    /**
     * $lane の予約のうち、同じ時刻のまま相手のレーン（1番⇔3番）へ入れ替えられるもの [[id, 開始分, 終了分, version, 相手のレーン], ...]。
     * 相手のレーンがその時間空いている（スタッフがいる）ものだけ
     */
    private static function swappable(string $date, string $lane): array
    {
        $to = ClinicRules::SWAP_LANES[$lane] ?? null;
        if ($to === null) {
            return [];
        }
        $toBusy = self::laneBusy($date, $to);
        return array_values(array_filter(
            array_map(fn($m) => [...$m, $to], Store::movableOnLane($date, $lane, $to)),
            fn($m) => !self::overlaps($toBusy, $m[1], $m[2])
        ));
    }

    /**
     * その日に施術できるレーン：機器の置き場所で絞る（ClinicRules::lanes）。ただし1番・3番の片方にしか看護師がいない日は、
     * 置き場所で決まっている機器（レーザー脱毛・針脱毛）もその看護師のレーンに入れる（看護師が1番・3番を行き来すればよい。院長 11/28）
     */
    private static function lanesOn(string $date, array $lanes, string $machine, string $name = ''): array
    {
        if (ClinicRules::isLaneRestricted($machine)) {
            $pair = array_keys(ClinicRules::SWAP_LANES);
            $staffed = array_values(array_filter($pair, fn($l) => self::staffed($date, $l)));
            if (count($staffed) === 1 && array_intersect($lanes, $pair) !== []) {
                return [$staffed[0]];
            }
        }
        return ClinicRules::lanes($lanes, $machine, $name);
    }

    /**
     * レーンの埋まっている時間。メイン以外（1番・3番など）は、その日の「出勤スタッフ」の行に名前が入っていなければ
     * 一日中埋まっている扱いにして、日曜の予約を入れない（院長 11/27）
     */
    private static function laneBusy(string $date, string $lane): array
    {
        $busy = Store::busyMinutes($date, $lane);
        if (!self::staffed($date, $lane)) {
            $busy[] = [0, 24 * 60];
        }
        return $busy;
    }

    /** その日のそのレーンの「出勤スタッフ」の行に名前があるか（Todaysメモとは別の行。院長 12/7） */
    public static function staffed(string $date, string $lane): bool
    {
        return ClinicRules::laneOpen($date, $lane, Store::dayStaffOn($date));
    }

    /** 機器の名前 → その機器を使う予約のメニュー（タトゥーの照射と日曜メニュー） */
    private static function machineMenus(string $machine, array $s): array
    {
        if ($machine === '') {
            return [];
        }
        $ids = [];
        if ($s['machine'] === $machine && $s['menuId'] !== '') {
            $ids[] = $s['menuId'];
        }
        foreach ($s['items'] as $it) {
            // Web で受け付けていないメニュー（シミ取りなど）も、院内で入れた予約は同じ機器を使うので含める（院長 11/27：ピコは1台）
            if (($it['machine'] ?? '') === $machine) {
                // 初診で機器を使うのは、部位・本数で時間が決まるもの（脱毛など：説明に続けて照射）だけ。ほかの初診は医師の診察。
                // 初診の予約には施術のメニューも入るので、施術のメニューがあれば初診（説明）のメニューは数えない（脱毛の説明はレーザー・針で共通のため）
                if (!self::isFlow($it) && self::variable($it) && empty($it['firstFixed']) && ($it['repeatMenuId'] ?? '') === '') {
                    $ids[] = $it['firstMenuId'];
                }
                // 初診でも機器を使うメニュー（ルビーフラクショナル。院長 12/8）
                if (!empty($it['firstMachine']) && ($it['firstMenuId'] ?? '') !== '') {
                    $ids[] = $it['firstMenuId'];
                }
                $ids[] = $it['repeatMenuId'];
            }
        }
        // 予約メニューの名前からも（シミ → ピコ、ほくろ・炭酸ガス → 炭酸ガス、レーザー脱毛など → ジェントルマックスプロ。ClinicRules::MACHINES）
        foreach (Db::i()->all('menu') as $m) {
            if (empty($m['deleted']) && ClinicRules::usesMachine((string) ($m['name'] ?? ''), $machine)) {
                $ids[] = (string) $m['id'];
            }
        }
        return array_values(array_unique(array_filter($ids, fn($x) => $x !== '')));
    }

    /**
     * 機器が使われている時間。ピコは2番ベッド（メイン）に置いてあるので、メインで炭酸ガスをしている時間も使えない。
     * 炭酸ガスの側（メインで入れてよいか）は co2Fits で見る
     */
    /** 3時間の針脱毛の枠の前後に空ける分（看護師が1人の日だけ。院長 12/12：腰が痛くなるので続けて取らない） */
    public const NEEDLE_LONG = 180;
    public const NEEDLE_REST = 30;

    /** 看護師が1人の日か（1番・3番の出勤スタッフの名前が1人だけ。同じ名前は1人） */
    private static function oneNurse(string $date): bool
    {
        $st = Store::dayStaffOn($date);
        $names = [];
        foreach (['lane-1', 'lane-3'] as $l) {
            $n = trim((string) ($st[$l] ?? ''));
            if ($n !== '') {
                $names[$n] = true;
            }
        }
        return count($names) <= 1;
    }

    /** 針脱毛の機器の使用中に、看護師が1人の日は3時間の枠の前後30分も足す（取ろうとする枠が3時間なら、ほかの針脱毛の前後にも） */
    private static function needleRest(string $date, array $busy, int $len): array
    {
        if ($busy === [] || !self::oneNurse($date)) {
            return $busy;
        }
        return array_map(fn($b) => $len >= self::NEEDLE_LONG || $b[1] - $b[0] >= self::NEEDLE_LONG ? [$b[0] - self::NEEDLE_REST, $b[1] + self::NEEDLE_REST] : $b, $busy);
    }

    private static function machineBusyOf(string $date, string $machine, array $s): array
    {
        if ($machine === '') {
            return [];
        }
        // 炭酸ガスは2台：1番ベッド（ほくろ除去だけ）と2番ベッド。1番で入っている炭酸ガスの予約は1番ベッドの機器（院長 12/8）
        if ($machine === self::CO2 || $machine === self::CO2_SMALL) {
            $small = ClinicRules::MACHINES[self::CO2_SMALL]['lanes'];
            [$lanes] = Store::laneAndMenuIds();
            $busy = [];
            foreach ($machine === self::CO2_SMALL ? $small : array_diff($lanes, $small) as $l) {
                $busy = [...$busy, ...Store::busyMinutesForMenus($date, self::machineMenus(self::CO2, $s), $l)];
            }
            return $busy;
        }
        $busy = Store::busyMinutesForMenus($date, self::machineMenus($machine, $s));
        if ($machine === self::PICO) {
            $busy = [...$busy, ...Store::busyMinutesForMenus($date, self::machineMenus(self::CO2, $s), self::BED2_LANE)];
        }
        return $busy;
    }

    /**
     * 炭酸ガスを $lane で $a〜$b に入れてよいか。メイン（2番ベッド）はピコを使っていない時だけ。
     * ピコを使っている時は3番へ動かす：3番が空いていて、医師（メイン）も空いている時だけ（医師の枠を足す）
     * 戻り値：入れられない → null、入れられる → 足す枠（[] か メインの医師の枠1つ）
     */
    private static function co2Fits(string $lane, int $a, int $b, array $picoBusy, array $mainBusy, array $it, array $bed2Busy = []): ?array
    {
        $pico = self::overlaps($picoBusy, $a, $b);
        if ($lane === self::BED2_LANE) {
            return $pico ? null : [];
        }
        // ほくろ除去を1番ベッドの炭酸ガスで：2番ベッドが使えない時（ピコか2番ベッドの炭酸ガスと重なる）だけ。医師（メイン）が空いていること（院長 12/8）
        $small = in_array($lane, ClinicRules::MACHINES[self::CO2_SMALL]['lanes'], true) && ClinicRules::usesMachine((string) ($it['name'] ?? ''), self::CO2_SMALL);
        if ($small || $lane === self::CO2_MOVE_LANE) {
            if ((!$pico && !($small && self::overlaps($bed2Busy, $a, $b))) || self::overlaps($mainBusy, $a, $b)) {
                return null;
            }
            // 医師の枠のメニュー：その施術の医師の診察メニュー、なければ炭酸ガスフラクショナルの医師の診察メニュー
            $menu = (string) ($it['doctorMenuId'] ?? '');
            if ($menu === '') {
                foreach (self::settings()['items'] as $x) {
                    if (($x['machine'] ?? '') === self::CO2 && ($x['doctorMenuId'] ?? '') !== '') {
                        $menu = (string) $x['doctorMenuId'];
                        break;
                    }
                }
            }
            return [[self::BED2_LANE, $menu, $a, $b, $small ? '医師（2番ベッドが使えないため1番ベッドの炭酸ガスでほくろ除去）' : '医師（2番ベッドでピコを使うため3番で炭酸ガス）']];
        }
        return [];
    }


    /** タトゥー・アートメイクのどちらかを受け付けられるか（受け付けがオンで、照射のレーンとメニューがあり、どちらかがオン） */
    public static function ready(?array $s = null): bool
    {
        $s ??= self::settings();
        return $s['enabled'] && $s['laneId'] !== '' && $s['menuId'] !== '' && ($s['tattooOn'] || $s['artmakeOn']);
    }

    /** タトゥー（tattoo）・アートメイク（artmake）のそれぞれを受け付けるか */
    public static function kindOn(string $kind, ?array $s = null): bool
    {
        $s ??= self::settings();
        return self::ready($s) && in_array($kind, ['tattoo', 'artmake'], true) && $s[$kind . 'On'];
    }

    /** この来院（Reminder::visitsOn の1件）にタトゥー除去の照射か初診説明のメニューが入っているか */
    public static function inVisit(array $v): bool
    {
        $s = self::settings();
        // 裏の扉・到着の連絡などの案内は日曜（日曜メニュー限定日）だけ。水曜・祝日は表のシャッターが開いているので出さない（院長 12/9）。
        // タトゥー除去も水曜・祝日の来院なら出さない
        $date = (string) ($v['date'] ?? substr((string) ($v['arrivalAt'] ?? ''), 0, 10));
        // 日曜日のほか、日曜の Web 予約の受付日時を書いた日（12/31 など。院長 12/14：日曜メニュー限定日と同じ扱い）
        if (!ClinicRules::sundayMenuDay($date)) {
            return false;
        }
        $ids = array_filter([$s['menuId'], $s['explainMenuId']], fn($x) => $x !== '');
        if ($ids !== [] && array_intersect($ids, $v['menuIds'] ?? []) !== []) {
            return true;
        }
        $items = [];
        foreach (array_filter($s['items'], fn($it) => ($it['enabled'] ?? true) !== false) as $it) {
            $items[] = $it['firstMenuId'];
            $items[] = $it['repeatMenuId'];
        }
        $items = array_filter($items, fn($x) => $x !== '');
        return $items !== [] && array_intersect($items, $v['menuIds'] ?? []) !== [];
    }

    /** 患者に見せる所要時間の文：「約20分（ご説明10分・照射10分）」／再診は「約10分（照射）」 */
    public static function durationText(int $treat, bool $first): string
    {
        return $first
            ? '約' . ($treat + self::EXPLAIN_MINUTES) . '分（ご説明' . self::EXPLAIN_MINUTES . "分・照射{$treat}分）"
            : "約{$treat}分（照射）";
    }

    /** LINE で開くアドレス（ホームページのボタン・LINE のメニューに貼る）。LIFF がなければ空 */
    /**
     * 予約申請フォーム（普段の LINE の予約申請）の希望日時に出す、日曜の予約ページへの案内のアドレス。
     * 設定の「予約申請フォームに案内を出す」がオンで、日曜の Web 予約もオンのときだけ（空なら出さない）
     */
    public static function intakeLink(): string
    {
        $c = Store::clinic();
        if (empty($c['sundayIntakeLink']) || !self::settings()['enabled']) {
            return '';
        }
        return self::liffUrl() !== '' ? self::liffUrl() : self::pageUrl();
    }

    /** 受付日時のある今日以降の日 */
    public static function openDates(): array
    {
        $today = now_in_clinic()['date'];
        $out = [];
        foreach (self::settings()['slots'] as $line) {
            $w = OnlineCs::parseWindow($line);
            if ($w && $w['date'] >= $today) {
                $out[$w['date']] = true;
            }
        }
        ksort($out);
        return array_keys($out);
    }

    /** 予約申請フォームのカレンダーに日曜の予約のボタンを出す日（受付日時のある今日以降の日。案内を出す設定のときだけ。院長 12/3） */
    public static function intakeDates(): array
    {
        return self::intakeLink() === '' ? [] : self::openDates();
    }

    public static function liffUrl(): string
    {
        $id = self::settings()['liffId'];
        return $id !== '' ? 'https://liff.line.me/' . $id : '';
    }

    /**
     * 設定画面のプレビュー（院長 11/19）：患者の画面を、受け付けがオフでも開いて見られる期限つきの印（2時間）。
     * 予約ページとは別のサイトなのでログインの Cookie は届かない。印は session_secret で署名し、設定を読めるスタッフにだけ渡す
     */
    public static function previewToken(?int $now = null): string
    {
        $exp = ($now ?? time()) + 7200;
        return $exp . '.' . b64url(hash_hmac('sha256', "tattoo-preview|{$exp}", self::previewSecret(), true));
    }

    public static function previewValid(string $token, ?int $now = null): bool
    {
        if (!preg_match('/^(\d{10})\.([A-Za-z0-9_-]{20,64})$/', $token, $m) || (int) $m[1] < ($now ?? time())) {
            return false;
        }
        return hash_equals(b64url(hash_hmac('sha256', "tattoo-preview|{$m[1]}", self::previewSecret(), true)), $m[2]);
    }

    private static function previewSecret(): string
    {
        $s = (string) (config()['session_secret'] ?? '');
        if (strlen($s) < 32) {
            throw new RuntimeException('session_secret がありません');
        }
        return $s;
    }

    /** プレビューで見る設定：受け付けをオンにしたことにする。$all ならオフのメニューも出す */
    public static function previewSettings(bool $all): array
    {
        return self::previewOf(self::settings(), $all);
    }

    private static function previewOf(array $s, bool $all): array
    {
        $s['enabled'] = true;
        if ($all) {
            $s['tattooOn'] = $s['artmakeOn'] = true;
            $s['items'] = array_map(fn($it) => ['enabled' => true] + $it, array_map(fn($it) => array_diff_key($it, ['enabled' => 1]), $s['items']));
        }
        return $s;
    }

    /** 公開ページのアドレス（問診票のアドレスと同じサイトの /tattoo/） */
    public static function pageUrl(): string
    {
        $u = parse_url((string) (config()['monshin_url'] ?? ''));
        return isset($u['scheme'], $u['host']) ? "{$u['scheme']}://{$u['host']}/tattoo/" : '';
    }

    /** 照射の時間（分）：〜10cm² 5分、〜30 10分、〜50 15分、〜150 20分、〜300 30分、それ以上は 10cm² ごとに1分足す */
    public static function treatMinutes(float $area): int
    {
        $a = round($area, 2);
        return match (true) {
            $a <= 10 => 5,
            $a <= 30 => 10,
            $a <= 50 => 15,
            $a <= 150 => 20,
            $a <= 300 => 30,
            default => 30 + (int) ceil(($a - 300) / 10 - 1e-9),
        };
    }

    /** 1回の料金（税込・麻酔代別）。〜5 29,700、〜10 38,500、〜30 49,500、〜50 59,400、超えた分は 10cm² ごとに 11,000 */
    public static function price(float $area): int
    {
        $a = round($area, 2);
        return match (true) {
            $a <= 5 => 29_700,
            $a <= 10 => 38_500,
            $a <= 30 => 49_500,
            $a <= 50 => 59_400,
            default => 59_400 + 11_000 * (int) ceil(($a - 50) / 10 - 1e-9),
        };
    }

    /** 長方形の一覧 [[長辺, 短辺], ...] の面積の合計（cm²、小数1桁で切り上げ）。形が違えば null */
    public static function areaOf(mixed $rects): ?float
    {
        if (!is_array($rects) || !array_is_list($rects) || count($rects) < 1 || count($rects) > 2) {
            return null;
        }
        $sum = 0.0;
        foreach ($rects as $r) {
            if (!is_array($r) || count($r) !== 2) {
                return null;
            }
            [$a, $b] = array_map(fn($v) => is_numeric($v) ? (float) $v : -1.0, array_values($r));
            if ($a <= 0 || $b <= 0 || $a > self::MAX_SIDE || $b > self::MAX_SIDE) {
                return null;
            }
            $sum += $a * $b;
        }
        return ceil($sum * 10 - 1e-9) / 10;
    }

    /** 「2026-12-06 10:00-13:00」の行の読み方・そろえ方はオンラインカウンセリングと同じ */
    public static function normalizeWindows(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $line = (string) $line;
            if (trim($line) === '') {
                continue;
            }
            $w = OnlineCs::parseWindow($line);
            if (!$w) {
                throw new StoreError('invalid', "タトゥー除去の受付日時の形が正しくありません：{$line}（例：2026-12-06 10:00-13:00）");
            }
            $out[] = sprintf('%s %s-%s', $w['date'], self::hm($w['start']), self::hm($w['end']));
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    private static function hm(int $m): string
    {
        return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    }

    /** 4番の仕事（ネオボ撮影・麻酔クリーム）をするレーン。$prefer（メニューの設定）→ 4番 → 1番・3番の順で、今あるもの */
    private static function fourLanes(array $prefer = []): array
    {
        [$lanes] = Store::laneAndMenuIds();
        return array_values(array_intersect(array_unique([...$prefer, ...self::FOUR_LANES]), $lanes));
    }

    /**
     * 麻酔・撮影のレーンを試す順（院長 12/10）：まず設定の麻酔のレーン（4番）だけで、待ち時間を全部試す。
     * よほど混んでいて4番が空かないときだけ、1番・3番も入れて試す（4番が出勤していなければ、4番は空いていない扱い）
     */
    private static function preLaneTries(array $four, array $anes): array
    {
        $prefer = array_values(array_intersect($four, $anes));
        return $prefer === [] || $prefer === $four ? [$four] : [$prefer, $four];
    }

    /**
     * 来院の時刻は、毎時 00・10・15・20・30・40・45・50 分だけ（院長 12/10：35分来院などは中途半端。麻酔クリームは待ち時間で合わせる。
     * 施術だけの来院も、05分と出すくらいなら10分でよい）
     */
    public const ARRIVE_MINUTES = [0, 10, 15, 20, 30, 40, 45, 50];
    /** 施術の前の枠（麻酔クリーム・撮影）。前後の空きの決まり（0分か30分以上）は当てない（院長 12/10：4番の10分の枠で施術が取れなくなっていた） */
    public const PRE_ROLES = ['麻酔クリーム', 'ネオボ撮影＋頬麻酔', 'ネオボ撮影（＋麻酔クリーム）', '写真撮影'];

    private static function okArrive(int $m): bool
    {
        return in_array($m % 60, self::ARRIVE_MINUTES, true);
    }

    /** $m 以降（$up）・以前の、来院してよい最も近い分 */
    private static function snapArrive(int $m, bool $up): int
    {
        while (!self::okArrive($m)) {
            $m += $up ? 1 : -1;
        }
        return $m;
    }

    /**
     * 麻酔・撮影の来院の選び方（院長 12/10：施術の始まり・終わりを先にキリよく決め、麻酔の来院は待ち時間の幅で合わせる。
     * 11:50 に来て 12:40 から施術など）。来院してよい分のうち、待ちがいちばん短いもの（40分から）
     */
    private static function preScore(string $date, string $lane, int $a, int $b, int $wait, array $windows = []): float
    {
        // 受付の始まり・4番が空いたすぐ後の来院は、待ちが15分長くても選ぶ（4番に半端な空きを作らない）
        $edge = in_array($a, array_column($windows, 0), true);
        foreach (self::laneBusy($date, $lane) as [, $be]) {
            $edge = $edge || $be === $a;
        }
        return -$wait + ($edge ? 15 : 0);
    }

    /**
     * 続いている受付時間帯をつなぐ（院長 12/10：日曜の「10:00-12:00」「12:00-15:00」で 12:00 に空きが切れ、12:00 の予約の手前にくっつく時刻が出なかった）
     */
    private static function mergeWindows(array $byDate): array
    {
        foreach ($byDate as $d => $ws) {
            usort($ws, fn($x, $y) => $x[0] <=> $y[0]);
            $out = [];
            foreach ($ws as [$a, $b]) {
                if ($out && $a <= $out[count($out) - 1][1]) {
                    $out[count($out) - 1][1] = max($out[count($out) - 1][1], $b);
                } else {
                    $out[] = [$a, $b];
                }
            }
            $byDate[$d] = $out;
        }
        return $byDate;
    }

    // 空きの後ろにくっつく時刻（空きの終わりに施術が終わる）は、後ろに予約があるときか、前に予約がある空きのとき（水曜・祝日だけ。
    // 日曜・限定メニュー日は予約が入らなければ閉めて帰る日なので、後ろに予約がないのに受付の終わりに合わせた時刻は出さない。院長 12/17）（受付の終わりにぴったり終わる。院長 12/10：
    // 17:40〜18:30 の空きで 18:10〜18:30 を出す）。予約のない日（受付の始まりから終わりまで空き）は受付の最初の時刻だけ（院長 11/19）

    /**
     * 一日の最後の枠（受付の終わりにぴったり終わる施術）は、受付の終わりの1時間前に麻酔を始め、待ちをつめてよい（院長 12/10：
     * 最後は17:30に麻酔、18:30終了。遅くしか来られない人のため）。待ちは20分まで。当てはまらなければ null
     */
    private static function lastWait(int $start, int $len, int $we, int $preLen): ?int
    {
        if ($start + $len !== $we) {
            return null;
        }
        $w = $start - ($we - 60) - $preLen;
        return $w >= 20 && $w <= 60 ? $w : null;
    }

    /**
     * 水曜・祝日の医師レーン（メイン）は、最終の予約の開始が受付の終わり（18:30）まで、枠は20分あとの 18:50 までに終わればよい（院長 12/10。
     * スタッフが手で入れる予約は別）。ほかのレーンは受付の終わりで終わる。
     * 18:30 を越える枠は、医師レーンの 15:00〜18:30 が全部埋まった日だけ出す（院長 12/10。設定の weekdayDoctorLateAlways がオンなら空いていても出す）。
     * どちらでも、再診で時間どおり終わるものだけ（$lateWho）
     */
    public const DOCTOR_OVERTIME = 20;
    public const DOCTOR_LATE_FROM = 15 * 60;

    /** 日付ごとの「医師レーンの延長を出すか」（予約が変わったら数え直す） */
    private static array $lateOk = [];

    /**
     * 18:30 開始（延長）を出してよい人：再診で時間どおり終わるもの（継続・モニター）だけ。初診・この治療は初めて・ご相談は出さない
     * （院長 12/10：一から話すような時間のかかることは 18:30 からやらない）
     */
    private static bool $lateWho = true;

    private static function doctorLateOk(string $date, array $windows): bool
    {
        if (!self::$lateWho) {
            return false;
        }
        if (!empty(Store::clinic()['weekdayDoctorLateAlways'])) {
            return true;
        }
        $close = max(array_column($windows, 1));
        $key = $date . '|' . Db::$writes . '|' . $close;
        if (!array_key_exists($key, self::$lateOk)) {
            $from = max(self::DOCTOR_LATE_FROM, min(array_column($windows, 0)));
            $busy = Store::busyMinutes($date, ClinicRules::MAIN);
            $full = true;
            foreach (self::gaps([[$from, $close]], $busy) as [$gs, $ge]) {
                if ($ge - $gs >= 10) {
                    $full = false;
                    break;
                }
            }
            self::$lateOk[$key] = $full;
        }
        return self::$lateOk[$key];
    }

    private static function laneWin(array $windows, string $lane, string $date = ''): array
    {
        if (!self::$weekday || $lane !== ClinicRules::MAIN || $windows === [] || ($date !== '' && !self::doctorLateOk($date, $windows))) {
            return $windows;
        }
        $i = array_search(max(array_column($windows, 1)), array_column($windows, 1), true);
        $windows[$i][1] += self::DOCTOR_OVERTIME;
        return $windows;
    }

    /** 医師レーンの延長の前の、受付の終わり（$we が延長した終わりなら元に戻す） */
    private static function origEnd(array $windows, int $we): int
    {
        return self::$weekday && $windows !== [] && $we === max(array_column($windows, 1)) + self::DOCTOR_OVERTIME ? $we - self::DOCTOR_OVERTIME : $we;
    }

    /** 来院してよい分にそろえた候補も足す（前後どちらにも） */
    private static function withSnapped(array $starts): array
    {
        $out = [];
        foreach ($starts as $x) {
            $out[] = $x;
            $out[] = self::snapArrive($x, true);
            $out[] = self::snapArrive($x, false);
        }
        return array_values(array_unique($out));
    }

    /**
     * 空きの前・後ろに残る分。来院してよい分（$a が 00・10・15…）の枠は、空きの端を来院してよい分にそろえて測る
     * （空きが17:35からなら、17:40の枠の前の5分は、そろえたために残る分なので数えない。院長 12/10）
     */
    private static function leftGap(int $a, int $gs): int
    {
        return self::okArrive($a) ? $a - self::snapArrive($gs, true) : $a - $gs;
    }

    private static function rightGap(int $a, int $b, int $ge): int
    {
        return self::okArrive($a) ? max(0, self::snapArrive($ge - ($b - $a), false) - $a) : $ge - $b;
    }

    /** 1番・3番で麻酔をする候補は、60分以内に4番でできる候補があれば出さない（院長 12/10：よほど混雑しないかぎり4番） */
    public const PRE_FALLBACK_NEAR = 60;

    private static function dropFallback(array $found, array $fallback): array
    {
        $good = [];
        foreach ($found as $i => $c) {
            if (empty($fallback[$i])) {
                $good[] = $c[1];
            }
        }
        $out = [];
        foreach ($found as $i => $c) {
            if (!empty($fallback[$i]) && array_filter($good, fn($g) => abs($g - $c[1]) < self::PRE_FALLBACK_NEAR) !== []) {
                continue;
            }
            $out[] = $c;
        }
        return $out;
    }

    /** [$a, $b) が受付時間帯のどれかに収まり、$lanes のどれかが空いていれば、そのレーン。なければ null */
    private static function freeLane(string $date, array $windows, array $lanes, int $a, int $b): ?string
    {
        $in = false;
        foreach ($windows as [$ws, $we]) {
            $in = $in || ($a >= $ws && $b <= $we);
        }
        if (!$in) {
            return null;
        }
        foreach ($lanes as $l) {
            if (!self::overlaps(self::laneBusy($date, $l), $a, $b)) {
                return $l;
            }
        }
        return null;
    }

    /** モニターのネオボ撮影（＋麻酔クリーム）に付けるメニュー */
    /** モニターの撮影の時間（メニューで決まっていればその時間、なければネオボ撮影＋頬麻酔の15分） */
    private static function neoboLen(array $it): int
    {
        return (int) ($it['neoboMinutes'] ?? 0) > 0 ? (int) $it['neoboMinutes'] : self::NEOBO_SLOT;
    }

    /** モニターの撮影に付けるメニュー：撮影の時間を決めたメニュー（ルビーフラクショナルの写真撮影10分）はそのメニュー、ほかはネオボ撮影 */
    private static function photoMenu(array $it): string
    {
        return !self::isFlow($it) && (int) ($it['neoboMinutes'] ?? 0) > 0 && ($it['neoboMenuId'] ?? '') !== '' ? (string) $it['neoboMenuId'] : self::neoboMenu();
    }

    private static function neoboMenu(): string
    {
        [, $menus] = Store::laneAndMenuIds();
        return in_array(self::NEOBO_MENU, $menus, true) ? self::NEOBO_MENU : self::MEMO;
    }

    /** モニタープログラム中の再診か（どのメニューも、まず4番でネオボ撮影＋麻酔クリーム15分。院長 11/20） */
    private static function isMonitor(bool $first, array $pick): bool
    {
        return !$first && ($pick['status'] ?? '') === 'monitor';
    }

    /** モニターのときネオボ撮影の枠を取るメニューか（顔のメニュー。保存前の一覧は見本の分け方） */
    /**
     * 予約枠時間一覧の「メニュー別の枠とレーン」「メニュー別の時間の流れ」（院長 12/8）。予約の決め方（planItem・planFlow・plan）と同じ値から作る。患者の情報は無い。
     * 1行＝メニュー×区分。段＝[レーンの候補（優先順）, 来院からの開始分, 終了分, 何の枠]。時間が部位・本数で決まるものは最初の部位・最小の本数の例
     * @return array{0: list<list<string>>, 1: list<list<string>>}
     */
    public static function menuChart(?array $s = null): array
    {
        $s ??= self::settings();
        $short = fn(string $l) => ['lane-main' => 'メ', 'lane-1' => '1', 'lane-3' => '3', 'lane-4' => '4'][$l] ?? $l;
        $name = fn(string $l) => ['lane-main' => 'メイン', 'lane-1' => '1番', 'lane-3' => '3番', 'lane-4' => '4番'][$l] ?? $l;
        $ex = fn(array $it) => ['group' => 0, 'parts' => [0], 'count' => max(1, (int) ($it['countPerMinute'] ?? 1))];
        $rows = [];
        // タトゥー・アートメイク
        if ($s['laneId'] !== '') {
            $x = self::EXPLAIN_MINUTES;
            $on = $s['enabled'] && ($s['tattooOn'] || $s['artmakeOn']) ? 'オン' : 'オフ';
            $rows[] = [$s['removalCategory'], 'タトゥー除去・アートメイク除去', $on, '初診', '面積で決まる（例15分）', (string) $s['machine'],
                [[[$s['explainLaneId'] ?: $s['laneId']], 0, $x, '説明（レーザーを使わないので機器を使っている時間に重ねてよい）'], [[$s['laneId']], $x, $x + 15, '照射']], ''];
            $rows[] = [$s['removalCategory'], 'タトゥー除去・アートメイク除去', $on, '再診', '面積で決まる（例15分）', (string) $s['machine'], [[[$s['laneId']], 0, 15, '照射']], ''];
        }
        foreach ($s['items'] as $it) {
            $on = ($it['enabled'] ?? true) !== false ? 'オン' : 'オフ';
            $cat = (string) ($it['category'] ?? '');
            $mach = (string) ($it['machine'] ?? '');
            $var = self::variable($it);
            $small = $mach === self::CO2 && ClinicRules::usesMachine((string) $it['name'], self::CO2_SMALL);
            $note = $mach === self::CO2 ? ($small ? '2番ベッドでピコ・炭酸ガスを使っている時間は1番ベッドの炭酸ガス（フラクショナルなし）で行い、医師の枠をメインに足す' : '2番ベッドでピコを使っている時間は3番へ移し、医師の枠をメインに足す') : '';
            // 初診
            if (($it['firstLaneIds'] ?? []) !== [] && ((int) ($it['firstMinutes'] ?? 0) > 0 || $var)) {
                $len = self::itemMinutes($it, true, $ex($it)) ?? (int) ($it['firstMinutes'] ?? 0);
                $useM = $var && empty($it['firstFixed']) ? $mach : '';
                $rows[] = [$cat, $it['name'], $on, '初診', $var && empty($it['firstFixed']) ? "部位・本数で決まる（例{$len}分）" : "{$len}分", $useM,
                    [[ClinicRules::lanes($it['firstLaneIds'], $useM, (string) $it['name']), 0, $len, '診察＋施術']], $note];
            }
            if (($it['repeatLaneIds'] ?? []) === []) {
                continue;
            }
            $lanes = ClinicRules::lanes($it['repeatLaneIds'], $mach, (string) $it['name']);
            if (!self::isFlow($it)) {
                $len = self::itemMinutes($it, false, $ex($it)) ?? (int) ($it['repeatMinutes'] ?? 0);
                if ($len > 0) {
                    $rows[] = [$cat, $it['name'], $on, '再診', $var ? "部位・本数で決まる（例{$len}分）" : "{$len}分", $mach, [[$lanes, 0, $len, '施術']], $note];
                }
                continue;
            }
            // 麻酔つきの注入
            $four = array_values(array_unique([...($it['anesLaneIds'] ?? []), ...self::FOUR_LANES]));
            $doc = ($it['doctorLaneId'] ?? '') !== '' ? $it['doctorLaneId'] : ($it['firstLaneIds'][0] ?? '');
            $docNote = $doc !== '' && ($it['doctorMenuId'] ?? '') !== '' ? "この治療が初めての方は、施術の最初の" . self::DOCTOR_SLOT . "分に{$name($doc)}で医師の診察を重ねる（施術がメインなら施術の中で）" : '';
            $vars = [['cream', '院内の麻酔クリーム'], ['injection', '麻酔の注射'], ['none', '麻酔なし・ご自身で塗ってくる']];
            if (self::face($it)) {
                $vars[] = ['monitor', 'モニタープログラム中'];
            }
            foreach ($vars as [$k, $label]) {
                $pick = $ex($it) + ['status' => $k === 'monitor' ? 'monitor' : 'continue', 'anesthesia' => $k === 'monitor' ? 'cream' : $k];
                $len = self::itemMinutes($it, false, $pick);
                if ($len === null || $len < 1) {
                    continue;
                }
                $segs = [];
                $t0 = 0;
                if ($k === 'monitor') {
                    $segs[] = [$four, 0, self::NEOBO_SLOT, 'ネオボ撮影＋頬麻酔'];
                    $t0 = self::NEOBO_SLOT;
                } elseif ($k === 'cream') {
                    $segs[] = [$four, 0, self::CREAM_SLOT, '麻酔クリーム'];
                    $t0 = self::CREAM_SLOT + self::WAITS[0];
                }
                $segs[] = [$lanes, $t0, $t0 + $len, '施術'];
                $wait = $k === 'cream' ? '麻酔クリームの後、' . min(self::WAITS) . '〜' . max(self::WAITS) . '分待って施術（来院から施術まで' . (self::CREAM_SLOT + self::WAITS[0]) . '分の例）' : '';
                $rows[] = [$cat, $it['name'], $on, "再診（{$label}）", ($it['partGroups'] ?? []) !== [] ? "範囲で決まる（例{$len}分）" : "{$len}分", $mach, $segs, implode('。', array_filter([$wait, $docNote, $note], fn($t) => $t !== ''))];
            }
        }
        $allLanes = ['lane-main', 'lane-1', 'lane-3', 'lane-4'];
        $table = [['分類', 'メニュー', '受付', '区分', '施術の時間', '流れ（来院からの分：レーン＝何の枠。レーンは優先する順）', ...array_map($name, $allLanes), '出勤スタッフが要るレーン', '機器（各1台）', '注意']];
        $maxEnd = 0;
        foreach ($rows as [$cat, $nm, $on, $kind, $time, $mach, $segs, $note]) {
            $flow = [];
            $mark = array_fill_keys($allLanes, '');
            $staff = [];
            foreach ($segs as [$ls, $a, $b, $what]) {
                $flow[] = "{$a}〜{$b}分：" . implode('→', array_map($name, $ls)) . "＝{$what}";
                foreach (array_values($ls) as $i => $l) {
                    if (array_key_exists($l, $mark)) {
                        $sym = str_contains($what, '施術') || str_contains($what, '照射') ? ($i === 0 ? '◎' : '○') : (str_contains($what, '説明') ? '説' : '麻');
                        $mark[$l] = $mark[$l] === '' ? $sym : $mark[$l] . $sym;
                    }
                    if (ClinicRules::needsStaff($l)) {
                        $staff[$name($l)] = true;
                    }
                }
                $maxEnd = max($maxEnd, $b);
            }
            $table[] = [$cat, $nm, $on, $kind, $time, implode("\n", $flow), ...array_values($mark), implode('・', array_keys($staff)) ?: '要らない（メインは医師）', $mach, $note];
        }
        $table[] = [''];
        $table[] = ['記号', '◎＝施術の第一候補のレーン　○＝第一候補が埋まっているとき・出勤のない日に使うレーン　麻＝麻酔・撮影の枠（4番→1番→3番の空いているほう）　説＝説明の枠'];
        $table[] = ['共通', '空きの最初、または後ろに予約がある空きの最後にそろえる（隙間を作らない）。同じ機器をほかのレーンで使っている時間には入れず、空いたすぐ後の時刻も出す。1番・3番どちらでもよい予約は、機器の都合で同じ時刻のまま入れ替えることがある。初診は今日から' . self::FIRST_VISIT_MONTHS . 'か月先まで'];
        // 時間の流れ（5分ごとのマス。マスの字はレーン：メ＝メイン、1・3・4＝番号、1/3＝どちらか空いているほう）
        $ticks = range(0, (int) (ceil(min($maxEnd, 180) / 5) * 5) - 5, 5);
        $chart = [['分類', 'メニュー', '受付', '区分', ...array_map(fn($t) => "{$t}分", $ticks)]];
        foreach ($rows as [$cat, $nm, $on, $kind, , , $segs]) {
            $cells = [];
            foreach ($ticks as $t) {
                $here = [];
                foreach ($segs as [$ls, $a, $b, $what]) {
                    if ($t >= $a && $t < $b) {
                        $here[] = implode('/', array_map($short, $ls)) . (str_contains($what, '施術') || str_contains($what, '照射') ? '' : (str_contains($what, '説明') ? '説' : '麻'));
                    }
                }
                $cells[] = implode('+', $here);
            }
            $chart[] = [$cat, $nm, $on, $kind, ...$cells];
        }
        $chart[] = [''];
        $chart[] = ['見方', '1マス＝5分（来院した時刻が0分）。字はそのマスで使うレーン：メ＝メイン（医師）、1・3・4＝その番号のレーン、1/3＝左を優先して空いているほう。「麻」＝麻酔・撮影、「説」＝説明。空白のマス＝待ち時間（麻酔が効くのを待つ）'];
        return [$table, $chart];
    }

    public static function face(array $it): bool
    {
        return array_key_exists('neobo', $it) ? $it['neobo'] !== false : !in_array($it['id'] ?? '', self::NOT_FACE, true);
    }

    /** 区間の一覧から、[s, e) と重なるものがあるか */
    private static function overlaps(array $busy, int $s, int $e): bool
    {
        foreach ($busy as [$bs, $be]) {
            if ($s < $be && $bs < $e) {
                return true;
            }
        }
        return false;
    }

    /** これより短い空きは何も入れられない半端な隙間（院長 11/20：10分あればシミ20分の後でも色素10分が入る） */
    private const MIN_GAP = 10;

    /**
     * 選べる時刻の候補から、20分以上の空きを虫食いにして前後に10分未満の半端な隙間を作る時刻を除く（時刻順）。20分未満の空きは自由に埋めてよい。
     * 同じ来院の時刻に候補が複数（レーン違い）あれば、隙間の少ないほう。1つも残らない日は、半端な隙間がいちばん小さい時刻を1つだけ（院長 11/20）。
     * $segsOf：候補 → その予約で埋まる [レーン, 開始分, 終了分] の一覧
     * @param list<array> $cands
     */
    /**
     * 水曜・祝日の、空きの途中に出す時刻：毎時ちょうど（00分）だけ（院長 12/10：2時間の空きに20分なら、前後にくっつく14:00・15:40か、キリのよい15:00。
     * 14:20・15:15 のような虫食いは出さない。あとで30分の予約が入らなくなるのを防ぐ）。もとは20分ごと（12/8）
     */
    public const WEEKDAY_STEP = 60;
    /** 水曜・祝日で、予約の前後に残してよい空き（0分か、この分以上。院長 12/8） */
    public const WEEKDAY_MIN_LEFT = 20; // 院長 12/10：30分から20分に（20分の施術が入る空きなら残してよい。日曜も共通）

    /** 水曜・祝日だけ：空き [gs, ge) に $len 分が入る、毎時ちょうどの時刻（院長 12/10） */
    private static function gridStarts(int $gs, int $ge, int $ws, int $len, bool $sunday = false): array
    {
        if (!self::$weekday && !$sunday) {
            return [];
        }
        $out = [];
        for ($t = (int) (ceil($gs / self::WEEKDAY_STEP) * self::WEEKDAY_STEP); $t + $len <= $ge; $t += self::WEEKDAY_STEP) {
            $out[] = $t;
        }
        return $out;
    }

    /**
     * 水曜・祝日の候補の絞り込み（院長 12/8）：予約の前後に残る空きが、それぞれ0分か30分以上になる時刻だけ。
     * もともと1つしか入らない短い空きは、空きの始まりにくっつく時刻だけ出す。機器が空いたすぐ後の時刻（$forced）は出す
     */
    private static function tidyWeekday(string $date, array $windows, array $cands, callable $segsOf, array $forced): array
    {
        $busy = [];
        $best = [];
        $worst = [];
        foreach ($cands as $c) {
            $ok = true;
            $waste = 0;
            foreach ($segsOf($c) as $seg) {
                [$l, $a, $b] = $seg;
                if (in_array($seg[3] ?? '', self::PRE_ROLES, true)) {
                    continue;
                }
                $busy[$l] ??= self::laneBusy($date, $l);
                foreach (self::gaps(self::laneWin($windows, $l, $date), $busy[$l]) as [$gs, $ge]) {
                    if ($a < $gs || $b > $ge) {
                        continue;
                    }
                    $left = self::leftGap($a, $gs);
                    $right = self::rightGap($a, $b, $ge);
                    $fine = fn(int $x) => $x === 0 || $x >= self::WEEKDAY_MIN_LEFT;
                    $short = $ge - $gs < ($b - $a) + self::WEEKDAY_MIN_LEFT;
                    // もともと1つしか入らない短い空きは、空きの始まりにくっつく時刻だけ（17:40 と 17:45 のように5分違いを並べない。院長 12/9）
                    if (!(($fine($left) && $fine($right)) || ($short && $left === 0))) {
                        $ok = false;
                        $waste += ($fine($left) ? 0 : $left) + ($fine($right) ? 0 : $right);
                    }
                }
            }
            $arrive = (int) substr($c[0], 0, 2) * 60 + (int) substr($c[0], 3, 2);
            // 機器が空いたすぐ後の時刻でも、半端な空き（10分など）を残すなら出さない（院長 12/10：『そういう取り方はしない』。日曜も共通）
            if ($ok) {
                // 同じ来院の時刻で1番・3番のどちらにも入るときは、1番・3番に残る一番長い空きが長いほう（院長 12/10：ハイフなど長い枠が入らなくならないように）
                if (!isset($best[$c[0]]) || self::longestFree($date, $windows, $c, $segsOf) > self::longestFree($date, $windows, $best[$c[0]], $segsOf)) {
                    $best[$c[0]] = $c;
                }
            } elseif (!isset($worst[0]) || $waste < $worst[0]) {
                $worst = [$waste, $c];
            }
        }
        // その日に半端な空きを残さない時刻が1つもないときだけ、残る空きがいちばん小さい時刻を1つ（院長 11/20。予約を取りこぼさない）
        if ($best === [] && isset($worst[1])) {
            return [$worst[1]];
        }
        ksort($best);
        return self::thin($date, $windows, array_values($best), $segsOf);
    }

    /** 候補を入れた（入れ替えも反映した）あと、1番・3番に残る一番長い空き（分） */
    private static function longestFree(string $date, array $windows, array $c, callable $segsOf): int
    {
        $pair = array_keys(ClinicRules::SWAP_LANES);
        $busy = [];
        foreach ($pair as $l) {
            $busy[$l] = self::laneBusy($date, $l);
        }
        foreach ($c[4] ?? [] as $mv) {
            [, $a, $b] = $mv;
            $to = (string) ($mv[4] ?? '');
            $from = ClinicRules::SWAP_LANES[$to] ?? '';
            if (isset($busy[$from])) {
                $i = array_search([$a, $b], $busy[$from], true);
                if ($i !== false) {
                    unset($busy[$from][$i]);
                }
            }
            if (isset($busy[$to])) {
                $busy[$to][] = [$a, $b];
            }
        }
        foreach ($segsOf($c) as $g) {
            if (isset($busy[$g[0]])) {
                $busy[$g[0]][] = [$g[1], $g[2]];
            }
        }
        $max = 0;
        foreach ($busy as $l => $b) {
            foreach (self::gaps(self::laneWin($windows, $l, $date), array_values($b)) as [$gs, $ge]) {
                $max = max($max, $ge - $gs);
            }
        }
        return $max;
    }

    /** 来院の時刻の候補どうしは、この分より近ければ1つにする（17:40 と 17:50 のように並べない。院長 12/9） */
    public const MIN_APART = 15;

    /**
     * 近すぎる時刻（MIN_APART 分未満）を1つにする。残すのは、前後の予約にくっつく端の多いほう（半端な空きを作らない）、同じなら早いほう
     */
    private static function thin(string $date, array $windows, array $list, callable $segsOf): array
    {
        $busy = [];
        $close = $windows !== [] ? max(array_column($windows, 1)) : -1;
        $score = function ($c) use (&$busy, $date, $windows, $segsOf, $close): int {
            $n = 0;
            $segs = $segsOf($c);
            // 一日の最後：受付の終わりの1時間前に麻酔・撮影から始まる来院を残す（院長 12/10：最後は17:30に麻酔）
            foreach ($segs as $g) {
                if ($g[1] === $close - 60 && in_array($g[3] ?? '', self::PRE_ROLES, true)) {
                    $n += 10;
                }
            }
            foreach ($segs as [$l, $a, $b]) {
                $busy[$l] ??= self::laneBusy($date, $l);
                foreach (self::gaps(self::laneWin($windows, $l, $date), $busy[$l]) as [$gs, $ge]) {
                    if ($a >= $gs && $b <= $ge) {
                        $n += (int) (self::leftGap($a, $gs) === 0) + (int) (self::rightGap($a, $b, $ge) === 0);
                    }
                }
            }
            return $n;
        };
        $min = fn($c) => (int) substr($c[0], 0, 2) * 60 + (int) substr($c[0], 3, 2);
        usort($list, fn($x, $y) => strcmp($x[0], $y[0]));
        $out = [];
        foreach ($list as $c) {
            $k = count($out) - 1;
            if ($k >= 0 && $min($c) - $min($out[$k]) < self::MIN_APART) {
                if ($score($c) > $score($out[$k])) {
                    $out[$k] = $c;
                }
                continue;
            }
            $out[] = $c;
        }
        return $out;
    }

    private static function tidy(string $date, array $windows, array $cands, callable $segsOf, array $forced = []): array
    {
        // 来院は 00・10・15・20・30・40・45・50 分だけ（院長 12/10）
        $cands = array_values(array_filter($cands, fn($c) => self::okArrive((int) substr($c[0], 0, 2) * 60 + (int) substr($c[0], 3, 2))));
        // 医師レーンを 18:50 まで使ってよいのは、18:30 までに始まる枠だけ（院長 12/10）
        if (self::$weekday && $windows !== []) {
            $close = max(array_column($windows, 1));
            $cands = array_values(array_filter($cands, function ($c) use ($segsOf, $close) {
                foreach ($segsOf($c) as $g) {
                    if ($g[0] === ClinicRules::MAIN && $g[1] > $close) {
                        return false;
                    }
                }
                return true;
            }));
        }
        // 半端な空きを残さない決まりは、水曜・祝日も日曜も共通（院長 12/10）：前後の空きは0分か30分以上、1つしか入らない短い空きは始まりにつめる
        return self::tidyWeekday($date, $windows, $cands, $segsOf, $forced);
        // 機器が空いたすぐ後の時刻（$forced：来院の分）は、隙間が残っても出す（院長 11/28：トーニングが終わる11時からタトゥーを取れるように）
        $keep = [];
        // ほかの予約があって医師が院内にいる時間（最初の予約〜最後の予約）の中に収まる時刻も、隙間が残っても出す。
        // どのみち医師がいる時間なので、空けておくより受けたほうが機会損失がない（院長 11/28：時間効率と機会損失の両方で見る）
        $span = Store::presenceSpan($date);
        $busy = [];
        $best = [];
        foreach ($cands as $c) {
            // レーンごとに、続けて取る枠をまとめてから、その前後に残る空きを測る
            $byLane = [];
            foreach ($segsOf($c) as [$l, $a, $b]) {
                $byLane[$l][] = [$a, $b];
            }
            $waste = 0;
            foreach ($byLane as $l => $iv) {
                usort($iv, fn($x, $y) => $x[0] <=> $y[0]);
                $blocks = [];
                foreach ($iv as [$a, $b]) {
                    if ($blocks && $a <= $blocks[count($blocks) - 1][1]) {
                        $blocks[count($blocks) - 1][1] = max($blocks[count($blocks) - 1][1], $b);
                    } else {
                        $blocks[] = [$a, $b];
                    }
                }
                $busy[$l] ??= self::laneBusy($date, $l);
                $gaps = self::gaps(self::laneWin($windows, $l, $date), $busy[$l]);
                foreach ($blocks as [$a, $b]) {
                    foreach ($gaps as [$gs, $ge]) {
                        // 20分未満の空き（もともと1つしか入らない）は自由に埋めてよい。虫食いにしないのは2つ以上入る空きだけ（院長 11/20）
                        if ($a >= $gs && $b <= $ge && $ge - $gs >= 2 * self::MIN_GAP) {
                            foreach ([self::leftGap($a, $gs), self::rightGap($a, $b, $ge)] as $left) {
                                if ($left > 0 && $left < self::MIN_GAP) {
                                    $waste += $left;
                                }
                            }
                        }
                    }
                }
            }
            $arrive = (int) (substr($c[0], 0, 2)) * 60 + (int) substr($c[0], 3, 2);
            $inside = $span !== null;
            foreach ($segsOf($c) as [, $a, $b]) {
                $inside = $inside && $a >= $span[0] && $b <= $span[1];
            }
            if (in_array($arrive, $forced, true) || $inside) {
                $keep[$arrive] ??= $c;
                continue;
            }
            if (!isset($best[$arrive]) || $waste < $best[$arrive][0]) {
                $best[$arrive] = [$waste, $c];
            }
        }
        ksort($best);
        $clean = array_values(array_map(fn($x) => $x[1], array_filter($best, fn($x) => $x[0] === 0)));
        if ($clean === [] && $best !== []) {
            $min = min(array_column($best, 0));
            foreach ($best as $x) {
                if ($x[0] === $min) {
                    $clean = [$x[1]];
                    break;
                }
            }
        }
        // 機器が空いたすぐ後の時刻を足して、時刻順に
        $all = [...$clean, ...array_values(array_filter($keep, fn($c) => !in_array($c[0], array_column($clean, 0), true)))];
        usort($all, fn($x, $y) => strcmp($x[0], $y[0]));
        return self::thin($date, $windows, $all, $segsOf);
    }

    /**
     * その日の受付時間帯の中で、照射のレーンの空いている区間（[開始分, 終了分]、受付時間帯ごと）
     * @return list<array{0:int,1:int,2:int,3:int}> [空きの開始, 空きの終了, 受付時間帯の開始, 受付時間帯の終了]
     */
    private static function gaps(array $windows, array $busy): array
    {
        $out = [];
        foreach ($windows as [$ws, $we]) {
            $cur = $ws;
            $inside = array_filter($busy, fn($b) => $b[0] < $we && $b[1] > $ws);
            usort($inside, fn($x, $y) => $x[0] <=> $y[0]);
            foreach ($inside as [$bs, $be]) {
                if ($bs > $cur) {
                    $out[] = [$cur, min($bs, $we), $ws, $we];
                }
                $cur = max($cur, $be);
            }
            if ($cur < $we) {
                $out[] = [$cur, $we, $ws, $we];
            }
        }
        return $out;
    }

    /**
     * 選べる枠。日付 => [[来院の時刻 "HH:MM", 照射の開始分, 説明のレーンを使うか], ...]（時刻順）。
     * 空きの区間ごとに「最初から」と「最後から」の2つだけを出す（予約が前後に隙間なく並ぶ）。
     * 「最後から」は、空きのすぐ後ろに予約があるときだけ。受付の終わりまで空いているときは出さない（空いた日は受付の最初の時刻だけ。院長 11/19「中途半端な午後から入ると困る」）。
     * 初診は、説明10分を説明のレーンで照射の直前に取れればそこで、取れなければ照射のレーンで照射の前に続けて取る。
     * 前後に半端な隙間を作る時刻は除く（tidy）。ネオボは顔だけなので、モニターの方でも撮影の枠は取らない（院長 11/20）。
     * @return array<string, list<array{0:string,1:int,2:bool}>>
     */
    public static function plan(int $treat, bool $firstVisit, ?array $s = null): array
    {
        $s ??= self::settings();
        self::$lateWho = !$firstVisit;
        if (!self::ready($s) || $treat < 1) {
            return [];
        }
        $now = now_in_clinic();
        $last = $firstVisit ? (new DateTimeImmutable($now['date']))->modify('+' . self::FIRST_VISIT_MONTHS . ' months')->format('Y-m-d') : '9999-12-31';
        $byDate = [];
        foreach ($s['slots'] as $line) {
            $w = OnlineCs::parseWindow($line);
            if ($w && $w['date'] >= $now['date'] && $w['date'] <= $last) {
                $byDate[$w['date']][] = [$w['start'], $w['end']];
            }
        }
        $out = [];
        $machine = self::machineMenus($s['machine'], $s);
        foreach (self::mergeWindows($byDate) as $date => $windows) {
            $busy = self::laneBusy($date, $s['laneId']);
            $nurseBusy = $s['explainLaneId'] !== '' ? self::laneBusy($date, $s['explainLaneId']) : null;
            $machineBusy = self::machineBusyOf($date, $s['machine'], $s);
            $found = [];
            $forced = [];
            foreach (self::gaps(self::laneWin($windows, $s['laneId'], $date), $busy) as [$gs, $ge, $ws, $we]) {
                // 初診の説明は説明のレーンでも、照射のレーンで続けても試す（説明のレーンを使うと照射のレーンに半端な空きが残るときがある。院長 12/10）
                foreach ($ge < $we || (self::$weekday && $gs > $ws) ? ['front', 'back'] : ['front'] as $side) foreach ($firstVisit && $nurseBusy !== null ? [$nurseBusy, null] : [$nurseBusy] as $nb) {
                    $c = self::snapFit(self::fit($side, $gs, $ge, $ws, $treat, $firstVisit, $nb, $windows), $side === 'front', $gs, $ge, $ws, $treat, $firstVisit, $nb);
                    // 同じ機器をほかのレーンで使っている時間には照射を入れない
                    if ($c === null || self::overlaps($machineBusy, $c[1], $c[1] + $treat)) {
                        continue;
                    }
                    [$arrive] = $c;
                    if ($date === $now['date'] && $arrive <= $now['minutes']) {
                        continue;
                    }
                    $found[] = [self::hm($arrive), $c[1], $c[2]];
                }
                // 機器（ピコ）が空いたすぐ後から照射。初診の説明はレーザーを使わないので、機器を使っている時間に重ねてよい（院長 11/28）
                foreach ($machineBusy as [, $be]) {
                    $c = self::snapFit(self::fitAt($be, $gs, $ge, $ws, $treat, $firstVisit, $nurseBusy), true, $gs, $ge, $ws, $treat, $firstVisit, $nurseBusy);
                    if ($c === null || self::overlaps($machineBusy, $c[1], $c[1] + $treat) || ($date === $now['date'] && $c[0] <= $now['minutes'])) {
                        continue;
                    }
                    $found[] = [self::hm($c[0]), $c[1], $c[2]];
                    $forced[] = $c[0];
                }
            }
            $found = self::tidy($date, $windows, $found, fn($c) => array_filter([[$s['laneId'], $c[2] ? $c[1] : $c[1] - ($firstVisit ? self::EXPLAIN_MINUTES : 0), $c[1] + $treat], $c[2] ? [$s['explainLaneId'], $c[1] - self::EXPLAIN_MINUTES, $c[1]] : null]), $forced);
            if ($found) {
                $out[$date] = $found;
            }
        }
        ksort($out);
        return $out;
    }

    /** 来院の分を 00・10・15… にそろえる（前の側は後ろへ、後ろの側は前へずらす）。入らなければ null（院長 12/10） */
    private static function snapFit(?array $c, bool $up, int $gs, int $ge, int $ws, int $treat, bool $first, ?array $nurseBusy): ?array
    {
        if ($c === null || self::okArrive($c[0])) {
            return $c;
        }
        $d = self::snapArrive($c[0], $up) - $c[0];
        [$a, $t, $nurse] = [$c[0] + $d, $c[1] + $d, $c[2]];
        $laneStart = $nurse ? $t : $t - ($first ? self::EXPLAIN_MINUTES : 0);
        if ($laneStart < $gs || $t + $treat > $ge || $a < $ws) {
            return null;
        }
        if ($nurse && ($nurseBusy === null || self::overlaps($nurseBusy, $t - self::EXPLAIN_MINUTES, $t))) {
            return null;
        }
        return [$a, $t, $nurse];
    }

    /**
     * 空き [gs, ge) の最初（front）か最後（back）に入れる場合の [来院の分, 照射の開始分, 説明のレーンを使うか]。入らなければ null
     */
    private static function fit(string $side, int $gs, int $ge, int $ws, int $treat, bool $first, ?array $nurseBusy, array $windows): ?array
    {
        $x = self::EXPLAIN_MINUTES;
        // 初診で説明のレーンを使う：照射は空きの端にそろえ、説明はその直前の10分（受付時間帯の中で、説明のレーンが空いていれば）
        if ($first && $nurseBusy !== null) {
            $start = $side === 'front' ? $gs : $ge - $treat;
            if ($start >= $gs && $start + $treat <= $ge && $start - $x >= $ws && !self::overlaps($nurseBusy, $start - $x, $start)) {
                return [$start - $x, $start, true];
            }
            // 空きの最初で、直前に説明を取れない（受付の始まり・説明のレーンが埋まっている）ときも、説明は説明のレーンで取り、
            // 照射はその後ろから（照射のレーンの最初の10分は空く。院長 11/19「まず1番レーンで説明10分、その後メインで照射」）
            if ($side === 'front' && $gs + $x + $treat <= $ge && !self::overlaps($nurseBusy, $gs, $gs + $x)) {
                return [$gs, $gs + $x, true];
            }
        }
        // 再診、または説明も照射のレーンで取る初診
        $len = $treat + ($first ? $x : 0);
        if ($ge - $gs < $len) {
            return null;
        }
        $start = $side === 'front' ? $gs : $ge - $len;
        return [$start, $start + ($first ? $x : 0), false];
    }

    /**
     * 照射を $start（機器が空いた時刻）から始める場合の [来院の分, 照射の開始分, 説明のレーンを使うか]。空き [gs, ge) に入らなければ null。
     * 初診の説明は、直前の10分を説明のレーンで、だめなら照射のレーンで（空きの中なら機器を使っている時間でもよい）、だめなら説明のレーンで照射の前に
     */
    private static function fitAt(int $start, int $gs, int $ge, int $ws, int $treat, bool $first, ?array $nurseBusy): ?array
    {
        $x = self::EXPLAIN_MINUTES;
        if ($start < $gs || $start + $treat > $ge) {
            return null;
        }
        if (!$first) {
            return [$start, $start, false];
        }
        if ($nurseBusy !== null && $start - $x >= $ws && !self::overlaps($nurseBusy, $start - $x, $start)) {
            return [$start - $x, $start, true];
        }
        if ($start - $x >= $gs) {
            return [$start - $x, $start, false];
        }
        if ($nurseBusy !== null && $start + $x + $treat <= $ge && !self::overlaps($nurseBusy, $start, $start + $x)) {
            return [$start, $start + $x, true];
        }
        return null;
    }

    /** 公開ページ用：日付 => ["10:00", ...]（来院の時刻） */
    public static function openTimes(int $treat, bool $firstVisit): array
    {
        return array_map(fn($list) => array_map(fn($c) => $c[0], $list), self::plan($treat, $firstVisit));
    }

    /**
     * 日曜メニューの選べる枠。日付 => [[来院の時刻 "HH:MM", 開始分, レーン], ...]（時刻順）。
     * 受付日時はタトゥーと同じ。レーンが複数なら、設定の順に空いているほうへ。時刻の決め方はタトゥーの再診と同じ
     * @return array<string, list<array{0:string,1:int,2:string}>>
     */
    public static function planItem(array $it, bool $first, ?array $s = null, array $pick = []): array
    {
        $s ??= self::settings();
        self::$lateWho = !$first && ($pick['status'] ?? '') !== 'new';
        $len = self::itemMinutes($it, $first, $pick);
        if (!$s['enabled'] || !self::accepts($it, $first) || $len === null) {
            return [];
        }
        if (!$first && self::isFlow($it)) {
            return self::planFlow($it, $len, self::flowPick($pick), $s);
        }
        $k = $first ? 'first' : 'repeat';
        $now = now_in_clinic();
        $last = $first ? (new DateTimeImmutable($now['date']))->modify('+' . self::FIRST_VISIT_MONTHS . ' months')->format('Y-m-d') : '9999-12-31';
        $byDate = [];
        foreach ($s['slots'] as $line) {
            $w = OnlineCs::parseWindow($line);
            if ($w && $w['date'] >= $now['date'] && $w['date'] <= $last) {
                $byDate[$w['date']][] = [$w['start'], $w['end']];
            }
        }
        // 機器を使う段か：再診の施術と、部位・本数で時間が決まる初診（説明に続けて照射）だけ。初診の診察だけ（タイトニングなど）は機器もその置き場所も関係ない（点検 12/7）
        $mach = !$first || (self::variable($it) && empty($it['firstFixed'])) || !empty($it['firstMachine']) ? (string) ($it['machine'] ?? '') : '';
        // 初診で機器を使うメニューの最初の説明の時間（機器を使わない。院長 12/10：ルビーフラクショナル/トーニングの初めての方は説明から）
        $machOff = $first && !empty($it['firstMachine']) ? self::EXPLAIN_MINUTES : 0;
        // モニターの方は、施術の直前に4番（だめなら1番・3番）でネオボ撮影（＋麻酔クリーム）15分（日曜メニュー。タトゥー・アートメイクは顔でないので取らない）
        $monitor = self::isMonitor($first, $pick) && self::face($it);
        // 麻酔クリームを希望したら、塗って40〜60分後に施術（ルビーフラクショナル。院長 12/8）
        $creamPre = !empty($it['creamWait']) && ($pick['cream'] ?? '') === 'yes' && ($it['creamMenuId'] ?? '') !== '';
        $neoboLen = self::neoboLen($it);
        $four = $monitor || $creamPre ? self::fourLanes($it['anesLaneIds'] ?? []) : [];
        $neobo = $monitor ? self::photoMenu($it) : '';
        $out = [];
        $co2 = $mach === self::CO2;
        foreach (self::mergeWindows($byDate) as $date => $windows) {
            $machineBusy = self::machineBusyOf($date, $mach, $s);
            // 針脱毛：看護師が1人の日は、3時間の枠の前後30分に別の針脱毛を入れない（院長 12/12）
            if ($mach === ClinicRules::NEEDLE) {
                $machineBusy = self::needleRest($date, $machineBusy, $len);
            }
            $picoBusy = $co2 ? self::machineBusyOf($date, self::PICO, $s) : [];
            $found = [];
            $forced = [];
            $freeAt = array_column($machineBusy, 1);
            // 置き場所でレーンが決まっている機器（レーザー脱毛は1番、針脱毛はなるべく3番）は、そのレーンの予約のうち
            // 1番・3番どちらでもよいものを相手のレーンへ入れ替えれば入る時刻も（入れ替えない時刻を優先。院長 11/28）
            $fbOf = [];
            $fb = false;
            $modes = [];
            // 入れ替えなしで入るレーンを先に、入れ替えはそのあと（空いているレーンがあるのに人の予約を動かさない。点検 12/7）
            $onLanes = self::lanesOn($date, $it[$k . 'LaneIds'], $mach, (string) ($it['name'] ?? ''));
            // 1番・3番どちらでもよい予約は、同じ時刻のまま反対のレーンへ動かして入れてよい（院長 12/10：機器の置き場所で決まるのは1番のジェントルマックスプロだけ。
            // ピーリング・針脱毛・ハイフ・ヴェル・スタンプなどはどちらでもよい。長い枠を取れるように）。以前は置き場所の決まった機器のときだけ（11/28）
            $swapOk = !$monitor && array_intersect($onLanes, array_keys(ClinicRules::SWAP_LANES)) !== [];
            $bed2Busy = $co2 ? $machineBusy : [];
            $baseBusy = $machineBusy;
            foreach ($onLanes as $l) {
                $modes[] = [$l, false];
            }
            foreach ($swapOk ? $onLanes : [] as $l) {
                $modes[] = [$l, true];
            }
            foreach ($modes as [$lane, $swap]) {
                $swaps = $swap ? self::swappable($date, $lane) : [];
                if ($swap && $swaps === []) {
                    continue;
                }
                $laneBusyNow = self::laneBusy($date, $lane);
                // 1番でのほくろ除去は1番ベッドの炭酸ガス（別の機器）の空きで見る（院長 12/8）
                $machineBusy = $co2 ? self::machineBusyOf($date, ClinicRules::machineAt($mach, (string) ($it['name'] ?? ''), $lane), $s) : $baseBusy;
                $freeAt = array_column($machineBusy, 1);
                if ($swap) {
                    // 入れ替えられる予約の時間を外す
                    foreach ($swaps as [, $sa, $sb]) {
                        $i = array_search([$sa, $sb], $laneBusyNow, true);
                        if ($i !== false) {
                            unset($laneBusyNow[$i]);
                        }
                    }
                    $laneBusyNow = array_values($laneBusyNow);
                }
                foreach (self::gaps(self::laneWin($windows, $lane, $date), $laneBusyNow) as [$gs, $ge, $ws, $we]) {
                    if ($ge - $gs < $len) {
                        continue;
                    }
                    $starts = $ge < $we || (self::$weekday && $gs > $ws) ? [$gs, $ge - $len] : [$gs];
                    // 水曜・祝日：前づめでなくてよい。くっつく時刻に加えて、受付の始まりから20分ごとの時刻も（院長 12/8）
                    $starts = [...$starts, ...self::gridStarts($gs, $ge, $ws, $len)];
                    if ($monitor || $creamPre) {
                        // 受付の始まりに麻酔・撮影をしたあとの施術は、キリのよい時刻（00・30分）に（院長 12/10）
                        $t0 = $ws + ($monitor ? $neoboLen : 0) + ($creamPre ? self::CREAM_SLOT + min(self::WAITS) : 0);
                        $starts[] = max($gs, $creamPre ? (int) (ceil($t0 / 30) * 30) : $t0); // 待ちのない撮影だけなら続けて施術
                        // 施術を先にキリよく（院長 12/10）：日曜も、後ろに予約がある空きの途中は毎時ちょうど。来院は待ち時間の幅で合わせる
                        if (!self::$weekday && $ge < $we) {
                            $starts = [...$starts, ...self::gridStarts($gs, $ge, $ws, $len, true)];
                        }
                    }
                    // 同じ機器をほかのレーンで使っている間は入れないので、その機器が空いたすぐ後も候補に（院長 11/21：ピコはタトゥー・シミ取り・トーニングで共用）。
                    // 初診で機器を使うメニュー（ルビーフラクショナル/トーニング）は最初の10分が説明で機器を使わないので、機器が空く10分前から（院長 12/10）
                    foreach ($machineBusy as [, $be]) {
                        if ($be - $machOff >= $gs && $be - $machOff + $len <= $ge) {
                            $starts[] = $be - $machOff;
                        }
                    }
                    foreach (self::withSnapped($starts) as $start) {
                        // 来院の分にそろえて前へずらした時刻が、空きの始まり（前の予約）より前に出たものは入れない（点検 12/11：院内で重ねた予約のあとで重なっていた）
                        if ($start < $gs || $start + $len > $ge || self::overlaps($machineBusy, $start + $machOff, $start + $len)) {
                            continue;
                        }
                        // 炭酸ガス（ほくろ）：2番ベッドでピコを使っている時は3番へ（医師の枠をメインに）
                        $extra = $co2 ? self::co2Fits($lane, $start, $start + $len, $picoBusy, self::laneBusy($date, self::BED2_LANE), $it, $bed2Busy) : [];
                        if ($extra === null) {
                            continue;
                        }
                        $arrive = $start;
                        $segs = $extra !== [] ? [[$lane, $it[$k . 'MenuId'], $start, $start + $len, '施術'], ...$extra] : null;
                        if ($monitor || $creamPre) {
                            // 施術の前の枠（写真撮影 → 麻酔クリーム → 40〜60分待つ）を、4番（だめなら1番・3番）の空きで逆算する
                            $pre = null;
                            foreach (self::preLaneTries($four, $it['anesLaneIds'] ?? []) as $ti => $tryLanes) {
                            $fb = $ti > 0;
                            $bestSc = null;
                            $lw = $creamPre ? self::lastWait($start, $len, self::origEnd($windows, $we), self::CREAM_SLOT + ($monitor ? $neoboLen : 0)) : null;
                            foreach ($creamPre ? ($lw !== null ? [...self::WAITS, $lw] : self::WAITS) : [0] as $wait) {
                                $c0 = $start - $wait - ($creamPre ? self::CREAM_SLOT : 0);
                                $arr = $c0 - ($monitor ? $neoboLen : 0);
                                if (!self::okArrive($arr)) {
                                    continue;
                                }
                                $nl = $monitor ? self::freeLane($date, $windows, $tryLanes, $arr, $c0) : null;
                                $cl = $creamPre ? self::freeLane($date, $windows, $tryLanes, $c0, $c0 + self::CREAM_SLOT) : null;
                                if (($monitor && $nl === null) || ($creamPre && $cl === null)) {
                                    continue;
                                }
                                // 待ち時間のうち、来院の時刻がいちばんキリのよいもの（院長 12/10）
                                $sc = self::preScore($date, (string) ($nl ?? $cl), $arr, $c0 + ($creamPre ? self::CREAM_SLOT : 0), $wait, $windows) + ($wait === $lw ? 1000 : 0);
                                if ($bestSc !== null && $sc <= $bestSc) {
                                    continue;
                                }
                                $bestSc = $sc;
                                $pre = [$arr, array_values(array_filter([
                                    $monitor ? [$nl, $neobo, $arr, $c0, $neoboLen === self::NEOBO_SLOT ? 'ネオボ撮影（＋麻酔クリーム）' : '写真撮影'] : null,
                                    $creamPre ? [$cl, $it['creamMenuId'], $c0, $c0 + self::CREAM_SLOT, '麻酔クリーム'] : null,
                                ]))];
                            }
                            if ($pre !== null) {
                                break;
                            }
                            }
                            if ($pre === null) {
                                continue;
                            }
                            $arrive = $pre[0];
                            $segs = [...$pre[1], [$lane, $it[$k . 'MenuId'], $start, $start + $len, '施術'], ...$extra];
                        }
                        if ($date === $now['date'] && $arrive <= $now['minutes']) {
                            continue;
                        }
                        $moves = $swap ? array_values(array_filter($swaps, fn($m) => $m[1] < $start + $len && $start < $m[2])) : [];
                        if ($swap && $moves === []) {
                            continue;
                        }
                        $fbOf[count($found)] = ($monitor || $creamPre) && $fb;
                        $found[] = $swap ? [self::hm($arrive), $start, $lane, $segs, $moves] : ($segs === null ? [self::hm($arrive), $start, $lane] : [self::hm($arrive), $start, $lane, $segs]);
                        // 機器が空いたすぐ後の時刻は、隙間が残っても出す（院長 11/28）
                        if (in_array($start + $machOff, $freeAt, true)) {
                            $forced[] = $arrive;
                        }
                    }
                }
            }
            $found = self::dropFallback($found, $fbOf);
            // 優先するレーンが決まっている機器（針脱毛：なるべく3番）は、同じ来院の時刻なら先のレーン・入れ替えのないほうだけ残す
            if (ClinicRules::isLaneRestricted($mach)) {
                $seen = [];
                $found = array_values(array_filter($found, function ($c) use (&$seen) {
                    if (isset($seen[$c[0]])) {
                        return false;
                    }
                    return $seen[$c[0]] = true;
                }));
            }
            $found = self::tidy($date, $windows, $found, fn($c) => isset($c[3]) ? array_map(fn($g) => [$g[0], $g[2], $g[3], $g[4] ?? ''], $c[3]) : [[$c[2], $c[1], $c[1] + $len]], $forced);
            if ($found) {
                $out[$date] = $found;
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * 麻酔つきの注入の枠。日付 => [[来院の時刻, 来院の分, 施術のレーン, [[レーン, メニュー, 開始分, 終了分, 何の枠], ...]], ...]。
     * 施術の枠はほかと同じく、施術のレーンの空きの最初か、後ろに予約がある空きの最後にそろえ、麻酔・撮影の枠はそこから逆算する
     */
    private static function planFlow(array $it, int $treat, array $fp, array $s): array
    {
        [$status, $anes] = $fp;
        $monitor = $status === 'monitor' && self::face($it);
        $cream = $anes === 'cream';
        // 施術の前の枠：[長さ, メニュー, 名前]、施術までの待ちの候補
        $pre = $monitor ? [self::NEOBO_SLOT, $it['neoboMenuId'], 'ネオボ撮影＋頬麻酔'] : ($cream ? [self::CREAM_SLOT, $it['creamMenuId'], '麻酔クリーム'] : null);
        $waits = $pre === null ? [] : ($cream ? self::WAITS : [0]);
        $doctorLane = $it['doctorLaneId'] !== '' ? $it['doctorLaneId'] : ($it['firstLaneIds'][0] ?? '');
        $doctor = $status === 'new' && $doctorLane !== '' && ($it['doctorMenuId'] ?? '') !== '';
        $now = now_in_clinic();
        $byDate = [];
        foreach ($s['slots'] as $line) {
            $w = OnlineCs::parseWindow($line);
            if ($w && $w['date'] >= $now['date']) {
                $byDate[$w['date']][] = [$w['start'], $w['end']];
            }
        }
        $machine = self::machineMenus((string) ($it['machine'] ?? ''), $s);
        $four = self::fourLanes($it['anesLaneIds'] ?? []);
        $out = [];
        foreach (self::mergeWindows($byDate) as $date => $windows) {
            $busy = fn(string $lane) => self::laneBusy($date, $lane);
            $machineBusy = self::machineBusyOf($date, (string) ($it['machine'] ?? ''), $s);
            $doctorBusy = $doctor ? $busy($doctorLane) : [];
            $co2 = ($it['machine'] ?? '') === self::CO2;
            $picoBusy = $co2 ? self::machineBusyOf($date, self::PICO, $s) : [];
            $found = [];
            $bed2Busy = $co2 ? $machineBusy : [];
            $baseBusy = $machineBusy;
            $fbOf = [];
            $fb = false;
            // 1番・3番どちらでもよい予約を反対のレーンへ動かせば入る時刻も（動かさない時刻を先に。院長 12/10：ヴェル・スタンプなども）
            $flowLanes = ClinicRules::lanes($it['repeatLaneIds'], (string) ($it['machine'] ?? ''), (string) ($it['name'] ?? ''));
            $flowModes = array_map(fn($l) => [$l, false], $flowLanes);
            foreach (array_intersect($flowLanes, array_keys(ClinicRules::SWAP_LANES)) as $l) {
                $flowModes[] = [$l, true];
            }
            foreach ($flowModes as [$lane, $swap]) {
                $swaps = $swap ? self::swappable($date, $lane) : [];
                if ($swap && $swaps === []) {
                    continue;
                }
                $laneNow = $busy($lane);
                foreach ($swaps as [, $sa, $sb]) {
                    $i = array_search([$sa, $sb], $laneNow, true);
                    if ($i !== false) {
                        unset($laneNow[$i]);
                    }
                }
                $laneNow = array_values($laneNow);
                $machineBusy = $co2 ? self::machineBusyOf($date, ClinicRules::machineAt(self::CO2, (string) ($it['name'] ?? ''), $lane), $s) : $baseBusy;
                foreach (self::gaps(self::laneWin($windows, $lane, $date), $laneNow) as [$gs, $ge, $ws, $we]) {
                    if ($ge - $gs < $treat) {
                        continue;
                    }
                    // 空きの最初・最後に加えて、麻酔・撮影が受付の始まりより前になってしまうときは、受付の始まりに麻酔をして待ったあとの時刻
                    $starts = $ge < $we || (self::$weekday && $gs > $ws) ? [$gs, $ge - $treat] : [$gs];
                    $starts = [...$starts, ...self::gridStarts($gs, $ge, $ws, $treat)];
                    if ($pre !== null) {
                        // 受付の始まりに麻酔・撮影をしたあとの施術は、キリのよい時刻（00・30分）に（院長 12/10）
                        $t0 = $ws + $pre[0] + min($waits);
                        $starts[] = max($gs, max($waits) > 0 ? (int) (ceil($t0 / 30) * 30) : $t0); // 待ちのない撮影だけなら続けて施術
                        // 施術を先にキリよく（院長 12/10）：日曜も、後ろに予約がある空きの途中は毎時ちょうど。来院は待ち時間の幅で合わせる
                        if (!self::$weekday && $ge < $we) {
                            $starts = [...$starts, ...self::gridStarts($gs, $ge, $ws, $treat, true)];
                        }
                    }
                    foreach (self::withSnapped($starts) as $start) {
                        $end = $start + $treat;
                        if ($start < $gs || $end > $ge) {
                            continue;
                        }
                        if (self::overlaps($machineBusy, $start, $end)) {
                            continue;
                        }
                        // 炭酸ガス：2番ベッドでピコを使っている時は3番へ（医師の枠をメインに足す。診察もその中）
                        $extra = $co2 ? self::co2Fits($lane, $start, $end, $picoBusy, $busy(self::BED2_LANE), $it, $bed2Busy) : [];
                        if ($extra === null) {
                            continue;
                        }
                        $moved = $extra !== [];
                        // 施術そのものがメイン（医師）なら、診察はその施術の中（別に医師の枠は取らない。点検 12/7：取ると同じレーンに重なって送れなかった）
                        $exam = $doctor && !$moved && $doctorLane !== $lane;
                        if ($exam && self::overlaps($doctorBusy, $start, $start + self::DOCTOR_SLOT)) {
                            continue;
                        }
                        $segs = [[$lane, $it['repeatMenuId'], $start, $end, '施術'], ...$extra];
                        if ($exam) {
                            $segs[] = [$doctorLane, $it['doctorMenuId'], $start, $start + self::DOCTOR_SLOT, '医師の診察（施術の最初に重ねる）'];
                        }
                        $arrive = $start;
                        if ($pre !== null) {
                            $ok = false;
                            $fb = false;
                            foreach (self::preLaneTries($four, $it['anesLaneIds'] ?? []) as $ti => $tryLanes) {
                                $fb = $ti > 0;
                                // 待ち時間（40〜60分）のうち、来院の時刻がいちばんキリのよいもの（院長 12/10）
                                $best = null;
                                $lw = max($waits) > 0 ? self::lastWait($start, $treat, self::origEnd($windows, $we), $pre[0]) : null;
                                foreach ($lw !== null ? [...$waits, $lw] : $waits as $wait) {
                                    $a0 = $start - $wait - $pre[0];
                                    if (!self::okArrive($a0)) {
                                        continue;
                                    }
                                    $al = self::freeLane($date, $windows, $tryLanes, $a0, $a0 + $pre[0]);
                                    if ($al === null) {
                                        continue;
                                    }
                                    $sc = self::preScore($date, $al, $a0, $a0 + $pre[0], $wait, $windows) + ($wait === $lw ? 1000 : 0);
                                    if ($best === null || $sc > $best[0]) {
                                        $best = [$sc, $al, $a0];
                                    }
                                }
                                if ($best !== null) {
                                    [, $al, $a0] = $best;
                                    $segs[] = [$al, $pre[1], $a0, $a0 + $pre[0], $pre[2]];
                                    $arrive = $a0;
                                    $ok = true;
                                    break;
                                }
                            }
                            if (!$ok) {
                                continue;
                            }
                        }
                        if ($date === $now['date'] && $arrive <= $now['minutes']) {
                            continue;
                        }
                        $fbOf[count($found)] = $pre !== null && $fb;
                        $moves = $swap ? array_values(array_filter($swaps, fn($m) => $m[1] < $end && $start < $m[2])) : [];
                        if ($swap && $moves === []) {
                            continue;
                        }
                        $found[] = $swap ? [self::hm($arrive), $arrive, $lane, $segs, $moves] : [self::hm($arrive), $arrive, $lane, $segs];
                    }
                }
            }
            $found = self::dropFallback($found, $fbOf);
            $found = self::tidy($date, $windows, $found, fn($c) => array_map(fn($g) => [$g[0], $g[2], $g[3], $g[4] ?? ''], $c[3]));
            if ($found) {
                $out[$date] = $found;
            }
        }
        ksort($out);
        return $out;
    }

    /** 日曜メニューの所要時間の文（「約15分」）。選び方が足りなければ空 */
    public static function itemDurationText(array $it, bool $first, array $pick = []): string
    {
        $m = self::itemMinutes($it, $first, $pick);
        if ($m !== null && !$first && self::isFlow($it)) {
            [$status, $anes] = self::flowPick($pick);
            if ($status === 'monitor' && self::face($it)) {
                return $anes === 'cream' ? "撮影・麻酔のあと約45分お待ちいただき施術（施術は約{$m}分）" : '約' . ($m + self::NEOBO_SLOT) . '分（ネオボ撮影' . self::NEOBO_SLOT . "分・施術{$m}分）";
            }
            return $anes === 'cream' ? "麻酔クリームのあと約45分お待ちいただき施術（施術は約{$m}分）" : "約{$m}分";
        }
        if ($m !== null && self::isMonitor($first, $pick) && self::face($it)) {
            return '約' . ($m + self::NEOBO_SLOT) . '分（ネオボ撮影' . self::NEOBO_SLOT . "分・施術{$m}分）";
        }
        return $m === null ? '' : "約{$m}分";
    }

    /** 本人の LINE（ID トークン）が公式アカウントを友だち追加しているか。true／false、確かめられなければ null */
    public static function friendOf(string $idToken): ?bool
    {
        $s = self::settings();
        if ($idToken === '' || $s['liffId'] === '') {
            return null;
        }
        try {
            $uid = LineLink::verifyIdToken($idToken, explode('-', $s['liffId'], 2)[0]);
        } catch (StoreError) {
            return null;
        }
        return Reminder::isFriend($uid);
    }

    /**
     * 予約を受け付ける。うまくいけば ['ok'=>true, 'date', 'time', 'end', 'mailed']。
     * 入力の誤りは ['ok'=>false, 'error'=>'invalid', 'fields'=>[...]]、枠が埋まっていれば 'slot_taken'
     */
    public static function book(array $in, string $ip, ?int $nowMs = null): array
    {
        self::$made = [];
        self::$madeUid = null;
        $r = self::bookInner($in, $ip, $nowMs);
        // 予約の内容と本人の LINE を残す（あとで本人が予約ページで日時の変更・取り消しをするため。院長 11/29）
        if (($r['ok'] ?? false) && self::$made !== []) {
            $id = 'sb-' . bin2hex(random_bytes(8));
            Db::i()->put('sundayBooking', $id, [
                'id' => $id, 'sub' => self::$madeUid, 'ids' => self::$made, 'status' => 'booked',
                'input' => array_diff_key($in, ['idToken' => 1, 'website' => 1]),
                'date' => (string) $r['date'], 'time' => (string) $r['time'], 'createdAt' => $nowMs ?? (int) floor(microtime(true) * 1000),
            ]);
            $r['bookingId'] = $id;
        }
        return $r;
    }

    private static function bookInner(array $in, string $ip, ?int $nowMs = null): array
    {
        $nowMs ??= (int) floor(microtime(true) * 1000);
        $s = self::settings();
        if (!self::open($s)) {
            return ['ok' => false, 'error' => 'closed'];
        }
        if (trim((string) ($in['website'] ?? '')) !== '') {
            return ['ok' => true, 'date' => (string) ($in['date'] ?? ''), 'time' => (string) ($in['time'] ?? ''), 'end' => '', 'mailed' => false];
        }
        $str = fn(string $k, int $max) => mb_substr(js_trim(normalize_width((string) ($in[$k] ?? ''))), 0, $max);
        $f = [
            'name' => $str('name', 60),
            'kana' => $str('kana', 60),
            'birthDate' => $str('birthDate', 10),
            'phone' => $str('phone', 20),
            'email' => $str('email', 200),
            'lineName' => $str('lineName', 60),
            'part' => $str('part', 60),
            'notes' => $str('notes', 400),
            'date' => $str('date', 10),
            'time' => $str('time', 5),
        ];
        // ご相談に保険診療の内容・保険適用の可能性・子連れの質問があれば、確定の連絡に案内を足し、予約メモに印を残す（院長 11/28）
        // その他のご希望の内容（その他の直下の欄。院長 12/8）：1つの施術なら wish、いくつかなら施術ごとの wish
        $wishes = [mb_substr(js_trim(normalize_width((string) ($in['wish'] ?? ''))), 0, 400), ...array_map(fn($e) => mb_substr(js_trim(normalize_width((string) ($e['wish'] ?? ''))), 0, 400), is_array($in['entries'] ?? null) ? array_filter($in['entries'], 'is_array') : [])];
        $f['wish'] = implode('／', array_filter($wishes, fn($w) => $w !== ''));
        // ゼオスキンのカウンセリング（オンラインショップからの方用・ご来院）（院長 12/11）：受診区分の3つ目。注文番号・ご相談内容・共同利用の同意
        $zo = ($in['clinicVisit'] ?? '') === 'counseling';
        $zoOrder = $zo ? mb_substr(js_trim(normalize_width((string) ($in['orderNo'] ?? ''))), 0, 40) : '';
        $zoNotes = $zo ? mb_substr(js_trim(normalize_width((string) ($in['counselingNotes'] ?? ''))), 0, 1000) : '';
        $f['zoCounsel'] = $zo;
        $f['guard'] = InsuranceGuard::check($f['notes'] . "\n" . $f['part'] . "\n" . $f['wish'] . "\n" . $zoNotes);
        // その他（自由記載）に保険診療の内容・保険適用の可能性（盛り上がったほくろなど）が書かれていたら予約しない（院長 12/8）
        $freeIds = array_column(array_filter($s['items'], fn($x) => !empty($x['freeText'])), 'id');
        $kinds = [(string) ($in['item'] ?? ''), ...array_map(fn($e) => str_starts_with((string) ($e['kind'] ?? ''), 'm:') ? substr((string) $e['kind'], 2) : '', is_array($in['entries'] ?? null) ? array_filter($in['entries'], 'is_array') : [])];
        if (array_intersect($kinds, $freeIds) !== [] && array_intersect($f['guard'], self::GUARD_STOP) !== []) {
            return ['ok' => false, 'error' => 'insurance'];
        }
        // 日曜メニュー（タトゥー以外）を選んだとき
        $item = is_string($in['item'] ?? null) && $in['item'] !== '' ? self::item($in['item'], $s) : null;
        if (is_string($in['item'] ?? null) && $in['item'] !== '' && $item === null) {
            return ['ok' => false, 'error' => 'invalid', 'fields' => ['kind']];
        }
        // ゼオスキンのカウンセリングは、カウンセリングのメニューだけ（1つ）
        if ($zo && ($item === null || $item['id'] !== self::ZO_ITEM || is_array($in['entries'] ?? null))) {
            return ['ok' => false, 'error' => 'invalid', 'fields' => ['kind']];
        }
        // 希望施術が複数・当日施術なし（相談のみ）があるときは、施術ごとの一覧（entries）で送ってくる（院長 11/20）
        $multi = is_array($in['entries'] ?? null) && array_is_list($in['entries']);
        if ($item === null && !$multi && !self::ready($s)) {
            return ['ok' => false, 'error' => 'closed'];
        }
        $kind = $multi ? 'multi' : ($item !== null ? 'menu' : (in_array($in['kind'] ?? '', ['tattoo', 'artmake'], true) ? $in['kind'] : ''));
        if (in_array($kind, ['tattoo', 'artmake'], true) && !self::kindOn($kind, $s)) {
            return ['ok' => false, 'error' => 'closed'];
        }
        $visit = in_array($in['visit'] ?? '', ['first', 'repeat'], true) ? $in['visit'] : '';
        // 当院の美容皮膚科の初診・再診（水曜・祝日の LINE 予約申請フォームと同じ問い。院長 11/19）。予約ページはこれを送る。
        // 初診 → 初めての時間。再診は今回の治療内容で：この治療は初めて → 初めての時間、継続・モニター → 再診の時間。
        // 麻酔つきの注入は、再診なら再診（今回の治療内容は麻酔・診察の枠の決め方に使う）
        $clinicLines = [];
        $badClinic = [];
        if (array_key_exists('clinicVisit', $in)) {
            $cv = in_array($in['clinicVisit'], ['initial', 'returning', 'counseling'], true) ? $in['clinicVisit'] : '';
            $st = array_key_exists((string) ($in['status'] ?? ''), self::STATUSES) ? (string) $in['status'] : '';
            $yn = fn(string $k) => in_array($in[$k] ?? '', ['有', '無'], true) ? (string) $in[$k] : '';
            if ($cv === '') {
                $badClinic[] = 'clinicVisit';
                $visit = '';
            } elseif ($cv === 'counseling') {
                $visit = 'first';
                if (($in['jointUseConsent'] ?? '') !== 'agreed') {
                    $badClinic[] = 'jointUseConsent';
                }
                $clinicLines = [
                    'ゼオスキンのカウンセリング（オンラインショップからの方用・ご来院）：カウンセリング料 ' . number_format(self::ZO_FEE) . '円（税込。当日施術の方は無料）',
                    $zoOrder !== '' ? 'シミクレールの注文番号：' . $zoOrder : null,
                    $zoNotes !== '' ? 'ご相談内容：' . $zoNotes : null,
                    '共同利用の同意：あり（' . OnlineCs::CONSENT_VERSION . '）',
                ];
            } elseif ($cv === 'initial') {
                $visit = 'first';
                if ($yn('insuranceHistory') === '' || $yn('sameDayTreatment') === '') {
                    $badClinic[] = 'initialInfo';
                }
                $ref = mb_substr(js_trim(normalize_width((string) ($in['referrer'] ?? ''))), 0, 60);
                $clinicLines = ['当院の美容皮膚科：初診（保険通院歴：' . $yn('insuranceHistory') . '、当日施術の希望：' . $yn('sameDayTreatment') . '）', $ref !== '' ? '紹介者：' . $ref : null];
            } elseif ($multi) {
                // 希望施術が複数：今回の治療内容は施術ごと（entriesOf で確かめ、予約メモは施術ごと）
                $clinicLines = ['当院の美容皮膚科：再診'];
            } else {
                if ($st === '') {
                    $badClinic[] = 'status';
                }
                $visit = ($item !== null && self::isFlow($item)) || $st !== 'new' ? 'repeat' : 'first';
                $clinicLines = ['当院の美容皮膚科：再診（今回の治療内容：' . (self::STATUSES[$st] ?? '') . '）'];
            }
        }
        if ($item !== null && $visit !== '' && !self::accepts($item, $visit === 'first')) {
            $visit = '';
        }
        $f['clinicLines'] = array_values(array_filter($clinicLines));
        // 当院の美容皮膚科が初診の方には、確定の連絡と予約後の画面で問診票の記入をお願いする（院長 11/19）
        $f['clinicInitial'] = ($in['clinicVisit'] ?? '') === 'initial';
        $f['clinicReturning'] = ($in['clinicVisit'] ?? '') === 'returning';
        $color = in_array($in['color'] ?? '', ['black', 'color'], true) ? $in['color'] : '';
        $anesthesia = $item === null && ($in['anesthesia'] ?? '') === 'yes';
        $area = $item === null ? self::areaOf($in['rects'] ?? null) : null;
        $bad = [];
        if ($kind === '') $bad[] = 'kind';
        if ($visit === '' && $badClinic === [] && !$multi) $bad[] = 'visit';
        array_push($bad, ...$badClinic);
        if ($item === null && $area === null && !$multi) $bad[] = 'area';
        // お名前は姓と名の間にスペースを入れたフルネーム、フリガナはカタカナのフルネーム（院長 12/24：姓だけ・フリガナに漢字の名だけ、の誤入力を防ぐ）。
        // 前の予約の内容のまま日時だけ変えるときは、前の書き方のままでよい
        if (self::$change === null) {
            $f['name'] = self::fullNameOf($f['name']);
            $f['kana'] = self::fullKanaOf($f['kana']);
        }
        if ($f['name'] === '') $bad[] = 'name';
        if ($f['kana'] === '') $bad[] = 'kana';
        if (!is_date_string($f['birthDate']) || $f['birthDate'] >= now_in_clinic()['date'] || $f['birthDate'] < '1900-01-01') $bad[] = 'birthDate';
        if (!preg_match('/^0\d{9,10}$/', digits_only($f['phone']))) $bad[] = 'phone';
        // 性別（院長 12/11：すべての予約で聞く。デジカルの新規患者登録に要る）。日時の変更（元の予約の内容）では問わない
        $f['sex'] = in_array($in['patientSex'] ?? '', ['female', 'male'], true) ? (string) $in['patientSex'] : '';
        if ($f['sex'] === '' && self::$change === null) $bad[] = 'patientSex';
        // LINE の中で開いたときは、確定の連絡を LINE に送る（メールは任意）。ID トークンで本人の LINE を確かめる
        $uid = null;
        $idToken = (string) ($in['idToken'] ?? '');
        if (self::$change !== null) {
            // 予約の変更：本人の LINE は呼ぶ側で確かめ済み
            $uid = self::$change['sub'];
        } elseif ($idToken !== '' && $s['liffId'] !== '') {
            try {
                $uid = LineLink::verifyIdToken($idToken, explode('-', $s['liffId'], 2)[0]);
            } catch (StoreError) {
                return ['ok' => false, 'error' => 'line_auth'];
            }
        }
        // LINE で開く設定のときは、LINE で開いて公式アカウントを友だち追加した方だけ（確定の連絡・予約の変更を LINE で行うため。院長 11/20）
        if ($s['liffId'] !== '' && $uid === null) {
            return ['ok' => false, 'error' => 'line_required'];
        }
        if ($uid !== null && Reminder::isFriend($uid) === false) {
            return ['ok' => false, 'error' => 'friend_required'];
        }
        // メールアドレスは LINE で開いたときも必須（院長 11/20。LINE が届かないときの確定の連絡）
        if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL)) $bad[] = 'email';
        // その他（自由記載）は「日付未定」でも申請できる（院長 12/11）。日時なしでご相談の申請にする
        $f['undecided'] = !empty($in['dateUndecided']) && array_intersect($kinds, $freeIds) !== [];
        if ($f['undecided']) {
            $f['date'] = '';
            $f['time'] = '';
        } elseif (!is_date_string($f['date']) || !preg_match('/^\d{2}:\d{2}$/', $f['time'])) $bad[] = 'slot';
        // ご来院前のお願い〜キャンセル・日程変更の料金規定を読んで了承した（予約ページのチェック。院長 11/20）
        if (empty($in['agree'])) $bad[] = 'agree';
        if ($bad) {
            return ['ok' => false, 'error' => 'invalid', 'fields' => $bad];
        }
        self::$madeUid = $uid;
        // 予約の変更は回数の制限に数えない（本人の LINE で確かめ済み）。試験用の LINE（clinic.rateExemptLines）も数えない（院長 12/11：試験太郎）
        $exempt = $uid !== null && in_array($uid, (array) (Store::clinic()['rateExemptLines'] ?? []), true);
        $ok = self::$change !== null || $exempt || rate_take([
            ['tattooRate', hash('sha256', 'ip:' . $ip), [[3_600_000, 5], [86_400_000, 20]]],
            ['tattooRate', hash('sha256', 'tel:' . digits_only($f['phone'])), [[86_400_000, 3]]],
            ['tattooRate', '*', [[3_600_000, 60]]],
        ], $nowMs);
        if (!$ok) {
            return ['ok' => false, 'error' => 'rate_limited'];
        }
        if ($multi) {
            try {
                $entries = self::entriesOf($in['entries'], (string) ($in['clinicVisit'] ?? ''), (string) ($in['status'] ?? ''), $s);
            } catch (StoreError $e) {
                return ['ok' => false, 'error' => 'invalid', 'fields' => [$e->getMessage()]];
            }
            // その他はご希望の内容が必須（院長 12/8）
            if ($f['wish'] === '' && array_filter($entries, fn($e) => !empty($e['item']['freeText'])) !== []) {
                return ['ok' => false, 'error' => 'invalid', 'fields' => ['wish']];
            }
            // その他は、予約を取らずにご相談の申請として受ける（院長 12/8：一番確実な方法）。
            // 日曜メニュー限定日を選んだときも同じ（12/11：ページを1本にしたので、日曜の日に当日施術なしで予約が入っていた）
            if (array_filter($entries, fn($e) => !empty($e['item']['freeText'])) !== []) {
                return self::requestOther($in, $f, $uid);
            }
            return self::bookChain($entries, $f, $s, $uid);
        }
        if ($item !== null && !empty($item['freeText']) && $f['wish'] === '') {
            return ['ok' => false, 'error' => 'invalid', 'fields' => ['wish']];
        }
        if ($item !== null && !empty($item['freeText'])) {
            return self::requestOther($in, $f, $uid);
        }
        if ($item !== null) {
            $pick = ['group' => $in['group'] ?? null, 'parts' => is_array($in['parts'] ?? null) ? $in['parts'] : [], 'count' => $in['count'] ?? null, 'status' => $in['status'] ?? null, 'anesthesia' => $in['anesthesiaType'] ?? null,
                'sex' => $in['sex'] ?? null, 'needleAnes' => $in['needleAnes'] ?? null, 'cream' => $in['cream'] ?? null,
                'countVio' => $in['countVio'] ?? null, 'countOther' => $in['countOther'] ?? null];
            // 針脱毛は VIO・VIO以外の本数の合計で時間を決める
            if (!empty($item['needle'])) {
                $pick['count'] = array_sum(self::needleCounts($pick));
            }
            if (self::itemMinutes($item, $visit === 'first', $pick) === null) {
                return ['ok' => false, 'error' => 'invalid', 'fields' => self::isFlow($item) ? ['flow'] : [($item['countPerMinute'] ?? 0) > 0 ? 'count' : 'parts']];
            }
            // 針脱毛は性別・部位・麻酔も（料金の概算のため）
            if (!empty($item['needle']) && (!isset(self::NEEDLE_SEX[(string) ($pick['sex'] ?? '')], self::YES_NO[(string) ($pick['needleAnes'] ?? '')]))) {
                return ['ok' => false, 'error' => 'invalid', 'fields' => ['needle']];
            }
            // レーザー脱毛は麻酔クリームの有無も
            if (!empty($item['creamAsk']) && !isset(self::YES_NO[(string) ($pick['cream'] ?? '')])) {
                return ['ok' => false, 'error' => 'invalid', 'fields' => ['cream']];
            }
            // イソトレチノインは体重と最後の採血の時期（院長 12/8）。初めての方だけ（再診では聞かない。院長 12/9）
            if (!empty($item['askIso']) && $visit === 'first') {
                $iso = self::isoPick($in);
                if ($iso === null) {
                    return ['ok' => false, 'error' => 'invalid', 'fields' => ['iso']];
                }
                $pick['iso'] = $iso;
            }
            return self::bookItem($item, $visit === 'first', $f, $s, $uid, $pick);
        }
        $treat = self::treatMinutes($area);
        $first = $visit === 'first';
        $monitor = self::isMonitor($first, ['status' => $in['status'] ?? null]);
        $result = Db::i()->transaction(function () use ($f, $s, $kind, $first, $color, $anesthesia, $area, $treat, $uid, $monitor) {
            // 送る直前にもう一度、その時刻が選べるか確かめる（書き込みの鍵を持ったまま）
            $pick = null;
            $planAll = self::probe(self::plan($treat, $first, $s));
            foreach ($planAll[$f['date']] ?? [] as $c) {
                if ($c[0] === $f['time']) {
                    $pick = $c;
                }
            }
            if (!$pick) {
                return ['ok' => false, 'error' => 'slot_taken'];
            }
            [, $start, $nurse] = $pick;
            try {
                $pat = Store::bookingEnsurePatient(['name' => $f['name'], 'kana' => $f['kana'], 'birthDate' => $f['birthDate'], 'phone' => $f['phone'], 'email' => $f['email'], 'sex' => $f['sex']], self::ACTOR);
            } catch (StoreError $e) {
                return ['ok' => false, 'error' => 'contact_us'];
            }
            $x = self::EXPLAIN_MINUTES;
            $memo = implode("\n", array_filter([
                ($kind === 'artmake' ? 'アートメイク除去' : 'タトゥー除去') . self::webTag() . ($first ? '初診' : ($monitor ? 'モニター' : '再診')),
                ...$f['clinicLines'],
                ($f['part'] !== '' ? '部位：' . $f['part'] . '／' : '') . '面積：' . self::num($area) . 'cm²（照射' . $treat . '分）',
                $kind === 'tattoo' && $color !== '' ? '色：' . ($color === 'black' ? '黒のみ' : 'カラーあり') : null,
                '料金の目安：' . number_format(self::price($area)) . '円（税込・麻酔代別）',
                '局所麻酔注射：' . ($anesthesia ? '希望あり' : '希望なし'),
                $first ? ($nurse ? "初診説明：{$x}分（説明のレーン）" : "初診説明：{$x}分（この予約の最初）") : null,
                $f['email'] !== '' ? 'メール：' . $f['email'] : null,
                $uid !== null ? '確定の連絡：LINE（予約ページを LINE で開いて予約）' : null,
                $f['lineName'] !== '' ? 'LINEの表示名：' . $f['lineName'] : null,
                ($f['wish'] ?? '') !== '' ? 'ご希望の内容（その他）：' . $f['wish'] : null,
                    $f['notes'] !== '' ? 'ご相談：' . $f['notes'] : null,
                    self::guardMemo($f),
            ]));
            $patientId = $pat['patient']['id'];
            $mainStart = $nurse ? $start : $start - ($first ? $x : 0);
            $r = self::created([
                'patientId' => $patientId,
                'laneId' => $s['laneId'],
                'menuIds' => [$s['menuId']],
                'startAt' => to_iso($f['date'], $mainStart),
                'endAt' => to_iso($f['date'], $start + $treat),
                'memo' => $memo,
                'lineUserId' => $uid,
            ], self::ACTOR);
            if ($nurse) {
                self::created([
                    'patientId' => $patientId,
                    'laneId' => $s['explainLaneId'],
                    'menuIds' => $s['explainMenuId'] !== '' ? [$s['explainMenuId']] : [$s['menuId']],
                    'startAt' => to_iso($f['date'], $start - $x),
                    'endAt' => to_iso($f['date'], $start),
                    'memo' => "タトゥー除去の初診説明" . self::webTag() . "\n照射はこのあと" . self::hm($start) . 'から（' . $treat . '分）',
                    'lineUserId' => $uid,
                ], self::ACTOR);
            }
            if ($uid !== null) {
                Store::bookingLinkLine($patientId, $uid, 'LINE紐付け（タトゥー除去の予約を LINE で）', self::ACTOR, (string) ($f['phone'] ?? ''));
            }
            return ['ok' => true, 'end' => self::hm($start + $treat), 'id' => $r['id'], 'patientId' => $patientId];
        });
        if (!$result['ok']) {
            return $result;
        }
        $f += ['kind' => $kind, 'visit' => $visit, 'area' => $area, 'anesthesia' => $anesthesia, 'end' => $result['end']];
        $f['askQuestionnaire'] = self::askQuestionnaire($f, (string) $result['patientId']);
        // 確定の連絡：LINE で開いた人は LINE へ（送れなければメールがあればメール）。それ以外はメール
        [$lined, $sent] = self::sendConfirm($uid, $f, self::mailSubject($kind));
        return ['ok' => true, 'date' => $f['date'], 'time' => $f['time'], 'end' => $result['end'], 'duration' => self::durationText($treat, $first), 'lined' => $lined, 'mailed' => $sent, 'questionnaire' => $f['askQuestionnaire'] ? self::questionnaireUrl($uid !== null ? 'line' : 'mail') : '', 'chatText' => self::bookedChat($f)];
    }

    /** 日曜メニューの予約（入力は book で確かめ済み） */
    private static function bookItem(array $it, bool $first, array $f, array $s, ?string $uid, array $pick = []): array
    {
        $k = $first ? 'first' : 'repeat';
        $len = (int) self::itemMinutes($it, $first, $pick);
        $what = self::pickText($it, $pick);
        $result = Db::i()->transaction(function () use ($it, $first, $f, $s, $uid, $k, $len, $pick, $what) {
            // 送る直前にもう一度、その時刻が選べるか確かめる（書き込みの鍵を持ったまま）
            $slot = null;
            $planAll = self::probe(self::planItem($it, $first, $s, $pick));
            foreach ($planAll[$f['date']] ?? [] as $c) {
                if ($c[0] === $f['time']) {
                    $slot = $c;
                }
            }
            if (!$slot) {
                return ['ok' => false, 'error' => 'slot_taken'];
            }
            [, $start, $lane] = $slot;
            $segs = $slot[3] ?? null;
            try {
                $pat = Store::bookingEnsurePatient(['name' => $f['name'], 'kana' => $f['kana'], 'birthDate' => $f['birthDate'], 'phone' => $f['phone'], 'email' => $f['email'], 'sex' => $f['sex'] !== '' ? $f['sex'] : self::sexOfPick($it, $pick)], self::ACTOR);
            } catch (StoreError $e) {
                return ['ok' => false, 'error' => 'contact_us'];
            }
            // 1番・3番どちらでもよい予約を、同じ時刻のまま相手のレーンへ入れ替えて場所を空ける（院長 11/28）。
            // 失敗したら全部元に戻す（例外のまま抜ける。点検 12/7）
            foreach ($slot[4] ?? [] as [$mid, , , $mver, $mto]) {
                Store::bookingUpdate($mid, ['laneId' => $mto, 'version' => $mver], ['id' => 'web-tattoo', 'name' => '日曜Web予約（1番・3番の入れ替え）']);
            }
            $memo = implode("\n", array_filter([
                $it['name'] . self::webTag() . ($first ? '初診' : '再診') . "（{$len}分）",
                ...($f['clinicLines'] ?? []),
                $what !== '' ? (($it['countPerMinute'] ?? 0) > 0 ? '本数：' : self::pickLabel($it) . '：') . $what : null,
                ...self::needleLines($it, $pick, $first),
                ...self::creamLines($it, $pick),
                ...self::isoLines($it, $pick),
                $first && self::variable($it) && empty($it['firstFixed']) && (int) $it['firstMinutes'] > 0 ? "初診の説明：{$it['firstMinutes']}分（この予約の最初）" : null,
                $f['part'] !== '' ? '部位（患者の記入）：' . $f['part'] : null,
                $f['email'] !== '' ? 'メール：' . $f['email'] : null,
                $uid !== null ? '確定の連絡：LINE（予約ページを LINE で開いて予約）' : null,
                $f['lineName'] !== '' ? 'LINEの表示名：' . $f['lineName'] : null,
                ($f['wish'] ?? '') !== '' ? 'ご希望の内容（その他）：' . $f['wish'] : null,
                    $f['notes'] !== '' ? 'ご相談：' . $f['notes'] : null,
                    self::guardMemo($f),
            ]));
            $patientId = $pat['patient']['id'];
            // 麻酔つきの注入：麻酔・撮影・医師の診察・施術の枠をそれぞれ予約に（予約申請と同じく、モニターは必ず「モニター」と書く）
            if ($segs !== null) {
                $head = $it['name'] . self::webTag() . (($pick['status'] ?? '') === 'monitor' ? 'モニター' : '再診') . "\n" . $what;
                $r = null;
                usort($segs, fn($x, $y) => $x[2] <=> $y[2]);
                $treatEnd = $start;
                foreach ($segs as [$sl, $sm, $ss, $se, $role]) {
                    $made = self::created([
                        'patientId' => $patientId,
                        'laneId' => $sl,
                        'menuIds' => [$sm],
                        'startAt' => to_iso($f['date'], $ss),
                        'endAt' => to_iso($f['date'], $se),
                        'memo' => implode("\n", array_filter([
                            "{$head}\n{$role}（" . self::hm($ss) . '〜' . self::hm($se) . '）',
                            ...($f['clinicLines'] ?? []),
                            $f['part'] !== '' ? '部位：' . $f['part'] : null,
                            $f['email'] !== '' ? 'メール：' . $f['email'] : null,
                            $uid !== null ? '確定の連絡：LINE（予約ページを LINE で開いて予約）' : null,
                            ($f['wish'] ?? '') !== '' ? 'ご希望の内容（その他）：' . $f['wish'] : null,
                    $f['notes'] !== '' ? 'ご相談：' . $f['notes'] : null,
                    self::guardMemo($f),
                        ])),
                        'lineUserId' => $uid,
                    ], self::ACTOR);
                    $r ??= $made;
                    if ($role === '施術') {
                        $treatEnd = $se;
                    }
                }
                if ($uid !== null) {
                    Store::bookingLinkLine($patientId, $uid, 'LINE紐付け（日曜の予約を LINE で）', self::ACTOR, (string) ($f['phone'] ?? ''));
                }
                return ['ok' => true, 'end' => self::hm($treatEnd), 'id' => $r['id'], 'patientId' => $patientId];
            }
            $r = self::created([
                'patientId' => $patientId,
                'laneId' => $lane,
                // 時間が変わるメニューの初診は、説明と施術を続けて取るので、再診（施術）のメニューも付ける（機器の重なりを見分けるため）
                'menuIds' => array_values(array_unique(array_filter([$it[$k . 'MenuId'], $first && self::variable($it) && empty($it['firstFixed']) ? $it['repeatMenuId'] : '']))),
                'startAt' => to_iso($f['date'], $start),
                'endAt' => to_iso($f['date'], $start + $len),
                'memo' => $memo,
                'lineUserId' => $uid,
            ], self::ACTOR);
            if ($uid !== null) {
                Store::bookingLinkLine($patientId, $uid, 'LINE紐付け（日曜の予約を LINE で）', self::ACTOR, (string) ($f['phone'] ?? ''));
            }
            return ['ok' => true, 'end' => self::hm($start + $len), 'id' => $r['id'], 'patientId' => $patientId];
        });
        if (!$result['ok']) {
            return $result;
        }
        $f += ['kind' => 'menu', 'item' => $it, 'visit' => $first ? 'first' : 'repeat', 'end' => $result['end'], 'pick' => $pick];
        $f['askQuestionnaire'] = self::askQuestionnaire($f, (string) $result['patientId']);
        [$lined, $sent] = self::sendConfirm($uid, $f, self::mailSubject('menu', $it['name']));
        return ['ok' => true, 'date' => $f['date'], 'time' => $f['time'], 'end' => $result['end'], 'duration' => self::itemDurationText($it, $first, $pick), 'lined' => $lined, 'mailed' => $sent, 'questionnaire' => $f['askQuestionnaire'] ? self::questionnaireUrl($uid !== null ? 'line' : 'mail') : '', 'chatText' => self::bookedChat($f)];
    }

    // ---- 複数の施術・当日施術なし（相談のみ）：続けて取る（院長 11/20） ----

    /** 施術と施術の間に置いてよい待ち（分。混んでいて続けて取れないとき。20分まで：院長 11/20） */
    private const CHAIN_WAITS = [0, 5, 10, 15, 20];
    /** 当日施術なし（相談のみ）の枠（分）。相談がいくつあっても1つ */
    public const CONSULT_MINUTES = 15;
    public const CONSULT_NOTICE = '当日施術希望がなく診察のみの方はカウンセリング料がかかります。また混雑状況により最大15分の枠となりますのでご了承ください。';

    /** 脱毛のメニューか（相談は看護師レーン） */
    private static function isHair(array $it): bool
    {
        return in_array($it['id'] ?? '', ['laserhair', 'needlehair'], true) || ($it['category'] ?? '') === '脱毛';
    }

    /** レーザーのメニューか（同じ日のピーリングはレーザーの後） */
    private static function isLaser(?array $it, string $kind): bool
    {
        if ($it === null) {
            return in_array($kind, ['tattoo', 'artmake'], true);
        }
        return in_array($it['category'] ?? '', ['除去・美白・レーザー', '除去・レーザー'], true) || in_array($it['id'] ?? '', ['laserhair', 'tightening', 'darktoning'], true);
    }

    /**
     * 予約ページの「希望施術」の一覧をそろえる。各行：kind（"m:<id>"・tattoo・artmake）、sameDay（有・無）、選んだ内容。
     * 初診・再診（clinicVisit）と今回の治療内容（status）から、施術ごとに初診の時間か再診の時間かを決める。
     * 誤りは StoreError（invalid、項目名つき）
     * @return list<array{kind:string,item:?array,first:bool,sameDay:bool,pick:array,area:?float,label:string}>
     */
    public static function entriesOf(array $raw, string $clinicVisit, string $status, array $s): array
    {
        if ($raw === [] || count($raw) > 6) {
            throw new StoreError('invalid', 'entries');
        }
        $out = [];
        foreach (array_values($raw) as $e) {
            if (!is_array($e)) {
                throw new StoreError('invalid', 'entries');
            }
            $kind = (string) ($e['kind'] ?? '');
            $item = str_starts_with($kind, 'm:') ? self::item(substr($kind, 2), $s) : null;
            if ($item === null && !in_array($kind, ['tattoo', 'artmake'], true)) {
                throw new StoreError('invalid', 'kind');
            }
            // その日の形（日曜・水祝）でオフのメニューは、当日施術なしのご相談でも受けない（院長 12/11：設定のスイッチで決める。
            // ご相談のみだとオン・オフを確かめずに、日曜オフのその他が日曜に入っていた）
            if ($item !== null && ($item['enabled'] ?? true) === false) {
                throw new StoreError('invalid', 'kind');
            }
            if ($item === null && !self::kindOn($kind, $s)) {
                throw new StoreError('invalid', 'kind');
            }
            $sameDay = (string) ($e['sameDay'] ?? '');
            if (!in_array($sameDay, ['有', '無'], true)) {
                throw new StoreError('invalid', 'sameDay');
            }
            // 今回の治療内容は施術ごと（院長 11/20）。再診で当日施術ありなら必須
            $st = (string) ($e['status'] ?? $status);
            if ($clinicVisit === 'returning' && $sameDay === '有' && !isset(self::STATUSES[$st])) {
                throw new StoreError('invalid', 'status');
            }
            if (!in_array($clinicVisit, ['initial', 'returning'], true)) {
                throw new StoreError('invalid', 'clinicVisit');
            }
            $first = $clinicVisit === 'initial' || ($clinicVisit === 'returning' && !($item !== null && self::isFlow($item)) && $st === 'new');
            $pick = [
                'group' => $e['group'] ?? null, 'parts' => is_array($e['parts'] ?? null) ? $e['parts'] : [], 'count' => $e['count'] ?? null,
                'status' => $clinicVisit === 'returning' ? $st : '', 'anesthesia' => $e['anesthesiaType'] ?? null, 'sex' => $e['sex'] ?? null, 'needleAnes' => $e['needleAnes'] ?? null,
                'cream' => $e['cream'] ?? null, 'countVio' => $e['countVio'] ?? null, 'countOther' => $e['countOther'] ?? null,
            ];
            $area = null;
            $label = $item['name'] ?? ($kind === 'artmake' ? 'アートメイク除去' : 'タトゥー除去');
            if ($sameDay === '有') {
                if ($item !== null) {
                    if (!self::accepts($item, $first)) {
                        throw new StoreError('invalid', 'visit');
                    }
                    if (!empty($item['needle'])) {
                        $pick['count'] = array_sum(self::needleCounts($pick));
                    }
                    if (self::itemMinutes($item, $first, $pick) === null) {
                        throw new StoreError('invalid', self::isFlow($item) ? 'flow' : (($item['countPerMinute'] ?? 0) > 0 ? 'count' : 'parts'));
                    }
                    if (!empty($item['needle']) && !isset(self::NEEDLE_SEX[(string) ($pick['sex'] ?? '')], self::YES_NO[(string) ($pick['needleAnes'] ?? '')])) {
                        throw new StoreError('invalid', 'needle');
                    }
                    if (!empty($item['creamAsk']) && !isset(self::YES_NO[(string) ($pick['cream'] ?? '')])) {
                        throw new StoreError('invalid', 'cream');
                    }
                } else {
                    $area = self::areaOf($e['rects'] ?? null);
                    if ($area === null) {
                        throw new StoreError('invalid', 'area');
                    }
                    $pick['anesthesia'] = ($e['anesthesia'] ?? '') === 'yes';
                    $pick['color'] = in_array($e['color'] ?? '', ['black', 'color'], true) ? $e['color'] : '';
                }
            }
            $pick['part'] = mb_substr(js_trim(normalize_width((string) ($e['part'] ?? ''))), 0, 60);
            // イソトレチノインは、当日施術の希望によらず体重と最後の採血の時期（院長 12/8）
            if ($item !== null && !empty($item['askIso']) && $first) {
                $iso = self::isoPick($e);
                if ($iso === null) {
                    throw new StoreError('invalid', 'iso');
                }
                $pick['iso'] = $iso;
            }
            $out[] = ['kind' => $kind, 'item' => $item, 'first' => $first, 'sameDay' => $sameDay === '有', 'pick' => $pick, 'area' => $area, 'label' => $label];
        }
        return $out;
    }

    /**
     * 希望施術の一覧から、続けて取る仕事（job）を作る。相談のみ（当日施術なし）はまとめて15分を最初に1つ（脱毛の相談があれば看護師レーン、なければ医師レーン）。
     * 施術は選んだ順。ただし同じ日のピーリングはレーザーの後（院長 11/20）。
     * job：['label', 'entry', 'steps' => [[lanes, menuIds, len, role, machine, waits（次の段までの待ちの候補）, with（同時に重ねる [lane, menu, len, role]）], ...]]
     */
    public static function jobsOf(array $entries, array $s): array
    {
        [$lanes, $menus] = Store::laneAndMenuIds();
        $menuOk = fn(string $id) => in_array($id, $menus, true) ? $id : self::MEMO;
        $jobs = [];
        $consult = array_values(array_filter($entries, fn($e) => !$e['sameDay']));
        // 当日施術の希望が1つでもあれば、相談のみの枠は別に取らず、その施術の間に話を聞く（予約のメモにだけ書く。院長 11/20）
        $consultNote = $consult !== [] && count($consult) < count($entries) ? 'ほかにご相談（当日施術なし。施術の間に伺う）：' . implode('・', array_column($consult, 'label')) : '';
        if ($consult !== [] && $consultNote === '') {
            $hair = array_values(array_filter($consult, fn($e) => $e['item'] !== null && self::isHair($e['item'])));
            $initial = (bool) array_filter($consult, fn($e) => $e['first']);
            $doctor = self::M;
            $jobs[] = ['label' => 'ご相談のみ（当日施術なし）：' . implode('・', array_column($consult, 'label')), 'entry' => null, 'consult' => true, 'steps' => [[
                'lanes' => $hair !== [] ? array_values(array_intersect(self::N, $lanes)) : [$doctor],
                'menus' => [$hair !== [] && ($hair[0]['item']['firstMenuId'] ?? '') !== '' ? $hair[0]['item']['firstMenuId'] : $menuOk($initial ? self::CONSULT : self::MEMO)],
                'len' => self::CONSULT_MINUTES, 'role' => 'ご相談（当日施術なし）', 'machine' => '', 'waits' => [0], 'with' => null,
            ]]];
        }
        $treat = array_values(array_filter($entries, fn($e) => $e['sameDay']));
        // ピーリングはレーザーの後へ（ほかは選んだ順）
        $lastLaser = -1;
        foreach ($treat as $i => $e) {
            if (self::isLaser($e['item'], $e['kind'])) {
                $lastLaser = $i;
            }
        }
        $peel = fn($e) => $e['item'] !== null && ($e['item']['category'] ?? '') === 'ピーリング';
        $order = [];
        foreach ($treat as $i => $e) {
            if (!($peel($e) && $i < $lastLaser)) {
                $order[] = $e;
            }
            if ($i === $lastLaser) {
                foreach ($treat as $j => $p) {
                    if ($j < $lastLaser && $peel($p)) {
                        $order[] = $p;
                    }
                }
            }
        }
        $four = self::fourLanes();
        $neobo = self::neoboMenu();
        foreach ($order as $e) {
            $it = $e['item'];
            $first = $e['first'];
            $steps = [];
            if ($it === null) {
                // タトゥー・アートメイク除去：照射は照射のレーン。初診は説明10分（説明のレーン、なければ照射のレーンに続けて）
                $len = self::treatMinutes((float) $e['area']);
                $menu = [$s['menuId']];
                if ($first && $s['explainLaneId'] !== '') {
                    $steps[] = ['lanes' => [$s['explainLaneId'], $s['laneId']], 'menus' => [$s['explainMenuId'] !== '' ? $s['explainMenuId'] : $s['menuId']], 'len' => self::EXPLAIN_MINUTES, 'role' => '初診説明', 'machine' => '', 'waits' => [0], 'with' => null];
                    $steps[] = ['lanes' => [$s['laneId']], 'menus' => $menu, 'len' => $len, 'role' => '照射', 'machine' => $s['machine'], 'waits' => [0], 'with' => null];
                } else {
                    // 説明も照射のレーンで：説明はレーザーを使わないので機器は照射の間だけ（院長 11/28）
                    if ($first) {
                        $steps[] = ['lanes' => [$s['laneId']], 'menus' => $menu, 'len' => self::EXPLAIN_MINUTES, 'role' => '初診説明', 'machine' => '', 'waits' => [0], 'with' => null];
                    }
                    $steps[] = ['lanes' => [$s['laneId']], 'menus' => $menu, 'len' => $len, 'role' => '照射', 'machine' => $s['machine'], 'waits' => [0], 'with' => null];
                }
            } elseif (!$first && self::isFlow($it)) {
                // 麻酔つきの注入：麻酔・撮影 → 待ち → 施術（この治療が初めてなら施術の最初に医師の診察を重ねる）
                [$status, $anes] = self::flowPick($e['pick']) ?? ['continue', 'none'];
                $len = (int) self::itemMinutes($it, false, $e['pick']);
                $monitor = $status === 'monitor' && self::face($it);
                $cream = $anes === 'cream';
                if ($monitor || $cream) {
                    $steps[] = ['lanes' => self::fourLanes($it['anesLaneIds'] ?? []), 'menus' => [$monitor ? $it['neoboMenuId'] : $it['creamMenuId']], 'len' => $monitor ? self::NEOBO_SLOT : self::CREAM_SLOT, 'role' => $monitor ? 'ネオボ撮影＋頬麻酔' : '麻酔クリーム', 'machine' => '', 'waits' => $cream ? self::WAITS : [0], 'with' => null];
                }
                $doctorLane = $it['doctorLaneId'] !== '' ? $it['doctorLaneId'] : ($it['firstLaneIds'][0] ?? '');
                $with = $status === 'new' && $doctorLane !== '' && ($it['doctorMenuId'] ?? '') !== '' ? [$doctorLane, $it['doctorMenuId'], self::DOCTOR_SLOT, '医師の診察（施術の最初に重ねる）'] : null;
                $steps[] = ['lanes' => $it['repeatLaneIds'], 'menus' => [$it['repeatMenuId']], 'len' => $len, 'role' => '施術', 'machine' => (string) ($it['machine'] ?? ''), 'waits' => [0], 'with' => $with];
            } else {
                $k = $first ? 'first' : 'repeat';
                $len = (int) self::itemMinutes($it, $first, $e['pick']);
                $creamPre = !empty($it['creamWait']) && ($e['pick']['cream'] ?? '') === 'yes' && ($it['creamMenuId'] ?? '') !== '';
                $anesFour = self::fourLanes($it['anesLaneIds'] ?? []);
                if (self::isMonitor($first, $e['pick']) && self::face($it)) {
                    $nlen = self::neoboLen($it);
                    $steps[] = ['lanes' => $anesFour, 'menus' => [self::photoMenu($it) ?: $neobo], 'len' => $nlen, 'role' => $nlen === self::NEOBO_SLOT ? 'ネオボ撮影（＋麻酔クリーム）' : '写真撮影', 'machine' => '', 'waits' => [0], 'with' => null];
                }
                // 麻酔クリームを希望したら、塗って40〜60分後に施術（ルビーフラクショナル。院長 12/8）
                if ($creamPre) {
                    $steps[] = ['lanes' => $anesFour, 'menus' => [$it['creamMenuId']], 'len' => self::CREAM_SLOT, 'role' => '麻酔クリーム', 'machine' => '', 'waits' => self::WAITS, 'with' => null];
                }
                $uses = $first && self::variable($it) && empty($it['firstFixed']);
                $steps[] = ['lanes' => $it[$k . 'LaneIds'], 'menus' => array_values(array_unique(array_filter([$it[$k . 'MenuId'], $uses ? $it['repeatMenuId'] : '']))), 'len' => $len, 'role' => $first ? '初診' : '施術', 'machine' => !$first || $uses || !empty($it['firstMachine']) ? (string) ($it['machine'] ?? '') : '', 'waits' => [0], 'with' => null,
                    'machOff' => $first && !empty($it['firstMachine']) ? self::EXPLAIN_MINUTES : 0];
            }
            $jobs[] = ['label' => $e['label'], 'entry' => $e, 'consult' => false, 'steps' => $steps, 'note' => $jobs === [] ? $consultNote : ''];
        }
        return $jobs;
    }

    /**
     * 仕事を続けて取れる来院の時刻。日付 => [[来院の時刻, 来院の分, 終わりの分, 枠の一覧 [[lane, menuIds, 開始, 終了, role, job番号], ...]], ...]。
     * 最初の段は、そのレーンの空きの最初か最後（タトゥーと同じ）。仕事と仕事の間は 0〜15分の待ち、段と段の間は段の待ち。
     * レーン・同じ機器の重なりを避け、前後に半端な隙間を作る時刻は除く（tidy）
     */
    public static function planChain(array $jobs, bool $anyFirst, ?array $s = null): array
    {
        $s ??= self::settings();
        self::$lateWho = !$anyFirst && !array_filter($jobs, fn($j) => !empty($j['consult']) || (($j['entry']['pick']['status'] ?? '') === 'new'));
        if ($jobs === [] || !$s['enabled']) {
            return [];
        }
        $now = now_in_clinic();
        $last = $anyFirst ? (new DateTimeImmutable($now['date']))->modify('+' . self::FIRST_VISIT_MONTHS . ' months')->format('Y-m-d') : '9999-12-31';
        $byDate = [];
        foreach ($s['slots'] as $line) {
            $w = OnlineCs::parseWindow($line);
            if ($w && $w['date'] >= $now['date'] && $w['date'] <= $last) {
                $byDate[$w['date']][] = [$w['start'], $w['end']];
            }
        }
        $out = [];
        foreach (self::mergeWindows($byDate) as $date => $windows) {
            $busy = [];
            $laneBusy = function (string $l) use (&$busy, $date) {
                return $busy[$l] ??= self::laneBusy($date, $l);
            };
            $mBusy = [];
            $machineBusy = function (string $m) use (&$mBusy, $date, $s) {
                return $mBusy[$m] ??= self::machineBusyOf($date, $m, $s);
            };
            $inWindow = function (int $a, int $b, string $lane = '') use ($windows, $date): bool {
                foreach (self::laneWin($windows, $lane, $date) as [$ws, $we]) {
                    if ($a >= $ws && $b <= $we) {
                        return true;
                    }
                }
                return false;
            };
            // 置いた枠と、そのレーン・機器が空いているか
            // 置けなければ false、置ければ true。1番・3番どちらでもよい予約を反対のレーンへ動かせば置けるとき（$allowMove）は、動かす予約の一覧（院長 12/10：複数メニューでも）
            $free = function (string $lane, string $machine, int $a, int $b, array $placed, int $machOff = 0, bool $allowMove = false) use ($laneBusy, $machineBusy, $inWindow, $date): bool|array {
                if (!$inWindow($a, $b, $lane)) {
                    return false;
                }
                // この候補ですでに反対のレーンへ動かした予約は、元のレーンでは空いている
                $lb = $laneBusy($lane);
                foreach ($placed as $g) {
                    if (($g[4] ?? '') === '__move' && ($g[8] ?? '') === $lane) {
                        $i = array_search([$g[2], $g[3]], $lb, true);
                        if ($i !== false) {
                            unset($lb[$i]);
                        }
                    }
                }
                $hits = array_values(array_filter($lb, fn($x) => $x[0] < $b && $a < $x[1]));
                $moves = [];
                if ($hits !== []) {
                    if (!$allowMove || !isset(ClinicRules::SWAP_LANES[$lane])) {
                        return false;
                    }
                    $sw = self::swappable($date, $lane);
                    foreach ($hits as $hit) {
                        $m = null;
                        foreach ($sw as $x) {
                            if ($x[1] === $hit[0] && $x[2] === $hit[1]) {
                                $m = $x;
                            }
                        }
                        if ($m === null) {
                            return false;
                        }
                        foreach ($placed as $g) {
                            if ($g[0] === $m[4] && $g[2] < $m[2] && $m[1] < $g[3]) {
                                return false;
                            }
                        }
                        $moves[] = $m;
                    }
                }
                if ($machine !== '' && self::overlaps($machine === ClinicRules::NEEDLE ? self::needleRest($date, $machineBusy($machine), $b - $a) : $machineBusy($machine), $a + $machOff, $b)) {
                    return false;
                }
                foreach ($placed as $g) {
                    if ($g[2] < $b && $a < $g[3] && ($g[0] === $lane || ($machine !== '' && $g[6] === $machine))) {
                        return false;
                    }
                    // ピコと、メイン（2番ベッド）での炭酸ガスは同じ時刻に入れない
                    if ($g[2] < $b && $a < $g[3] && $machine === self::PICO && $g[6] === self::CO2 && $g[0] === self::BED2_LANE) {
                        return false;
                    }
                }
                return $moves !== [] ? $moves : true;
            };
            // 仕事 $j の段 $k を $start から置く。置けたら全部の枠、置けなければ null
            $place = function (int $j, int $k, int $start, array $placed) use (&$place, $jobs, $free, $date, $windows, $machineBusy, $laneBusy): ?array {
                if ($j >= count($jobs)) {
                    return $placed;
                }
                $st = $jobs[$j]['steps'][$k];
                $end = $start + $st['len'];
                $iname = (string) ($jobs[$j]['entry']['item']['name'] ?? '');
                // 動かさずに置けるレーンを先に、そのあと1番・3番の予約を反対へ動かして置く（院長 12/10）
                foreach ([false, true] as $allowMove) foreach (self::lanesOn($date, $st['lanes'], $st['machine'], $iname) as $lane) {
                    // 1番でのほくろ除去は1番ベッドの炭酸ガス（院長 12/8）
                    $mAt = ClinicRules::machineAt($st['machine'], $iname, $lane);
                    $fr = $free($lane, $mAt, $start, $end, $placed, (int) ($st['machOff'] ?? 0), $allowMove);
                    if ($fr === false || ($allowMove && $fr === true)) {
                        continue;
                    }
                    $moveSegs = is_array($fr) ? array_map(fn($m) => [$m[4], [], $m[1], $m[2], '__move', -1, '', $m[0], $lane, $m[3]], $fr) : [];
                    $extra = [];
                    if ($st['machine'] === self::CO2) {
                        // ピコを使っている時間（予約済み＋この予約で置いたもの）
                        $picoBusy = [...$machineBusy(self::PICO), ...array_map(fn($g) => [$g[2], $g[3]], array_filter($placed, fn($g) => $g[6] === self::PICO))];
                        $mainBusy = [...$laneBusy(self::BED2_LANE), ...array_map(fn($g) => [$g[2], $g[3]], array_filter($placed, fn($g) => $g[0] === self::BED2_LANE))];
                        $bed2Busy = [...$machineBusy(self::CO2), ...array_map(fn($g) => [$g[2], $g[3]], array_filter($placed, fn($g) => $g[6] === self::CO2))];
                        $extra = self::co2Fits($lane, $start, $end, $picoBusy, $mainBusy, $jobs[$j]['entry']['item'] ?? [], $bed2Busy);
                        if ($extra === null) {
                            continue;
                        }
                    }
                    $segs = [...$placed, [$lane, $st['menus'], $start, $end, $st['role'], $j, $mAt], ...array_map(fn($x) => [$x[0], [$x[1]], $x[2], $x[3], $x[4], $j, ''], $extra), ...$moveSegs];
                    // 医師の診察を重ねる段：施術がそのレーン（メイン）なら診察は施術の中（点検 12/7）
                    if ($st['with'] !== null && $extra === [] && $st['with'][0] !== $lane) {
                        [$wl, $wm, $wlen, $wrole] = $st['with'];
                        if (!$free($wl, '', $start, $start + $wlen, $segs)) {
                            continue;
                        }
                        $segs[] = [$wl, [$wm], $start, $start + $wlen, $wrole, $j, ''];
                    }
                    $lastStep = $k + 1 >= count($jobs[$j]['steps']);
                    $waitsHere = $lastStep ? self::CHAIN_WAITS : $st['waits'];
                    $rank = null;
                    // 麻酔・撮影のあとの待ち（院長 12/10：施術の始まり・終わりを先にキリよく）：次の施術が前後の予約にくっつく＞毎時ちょうど＞30分＞待ちが短い
                    if (!$lastStep && count($waitsHere) > 1 && in_array($st['role'], self::PRE_ROLES, true)) {
                        $nx = $jobs[$j]['steps'][$k + 1];
                        $edges = [];
                        foreach ($nx['lanes'] as $nl) {
                            foreach (self::laneBusy($date, $nl) as [$bs, $be]) {
                                $edges[$be] = true;
                                $edges[$bs - $nx['len']] = true;
                            }
                            // 受付の終わり（医師レーンは延長の終わり）にぴったり終わる時刻も、くっつく時刻
                            foreach (self::laneWin($windows, $nl, $date) as [$ws0, $we0]) {
                                $edges[$we0 - $nx['len']] = true;
                            }
                        }
                        $rank = fn(int $t) => isset($edges[$t]) ? 0 : ($t % 60 === 0 ? 1 : ($t % 30 === 0 ? 2 : 3));
                        usort($waitsHere, fn($x, $y) => ($rank($end + $x) <=> $rank($end + $y)) ?: ($x <=> $y));
                    }
                    // 一日の最後（受付の終わりの1時間前に麻酔を始める）：待ちをつめて受付の終わりにぴったり終わる形を先に（院長 12/10：複数メニューでも）
                    $lastW = [];
                    $close = $windows !== [] ? max(array_column($windows, 1)) : 0;
                    if (!$lastStep && $j === 0 && $k === 0 && max($waitsHere) > 0 && in_array($st['role'], self::PRE_ROLES, true) && $start === $close - 60) {
                        $lastW = [20, 25, 30, 35];
                        if ($rank !== null) {
                            usort($lastW, fn($x, $y) => ($rank($end + $x) <=> $rank($end + $y)) ?: ($y <=> $x));
                        }
                    }
                    foreach ([...$lastW, ...$waitsHere] as $i => $wait) {
                        $r = $lastStep ? $place($j + 1, 0, $end + $wait, $segs) : $place($j, $k + 1, $end + $wait, $segs);
                        if ($r !== null && ($i >= count($lastW) || max(array_column($r, 3)) >= $close)) {
                            return $r;
                        }
                    }
                }
                return null;
            };
            $first = $jobs[0]['steps'][0];
            $starts = [];
            $forced = [];
            // 最初の施術で機器を使う段が、機器が空いたすぐ後に始まる来院の時刻（説明などの前の段の分だけ前）。隙間が残っても出す（院長 11/28）
            $pre = 0;
            foreach ($jobs[0]['steps'] as $st0) {
                if ($st0['machine'] !== '') {
                    foreach ($machineBusy($st0['machine']) as [, $be]) {
                        $starts[] = $be - $pre;
                        $forced[] = $be - $pre;
                    }
                    break;
                }
                $pre += $st0['len'];
            }
            foreach ($first['lanes'] as $lane) {
                foreach (self::gaps(self::laneWin($windows, $lane, $date), $laneBusy($lane)) as [$gs, $ge, $ws, $we]) {
                    $starts[] = $gs;
                    if (($ge < $we || (self::$weekday && $gs > $ws)) && $ge - $first['len'] >= $gs) {
                        $starts[] = $ge - $first['len'];
                    }
                    // 水曜・祝日：20分ごとの時刻も（最初の段の始まり＝来院の時刻）
                    foreach (self::gridStarts($gs, $ge, $ws, $first['len']) as $g) {
                        $starts[] = $g;
                    }

                }
            }
            // 麻酔クリーム・撮影から始まるときは、来院してよい分だけ（4番の空きの中の 00・10・15・20・30・40・45・50 分。院長 12/10）
            $preFirst = in_array($first['role'], self::PRE_ROLES, true);
            if ($preFirst) {
                foreach ($first['lanes'] as $lane) {
                    foreach (self::gaps(self::laneWin($windows, $lane, $date), $laneBusy($lane)) as [$gs, $ge]) {
                        for ($t = self::snapArrive($gs, true); $t + $first['len'] <= $ge; $t = self::snapArrive($t + 1, true)) {
                            $starts[] = $t;
                        }
                    }
                }
                $starts = array_values(array_filter($starts, fn($t) => self::okArrive($t)));
            }
            $anesFirst = $preFirst ? array_values(array_intersect($first['lanes'], $jobs[0]['entry']['item']['anesLaneIds'] ?? [])) : [];
            $found = [];
            $fbOf = [];
            foreach (self::withSnapped($starts) as $t) {
                if ($date === $now['date'] && $t <= $now['minutes']) {
                    continue;
                }
                $segs = $place(0, 0, $t, []);
                if ($segs !== null) {
                    $fbOf[count($found)] = $anesFirst !== [] && !in_array($segs[0][0], $anesFirst, true);
                    // 動かす予約（[id, 開始分, 終了分, version, 動かす先]）は5つめに分ける
                    $real = array_values(array_filter($segs, fn($g) => ($g[4] ?? '') !== '__move'));
                    $mv = array_values(array_map(fn($g) => [$g[7], $g[2], $g[3], $g[9], $g[0]], array_filter($segs, fn($g) => ($g[4] ?? '') === '__move')));
                    $found[] = $mv !== [] ? [self::hm($t), $t, max(array_column($real, 3)), $real, $mv] : [self::hm($t), $t, max(array_column($real, 3)), $real];
                }
            }
            $found = self::dropFallback($found, $fbOf);
            // 施術がまったく同じ候補は、来院が遅い（待ちが短い）ほうだけ（院長 12/10：麻酔の来院は待ちの幅で合わせる）
            $bySig = [];
            foreach ($found as $c) {
                $sig = json_encode(array_values(array_map(fn($g) => [$g[0], $g[2], $g[3]], array_filter($c[3], fn($g) => !in_array($g[4] ?? '', self::PRE_ROLES, true)))));
                if (!isset($bySig[$sig]) || $c[1] > $bySig[$sig][1]) {
                    $bySig[$sig] = $c;
                }
            }
            $found = array_values($bySig);
            $found = self::tidy($date, $windows, $found, fn($c) => array_map(fn($g) => [$g[0], $g[2], $g[3], $g[4] ?? ''], $c[3]), $forced);
            if ($found) {
                $out[$date] = $found;
            }
        }
        ksort($out);
        return $out;
    }

    /** 複数の施術の所要時間の文（「約45分（ご相談15分・ボトックス注射10分…）」） */
    public static function chainDurationText(array $jobs): string
    {
        $parts = [];
        $total = 0;
        foreach ($jobs as $job) {
            $m = array_sum(array_column($job['steps'], 'len'));
            $total += $m;
            $parts[] = ($job['consult'] ? 'ご相談' : $job['label']) . "{$m}分";
        }
        return count($jobs) > 1
            ? '約' . $total . '分〜（' . implode('・', $parts) . '。混雑により施術の間に少しお待ちいただく場合があります）'
            : '約' . $total . '分（' . $parts[0] . '）';
    }

    private static function num(float $a): string
    {
        return rtrim(rtrim(number_format($a, 1, '.', ''), '0'), '.');
    }

    private static function mailSubject(string $kind, string $itemName = ''): string
    {
        return self::forDay(self::mailSubjectRaw($kind, $itemName));
    }

    private static function mailSubjectRaw(string $kind, string $itemName = ''): string
    {
        if ($kind === 'multi') {
            return '【' . Store::publicInfo()['bookingName'] . '】ご予約を承りました'; // 「日曜日の」は付けない（日時は本文に。院長 12/19）
        }
        if ($kind === 'menu') {
            return '【' . Store::publicInfo()['bookingName'] . '】' . $itemName . 'のご予約を承りました';
        }
        $what = $kind === 'artmake' ? 'アートメイク除去' : 'タトゥー除去';
        return '【' . Store::publicInfo()['bookingName'] . '】' . $what . 'のご予約を承りました';
    }

    /**
     * 問診票をお願いするか：当院の初診の方、または再診でも、最後の問診票がご来院日の1年より前の方（問診票の記録がない方も）。
     * 受診区分を送らない呼び出し（タトゥーの従来の形）は出さない（院長 11/21）
     */
    public static function askQuestionnaire(array $f, string $patientId): bool
    {
        // 日時の変更では、もう一度お願いしない
        if (self::$change !== null) {
            return false;
        }
        if (!empty($f['clinicInitial'])) {
            return true;
        }
        if (empty($f['clinicReturning']) || $patientId === '') {
            return false;
        }
        $q = Store::latestQuestionnaireOf($patientId);
        $at = $q === null ? '' : substr(str_replace('/', '-', (string) ($q['submittedAt'] ?? $q['receivedAt'] ?? '')), 0, 10);
        return $at === '' || strcmp($at, add_days((string) $f['date'], -365)) <= 0;
    }

    /** ご相談の内容に合う案内（保険診療・保険適用の可能性・子連れ）を確定の連絡に。なければ空 */
    private static function guardLines(array $f): array
    {
        $t = InsuranceGuard::texts($f['guard'] ?? []);
        return $t === [] ? [] : ['【ご相談の内容について】', ...$t, ''];
    }

    /** 予約メモの印（スタッフ向け） */
    private static function guardMemo(array $f): ?string
    {
        $labels = ['insurance' => '保険診療の内容', 'acne' => '保険のニキビ薬', 'maybe' => '大きな・隆起したほくろ/いぼ（保険の可能性）', 'child' => '子連れ'];
        $g = array_map(fn($k) => $labels[$k] ?? $k, $f['guard'] ?? []);
        return $g === [] ? null : '※ご相談に案内対象の記載あり：' . implode('・', $g) . '（確定の連絡で案内済み）';
    }

    /** 確定の連絡の、変更・取り消しの案内（LINE で開く予約ページからも日時の変更・取り消しができる。院長 11/29） */
    private static function changeLine(string $phone): string
    {
        $url = self::liffUrl();
        return ($url !== '' ? "ご予約の日時の変更・取り消しは、こちらの予約ページからできます（ご予約の時刻まで）。\n{$url}\n内容の変更は" : 'ご予約の変更・キャンセルは、')
            . '当院の LINE' . ($phone !== '' ? "、またはお電話（{$phone}）" : '') . 'でご連絡ください。';
    }

    /** 予約を承ったすぐ後に出す、問診票のお願い（画面・LINE・メール） */
    public const QUESTIONNAIRE_ASK = 'アレルギーや内服など事前問診票をご回答ください。';

    /** 問診票の入口：LINE で予約した方は LINE の中で開く問診票、ほかは Web の問診票 */
    public static function questionnaireUrl(string $channel): string
    {
        $line = LineLink::liffUrl();
        $web = (string) (config()['monshin_url'] ?? '');
        return $channel === 'line' && $line !== '' ? $line : ($web !== '' ? $web : $line);
    }

    public static function mailBody(array $f, string $channel = 'mail'): string
    {
        return self::forDay(self::mailBodyRaw($f, $channel), (string) ($f['date'] ?? ''));
    }

    /**
     * 水曜・祝日の予約の文に直す（院長 12/9）：日曜のご来院の案内（裏の扉など）を外し、「日曜日」の言葉を消す。
     * 仮の祝日（診療日未確定）の予約には、日の移動をお願いする場合があることを添える
     */
    public static function forDay(string $text, string $date = ''): string
    {
        if (!self::$weekday) {
            return $text;
        }
        $text = (string) preg_replace("/【日曜日・限定メニュー日のご来院について】\n(?:[^\n]+\n)*\n?/u", '', $text);
        $text = str_replace(['タトゥー・アートメイク除去は日曜日の診療です。ほかの美容皮膚科の診療日（水曜・祝日）とは異なりますのでご注意ください。', '日曜日のご予約', '（日曜日）', self::webTag()], ['', 'ご予約', '', '（Web予約・水曜祝日）'], $text);
        if ($date !== '' && in_array($date, HomepageDays::tentativeDates(), true)) {
            $text = (string) preg_replace('/^(日時：[^\n]*)$/mu', '$1' . "\n" . self::TENTATIVE_NOTE, $text, 1);
        }
        return (string) preg_replace("/\n{3,}/", "\n\n", $text);
    }

    /**
     * 水曜・祝日のその他：予約は取らず、予約申請の受付箱（Intake）にご相談の申請として入れる。院内で読んで、保険の日へのご案内か予約かを決める（院長 12/8）。
     * 本人には「申請を受け付けました。当院からご連絡します」と送る（デモでは送らない）
     */
    private static function requestOther(array $in, array $f, ?string $uid): array
    {
        $rid = 'R' . gmdate('YmdHis') . strtoupper(bin2hex(random_bytes(4)));
        $initial = ($in['clinicVisit'] ?? '') === 'initial';
        $when = !empty($f['undecided']) || $f['date'] === '' ? '日付未定' : format_date_ja($f['date']) . ' ' . $f['time'];
        $wish = 'その他：' . $f['wish'];
        $text = implode("\n", array_filter([
            '【美容皮膚科・ご相談の申請（Web予約ページ・その他）】',
            '受診区分：' . ($initial ? '初診' : '再診'),
            '希望日時：' . $when,
            'お名前：' . $f['name'] . '（' . $f['kana'] . '）',
            '生年月日：' . $f['birthDate'],
            '電話：' . $f['phone'],
            $f['email'] !== '' ? 'メール：' . $f['email'] : null,
            'ご希望の内容：' . $f['wish'],
            $f['notes'] !== '' ? 'ご相談：' . $f['notes'] : null,
        ]));
        Intake::store([
            'eventId' => 'intake_' . $rid, 'type' => 'reservation_intake', 'receivedAt' => gmdate('c'), 'requestId' => $rid,
            'source' => ['type' => 'user', 'userId' => (string) ($uid ?? '')],
            'message' => ['type' => 'text', 'text' => $text],
            'intake' => [
                'visitType' => $initial ? 'initial' : 'returning', 'preferredDate' => $f['date'], 'timePreference' => '', 'timeNote' => $f['time'] !== '' ? 'ご希望の時刻 ' . $f['time'] . '（Web予約ページ）' : '日付未定（Web予約ページ）',
                'name' => $f['name'], 'kana' => $f['kana'], 'birthDate' => $f['birthDate'], 'phone' => $f['phone'], 'gender' => ['female' => '女性', 'male' => '男性'][$f['sex'] ?? ''] ?? '',
                ($initial ? 'initialTreatment' : 'returningTreatment') => $wish, ($initial ? 'initialNotes' : 'returningNotes') => $f['notes'],
            ],
            'via' => 'weekday-page', 'status' => 'submitted',
        ]);
        $msg = implode("\n", [
            '【その他のご相談の申請】',
            "{$f['name']} 様", '',
            'ご相談の申請を受け付けました。まだご予約は確定していません。',
            '内容を確認のうえ、当院からご連絡いたします。', '',
            'ご希望の日時：' . $when,
            'ご希望の内容：' . $f['wish'], '',
            Store::publicInfo()['bookingName'],
        ]);
        self::$demoMessage = self::$demo ? $msg : '';
        $mail = function () use ($f, $msg): bool {
            if ($f['email'] === '' || self::$demo || !Reminder::mailReady()) {
                return false;
            }
            [$ok] = Reminder::sendText($f['email'], '【' . Store::publicInfo()['bookingName'] . '】ご相談の申請を受け付けました', $msg);
            return (bool) $ok;
        };
        $lined = false;
        $sent = false;
        if ($uid !== null && !self::$demo) {
            // 本人の LINE から院へのメッセージが先に並ぶよう、控えは数秒あと（送れなければメール）
            self::pushAfter($uid, $msg, fn() => $mail());
            $lined = true;
        } else {
            $sent = $mail();
        }
        // 本人の LINE から院へ送る文（チャットの一覧に未読で出て、スタッフが気づく。院長 12/10）
        $chat = implode("\n", ['【その他のご相談の申請】', '希望日時：' . $when, 'ご希望の内容：' . mb_substr($f['wish'], 0, 300), '※当院からの連絡待ちです']);
        return ['ok' => true, 'request' => true, 'requestId' => $rid, 'date' => $f['date'], 'time' => $f['time'], 'lined' => (bool) $lined, 'mailed' => (bool) $sent, 'chatText' => $chat];
    }

    /** 予約メモの見出しに付ける印 */
    private static function webTag(): string
    {
        return self::$weekday ? '（Web予約・水曜祝日）' : '（Web予約・日曜）';
    }

    /** 仮の祝日の予約に添える（予約申請フォームと同じ趣旨） */
    public const TENTATIVE_NOTE = 'この日は先の祝日のため、まだ診療日が確定していません。診療日の確定後に、ご予約の日の移動をお願いする場合があります。';

    private static function mailBodyRaw(array $f, string $channel = 'mail'): string
    {
        $p = Store::publicInfo();
        // 承りましたのすぐ後に、問診票の入口（askQuestionnaire の方だけ。LINE の問診票は氏名・電話番号などを入力済みで開く）
        $q = !empty($f['askQuestionnaire']) ? self::questionnaireUrl($channel) : '';
        $qLines = $q !== '' ? [self::QUESTIONNAIRE_ASK, $q] : [];
        // 本人が予約ページで日時を変えたとき（院長 11/29）
        if (!empty(self::$change['from'])) {
            $qLines = ['（ご予約の日時を変更しました。変更前：' . self::$change['from'] . '）', ...(self::$change['fee'] !== '' ? ['日程変更の料金：' . self::$change['fee'] . 'がかかります。次回ご来院時にお支払いください。'] : [])];
        }
        $c = Store::clinic();
        $phone = (string) ($c['phone'] ?? '');
        if ($f['kind'] === 'multi') {
            // 希望施術が複数・相談のみ：施術ごとの時刻と内容
            $lines = [];
            foreach ($f['jobs'] as $j => $job) {
                $mine = array_values(array_filter($f['segs'], fn($g) => $g[5] === $j));
                $a = min(array_column($mine, 2));
                $b = max(array_column($mine, 3));
                $lines[] = '・' . self::hm($a) . '〜' . self::hm($b) . ' ' . ($job['consult'] ? $job['label'] : $job['label'] . (($job['entry']['first'] ?? false) ? '（初診）' : ''));
                if ($job['entry'] !== null && $job['entry']['sameDay']) {
                    $t = self::entryText($job['entry'], false);
                    if ($t !== '') {
                        $lines[] = '　' . $t;
                    }
                }
            }
            $notes = array_values(array_filter(array_map(fn($job) => ($job['entry']['item']['note'] ?? '') ?: null, $f['jobs'])));
            if (array_filter($f['jobs'], fn($job) => in_array($job['entry']['kind'] ?? '', ['tattoo', 'artmake'], true) && $job['entry']['sameDay'])) {
                $notes[] = 'タトゥー・アートメイク除去の方：' . self::SHAVE_NOTICE_PAGE;
            }
            $consult = (bool) array_filter($f['jobs'], fn($job) => $job['consult']);
            return implode("\n", array_filter([
                "{$f['name']} 様",
                '',
                'ご予約を承りました。', // 「日曜日の」で始めない（日時はすぐ下に。院長 12/19）
                ...$qLines,
                '',
                '日時：' . format_date_ja($f['date']) . " {$f['time']}",
                '内容：',
                ...$lines,
                '混雑により、施術と施術の間に少しお待ちいただく場合があります。',
                $consult ? self::CONSULT_NOTICE : null,
                $p['accessUrl'] !== '' ? 'アクセス：' . $p['accessUrl'] : ($p['address'] !== '' ? '場所：' . $p['address'] : null),
                '',
                ...self::TIME_NOTICE,
                '',
                '【ご来院前のお願い】',
                self::NO_MAKEUP,
                ...$notes,
                '',
                ...self::guardLines($f),
                '【日曜日・限定メニュー日のご来院について】',
                ...self::visitNoticeMail(),
                '',
                self::changeLine($phone),
                '',
                '【キャンセル・日程変更にかかる料金規定】',
                ...self::CANCEL_POLICY,
                '',
                $p['bookingName'],
            ], fn($l) => $l !== null));
        }
        if ($f['kind'] === 'menu') {
            $it = $f['item'];
            $first = $f['visit'] === 'first';
            return implode("\n", array_filter([
                "{$f['name']} 様",
                '',
                "{$it['name']}のご予約を承りました。",
                ...$qLines,
                '',
                '日時：' . format_date_ja($f['date']) . " {$f['time']}",
                '区分：' . (!empty($f['zoCounsel']) ? 'ゼオスキンのカウンセリング（オンラインショップからの方用・ご来院）' : ($first ? '初診' : '再診')),
                !empty($f['zoCounsel']) ? 'カウンセリング料：' . number_format(self::ZO_FEE) . '円（税込）。当日に美容皮膚科の施術を受けられた方は無料です。' : null,
                self::pickText($it, $f['pick'] ?? []) !== '' ? ((self::isFlow($it) ? '' : (($it['countPerMinute'] ?? 0) > 0 ? '本数：' : self::pickLabel($it) . '：')) . self::pickText($it, $f['pick'] ?? [])) : null,
                ...self::needleLines($it, $f['pick'] ?? [], $first),
                ...self::creamLines($it, $f['pick'] ?? []),
                $p['accessUrl'] !== '' ? 'アクセス：' . $p['accessUrl'] : ($p['address'] !== '' ? '場所：' . $p['address'] : null),
                '',
                ...self::TIME_NOTICE,
                '',
                '【ご来院前のお願い】',
                self::NO_MAKEUP,
                ($it['note'] ?? '') !== '' ? $it['note'] : null,
                '',
                ...self::guardLines($f),
                '【日曜日・限定メニュー日のご来院について】',
                ...self::visitNoticeMail(),
                '',
                self::changeLine($phone),
                '',
                '【キャンセル・日程変更にかかる料金規定】',
                ...self::CANCEL_POLICY,
                '',
                $p['bookingName'],
            ], fn($l) => $l !== null));
        }
        $what = $f['kind'] === 'artmake' ? 'アートメイク除去' : 'タトゥー除去';
        return implode("\n", array_filter([
            "{$f['name']} 様",
            '',
            "{$what}のご予約を承りました。",
            ...$qLines,
            '',
            '日時：' . format_date_ja($f['date']) . " {$f['time']}",
            '区分：' . ($f['visit'] === 'first' ? '初診（照射の前にご説明があります）' : '再診'),
            '希望照射面積：' . self::num((float) $f['area']) . 'cm²',
            '料金の目安：1回 ' . number_format(self::price((float) $f['area'])) . '円（税込）' . ($f['anesthesia'] ? '＋局所麻酔注射 1ccあたり5,500円（税込）' : ''),
            '面積は当日に測り、照射の前に料金をお伝えします。',
            $p['accessUrl'] !== '' ? 'アクセス：' . $p['accessUrl'] : ($p['address'] !== '' ? '場所：' . $p['address'] : null),
            '',
            'タトゥー・アートメイク除去は日曜日の診療です。ほかの美容皮膚科の診療日（水曜・祝日）とは異なりますのでご注意ください。',
            '',
            ...self::TIME_NOTICE,
            '',
            '【ご来院前のお願い】',
            self::NO_MAKEUP,
            self::SHAVE_NOTICE[$f['kind'] === 'artmake' ? 'artmake' : 'tattoo'],
            '',
            ...self::guardLines($f),
            '【日曜日・限定メニュー日のご来院について】',
            ...self::visitNoticeMail(),
            '',
            self::changeLine($phone),
            '',
            '【キャンセル・日程変更にかかる料金規定】',
            ...self::CANCEL_POLICY,
            '',
            $p['bookingName'],
        ], fn($l) => $l !== null));
    }

    // ---- 予約の変更・取り消し（本人が LINE で開いた予約ページから。院長 11/29：日時だけ変更、取り消しも、予約時刻まで） ----

    /** 変更中：['sub' => 本人の LINE, 'probe' => 空き時刻だけ欲しいか, 'from' => 変更前の日時の文, 'fee' => 料金の文] */
    private static ?array $change = null;
    /** この受付で作った予約の id と本人の LINE（予約の記録に残す） */
    private static array $made = [];
    private static ?string $madeUid = null;

    private static function created(array $in, array $by): array
    {
        // 水曜・祝日の仮の祝日（診療日未確定）の予約は、予約メモに印（院長 12/7）
        if (self::$weekday && isset($in['startAt']) && in_array(clinic_date_of((string) $in['startAt']), HomepageDays::tentativeDates(), true)) {
            $in['memo'] = trim((string) ($in['memo'] ?? '') . "\n仮の祝日（診療日未確定。日の移動をお願いする場合あり）");
        }
        $m = Store::bookingCreate($in, $by);
        self::$made[] = $m['id'];
        return $m;
    }

    /** 空き時刻だけ欲しいとき（変更の候補）は、ここで計算した全部の日の候補を持って抜ける */
    private static function probe(array $plan): array
    {
        if (!empty(self::$change['probe'])) {
            throw new TattooProbe($plan);
        }
        return $plan;
    }

    /** 本人の LINE を確かめる（だめなら StoreError） */
    private static function subOf(string $idToken): string
    {
        $s = self::settings();
        if ($idToken === '' || $s['liffId'] === '') {
            throw new StoreError('forbidden', 'LINE で開いてください');
        }
        return LineLink::verifyIdToken($idToken, explode('-', $s['liffId'], 2)[0]);
    }

    /** 本人の、まだ来院前の予約の記録と、その予約（だめなら StoreError） */
    private static function myBooking(string $sub, string $id): array
    {
        $b = Db::i()->get('sundayBooking', $id);
        if (!is_array($b) || ($b['sub'] ?? null) !== $sub || ($b['status'] ?? '') !== 'booked') {
            throw new StoreError('not_found', 'このご予約は見つかりません');
        }
        $rs = [];
        foreach ($b['ids'] as $rid) {
            $r = Db::i()->get('reservation', (string) $rid);
            if (is_array($r) && !in_array($r['status'] ?? 'booked', Store::INACTIVE, true)) {
                $rs[] = $r;
            }
        }
        $now = time() * 1000;
        if ($rs === [] || array_filter($rs, fn($r) => ($r['status'] ?? 'booked') !== 'booked') !== []) {
            throw new StoreError('not_found', 'このご予約は見つかりません（ご来院済み、または取り消し済みです）');
        }
        usort($rs, fn($x, $y) => strcmp($x['startAt'], $y['startAt']));
        if (parse_ms($rs[0]['startAt']) <= $now) {
            throw new StoreError('invalid', 'ご予約の時刻を過ぎているため、ここでは変更・取り消しできません。お電話でご連絡ください');
        }
        return [$b, $rs];
    }

    /** 予約の名前（予約メモの1行目から） */
    private static function labelOf(array $rs): string
    {
        $names = [];
        foreach ($rs as $r) {
            $first = explode("\n", (string) ($r['memo'] ?? ''))[0];
            $n = trim((string) preg_replace('/（Web予約・(?:日曜|水曜祝日)）.*$/u', '', $first));
            if ($n !== '' && !in_array($n, $names, true)) {
                $names[] = $n;
            }
        }
        return implode('・', $names);
    }

    /**
     * 変更・取り消しの料金（キャンセル・日程変更にかかる料金規定）。かからなければ空。
     * 前々日14:00まで無料、それ以降前日まで20％、当日50％。当日に取った予約を2時間以内なら無料
     */
    public static function feeText(string $date, int $createdMs, ?int $nowMs = null): string
    {
        $nowMs ??= (int) floor(microtime(true) * 1000);
        $now = (new DateTimeImmutable('@' . intdiv($nowMs, 1000)))->setTimezone(jst());
        $free = new DateTimeImmutable(add_days($date, -2) . 'T14:00:00+09:00');
        if ($now <= $free) {
            return '';
        }
        $made = (new DateTimeImmutable('@' . intdiv($createdMs, 1000)))->setTimezone(jst());
        if ($createdMs > 0 && $made->format('Y-m-d') === $date && $nowMs - $createdMs <= 2 * 3_600_000) {
            return '';
        }
        return $now->format('Y-m-d') < $date
            ? '施術料金の20％（メニューが決まっていない場合は3,000円）'
            : '施術料金の50％（メニューが決まっていない場合は8,000円。コース契約中の方は1回分の消化）';
    }

    /** 本人のこれからの日曜の予約（予約ページの「ご予約の確認・変更」） */
    public static function mine(string $idToken): array
    {
        $sub = self::subOf($idToken);
        $out = [];
        foreach (Db::i()->all('sundayBooking') as $b) {
            if (($b['sub'] ?? null) !== $sub || ($b['status'] ?? '') !== 'booked') {
                continue;
            }
            try {
                [, $rs] = self::myBooking($sub, (string) $b['id']);
            } catch (StoreError) {
                continue;
            }
            $start = $rs[0]['startAt'];
            $date = clinic_date_of($start);
            $out[] = ['id' => $b['id'], 'date' => $date, 'time' => self::hm(minutes_of_day($start)), 'label' => self::labelOf($rs), 'fee' => self::feeText($date, (int) ($b['createdAt'] ?? 0))];
        }
        usort($out, fn($x, $y) => strcmp($x['date'] . $x['time'], $y['date'] . $y['time']));
        return $out;
    }

    /**
     * リッチメニューの「予約の変更・キャンセル」（院長 12/10）：Web の予約に加えて、LINE が紐付いた患者の、どの入口で入った予約も出す。
     * Web の予約は日時・内容の変更と取り消し、それ以外（院内・スタッフが入れた予約）は取り消しだけ（日時の変更は LINE のトークで）。
     * 紐付けがない LINE には linked=false を返し、画面でカナ・生年月日・電話番号から紐付けてもらう
     */
    public static function visits(string $idToken): array
    {
        $sub = self::subOf($idToken);
        $web = self::mine($idToken);
        $webIds = [];
        foreach (Db::i()->all('sundayBooking') as $b) {
            if (($b['sub'] ?? null) === $sub && ($b['status'] ?? '') === 'booked') {
                foreach ((array) ($b['ids'] ?? []) as $rid) {
                    $webIds[(string) $rid] = true;
                }
            }
        }
        $items = array_map(fn($it) => ['kind' => 'web'] + $it, $web);
        $groups = [];
        $people = [];
        $nowMs = (int) floor(microtime(true) * 1000);
        foreach (Store::upcomingForLine($sub) as ['reservation' => $r, 'patient' => $p]) {
            $people[(string) $p['id']] = true;
            if (isset($webIds[$r['id']]) || strtotime((string) $r['startAt']) * 1000 <= $nowMs) {
                continue;
            }
            $g = (string) $p['id'] . '|' . clinic_date_of((string) $r['startAt']);
            $groups[$g]['patient'] = $p;
            $groups[$g]['rs'][] = $r;
        }
        $menus = array_column(Store::sortedMenus(), 'name', 'id');
        foreach ($groups as ['patient' => $p, 'rs' => $rs]) {
            usort($rs, fn($a, $b) => strcmp((string) $a['startAt'], (string) $b['startAt']));
            $names = [];
            foreach ($rs as $r) {
                foreach ((array) ($r['menuIds'] ?? []) as $mid) {
                    $n = (string) ($menus[$mid] ?? '');
                    if ($n !== '' && !in_array($n, $names, true)) {
                        $names[] = $n;
                    }
                }
            }
            $date = clinic_date_of((string) $rs[0]['startAt']);
            $made = min(array_map(fn($r) => (int) (strtotime((string) ($r['createdAt'] ?? '')) ?: 0) * 1000, $rs));
            $items[] = ['kind' => 'visit', 'ids' => array_column($rs, 'id'), 'patientId' => (string) $p['id'], 'name' => (string) $p['name'], 'date' => $date,
                'time' => self::hm(minutes_of_day((string) $rs[0]['startAt'])), 'label' => implode('・', $names), 'fee' => self::feeText($date, $made)];
        }
        usort($items, fn($x, $y) => strcmp($x['date'] . $x['time'], $y['date'] . $y['time']));
        // 家族で1つの LINE を使っているときは、どなたの予約かを出す
        if (count($people) < 2) {
            foreach ($items as &$it) {
                unset($it['name']);
            }
            unset($it);
        }
        foreach ($items as &$it) {
            unset($it['patientId']);
        }
        unset($it);
        return ['linked' => $people !== [] || self::lineLinked($sub), 'items' => $items];
    }

    /** この LINE が患者のだれかに紐付いているか */
    private static function lineLinked(string $sub): bool
    {
        return Store::patientsOfLine($sub) !== [];
    }

    /** 予約ページで入力済みにする、この LINE が紐付いた患者の氏名など（院長 12/11） */
    public static function profiles(string $idToken): array
    {
        return Store::profilesOfLine(self::subOf($idToken));
    }

    /** 本人が LINE の画面でカナ・生年月日・電話番号を入れて紐付ける（院長 12/10） */
    public static function linkSelf(string $idToken, array $in): array
    {
        $sub = self::subOf($idToken);
        return Store::linkLineBySelf($sub, (string) ($in['kana'] ?? ''), (string) ($in['birthDate'] ?? ''), (string) ($in['phone'] ?? ''), (string) ($in['cardNo'] ?? ''));
    }

    /** 本人の LINE の、Web 以外の予約（同じ患者・同じ日の1件分）。$ids が本人のものでなければ StoreError */
    private static function visitRs(string $sub, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if ($ids === [] || count($ids) > 20) {
            throw new StoreError('not_found', 'このご予約は見つかりません');
        }
        $mine = [];
        foreach (Store::upcomingForLine($sub) as ['reservation' => $x]) {
            $mine[$x['id']] = $x;
        }
        // Web の予約の分は、その予約の「取り消す」から（控えの記録と食い違わないように。点検 12/11）
        foreach (Db::i()->all('sundayBooking') as $wb) {
            if (($wb['sub'] ?? null) === $sub && ($wb['status'] ?? '') === 'booked') {
                foreach ((array) ($wb['ids'] ?? []) as $wid) {
                    unset($mine[(string) $wid]);
                }
            }
        }
        $nowMs = (int) floor(microtime(true) * 1000);
        $rs = [];
        foreach ($ids as $id) {
            $x = $mine[$id] ?? null;
            if ($x === null || strtotime((string) $x['startAt']) * 1000 <= $nowMs) {
                throw new StoreError('not_found', 'このご予約は見つかりません（ご予約の時刻を過ぎた予約は取り消し・変更できません）');
            }
            $rs[] = $x;
        }
        usort($rs, fn($a, $b) => strcmp((string) $a['startAt'], (string) $b['startAt']));
        // 1回で取り消せるのは、画面の1件（同じ患者・同じ日）だけ
        if (count(array_unique(array_map(fn($x) => $x['patientId'] . '|' . clinic_date_of((string) $x['startAt']), $rs))) !== 1) {
            throw new StoreError('not_found', 'このご予約は見つかりません');
        }
        return $rs;
    }

    /**
     * Web 以外の予約（院内・スタッフが入れた予約）を本人が取り消す（院長 12/10）。同じ日の、その患者の予約をまとめて取り消す。
     * 理由は必須、キャンセル料の決まりは Web の予約と同じ（前々日14時まで無料）
     */
    public static function cancelVisit(string $idToken, array $ids, string $reason = ''): array
    {
        $sub = self::subOf($idToken);
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        if ($reason === '' || mb_strlen($reason) > 200) {
            throw new StoreError('invalid', 'キャンセルの理由をご入力ください（200文字まで）');
        }
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if ($ids === [] || count($ids) > 20) {
            throw new StoreError('not_found', 'このご予約は見つかりません');
        }
        $r = Db::i()->transaction(function () use ($sub, $ids, $reason) {
            $rs = self::visitRs($sub, $ids);
            $date = clinic_date_of((string) $rs[0]['startAt']);
            $made = min(array_map(fn($x) => (int) (strtotime((string) ($x['createdAt'] ?? '')) ?: 0) * 1000, $rs));
            $fee = self::feeText($date, $made);
            self::requireFeeAgree($fee, 'キャンセル');
            $menus = array_column(Store::sortedMenus(), 'name', 'id');
            $names = array_values(array_unique(array_filter(array_map(fn($m) => (string) ($menus[$m] ?? ''), array_merge(...array_map(fn($x) => (array) ($x['menuIds'] ?? []), $rs))))));
            foreach ($rs as $x) {
                Store::bookingUpdate($x['id'], ['status' => 'cancelled', 'memo' => trim((string) ($x['memo'] ?? '') . "\n本人が LINE の予約の確認で取り消し" . ($fee !== '' ? "（キャンセル料：{$fee}）" : '（キャンセル料なし）') . "\nキャンセルの理由：{$reason}"), 'version' => $x['version']],
                    ['id' => 'line-self', 'name' => '本人（LINE の予約の確認で取り消し）']);
            }
            return ['when' => format_date_ja($date) . ' ' . self::hm(minutes_of_day((string) $rs[0]['startAt'])), 'label' => implode('・', $names), 'fee' => $fee, 'reason' => $reason];
        });
        return self::cancelDone($sub, $r);
    }

    /**
     * Web 以外の予約（予約申請・院内で入れた予約）の日時を、本人が空きから選んで変える（院長 12/16）。
     * 同じ患者・同じ日の予約（レーン・メニュー・長さ・間隔）をそのままの形で動かす。日曜メニュー限定日へは、日曜に受け付けているメニューだけ。
     * 日付 => [[来院の時刻, 開始分], ...]
     */
    private static function visitPlan(array $rs, ?bool $only = null): array
    {
        self::$lateWho = false; // 医師の延長の枠は使わない（予約申請・院内の予約は初めての方のこともある）
        $t0 = minutes_of_day((string) $rs[0]['startAt']);
        $segs = [];
        foreach ($rs as $r) {
            $a = minutes_of_day((string) $r['startAt']);
            $segs[] = [(string) $r['laneId'], (array) ($r['menuIds'] ?? []), $a - $t0, max(5, minutes_of_day((string) $r['endAt']) - $a)];
        }
        $span = max(array_map(fn($g) => $g[2] + $g[3], $segs));
        $menuIds = array_values(array_unique(array_merge(...array_map(fn($g) => $g[1], $segs))));
        $fromDate = clinic_date_of((string) $rs[0]['startAt']);
        $now = now_in_clinic();
        $out = [];
        Store::$ignore = array_fill_keys(array_column($rs, 'id'), true);
        try {
            foreach (self::modes() as $wd) {
                if ($only !== null && $only !== $wd) {
                    continue;
                }
                self::under($wd, function () use ($wd, $segs, $span, $menuIds, $fromDate, $t0, $now, &$out) {
                    $s = self::settings();
                    if (!$s['enabled']) {
                        return;
                    }
                    // 日曜メニュー限定日へは、日曜に受け付けているメニューの予約だけ
                    if (!$wd) {
                        $ok = array_filter([$s['tattooOn'] || $s['artmakeOn'] ? $s['menuId'] : '', $s['tattooOn'] || $s['artmakeOn'] ? $s['explainMenuId'] : '']);
                        foreach ($s['items'] as $it) {
                            if (($it['enabled'] ?? true) !== false) {
                                foreach (['firstMenuId', 'repeatMenuId', 'creamMenuId', 'neoboMenuId', 'doctorMenuId'] as $k) {
                                    $ok[] = (string) ($it[$k] ?? '');
                                }
                            }
                        }
                        if (array_diff($menuIds, $ok) !== []) {
                            return;
                        }
                    }
                    // 機器を使うメニュー（ピコ・針脱毛など）は、ほかのレーンで同じ機器を使っている時間に入れない
                    $machOf = [];
                    foreach ($segs as $i => $g) {
                        foreach (array_keys(ClinicRules::MACHINES) as $m) {
                            if (array_intersect(self::machineMenus($m, $s), $g[1]) !== []) {
                                $machOf[$i] = $m;
                                break;
                            }
                        }
                    }
                    $byDate = [];
                    foreach ($s['slots'] as $line) {
                        $w = OnlineCs::parseWindow($line);
                        if ($w && $w['date'] >= $now['date']) {
                            $byDate[$w['date']][] = [$w['start'], $w['end']];
                        }
                    }
                    foreach (self::mergeWindows($byDate) as $date => $windows) {
                        $mBusy = [];
                        foreach (array_unique($machOf) as $m) {
                            $mBusy[$m] = self::machineBusyOf($date, $m, $s);
                        }
                        $lane0 = $segs[0][0];
                        $starts = [];
                        foreach (self::gaps(self::laneWin($windows, $lane0, $date), self::laneBusy($date, $lane0)) as [$gs, $ge, $ws, $we]) {
                            // 日曜・限定メニュー日は、後ろに予約がないのに受付の終わりに合わせた時刻は出さない（院長 12/17）
                            $starts = [...$starts, $gs, ...($wd || $ge < $we ? [$ge - $span, ...self::gridStarts($gs, $ge, $ws, $span, true)] : [])];
                        }
                        foreach ($mBusy as $mb) {
                            $starts = [...$starts, ...array_column($mb, 1)];
                        }
                        $found = [];
                        foreach (self::withSnapped($starts) as $t) {
                            if (!self::okArrive($t) || ($date === $fromDate && $t === $t0) || ($date === $now['date'] && $t <= $now['minutes'])) {
                                continue;
                            }
                            $fit = true;
                            foreach ($segs as $i => [$lane, , $off, $len]) {
                                $a = $t + $off;
                                $b = $a + $len;
                                $inWin = false;
                                foreach (self::laneWin($windows, $lane, $date) as [$ws, $we]) {
                                    $inWin = $inWin || ($a >= $ws && $b <= $we);
                                }
                                if (!$inWin || self::overlaps(self::laneBusy($date, $lane), $a, $b) || (isset($machOf[$i]) && self::overlaps($mBusy[$machOf[$i]], $a, $b))) {
                                    $fit = false;
                                    break;
                                }
                            }
                            if ($fit) {
                                $found[$t] = [self::hm($t), $t, $lane0];
                            }
                        }
                        ksort($found);
                        $found = self::tidy($date, $windows, array_values($found), fn($c) => array_map(fn($g) => [$g[0], $c[1] + $g[2], $c[1] + $g[2] + $g[3], ''], $segs));
                        if ($found) {
                            $out[$date] = $found;
                        }
                    }
                });
            }
        } finally {
            Store::$ignore = [];
        }
        ksort($out);
        return $out;
    }

    /** 予約申請・院内で入れた予約の、変えられる日時：日付 => ["10:00", ...]（院長 12/16） */
    public static function visitSlots(string $idToken, array $ids): array
    {
        $rs = self::visitRs(self::subOf($idToken), $ids);
        return ['ok' => true, 'slots' => (object) array_map(fn($l) => array_column($l, 0), self::visitPlan($rs))];
    }

    /**
     * 予約申請・院内で入れた予約の日時を本人が変える（院長 12/16）。予約はそのまま動かす（同じ予約の記録の日時を書き換える）。
     * 前々日14時を過ぎたら日程変更の料金（キャンセルと同じ決まり）
     */
    public static function moveVisit(string $idToken, array $ids, string $date, string $time): array
    {
        $sub = self::subOf($idToken);
        if (!is_date_string($date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            return ['ok' => false, 'error' => 'slot_taken'];
        }
        $r = Db::i()->transaction(function () use ($sub, $ids, $date, $time) {
            $rs = self::visitRs($sub, $ids);
            $made0 = min(array_map(fn($x) => (int) (strtotime((string) ($x['createdAt'] ?? '')) ?: 0) * 1000, $rs));
            // 同じ日の中で時間だけ変えるときは、日程変更の料金はかからない（院長 12/26）
            $sameDay = $date === clinic_date_of((string) $rs[0]['startAt']);
            self::requireFeeAgree($sameDay ? '' : self::feeText(clinic_date_of((string) $rs[0]['startAt']), $made0), '日程変更');
            $slot = null;
            foreach (self::visitPlan($rs, self::modeOfDate($date))[$date] ?? [] as $c) {
                if ($c[0] === $time) {
                    $slot = $c;
                }
            }
            if ($slot === null) {
                return ['ok' => false, 'error' => 'slot_taken'];
            }
            $fromDate = clinic_date_of((string) $rs[0]['startAt']);
            $t0 = minutes_of_day((string) $rs[0]['startAt']);
            $from = format_date_ja($fromDate) . ' ' . self::hm($t0);
            $made = min(array_map(fn($x) => (int) (strtotime((string) ($x['createdAt'] ?? '')) ?: 0) * 1000, $rs));
            $fee = $date === $fromDate ? '' : self::feeText($fromDate, $made);
            $menus = array_column(Store::sortedMenus(), 'name', 'id');
            $names = array_values(array_unique(array_filter(array_map(fn($m) => (string) ($menus[$m] ?? ''), array_merge(...array_map(fn($x) => (array) ($x['menuIds'] ?? []), $rs))))));
            // 同じ日で後ろへずらすときは後ろの予約から動かす（自分の予約と重ならないように）
            $order = $rs;
            if ($date === $fromDate && $slot[1] > $t0) {
                $order = array_reverse($rs);
            }
            foreach ($order as $x) {
                $a = $slot[1] + minutes_of_day((string) $x['startAt']) - $t0;
                $len = max(5, minutes_of_day((string) $x['endAt']) - minutes_of_day((string) $x['startAt']));
                Store::bookingUpdate($x['id'], [
                    'startAt' => to_iso($date, $a),
                    'endAt' => to_iso($date, $a + $len),
                    'memo' => trim((string) ($x['memo'] ?? '') . "\n予約の変更（変更前：{$from}。本人が LINE の予約の確認で変更）" . ($fee !== '' ? "\n変更の料金：{$fee}" : '')),
                    'version' => $x['version'],
                ], ['id' => 'line-self', 'name' => '本人（LINE の予約の確認で変更）']);
            }
            return ['ok' => true, 'when' => format_date_ja($date) . ' ' . $time, 'date' => $date, 'from' => $from, 'label' => implode('・', $names), 'fee' => $fee];
        });
        if (!$r['ok']) {
            return $r;
        }
        $p = Store::publicInfo();
        $sunday = !self::modeOfDate($date) && ClinicRules::sundayMenuDay($date);
        self::pushAfter($sub, implode("\n", array_filter([
            'ご予約の日時を変更しました。',
            '',
            '変更後：' . $r['when'],
            '変更前：' . $r['from'],
            $r['label'] !== '' ? '内容：' . $r['label'] : null,
            $r['fee'] !== '' ? "\n日程変更の料金：{$r['fee']}がかかります。次回ご来院時にお支払いください。" : null,
            '',
            ...self::TIME_NOTICE,
            ...($sunday ? ['', '【日曜日・限定メニュー日のご来院について】', ...self::visitNoticeMail()] : []),
            '',
            $p['bookingName'],
        ], fn($l) => $l !== null)));
        $chat = implode("\n", array_filter(['【予約を変更しました（予約ページから）】', '日時：' . $r['when'], $r['label'] !== '' ? '内容：' . $r['label'] : null, '変更前：' . $r['from'], $r['fee'] !== '' ? "変更の料金：{$r['fee']}" : null], fn($l) => $l !== null));
        return ['ok' => true, 'chatText' => $chat] + $r;
    }

    /** 取り消しのあと：本人の LINE に控えを送り、院へ送る文を返す */
    /**
     * 院からの LINE の控えを、返事を返した数秒あとに送る（院長 12/11：本人の LINE から院へのメッセージ〈tellClinic〉が先、院の控えがあとに並ぶように。
     * 逆だと「院が取り消しました」の後に「本人がキャンセルしました」と並んで不自然）。送れなければ $onFail（メールなど）
     */
    public const PUSH_DELAY = 12;
    /** 返信で送る控えを待つ時間（秒）。これを過ぎた控えは返信に使わない */
    private const PENDING_TTL = 600;

    /**
     * 院の控えは、本人の LINE から院へ届いた「【予約しました…】」への返信として送る（院長 12/19：月の無料通数〈200通〉を使い切り、控えが届かなくなった。
     * 返信は通数に数えられない）。数秒待っても返信で送れなかった（院へのメッセージが届かなかった）ときだけ、プッシュで送る（送れなければ $onFail）
     */
    private static function pushAfter(string $uid, string $msg, ?callable $onFail = null): void
    {
        $later = function_exists('fastcgi_finish_request');
        $id = bin2hex(random_bytes(8));
        if ($later) {
            self::pendingPut($uid, $id, $msg);
        }
        $send = function () use ($uid, $id, $msg, $onFail, $later) {
            if ($later && !self::pendingTake($uid, $id)) {
                return; // 返信で送った
            }
            [$ok] = Reminder::pushText($uid, $msg);
            if (!$ok && $onFail !== null) {
                $onFail();
            }
        };
        if (!$later) {
            $send();
            return;
        }
        register_shutdown_function(function () use ($send) {
            fastcgi_finish_request();
            sleep(self::PUSH_DELAY);
            $send();
        });
    }

    /** 返信で送る控えを預ける（LINE の利用者ごと） */
    private static function pendingPut(string $uid, string $id, string $msg): void
    {
        $db = Db::i();
        $cur = $db->get('linePending', $uid);
        $items = array_values(array_filter((array) ($cur['items'] ?? []), fn($x) => time() - (int) ($x['at'] ?? 0) < self::PENDING_TTL));
        $items[] = ['id' => $id, 'text' => $msg, 'at' => time()];
        $db->put('linePending', $uid, ['items' => array_slice($items, -5)]);
    }

    /** 預けた控えがまだ残っていれば取り出す（返信で送れていなかった） */
    private static function pendingTake(string $uid, string $id): bool
    {
        return (bool) Db::i()->transaction(function () use ($uid, $id) {
            $db = Db::i();
            $cur = $db->get('linePending', $uid);
            $items = (array) ($cur['items'] ?? []);
            $left = array_values(array_filter($items, fn($x) => ($x['id'] ?? '') !== $id));
            if (count($left) === count($items)) {
                return false;
            }
            $left === [] ? $db->delete('linePending', $uid) : $db->put('linePending', $uid, ['items' => $left]);
            return true;
        });
    }

    /** 本人から「【予約しました…】」などが届いたとき：預けた控えを全部取り出す（返信で送る。LineLink::handleWebhook から） */
    public static function pendingFor(string $uid): array
    {
        return (array) Db::i()->transaction(function () use ($uid) {
            $db = Db::i();
            $cur = $db->get('linePending', $uid);
            if (!is_array($cur)) {
                return [];
            }
            $db->delete('linePending', $uid);
            return array_values(array_map(fn($x) => (string) $x['text'], array_filter((array) ($cur['items'] ?? []), fn($x) => time() - (int) ($x['at'] ?? 0) < self::PENDING_TTL)));
        });
    }

    /**
     * 予約の確定の連絡：LINE で開いた方は LINE（本人の LINE から院へのメッセージが先に並ぶよう、数秒あと。送れなければメール）、それ以外はメール。
     * 戻り値：[LINE に送る, メールを送った]
     */
    private static function sendConfirm(?string $uid, array $f, string $subject): array
    {
        self::$demoMessage = self::$demo ? self::mailBody($f, 'line') : '';
        $mail = function () use ($f, $subject): bool {
            if ($f['email'] === '' || self::$demo || !Reminder::mailReady()) {
                return false;
            }
            [$ok] = Reminder::sendText($f['email'], $subject, self::mailBody($f));
            return (bool) $ok;
        };
        if ($uid !== null && !self::$demo) {
            self::pushAfter($uid, self::mailBody($f, 'line'), fn() => $mail());
            return [true, false];
        }
        return [false, $mail()];
    }

    /**
     * 予約が取れたとき、本人の LINE から院へ送る文（院長 12/11：院からの確定の連絡は未読にならず、だれがいつ予約したか LINE の画面で気づきにくい。
     * 本人から届くと未読になり、トークの一覧の上に来る）
     */
    private static function bookedChat(array $f): string
    {
        $what = match ($f['kind'] ?? '') {
            'multi' => implode('・', array_map(fn($j) => $j['consult'] ? 'ご相談' : $j['label'], $f['jobs'] ?? [])),
            'menu' => (string) ($f['item']['name'] ?? ''),
            'artmake' => 'アートメイク除去',
            default => 'タトゥー除去',
        };
        $head = self::$change !== null ? '【予約を変更しました（予約ページから）】' : '【予約しました（予約ページから）】';
        return implode("\n", array_filter([$head, '日時：' . format_date_ja($f['date']) . ' ' . $f['time'], $what !== '' ? '内容：' . $what : null, !empty(self::$change['from']) ? '変更前：' . self::$change['from'] : null], fn($l) => $l !== null));
    }

    private static function cancelDone(string $sub, array $r): array
    {
        $p = Store::publicInfo();
        self::pushAfter($sub, implode("\n", array_filter([
            'ご予約を取り消しました。',
            '',
            '日時：' . $r['when'],
            $r['label'] !== '' ? '内容：' . $r['label'] : null,
            'キャンセルの理由：' . $r['reason'],
            $r['fee'] !== '' ? "\nキャンセル料：{$r['fee']}がかかります。次回ご来院時にお支払いください。" : null,
            '',
            'またのご予約をお待ちしております。',
            '',
            $p['bookingName'],
        ], fn($l) => $l !== null)));
        // 本人の LINE から院へ送る文（チャットの一覧に未読で出て、スタッフが気づく。院長 12/10）
        $chat = implode("\n", array_filter(['【キャンセルしました（予約ページから）】', '日時：' . $r['when'], $r['label'] !== '' ? '内容：' . $r['label'] : null, '理由：' . $r['reason'], $r['fee'] !== '' ? "キャンセル料：{$r['fee']}" : null], fn($l) => $l !== null));
        return ['ok' => true, 'chatText' => $chat] + $r;
    }

    /** 元の予約を取り消す（変更・取り消しのとき）。メモに理由を足す */
    private static function cancelAll(array $rs, string $note): void
    {
        foreach ($rs as $r) {
            Store::bookingUpdate($r['id'], ['status' => 'cancelled', 'memo' => trim((string) ($r['memo'] ?? '') . "\n" . $note), 'version' => $r['version']], ['id' => 'web-tattoo', 'name' => '日曜Web予約（本人が予約ページで）']);
        }
    }

    /**
     * デモの予約（院長 12/8）：いつもの予約と同じ決め方で最後まで進め、入るはずだった枠と患者に届くはずの文を返す。
     * 書いたものはすべて元に戻す（予約表・記録に残らない）。LINE・メールは送らない
     */
    public static function demoBook(array $in, string $ip): array
    {
        self::$demoMessage = '';
        try {
            Db::i()->transaction(function () use ($in, $ip) {
                $r = self::book($in, $ip);
                $lanes = array_column(Store::sortedLanes(), 'name', 'id');
                $menus = array_column(Store::sortedMenus(), 'name', 'id');
                $segs = [];
                foreach (self::$made as $rid) {
                    $x = Db::i()->get('reservation', $rid);
                    if (is_array($x)) {
                        $segs[] = self::hm(minutes_of_day($x['startAt'])) . '〜' . self::hm(minutes_of_day($x['endAt'])) . '　' . ($lanes[$x['laneId']] ?? $x['laneId']) . '　' . implode('・', array_map(fn($id) => $menus[$id] ?? $id, (array) ($x['menuIds'] ?? [])));
                    }
                }
                sort($segs);
                throw new TattooRollback($r + ['demo' => true, 'demoSegments' => $segs, 'demoMessage' => self::$demoMessage]);
            });
        } catch (TattooRollback $e) {
            return $e->result;
        }
        return ['ok' => false, 'error' => 'closed'];
    }

    /** 日時を変えるときに選べる時刻：日付 => ["10:00", ...]（元の予約は空いているものとして計算し、元に戻す） */
    public static function changeSlots(string $idToken, string $id): array
    {
        $sub = self::subOf($idToken);
        try {
            Db::i()->transaction(function () use ($sub, $id) {
                [$b, $rs] = self::myBooking($sub, $id);
                self::cancelAll($rs, '（空き時刻の確認）');
                self::$change = ['sub' => $sub, 'probe' => true];
                try {
                    $r = self::bookInner($b['input'], '');
                } catch (TattooProbe $p) {
                    throw new TattooRollback(['ok' => true, 'slots' => array_map(fn($l) => array_map(fn($c) => $c[0], $l), $p->plan)]);
                }
                throw new TattooRollback(['ok' => false, 'error' => $r['error'] ?? 'closed']);
            });
        } catch (TattooRollback $e) {
            return $e->result;
        } finally {
            self::$change = null;
        }
        return ['ok' => false, 'error' => 'closed'];
    }

    /** 日時を変える：元の予約を取り消し、同じ内容で新しい日時に取る（取れなければ元のまま） */
    public static function change(string $idToken, string $id, string $date, string $time, string $ip): array
    {
        return self::changeWith($idToken, $id, fn(array $b) => [...$b['input'], 'date' => $date, 'time' => $time, 'agree' => true], $ip);
    }

    /** 内容も変える：予約ページで直した内容（元の予約の内容を入れて開いたフォーム）で取り直す（院長 11/29） */
    public static function changeFull(string $idToken, string $id, array $in, string $ip): array
    {
        return self::changeWith($idToken, $id, fn(array $b) => array_diff_key($in, ['action' => 1, 'bookingId' => 1, 'idToken' => 1]), $ip);
    }

    /** 元の予約の内容（予約ページのフォームに入れる。本人だけ） */
    public static function changeLoad(string $idToken, string $id): array
    {
        $sub = self::subOf($idToken);
        [$b, $rs] = self::myBooking($sub, $id);
        $date = clinic_date_of($rs[0]['startAt']);
        return ['ok' => true, 'input' => $b['input'], 'date' => $date, 'time' => self::hm(minutes_of_day($rs[0]['startAt'])), 'label' => self::labelOf($rs), 'fee' => self::feeText($date, (int) ($b['createdAt'] ?? 0))];
    }

    /** 元の予約を空いているものとして $fn を計算する（空き時刻など）。書いたものは元に戻す */
    public static function withoutBooking(string $idToken, string $id, callable $fn): array
    {
        $sub = self::subOf($idToken);
        try {
            Db::i()->transaction(function () use ($sub, $id, $fn) {
                [, $rs] = self::myBooking($sub, $id);
                self::cancelAll($rs, '（空き時刻の確認）');
                throw new TattooRollback($fn());
            });
        } catch (TattooRollback $e) {
            return $e->result;
        }
        return [];
    }

    /** 元の予約を取り消し、$inputOf の内容で取り直す（取れなければ元のまま）。確定の連絡に変更前の日時を入れる */
    private static function changeWith(string $idToken, string $id, callable $inputOf, string $ip): array
    {
        $sub = self::subOf($idToken);
        try {
            return Db::i()->transaction(function () use ($sub, $id, $inputOf, $ip) {
                [$b, $rs] = self::myBooking($sub, $id);
                $fromDate = clinic_date_of($rs[0]['startAt']);
                $from = format_date_ja($fromDate) . ' ' . self::hm(minutes_of_day($rs[0]['startAt']));
                $in = $inputOf($b);
                // 同じ日の中で時間だけ変えるときは、日程変更の料金はかからない（院長 12/26）
                $fee = ($in['date'] ?? '') === $fromDate ? '' : self::feeText($fromDate, (int) ($b['createdAt'] ?? 0));
                self::requireFeeAgree($fee, '日程変更');
                // 前の変更でキャンセル料がかかっていれば、取り直す予約にも引き継ぐ（Store::changeFeeDue）
                $owed = $fee === '' && array_filter($rs, fn($x) => Store::changeFeeDue($x)) !== [];
                self::cancelAll($rs, '本人が予約ページで変更（変更後：' . ($in['date'] ?? '') . ' ' . ($in['time'] ?? '') . '）');
                self::$change = ['sub' => $sub, 'probe' => false, 'from' => $from, 'fee' => $fee];
                $r = self::book($in, $ip);
                if (!($r['ok'] ?? false)) {
                    throw new TattooRollback($r);
                }
                // 予約が入らなかった（その他のご相談の申請になった・いたずら対策の欄）ときは、元の予約を取り消さずに戻す（点検 12/11）
                if (self::$made === [] || !empty($r['request'])) {
                    throw new TattooRollback(['ok' => false, 'error' => 'invalid', 'message' => 'この内容では日時の変更ができません。その他のご相談は、いったんこのご予約を取り消してからお申し込みいただくか、LINE のトークでご連絡ください。']);
                }
                Db::i()->put('sundayBooking', $b['id'], [...$b, 'status' => 'changed', 'changedTo' => $r['bookingId'] ?? '']);
                // 新しい予約のメモに、変更前の日時を残す
                foreach (self::$made as $rid) {
                    $nr = Db::i()->get('reservation', $rid);
                    if (is_array($nr)) {
                        Store::bookingUpdate($rid, ['memo' => trim((string) ($nr['memo'] ?? '') . "\n予約の変更（変更前：{$from}。本人が予約ページで変更）" . ($fee !== '' ? "\n変更の料金：{$fee}" : ($owed ? "\n前の変更の料金：あり（まだいただいていなければ次回ご来院時）" : ''))), 'version' => $nr['version']], self::ACTOR);
                    }
                }
                return $r + ['from' => $from, 'fee' => $fee];
            });
        } catch (TattooRollback $e) {
            return $e->result;
        } finally {
            self::$change = null;
        }
    }

    /** 取り消す。LINE に取り消しの連絡（料金がかかるときはその案内も） */
    public static function cancel(string $idToken, string $id, string $reason = ''): array
    {
        $sub = self::subOf($idToken);
        // キャンセルの理由は必須（院長 12/10）
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        if ($reason === '' || mb_strlen($reason) > 200) {
            throw new StoreError('invalid', 'キャンセルの理由をご入力ください（200文字まで）');
        }
        $r = Db::i()->transaction(function () use ($sub, $id, $reason) {
            [$b, $rs] = self::myBooking($sub, $id);
            $date = clinic_date_of($rs[0]['startAt']);
            $when = format_date_ja($date) . ' ' . self::hm(minutes_of_day($rs[0]['startAt']));
            $fee = self::feeText($date, (int) ($b['createdAt'] ?? 0));
            self::requireFeeAgree($fee, 'キャンセル');
            self::cancelAll($rs, '本人が予約ページで取り消し' . ($fee !== '' ? "（キャンセル料：{$fee}）" : '（キャンセル料なし）') . "\nキャンセルの理由：{$reason}");
            Db::i()->put('sundayBooking', $b['id'], [...$b, 'status' => 'cancelled', 'cancelReason' => $reason]);
            return ['when' => $when, 'label' => self::labelOf($rs), 'fee' => $fee, 'reason' => $reason];
        });
        return self::cancelDone($sub, $r);
    }
}

/** 変更の候補を出すとき、計算した空き時刻を持って抜ける */
final class TattooProbe extends RuntimeException
{
    public function __construct(public array $plan)
    {
        parent::__construct('probe');
    }
}

/** 変更・候補の確認で、書いたものを元に戻して結果を返す */
final class TattooRollback extends RuntimeException
{
    public function __construct(public array $result)
    {
        parent::__construct('rollback');
    }
}

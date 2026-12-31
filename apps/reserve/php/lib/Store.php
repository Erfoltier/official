<?php
declare(strict_types=1);

/**
 * 予約・患者・記録の処理。
 * PHPは1回の通信ごとに起動するので、必要な分だけをデータベースから読む
 * （予約・記録は索引列で「その日」「その患者」の分だけ）。
 */
final class Store
{
    public const INACTIVE = ['cancelled', 'no_show'];
    public const STATUSES = ['booked', 'arrived', 'in_treatment', 'checkout', 'done', 'cancelled', 'no_show'];
    public const STATUS_LABEL = [
        'booked' => '予約', 'arrived' => '来院', 'in_treatment' => '施術中', 'checkout' => '会計待ち',
        'done' => '完了', 'cancelled' => 'キャンセル', 'no_show' => '無断キャンセル',
    ];
    private const FIELD_LABEL = [
        'name' => '氏名', 'kana' => 'フリガナ', 'nameAlt' => '別の表記', 'phone' => '電話', 'email' => 'メール', 'postalCode' => '郵便番号', 'address' => '住所', 'sex' => '性別',
        'chartNo' => '診察券番号', 'm3ChartNo' => 'M3カルテ番号', 'birthDate' => '生年月日', 'caution' => '注意事項あり', 'cautionNote' => '注意事項',
        'memo' => 'メモ', 'history' => '既往歴', 'medications' => '内服歴', 'questionnaireOther' => 'その他の問診票情報', 'lineUserId' => 'LINE紐付け',
        'contactPref' => 'リマインドの送信方法', 'reminderOptOut' => 'リマインドの自動配信',
    ];
    private const FILLABLE = ['kana', 'nameAlt', 'phone', 'email', 'postalCode', 'address', 'sex', 'birthDate', 'm3ChartNo'];
    public const MIN_ACTIVE_LANES = 1;
    public const MAX_ACTIVE_LANES = 30;
    private const MAX_TOTAL_LANES = 100;

    private static ?array $patients = null;
    private static ?array $lanes = null;
    private static ?array $menus = null;
    private static ?array $products = null;
    private static ?array $stages = null;
    private static ?array $seed = null;
    private static bool $scopedTrial = false;

    /** The fixed Hanako API reuses booking validation without unrelated maintenance. */
    public static function withoutMaintenance(callable $operation): mixed
    {
        if (Db::i()->meta('initialized') !== true) {
            throw new StoreError('conflict', '試験用の初期化済みデータが必要です');
        }
        $previous = self::$scopedTrial;
        self::$scopedTrial = true;
        try {
            return $operation();
        } finally {
            self::$scopedTrial = $previous;
        }
    }

    public static function reset(): void
    {
        self::$patients = self::$lanes = self::$menus = self::$products = self::$stages = self::$seed = null;
    }

    // ---- 初期データ・読み込み ----

    private static function seed(): array
    {
        // 初期データ：新しい院は汎用の最小限（seed-standard.json）。config.php の 'seed' => 'ishida' でいしだ皮フ科の内容
        $name = preg_match('/^[a-z0-9-]{1,40}$/', (string) (config()['seed'] ?? '')) ? (string) config()['seed'] : 'standard';
        return self::$seed ??= json_decode((string) file_get_contents(RESERVE_ROOT . "/seed/seed-{$name}.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    /** 初回だけ、Airリザーブから移したレーン・メニューを入れる */
    public static function init(): void
    {
        if (self::$scopedTrial) return;
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $db = Db::i();
        if (!$db->meta('initialized')) {
            $db->transaction(function () use ($db) {
                if ($db->meta('initialized')) {
                    return; // 同時に来た別の通信が先に入れた
                }
                foreach (self::seed()['lanes'] as $l) {
                    $db->put('lane', $l['id'], $l);
                }
                foreach (self::seed()['menus'] as $m) {
                    $db->put('menu', $m['id'], $m);
                }
                $db->setMeta('initialized', true);
            });
        }
        // 予約枠時間一覧・ホームページから足したメニュー（既存のデータにも1回だけ。同じIDや同じ名前があれば足さない）
        if (!$db->meta('slotMenusSeeded')) {
            $db->transaction(function () use ($db) {
                if ($db->meta('slotMenusSeeded')) {
                    return;
                }
                $have = $db->all('menu');
                $names = [];
                foreach ($have as $m) {
                    $names[$m['name']] = true;
                }
                foreach (self::seed()['slotMenus'] ?? [] as $m) {
                    if (!isset($have[$m['id']]) && !isset($names[$m['name']])) {
                        $db->put('menu', $m['id'], $m);
                    }
                }
                $db->setMeta('slotMenusSeeded', true);
            });
        }
        // 状態（院ごとに増減できる）も同じく1回だけ入れる
        if (!$db->meta('stagesSeeded')) {
            $db->transaction(function () use ($db) {
                if ($db->meta('stagesSeeded')) {
                    return;
                }
                if ($db->count('stage') === 0) {
                    foreach (self::seed()['stages'] ?? [] as $s) {
                        $db->put('stage', $s['id'], $s);
                    }
                }
                $db->setMeta('stagesSeeded', true);
            });
        }
        // スキンケア・内服のプリセット（あとから追加した機能なので、既存のデータにも1回だけ入れる）
        if (!$db->meta('productsSeeded')) {
            $db->transaction(function () use ($db) {
                if ($db->meta('productsSeeded')) {
                    return;
                }
                if ($db->count('product') === 0) {
                    foreach (self::seed()['products'] ?? [] as $p) {
                        $db->put('product', $p['id'], $p);
                    }
                }
                $db->setMeta('productsSeeded', true);
            });
        }
        // 最初に入れた見本のスキンケア・内服（値段なし）は、料金表を候補に使うようになったので片付ける（手を加えたものは残す）
        if (!$db->meta('demoProductsRetired')) {
            $db->transaction(function () use ($db) {
                if ($db->meta('demoProductsRetired')) {
                    return;
                }
                $demo = [];
                foreach (self::seed()['products'] ?? [] as $p) {
                    $demo[$p['id']] = $p['name'];
                }
                foreach ($db->all('product') as $id => $p) {
                    if (empty($p['deleted']) && ($demo[$id] ?? null) === $p['name'] && $p['priceYen'] === null) {
                        $db->put('product', $id, [...$p, 'active' => false, 'deleted' => true]);
                    }
                }
                $db->setMeta('demoProductsRetired', true);
            });
        }
        // 書類に載せる院名・住所（あとから追加した項目なので、既存の院の設定にも1回だけ入れる）
        if (!$db->meta('docInfoSeeded')) {
            $db->transaction(function () use ($db) {
                if ($db->meta('docInfoSeeded')) {
                    return;
                }
                $seed = self::seed()['clinic'] ?? [];
                $cur = $db->meta('clinic');
                if ($cur !== null) {
                    foreach (['docName', 'address'] as $k) {
                        if (!isset($cur[$k]) && !empty($seed[$k])) {
                            $cur[$k] = $seed[$k];
                        }
                    }
                    $db->setMeta('clinic', $cur);
                }
                $db->setMeta('docInfoSeeded', true);
            });
        }
        // 自費商品の料金（スプレッドシート）：Apps Script がまだ送っていなければ、作った時点の内容を1回だけ入れる
        if (!$db->meta('sheetPricesSeeded')) {
            $sp = self::seed()['sheetPrices'] ?? null;
            $has = false;
            foreach ($sp ? $db->all('price') : [] as $p) {
                if (($p['url'] ?? null) === "sheet:{$sp['sheet']}") {
                    $has = true;
                    break;
                }
            }
            if ($sp && !$has) {
                self::receiveSheetPrices($sp['sheet'], $sp['items']);
            }
            $db->setMeta('sheetPricesSeeded', true);
        }
        // 試作で入れたサンプル患者（カルテ番号10001〜10120・電話0120-000-…）を、削除済みかどうかにかかわらず予約・記録ごと完全に消す（1回だけ）
        // （手元の試験でサンプル患者を使うときだけ、config.php の keep_sample_patients で残す）
        if (!$db->meta('samplePatientsPurgedAll') && empty(config()['keep_sample_patients'])) {
            self::purgeSamplePatients();
        }
        // 設定のバックアップ：まだ記録がなければ、今の設定を「記録を始めた時点」として残す
        self::ensureBaseline();
        // 削除から90日たったファイルの中身を消す（1日1回）
        self::purgeDeletedFiles();
        // リマインド：決まった時刻を過ぎていたら、この通信の応答を返したあとに送る（有効にしたときだけ・5分に1回だけ見る）
        if (PHP_SAPI !== 'cli' && (Reminder::settings()['enabled'] ?? false)) {
            register_shutdown_function(static function (): void {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                try {
                    Reminder::tick();
                } catch (Throwable $e) {
                    error_log('reminder tick: ' . get_class($e));
                }
            });
        }
    }

    /** 試作のサンプル患者か（カルテ番号10001〜10120・電話0120-000-xxx の両方がそろうものだけ） */
    public static function isSamplePatient(array $p): bool
    {
        $no = (string) ($p['chartNo'] ?? '');
        return preg_match('/^0120-000-\d{3}$/', (string) ($p['phone'] ?? ''))
            && preg_match('/^1\d{4}$/', $no) && (int) $no >= 10001 && (int) $no <= 10120;
    }

    /**
     * サンプル患者を、予約・施術メモ・ファイル（中身も）・見積・同意書・カルテ・変更履歴ごと消す。
     * 問診票の回答は Google から来た本物の回答なので消さず、結びつきだけ外す。消した人数だけを操作ログに残す
     * @return array{patients: int, records: int}
     */
    public static function purgeSamplePatients(): array
    {
        $db = Db::i();
        $out = $db->transaction(function () use ($db) {
            $patients = 0;
            $records = 0;
            foreach ($db->all('patient') as $id => $p) {
                if (!self::isSamplePatient($p)) {
                    continue;
                }
                $id = (string) $id;
                foreach (['reservation', 'visitNote', 'file', 'estimate', 'consent', 'chart'] as $kind) {
                    foreach ($db->where($kind, 'k2', $id) as $rid => $rec) {
                        if ($kind === 'file') {
                            $db->deleteBlob((string) $rid);
                            $db->deleteBlob('thumb:' . $rid);
                        }
                        $db->delete($kind, (string) $rid);
                        $records++;
                    }
                }
                foreach ($db->where('questionnaire', 'k2', $id) as $qid => $q) {
                    unset($q['patientId']);
                    $db->put('questionnaire', (string) $qid, $q);
                }
                $db->delete('patientHistory', $id);
                $db->delete('patient', $id);
                $patients++;
            }
            $db->setMeta('samplePatientsPurgedAll', ['at' => now_iso(), 'patients' => $patients, 'records' => $records]);
            if ($patients > 0) {
                Auth::audit(['id' => 'system', 'name' => 'システム'], "サンプル患者{$patients}人を、予約・記録{$records}件ごと完全に削除");
            }
            return ['patients' => $patients, 'records' => $records];
        });
        self::$patients = null;
        return $out;
    }

    /** 院の設定（院名・診療時間・刻み）。画面から変更したものがあればそれを使う */
    public static function clinic(): array
    {
        self::init();
        return Db::i()->meta('clinic') ?? config()['clinic'] ?? self::seed()['clinic'];
    }

    /**
     * 患者向けの表示（LINE の予約申請フォーム・問診票の見出し、受け付ける日）。ログインなしのページから読むので、秘密の値は入れない。
     * 正式な院名が空なら、書類に載せる院名 → 院名の順に使う。受け付ける曜日が未設定なら毎日
     */
    public static function publicInfo(): array
    {
        $c = self::clinic();
        $name = (string) ($c['name'] ?? '');
        return [
            'name' => $name,
            'publicName' => (string) ($c['publicName'] ?? '') ?: ((string) ($c['docName'] ?? '') ?: $name),
            'publicNameEn' => (string) ($c['publicNameEn'] ?? ''),
            // 美容皮膚科の予約ページから送る文面（控え・件名・署名）の院名。空なら正式な院名（院長 12/19：いしだ美容皮膚科）
            'bookingName' => (string) ($c['bookingName'] ?? '') ?: ((string) ($c['publicName'] ?? '') ?: ((string) ($c['docName'] ?? '') ?: $name)),
            'department' => (string) ($c['department'] ?? ''),
            'privacyUrl' => (string) ($c['privacyUrl'] ?? ''),
            'homepageUrl' => (string) ($c['homepageUrl'] ?? ''),
            // アクセス（地図・道順）のページ。予約確定の案内で住所の代わりに出す（空なら住所）
            'accessUrl' => (string) ($c['accessUrl'] ?? ''),
            'intakeHours' => (string) ($c['intakeHours'] ?? ''),
            'address' => (string) ($c['address'] ?? ''),
            'intakeWeekdays' => array_values(array_map('intval', (array) ($c['intakeWeekdays'] ?? [0, 1, 2, 3, 4, 5, 6]))),
            // 予約申請フォームに「カウンセリング（ゼオスキン）」の区分を出すか（共同利用の文言を院長・オーナーが確かめてから有効にする）
            'intakeCounseling' => (bool) ($c['intakeCounseling'] ?? false),
            'intakeSpecialDates' => array_values(array_filter((array) ($c['intakeSpecialDates'] ?? []), fn($d) => is_string($d) && is_date_string($d))),
        ];
    }

    public static function updateClinic(array $input, ?array $by = null): array
    {
        $next = self::clinic();
        if (isset($input['name'])) {
            $next['name'] = self::checkText('院名', $input['name'], 40, true);
        }
        foreach (['slotMin', 'dayStartMin', 'dayEndMin'] as $k) {
            if (isset($input[$k])) {
                $next[$k] = $input[$k];
            }
        }
        // 書類に載せる院の情報（空で消す）
        foreach ([['docName', '書類に載せる院名', 60], ['address', '住所', 120], ['phone', '電話番号', 30], ['issuer', '発行者', 60]] as [$k, $label, $max]) {
            if (!isset($input[$k])) {
                continue;
            }
            $v = self::checkText($label, $input[$k], $max, false);
            if ($v !== '') {
                $next[$k] = $v;
            } else {
                unset($next[$k]);
            }
        }
        // 患者向けの表示（空で消す）
        foreach ([['publicName', '患者向けの院名', 60], ['publicNameEn', '英語の院名', 80], ['department', '診療科の名前', 30], ['bookingName', '予約ページの文面の院名', 60]] as [$k, $label, $max]) {
            if (isset($input[$k])) {
                $v = self::checkText($label, $input[$k], $max, false);
                if ($v !== '') {
                    $next[$k] = $v;
                } else {
                    unset($next[$k]);
                }
            }
        }
        if (isset($input['intakeHours'])) {
            $v = self::checkNote('予約申請フォームの受付日時の案内', $input['intakeHours'], 120);
            if ($v !== '') {
                $next['intakeHours'] = $v;
            } else {
                unset($next['intakeHours']);
            }
        }
        foreach ([['privacyUrl', 'プライバシーポリシーのアドレス'], ['homepageUrl', 'ホームページのアドレス'], ['accessUrl', 'アクセスのページのアドレス']] as [$k, $label]) {
            if (isset($input[$k])) {
                $v = trim((string) $input[$k]);
                if ($v === '') {
                    unset($next[$k]);
                } elseif (!preg_match('#^https://[^\s<>"]+$#', $v)) {
                    throw new StoreError('invalid', "{$label}は https:// で始まる形で入力してください");
                } else {
                    $next[$k] = $v;
                }
            }
        }
        if (isset($input['intakeWeekdays'])) {
            $days = array_values(array_unique($input['intakeWeekdays']));
            sort($days);
            $next['intakeWeekdays'] = $days;
        }
        if (array_key_exists('intakeCounseling', $input)) {
            $next['intakeCounseling'] = (bool) $input['intakeCounseling'];
        }
        // オンラインカウンセリングの Web 予約（受け付けるか・レーン・開ける日時）
        if (array_key_exists('onlineCsEnabled', $input)) {
            $next['onlineCsEnabled'] = (bool) $input['onlineCsEnabled'];
        }
        if (array_key_exists('onlineCsLaneId', $input)) {
            $lane = (string) $input['onlineCsLaneId'];
            if ($lane !== '' && !isset(self::lanes()[$lane])) {
                throw new StoreError('invalid', 'オンラインカウンセリングのレーンが見つかりません');
            }
            $next['onlineCsLaneId'] = $lane;
        }
        if (isset($input['onlineCsSlots'])) {
            $next['onlineCsSlots'] = OnlineCs::normalizeWindows($input['onlineCsSlots']);
        }
        // タトゥー・アートメイク除去（日曜）の Web 予約（受け付けるか・照射と説明のレーンとメニュー・開ける日時）
        if (array_key_exists('tattooEnabled', $input)) {
            $next['tattooEnabled'] = (bool) $input['tattooEnabled'];
        }
        foreach (['tattooLaneId' => '照射', 'tattooExplainLaneId' => '初診説明'] as $k => $label) {
            if (array_key_exists($k, $input)) {
                $lane = (string) $input[$k];
                if ($lane !== '' && !isset(self::lanes()[$lane])) {
                    throw new StoreError('invalid', "タトゥー除去の{$label}のレーンが見つかりません");
                }
                $next[$k] = $lane;
            }
        }
        foreach (['tattooMenuId' => '照射', 'tattooExplainMenuId' => '初診説明'] as $k => $label) {
            if (array_key_exists($k, $input)) {
                $menu = (string) $input[$k];
                if ($menu !== '' && !in_array($menu, array_column(self::sortedMenus(), 'id'), true)) {
                    throw new StoreError('invalid', "タトゥー除去の{$label}のメニューが見つかりません");
                }
                $next[$k] = $menu;
            }
        }
        // LINE の中でタトゥーの予約ページを開く LIFF アプリの ID（例：1234567890-AbCdEfGh）。空で消す
        if (array_key_exists('tattooLiffId', $input)) {
            $v = trim((string) $input['tattooLiffId']);
            if ($v !== '' && !preg_match('/^\d{6,20}-[A-Za-z0-9]{4,40}$/', $v)) {
                throw new StoreError('invalid', 'LIFF ID の形が正しくありません（例：1234567890-AbCdEfGh）');
            }
            $next['tattooLiffId'] = $v;
        }
        if (isset($input['tattooSlots'])) {
            $next['tattooSlots'] = TattooBooking::normalizeWindows($input['tattooSlots']);
        }
        // 照射が使う機器の名前（同じ名前の日曜メニューと時間が重ならないようにする）
        // 日曜メニューのうち、タトゥー除去・アートメイク除去をそれぞれ受け付けるか
        // 予約申請フォームの希望日時に、日曜の予約ページへの案内を出すか（院長 11/26：日曜をやるときだけオン）
        // 水曜・祝日の予約ページ（院長 12/9）：タトゥー・アートメイク除去を受けるか、公開しているか
        // 水曜・祝日の医師レーン：18:30 を越える枠を空いていても出すか（院長 12/10：普段は 15:00〜18:30 が埋まったときだけ）
        foreach (['weekdayTattooOn', 'weekdayArtmakeOn', 'weekdayLive', 'weekdayDoctorLateAlways'] as $k) {
            if (array_key_exists($k, $input)) {
                $next[$k] = (bool) $input[$k];
            }
        }
        // 水曜・祝日の受付時間（1行に「10:00-18:30」。昼休みがあれば2行）
        if (array_key_exists('weekdayHours', $input)) {
            $lines = [];
            $plain = [];
            $dated = [];
            foreach (preg_split('/\R/u', normalize_width((string) $input['weekdayHours'])) as $l) {
                // 日付を付けた行は、その日だけの受付時間（院長 12/11。例：2026-12-23 10:00-17:00）
                $day = '';
                if (preg_match('/^\s*(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})\s+(.*)$/u', $l, $dm)) {
                    $day = sprintf('%04d-%02d-%02d', $dm[1], $dm[2], $dm[3]);
                    $l = $dm[4];
                    if (!is_date_string($day)) {
                        throw new StoreError('invalid', '水曜・祝日の受付時間の日付が正しくありません（例：2026-12-23 10:00-17:00）');
                    }
                }
                $l = preg_replace('/\s+|〜|~|～/u', '-', trim($l));
                $l = preg_replace('/-+/', '-', (string) $l);
                if ($l === '') {
                    continue;
                }
                if (!preg_match('/^([01]?\d|2[0-3]):[0-5]\d-([01]?\d|2[0-3]):[0-5]\d$/', $l)) {
                    throw new StoreError('invalid', '水曜・祝日の受付時間は「10:00-18:30」の形で1行ずつ入れてください（その日だけなら「2026-12-23 10:00-17:00」）');
                }
                if ($day !== '') {
                    $dated[] = "{$day} {$l}";
                } else {
                    $plain[] = $l;
                }
            }
            sort($dated);
            $next['weekdayHours'] = implode("\n", [...array_slice($plain, 0, 4), ...array_slice($dated, 0, 120)]);
        }
        foreach (['tattooKindOn', 'artmakeKindOn', 'sundayIntakeLink'] as $k) {
            if (array_key_exists($k, $input)) {
                $next[$k] = (bool) $input[$k];
            }
        }
        // 日曜の予約ページの並び順と、タトゥー・アートメイク除去の分類（院長 11/19：まず分類を選び、次にメニュー）
        if (isset($input['sundayOrder'])) {
            $order = [];
            foreach ((array) $input['sundayOrder'] as $k) {
                if (is_string($k) && preg_match('/^(tattoo|artmake|[a-z0-9]{4,20})$/', $k) && !in_array($k, $order, true)) {
                    $order[] = $k;
                }
            }
            $next['sundayOrder'] = array_slice($order, 0, 80);
        }
        if (array_key_exists('removalCategory', $input)) {
            $next['removalCategory'] = mb_substr(js_trim(normalize_width((string) $input['removalCategory'])), 0, 20);
        }
        if (array_key_exists('tattooMachine', $input)) {
            $next['tattooMachine'] = mb_substr(js_trim((string) $input['tattooMachine']), 0, 30);
        }
        // 日曜の予約ページで、タトゥー以外に患者が選べるメニュー（院が受付を許可したものだけ）
        if (isset($input['sundayMenus'])) {
            $next['sundayMenus'] = TattooBooking::normalizeItems($input['sundayMenus'], array_keys(self::lanes()), array_column(self::sortedMenus(), 'id'));
        }
        // 以前の受付枠の項目（11/17 に取りやめ）は残さない
        unset($next['counselingLaneId'], $next['counselingSlots']);
        if (isset($input['intakeSpecialDates'])) {
            $dates = array_values(array_unique($input['intakeSpecialDates']));
            sort($dates);
            $next['intakeSpecialDates'] = $dates;
        }
        if (isset($input['estimateNote'])) {
            $next['estimateNote'] = self::checkNote('見積書の注意書き', $input['estimateNote'], 2000);
        }
        if (isset($input['estimateValidDays'])) {
            $next['estimateValidDays'] = $input['estimateValidDays'];
        }
        if (isset($input['estimatePaper'])) {
            $next['estimatePaper'] = $input['estimatePaper'];
        }
        // 標準に戻すときは項目を消す
        if (isset($input['theme'])) {
            if ($input['theme'] === 'default') {
                unset($next['theme']);
            } else {
                $next['theme'] = $input['theme'];
            }
        }
        if ($next['dayStartMin'] % 5 !== 0 || $next['dayEndMin'] % 5 !== 0) {
            throw new StoreError('invalid', '時刻は5分単位で指定してください');
        }
        if ($next['dayEndMin'] - $next['dayStartMin'] < 60) {
            throw new StoreError('invalid', '閉院時間は開院時間の1時間以上あとにしてください');
        }
        Db::i()->setMeta('clinic', $next);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, '院の設定（診療時間など）を変更');
        }
        return $next;
    }

    /** 問診票の照合用：名前（整えたもの）→ 患者ID */
    private static ?array $nameIndex = null;

    private static function &patients(): array
    {
        self::init();
        if (self::$patients === null) {
            self::$patients = Db::i()->all('patient');
        }
        return self::$patients;
    }

    private static function &lanes(): array
    {
        self::init();
        if (self::$lanes === null) {
            self::$lanes = Db::i()->all('lane');
        }
        return self::$lanes;
    }

    private static function &menus(): array
    {
        self::init();
        if (self::$menus === null) {
            self::$menus = Db::i()->all('menu');
        }
        return self::$menus;
    }

    private static function &products(): array
    {
        self::init();
        if (self::$products === null) {
            self::$products = Db::i()->all('product');
        }
        return self::$products;
    }

    private static function putProduct(array $p): void
    {
        Db::i()->put('product', $p['id'], $p);
        $all = &self::products();
        $all[$p['id']] = $p;
    }

    private static function sortedProducts(): array
    {
        return self::byOrder(array_filter(self::products(), fn($p) => empty($p['deleted'])));
    }

    /** プリセットを削除する（施術歴の記録は名前で残っているので、そのまま表示される） */
    public static function deleteProduct(string $id, ?array $by = null): void
    {
        $cur = self::products()[$id] ?? null;
        if (!$cur || !empty($cur['deleted'])) {
            throw new StoreError('not_found', 'プリセットが見つかりません');
        }
        self::putProduct([...$cur, 'active' => false, 'deleted' => true]);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, 'スキンケア・内服のプリセットを削除', $id);
        }
    }

    private static function validateProduct(array $p): array
    {
        $name = self::checkText('名前', $p['name'], 60, true);
        foreach (self::products() as $o) {
            if ($o['id'] !== $p['id'] && empty($o['deleted']) && search_key($o['name']) === search_key($name)) {
                throw new StoreError('invalid', '同じ名前のプリセットがあります');
            }
        }
        if ($p['priceYen'] !== null && !(is_int($p['priceYen']) && $p['priceYen'] >= 0 && $p['priceYen'] <= 10_000_000)) {
            throw new StoreError('invalid', '価格の指定が正しくありません');
        }
        return [...$p, 'name' => $name];
    }

    public static function createProduct(array $input, ?array $by = null): array
    {
        if (count(self::sortedProducts()) >= 500) {
            throw new StoreError('invalid', '登録できる数を超えています');
        }
        $p = self::validateProduct([
            'id' => new_id('prod'),
            'name' => $input['name'] ?? '',
            'category' => $input['category'] ?? 'skincare',
            'priceYen' => array_key_exists('priceYen', $input) ? $input['priceYen'] : null,
            'order' => max([-1, ...array_column(self::products(), 'order')]) + 1,
            'active' => $input['active'] ?? true,
        ]);
        self::putProduct($p);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, 'スキンケア・内服のプリセットを追加', $p['id']);
        }
        return $p;
    }

    public static function updateProduct(string $id, array $input, ?array $by = null): array
    {
        $cur = self::products()[$id] ?? null;
        if (!$cur || !empty($cur['deleted'])) {
            throw new StoreError('not_found', 'プリセットが見つかりません');
        }
        $next = self::validateProduct([...$cur, ...$input, 'id' => $cur['id'], 'order' => $cur['order']]);
        self::putProduct($next);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, 'スキンケア・内服のプリセットを変更', $id);
        }
        return $next;
    }

    public static function reorderProducts(array $ids, ?array $by = null): array
    {
        return Db::i()->transaction(function () use ($ids, $by) {
            $items = array_column(self::sortedProducts(), null, 'id');
            self::checkOrder($ids, $items);
            foreach ($ids as $i => $id) {
                self::putProduct([...$items[$id], 'order' => $i]);
            }
            self::snapshotSettings();
            if ($by) {
                Auth::audit($by, 'スキンケア・内服のプリセットを並べ替え');
            }
            return self::sortedProducts();
        });
    }

    // ---- 設定のバックアップ（自動）と復元 ----

    public const RESTORE_POINTS = [
        ['key' => '1d', 'label' => '1日前', 'days' => 1],
        ['key' => '1w', 'label' => '1週間前', 'days' => 7],
        ['key' => '1m', 'label' => '1か月前', 'days' => 30],
        ['key' => '3m', 'label' => '3か月前', 'days' => 91],
        ['key' => '6m', 'label' => '6か月前', 'days' => 182],
        ['key' => '1y', 'label' => '1年前', 'days' => 365],
    ];

    private static function settingsData(): array
    {
        return [
            'clinic' => self::clinic(),
            'lanes' => array_values(self::lanes()),
            'menus' => array_values(self::menus()),
            'stages' => array_values(self::stages()),
            'products' => array_values(self::products()),
        ];
    }

    private static function snapshots(): array
    {
        $list = array_values(Db::i()->all('settingsSnapshot'));
        usort($list, fn($a, $b) => strcmp($a['at'], $b['at']));
        return $list;
    }

    /** 記録がなければ、今の設定を「記録を始めた時点」として残す */
    private static function ensureBaseline(): void
    {
        if (Db::i()->count('settingsSnapshot') === 0) {
            Db::i()->put('settingsSnapshot', 'snap-baseline', ['id' => 'snap-baseline', 'at' => now_iso(), 'baseline' => true, 'data' => self::settingsData()]);
        }
    }

    /** 設定を変えたあとに、その時点の設定一式を保存する（1分以内は1つにまとめ、8日より前は1日1つ、400日より前は消す） */
    private static function snapshotSettings(): void
    {
        $db = Db::i();
        $now = (int) floor(microtime(true) * 1000);
        $list = self::snapshots();
        $last = end($list) ?: null;
        if ($last && empty($last['baseline']) && $now - parse_ms($last['at']) < 60_000) {
            $db->delete('settingsSnapshot', $last['id']);
        }
        $id = 'snap-' . base_convert((string) $now, 10, 36);
        $db->put('settingsSnapshot', $id, ['id' => $id, 'at' => now_iso(), 'data' => self::settingsData()]);
        $keepAll = $now - 8 * 86_400_000;
        $drop = $now - 400 * 86_400_000;
        $byDay = [];
        foreach (self::snapshots() as $s) {
            if (!empty($s['baseline'])) {
                continue;
            }
            $t = parse_ms($s['at']);
            if ($t < $drop) {
                $db->delete('settingsSnapshot', $s['id']);
            } elseif ($t < $keepAll) {
                $day = clinic_date_of($s['at']);
                if (isset($byDay[$day])) {
                    $db->delete('settingsSnapshot', $byDay[$day]);
                }
                $byDay[$day] = $s['id'];
            }
        }
    }

    private static function snapshotAt(int $t): ?array
    {
        $found = null;
        $list = self::snapshots();
        foreach ($list as $s) {
            if (!empty($s['baseline']) || parse_ms($s['at']) <= $t) {
                $found = $s;
            }
        }
        return $found ?? ($list[0] ?? null);
    }

    private static function summarize(array $d): array
    {
        $hm = fn(int $m) => intdiv($m, 60) . ':' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT);
        return [
            'clinic' => "{$d['clinic']['name']} " . $hm($d['clinic']['dayStartMin']) . '〜' . $hm($d['clinic']['dayEndMin']),
            'lanes' => count(array_filter($d['lanes'], fn($x) => $x['active'])),
            'menus' => count(array_filter($d['menus'], fn($x) => $x['active'])),
            'stages' => count(array_filter($d['stages'], fn($x) => empty($x['deleted']) && $x['active'])),
            'products' => count(array_filter($d['products'], fn($x) => empty($x['deleted']) && $x['active'])),
        ];
    }

    public static function listRestorePoints(): array
    {
        self::ensureBaseline();
        $now = (int) floor(microtime(true) * 1000);
        $points = [];
        foreach (self::RESTORE_POINTS as $p) {
            $t = $now - $p['days'] * 86_400_000;
            $snap = self::snapshotAt($t);
            $points[] = [
                'key' => $p['key'],
                'label' => $p['label'],
                'at' => $snap && empty($snap['baseline']) ? $snap['at'] : null,
                'available' => (bool) $snap,
                'oldest' => $snap && (!empty($snap['baseline']) || parse_ms($snap['at']) > $t),
                'summary' => $snap ? self::summarize($snap['data']) : null,
            ];
        }
        return ['current' => self::summarize(self::settingsData()), 'points' => $points];
    }

    /** 設定（診療時間・レーン・メニュー・状態・スキンケア・内服）を、指定した時点の状態に戻す */
    public static function restoreSettings(string $key, ?array $by = null): void
    {
        self::ensureBaseline();
        Db::i()->transaction(function () use ($key, $by) {
            $point = null;
            foreach (self::RESTORE_POINTS as $p) {
                if ($p['key'] === $key) {
                    $point = $p;
                }
            }
            if (!$point) {
                throw new StoreError('invalid', '戻す時点の指定が正しくありません');
            }
            $snap = self::snapshotAt((int) floor(microtime(true) * 1000) - $point['days'] * 86_400_000);
            if (!$snap) {
                throw new StoreError('invalid', '戻せる設定の記録がありません');
            }
            $d = $snap['data'];
            Db::i()->setMeta('clinic', $d['clinic']);
            // その時点にあったものはその内容に戻す。あとから作ったものは消さずに隠す（予約・記録が参照しているため）
            $ids = array_column($d['lanes'], 'id');
            foreach ($d['lanes'] as $x) {
                self::putLane($x);
            }
            foreach (self::lanes() as $x) {
                if (!in_array($x['id'], $ids, true) && $x['active']) {
                    self::putLane([...$x, 'active' => false]);
                }
            }
            $ids = array_column($d['menus'], 'id');
            foreach ($d['menus'] as $x) {
                self::putMenu($x);
            }
            foreach (self::menus() as $x) {
                if (!in_array($x['id'], $ids, true) && $x['active']) {
                    self::putMenu([...$x, 'active' => false]);
                }
            }
            $ids = array_column($d['stages'], 'id');
            foreach ($d['stages'] as $x) {
                self::putStage($x);
            }
            foreach (self::stages() as $x) {
                if (!in_array($x['id'], $ids, true) && empty($x['deleted'])) {
                    self::putStage([...$x, 'active' => false, 'deleted' => true]);
                }
            }
            $ids = array_column($d['products'], 'id');
            foreach ($d['products'] as $x) {
                self::putProduct($x);
            }
            foreach (self::products() as $x) {
                if (!in_array($x['id'], $ids, true) && empty($x['deleted'])) {
                    self::putProduct([...$x, 'active' => false, 'deleted' => true]);
                }
            }
            if ($by) {
                Auth::audit($by, "設定を{$point['label']}の状態に戻した");
            }
            self::snapshotSettings();
        });
    }

    // ---- 状態（予約・来院済・医師待ち…。院ごとに増減できる） ----

    private static function &stages(): array
    {
        self::init();
        if (self::$stages === null) {
            self::$stages = Db::i()->all('stage');
        }
        return self::$stages;
    }

    private static function putStage(array $s): void
    {
        Db::i()->put('stage', $s['id'], $s);
        $all = &self::stages();
        $all[$s['id']] = $s;
    }

    private static function sortedStages(): array
    {
        return self::byOrder(self::stages());
    }

    /** 設定画面に出す状態（削除したものを除く） */
    private static function liveStages(): array
    {
        return array_values(array_filter(self::sortedStages(), fn($s) => empty($s['deleted'])));
    }

    /**
     * 状態を削除する。過去にその状態を付けた予約の表示のため、記録は「削除済み」として残し、
     * 設定画面と予約の詳細のボタンからは消える。「予約」は基本の状態なので削除できない
     */
    public static function deleteStage(string $id, ?array $by = null): void
    {
        $cur = self::stages()[$id] ?? null;
        if (!$cur || !empty($cur['deleted'])) {
            throw new StoreError('not_found', '状態が見つかりません');
        }
        if ($id === 'stage-booked') {
            throw new StoreError('invalid', '「予約」は基本の状態なので削除できません（使わない場合は非表示にしてください）');
        }
        if ($cur['active'] && count(array_filter(self::liveStages(), fn($x) => $x['active'])) <= 1) {
            throw new StoreError('invalid', '表示する状態は1つ以上必要です');
        }
        self::putStage([...$cur, 'active' => false, 'deleted' => true]);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, '状態を削除', $id);
        }
    }

    /** 予約の状態の表示名（自由入力ならその文字。キャンセルはそのまま） */
    public static function stageLabelOf(array $r): string
    {
        if (self::inactive($r)) {
            return self::STATUS_LABEL[$r['status']];
        }
        $s = isset($r['stageId']) ? (self::stages()[$r['stageId']] ?? null) : null;
        // 以前の版で「自由入力」を状態として選んでいた予約は、段階から決める
        if (!$s || $s['free']) {
            $s = self::stages()[self::seed()['stageForStatus'][$r['status']] ?? ''] ?? null;
        }
        $label = $s['label'] ?? self::STATUS_LABEL[$r['status']];
        return !empty($r['stageText']) ? "{$label}・{$r['stageText']}" : $label;
    }

    private static function validateStage(array $s): array
    {
        $label = self::checkText('状態の名前', $s['label'], 12, true);
        foreach (self::stages() as $o) {
            if ($o['id'] !== $s['id'] && empty($o['deleted']) && $o['label'] === $label) {
                throw new StoreError('invalid', '同じ名前の状態があります');
            }
        }
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $s['color'])) {
            throw new StoreError('invalid', '色の指定が正しくありません');
        }
        return [...$s, 'label' => $label];
    }

    public static function createStage(array $input, ?array $by = null): array
    {
        if (count(self::liveStages()) >= 60) {
            throw new StoreError('invalid', '登録できる数を超えています');
        }
        $s = self::validateStage([
            'id' => new_id('stage'),
            'label' => $input['label'] ?? '',
            'color' => $input['color'] ?? '#6366f1',
            'phase' => $input['phase'] ?? 'arrived',
            'free' => $input['free'] ?? false,
            'order' => max([-1, ...array_column(self::stages(), 'order')]) + 1,
            'active' => $input['active'] ?? true,
        ]);
        self::putStage($s);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, '状態を追加', $s['id']);
        }
        return $s;
    }

    public static function updateStage(string $id, array $input, ?array $by = null): array
    {
        $cur = self::stages()[$id] ?? null;
        if (!$cur || !empty($cur['deleted'])) {
            throw new StoreError('not_found', '状態が見つかりません');
        }
        $next = self::validateStage([...$cur, ...$input, 'id' => $cur['id'], 'order' => $cur['order']]);
        if ($cur['active'] && !$next['active'] && count(array_filter(self::liveStages(), fn($x) => $x['active'])) <= 1) {
            throw new StoreError('invalid', '表示する状態は1つ以上必要です');
        }
        self::putStage($next);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, '状態を変更', $id);
        }
        return $next;
    }

    public static function reorderStages(array $ids, ?array $by = null): array
    {
        return Db::i()->transaction(function () use ($ids, $by) {
            $items = array_column(self::liveStages(), null, 'id');
            self::checkOrder($ids, $items);
            foreach ($ids as $i => $id) {
                self::putStage([...$items[$id], 'order' => $i]);
            }
            self::snapshotSettings();
            if ($by) {
                Auth::audit($by, '状態を並べ替え');
            }
            return self::liveStages();
        });
    }

    private static function putPatient(array $p): void
    {
        Db::i()->put('patient', $p['id'], $p);
        $all = &self::patients();
        $all[$p['id']] = $p;
        self::$similarIndex = null;
    }

    private static function putLane(array $l): void
    {
        Db::i()->put('lane', $l['id'], $l);
        $all = &self::lanes();
        $all[$l['id']] = $l;
    }

    private static function putMenu(array $m): void
    {
        Db::i()->put('menu', $m['id'], $m);
        $all = &self::menus();
        $all[$m['id']] = $m;
    }

    private static function putReservation(array $r): void
    {
        Db::i()->put('reservation', $r['id'], $r);
        if (!self::$scopedTrial) self::linkLineFromReservation($r);
    }

    /**
     * 予約に予約申請ID（欄・メモ）があり、患者の LINE がまだなら、申請の LINE をその場で患者に連携する。
     * 予約の保存（入力・変更・Air の取り込み・自動予約・外部連携）はすべて putReservation を通るので、ここ1か所で足りる。
     * 申請の方が後から届いたときは linkLineForRequest、取りこぼしの拾い直しは autoLinkLines（どちらもこれを使う）
     */
    private static function linkLineFromReservation(array $r, ?array $by = null): bool
    {
        $pid = (string) ($r['patientId'] ?? '');
        $text = ($r['requestId'] ?? '') . ' ' . strip_tags((string) ($r['memo'] ?? ''));
        if ($pid === '' || !preg_match('/R\d{14}[0-9A-F]{8}/i', $text)) {
            return false;
        }
        try {
            $p = self::patients()[$pid] ?? null;
            if (!$p || !empty($p['deleted']) || !empty($p['lineUserId'])) {
                return false;
            }
            [$uid] = self::reservationLine($r, $p);
            if ($uid === null) {
                return false;
            }
            $now = now_iso();
            self::putPatient([...$p, 'lineUserId' => $uid, 'version' => $p['version'] + 1, 'updatedAt' => $now]);
            self::recordChange($pid, ['LINE紐付け（予約申請から自動）'], $now, $by ?? ['id' => 'system', 'name' => '予約申請からLINEを紐付け']);
            return true;
        } catch (Throwable $e) {
            // 連携できなくても予約の保存は止めない（次のリマインド前の autoLinkLines で拾い直す）
            return false;
        }
    }

    /** 予約申請が後から届いたとき：その申請IDが入っている予約の患者に LINE を連携する */
    public static function linkLineForRequest(string $requestId): int
    {
        self::init();
        $rid = strtoupper($requestId);
        $n = 0;
        foreach (Db::i()->all('reservation') as $r) {
            $text = strtoupper(($r['requestId'] ?? '') . ' ' . strip_tags((string) ($r['memo'] ?? '')));
            if (str_contains($text, $rid) && self::linkLineFromReservation($r)) {
                $n++;
            }
        }
        return $n;
    }

    private static function byOrder(array $items): array
    {
        $items = array_values($items);
        usort($items, fn($a, $b) => ($a['order'] <=> $b['order']) ?: strcmp((string) $a['id'], (string) $b['id']));
        return $items;
    }

    public static function sortedLanes(): array
    {
        return self::byOrder(self::lanes());
    }

    public static function sortedMenus(): array
    {
        return self::byOrder(self::menus());
    }

    private static function byStart(array $rs): array
    {
        $rs = array_values($rs);
        usort($rs, fn($a, $b) => strcmp($a['startAt'], $b['startAt']) ?: strcmp((string) $a['id'], (string) $b['id']));
        return $rs;
    }

    /** その日・そのレーンの予約（取り消し・来院なしを除く）の [開始分, 終了分]。日をまたぐ終わりは 24:00 */
    /** 空きを計算するとき、無いものとして扱う予約の id（本人が日時を変える予約。院長 12/16） */
    public static array $ignore = [];

    public static function busyMinutes(string $date, string $laneId): array
    {
        $lanes = self::sameStaffLanes($date, $laneId);
        $out = [];
        foreach (self::reservationsOn($date) as $r) {
            if (in_array($r['laneId'], $lanes, true) && !self::inactive($r) && !isset(self::$ignore[$r['id']])) {
                $out[] = [minutes_of_day($r['startAt']), clinic_date_of($r['endAt']) > $date ? 24 * 60 : minutes_of_day($r['endAt'])];
            }
        }
        return $out;
    }

    /** 今あるレーンの id と、使えるメニュー（削除・停止していない）の id（日曜メニューのプリセットを今の設定に合わせるため） */
    public static function laneAndMenuIds(): array
    {
        return [array_keys(self::lanes()), array_column(array_filter(self::sortedMenus(), fn($m) => !empty($m['active']) && empty($m['deleted'])), 'id')];
    }

    /** その日の、どのレーンかを問わず、指定のメニューを含む予約の [開始分, 終了分]（同じ機器を使う予約が重ならないようにするため） */
    public static function busyMinutesForMenus(string $date, array $menuIds, ?string $laneId = null): array
    {
        if ($menuIds === []) {
            return [];
        }
        $out = [];
        foreach (self::reservationsOn($date) as $r) {
            if (!self::inactive($r) && !isset(self::$ignore[$r['id']]) && ($laneId === null || $r['laneId'] === $laneId) && array_intersect($menuIds, $r['menuIds'] ?? []) !== []) {
                $out[] = [minutes_of_day($r['startAt']), clinic_date_of($r['endAt']) > $date ? 24 * 60 : minutes_of_day($r['endAt'])];
            }
        }
        return $out;
    }

    private static function reservationsOn(string $date): array
    {
        return self::dayCached("r|{$date}", fn() => array_filter(Db::i()->where('reservation', 'k1', $date), fn($r) => clinic_date_of($r['startAt']) === $date));
    }

    /**
     * 日ごとの読み込みの一時的な覚え（院長 12/10：予約ページのカレンダーが出るまで十数秒かかったため。同じ日の予約を何千回も読み直していた）。
     * 書き込みがあれば捨てる（Db::$writes）
     */
    private static array $dayCache = [];
    private static string $dayCacheGen = '';

    private static function dayCached(string $key, callable $fn): array
    {
        $gen = spl_object_id(Db::i()) . '|' . Db::$writes;
        if ($gen !== self::$dayCacheGen) {
            self::$dayCache = [];
            self::$dayCacheGen = $gen;
        }
        return self::$dayCache[$key] ??= $fn();
    }

    private static function reservationsOf(string $patientId): array
    {
        return array_filter(Db::i()->where('reservation', 'k2', $patientId), fn($r) => $r['patientId'] === $patientId);
    }

    private static function notesOf(string $patientId): array
    {
        return array_filter(Db::i()->where('visitNote', 'k2', $patientId), fn($n) => $n['patientId'] === $patientId);
    }

    private static function inactive(array $r): bool
    {
        return in_array($r['status'], self::INACTIVE, true);
    }

    // ---- カレンダー ----

    public static function getDayBundle(string $date): array
    {
        $reservations = self::byStart(self::reservationsOn($date));
        $used = [];
        $pids = [];
        foreach ($reservations as $r) {
            if (!self::inactive($r)) {
                $used[$r['laneId']] = true;
            }
            $pids[$r['patientId']] = true;
        }
        // 動かす前の場所（同じ場所に戻した・その予約が消えたものは出さない）
        $moved = [];
        foreach (Db::i()->where('movedFrom', 'k1', $date) as $m) {
            if (clinic_date_of($m['startAt']) !== $date) {
                continue;
            }
            $now = Db::i()->get('reservation', (string) $m['reservationId']);
            if (!is_array($now) || ($now['startAt'] === $m['startAt'] && $now['laneId'] === $m['laneId'])) {
                continue;
            }
            $moved[] = $m;
            $pids[$m['patientId']] = true;
        }
        usort($moved, fn($a, $b) => strcmp($a['startAt'], $b['startAt']));
        $patients = self::patients();
        return [
            'date' => $date,
            'clinic' => self::clinic(),
            'movedFrom' => $moved,
            'lanes' => array_values(array_filter(self::sortedLanes(), fn($l) => $l['active'] || isset($used[$l['id']]))),
            'menus' => self::sortedMenus(),
            'reservations' => array_map(function ($r) use ($patients, $date) {
                if (isset($patients[$r['patientId']])) {
                    $st = self::reservationLine($r, $patients[$r['patientId']])[1];
                    if ($st !== null) {
                        $r['requestLine'] = $st;
                    }
                    $q = self::questionnaireState($r['patientId'], $date);
                    if ($q !== null) {
                        $r['questionnaire'] = $q;
                    }
                }
                return $r;
            }, $reservations),
            'patients' => array_values(array_filter(array_map(fn($id) => $patients[$id] ?? null, array_keys($pids)))),
            'stages' => self::sortedStages(),
            'dayNotes' => (object) self::dayNotesOn($date),
            // 出勤スタッフ（日付×レーン。Todaysメモとは別の行。名前があるレーンだけ自動の予約で使う。院長 12/7）
            'dayStaff' => (object) self::dayNotesOn($date, 'dayStaff'),
            // 予約確定の連絡文に入れる、LINE の中で開く問診票の入口（設定していなければ空）
            'questionnaireUrl' => LineLink::liffUrl(),
            'receptionNotes' => (object) self::receptionNotesOn($date, array_keys($pids)),
        ];
    }

    /**
     * 問診票の状況（予約の表示用）：'done'＝問診票が届いている／'missing'＝初めての来院（この日より前の来院がない）なのに届いていない／null＝再診で問診票なし（出さない）
     */
    public static function questionnaireState(string $patientId, string $date): ?string
    {
        static $cache = [];
        $k = "{$patientId}|{$date}";
        if (array_key_exists($k, $cache)) {
            return $cache[$k];
        }
        foreach (Db::i()->where('questionnaire', 'k2', $patientId) as $q) {
            if (($q['patientId'] ?? '') === $patientId && empty($q['deleted'])) {
                return $cache[$k] = 'done';
            }
        }
        foreach (self::reservationsOf($patientId) as $r) {
            if (clinic_date_of($r['startAt']) < $date && !in_array($r['status'] ?? 'booked', self::INACTIVE, true)) {
                return $cache[$k] = null;
            }
        }
        return $cache[$k] = 'missing';
    }

    // ---- Todaysメモ（日付×レーン。カレンダーの始業時間より上に出す自由記載） ----

    private static function dayNotesOn(string $date, string $kind = 'dayNote'): array
    {
        return self::dayCached("{$kind}|{$date}", fn() => self::dayNotesRead($date, $kind));
    }

    private static function dayNotesRead(string $date, string $kind): array
    {
        $out = [];
        foreach (self::sortedLanes() as $l) {
            $n = Db::i()->get($kind, "{$date}|{$l['id']}");
            if (is_array($n) && ($n['text'] ?? '') !== '') {
                $out[$l['id']] = $n['text'];
            }
        }
        return $out;
    }

    // ---- 受付メモ（日付×患者。受付一覧に出す、その日の進行状況など。患者情報のメモとは別） ----

    private static function receptionNotesOn(string $date, array $patientIds): array
    {
        $out = [];
        foreach ($patientIds as $id) {
            $n = Db::i()->get('receptionNote', "{$date}|{$id}");
            if (is_array($n) && ($n['text'] ?? '') !== '') {
                $out[$id] = $n['text'];
            }
        }
        return $out;
    }

    /** 受付メモを書き換える（空で消す）。laneId の欄に患者IDを入れて保存する */
    public static function setReceptionNote(string $date, string $patientId, string $text, ?array $by = null): array
    {
        self::init();
        self::patient($patientId);
        $v = self::checkNote('受付メモ', $text, 4000);
        $note = ['date' => $date, 'laneId' => $patientId, 'text' => $v, 'updatedAt' => now_iso()];
        if ($by) {
            $note['updatedBy'] = $by['name'];
        }
        $id = "{$date}|{$patientId}";
        $prev = Db::i()->get('receptionNote', $id);
        if ((is_array($prev) ? ($prev['text'] ?? '') : '') === $v) {
            return $note;
        }
        if ($v !== '') {
            Db::i()->put('receptionNote', $id, $note);
        } else {
            Db::i()->delete('receptionNote', $id);
        }
        if ($by) {
            Auth::audit($by, "受付メモ（{$date}）を" . ($v !== '' ? '変更' : '削除'), $patientId);
        }
        return $note;
    }

    public static function getDayNotes(string $date): array
    {
        self::init();
        return ['date' => $date, 'notes' => (object) self::dayNotesOn($date)];
    }

    /** 出勤スタッフ（日付×レーン）。名前があるレーンだけ、自動の予約（日曜の Web 予約など）で使う（院長 12/7） */
    public static function dayStaffOn(string $date): array
    {
        self::init();
        return self::dayNotesOn($date, 'dayStaff');
    }

    /**
     * その日、このレーンと同じ人が受け持つレーン（このレーンを含む）。出勤スタッフに同じ名前を書いたレーンは1人分として扱い、
     * 自動の予約（日曜の Web 予約・オンラインカウンセリング）でお互いの予約の時間を空けない（院長 12/9：上地が1番とオンラインカウンセリングを兼ねる）
     */
    public static function sameStaffLanes(string $date, string $laneId): array
    {
        $staff = self::dayNotesOn($date, 'dayStaff');
        $key = fn($t) => (string) preg_replace('/\s+/u', '', (string) $t);
        $me = $key($staff[$laneId] ?? '');
        if ($me === '') {
            return [$laneId];
        }
        return array_values(array_unique([$laneId, ...array_keys(array_filter($staff, fn($t) => $key($t) === $me))]));
    }

    /** 出勤スタッフを書き換える（空で消す） */
    public static function setDayStaff(string $date, string $laneId, string $text, ?array $by = null): array
    {
        return self::setDayNote($date, $laneId, $text, $by, 'dayStaff');
    }

    /** Todaysメモを書き換える（空で消す）。$kind が dayStaff なら出勤スタッフ */
    public static function setDayNote(string $date, string $laneId, string $text, ?array $by = null, string $kind = 'dayNote'): array
    {
        self::init();
        $lane = self::lanes()[$laneId] ?? null;
        if (!$lane) {
            throw new StoreError('not_found', 'レーンが見つかりません');
        }
        $label = $kind === 'dayStaff' ? '出勤スタッフ' : 'Todaysメモ';
        $v = self::checkNote($label, $text, $kind === 'dayStaff' ? 100 : 1000);
        $note = ['date' => $date, 'laneId' => $laneId, 'text' => $v, 'updatedAt' => now_iso()];
        if ($by) {
            $note['updatedBy'] = $by['name'];
        }
        $id = "{$date}|{$laneId}";
        $prev = Db::i()->get($kind, $id);
        if ((is_array($prev) ? ($prev['text'] ?? '') : '') === $v) {
            return $note;
        }
        if ($v !== '') {
            Db::i()->put($kind, $id, $note);
        } else {
            Db::i()->delete($kind, $id);
        }
        if ($by) {
            Auth::audit($by, "{$label}（{$date} {$lane['name']}）を" . ($v !== '' ? '変更' : '削除'));
        }
        return $note;
    }

    /** 月の日ごとの予約数（キャンセル・無断キャンセルを除く）。$month は "2026-10" */
    public static function monthCounts(string $month): array
    {
        $out = [];
        foreach (Db::i()->between('reservation', 'k1', "{$month}-01", "{$month}-31") as $r) {
            if (self::inactive($r)) {
                continue;
            }
            $d = clinic_date_of($r['startAt']);
            if (str_starts_with($d, "{$month}-")) {
                $out[$d] = ($out[$d] ?? 0) + 1;
            }
        }
        ksort($out);
        return $out;
    }

    public static function getSettings(): array
    {
        // 日曜メニューは、まだ保存していなければプリセット（予約枠時間一覧から。すべてオフ）を出す
        return ['clinic' => [...self::clinic(), 'sundayMenus' => TattooBooking::settings()['items']], 'homepageDays' => [...HomepageDays::status(), 'upcoming' => HomepageDays::dates()], 'onlineCs' => ['url' => OnlineCs::pageUrl(), 'mail' => OnlineCs::mailReady()], 'tattoo' => ['url' => TattooBooking::pageUrl(), 'lineUrl' => TattooBooking::liffUrl(), 'preview' => TattooBooking::pageUrl() !== '' ? TattooBooking::pageUrl() . '?preview=' . TattooBooking::previewToken() : '', 'sheet' => TattooBooking::sheetStatus()], 'lanes' => self::sortedLanes(), 'menus' => self::sortedMenus(), 'products' => self::sortedProducts(), 'stages' => self::liveStages()];
    }

    public static function searchPatients(string $query, int $limit = 20): array
    {
        $q = search_key($query);
        $all = array_values(array_filter(self::patients(), fn($p) => empty($p['deleted'])));
        if ($q === '') {
            usort($all, fn($a, $b) => strcmp($b['updatedAt'] ?? '', $a['updatedAt'] ?? '') ?: strcmp($b['chartNo'], $a['chartNo']));
            return array_slice($all, 0, $limit);
        }
        $digits = digits_only($query);
        $out = [];
        // 予約申請ID（例：R2026100506574020A34A8B）で探す
        $rid = strtoupper(js_trim(normalize_width($query)));
        if (preg_match('/^[A-Z0-9_-]{8,40}$/', $rid) && preg_match('/\d/', $rid) && preg_match('/[A-Z]/', $rid)) {
            $patients = self::patients();
            foreach (Db::i()->all('reservation') as $r) {
                if (strtoupper($r['requestId'] ?? '') !== $rid) {
                    continue;
                }
                $p = $patients[$r['patientId']] ?? null;
                if ($p && empty($p['deleted']) && !in_array($p, $out, true)) {
                    $out[] = $p;
                }
            }
        }
        foreach ($all as $p) {
            $hay = search_key("{$p['name']}|{$p['kana']}|" . ($p['nameAlt'] ?? '') . "|{$p['chartNo']}|" . ($p['m3ChartNo'] ?? ''));
            $phoneHit = strlen($digits) >= 4 && str_contains(digits_only($p['phone'] ?? ''), $digits);
            if (str_contains($hay, $q) || $phoneHit) {
                $out[] = $p;
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    // ---- 予約 ----

    private static function assertTimes(string $startAt, string $endAt): void
    {
        $s = parse_ms($startAt);
        $e = parse_ms($endAt);
        if (!($e > $s)) {
            throw new StoreError('invalid', '終了時刻は開始時刻より後にしてください');
        }
        if ($e - $s > 12 * 60 * 60_000) {
            throw new StoreError('invalid', '予約時間が長すぎます');
        }
        $last = (new DateTimeImmutable('@' . intdiv($e - 1, 1000)))->setTimezone(jst())->format('Y-m-d');
        if (clinic_date_of($startAt) !== $last) {
            throw new StoreError('invalid', '日をまたぐ予約は登録できません');
        }
    }

    private static function checkMenus(array $ids): void
    {
        foreach ($ids as $id) {
            if (!isset(self::menus()[$id])) {
                throw new StoreError('invalid', '施術が見つかりません');
            }
        }
    }

    public static function createReservation(array $input, ?array $by = null): array
    {
        $patient = self::patients()[$input['patientId']] ?? null;
        if (!$patient || !empty($patient['deleted'])) {
            throw new StoreError('invalid', '患者が見つかりません');
        }
        if (!isset(self::lanes()[$input['laneId']])) {
            throw new StoreError('invalid', 'レーンが見つかりません');
        }
        self::checkMenus($input['menuIds']);
        self::assertTimes($input['startAt'], $input['endAt']);
        $now = now_iso();
        $r = [
            'id' => new_id('r-new'),
            'patientId' => $input['patientId'],
            'laneId' => $input['laneId'],
            'menuIds' => $input['menuIds'],
            'startAt' => normalize_iso($input['startAt']),
            'endAt' => normalize_iso($input['endAt']),
            'status' => 'booked',
        ];
        if (isset($input['memo'])) {
            $r['memo'] = $input['memo'];
        }
        if (!empty($input['requestId'])) {
            $r['requestId'] = $input['requestId'];
        }
        // LINE の中で開いた予約ページ（タトゥー除去）から入った予約：申し込んだ LINE（ID トークンで確かめたもの）。リマインドもここへ送る
        if (is_string($input['lineUserId'] ?? null) && preg_match('/^U[0-9a-f]{32}$/', $input['lineUserId'])) {
            $r['lineUserId'] = $input['lineUserId'];
        }
        $r['reminder'] = ['status' => 'pending'];
        if ($by) {
            $r['createdBy'] = $by;
            $r['updatedBy'] = $by;
        }
        $r += ['version' => 1, 'createdAt' => $now, 'updatedAt' => $now];
        self::putReservation($r);
        self::logReservation($r['id'], 'create', null, $r, $by);
        if ($by) {
            Auth::audit($by, '予約を登録', $r['id']);
        }
        return $r;
    }

    private const RES_LOG = 'reservationLog';

    /**
     * 予約の変更履歴（院長 12/11）：いつ・どこから（だれ＋端末名）・何を（前→後）。予約ごとに新しい順で最大100件。
     * メモの中身は残さない（「予約メモを変更」だけ）
     */
    private static function logReservation(string $id, string $action, ?array $before, array $after, ?array $by): void
    {
        $lanes = self::lanes();
        $menus = self::menus();
        $when = fn(array $r) => format_date_ja(clinic_date_of($r['startAt'])) . ' ' . self::hm(minutes_of_day($r['startAt'])) . '–' . self::hm(minutes_of_day($r['endAt']));
        $lane = fn(array $r) => (string) ($lanes[$r['laneId']]['name'] ?? $r['laneId']);
        $menu = fn(array $r) => implode('・', array_map(fn($m) => (string) ($menus[$m]['name'] ?? $m), $r['menuIds'] ?? []));
        $state = fn(array $r) => self::stageLabelOf($r);
        $changes = [];
        if ($before === null) {
            $changes[] = ['label' => '日時', 'to' => $when($after)];
            $changes[] = ['label' => 'レーン', 'to' => $lane($after)];
            $changes[] = ['label' => 'メニュー', 'to' => $menu($after)];
        } else {
            foreach ([['日時', $when], ['レーン', $lane], ['メニュー', $menu], ['状態', $state]] as [$label, $f]) {
                if ($f($before) !== $f($after)) {
                    $changes[] = ['label' => $label, 'from' => $f($before), 'to' => $f($after)];
                }
            }
            if (($before['memo'] ?? '') !== ($after['memo'] ?? '')) {
                $changes[] = ['label' => '予約メモ', 'to' => '変更'];
            }
            if (($before['cancelReason'] ?? '') !== ($after['cancelReason'] ?? '') && ($after['cancelReason'] ?? '') !== '') {
                $changes[] = ['label' => 'キャンセルの理由', 'to' => (string) $after['cancelReason']];
            }
            if (($before['requestId'] ?? '') !== ($after['requestId'] ?? '')) {
                $changes[] = ['label' => '予約申請ID', 'from' => (string) ($before['requestId'] ?? ''), 'to' => (string) ($after['requestId'] ?? '')];
            }
            if ($before['patientId'] !== $after['patientId']) {
                $changes[] = ['label' => '患者', 'to' => '別の患者に付け替え'];
            }
        }
        if (!$changes) {
            return;
        }
        $wasInactive = $before !== null && self::inactive($before);
        $isInactive = self::inactive($after);
        $kind = $before === null ? 'create' : (!$wasInactive && $isInactive ? 'cancel' : ($wasInactive && !$isInactive ? 'restore' : 'update'));
        $entry = array_filter([
            'at' => now_iso(),
            'action' => $kind,
            'by' => $by,
            'device' => Devices::currentLabel(),
            'changes' => $changes,
        ], fn($v) => $v !== null);
        $db = Db::i();
        $log = $db->get(self::RES_LOG, $id);
        $db->put(self::RES_LOG, $id, array_slice([$entry, ...(is_array($log) ? $log : [])], 0, 100));
    }

    private static function hm(int $m): string
    {
        return sprintf('%d:%02d', intdiv($m, 60), $m % 60);
    }

    /**
     * 予約の変更履歴（新しい順）。この仕組みより前の変更は、操作の記録（監査ログ）から「いつ・だれ・何の項目」だけを出す（前後の値はない）
     */
    public static function reservationHistory(string $id): array
    {
        self::reservation($id);
        $log = Db::i()->get(self::RES_LOG, $id);
        $log = is_array($log) ? $log : [];
        $since = $log ? end($log)['at'] : null;
        $old = [];
        foreach (Db::i()->audit(100000) as $e) {
            if (($e['target'] ?? '') !== $id || !str_starts_with((string) ($e['action'] ?? ''), '予約を') || ($since !== null && $e['at'] >= $since)) {
                continue;
            }
            $old[] = ['at' => $e['at'], 'action' => 'legacy', 'by' => $e['actor'] ?? null, 'note' => (string) $e['action']];
        }
        return ['items' => [...$log, ...$old]];
    }

    private static function reservation(string $id): array
    {
        $cur = Db::i()->get('reservation', $id);
        if (!$cur) {
            throw new StoreError('not_found', '予約が見つかりません');
        }
        return $cur;
    }

    public static function updateReservation(string $id, array $input, ?array $by = null): array
    {
        $cur = self::reservation($id);
        if ($cur['version'] !== $input['version']) {
            throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を更新してください');
        }
        if (isset($input['laneId']) && !isset(self::lanes()[$input['laneId']])) {
            throw new StoreError('invalid', 'レーンが見つかりません');
        }
        if (isset($input['menuIds'])) {
            self::checkMenus($input['menuIds']);
        }
        $startAt = isset($input['startAt']) ? normalize_iso($input['startAt']) : $cur['startAt'];
        $endAt = isset($input['endAt']) ? normalize_iso($input['endAt']) : $cur['endAt'];
        self::assertTimes($startAt, $endAt);

        $timeChanged = $startAt !== $cur['startAt'];
        $next = $cur;
        foreach (['laneId', 'status', 'menuIds', 'memo'] as $k) {
            if (array_key_exists($k, $input)) {
                $next[$k] = $input[$k];
            }
        }
        $next['startAt'] = $startAt;
        $next['endAt'] = $endAt;
        // 時刻が変わったら、送信済みのリマインドは送り直しが必要
        $next['reminder'] = $timeChanged ? ['status' => 'pending'] : ($cur['reminder'] ?? null);
        if ($by) {
            $next['updatedBy'] = $by;
        }
        $next['version'] = $cur['version'] + 1;
        $next['updatedAt'] = now_iso();
        if (array_key_exists('requestId', $input)) {
            if ($input['requestId'] !== '') {
                $next['requestId'] = $input['requestId'];
            } else {
                unset($next['requestId']);
            }
        }
        if (isset($input['stageId'])) {
            $stage = self::stages()[$input['stageId']] ?? null;
            if (!$stage || !empty($stage['deleted']) || (!$stage['active'] && $stage['id'] !== ($cur['stageId'] ?? null))) {
                throw new StoreError('invalid', '状態が見つかりません');
            }
            if ($stage['free']) {
                throw new StoreError('invalid', '自由入力は文字（stageText）で指定してください');
            }
            $next['stageId'] = $stage['id'];
            $next['status'] = $stage['phase'];
            $next['stageAt'] = now_iso();
        }
        if (isset($input['stageText'])) {
            // 自由入力は状態とは別に持つ（空で消す）
            $text = self::checkText('自由入力', $input['stageText'], 20, false);
            if ($text !== '') {
                $next['stageText'] = $text;
            } else {
                unset($next['stageText']);
            }
        }
        if (!isset($input['stageId']) && isset($input['status']) && !in_array($input['status'], self::INACTIVE, true)) {
            // 段階だけを直接変えたとき（古い画面・外部連携）は、院の状態の選択を外す
            unset($next['stageId']);
            $next['stageAt'] = now_iso();
        }
        if (isset($input['stageMin'])) {
            // 後から入力するとき用（例：「10:05 来院済」を10:20に記録）
            $next['stageAt'] = to_iso(clinic_date_of($next['startAt']), $input['stageMin']);
        }
        // キャンセル・無断キャンセルにしたとき：いつ・だれが・なぜ（患者画面の「キャンセル履歴」に出す）。予約に戻したら消す
        $wasInactive = in_array($cur['status'], self::INACTIVE, true);
        $isInactive = in_array($next['status'], self::INACTIVE, true);
        if ($isInactive && !$wasInactive) {
            $next['cancelledAt'] = now_iso();
            if ($by) {
                $next['cancelledBy'] = $by;
            }
        }
        if ($isInactive && isset($input['cancelReason'])) {
            $reason = self::checkText('キャンセルの理由', $input['cancelReason'], 200, false);
            if ($reason !== '') {
                $next['cancelReason'] = $reason;
            } else {
                unset($next['cancelReason']);
            }
        }
        if (!$isInactive) {
            unset($next['cancelReason'], $next['cancelledAt'], $next['cancelledBy']);
        }
        self::putReservation($next);
        self::logReservation($id, 'update', $cur, $next, $by);
        // 日時かレーンを動かしたら、動かす前の場所を残す（予約表のキャンセル表示で「変更前」として出す。院長 12/11）
        if (!self::inactive($cur) && ($next['startAt'] !== $cur['startAt'] || $next['endAt'] !== $cur['endAt'] || $next['laneId'] !== $cur['laneId'])) {
            $mv = new_id('mv');
            Db::i()->put('movedFrom', $mv, array_filter([
                'id' => $mv,
                'reservationId' => $id,
                'patientId' => $cur['patientId'],
                'laneId' => $cur['laneId'],
                'menuIds' => $cur['menuIds'],
                'startAt' => $cur['startAt'],
                'endAt' => $cur['endAt'],
                'movedAt' => now_iso(),
                'to' => ['startAt' => $next['startAt'], 'endAt' => $next['endAt'], 'laneId' => $next['laneId']],
                'by' => $by,
                'device' => Devices::currentLabel(),
            ], fn($v) => $v !== null));
        }
        if ($by) {
            $what = array_filter([
                $timeChanged || isset($input['endAt']) ? '時間' : null,
                isset($input['laneId']) && $input['laneId'] !== $cur['laneId'] ? 'レーン' : null,
                isset($input['stageId']) ? '状態→' . self::stageLabelOf($next) : (isset($input['status']) ? '状態→' . self::STATUS_LABEL[$input['status']] : null),
                isset($input['stageText']) ? '自由入力' : null,
                isset($input['stageMin']) && !isset($input['stageId']) ? '状態の時刻' : null,
                isset($input['menuIds']) ? 'メニュー' : null,
                isset($input['memo']) ? 'メモ' : null,
                isset($input['requestId']) ? '予約申請ID' : null,
                isset($input['cancelReason']) ? 'キャンセルの理由' : null,
            ]);
            Auth::audit($by, '予約を変更（' . implode('・', $what) . '）', $id);
        }
        return $next;
    }

    private const INTEGRATION_ACTOR = ['id' => 'integration', 'name' => '外部連携'];

    /** 外部連携：LINE予約フォームなどから予約申請IDを書き込む */
    public static function setReservationRequestId(string $id, string $requestId): array
    {
        $cur = self::reservation($id);
        return self::updateReservation($id, ['version' => $cur['version'], 'requestId' => $requestId], self::INTEGRATION_ACTOR);
    }

    /**
     * 予約の申請IDの欄と、メモに書かれた申請ID（R＋14桁＋8文字）から、申し込んだ LINE を引く。
     * 合うものがあればそれ、なければ「不一致」「見つからない」のどちらか
     */
    public static function reservationLine(array $r, array $patient): array
    {
        $ids = [];
        if (!empty($r['requestId'])) {
            $ids[] = strtoupper((string) $r['requestId']);
        }
        if (!empty($r['memo']) && preg_match_all('/R\d{14}[0-9A-F]{8}/i', strip_tags((string) $r['memo']), $m)) {
            foreach ($m[0] as $id) {
                $ids[] = strtoupper($id);
            }
        }
        $ids = array_slice(array_values(array_unique($ids)), 0, 5);
        if (!$ids) {
            return [null, null];
        }
        $state = 'notfound';
        foreach ($ids as $id) {
            [$uid, $st] = self::requestLine($id, $patient);
            if ($uid !== null) {
                return [$uid, 'ok'];
            }
            if ($st === 'mismatch') {
                $state = 'mismatch';
            }
        }
        return [null, $state];
    }

    /**
     * LINE 予約フォームの申請IDから、申し込んだ LINE を引く（line-webhook の保存ファイルを読むだけ。書き換えない）。
     * 照合は申請IDだけで行い、希望日時は使わない（実際の予約は希望と違う時間に入ることがあるため）。
     * 申請の氏名・カナ・生年月日・電話が予約の患者と合わないときは使わない（申請IDの入れ間違いで別の人に送らないため）。
     * 戻り値：[LINE のユーザーID または null, 'ok' | 'mismatch' | 'notfound']
     */
    public static function requestLine(string $requestId, array $patient): array
    {
        static $cache = [];
        $rid = strtoupper(trim($requestId));
        if (!preg_match('/^R\d{14}[0-9A-F]{8}$/', $rid)) {
            return [null, 'notfound'];
        }
        if (!array_key_exists($rid, $cache)) {
            // 新しい申請は DB、移行前の申請は line-webhook のファイル
            $cache[$rid] = Intake::record($rid);
        }
        $rec = $cache[$rid];
        $uid = is_array($rec) ? (string) ($rec['source']['userId'] ?? '') : '';
        if (!preg_match('/^U[0-9a-f]{32}$/', $uid)) {
            return [null, 'notfound'];
        }
        $f = is_array($rec['intake'] ?? null) ? $rec['intake'] : [];
        $key = fn($x) => search_key(fold_name_variants((string) $x));
        $birth = (string) ($f['birthDate'] ?? '');
        if ($birth !== '' && !empty($patient['birthDate']) && $birth !== $patient['birthDate']) {
            return [null, 'mismatch'];
        }
        $same = fn($a, $b) => $a !== '' && $a === $b;
        $nameOk = $same($key($f['name'] ?? ''), $key($patient['name'] ?? ''))
            || $same($key($f['kana'] ?? ''), $key($patient['kana'] ?? ''))
            || $same(digits_only($f['phone'] ?? ''), digits_only($patient['phone'] ?? ''));
        $birthOk = $birth !== '' && $birth === ($patient['birthDate'] ?? null);
        return $nameOk || $birthOk ? [$uid, 'ok'] : [null, 'mismatch'];
    }

    /**
     * LINE の利用者（LIFF で本人確認済みの ID）の、これからの予約（今日から $days 日先まで、取り消しを除く）。
     * 患者に紐付いた LINE か、予約申請IDから引いた LINE（requestLine と同じ照合）が一致するものだけ
     */
    public static function upcomingForLine(string $lineUserId, int $days = 90): array
    {
        self::init();
        $today = now_in_clinic()['date'];
        $out = [];
        for ($i = 0; $i <= $days; $i++) {
            foreach (self::byStart(self::reservationsOn(add_days($today, $i))) as $r) {
                if (in_array($r['status'] ?? 'booked', self::INACTIVE, true) || empty($r['patientId'])) {
                    continue;
                }
                $p = self::patients()[$r['patientId']] ?? null;
                if (!$p || !empty($p['deleted'])) {
                    continue;
                }
                $mine = ($p['lineUserId'] ?? '') === $lineUserId || self::reservationLine($r, $p)[0] === $lineUserId;
                if ($mine) {
                    $out[] = ['reservation' => $r, 'patient' => $p];
                }
            }
        }
        return $out;
    }

    /**
     * 閲覧の記録（院長・管理者が見る）。期間（両端を含む）と、患者・スタッフで絞れる。新しい順に最大 $limit 件。
     * 対象が患者なら、名前と診察券番号を付けて返す（記録そのものには患者の中身を残していない）
     */
    public static function accessLog(string $from, string $to, ?string $patientId = null, ?string $staffId = null, int $limit = 500): array
    {
        self::init();
        if (!is_date_string($from) || !is_date_string($to) || $from > $to) {
            throw new StoreError('invalid', '期間を正しく選んでください');
        }
        $patients = self::patients();
        $items = [];
        foreach (Db::i()->all('accessLog') as $e) {
            $day = clinic_date_of((string) $e['at']);
            if ($day < $from || $day > $to || ($staffId && ($e['staffId'] ?? '') !== $staffId)) {
                continue;
            }
            $pid = str_starts_with((string) $e['target'], 'patient:') ? substr((string) $e['target'], 8) : null;
            if ($patientId && $pid !== $patientId) {
                continue;
            }
            $p = $pid ? ($patients[$pid] ?? null) : null;
            $items[] = drop_null([
                'at' => $e['at'], 'staffId' => $e['staffId'] ?? null, 'staffName' => $e['staffName'] ?? '', 'action' => $e['action'] ?? '',
                'target' => $e['target'] ?? '', 'patientId' => $pid, 'patientName' => $p['name'] ?? null, 'chartNo' => $p['chartNo'] ?? null,
            ]);
        }
        usort($items, fn($a, $b) => strcmp($b['at'], $a['at']));
        return ['items' => array_slice($items, 0, $limit), 'total' => count($items)];
    }

    /** LINE の問診票のうち、この予約のもの（修正したときは最新）。key は liff-予約ID（修正分は liff-予約ID-番号） */
    public static function questionnaireForReservation(string $reservationId): ?array
    {
        self::init();
        $base = 'liff-' . $reservationId;
        $hit = null;
        foreach (Db::i()->all('questionnaire') as $q) {
            $k = (string) ($q['key'] ?? '');
            if (empty($q['deleted']) && ($k === $base || str_starts_with($k, $base . '-')) && ($hit === null || strcmp((string) $q['receivedAt'], (string) $hit['receivedAt']) > 0)) {
                $hit = $q;
            }
        }
        return $hit;
    }

    /** 患者のいちばん新しい問診票（前回の回答を、次の問診票の下書きにするため） */
    public static function latestQuestionnaireOf(string $patientId): ?array
    {
        self::init();
        $hit = null;
        foreach (Db::i()->where('questionnaire', 'k2', $patientId) as $q) {
            if (($q['patientId'] ?? '') === $patientId && empty($q['deleted']) && ($hit === null || strcmp((string) $q['receivedAt'], (string) $hit['receivedAt']) > 0)) {
                $hit = $q;
            }
        }
        return $hit;
    }

    /** 患者が LINE で問診票を直したとき、前の回答を「修正で置き換え」として外す（消さずに残す） */
    public static function replaceQuestionnaireByPatient(string $id): void
    {
        self::init();
        $q = Db::i()->get('questionnaire', $id);
        if (is_array($q) && empty($q['deleted'])) {
            Db::i()->put('questionnaire', $id, [...$q, 'deleted' => ['at' => now_iso(), 'reason' => 'replaced', 'by' => ['id' => 'patient', 'name' => '患者（LINE で修正）']]]);
        }
    }

    /** 問診票（key で探す。消したものは除く） */
    public static function questionnaireByKey(string $key): ?array
    {
        self::init();
        foreach (Db::i()->all('questionnaire') as $q) {
            if (($q['key'] ?? '') === $key && empty($q['deleted'])) {
                return $q;
            }
        }
        return null;
    }

    /** 外部連携：電子カルテ（M3）などからカルテ番号を書き込む */
    public static function setPatientM3ChartNo(string $id, string $m3ChartNo): array
    {
        $cur = self::patient($id);
        return self::updatePatient($id, ['version' => $cur['version'], 'm3ChartNo' => $m3ChartNo], self::INTEGRATION_ACTOR);
    }

    // ---- デジカル（M3）の受付画面への予約の写し（docs/M3-SYNC.md、院長 11/21） ----
    // 写すのは院内パソコンの Claude（予約メモの要約）とブラウザの操作。ここは「何を写すか」と「写した結果」の記録だけ。

    private const M3_SYNC_META = 'm3SyncStart';
    private const M3_SYNC_KIND = 'm3sync';

    /** 写し始めた時刻（この時刻より後に作られた予約を写す）。まだ始めていなければ null */
    public static function m3SyncStart(): ?string
    {
        $m = Db::i()->meta(self::M3_SYNC_META);
        return is_array($m) && is_string($m['at'] ?? null) ? $m['at'] : null;
    }

    /** 写しを始める。始めた時刻は一度決めたら変えない（今ある予約に触らないための境目） */
    public static function startM3Sync(): array
    {
        $at = self::m3SyncStart();
        if ($at === null) {
            $at = now_iso();
            Db::i()->setMeta(self::M3_SYNC_META, ['at' => $at]);
            Auth::audit(self::INTEGRATION_ACTOR, 'デジカルへの予約の写しを開始');
        }
        return ['startAt' => $at];
    }

    /** 試運転を終えて本番にするとき：写し始めを今にする（試運転の間に入った予約は「前からある予約」として扱う） */
    public static function restartM3Sync(array $by): array
    {
        $at = now_iso();
        Db::i()->setMeta(self::M3_SYNC_META, ['at' => $at]);
        Auth::audit($by, 'デジカルへの予約の写しを本番で開始（試運転を終了）');
        return ['startAt' => $at];
    }

    /** 予約のうち、デジカルに写す中身（患者・日時・レーン・メニュー・メモ・有効か）。これが変われば写し直す */
    public static function m3Fingerprint(array $r): string
    {
        $v = [$r['patientId'], normalize_iso($r['startAt']), normalize_iso($r['endAt']), $r['laneId'], array_values($r['menuIds'] ?? []), (string) ($r['memo'] ?? ''), self::inactive($r) ? $r['status'] : 'active'];
        // 同じ日のほかの予約が変われば、デジカルの1件の受付メモ（まとめて書く）も写し直す
        $others = self::inactive($r) ? [] : self::m3DayOthers($r);
        if ($others !== []) {
            $v[] = array_map(fn($x) => [normalize_iso($x['startAt']), normalize_iso($x['endAt']), $x['laneId'], array_values($x['menuIds'] ?? []), (string) ($x['memo'] ?? '')], $others);
        }
        // キャンセル料のかかる変更があれば、受付メモの最初の印も写し直す（ないときは今までの値のまま＝写し直さない）
        if (!self::inactive($r) && self::m3DayChangeFee([$r, ...$others])) {
            $v[] = 'changeFee';
        }
        return substr(hash('sha256', json_encode($v, JSON_UNESCAPED_UNICODE)), 0, 20);
    }

    /** キャンセル料のかかる期間に別の日へ変更した予約の、受付メモの最初に付ける印（院長 12/30） */
    public const M3_CHANGE_FEE_MARK = 'キャンセル料徴収あり';

    /** @param array[] $rs デジカルの1件にまとめる予約。1つでもキャンセル料のかかる変更があるか */
    private static function m3DayChangeFee(array $rs): bool
    {
        foreach ($rs as $x) {
            if (self::changeFeeDue($x)) {
                return true;
            }
        }
        return false;
    }

    private static array $m3MovesCache = [];

    /**
     * この予約に、キャンセル料のかかる期間（前々日14時を過ぎてから）の別の日への変更があるか。本人の変更もスタッフの変更も同じ。
     * 決まりは予約ページと同じ TattooBooking::feeText。同じ日の中の時間の変更はかからない（院長 12/26）。
     * 動かした後に元の日へ戻したときは、その間の変更はなかったことにする（押し間違いの戻し）
     */
    public static function changeFeeDue(array $r): bool
    {
        // 予約ページでの変更は、料金をメモに残している（内容の変更は取り直しなので、動かした記録がない）
        if (str_contains((string) ($r['memo'] ?? ''), '変更の料金：')) {
            return true;
        }
        self::$m3MovesCache[$r['patientId']] ??= Db::i()->where('movedFrom', 'k2', $r['patientId']);
        $moves = array_filter(self::$m3MovesCache[$r['patientId']], fn($m) => ($m['reservationId'] ?? '') === $r['id']);
        usort($moves, fn($a, $b) => parse_ms($a['movedAt']) <=> parse_ms($b['movedAt']));
        $path = [];
        foreach ($moves as $m) {
            $from = clinic_date_of($m['startAt']);
            $to = clinic_date_of($m['to']['startAt']);
            if ($from === $to) {
                continue;
            }
            $path[] = ['from' => $from, 'fee' => TattooBooking::feeText($from, parse_ms($r['createdAt']), parse_ms($m['movedAt'])) !== ''];
            foreach ($path as $i => $hop) {
                if ($hop['from'] === $to) {
                    $path = array_slice($path, 0, $i);
                    break;
                }
            }
        }
        return in_array(true, array_column($path, 'fee'), true);
    }

    private static array $m3DayCache = [];

    /** 同じ患者・同じ日のほかの有効な予約（予約不可の枠を除く、時刻順）。デジカルでは1人1日1件にまとめて入っている（11/24 の 12/09 の受付一覧で確認） */
    private static function m3DayOthers(array $r): array
    {
        $date = clinic_date_of($r['startAt']);
        // 1回の呼び出し（一覧づくり）の中で同じ日を何度も読まない
        self::$m3DayCache[$date] ??= Db::i()->where('reservation', 'k1', $date);
        $out = [];
        foreach (self::$m3DayCache[$date] as $x) {
            if ($x['id'] === $r['id'] || $x['patientId'] !== $r['patientId'] || clinic_date_of($x['startAt']) !== $date) {
                continue;
            }
            if (self::inactive($x) || self::m3IsBlock($x, self::patients()[$x['patientId']] ?? null)) {
                continue;
            }
            $out[] = $x;
        }
        usort($out, fn($a, $b) => strcmp(normalize_iso($a['startAt']), normalize_iso($b['startAt'])) ?: strcmp($a['id'], $b['id']));
        return $out;
    }

    /**
     * その日の、医師が院内にいる時間：予約不可の枠を除いた有効な予約の、最初の開始分〜最後の終了分。予約がなければ null。
     * 看護師の施術の間も医師は院内にいる必要がある（医療法）ので、この間の時刻は隙間が残っても受けてよい（院長 11/28）
     */
    public static function presenceSpan(string $date): ?array
    {
        self::init();
        $a = null;
        $b = null;
        foreach (self::reservationsOn($date) as $r) {
            if (self::inactive($r)) {
                continue;
            }
            $p = !empty($r['patientId']) ? (self::patients()[$r['patientId']] ?? null) : null;
            if (self::m3IsBlock($r, $p)) {
                continue;
            }
            $s = minutes_of_day($r['startAt']);
            $e = clinic_date_of($r['endAt']) > $date ? 24 * 60 : minutes_of_day($r['endAt']);
            $a = $a === null ? $s : min($a, $s);
            $b = $b === null ? $e : max($b, $e);
        }
        return $a === null ? null : [$a, $b];
    }

    /**
     * $from レーンの予約のうち、同じ時刻のまま $to レーンへ入れ替えられるもの [[id, 開始分, 終了分, version], ...]。
     * 予約中（来院前）で、まだ始まっていない、予約不可の枠でない、メニューがどれも $to レーンで使える予約だけ。
     * $to が空いているかは呼ぶ側で見る（院長 11/28：1番・3番の中身を入れ替えて、針脱毛を3番・レーザー脱毛を1番に）
     */
    public static function movableOnLane(string $date, string $from, string $to): array
    {
        self::init();
        $out = [];
        $now = time() * 1000;
        foreach (self::reservationsOn($date) as $r) {
            if ($r['laneId'] !== $from || self::inactive($r) || ($r['status'] ?? 'booked') !== 'booked' || parse_ms($r['startAt']) <= $now) {
                continue;
            }
            $p = !empty($r['patientId']) ? (self::patients()[$r['patientId']] ?? null) : null;
            if (self::m3IsBlock($r, $p) || ($r['menuIds'] ?? []) === []) {
                continue;
            }
            $ok = true;
            foreach ($r['menuIds'] as $mid) {
                $m = self::menus()[$mid] ?? null;
                if ($m === null || !in_array($to, $m['laneIds'] ?? [], true) || ClinicRules::fixesLane((string) ($m['name'] ?? ''))) {
                    $ok = false;
                }
            }
            if ($ok) {
                $out[] = [$r['id'], minutes_of_day($r['startAt']), clinic_date_of($r['endAt']) > $date ? 24 * 60 : minutes_of_day($r['endAt']), $r['version']];
            }
        }
        return $out;
    }

    /** 予約不可の枠（メニューか患者の名前に「予約不可」）は写さない */
    private static function m3IsBlock(array $r, ?array $patient): bool
    {
        foreach ($r['menuIds'] ?? [] as $mid) {
            if (str_contains((string) (self::menus()[$mid]['name'] ?? ''), '予約不可')) {
                return true;
            }
        }
        return $patient !== null && str_contains((string) ($patient['name'] ?? ''), '予約不可');
    }

    /**
     * デジカルへ写す予約の一覧（$from の日以降）。
     * - create：写し始めた後に作られた予約で、まだ写していないもの
     * - update：写した後に日時・レーン・メニュー・メモ・患者が変わったもの
     * - cancel：写した予約の取消。写し始める前からある予約（スタッフの手入力）も、写し始めた後に取り消されたら（院長 11/21）
     * - restore：取消を写した後に予約へ戻されたもの
     * review は「要確認」にしたままで、その後中身が変わっていないもの（スタッフが確かめる）
     */
    public static function m3SyncQueue(string $from): array
    {
        $start = self::m3SyncStart();
        if ($start === null) {
            return ['startAt' => null, 'items' => [], 'review' => []];
        }
        $startMs = parse_ms($start);
        $trial = M3Memo::trialChartNos();
        $items = [];
        $review = [];
        $rows = Db::i()->between('reservation', 'k1', $from, '9999-12-31');
        uasort($rows, fn($a, $b) => strcmp(normalize_iso($a['startAt']), normalize_iso($b['startAt'])) ?: strcmp($a['id'], $b['id']));
        $sameDay = [];
        foreach ($rows as $r) {
            if (clinic_date_of($r['startAt']) < $from) {
                continue;
            }
            $patient = self::patients()[$r['patientId']] ?? null;
            if (self::m3IsBlock($r, $patient)) {
                continue;
            }
            // 試運転：決めた患者番号の予約だけ
            if ($trial !== [] && !in_array((string) ($patient['m3ChartNo'] ?? ''), $trial, true) && !in_array((string) ($patient['id'] ?? ''), $trial, true)) {
                continue;
            }
            $rec = Db::i()->get(self::M3_SYNC_KIND, $r['id']);
            $fp = self::m3Fingerprint($r);
            $cancelled = $r['status'] === 'cancelled';
            $active = !self::inactive($r);
            $action = null;
            $state = is_array($rec) ? $rec['state'] : null;
            // 患者情報が足りずに要確認にした予約は、スタッフが患者詳細に入れたら押さなくても写し直す（院長 12/04）
            if ($state === 'review' && $rec['fingerprint'] === $fp && self::m3NeedsPatient($rec) && self::m3PatientReady($rec, $patient)) {
                $state = $rec['written'] ?? null;
                $patientFixed = true;
            } else {
                $patientFixed = false;
            }
            if ($state === 'review' && $rec['fingerprint'] === $fp) {
                $review[] = self::m3Item('review', $r, $patient, $fp, $rec, $startMs, $sameDay);
                continue;
            }
            // 要確認の後に中身が変わったら、前に写せていたかどうかで考え直す
            $written = is_array($rec) ? ($rec['written'] ?? null) : null;
            if ($state === 'synced' || ($state === 'review' && $written === 'synced')) {
                if ($cancelled) {
                    $action = 'cancel';
                } elseif ($active && ($rec['fingerprint'] !== $fp || $state === 'review' || $patientFixed)) {
                    $action = 'update';
                }
            } elseif ($state === 'cancelled' || ($state === 'review' && $written === 'cancelled')) {
                if ($active) {
                    $action = 'restore';
                }
            } else {
                $createdAfter = parse_ms($r['createdAt']) >= $startMs;
                // 写し始めの前に入っていたのにデジカルに抜けていた予約（院長 11/25・12/03：突き合わせて写す対象にした）
                $backfill = is_array($rec) && !empty($rec['backfill']);
                if (($createdAfter || $backfill) && $active) {
                    $action = 'create';
                } elseif (($createdAfter || $backfill) && $cancelled && isset($rec['digikar'])) {
                    // 登録したかもしれないが確かめられず要確認だった予約の取消：デジカルに残っていれば取り消す
                    $action = 'cancel';
                } elseif (!$createdAfter && $cancelled && isset($r['cancelledAt']) && parse_ms($r['cancelledAt']) >= $startMs) {
                    $action = 'cancel';
                } elseif (!$createdAfter && $active && self::m3StaffChanged($r, $patient, $startMs)) {
                    // 前からある予約（スタッフの手入力）の日時・その日の顔ぶれが変わった（院長 12/23・12/24）
                    $action = 'update';
                }
            }
            if ($action !== null) {
                $items[] = self::m3Item($action, $r, $patient, $fp, is_array($rec) ? $rec : null, $startMs, $sameDay);
            }
        }
        return ['startAt' => $start, 'trial' => $trial, 'items' => $items, 'review' => $review, 'nameFixes' => self::m3NameFixes('ready')];
    }

    // ---- 同じ患者・同じ日の予約はデジカルでは1件（何件あっても。院長 12/24） ----
    // デジカルの1件は、その日の最初の有効な予約の時刻・全部の予約をまとめた受付メモにする。動かすのは最初の予約（leader）だけで、
    // ほかの予約は「まとめた」と記録する。だれかが別の日へ動いた・取り消されたら、残る予約の最初のものがデジカルの1件を引き継ぐ

    private static array $m3PatientCache = [];

    /** この患者の予約・写しの記録・動かした記録（1回の呼び出しの中で何度も読まない） */
    private static function m3PatientDocs(string $patientId): array
    {
        return self::$m3PatientCache[$patientId] ??= (function () use ($patientId) {
            $moves = [];
            foreach (Db::i()->where('movedFrom', 'k2', $patientId) as $m) {
                $moves[$m['reservationId'] ?? ''][] = $m;
            }
            foreach ($moves as &$ms) {
                usort($ms, fn($a, $b) => parse_ms($a['movedAt']) <=> parse_ms($b['movedAt']));
            }
            unset($ms);
            $rs = [];
            foreach (Db::i()->where('reservation', 'k2', $patientId) as $x) {
                $rec = Db::i()->get(self::M3_SYNC_KIND, $x['id']);
                $rs[$x['id']] = ['r' => $x, 'rec' => is_array($rec) ? $rec : null];
            }
            return ['reservations' => $rs, 'moves' => $moves];
        })();
    }

    private static function m3Hm(string $iso): string
    {
        $m = minutes_of_day($iso);
        return sprintf('%02d%02d', intdiv($m, 60), $m % 60);
    }

    /** $sinceMs の時にこの予約があった日時（その後に動かしていれば、最初に動かす前の日時） */
    private static function m3PlaceSince(array $r, int $sinceMs): array
    {
        $at = $r['startAt'];
        foreach (self::m3PatientDocs($r['patientId'])['moves'][$r['id']] ?? [] as $m) {
            if (parse_ms($m['movedAt']) >= $sinceMs) {
                $at = $m['startAt'];
                break;
            }
        }
        return ['date' => clinic_date_of($at), 'time' => self::m3Hm($at)];
    }

    /** 写し始める前からある予約（スタッフの手入力）が、写し始めた時にデジカルにあった場所。写し始めた後の予約・抜けていた予約・始める前の取消は null */
    private static function m3StaffPlace(array $r, ?array $rec, int $startMs): ?array
    {
        if (parse_ms($r['createdAt']) >= $startMs || !empty($rec['backfill'])) {
            return null;
        }
        if ($r['status'] === 'cancelled' && (!isset($r['cancelledAt']) || parse_ms($r['cancelledAt']) < $startMs)) {
            return null;
        }
        return self::m3PlaceSince($r, $startMs);
    }

    /** この予約が今デジカルのどこに入っているか（まとめた予約なら、まとめた1件の場所）。入っていなければ null */
    private static function m3OwnPlace(array $r, ?array $rec, ?array $patient, int $startMs): ?array
    {
        $no = trim((string) ($patient['m3ChartNo'] ?? ''));
        $written = $rec['written'] ?? null;
        if ($written === 'synced') {
            // 場所の記録がない（「対応済み」にした予約など）：記録した時の日時
            return isset($rec['digikar'])
                ? ['patientNo' => (string) $rec['digikar']['patientNo'], 'date' => $rec['digikar']['date'], 'time' => $rec['digikar']['time']]
                : ['patientNo' => $no, ...self::m3PlaceSince($r, parse_ms($rec['placedAt'] ?? $rec['at']))];
        }
        if ($written === null) {
            $staff = self::m3StaffPlace($r, $rec, $startMs);
            return $staff === null ? null : ['patientNo' => $no, ...$staff];
        }
        return null;
    }

    /**
     * この患者のその日のデジカルの1件について分かっていること。
     * time：最後に写した・見つけた時刻、members：その1件にまとめてある予約、keep：受付メモがスタッフの手書きのまま
     */
    private static function m3RowOn(string $patientId, string $date, int $startMs): ?array
    {
        $best = null;
        $ids = [];
        $staff = [];
        $staffTime = null;
        foreach (self::m3PatientDocs($patientId)['reservations'] as $id => ['r' => $x, 'rec' => $rec]) {
            if (self::m3IsBlock($x, self::patients()[$patientId] ?? null)) {
                continue;
            }
            $sp = self::m3StaffPlace($x, $rec, $startMs);
            if ($sp !== null && $sp['date'] === $date) {
                $staff[] = $id;
                $staffTime = $staffTime === null || strcmp($sp['time'], $staffTime) < 0 ? $sp['time'] : $staffTime;
            }
            $w = $rec['written'] ?? null;
            // 取り消したがほかの予約のために残した1件（rowKept）、別の日へ動いて残していった1件（left）も手がかり
            $here = ($rec['digikar']['date'] ?? null) === $date && ($w === 'synced' || ($w === 'cancelled' && !empty($rec['rowKept'])));
            $left = ($rec['left']['date'] ?? null) === $date;
            foreach ([
                $here ? ['time' => $rec['digikar']['time'], 'at' => $rec['placedAt'] ?? $rec['at'], 'members' => $rec['members'] ?? null, 'keep' => !empty($rec['keepMemo'])] : null,
                $left ? [...$rec['left'], 'keep' => !empty($rec['left']['keep'])] : null,
            ] as $c) {
                if ($c === null) {
                    continue;
                }
                $ids[] = $id;
                if ($best === null || parse_ms($c['at']) >= parse_ms($best['at'])) {
                    $best = $c;
                }
            }
        }
        if ($best === null && $staff === []) {
            return null;
        }
        $known = isset($best['members']);
        return [
            'time' => $best['time'] ?? $staffTime,
            'members' => $known ? $best['members'] : array_values(array_unique([...$staff, ...$ids])),
            'keep' => $known ? $best['keep'] : $staff !== [],
            // 今のまとめ方（12/24〜）で写したことのある1件か
            'known' => $known,
        ];
    }

    private static function m3SameSet(array $a, array $b): bool
    {
        sort($a);
        sort($b);
        return array_values(array_unique($a)) === array_values(array_unique($b));
    }

    /** その日（患者番号 $no）に、この予約のほかに有効な予約が残っているか */
    private static function m3Stays(array $r, ?array $patient, string $no, string $date): bool
    {
        if ($no === trim((string) ($patient['m3ChartNo'] ?? ''))) {
            return self::m3DayOthers([...$r, 'startAt' => $date . 'T12:00:00+09:00']) !== [];
        }
        // 予約の患者を入れ替えた・カルテ番号を直した：前の番号の患者の予約で見る
        foreach (Db::i()->where('reservation', 'k1', $date) as $x) {
            $p = self::patients()[$x['patientId']] ?? null;
            if ($x['id'] !== $r['id'] && !self::inactive($x) && trim((string) ($p['m3ChartNo'] ?? '')) === $no && !self::m3IsBlock($x, $p)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 有効な予約：デジカルの1件をどうするか（拡張機能はこのとおりに動かす）。
     * leader：その日の最初の予約か、leaderTime：その日の1件の時刻、hint：今その日に入っているはずの時刻、
     * from：別の場所に入っている元の1件（fromStays：そこに残る予約がある＝動かさない）、
     * memo：keep＝スタッフの受付メモを残し時刻だけ直す／write＝書き直す／soft＝新しく入れる（同じ時刻の1件がもうあれば触らない）
     */
    private static function m3Plan(array $r, ?array $rec, ?array $patient, int $startMs): array
    {
        $date = clinic_date_of($r['startAt']);
        $time = self::m3Hm($r['startAt']);
        $no = trim((string) ($patient['m3ChartNo'] ?? ''));
        $others = self::m3DayOthers($r);
        $key = fn(array $x) => normalize_iso($x['startAt']) . '|' . $x['id'];
        $first = $r;
        foreach ($others as $x) {
            if (strcmp($key($x), $key($first)) < 0) {
                $first = $x;
            }
        }
        $now = [$r['id'], ...array_column($others, 'id')];
        $here = self::m3RowOn($r['patientId'], $date, $startMs);
        $own = self::m3OwnPlace($r, $rec, $patient, $startMs);
        $from = $own !== null && ($own['date'] !== $date || $own['patientNo'] !== $no) ? $own : null;
        $stays = $from !== null && self::m3Stays($r, $patient, $from['patientNo'], $from['date']);
        $old = $from !== null && $from['patientNo'] === $no ? self::m3RowOn($r['patientId'], $from['date'], $startMs) : null;
        $src = $here ?? ($stays ? null : $old);
        $keep = $src !== null && $src['keep'] && self::m3SameSet($src['members'], $now);
        return [
            'leader' => $first['id'] === $r['id'],
            'leaderTime' => self::m3Hm($first['startAt']),
            'time' => $time,
            'hint' => $here['time'] ?? null,
            // キャンセル料の印を付けるときは、必ず受付メモを書き直す（スタッフの受付メモのまま・すでにある1件に触らない、にはしない）
            'memo' => self::m3DayChangeFee([$r, ...$others]) ? 'write' : ($keep ? 'keep' : ($here === null && $own === null ? 'soft' : 'write')),
            'from' => $from,
            'fromStays' => $stays,
            'members' => $now,
            'fromMembers' => $old['members'] ?? null,
            'fromKeep' => $old['keep'] ?? false,
        ];
    }

    /** 取り消された予約：デジカルの1件を取り消すか（stays：同じ日にほかの予約が残る＝取り消さず、残る予約が引き継ぐ） */
    private static function m3CancelPlan(array $r, ?array $rec, ?array $patient, int $startMs): array
    {
        $date = clinic_date_of($r['startAt']);
        $time = self::m3Hm($r['startAt']);
        $no = trim((string) ($patient['m3ChartNo'] ?? ''));
        // 登録したかもしれない場所（確かめられず要確認だった予約）も見る
        $place = self::m3OwnPlace($r, $rec, $patient, $startMs)
            ?? (isset($rec['digikar']) ? array_intersect_key($rec['digikar'], ['patientNo' => 1, 'date' => 1, 'time' => 1]) : ['patientNo' => $no, 'date' => $date, 'time' => $time]);
        $row = self::m3RowOn($r['patientId'], $place['date'], $startMs);
        return [
            'place' => $place,
            'stays' => self::m3Stays($r, $patient, $place['patientNo'], $place['date']),
            // 前の場所になければ今の日時の場所も見る（スタッフがデジカルで先に動かしていることがある）。そこにほかの予約があれば見ない
            'also' => ($place['date'] !== $date || $place['time'] !== $time) && $no !== '' && self::m3DayOthers($r) === [] ? ['patientNo' => $no, 'date' => $date, 'time' => $time] : null,
            'members' => $row['members'] ?? null,
        ];
    }

    /** 写しの記録がまだない前からある予約：日時か、その日にまとめる予約の顔ぶれが変わったか */
    private static function m3StaffChanged(array $r, ?array $patient, int $startMs): bool
    {
        if (trim((string) ($patient['m3ChartNo'] ?? '')) === '') {
            return false;
        }
        $date = clinic_date_of($r['startAt']);
        $sp = self::m3PlaceSince($r, $startMs);
        if ($sp['date'] !== $date || $sp['time'] !== self::m3Hm($r['startAt'])) {
            return true;
        }
        $plan = self::m3Plan($r, null, $patient, $startMs);
        $row = self::m3RowOn($r['patientId'], $date, $startMs);
        if ($plan['leader']) {
            return $row !== null && ($row['time'] !== $plan['time'] || !self::m3SameSet($row['members'], $plan['members']));
        }
        // 同じ日の1件をこのまとめ方で写した後は、この予約にも記録を残す（最初の予約が消えたときに引き継げるように）
        return $row !== null && $row['known'];
    }

    // ---- デジカルの氏名の直し（院長 12/16：拡張機能が新規登録した患者の姓と名の間に全角スペースがない） ----
    // 患者ごとに1件（id は患者ID）。todo（スタッフが姓名の区切りを確かめる）→ ready（拡張機能が直す）→ done／review（直せなかった）。外した分は消す
    private const M3_NAME_KIND = 'm3NameFix';

    /** 姓と名の間を全角スペース1つに。区切りがなければ null */
    public static function m3SplitName(string $s): ?string
    {
        $t = preg_replace('/[\s　]+/u', '　', trim(mb_convert_kana($s, 's')));
        return preg_match('/^[^　]+　[^　]+$/u', (string) $t) === 1 ? $t : null;
    }

    /** 直す一覧（state を渡すとその状態だけ）。氏名・フリガナは今の LANE RESERVE の患者のもの、確かめた後は直す中身 */
    public static function m3NameFixes(?string $state = null): array
    {
        $out = [];
        foreach (Db::i()->all(self::M3_NAME_KIND) as $id => $rec) {
            if ($state !== null && ($rec['state'] ?? '') !== $state) {
                continue;
            }
            $p = self::patients()[$id] ?? null;
            if ($p === null || !empty($p['deleted'])) {
                continue;
            }
            $out[] = [
                'patientId' => $id,
                'chartNo' => (string) ($p['m3ChartNo'] ?? $rec['chartNo'] ?? ''),
                'state' => $rec['state'],
                'name' => $rec['name'] ?? (string) ($p['name'] ?? ''),
                'kana' => $rec['kana'] ?? (string) ($p['kana'] ?? ''),
                'reason' => $rec['reason'] ?? null,
                'at' => $rec['at'] ?? null,
            ];
        }
        usort($out, fn($a, $b) => strnatcmp($a['chartNo'], $b['chartNo']));
        return $out;
    }

    /** 直す一覧に入れる（本番で一度だけ。11/20 以降に M3カルテ番号だけが入った＝デジカルに新規登録して書き戻した患者） */
    public static function seedM3NameFixes(string $since, int $minChartNo): int
    {
        return Db::i()->transaction(function () use ($since, $minChartNo) {
            $added = 0;
            foreach (Db::i()->all('patientHistory') as $pid => $list) {
                foreach ((array) $list as $e) {
                    if ((array) ($e['fields'] ?? []) !== ['M3カルテ番号'] || (string) ($e['at'] ?? '') < $since) {
                        continue;
                    }
                    $p = self::patients()[(string) $pid] ?? null;
                    $no = (string) ($p['m3ChartNo'] ?? '');
                    if ($p === null || !empty($p['deleted']) || !ctype_digit($no) || (int) $no < $minChartNo || Db::i()->get(self::M3_NAME_KIND, (string) $pid) !== null) {
                        break;
                    }
                    Db::i()->put(self::M3_NAME_KIND, (string) $pid, ['state' => 'todo', 'chartNo' => $no, 'at' => now_iso()]);
                    $added++;
                    break;
                }
            }
            return $added;
        });
    }

    /** スタッフが姓名の区切りを確かめた：LANE RESERVE の患者の氏名・フリガナも同じに直し、拡張機能が直す待ちにする */
    public static function confirmM3NameFix(string $pid, string $name, string $kana, ?array $by = null): array
    {
        return Db::i()->transaction(function () use ($pid, $name, $kana, $by) {
            $rec = Db::i()->get(self::M3_NAME_KIND, $pid);
            if ($rec === null) {
                throw new StoreError('not_found', '直す一覧にない患者です');
            }
            $n = self::m3SplitName($name);
            $k = self::m3SplitName(mb_convert_kana($kana, 'KVC'));
            if ($n === null || $k === null) {
                throw new StoreError('invalid', '氏名とフリガナは、姓と名の間にスペースを1つ入れてください');
            }
            $p = self::patient($pid);
            // LANE RESERVE の氏名は半角スペースで持つ（patientFields がそろえる）。同じなら何もしない
            self::updatePatient($pid, ['version' => $p['version'], 'name' => $n, 'kana' => $k], $by);
            Db::i()->put(self::M3_NAME_KIND, $pid, ['state' => 'ready', 'chartNo' => (string) ($p['m3ChartNo'] ?? ''), 'name' => $n, 'kana' => $k, 'at' => now_iso()]);
            return ['ok' => true];
        });
    }

    /** 一覧から外す（デジカルで手で直した・直さなくてよい） */
    public static function skipM3NameFix(string $pid): array
    {
        Db::i()->delete(self::M3_NAME_KIND, $pid);
        return ['ok' => true];
    }

    /** 拡張機能が直した結果（done／review。review は理由つきで一覧に戻す） */
    public static function recordM3NameFix(string $pid, string $result, string $reason, ?array $by = null): array
    {
        return Db::i()->transaction(function () use ($pid, $result, $reason, $by) {
            $rec = Db::i()->get(self::M3_NAME_KIND, $pid);
            if ($rec === null || ($rec['state'] ?? '') !== 'ready') {
                throw new StoreError('invalid', '直す待ちの患者ではありません');
            }
            if ($result === 'review' && trim($reason) === '') {
                throw new StoreError('invalid', '直せなかった理由を入れてください');
            }
            Db::i()->put(self::M3_NAME_KIND, $pid, drop_null([...$rec, 'state' => $result, 'reason' => $result === 'review' ? mb_substr(trim($reason), 0, 300) : null, 'at' => now_iso()]));
            Auth::audit($by ?? self::INTEGRATION_ACTOR, $result === 'done' ? 'デジカルの氏名を直した' : 'デジカルの氏名を直せなかった', $pid);
            return ['ok' => true];
        });
    }

    /** 要確認の理由が「患者情報が足りない」か（印 needsPatient。印のない前の記録は理由の文言で見分ける） */
    private static function m3NeedsPatient(array $rec): bool
    {
        return !empty($rec['needsPatient']) || self::m3PatientReason((string) ($rec['reason'] ?? '')) !== null;
    }

    /** 'register'：新規患者登録に要る情報がない／'chart'：カルテ番号（M3）がない／null：ほかの理由 */
    private static function m3PatientReason(string $reason): ?string
    {
        if (str_starts_with($reason, 'カルテ番号がなく、デジカルに新規患者登録するための')) {
            return 'register';
        }
        return str_starts_with($reason, 'カルテ番号（M3）がありません') ? 'chart' : null;
    }

    /** 今の患者で写せるか：M3カルテ番号がある、または（新規患者登録で済むとき）氏名・フリガナ・性別（男女）・生年月日がそろっている */
    private static function m3PatientReady(array $rec, ?array $patient): bool
    {
        if ($patient === null) {
            return false;
        }
        if (trim((string) ($patient['m3ChartNo'] ?? '')) !== '') {
            return true;
        }
        if (self::m3PatientReason((string) ($rec['reason'] ?? '')) === 'chart') {
            return false;
        }
        // 氏名・フリガナは姓と名の間にスペースがあること（デジカルには全角スペースで入れる。院長 12/16）
        $split = fn($x) => preg_match('/\S[\s　]+\S/u', trim((string) $x)) === 1;
        // フリガナはカタカナ（ひらがな・半角も可）だけ。漢字などはデジカルが「不正な値です」ではじく（12/16）
        $kanaOnly = preg_match('/^[ァ-ヶー\s　]+$/u', trim(mb_convert_kana((string) ($patient['kana'] ?? ''), 'KVC'))) === 1;
        return $split($patient['name'] ?? '') && $split($patient['kana'] ?? '') && $kanaOnly
            && in_array($patient['sex'] ?? '', ['male', 'female'], true)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($patient['birthDate'] ?? '')) === 1;
    }

    private static function m3Item(string $action, array $r, ?array $patient, string $fp, ?array $rec, int $startMs, array $sameDay = []): array
    {
        // 同じ患者・同じ日のほかの有効な予約と、この予約がその日の最初（デジカルの1件を持つ）か
        $others = self::m3DayOthers($r);
        $hm = function (array $x): string {
            $m = minutes_of_day($x['startAt']);
            return sprintf('%02d%02d', intdiv($m, 60), $m % 60);
        };
        $key = fn(array $x) => normalize_iso($x['startAt']) . '|' . $x['id'];
        $firstOfDay = self::inactive($r) ? $others === [] : !array_filter($others, fn($x) => strcmp($key($x), $key($r)) < 0);
        $lane = self::lanes()[$r['laneId']] ?? null;
        $menus = array_map(fn($id) => ['id' => $id, 'name' => self::menus()[$id]['name'] ?? '', 'abbr' => self::menus()[$id]['abbr'] ?? ''], $r['menuIds'] ?? []);
        $startMin = minutes_of_day($r['startAt']);
        $res = [
            'id' => $r['id'],
            'version' => $r['version'],
            'fingerprint' => $fp,
            'status' => $r['status'],
            'date' => clinic_date_of($r['startAt']),
            // デジカルの受付メモの先頭に書く形（半角4桁）
            'time' => sprintf('%02d%02d', intdiv($startMin, 60), $startMin % 60),
            'startAt' => normalize_iso($r['startAt']),
            'endAt' => normalize_iso($r['endAt']),
            'minutes' => intdiv(parse_ms($r['endAt']) - parse_ms($r['startAt']), 60000),
            'lane' => $lane ? ['id' => $lane['id'], 'name' => $lane['name'], 'shortName' => $lane['shortName'] ?? $lane['name']] : null,
            'menus' => $menus,
            'memo' => (string) ($r['memo'] ?? ''),
            // 写し始める前からある予約（スタッフがデジカルに手で入れたもの）
            'preexisting' => parse_ms($r['createdAt']) < $startMs,
            'sameDay' => array_map($hm, $others),
            // その日の最初の有効な予約でなければ、デジカルでは最初の予約の1件にまとめる
            'firstOfDay' => $firstOfDay,
            // 同じ日のほかの予約の中身（デジカルの1件の受付メモに、2件目以降のメニューもまとめて書くため。院長 11/24）
            'sameDayParts' => array_map(fn($x) => [
                'time' => $hm($x),
                'minutes' => intdiv(parse_ms($x['endAt']) - parse_ms($x['startAt']), 60000),
                'lane' => self::lanes()[$x['laneId']]['name'] ?? '',
                'menus' => array_map(fn($id) => ['id' => $id, 'name' => self::menus()[$id]['name'] ?? '', 'abbr' => self::menus()[$id]['abbr'] ?? ''], $x['menuIds'] ?? []),
                'memo' => (string) ($x['memo'] ?? ''),
            ], $others),
        ];
        foreach (['cancelledAt', 'cancelReason', 'visitId'] as $k) {
            if (isset($r[$k])) {
                $res[$k] = $r[$k];
            }
        }
        $pt = null;
        if ($patient) {
            $pt = ['id' => $patient['id']];
            foreach (['m3ChartNo', 'chartNo', 'name', 'kana', 'sex', 'birthDate', 'phone', 'postalCode', 'address'] as $k) {
                if (isset($patient[$k]) && $patient[$k] !== '') {
                    $pt[$k] = $patient[$k];
                }
            }
        }
        $plan = $action === 'memo' || $action === 'review' ? null : ($r['status'] === 'cancelled' ? ['cancel' => self::m3CancelPlan($r, $rec, $patient, $startMs)] : ['place' => self::m3Plan($r, $rec, $patient, $startMs)]);
        // その日の最初の予約が写せるまで、ほかの予約は待つ
        $leader = $plan['place']['leader'] ?? ($action === 'review' && $firstOfDay && !self::inactive($r));
        return ['action' => $action, 'reservation' => $res, 'patient' => $pt, 'previous' => $rec, 'leader' => $leader, ...($plan ?? [])];
    }

    /**
     * 写した結果を記録する。fingerprint は一覧で受け取ったもの（写している間に予約が変わっていたら断る＝次の一覧でやり直す）。
     * result：synced（登録・変更を写した）／cancelled（デジカルで取消にした）／review（要確認、reason 必須）
     */
    public static function recordM3Sync(string $id, array $in, ?array $by = null): array
    {
        $by ??= self::INTEGRATION_ACTOR;
        if (self::m3SyncStart() === null) {
            throw new StoreError('invalid', 'デジカルへの写しはまだ始めていません');
        }
        return Db::i()->transaction(function () use ($id, $in, $by) {
            $r = self::reservation($id);
            $fp = self::m3Fingerprint($r);
            if ($in['fingerprint'] !== $fp) {
                throw new StoreError('version_conflict', '写している間に予約が変わりました。一覧を読み直してください');
            }
            $result = $in['result'];
            $reason = trim((string) ($in['reason'] ?? ''));
            if ($result === 'review' && $reason === '') {
                throw new StoreError('invalid', '要確認の理由を入れてください');
            }
            if ($result === 'cancelled' && $r['status'] !== 'cancelled') {
                throw new StoreError('invalid', 'この予約は取り消されていません');
            }
            if ($result === 'synced' && self::inactive($r)) {
                throw new StoreError('invalid', 'この予約は取り消されています');
            }
            $cur = Db::i()->get(self::M3_SYNC_KIND, $id);
            $prev = is_array($cur) ? $cur : null;
            $at = now_iso();
            $rec = [
                'reservationId' => $id,
                'state' => $result,
                // デジカルに今どう入っているか（要確認でも前の状態を覚えておく）
                'written' => $result === 'review' ? ($prev['written'] ?? null) : $result,
                'fingerprint' => $fp,
                'version' => $r['version'],
                'at' => $at,
            ];
            $digikar = $in['digikar'] ?? ($prev['digikar'] ?? null);
            if ($digikar !== null) {
                $rec['digikar'] = $digikar;
            }
            $rec = [...$rec, ...self::m3RowState($r, $prev, $result, $at, ($in['memo'] ?? '') === 'write')];
            if ($reason !== '') {
                $rec['reason'] = $reason;
            }
            if ($result === 'review' && self::m3PatientReason($reason) !== null) {
                $rec['needsPatient'] = true;
            }
            if (!empty($prev['backfill'])) {
                $rec['backfill'] = true;
            }
            if (!empty($prev['notSame'])) {
                $rec['notSame'] = $prev['notSame'];
            }
            $log = $prev['log'] ?? [];
            $log[] = array_filter(['at' => $at, 'state' => $result, 'version' => $r['version'], 'reason' => $reason ?: null], fn($x) => $x !== null);
            $rec['log'] = array_slice($log, -10);
            Db::i()->put(self::M3_SYNC_KIND, $id, $rec);
            $label = ['synced' => '写し済み', 'cancelled' => '取消を写した', 'review' => '要確認'][$result];
            Auth::audit($by, "デジカルへの写し（{$label}）", $id);
            return $rec;
        });
    }

    /** 記録に残す、デジカルの1件の様子（まとめた予約の顔ぶれ・スタッフの受付メモのままか・ほかの予約のために残した1件） */
    private static function m3RowState(array $r, ?array $prev, string $result, string $at, bool $rewritten = false): array
    {
        $startMs = parse_ms((string) self::m3SyncStart());
        $patient = self::patients()[$r['patientId']] ?? null;
        $old = array_intersect_key($prev ?? [], ['placedAt' => 1, 'members' => 1, 'keepMemo' => 1, 'left' => 1, 'rowKept' => 1]);
        if ($result === 'review') {
            return $old;
        }
        if ($result === 'cancelled') {
            $p = self::m3CancelPlan($r, $prev, $patient, $startMs);
            return ['placedAt' => $at, ...($p['stays'] ? ['rowKept' => true, 'members' => $p['members'] ?? [$r['id']], ...(!isset($prev['digikar']) && $p['place']['patientNo'] !== '' ? ['digikar' => $p['place']] : [])] : [])];
        }
        $p = self::m3Plan($r, $prev, $patient, $startMs);
        $left = $p['from'] !== null && $p['fromStays'] && $p['fromMembers'] !== null
            ? ['date' => $p['from']['date'], 'time' => $p['from']['time'], 'at' => $at, 'members' => $p['fromMembers'], 'keep' => $p['fromKeep']]
            : ($old['left'] ?? null);
        return ['placedAt' => $at, 'members' => $p['members'], ...($p['memo'] === 'keep' && !$rewritten ? ['keepMemo' => true] : []), ...($left !== null ? ['left' => $left] : [])];
    }

    /**
     * 写し始めの前に入っていたのにデジカルに抜けていた予約を、写す対象にする（院長 11/25・12/03）。
     * まだ記録のない有効な予約だけ。写し方は新しい予約と同じ（すでにあれば何もしない・時刻が違えば直す・同じ日はまとめる）
     * @param string[] $ids
     */
    public static function markM3Backfill(array $ids, array $by): array
    {
        return Db::i()->transaction(function () use ($ids, $by) {
            $done = [];
            foreach ($ids as $id) {
                $r = self::reservation($id);
                if (self::inactive($r) || Db::i()->get(self::M3_SYNC_KIND, $id) !== null) {
                    continue;
                }
                Db::i()->put(self::M3_SYNC_KIND, $id, ['reservationId' => $id, 'state' => 'backfill', 'backfill' => true, 'fingerprint' => '', 'at' => now_iso(), 'log' => [['at' => now_iso(), 'state' => 'backfill']]]);
                $done[] = $id;
            }
            Auth::audit($by, 'デジカルへの写し（抜けていた予約を写す対象に：' . count($done) . '件）');
            return $done;
        });
    }

    /**
     * 要確認の予約を「もう一度写す」：要確認になる前の状態に戻し、次の写しで考え直させる。
     * まだ写していなかった予約は記録を消す（新しく入れる／前からある予約の取消）。写した予約は写し直す（変更・取消・戻す）
     */
    public static function retryM3Sync(string $id, array $by, bool $newPatient = false): array
    {
        return Db::i()->transaction(function () use ($id, $by, $newPatient) {
            self::reservation($id);
            $rec = Db::i()->get(self::M3_SYNC_KIND, $id);
            if (!is_array($rec) || $rec['state'] !== 'review') {
                throw new StoreError('invalid', 'この予約は要確認ではありません');
            }
            // スタッフが「別の方」と確かめたデジカルの患者番号。その番号の方がいても新規患者登録してよい（ほかの番号の方がいればまた要確認。院長 12/11）
            $notSame = $rec['notSame'] ?? [];
            if ($newPatient) {
                if (!preg_match('/^同じ(?:フリガナの|生年月日・同じ姓の)患者がデジカルにいます（患者番号 ([\d・]+)）/u', (string) ($rec['reason'] ?? ''), $m)) {
                    throw new StoreError('invalid', '同じフリガナ・生年月日の患者がいるための要確認ではありません');
                }
                $notSame = array_values(array_unique([...$notSame, ...explode('・', $m[1])]));
                $rec['notSame'] = $notSame;
            }
            $written = $rec['written'] ?? null;
            if ($written === null && ($notSame !== [] || !empty($rec['backfill']))) {
                // 抜けていた予約として写す対象のまま、新しく入れ直す
                Db::i()->put(self::M3_SYNC_KIND, $id, [
                    'reservationId' => $id, 'state' => !empty($rec['backfill']) ? 'backfill' : 'retry', 'fingerprint' => '', 'at' => now_iso(),
                    ...(!empty($rec['backfill']) ? ['backfill' => true] : []), ...($notSame !== [] ? ['notSame' => $notSame] : []),
                    'log' => array_slice([...($rec['log'] ?? []), ['at' => now_iso(), 'state' => 'retry']], -10),
                ]);
            } elseif ($written === null) {
                Db::i()->delete(self::M3_SYNC_KIND, $id);
            } else {
                $log = $rec['log'] ?? [];
                $log[] = ['at' => now_iso(), 'state' => 'retry'];
                // 指紋を空にして、今の予約の中身で写し直させる
                Db::i()->put(self::M3_SYNC_KIND, $id, [...$rec, 'state' => $written, 'fingerprint' => '', 'reason' => null, 'log' => array_slice($log, -10)]);
            }
            Auth::audit($by, $newPatient ? 'デジカルへの写し（別の方として新規登録）' : 'デジカルへの写し（もう一度写す）', $id);
            return ['ok' => true];
        });
    }

    /**
     * 要確認の予約を「対応済み」：スタッフがデジカルで手で直したので、今の中身で写し済み（取り消された予約は取消済み）として一覧から外す。
     * この後に LANE RESERVE で予約が変われば、いつもどおり写す
     */
    public static function resolveM3Sync(string $id, array $by): array
    {
        return Db::i()->transaction(function () use ($id, $by) {
            $r = self::reservation($id);
            $rec = Db::i()->get(self::M3_SYNC_KIND, $id);
            if (!is_array($rec) || $rec['state'] !== 'review') {
                throw new StoreError('invalid', 'この予約は要確認ではありません');
            }
            $state = self::inactive($r) ? 'cancelled' : 'synced';
            $log = $rec['log'] ?? [];
            $log[] = ['at' => now_iso(), 'state' => 'resolved'];
            // スタッフがデジカルを今の中身に直した：デジカルの1件は今の日（その日の最初の予約の時刻）にある
            $patient = self::patients()[$r['patientId']] ?? null;
            $row = self::m3RowState($r, $rec, $state, now_iso());
            $no = trim((string) ($patient['m3ChartNo'] ?? ''));
            if ($state === 'synced' && preg_match('/^\d{1,12}$/', $no)) {
                $p = self::m3Plan($r, $rec, $patient, parse_ms((string) self::m3SyncStart()));
                $row['digikar'] = ['patientNo' => $no, 'date' => clinic_date_of($r['startAt']), 'time' => $p['leaderTime'], ...($p['leader'] ? [] : ['merged' => true])];
            }
            unset($rec['rowKept'], $rec['keepMemo'], $rec['left'], $rec['needsPatient']);
            Db::i()->put(self::M3_SYNC_KIND, $id, [...$rec, ...$row, 'state' => $state, 'written' => $state, 'fingerprint' => self::m3Fingerprint($r), 'version' => $r['version'], 'reason' => null, 'resolvedAt' => now_iso(), 'log' => array_slice($log, -10)]);
            Auth::audit($by, 'デジカルへの写し（要確認を対応済みに）', $id);
            return ['ok' => true];
        });
    }

    private const M3_LOCK_META = 'm3SyncLock';
    /** これより古い拡張機能には写させない（古い版の取消の失敗が12/17〜12/22に続いた。版を送らないものは古い版） */
    public const M3_MIN_EXTENSION = '0.4.3';

    /**
     * 写す札（ロック）：拡張機能を入れたパソコンのうち1台だけが写す。持っている間は ttl 秒ごとに取り直す（延長）。
     * 持ち主が閉じられて期限が切れたら、次に起動しているパソコンが取る
     */
    public static function claimM3Lock(string $clientId, string $label, int $ttlSec = 180, string $version = self::M3_MIN_EXTENSION): array
    {
        if (!preg_match('/^\d+(\.\d+){1,3}$/', $version) || version_compare($version, self::M3_MIN_EXTENSION, '<')) {
            throw new StoreError('invalid', 'デジカル写しの拡張機能が古いため写しません。LANE RESERVE の設定から新しいもの（' . self::M3_MIN_EXTENSION . ' 以上）を入れ直してください');
        }
        return Db::i()->transaction(function () use ($clientId, $label, $ttlSec, $version) {
            $now = (int) floor(microtime(true) * 1000);
            $cur = Db::i()->meta(self::M3_LOCK_META);
            if (is_array($cur) && $cur['clientId'] !== $clientId && $cur['until'] > $now) {
                return ['ok' => false, 'holder' => $cur['label'], 'until' => $cur['until']];
            }
            $next = ['clientId' => $clientId, 'label' => $label, 'version' => $version, 'seenAt' => $now, 'until' => $now + $ttlSec * 1000, 'since' => is_array($cur) && $cur['clientId'] === $clientId ? ($cur['since'] ?? $now) : $now];
            Db::i()->setMeta(self::M3_LOCK_META, $next);
            return ['ok' => true, 'holder' => $label, 'until' => $next['until']];
        });
    }

    /** 札を返す（そのパソコンが持っているときだけ） */
    public static function releaseM3Lock(string $clientId): array
    {
        return Db::i()->transaction(function () use ($clientId) {
            $cur = Db::i()->meta(self::M3_LOCK_META);
            if (is_array($cur) && $cur['clientId'] === $clientId) {
                Db::i()->setMeta(self::M3_LOCK_META, [...$cur, 'until' => 0]);
            }
            return ['ok' => true];
        });
    }

    /** 最後に写しが動いた時刻とパソコン（止まっていることに気づけるように。設定の画面用） */
    public static function m3LastRun(): ?array
    {
        $cur = Db::i()->meta(self::M3_LOCK_META);
        if (!is_array($cur)) {
            return null;
        }
        return ['holder' => $cur['label'], 'version' => $cur['version'] ?? null, 'at' => $cur['seenAt'] ?? ($cur['until'] > 0 ? $cur['until'] - 180_000 : null)];
    }

    /** 札の今の持ち主（設定の画面用） */
    public static function m3LockStatus(): ?array
    {
        $cur = Db::i()->meta(self::M3_LOCK_META);
        if (!is_array($cur) || $cur['until'] <= (int) floor(microtime(true) * 1000)) {
            return null;
        }
        return ['holder' => $cur['label'], 'until' => $cur['until'], 'since' => $cur['since'] ?? null];
    }

    /**
     * 受付メモの1行（Claude が作る。docs/M3-SYNC.md）。中身（fingerprint）が同じ間は作り直さない
     * @return array{memoLine: string, fingerprint: string, cached: bool}
     */
    public static function m3SyncMemo(string $id): array
    {
        $start = self::m3SyncStart();
        if ($start === null) {
            throw new StoreError('invalid', 'デジカルへの写しはまだ始めていません');
        }
        $r = self::reservation($id);
        $fp = self::m3Fingerprint($r);
        $cache = Db::i()->get('m3memo', $id);
        if (is_array($cache) && ($cache['fingerprint'] ?? '') === $fp && is_string($cache['memoLine'] ?? null)) {
            return ['memoLine' => self::m3FeeMark($r, self::m3OldPrice($r, $cache['memoLine'])), 'fingerprint' => $fp, 'cached' => true, 'usage' => M3Memo::usage()];
        }
        $item = self::m3Item('memo', $r, self::patients()[$r['patientId']] ?? null, $fp, null, parse_ms($start));
        $line = M3Memo::generate($item);
        Db::i()->put('m3memo', $id, ['fingerprint' => $fp, 'memoLine' => $line, 'at' => now_iso()]);
        return ['memoLine' => self::m3FeeMark($r, self::m3OldPrice($r, $line)), 'fingerprint' => $fp, 'cached' => false, 'usage' => M3Memo::usage()];
    }

    /** キャンセル料のかかる変更がある日は、受付メモの最初（時刻の前）に「キャンセル料徴収あり」（院長 12/30） */
    private static function m3FeeMark(array $r, string $line): string
    {
        return self::m3DayChangeFee([$r, ...self::m3DayOthers($r)]) ? self::M3_CHANGE_FEE_MARK . '　' . $line : $line;
    }

    /** シミ・ほくろの料金を変えた時（院長 12/03）より前に入った予約 */
    public const M3_OLD_PRICE_BEFORE = '2026-12-03T09:48:00Z';

    /**
     * その時より前に入っていたシミ・ほくろの予約は、受付メモの最後に「旧料金」（院長 12/03）。
     * デジカルの今の予約には 12/03 に手で足した。写し直しで消えないように、写すときにも付ける
     */
    public static function m3OldPrice(array $r, string $line): string
    {
        // 同じ日のほかの予約（1件にまとめて書く）が前に入ったシミ・ほくろの予約なら、先頭の予約が新しくても付ける（12/24）
        $spot = '/シミ|しみ|染み|ほくろ|ホクロ|黒子/u';
        $old = fn(array $x) => parse_ms($x['createdAt']) < parse_ms(self::M3_OLD_PRICE_BEFORE);
        $oldOther = array_filter(self::m3DayOthers($r), fn($x) => $old($x) && preg_match($spot, implode(' ', array_map(fn($id) => self::menus()[$id]['name'] ?? '', $x['menuIds'] ?? [])) . ' ' . ($x['memo'] ?? '')) === 1);
        if (str_contains($line, '旧料金') || (!$old($r) && $oldOther === [])) {
            return $line;
        }
        if (!preg_match('/シミ|しみ|染み|ほくろ|ホクロ|黒子/u', $line)) {
            return $line;
        }
        $suffix = '　旧料金';
        return mb_substr($line, 0, M3Memo::MAX_LEN - mb_strlen($suffix)) . $suffix;
    }

    // ---- 入力の検査 ----

    private static function checkText(string $label, string $value, int $max, bool $required): string
    {
        $v = clean_name($value);
        if ($required && $v === '') {
            throw new StoreError('invalid', "{$label}を入力してください");
        }
        if (js_length($v) > $max) {
            throw new StoreError('invalid', "{$label}は{$max}文字以内にしてください");
        }
        if (has_forbidden_chars($v)) {
            throw new StoreError('invalid', "{$label}に使えない文字が含まれています");
        }
        return $v;
    }

    /** 改行を許す長文（メモ等）の検査 */
    /** 性別の入力・問診票の回答を female・male・other にそろえる（読めなければ null） */
    private static function sexOf(string $v): ?string
    {
        $t = mb_strtolower(js_trim(normalize_width($v)));
        if (preg_match('/^(female|f|女|女性|おんな)$/u', $t)) {
            return 'female';
        }
        if (preg_match('/^(male|m|男|男性|おとこ)$/u', $t)) {
            return 'male';
        }
        if (preg_match('/^(other|その他|回答しない|答えたくない)$/u', $t)) {
            return 'other';
        }
        return null;
    }

    private static function checkNote(string $label, string $value, int $max): string
    {
        $v = js_trim(str_replace(["\r\n", "\r"], "\n", normalize_nfc($value)));
        if (js_length($v) > $max) {
            throw new StoreError('invalid', "{$label}は{$max}文字以内にしてください");
        }
        if (has_forbidden_chars(str_replace("\n", '', $v))) {
            throw new StoreError('invalid', "{$label}に使えない文字が含まれています");
        }
        return $v;
    }

    /** 入力を検査して保存する値にそろえる。空文字は「未入力」として null（＝項目を消す） */
    private static function patientFields(array $input, ?string $selfId): array
    {
        $out = [];
        $opt = fn(string $v) => $v === '' ? null : $v;
        if (isset($input['name'])) {
            $out['name'] = self::checkText('氏名', $input['name'], 60, true);
        }
        if (isset($input['kana'])) {
            $out['kana'] = self::checkText('フリガナ', $input['kana'], 60, false);
        }
        if (isset($input['nameAlt'])) {
            $out['nameAlt'] = $opt(self::checkText('別の表記', $input['nameAlt'], 60, false));
        }
        if (isset($input['phone'])) {
            $phone = js_trim(normalize_width($input['phone']));
            if ($phone !== '' && !preg_match('/^[0-9+\-() ]{6,20}$/', $phone)) {
                throw new StoreError('invalid', '電話番号の形式が正しくありません');
            }
            $out['phone'] = $opt($phone);
        }
        if (isset($input['email'])) {
            $email = js_trim(normalize_width($input['email']));
            if ($email !== '' && !preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $email)) {
                throw new StoreError('invalid', 'メールアドレスの形式が正しくありません');
            }
            $out['email'] = $opt($email);
        }
        if (isset($input['postalCode'])) {
            $digits = preg_replace('/[〒\s\-‐‑–—―−ーｰ]/u', '', normalize_width($input['postalCode']));
            if ($digits !== '' && !preg_match('/^\d{7}$/', $digits)) {
                throw new StoreError('invalid', '郵便番号は7桁の数字で入力してください');
            }
            $out['postalCode'] = $opt($digits === '' ? '' : substr($digits, 0, 3) . '-' . substr($digits, 3));
        }
        if (isset($input['address'])) {
            $out['address'] = $opt(self::checkText('住所', $input['address'], 200, false));
        }
        if (isset($input['sex'])) {
            $v = js_trim(normalize_width($input['sex']));
            $sex = self::sexOf($v);
            if ($v !== '' && $sex === null) {
                throw new StoreError('invalid', '性別は 女性・男性・その他 から選んでください');
            }
            $out['sex'] = $sex;
        }
        if (isset($input['chartNo'])) {
            $chartNo = js_trim(normalize_width($input['chartNo']));
            // 空欄でもよい（まだ診察券を作っていない患者）。入れるときは英数字で、ほかの患者と重ならないこと
            if ($chartNo !== '' && !preg_match('/^[A-Za-z0-9-]{1,20}$/', $chartNo)) {
                throw new StoreError('invalid', '診察券番号は英数字で入力してください');
            }
            foreach ($chartNo === '' ? [] : self::patients() as $p) {
                if ($p['chartNo'] === $chartNo && $p['id'] !== $selfId) {
                    throw new StoreError('invalid', 'この診察券番号は既に使われています');
                }
            }
            $out['chartNo'] = $chartNo;
        }
        if (isset($input['m3ChartNo'])) {
            $m3 = js_trim(normalize_width($input['m3ChartNo']));
            if ($m3 !== '' && !preg_match('/^[A-Za-z0-9-]{1,20}$/', $m3)) {
                throw new StoreError('invalid', 'M3カルテ番号は英数字で入力してください');
            }
            if ($m3 !== '') {
                foreach (self::patients() as $p) {
                    if (($p['m3ChartNo'] ?? null) === $m3 && $p['id'] !== $selfId && empty($p['deleted'])) {
                        throw new StoreError('invalid', "このM3カルテ番号は " . ($p['chartNo'] !== '' ? "診察券{$p['chartNo']}（{$p['name']}）" : "{$p['name']} さん") . "に登録されています");
                    }
                }
            }
            $out['m3ChartNo'] = $opt($m3);
        }
        if (isset($input['birthDate'])) {
            $b = js_trim($input['birthDate']);
            if ($b !== '' && (!is_date_string($b) || $b < '1900-01-01' || $b > now_in_clinic()['date'])) {
                throw new StoreError('invalid', '生年月日が正しくありません');
            }
            $out['birthDate'] = $opt($b);
        }
        if (isset($input['caution'])) {
            $out['caution'] = $input['caution'] ?: null;
        }
        // リマインドなどの連絡の受け取り先（auto は「LINE がつながっていれば LINE、なければメール」。既定なので保存しない）
        if (isset($input['contactPref'])) {
            if (!in_array($input['contactPref'], ['auto', 'line', 'email', 'none'], true)) {
                throw new StoreError('invalid', 'リマインドの送信方法は 自動・LINE・メール・送信しない から選んでください');
            }
            $out['contactPref'] = $input['contactPref'] === 'auto' ? null : $input['contactPref'];
        }
        if (isset($input['reminderOptOut'])) {
            $out['reminderOptOut'] = $input['reminderOptOut'] ?: null;
        }
        if (isset($input['cautionNote'])) {
            $out['cautionNote'] = $opt(self::checkNote('注意事項', $input['cautionNote'], 500));
        }
        if (isset($input['memo'])) {
            $out['memo'] = $opt(self::checkNote('メモ', $input['memo'], 12000));
        }
        if (isset($input['history'])) {
            $out['history'] = $opt(self::checkNote('既往歴', $input['history'], 2000));
        }
        if (isset($input['medications'])) {
            $out['medications'] = $opt(self::checkNote('内服歴', $input['medications'], 2000));
        }
        if (isset($input['questionnaireOther'])) {
            $out['questionnaireOther'] = $opt(self::checkNote('その他の問診票情報', $input['questionnaireOther'], 8000));
        }
        return $out;
    }

    // ---- ファイル（同意書のスキャン・写真・PDF・Word） ----

    public const MAX_FILE_BYTES = 10 * 1024 * 1024;
    private const FILE_TYPES = [
        'image/jpeg' => 'image', 'image/png' => 'image', 'image/webp' => 'image', 'image/heic' => 'image', 'image/heif' => 'image',
        'application/pdf' => 'pdf', 'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'doc',
    ];

    /** ファイルの先頭の印で種類を確かめる（拡張子や申告だけを信じない） */
    public static function sniffType(string $b): ?string
    {
        if (str_starts_with($b, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($b, "\x89PNG")) {
            return 'image/png';
        }
        if (substr($b, 0, 4) === 'RIFF' && substr($b, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (substr($b, 4, 4) === 'ftyp' && in_array(substr($b, 8, 4), ['heic', 'heix', 'hevc', 'mif1', 'msf1', 'heis'], true)) {
            return 'image/heic';
        }
        if (str_starts_with($b, '%PDF-')) {
            return 'application/pdf';
        }
        if (str_starts_with($b, "\xD0\xCF\x11\xE0")) {
            return 'application/msword';
        }
        if (str_starts_with($b, "PK\x03\x04")) {
            return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        }
        return null;
    }

    private static function cleanFileName(string $name, string $type): string
    {
        $base = js_slice(clean_name((string) preg_replace('#[\\\\/:*?"<>|]#u', '_', $name)), 100);
        if ($base !== '' && !has_forbidden_chars($base)) {
            return $base;
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'application/pdf' => 'pdf', 'application/msword' => 'doc'][$type] ?? 'docx';
        return "file.{$ext}";
    }

    /**
     * 写真（画像）を撮った日の数が $min 日以上の患者を、多い順に返す（院長 12/8）。
     * 同じ日に何枚撮っても1日。院のパソコンで保存した写真も、ネオボワールなど機器から届いた写真も数える（削除した写真は数えない）。
     * $months が 1 以上なら、今日から $months か月前の日以降に撮った日だけを数える
     */
    public static function patientsByPhotoDays(int $min, int $months = 0, int $limit = 500): array
    {
        $since = $months > 0 ? (new DateTimeImmutable(now_in_clinic()['date'] . 'T00:00:00+09:00'))->modify("-{$months} month")->format('Y-m-d') : '';
        $days = [];
        foreach (Db::i()->all('file') as $f) {
            if (($f['kind'] ?? '') !== 'image' || !empty($f['deleted']) || !empty($f['purged'])) {
                continue;
            }
            $d = (string) ($f['date'] ?? '');
            if (!is_date_string($d) || ($since !== '' && $d < $since)) {
                continue;
            }
            $days[(string) $f['patientId']][$d] = true;
        }
        $patients = self::patients();
        $out = [];
        foreach ($days as $pid => $set) {
            $p = $patients[$pid] ?? null;
            if (!$p || !empty($p['deleted']) || count($set) < $min) {
                continue;
            }
            $dates = array_keys($set);
            sort($dates);
            $out[] = ['patient' => $p, 'days' => count($dates), 'firstDate' => $dates[0], 'lastDate' => end($dates)];
        }
        usort($out, fn($a, $b) => $b['days'] <=> $a['days'] ?: strcmp($b['lastDate'], $a['lastDate']));
        return array_slice($out, 0, $limit);
    }

    public static function listFiles(string $patientId, ?string $date = null): array
    {
        $out = array_values(array_filter(
            Db::i()->where('file', 'k2', $patientId),
            fn($f) => $f['patientId'] === $patientId && empty($f['deleted']) && ($date === null || $f['date'] === $date),
        ));
        usort($out, fn($a, $b) => strcmp($a['createdAt'], $b['createdAt']));
        return $out;
    }

    public static function saveFile(string $patientId, array $input, ?array $by = null): array
    {
        $p = self::patient($patientId);
        if (!empty($p['deleted'])) {
            throw new StoreError('invalid', '削除された患者にはファイルを追加できません');
        }
        if (!is_date_string($input['date'])) {
            throw new StoreError('invalid', '日付が正しくありません');
        }
        if (!empty($input['reservationId'])) {
            $r = Db::i()->get('reservation', $input['reservationId']);
            if (!$r || $r['patientId'] !== $patientId) {
                throw new StoreError('invalid', '予約が見つかりません');
            }
        }
        $bytes = $input['bytes'];
        if ($bytes === '') {
            throw new StoreError('invalid', 'ファイルが空です');
        }
        if (strlen($bytes) > self::MAX_FILE_BYTES) {
            throw new StoreError('invalid', 'ファイルが大きすぎます（10MBまで）');
        }
        $type = self::sniffType($bytes);
        if (!$type || !isset(self::FILE_TYPES[$type])) {
            throw new StoreError('invalid', '追加できるのは写真（JPEG・PNG・WebP・HEIC）・PDF・Word のみです');
        }
        $id = 'f-' . base_convert((string) (int) floor(microtime(true) * 1000), 10, 36) . '-' . bin2hex(random_bytes(4));
        $meta = ['id' => $id, 'patientId' => $patientId, 'date' => $input['date']];
        if (!empty($input['reservationId'])) {
            $meta['reservationId'] = $input['reservationId'];
        }
        $meta += [
            'name' => self::cleanFileName($input['name'], $type),
            'type' => $type,
            'kind' => self::FILE_TYPES[$type],
            'size' => strlen($bytes),
            'createdAt' => now_iso(),
        ];
        if ($by) {
            $meta['createdBy'] = $by;
        }
        Db::i()->transaction(function () use ($id, $bytes, $meta) {
            Db::i()->putBlob($id, $bytes);
            Db::i()->put('file', $id, $meta);
        });
        self::storeThumb($id, $bytes, $type);
        if ($by) {
            Auth::audit($by, 'ファイルを追加', $patientId);
        }
        return $meta;
    }

    /** @return array{0: array, 1: string} */
    public static function getFile(string $id): array
    {
        $meta = Db::i()->get('file', $id);
        if (!$meta || !empty($meta['deleted'])) {
            throw new StoreError('not_found', 'ファイルが見つかりません');
        }
        $bytes = Db::i()->getBlob($id);
        if ($bytes === null) {
            throw new StoreError('not_found', 'ファイルが見つかりません');
        }
        return [$meta, $bytes];
    }

    /** 写真を受け取ったときに縮小版も作っておく（写真比較を初めて開くときに待たせないため）。作れない形式は何もしない */
    private static function storeThumb(string $id, string $bytes, string $type): void
    {
        if ((self::FILE_TYPES[$type] ?? null) !== 'image') {
            return;
        }
        $thumb = self::makeThumb($bytes, 480);
        if ($thumb !== null) {
            Db::i()->putBlob('thumb:' . $id, $thumb);
        }
    }

    /**
     * 削除してから90日たったファイルは、中身と縮小版を本当に消す（一覧の記録は「削除済み」として残す）。
     * 1日1回だけ、最初の通信のついでに行う
     */
    private static function purgeDeletedFiles(): void
    {
        $db = Db::i();
        $today = substr(now_iso(), 0, 10);
        if ($db->meta('filesPurgedOn') === $today) {
            return;
        }
        $db->setMeta('filesPurgedOn', $today);
        $limit = gmdate('Y-m-d\TH:i:s', time() - 90 * 86400);
        foreach ($db->all('file') as $id => $f) {
            if (empty($f['deleted']) || !empty($f['purged']) || ($f['deleted']['at'] ?? '9999') >= $limit) {
                continue;
            }
            $db->transaction(function () use ($db, $id, $f) {
                $db->deleteBlob((string) $id);
                $db->deleteBlob('thumb:' . $id);
                $db->put('file', (string) $id, [...$f, 'purged' => now_iso()]);
            });
        }
    }

    /**
     * 写真の縮小版（写真比較の下の帯など、一覧で軽く見せるため）。長い辺 480px の JPEG。
     * 一度作ったら暗号化して保存し、次からはそれを返す。縮小できない形式（HEIC など）は元のまま
     */
    public static function getFileThumb(string $id): array
    {
        [$meta, $bytes] = self::getFile($id);
        if ($meta['kind'] !== 'image') {
            return [$meta, $bytes];
        }
        $db = Db::i();
        $key = 'thumb:' . $id;
        $thumb = $db->getBlob($key);
        if ($thumb === null) {
            $thumb = self::makeThumb($bytes, 480);
            if ($thumb === null) {
                return [$meta, $bytes];
            }
            $db->putBlob($key, $thumb);
        }
        return [array_merge($meta, ['type' => 'image/jpeg']), $thumb];
    }

    private static function makeThumb(string $bytes, int $max): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, $max / max($w, $h));
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($tw, $th);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $w, $h);
        ob_start();
        imagejpeg($dst, null, 78);
        $out = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);
        return $out !== '' ? $out : null;
    }

    public static function deleteFile(string $id, ?array $by = null): array
    {
        $cur = Db::i()->get('file', $id);
        if (!$cur || !empty($cur['deleted'])) {
            throw new StoreError('not_found', 'ファイルが見つかりません');
        }
        $deleted = ['at' => now_iso()];
        if ($by) {
            $deleted['by'] = $by;
        }
        $next = [...$cur, 'deleted' => $deleted];
        Db::i()->put('file', $id, $next);
        if ($by) {
            Auth::audit($by, 'ファイルを削除', $cur['patientId']);
        }
        return $next;
    }

    // ---- 機器の連携（ネオボワールなど。院のパソコンに置いた取り込み係が写真を送ってくる） ----

    private const DEVICE_SOURCES = ['neovoir' => 'ネオボワール', 'google' => 'Google連携（問診票・同意書・料金表）', 'booking' => '自動予約（予約の入力・変更・取り消し）', 'linechat' => 'LINE チャット連携（Chrome 拡張）'];

    /** 連携の一覧と受け取りの状況（鍵そのものは返さない） */
    public static function deviceLinks(): array
    {
        self::init();
        $db = Db::i();
        $links = [];
        foreach ($db->all('deviceLink') as $l) {
            unset($l['tokenHash']);
            $links[] = $l;
        }
        usort($links, fn($a, $b) => strcmp($a['createdAt'], $b['createdAt']));
        $last = null;
        $devices = array_values(array_filter($links, fn($l) => $l['source'] === 'neovoir'));
        foreach ($devices as $l) {
            if (isset($l['lastUsedAt']) && ($last === null || $l['lastUsedAt'] > $last)) {
                $last = $l['lastUsedAt'];
            }
        }
        $out = ['links' => $links, 'inbox' => $db->count('photoInbox'), 'received' => array_sum(array_map(fn($l) => $l['received'], $devices))];
        if ($last !== null) {
            $out['lastReceivedAt'] = $last;
        }
        return $out;
    }

    /** 接続用の鍵を作る。鍵はこのときだけ返し、保存するのはハッシュだけ */
    public static function createDeviceLink(array $input, array $by): array
    {
        self::init();
        $source = $input['source'];
        if (!isset(self::DEVICE_SOURCES[$source])) {
            throw new StoreError('invalid', '連携できない機器です');
        }
        $name = self::checkText('名前', $input['name'] ?? '', 40, false) ?: self::DEVICE_SOURCES[$source];
        $token = ['neovoir' => 'nv_', 'google' => 'gi_', 'booking' => 'bk_', 'linechat' => 'lc_'][$source] . bin2hex(random_bytes(20));
        $id = new_id('dl');
        $link = ['id' => $id, 'source' => $source, 'name' => $name, 'createdAt' => now_iso(), 'createdBy' => $by, 'received' => 0];
        Db::i()->put('deviceLink', $id, [...$link, 'tokenHash' => hash('sha256', $token)]);
        Auth::audit($by, "機器の連携を追加：{$name}");
        return ['link' => $link, 'token' => $token];
    }

    public static function revokeDeviceLink(string $id, array $by): array
    {
        $db = Db::i();
        $l = $db->get('deviceLink', $id);
        if (!$l) {
            throw new StoreError('not_found', '連携が見つかりません');
        }
        $l['revoked'] = ['at' => now_iso(), 'by' => $by];
        $db->put('deviceLink', $id, $l);
        Auth::audit($by, "機器の連携を止める：{$l['name']}");
        unset($l['tokenHash']);
        return $l;
    }

    private const NEOVOIR_LIGHTS = ['NL', 'PL', 'SL', 'UV'];
    private const DEFAULT_DEVICE_OPTIONS = ['lights' => ['NL', 'SL'], 'maxSide' => 2000];

    /** 取り込み方（光源・縮小）を変える。取り込み係は次に起きたときから従う */
    public static function setDeviceOptions(string $id, array $options, array $by): array
    {
        $db = Db::i();
        $l = $db->get('deviceLink', $id);
        if (!$l) {
            throw new StoreError('not_found', '連携が見つかりません');
        }
        $lights = array_values(array_filter(self::NEOVOIR_LIGHTS, fn($x) => in_array($x, $options['lights'], true)));
        $l['options'] = ['lights' => $lights, 'maxSide' => $options['maxSide']];
        $db->put('deviceLink', $id, $l);
        $size = $options['maxSide'] ? "長い辺{$options['maxSide']}px に縮小" : '原寸';
        Auth::audit($by, "機器の取り込み方を変更：{$l['name']}（" . implode('・', $lights) . "、{$size}）");
        unset($l['tokenHash']);
        return $l;
    }

    public static function deviceOptionsOf(array $link): array
    {
        return $link['options'] ?? self::DEFAULT_DEVICE_OPTIONS;
    }

    /** 鍵から連携を探す（止めたもの・違う鍵は null） */
    /** 外部連携の受け取り口で使う「Google連携の鍵」。合えば最後に使った日時を残して true */
    public static function acceptIntegrationLink(string $token): bool
    {
        $l = self::deviceLinkByToken($token);
        if ($l === null || $l['source'] !== 'google') {
            return false;
        }
        $db = Db::i();
        $cur = $db->get('deviceLink', $l['id']);
        if (is_array($cur) && (!isset($cur['lastUsedAt']) || strcmp($cur['lastUsedAt'], gmdate('Y-m-d\TH:i', time() - 60)) < 0)) {
            $db->put('deviceLink', $l['id'], [...$cur, 'lastUsedAt' => now_iso()]);
        }
        return true;
    }

    /** 最後に使った日時を残す（1分に1回まで） */
    public static function touchDeviceLink(string $id): void
    {
        $db = Db::i();
        $cur = $db->get('deviceLink', $id);
        if (is_array($cur) && (!isset($cur['lastUsedAt']) || strcmp($cur['lastUsedAt'], gmdate('Y-m-d\TH:i', time() - 60)) < 0)) {
            $db->put('deviceLink', $id, [...$cur, 'lastUsedAt' => now_iso()]);
        }
    }

    public static function deviceLinkByToken(string $token): ?array
    {
        if (strlen($token) < 20) {
            return null;
        }
        $h = hash('sha256', $token);
        foreach (Db::i()->all('deviceLink') as $l) {
            if (hash_equals($l['tokenHash'], $h) && empty($l['revoked'])) {
                return $l;
            }
        }
        return null;
    }

    /** 名前で患者を探す（漢字・フリガナ・ローマ字のどれかが空白を除いて同じで、ちょうど1人のときだけ） */
    /** 番号の比べ方：数字だけにして先頭の0を落とす（「00123」と「123」を同じに） */
    private static function refKey(?string $v): string
    {
        $d = preg_replace('/\D/u', '', mb_convert_kana((string) $v, 'n', 'UTF-8'));
        return ltrim((string) $d, '0');
    }

    /**
     * 名前で探す。名前が1人に決まればその人。同姓同名などで決まらないときは、
     * 「氏名（またはフリガナ）」と「顧客番号＝カルテ番号／M3番号」の2つが合う人が1人だけならその人にする
     */
    private static function matchByName(string $name, string $ref = ''): array
    {
        $key = search_key($name);
        if ($key === '') {
            return ['id' => null, 'reason' => 'not_found'];
        }
        $hits = [];
        foreach (self::patients() as $p) {
            if (!empty($p['deleted'])) {
                continue;
            }
            foreach ([$p['name'], $p['kana'] ?? '', $p['nameAlt'] ?? ''] as $x) {
                if ($x !== '' && search_key($x) === $key) {
                    $hits[] = $p['id'];
                    break;
                }
            }
        }
        if (!$hits) {
            // 同じ字で見つからなければ、旧字体・異体字をそろえて探し直す（川瀨／川瀬、冨沢／富沢 など）
            $fold = fold_name_variants($key);
            foreach (self::patients() as $p) {
                if (empty($p['deleted']) && array_filter([$p['name'], $p['kana'] ?? '', $p['nameAlt'] ?? ''], fn($x) => $x !== '' && fold_name_variants(search_key($x)) === $fold)) {
                    $hits[] = $p['id'];
                }
            }
        }
        if (count($hits) === 1) {
            return ['id' => $hits[0], 'reason' => null];
        }
        $r = self::refKey($ref);
        if ($r !== '' && count($hits) > 1) {
            $all = self::patients();
            $both = array_values(array_filter($hits, fn($id) => self::refKey($all[$id]['chartNo'] ?? '') === $r || self::refKey($all[$id]['m3ChartNo'] ?? '') === $r));
            if (count($both) === 1) {
                return ['id' => $both[0], 'reason' => null];
            }
        }
        return ['id' => null, 'reason' => $hits ? 'ambiguous' : 'not_found'];
    }

    /**
     * 機器の顧客番号（ネオボワールの番号など）で覚えた患者を先に使い、なければ名前で探す。
     * 一度結びついた番号は覚えておくので、次からは同姓同名でも取り違えない
     */
    private static function matchPhoto(string $source, string $ref, string $name): array
    {
        if ($ref !== '') {
            $m = Db::i()->get('deviceRef', "{$source}:{$ref}");
            $p = $m ? (self::patients()[$m['patientId']] ?? null) : null;
            if ($p && empty($p['deleted'])) {
                return ['id' => $p['id'], 'reason' => null];
            }
        }
        return self::matchByName($name, $ref);
    }

    private static function rememberRef(string $source, string $ref, string $patientId): void
    {
        if ($ref !== '') {
            Db::i()->put('deviceRef', "{$source}:{$ref}", ['patientId' => $patientId, 'at' => now_iso()]);
        }
    }

    /**
     * 機器から写真を受け取る。同じ写真（中身が同じ）は2回目以降は受け取らない。
     * 名前で患者が1人に決まればその患者の写真（撮った日の記録）に、決まらなければ「照合待ち」に置く
     */
    public static function receiveDevicePhoto(array $link, array $input): array
    {
        self::init();
        $bytes = $input['bytes'];
        if ($bytes === '') {
            throw new StoreError('invalid', 'ファイルが空です');
        }
        if (strlen($bytes) > self::MAX_FILE_BYTES) {
            throw new StoreError('invalid', 'ファイルが大きすぎます（10MBまで）');
        }
        $type = self::sniffType($bytes);
        if (!$type || (self::FILE_TYPES[$type] ?? null) !== 'image') {
            throw new StoreError('invalid', '受信できるのは写真（JPEG・PNG・WebP・HEIC）のみです');
        }
        $db = Db::i();
        $id = 'nv-' . substr(hash('sha256', $bytes), 0, 24);
        if ($db->get('file', $id) !== null || $db->get('photoInbox', $id) !== null) {
            return ['status' => 'duplicate', 'id' => $id];
        }
        $patientName = self::checkText('患者名', $input['patientName'] ?? '', 60, false);
        $takenAt = isset($input['takenAt']) && is_iso_datetime($input['takenAt']) ? normalize_iso($input['takenAt']) : null;
        $date = clinic_date_of($takenAt ?? now_iso());
        $fileName = self::cleanFileName($input['fileName'] ?? '', $type);
        $ref = is_string($input['ref'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $input['ref']) ? $input['ref'] : '';
        $match = self::matchPhoto($link['source'], $ref, $patientName);
        $by = ['id' => 'device:' . $link['id'], 'name' => $link['name']];
        $out = $db->transaction(function () use ($db, $id, $bytes, $type, $date, $fileName, $patientName, $takenAt, $match, $link, $by, $ref) {
            $db->putBlob($id, $bytes);
            self::storeThumb($id, $bytes, $type);
            $base = ['id' => $id];
            if ($match['id'] !== null) {
                $meta = $base + ['patientId' => $match['id'], 'date' => $date, 'name' => $fileName, 'type' => $type, 'kind' => 'image', 'size' => strlen($bytes), 'createdAt' => now_iso(), 'createdBy' => $by, 'source' => $link['source']];
                $db->put('file', $id, $meta);
                self::rememberRef($link['source'], $ref, $match['id']);
            } else {
                $item = $base + ['source' => $link['source'], 'patientName' => $patientName];
                if ($ref !== '') {
                    $item['ref'] = $ref;
                }
                $item['date'] = $date;
                if ($takenAt !== null) {
                    $item['takenAt'] = $takenAt;
                }
                $item += ['name' => $fileName, 'type' => $type, 'size' => strlen($bytes), 'receivedAt' => now_iso(), 'reason' => $match['reason']];
                $db->put('photoInbox', $id, $item);
            }
            $cur = $db->get('deviceLink', $link['id']);
            $db->put('deviceLink', $link['id'], [...$cur, 'lastUsedAt' => now_iso(), 'received' => $cur['received'] + 1]);
            return $match['id'] !== null ? ['status' => 'saved', 'id' => $id, 'matched' => true] : ['status' => 'inbox', 'id' => $id, 'matched' => false];
        });
        return $out;
    }

    /** 照合待ちの写真（新しい順） */
    public static function listPhotoInbox(): array
    {
        $items = array_values(Db::i()->all('photoInbox'));
        usort($items, fn($a, $b) => strcmp($b['receivedAt'], $a['receivedAt']) ?: strcmp($a['id'], $b['id']));
        return $items;
    }

    public static function photoInboxContent(string $id): array
    {
        $item = Db::i()->get('photoInbox', $id);
        $bytes = $item ? Db::i()->getBlob($id) : null;
        if (!$item || $bytes === null) {
            throw new StoreError('not_found', '写真が見つかりません');
        }
        return [$item, $bytes];
    }

    /** 照合待ちの写真を患者に結びつける（撮った日の記録に入る） */
    public static function assignPhotoInbox(string $id, string $patientId, array $by): array
    {
        $db = Db::i();
        $item = $db->get('photoInbox', $id);
        if (!$item) {
            throw new StoreError('not_found', '写真が見つかりません');
        }
        $p = self::patient($patientId);
        if (!empty($p['deleted'])) {
            throw new StoreError('invalid', '削除された患者には紐付けできません');
        }
        $meta = self::inboxToFile($item, $patientId, $by);
        $db->transaction(function () use ($db, $id, $meta, $item, $patientId) {
            $db->put('file', $id, $meta);
            $db->delete('photoInbox', $id);
            self::rememberRef($item['source'], $item['ref'] ?? '', $patientId);
        });
        Auth::audit($by, '機器の写真を患者に結びつけ', $patientId);
        return $meta;
    }

    private static function inboxToFile(array $item, string $patientId, array $by): array
    {
        return ['id' => $item['id'], 'patientId' => $patientId, 'date' => $item['date'], 'name' => $item['name'], 'type' => $item['type'], 'kind' => 'image', 'size' => $item['size'], 'createdAt' => now_iso(), 'createdBy' => $by, 'source' => $item['source']];
    }

    public static function deletePhotoInbox(string $id, array $by): void
    {
        $db = Db::i();
        if (!$db->get('photoInbox', $id)) {
            throw new StoreError('not_found', '写真が見つかりません');
        }
        $db->transaction(function () use ($db, $id) {
            $db->delete('photoInbox', $id);
            $db->deleteBlob($id);
        });
        Auth::audit($by, '照合待ちの写真を削除');
    }

    /** 照合待ちの写真を、今の患者でもう一度名前照合する（Airリザーブからの移行のあとなど） */
    public static function rematchPhotoInbox(array $by): array
    {
        self::init();
        $db = Db::i();
        $matched = 0;
        foreach (self::listPhotoInbox() as $item) {
            $m = self::matchPhoto($item['source'], $item['ref'] ?? '', $item['patientName']);
            if ($m['id'] === null) {
                if (($item['reason'] ?? null) !== $m['reason']) {
                    $db->put('photoInbox', $item['id'], [...$item, 'reason' => $m['reason']]);
                }
                continue;
            }
            $meta = self::inboxToFile($item, $m['id'], ['id' => 'system', 'name' => '名前照合']);
            $db->transaction(function () use ($db, $item, $meta, $m) {
                $db->put('file', $item['id'], $meta);
                $db->delete('photoInbox', $item['id']);
                self::rememberRef($item['source'], $item['ref'] ?? '', $m['id']);
            });
            $matched++;
        }
        if ($matched > 0) {
            Auth::audit($by, "照合待ちの写真{$matched}枚を名前照合で患者に結びつけ");
        }
        return ['matched' => $matched, 'remaining' => $db->count('photoInbox')];
    }

// ---- 要確認の患者（自動予約などで新しく登録し、似た患者がほかにいる人） ----

    /** 「要確認」の印が付いた患者のうち、似た患者がほかにいる人 */
    public static function reviewPatients(): array
    {
        self::init();
        $out = [];
        foreach (self::patients() as $p) {
            if (!empty($p['needsReview']) && empty($p['deleted'])) {
                $similar = self::similarPatients($p);
                // 似た名前の患者がいなくなった（統合した・ただの初診だった）人は出さない
                if ($similar) {
                    $out[] = ['id' => $p['id'], 'name' => $p['name'], 'kana' => $p['kana'] ?? '', 'similar' => array_slice($similar, 0, 3)];
                }
            }
        }
        return $out;
    }

    /** @var array<string, array<string, true>>|null 名前・フリガナの索引（1回の処理の中で使い回す） */
    private static ?array $similarIndex = null;

    /**
     * 名前かフリガナ（別名も）が同じ・旧字体などをそろえて同じになる、ほかの患者（同じ人の二重登録の候補）。
     * 生年月日が両方あって違う人は別人として外す
     */
    private static function similarPatients(array $p): array
    {
        $key = fn($x) => ($x = (string) $x) === '' ? '' : fold_name_variants(search_key($x));
        if (self::$similarIndex === null) {
            self::$similarIndex = [];
            foreach (self::patients() as $q) {
                if (!empty($q['deleted'])) {
                    continue;
                }
                foreach ([$q['name'], $q['kana'] ?? '', $q['nameAlt'] ?? ''] as $x) {
                    if (($k = $key($x)) !== '') {
                        self::$similarIndex[$k][$q['id']] = true;
                    }
                }
            }
        }
        $ids = [];
        foreach ([$p['name'], $p['kana'] ?? '', $p['nameAlt'] ?? ''] as $x) {
            if (($k = $key($x)) !== '') {
                $ids += self::$similarIndex[$k] ?? [];
            }
        }
        unset($ids[$p['id']]);
        $out = [];
        foreach (array_keys($ids) as $id) {
            $q = self::patients()[$id] ?? null;
            if (!$q || !empty($q['deleted']) || (!empty($p['birthDate']) && !empty($q['birthDate']) && $p['birthDate'] !== $q['birthDate'])) {
                continue;
            }
            $out[] = array_filter(['id' => $q['id'], 'name' => $q['name'], 'kana' => $q['kana'] ?? '', 'chartNo' => $q['chartNo'] ?? ''], fn($v) => $v !== '');
        }
        return $out;
    }

    /** 「要確認」のうち、似た名前の患者がいない人（ただの初診）の印をまとめて外す。$dryRun なら数えるだけ */
    public static function recheckReviewPatients(?array $by = null, bool $dryRun = false): array
    {
        self::init();
        self::$similarIndex = null;
        $flagged = array_filter(self::patients(), fn($p) => !empty($p['needsReview']) && empty($p['deleted']));
        $clear = array_filter($flagged, fn($p) => !self::similarPatients($p));
        if (!$dryRun) {
            Db::i()->transaction(function () use ($clear, $by) {
                foreach ($clear as $p) {
                    self::clearPatientReview($p['id'], $by);
                }
            });
        }
        return ['flagged' => count($flagged), 'cleared' => count($clear), 'remaining' => count($flagged) - count($clear)];
    }

    /** 「要確認」の印を外す（スタッフが確かめた・統合した） */
    public static function clearPatientReview(string $id, ?array $by = null): array
    {
        $cur = self::patient($id);
        if (empty($cur['needsReview'])) {
            return $cur;
        }
        $now = now_iso();
        $next = [...$cur, 'version' => $cur['version'] + 1, 'updatedAt' => $now];
        unset($next['needsReview']);
        self::putPatient($next);
        self::recordChange($id, ['要確認の印を外す'], $now, $by);
        return $next;
    }

    // ---- 指定した患者の予約を過去・未来とも完全に消す（スタッフ予定などを誤って予約として移したときの片付け） ----

    public static function countPatientReservations(string $patientId): array
    {
        self::init();
        self::patient($patientId);
        return ['patientId' => $patientId, 'count' => count(self::reservationsOf($patientId))];
    }

    public static function deletePatientReservations(string $patientId, array $by): array
    {
        self::init();
        $p = self::patient($patientId);
        $db = Db::i();
        $deleted = $db->transaction(function () use ($db, $patientId) {
            $n = 0;
            foreach (self::reservationsOf($patientId) as $r) {
                $db->delete('reservation', $r['id']);
                $n++;
            }
            return $n;
        });
        Auth::audit($by, "{$p['name']} の予約{$deleted}件を完全に削除");
        return ['patientId' => $patientId, 'deleted' => $deleted];
    }

    // ---- 患者 ----

    public static function getPatient(string $id): ?array
    {
        return self::patients()[$id] ?? null;
    }

    private static function patient(string $id): array
    {
        $p = self::patients()[$id] ?? null;
        if (!$p) {
            throw new StoreError('not_found', '患者が見つかりません');
        }
        return $p;
    }

    public static function createPatient(array $input, ?array $by = null): array
    {
        // 診察券番号は自動では振らない（入れなければ空欄のまま）
        $chartNoGiven = js_trim($input['chartNo'] ?? '') !== '';
        $in = ['kana' => '', ...$input];
        if (!$chartNoGiven) {
            unset($in['chartNo']);
        }
        $fields = self::patientFields($in, null);
        $now = now_iso();
        $p = drop_null([
            'id' => new_id('p-new'),
            'chartNo' => $fields['chartNo'] ?? '',
            'name' => $fields['name'],
            'kana' => $fields['kana'] ?? '',
            ...$fields,
            'version' => 1,
            'updatedAt' => $now,
        ]);
        self::putPatient($p);
        Db::i()->put('patientHistory', $p['id'], [array_filter(['at' => $now, 'fields' => ['新規登録'], 'by' => $by], fn($v) => $v !== null)]);
        if ($by) {
            Auth::audit($by, '患者を登録', $p['id']);
        }
        // 先に届いていた問診票（初診の方は登録より前に書く）を、この患者に結びつける
        if (self::relinkUnmatchedQuestionnaires($p['id'], $by)['linked'] > 0) {
            return self::patient($p['id']);
        }
        return $p;
    }

    public static function updatePatient(string $id, array $input, ?array $by = null): array
    {
        $cur = self::patient($id);
        if (!empty($cur['deleted'])) {
            throw new StoreError('invalid', '削除された患者は編集できません。先に復元してください');
        }
        if ($cur['version'] !== $input['version']) {
            throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
        }
        unset($input['version']);
        $fields = self::patientFields($input, $id);
        $changed = [];
        foreach ($fields as $k => $v) {
            if (($cur[$k] ?? '') !== ($v ?? '')) {
                $changed[] = $k;
            }
        }
        if (!$changed) {
            return $cur;
        }
        $now = now_iso();
        $next = drop_null([...$cur, ...$fields, 'version' => $cur['version'] + 1, 'updatedAt' => $now]);
        self::putPatient($next);
        self::recordChange($id, array_map(fn($k) => self::FIELD_LABEL[$k] ?? $k, $changed), $now, $by);
        // 氏名・フリガナ・生年月日・電話が変わったら、未確認の問診票がこの患者に合うようになったかを見る
        if (array_intersect($changed, ['name', 'kana', 'nameAlt', 'birthDate', 'phone']) && self::relinkUnmatchedQuestionnaires($id, $by)['linked'] > 0) {
            return self::patient($id);
        }
        return $next;
    }

    /**
     * 予約の申請（申請IDの欄・メモ）で見つかった LINE を、スタッフの確認のうえで患者に紐付ける。
     * 申請の名前・生年月日などが患者と合っているときだけ（requestLine が ok）。以後は電話・窓口の予約にも LINE で送れる
     */
    public static function linkPatientLineFromReservation(string $reservationId, ?array $by = null): array
    {
        $r = self::reservation($reservationId);
        $cur = self::patient($r['patientId']);
        [$uid] = self::reservationLine($r, $cur);
        if ($uid === null) {
            throw new StoreError('invalid', 'この予約の申請から、患者と合う LINE が見つかりません');
        }
        if (!empty($cur['lineUserId'])) {
            if ($cur['lineUserId'] === $uid) {
                return $cur;
            }
            throw new StoreError('invalid', 'この患者には別の LINE が紐付いています。先に患者画面で紐付けを解除してください');
        }
        $now = now_iso();
        $next = [...$cur, 'lineUserId' => $uid, 'version' => $cur['version'] + 1, 'updatedAt' => $now];
        self::putPatient($next);
        self::recordChange($cur['id'], ['LINE紐付け（予約申請から）'], $now, $by);
        return $next;
    }

    /**
     * 予約申請IDから一度 LINE が特定できた患者は、患者そのものに LINE を紐付ける（院長の決定）。
     * 継続治療の方は次回の予約を受付で取り、申請IDのない予約になるため、紐付けておかないとリマインドが届かない。
     * 申請の氏名・生年月日が患者と合うときだけ（requestLine と同じ確かめ）。別の LINE が紐付いている患者には触れない
     */
    public static function autoLinkLines(?array $by = null): array
    {
        self::init();
        $linked = 0;
        foreach (Db::i()->all('reservation') as $r) {
            if (self::linkLineFromReservation($r, $by)) {
                $linked++;
            }
        }
        return ['linked' => $linked + self::linkLinesFromIntakes($by)];
    }

    /**
     * 予約に申請IDが付いていなくても、LINE の予約申請の記録と患者が合えば紐付ける（院長 12/10：スタッフが申請を見ながら手で入れた予約・Air のころの予約の取りこぼし）。
     * 合うとは、生年月日が同じで、氏名・カナ・電話のどれかが同じ（requestLine と同じ確かめ）。合う LINE が1つに決まるときだけ。
     * 未来の予約がある患者だけでなく、紐付けのない患者すべてが対象
     */
    public static function linkLinesFromIntakes(?array $by = null): int
    {
        self::init();
        $key = fn($x) => search_key(fold_name_variants((string) $x));
        $byBirth = [];
        foreach (Intake::all() as $rec) {
            $uid = (string) ($rec['source']['userId'] ?? '');
            $f = is_array($rec['intake'] ?? null) ? $rec['intake'] : [];
            $birth = (string) ($f['birthDate'] ?? '');
            if (!preg_match('/^U[0-9a-f]{32}$/', $uid) || !is_date_string($birth)) {
                continue;
            }
            $byBirth[$birth][] = ['uid' => $uid, 'name' => $key($f['name'] ?? ''), 'kana' => $key($f['kana'] ?? ''), 'phone' => digits_only((string) ($f['phone'] ?? ''))];
        }
        $linked = 0;
        $now = now_iso();
        foreach (self::patients() as $p) {
            if (!empty($p['deleted']) || !empty($p['lineUserId']) || empty($p['birthDate']) || !isset($byBirth[$p['birthDate']])) {
                continue;
            }
            $name = $key($p['name'] ?? '');
            $kana = $key($p['kana'] ?? '');
            $phone = digits_only((string) ($p['phone'] ?? ''));
            $uids = [];
            foreach ($byBirth[$p['birthDate']] as $c) {
                if (($c['name'] !== '' && $c['name'] === $name) || ($c['kana'] !== '' && $c['kana'] === $kana) || ($c['phone'] !== '' && $c['phone'] === $phone)) {
                    $uids[$c['uid']] = true;
                }
            }
            if (count($uids) !== 1) {
                continue;
            }
            try {
                self::putPatient([...$p, 'lineUserId' => array_key_first($uids), 'version' => $p['version'] + 1, 'updatedAt' => $now]);
                self::recordChange((string) $p['id'], ['LINE紐付け（LINE の予約申請の記録から自動）'], $now, $by ?? ['id' => 'system', 'name' => '予約申請からLINEを紐付け']);
                $linked++;
            } catch (Throwable $e) {
                // 1人がだめでもほかは続ける（次の回で拾い直す）
            }
        }
        return $linked;
    }

    /**
     * この LINE が紐付いた患者の、予約ページで入力済みにする項目（院長 12/11：氏名などを入れ直さずに済むように）。
     * 本人の LINE（ID トークンで確かめた ID）にだけ返す。家族で1つの LINE なら全員分
     */
    public static function profilesOfLine(string $uid): array
    {
        self::init();
        $out = [];
        foreach (self::patientsOfLine($uid) as $id) {
            $p = self::patient($id);
            $out[] = ['name' => (string) ($p['name'] ?? ''), 'kana' => (string) ($p['kana'] ?? ''), 'birthDate' => (string) ($p['birthDate'] ?? ''),
                'phone' => (string) ($p['phone'] ?? ''), 'email' => (string) ($p['email'] ?? ''), 'patientSex' => in_array($p['sex'] ?? '', ['female', 'male'], true) ? $p['sex'] : ''];
        }
        return $out;
    }

    /** この LINE が紐付いた患者（削除を除く）の id */
    public static function patientsOfLine(string $uid): array
    {
        self::init();
        $out = [];
        foreach (self::patients() as $p) {
            if (empty($p['deleted']) && ($p['lineUserId'] ?? '') === $uid && $uid !== '') {
                $out[] = (string) $p['id'];
            }
        }
        return $out;
    }

    /**
     * 本人が LINE で開いた画面（予約の確認・問診票）で、カナ・生年月日・電話番号を入れて自分の患者情報に LINE を紐付ける（院長 12/10：
     * 院内での直予約の方は申請の記録がなく、自動では紐付かないため）。3つとも合う患者が1人に決まるときだけ。
     * ほかの LINE が紐付いている患者には触れない。回数制限あり（同じ LINE・全体）
     * 戻り値：['ok' => true, 'name' => 氏名] か ['ok' => false, 'error' => 'notfound' | 'other_line']
     */
    /**
     * 本人が LINE の画面でカナ・生年月日・電話番号・診察券番号を入れて、LINE を自分の患者情報に紐付ける。
     * 診察券番号は、デジカルの患者番号（診察券に印字されている番号）と照らす。デジカルの番号がない方だけ院の番号で（先頭の0は見ない。院長 12/17：家族の予約を探すときの確かめを1段階強く）
     */
    /** その患者に、今日より前の（取り消していない）予約があるか＝来院したことがあるか */
    private static function hasVisited(string $patientId): bool
    {
        $today = now_in_clinic()['date'];
        foreach (Db::i()->where('reservation', 'k2', $patientId) as $r) {
            if (!self::inactive($r) && clinic_date_of((string) $r['startAt']) < $today) {
                return true;
            }
        }
        return false;
    }

    public static function linkLineBySelf(string $uid, string $kana, string $birthDate, string $phone, string $cardNo = '', ?int $nowMs = null): array
    {
        self::init();
        $nowMs ??= (int) floor(microtime(true) * 1000);
        if (!preg_match('/^U[0-9a-f]{32}$/', $uid)) {
            throw new StoreError('forbidden', 'LINE で開いてください');
        }
        $k = search_key(fold_name_variants(normalize_width($kana)));
        $birth = normalize_width(trim($birthDate));
        $tel = digits_only(normalize_width($phone));
        $card = self::refKey($cardNo);
        if ($k === '' || !is_date_string($birth) || strlen($tel) < 10) {
            throw new StoreError('invalid', 'カナ・生年月日・電話番号をご入力ください');
        }
        $ok = rate_take([
            ['lineSelfLink', hash('sha256', 'link:' . $uid), [[3_600_000, 5], [86_400_000, 10]]],
            ['lineSelfLink', '*', [[3_600_000, 200]]],
        ], $nowMs);
        if (!$ok) {
            throw new StoreError('locked', '入力が続いたため、しばらく確かめられません。お手数ですが、LINE のトークでご連絡ください');
        }
        $hits = [];
        foreach (self::patients() as $p) {
            if (empty($p['deleted']) && ($p['birthDate'] ?? '') === $birth && digits_only((string) ($p['phone'] ?? '')) === $tel
                && search_key(fold_name_variants((string) ($p['kana'] ?? ''))) === $k) {
                $hits[] = $p;
            }
        }
        if (count($hits) !== 1) {
            return ['ok' => false, 'error' => 'notfound'];
        }
        $p = $hits[0];
        // 診察券に印字されているのはデジカルの患者番号（院長 12/17）。デジカルの番号がない方だけ院の番号で
        $m3 = self::refKey($p['m3ChartNo'] ?? '');
        $cards = array_values(array_filter([$m3 !== '' ? $m3 : self::refKey($p['chartNo'] ?? '')]));
        // まだ一度もご来院のない方（初めての方）は診察券番号がわからないので、カナ・生年月日・電話番号だけでよい（院長 12/27）。
        // ご来院のある方は診察券番号も必要（入れた番号が合わなければ断る）
        if (self::hasVisited((string) $p['id'])) {
            if ($cards === []) {
                return ['ok' => false, 'error' => 'nocard'];
            }
            if ($card === '') {
                return ['ok' => false, 'error' => 'needcard'];
            }
        }
        if ($card !== '' && $cards !== [] && !in_array($card, $cards, true)) {
            return ['ok' => false, 'error' => 'notfound'];
        }
        if (!empty($p['lineUserId'])) {
            return $p['lineUserId'] === $uid ? ['ok' => true, 'name' => (string) $p['name']] : ['ok' => false, 'error' => 'other_line'];
        }
        $now = now_iso();
        self::putPatient([...$p, 'lineUserId' => $uid, 'version' => $p['version'] + 1, 'updatedAt' => $now]);
        self::recordChange((string) $p['id'], ['LINE紐付け（本人が LINE の画面でカナ・生年月日・電話番号・診察券番号を入力）'], $now, ['id' => 'line-self', 'name' => '本人（LINE の画面）']);
        return ['ok' => true, 'name' => (string) $p['name']];
    }

    /**
     * 患者に手動で連携する LINE の候補：公式アカウントの友だち（表示名。tools/line-followers.php で全員を入れる）と、
     * 予約申請をした LINE（申請の氏名）。新しいやりとり順。$query で表示名・申請の氏名・患者が送った文を絞る
     */
    public static function lineCandidates(string $query = '', int $limit = 50): array
    {
        self::init();
        $byUid = [];
        foreach (Db::i()->all('lineContact') as $c) {
            if (is_array($c) && !empty($c['userId'])) {
                $byUid[$c['userId']] = ['userId' => $c['userId'], 'displayName' => $c['displayName'] ?? '', 'lastAt' => $c['lastAt'] ?? '', 'names' => [], 'chatName' => (string) ($c['chatName'] ?? ''), 'texts' => array_column((array) ($c['texts'] ?? []), 'text')];
            }
        }
        foreach (Intake::all() as $rec) {
            $uid = (string) ($rec['source']['userId'] ?? '');
            if (!preg_match('/^U[0-9a-f]{32}$/', $uid)) {
                continue;
            }
            $at = (string) ($rec['receivedAt'] ?? $rec['createdAt'] ?? $rec['submittedAt'] ?? '');
            $byUid[$uid] ??= ['userId' => $uid, 'displayName' => '', 'lastAt' => '', 'names' => [], 'chatName' => '', 'texts' => []];
            $n = trim((string) ($rec['intake']['name'] ?? ''));
            if ($n !== '' && !in_array($n, $byUid[$uid]['names'], true)) {
                $byUid[$uid]['names'][] = $n;
            }
            if (strcmp($at, $byUid[$uid]['lastAt']) > 0) {
                $byUid[$uid]['lastAt'] = $at;
            }
        }
        $linked = [];
        foreach (self::patients() as $p) {
            if (!empty($p['lineUserId']) && empty($p['deleted'])) {
                $linked[$p['lineUserId']][] = ['id' => $p['id'], 'name' => $p['name']];
            }
        }
        // 管理画面のチャットの URL を貼ったら、そのチャットの人（拡張機能が見たチャットから）。連携するとチャットも覚える
        if (preg_match('#/chat/(U[0-9a-f]{32})#i', $query, $m)) {
            $out = [];
            foreach (LineLink::candidatesForChat($m[1]) as $uid) {
                $c = $byUid[$uid] ?? ['userId' => $uid, 'displayName' => '', 'lastAt' => '', 'names' => [], 'chatName' => '', 'texts' => []];
                unset($c['texts']);
                $out[] = [...$c, 'chatId' => $m[1], 'patients' => $linked[$uid] ?? []];
            }
            return $out;
        }
        $q = search_key($query);
        $out = [];
        foreach ($byUid as $uid => $c) {
            $texts = $c['texts'];
            unset($c['texts']);
            if ($q !== '') {
                if (!str_contains(search_key($c['displayName'] . ' ' . $c['chatName'] . ' ' . implode(' ', $c['names'])), $q)) {
                    // 表示名・申請の氏名で見つからなければ、患者が送った文から探し、合った文だけを見せる
                    $hit = array_values(array_filter($texts, fn($t) => str_contains(search_key((string) $t), $q)));
                    if (!$hit) {
                        continue;
                    }
                    $c['matchedText'] = mb_substr((string) end($hit), 0, 80);
                }
            }
            $out[] = [...$c, 'patients' => $linked[$uid] ?? []];
        }
        usort($out, fn($a, $b) => strcmp((string) $b['lastAt'], (string) $a['lastAt']));
        return array_slice($out, 0, $limit);
    }

    /** 患者に LINE を手動で連携する（スタッフが表示名・申請の氏名で確かめて選ぶ）。家族で同じ LINE を使うこともあるので、ほかの患者に紐付いていても連携できる */
    /** 予約詳細の「LINEで連絡」：患者の LINE のチャットを開く先 */
    public static function patientLineChat(string $id): array
    {
        $p = self::patient($id);
        if (empty($p['lineUserId'])) {
            throw new StoreError('invalid', 'この患者は LINE と連携していません');
        }
        return LineLink::chatInfo((string) $p['lineUserId']);
    }

    /** スタッフが選んだ LINE を患者に連携する。$chatId（管理画面のチャットの URL から）があれば、チャットの開き先も同時に覚える */
    public static function linkPatientLine(string $id, string $uid, int $version, ?array $by = null, string $chatId = ''): array
    {
        $cur = self::patient($id);
        if ($cur['version'] !== $version) {
            throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
        }
        if (!preg_match('/^U[0-9a-f]{32}$/', $uid)) {
            throw new StoreError('invalid', 'LINE の指定が正しくありません');
        }
        if (!empty($cur['lineUserId']) && $cur['lineUserId'] !== $uid) {
            throw new StoreError('invalid', 'この患者には別の LINE が紐付いています。先に紐付けを解除してください');
        }
        $now = now_iso();
        $next = [...$cur, 'lineUserId' => $uid, 'version' => $cur['version'] + 1, 'updatedAt' => $now];
        self::putPatient($next);
        self::recordChange($id, ['LINE紐付け（スタッフが選択）'], $now, $by);
        if (preg_match('/^U[0-9a-f]{32}$/i', $chatId)) {
            LineLink::bindChat($uid, $chatId);
        } else {
            LineLink::bindSeenChat($uid);
        }
        return $next;
    }

    /** LINEの紐付けを解除する（誤った紐付けの訂正・本人の希望） */
    public static function unlinkPatientLine(string $id, int $version, ?array $by = null): array
    {
        $cur = self::patient($id);
        if ($cur['version'] !== $version) {
            throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
        }
        if (empty($cur['lineUserId'])) {
            return $cur;
        }
        $now = now_iso();
        $next = [...$cur, 'version' => $cur['version'] + 1, 'updatedAt' => $now];
        unset($next['lineUserId']);
        self::putPatient($next);
        self::recordChange($id, ['LINE紐付けの解除'], $now, $by);
        return $next;
    }

    /** 患者の変更履歴に残す。$auditAction を渡すと、操作ログにはその文言を使う（患者情報を残さないため） */
    private static function recordChange(string $id, array $fields, string $at, ?array $by = null, ?string $auditAction = null): void
    {
        $list = Db::i()->get('patientHistory', $id) ?? [];
        $entry = ['at' => $at, 'fields' => $fields];
        if ($by) {
            $entry['by'] = $by;
            Auth::audit($by, $auditAction ?? '患者情報を変更（' . implode('・', $fields) . '）', $id);
        }
        array_unshift($list, $entry);
        Db::i()->put('patientHistory', $id, array_slice($list, 0, 100));
    }

    private static function reservationSummary(array $r): array
    {
        $out = [
            'id' => $r['id'],
            'startAt' => $r['startAt'],
            'endAt' => $r['endAt'],
            'status' => $r['status'],
            'menuNames' => array_map(fn($mid) => self::menus()[$mid]['name'] ?? '', $r['menuIds']),
            'laneName' => self::lanes()[$r['laneId']]['name'] ?? '',
            'laneId' => $r['laneId'],
            'version' => $r['version'],
            'menuIds' => $r['menuIds'],
            'stageLabel' => self::stageLabelOf($r),
        ];
        if (!empty($r['memo'])) {
            $out['memo'] = $r['memo'];
        }
        if (!empty($r['requestId'])) {
            $out['requestId'] = $r['requestId'];
        }
        foreach (['cancelReason', 'cancelledAt'] as $k) {
            if (!empty($r[$k])) {
                $out[$k] = $r[$k];
            }
        }
        if (!empty($r['cancelledBy']['name'])) {
            $out['cancelledBy'] = $r['cancelledBy']['name'];
        }
        return $out;
    }

    public static function getPatientDetail(string $id): array
    {
        $patient = self::patient($id);
        $today = now_in_clinic()['date'];
        $mine = self::byStart(self::reservationsOf($id));

        $rows = [];
        foreach ($mine as $r) {
            $date = clinic_date_of($r['startAt']);
            if ($date <= $today) {
                $rows[$date] ??= ['date' => $date, 'reservations' => [], 'note' => '', 'skincare' => [], 'files' => [], 'noteVersion' => 0];
                $rows[$date]['reservations'][] = self::reservationSummary($r);
            }
        }
        foreach (self::notesOf($id) as $n) {
            $d = $n['date'];
            $rows[$d] ??= ['date' => $d, 'reservations' => [], 'note' => '', 'skincare' => [], 'files' => [], 'noteVersion' => 0];
            $rows[$d]['note'] = $n['note'];
            $rows[$d]['skincare'] = $n['skincare'];
            $rows[$d]['noteVersion'] = $n['version'];
            $rows[$d]['noteUpdatedAt'] = $n['updatedAt'];
            if (!empty($n['updatedBy'])) {
                $rows[$d]['noteUpdatedBy'] = $n['updatedBy'];
            }
        }
        foreach (self::listFiles($id) as $f) {
            if ($f['date'] <= $today) {
                $rows[$f['date']] ??= ['date' => $f['date'], 'reservations' => [], 'note' => '', 'skincare' => [], 'files' => [], 'noteVersion' => 0];
                $rows[$f['date']]['files'][] = $f;
            }
        }
        $visits = array_values($rows);
        usort($visits, fn($a, $b) => strcmp($b['date'], $a['date']));
        $upcoming = array_values(array_map(
            fn($r) => self::reservationSummary($r),
            array_filter($mine, fn($r) => clinic_date_of($r['startAt']) > $today),
        ));

        $used = [];
        foreach ($visits as $v) {
            foreach ($v['skincare'] as $x) {
                $used[$x] = true;
            }
        }
        $suggest = array_map('strval', array_keys($used));
        foreach (self::seed()['skincareCatalog'] as $x) {
            if (!isset($used[$x])) {
                $suggest[] = $x;
            }
        }

        return [
            'patient' => $patient,
            'visits' => $visits,
            'upcoming' => $upcoming,
            // キャンセル・無断キャンセルした予約（新しい順）
            'cancellations' => array_values(array_map(
                fn($r) => self::reservationSummary($r),
                array_reverse(array_filter($mine, fn($r) => in_array($r['status'], self::INACTIVE, true))),
            )),
            'skincareSuggestions' => $suggest,
            'products' => array_values(array_filter(self::sortedProducts(), fn($p) => $p['active'])),
            'menuInfo' => (object) array_map(fn($m) => ['name' => $m['name'], 'color' => $m['color']], self::menus()),
            'history' => Db::i()->get('patientHistory', $id) ?? [],
            'duplicates' => !empty($patient['deleted']) ? [] : self::findDuplicates($patient),
            'mergedFrom' => array_values(array_map(
                fn($p) => ['id' => $p['id'], 'chartNo' => $p['chartNo'], 'name' => $p['name']],
                array_filter(self::patients(), fn($p) => ($p['mergedInto'] ?? null) === $id),
            )),
        ];
    }

    private static function noteKey(string $patientId, string $date): string
    {
        return "{$patientId}|{$date}";
    }

    /** 来院日ごとの記録（簡易カルテ・スキンケア）を保存する。メモもスキンケアも空なら削除 */
    public static function saveVisitNote(string $patientId, string $date, array $input, ?array $by = null): ?array
    {
        $owner = self::patient($patientId);
        if (!empty($owner['deleted'])) {
            throw new StoreError('invalid', '削除された患者には記録できません。先に復元してください');
        }
        if (!is_date_string($date) || $date > now_in_clinic()['date']) {
            throw new StoreError('invalid', '記録できるのは今日までの日付です');
        }
        $key = self::noteKey($patientId, $date);
        $cur = Db::i()->get('visitNote', $key);
        if (($cur['version'] ?? 0) !== $input['version']) {
            throw new StoreError('version_conflict', '他の端末で先にこの日の記録が更新されました。画面を開き直してください');
        }
        $note = self::checkNote('メモ', $input['note'], 16000);
        $skincare = [];
        foreach ($input['skincare'] as $x) {
            $v = self::checkText('スキンケア', $x, 60, false);
            if ($v !== '' && !in_array($v, $skincare, true)) {
                $skincare[] = $v;
            }
        }
        if (count($skincare) > 20) {
            throw new StoreError('invalid', 'スキンケアは20件までです');
        }
        $at = now_iso();
        $label = '施術メモ・スキンケア（' . format_date_ja($date) . '）';
        if ($note === '' && !$skincare) {
            if ($cur) {
                Db::i()->delete('visitNote', $key);
                self::recordChange($patientId, ["{$label}の削除"], $at, $by);
            }
            return null;
        }
        $next = ['patientId' => $patientId, 'date' => $date, 'note' => $note, 'skincare' => $skincare, 'version' => ($cur['version'] ?? 0) + 1, 'updatedAt' => $at];
        if ($by) {
            $next['updatedBy'] = $by;
        }
        Db::i()->put('visitNote', $key, $next);
        self::recordChange($patientId, [$label], $at, $by);
        return $next;
    }

    // ---- レーン ----

    private static function activeLaneCount(): int
    {
        return count(array_filter(self::lanes(), fn($l) => $l['active']));
    }

    /** 今日以降の有効な予約の数（レーン・患者で絞る） */
    private static function futureActive(string $field, string $value): int
    {
        $today = now_in_clinic()['date'];
        $n = 0;
        $rows = $field === 'patientId' ? self::reservationsOf($value) : Db::i()->all('reservation');
        foreach ($rows as $r) {
            if ($r[$field] === $value && !self::inactive($r) && clinic_date_of($r['startAt']) >= $today) {
                $n++;
            }
        }
        return $n;
    }

    public static function createLane(array $input, ?array $by = null): array
    {
        if (self::activeLaneCount() >= self::MAX_ACTIVE_LANES) {
            throw new StoreError('invalid', '表示できるレーンは最大' . self::MAX_ACTIVE_LANES . 'までです。使わないレーンを非表示か削除にしてください');
        }
        if (count(self::lanes()) >= self::MAX_TOTAL_LANES) {
            throw new StoreError('invalid', '登録できるレーンの数を超えています。使わないレーンを削除してください');
        }
        $name = self::checkText('レーン名', $input['name'] ?? '', 40, true);
        $short = self::checkText('短い名前', $input['shortName'] ?? '', 12, false);
        $lane = [
            'id' => new_id('lane'),
            'name' => $name,
            'shortName' => $short !== '' ? $short : js_slice($name, 6),
            'order' => max([-1, ...array_column(self::lanes(), 'order')]) + 1,
            'active' => true,
        ];
        self::putLane($lane);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, 'レーンを追加', $lane['id']);
        }
        return $lane;
    }

    public static function updateLane(string $id, array $input, ?array $by = null): array
    {
        $cur = self::lanes()[$id] ?? null;
        if (!$cur) {
            throw new StoreError('not_found', 'レーンが見つかりません');
        }
        $next = $cur;
        if (isset($input['name'])) {
            $next['name'] = self::checkText('レーン名', $input['name'], 40, true);
        }
        if (isset($input['shortName'])) {
            $s = self::checkText('短い名前', $input['shortName'], 12, false);
            $next['shortName'] = $s !== '' ? $s : js_slice($next['name'], 6);
        }
        if (($input['active'] ?? null) === false && $cur['active']) {
            $n = self::futureActive('laneId', $id);
            if ($n > 0) {
                throw new StoreError('invalid', "このレーンには今日以降の予約が{$n}件あります。別のレーンへ移してから非表示にしてください");
            }
            if (self::activeLaneCount() <= self::MIN_ACTIVE_LANES) {
                throw new StoreError('invalid', '表示するレーンは' . self::MIN_ACTIVE_LANES . 'つ以上必要です');
            }
        }
        if (($input['active'] ?? null) === true && !$cur['active'] && self::activeLaneCount() >= self::MAX_ACTIVE_LANES) {
            throw new StoreError('invalid', '表示できるレーンは最大' . self::MAX_ACTIVE_LANES . 'までです');
        }
        if (isset($input['active'])) {
            $next['active'] = $input['active'];
        }
        self::putLane($next);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, 'レーンを変更', $id);
        }
        return $next;
    }

    /** レーンを完全に削除する（予約の記録が1件でもあれば削除できない）。メニューの「行えるレーン」からも外す */
    public static function deleteLane(string $id, ?array $by = null): void
    {
        Db::i()->transaction(function () use ($id, $by) {
            $cur = self::lanes()[$id] ?? null;
            if (!$cur) {
                throw new StoreError('not_found', 'レーンが見つかりません');
            }
            foreach (Db::i()->all('reservation') as $r) {
                if ($r['laneId'] === $id) {
                    throw new StoreError('invalid', 'このレーンには予約の記録があるため削除できません。使わない場合は非表示にしてください');
                }
            }
            if ($cur['active'] && self::activeLaneCount() <= self::MIN_ACTIVE_LANES) {
                throw new StoreError('invalid', '表示するレーンは' . self::MIN_ACTIVE_LANES . 'つ以上必要です');
            }
            Db::i()->delete('lane', $id);
            $lanes = &self::lanes();
            unset($lanes[$id]);
            foreach (self::menus() as $m) {
                if (in_array($id, $m['laneIds'], true)) {
                    self::putMenu([...$m, 'laneIds' => array_values(array_filter($m['laneIds'], fn($x) => $x !== $id))]);
                }
            }
            foreach (self::sortedLanes() as $i => $l) {
                self::putLane([...$l, 'order' => $i]);
            }
            self::snapshotSettings();
            if ($by) {
                Auth::audit($by, 'レーンを削除', $id);
            }
        });
    }

    public static function reorderLanes(array $ids, ?array $by = null): array
    {
        return Db::i()->transaction(function () use ($ids, $by) {
            $lanes = self::lanes();
            self::checkOrder($ids, $lanes);
            foreach ($ids as $i => $id) {
                self::putLane([...$lanes[$id], 'order' => $i]);
            }
            self::snapshotSettings();
            if ($by) {
                Auth::audit($by, 'レーンを並べ替え');
            }
            return self::sortedLanes();
        });
    }

    private static function checkOrder(array $ids, array $items): void
    {
        if (count($ids) !== count($items)) {
            throw new StoreError('invalid', '並び順の指定が正しくありません');
        }
        foreach ($ids as $id) {
            if (!isset($items[$id])) {
                throw new StoreError('invalid', '並び順の指定が正しくありません');
            }
        }
    }

    // ---- メニュー ----

    private static function validateMenu(array $m): array
    {
        $name = self::checkText('メニュー名', $m['name'], 80, true);
        $abbr = self::checkText('略称', $m['abbr'], 12, false);
        $abbr = $abbr !== '' ? $abbr : js_slice($name, 6);
        $d = $m['duration'];
        $ok = $d['kind'] === 'fixed'
            ? $d['minutes'] >= 5 && $d['minutes'] <= 720 && $d['minutes'] % 5 === 0
            : $d['min'] >= 5 && $d['max'] <= 720 && $d['min'] <= $d['max'] && $d['step'] >= 5 && $d['step'] % 5 === 0;
        if (!$ok) {
            throw new StoreError('invalid', '提供時間の設定が正しくありません（5分単位）');
        }
        $lo = $d['kind'] === 'fixed' ? $d['minutes'] : $d['min'];
        $hi = $d['kind'] === 'fixed' ? $d['minutes'] : $d['max'];
        $defaultMinutes = min($hi, max($lo, $m['defaultMinutes']));
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $m['color'])) {
            throw new StoreError('invalid', '色の指定が正しくありません');
        }
        if ($m['priceYen'] !== null && !(is_int($m['priceYen']) && $m['priceYen'] >= 0 && $m['priceYen'] <= 10_000_000)) {
            throw new StoreError('invalid', '料金の指定が正しくありません');
        }
        if ($m['capacity'] !== null && !(is_int($m['capacity']) && $m['capacity'] >= 1 && $m['capacity'] <= 99)) {
            throw new StoreError('invalid', '同時予約数の指定が正しくありません');
        }
        if (!in_array($m['startStepMin'], [5, 10, 15, 20, 30, 60], true)) {
            throw new StoreError('invalid', '開始時間の刻みが正しくありません');
        }
        $laneIds = array_values(array_unique($m['laneIds']));
        foreach ($laneIds as $lid) {
            if (!isset(self::lanes()[$lid])) {
                throw new StoreError('invalid', 'レーンが見つかりません');
            }
        }
        $publicName = self::checkText('患者に見せる名前', (string) ($m['publicName'] ?? ''), 40, false);
        $preVisitNote = js_slice(js_trim((string) ($m['preVisitNote'] ?? '')), 300);
        $out = [...$m, 'name' => $name, 'abbr' => $abbr, 'defaultMinutes' => $defaultMinutes, 'laneIds' => $laneIds, 'publicName' => $publicName, 'preVisitNote' => $preVisitNote];
        if ($publicName === '') {
            unset($out['publicName']);
        }
        if ($preVisitNote === '') {
            unset($out['preVisitNote']);
        }
        return $out;
    }

    public static function createMenu(array $input, ?array $by = null): array
    {
        $menu = self::validateMenu([
            'id' => new_id('menu'),
            'name' => $input['name'] ?? '',
            'abbr' => $input['abbr'] ?? '',
            'publicName' => $input['publicName'] ?? '',
            'preVisitNote' => $input['preVisitNote'] ?? '',
            'duration' => $input['duration'] ?? ['kind' => 'fixed', 'minutes' => 15],
            'defaultMinutes' => $input['defaultMinutes'] ?? 15,
            'startStepMin' => $input['startStepMin'] ?? 5,
            'priceYen' => $input['priceYen'] ?? null,
            'capacity' => $input['capacity'] ?? null,
            'laneIds' => $input['laneIds'] ?? [],
            'color' => $input['color'] ?? '#64748b',
            'order' => max([-1, ...array_column(self::menus(), 'order')]) + 1,
            'active' => $input['active'] ?? true,
        ]);
        self::putMenu($menu);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, 'メニューを追加', $menu['id']);
        }
        return $menu;
    }

    public static function updateMenu(string $id, array $input, ?array $by = null): array
    {
        $cur = self::menus()[$id] ?? null;
        if (!$cur || !empty($cur['deleted'])) {
            throw new StoreError('not_found', 'メニューが見つかりません');
        }
        $next = self::validateMenu([...$cur, ...$input, 'id' => $cur['id'], 'order' => $cur['order']]);
        self::putMenu($next);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, 'メニューを変更', $id);
        }
        return $next;
    }

    /** メニューの削除：予約の選択肢・設定の一覧から消す（過去の予約・見積の表示のため記録は残す） */
    public static function deleteMenu(string $id, ?array $by = null): void
    {
        $cur = self::menus()[$id] ?? null;
        if (!$cur || !empty($cur['deleted'])) {
            throw new StoreError('not_found', 'メニューが見つかりません');
        }
        self::putMenu([...$cur, 'active' => false, 'deleted' => true]);
        self::snapshotSettings();
        if ($by) {
            Auth::audit($by, 'メニューを削除', $id);
        }
    }

    public static function reorderMenus(array $ids, ?array $by = null): array
    {
        return Db::i()->transaction(function () use ($ids, $by) {
            $menus = self::menus();
            self::checkOrder($ids, $menus);
            foreach ($ids as $i => $id) {
                self::putMenu([...$menus[$id], 'order' => $i]);
            }
            self::snapshotSettings();
            if ($by) {
                Auth::audit($by, 'メニューを並べ替え');
            }
            return self::sortedMenus();
        });
    }

    // ---- 患者の削除（論理削除）・復元・統合 ----

    /**
     * 統合してよいかの確認：姓名・セイメイ・生年月日がすべて一致すること。一致しない項目を返す。
     * ただし生年月日が両方とも未入力なら、姓名とセイメイの一致で統合してよい（院長の決定。Airリザーブには生年月日がほぼ無いため）
     */
    public static function identityMismatch(array $a, array $b): array
    {
        $out = [];
        $same = fn($x, $y) => !empty($x) && !empty($y) && search_key((string) $x) === search_key((string) $y);
        if (!$same($a['name'] ?? '', $b['name'] ?? '')) {
            $out[] = '姓名';
        }
        if (empty($a['kana']) || empty($b['kana'])) {
            $out[] = 'セイメイ（未入力）';
        } elseif (!$same($a['kana'], $b['kana'])) {
            $out[] = 'セイメイ';
        }
        if (empty($a['birthDate']) && empty($b['birthDate'])) {
            return $out;
        }
        if (empty($a['birthDate']) || empty($b['birthDate'])) {
            $out[] = '生年月日（片方だけ未入力）';
        } elseif ($a['birthDate'] !== $b['birthDate']) {
            $out[] = '生年月日';
        }
        return $out;
    }

    /** 重複の可能性：フリガナ・氏名・電話番号・生年月日＋フリガナの一致 */
    public static function findDuplicates(array $p): array
    {
        $out = [];
        $kana = search_key($p['kana'] ?? '');
        $name = search_key($p['name']);
        $phone = digits_only($p['phone'] ?? '');
        foreach (self::patients() as $o) {
            if ($o['id'] === $p['id'] || !empty($o['deleted'])) {
                continue;
            }
            $reasons = [];
            if ($name !== '' && search_key($o['name']) === $name) {
                $reasons[] = '氏名が同じ';
            } elseif ($kana !== '' && search_key($o['kana'] ?? '') === $kana) {
                $reasons[] = 'フリガナが同じ';
            }
            if (strlen($phone) >= 8 && digits_only($o['phone'] ?? '') === $phone) {
                $reasons[] = '電話番号が同じ';
            }
            if (!empty($p['m3ChartNo']) && ($o['m3ChartNo'] ?? null) === $p['m3ChartNo']) {
                $reasons[] = 'M3カルテ番号が同じ';
            }
            if (!empty($p['birthDate']) && ($o['birthDate'] ?? null) === $p['birthDate'] && $reasons) {
                $reasons[] = '生年月日が同じ';
            }
            if ($reasons) {
                $mismatch = self::identityMismatch($p, $o);
                $out[] = ['patient' => $o, 'reasons' => $reasons, 'identical' => !$mismatch, 'mismatch' => $mismatch];
            }
            if (count($out) >= 5) {
                break;
            }
        }
        return $out;
    }

    public static function deletePatient(string $id, array $input, ?array $by = null): array
    {
        $cur = self::patient($id);
        if (!empty($cur['deleted'])) {
            throw new StoreError('invalid', 'この患者は既に削除されています');
        }
        if ($cur['version'] !== $input['version']) {
            throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
        }
        $reason = self::checkText('削除の理由', $input['reason'], 100, true);
        $n = self::futureActive('patientId', $id);
        if ($n > 0) {
            throw new StoreError('invalid', "今日以降の予約が{$n}件あります。予約をキャンセルするか、重複なら統合してください");
        }
        $at = now_iso();
        $deleted = ['at' => $at, 'reason' => $reason];
        if ($by) {
            $deleted['by'] = $by;
        }
        $next = [...$cur, 'deleted' => $deleted, 'version' => $cur['version'] + 1, 'updatedAt' => $at];
        self::putPatient($next);
        self::recordChange($id, ["削除（{$reason}）"], $at, $by, '患者を削除');
        return $next;
    }

    public static function restorePatient(string $id, int $version, ?array $by = null): array
    {
        $cur = self::patient($id);
        if (empty($cur['deleted'])) {
            return $cur;
        }
        if (!empty($cur['mergedInto'])) {
            throw new StoreError('invalid', '統合された患者は復元できません');
        }
        if ($cur['version'] !== $version) {
            throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
        }
        foreach (self::patients() as $p) {
            if ($p['id'] !== $id && empty($p['deleted']) && $cur['chartNo'] !== '' && $p['chartNo'] === $cur['chartNo']) {
                throw new StoreError('invalid', '同じ診察券番号の患者がいるため復元できません');
            }
        }
        $at = now_iso();
        $next = [...$cur, 'version' => $cur['version'] + 1, 'updatedAt' => $at];
        unset($next['deleted']);
        self::putPatient($next);
        self::recordChange($id, ['削除からの復元'], $at, $by, '患者を削除から復元');
        return $next;
    }

    /** @return array{0: array, 1: array} */
    private static function mergeTargets(string $keepId, string $dupId): array
    {
        if ($keepId === $dupId) {
            throw new StoreError('invalid', '同じ患者どうしは統合できません');
        }
        $keep = self::patients()[$keepId] ?? null;
        $dup = self::patients()[$dupId] ?? null;
        if (!$keep || !$dup) {
            throw new StoreError('not_found', '患者が見つかりません');
        }
        if (!empty($keep['deleted']) || !empty($dup['deleted'])) {
            throw new StoreError('invalid', '削除された患者は統合できません');
        }
        return [$keep, $dup];
    }

    public static function previewMerge(string $keepId, string $dupId): array
    {
        [$keep, $dup] = self::mergeTargets($keepId, $dupId);
        $keepDates = array_column(self::notesOf($keepId), 'date', 'date');
        $dupNotes = self::notesOf($dupId);
        $same = array_values(array_filter(array_column($dupNotes, 'date'), fn($d) => isset($keepDates[$d])));
        sort($same);
        $filled = [];
        foreach (self::FILLABLE as $k) {
            if (empty($keep[$k]) && !empty($dup[$k])) {
                $filled[] = self::FIELD_LABEL[$k] ?? $k;
            }
        }
        return [
            'keep' => $keep,
            'dup' => $dup,
            'reservations' => count(self::reservationsOf($dupId)),
            'visitNotes' => count($dupNotes),
            'sameDayNotes' => $same,
            'filledFields' => $filled,
            'lineConflict' => !empty($keep['lineUserId']) && !empty($dup['lineUserId']) && $keep['lineUserId'] !== $dup['lineUserId'],
            'identical' => !self::identityMismatch($keep, $dup),
            'mismatch' => self::identityMismatch($keep, $dup),
        ];
    }

    /**
     * 重複して登録した患者 dup を keep にまとめる（途中で失敗したら全部取り消す）。
     * 予約・日付ごとの記録を移し、空欄を補い、dup は削除扱い（mergedInto）で残す
     */
    // ---- 料金表（ホームページが正本。自由入力の項目も足せる） ----

    private const PRICE_SYNC_SEC = 86400;
    private const PRICE_RETRY_SEC = 3600;

    public static function priceUrls(): array
    {
        self::init();
        return Db::i()->meta('priceUrls') ?? self::seed()['priceUrls'] ?? [];
    }

    private static function sortedPrices(): array
    {
        $items = array_values(array_filter(Db::i()->all('price'), fn($p) => empty($p['removed'])));
        $rank = fn($p) => $p['source'] === 'homepage' ? 0 : ($p['source'] === 'sheet' ? 1 : 2);
        usort($items, fn($a, $b) => ($rank($a) <=> $rank($b)) ?: ($a['order'] <=> $b['order']) ?: strcmp($a['id'], $b['id']));
        return $items;
    }

    public static function getPriceList(): array
    {
        self::init();
        $sync = Db::i()->meta('priceSync');
        $out = ['items' => self::sortedPrices(), 'urls' => self::priceUrls()];
        if ($sync) {
            $out['syncedAt'] = $sync['at'];
        }
        $out['results'] = $sync['results'] ?? [];
        $sheets = [];
        foreach (Db::i()->meta('priceSheets') ?? [] as $name => $v) {
            $sheets[] = ['name' => (string) $name, 'at' => $v['at'], 'count' => $v['count']];
        }
        usort($sheets, fn($a, $b) => strcmp($a['name'], $b['name']));
        $out['sheets'] = $sheets;
        $out['sheetSource'] = self::priceSheetSourceInfo();
        $pull = Db::i()->meta('priceSheetPull');
        if ($pull) {
            $out['sheetPull'] = $pull;
        }
        return $out;
    }

    public static function priceSyncDue(): bool
    {
        if (!self::priceUrls()) {
            return false;
        }
        $sync = Db::i()->meta('priceSync');
        if (!$sync) {
            return true;
        }
        $failed = false;
        foreach ($sync['results'] as $r) {
            if (!$r['ok']) {
                $failed = true;
            }
        }
        return time() - (int) floor(parse_ms($sync['at']) / 1000) >= ($failed ? self::PRICE_RETRY_SEC : self::PRICE_SYNC_SEC);
    }

    public static function setPriceUrls(array $urls, ?array $by = null): array
    {
        $clean = [];
        foreach ($urls as $u) {
            $u = trim($u);
            if ($u === '' || in_array($u, $clean, true)) {
                continue;
            }
            if (!preg_match('#^https?://[^\s/]+(/\S*)?$#', $u)) {
                throw new StoreError('invalid', "ホームページのアドレスが正しくありません：{$u}");
            }
            $clean[] = $u;
        }
        Db::i()->setMeta('priceUrls', $clean);
        if ($by) {
            Auth::audit($by, '料金表の取り込み元を変更');
        }
        return $clean;
    }

    private static function priceId(string $url, string $category, string $name, string $prefix = 'hp-'): string
    {
        return $prefix . substr(sha1("{$url}\n{$category}\n{$name}"), 0, 12);
    }

    /**
     * スプレッドシート（Apps Script）から送られてきた料金で、そのシートの分を入れ替える。
     * 送られてこなかった項目は候補に出さない
     */
    public static function receiveSheetPrices(string $sheet, array $items): array
    {
        self::init();
        return Db::i()->transaction(function () use ($sheet, $items) {
            $db = Db::i();
            $name0 = self::checkText('シート名', $sheet, 60, true);
            $url = "sheet:{$name0}";
            $at = now_iso();
            $all = $db->all('price');
            $seen = [];
            $order = 0;
            foreach ($items as $it) {
                $name = self::checkText('項目名', $it['name'], 120, false);
                if ($name === '') {
                    continue;
                }
                $category = self::checkText('分類', $it['category'], 60, false);
                if ($category === '') {
                    $category = 'その他';
                }
                $id = self::priceId($url, $category, $name, 'sh-');
                for ($n = 2; isset($seen[$id]); $n++) {
                    $id = self::priceId($url, $category, "{$name}#{$n}", 'sh-');
                }
                $seen[$id] = true;
                $text = js_trim($it['priceText'] ?? '');
                if ($text === '') {
                    $text = self::priceTextOf($it['priceYen']);
                }
                $cur = $all[$id] ?? null;
                $kind = $it['kind'] ?? null;
                $same = $cur && $cur['priceYen'] === $it['priceYen'] && $cur['priceText'] === $text && ($cur['kind'] ?? null) === $kind && empty($cur['removed']);
                $next = ['id' => $id, 'source' => 'sheet', 'category' => $category, 'name' => $name];
                if ($kind !== null) {
                    $next['kind'] = $kind;
                }
                $next += [
                    'priceYen' => $it['priceYen'], 'priceText' => $text, 'url' => $url,
                    'order' => $order++, 'updatedAt' => $same ? $cur['updatedAt'] : $at,
                ];
                if ($cur !== $next) {
                    $db->put('price', $id, $next);
                }
            }
            foreach ($all as $p) {
                if ($p['source'] === 'sheet' && ($p['url'] ?? null) === $url && !isset($seen[$p['id']]) && empty($p['removed'])) {
                    $db->put('price', $p['id'], [...$p, 'removed' => true, 'updatedAt' => $at]);
                }
            }
            $sheets = $db->meta('priceSheets') ?? [];
            $sheets[$name0] = ['at' => $at, 'count' => count($seen)];
            $db->setMeta('priceSheets', $sheets);
            return ['sheet' => $name0, 'count' => count($seen), 'at' => $at];
        });
    }

    private static function fetchPricePage(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'reserve-price-sync',
        ]);
        $html = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($html)) {
            return ['url' => $url, 'error' => '読み込めませんでした（通信エラー）'];
        }
        if ($status < 200 || $status >= 300) {
            return ['url' => $url, 'error' => "読み込めませんでした（{$status}）"];
        }
        if (strlen($html) > 3 * 1024 * 1024) {
            return ['url' => $url, 'error' => 'ページが大きすぎます'];
        }
        $items = PriceParse::parse($html);
        if (!$items) {
            return ['url' => $url, 'error' => '料金表が見つかりませんでした'];
        }
        return ['url' => $url, 'items' => $items];
    }

    /** ホームページから料金表を取り込む。読めなかったページの項目はそのまま残す */
    public static function syncPrices(?array $by = null): array
    {
        self::init();
        self::pullSheetPrices();
        $pages = array_map([self::class, 'fetchPricePage'], self::priceUrls());
        Db::i()->transaction(function () use ($pages) {
            $db = Db::i();
            $all = $db->all('price');
            $at = now_iso();
            $results = [];
            $order = 0;
            foreach ($pages as $page) {
                if (!isset($page['items'])) {
                    $results[] = ['url' => $page['url'], 'ok' => false, 'count' => 0, 'error' => $page['error'] ?? '読み込めませんでした'];
                    foreach ($all as $p) {
                        if ($p['source'] === 'homepage' && ($p['url'] ?? null) === $page['url'] && empty($p['removed'])) {
                            $order = max($order, $p['order'] + 1);
                        }
                    }
                    continue;
                }
                $seen = [];
                foreach ($page['items'] as $it) {
                    $id = self::priceId($page['url'], $it['category'], $it['name']);
                    for ($n = 2; isset($seen[$id]); $n++) {
                        $id = self::priceId($page['url'], $it['category'], "{$it['name']}#{$n}");
                    }
                    $seen[$id] = true;
                    $cur = $all[$id] ?? null;
                    $same = $cur && $cur['priceYen'] === $it['priceYen'] && $cur['priceText'] === $it['priceText'] && empty($cur['removed']);
                    $next = [
                        'id' => $id, 'source' => 'homepage', 'category' => $it['category'], 'name' => $it['name'],
                        'priceYen' => $it['priceYen'], 'priceText' => $it['priceText'], 'url' => $page['url'],
                        'order' => $order++, 'updatedAt' => $same ? $cur['updatedAt'] : $at,
                    ];
                    if ($cur !== $next) {
                        $db->put('price', $id, $next);
                        $all[$id] = $next;
                    }
                }
                // ホームページから消えた項目は候補に出さない
                foreach ($all as $p) {
                    if ($p['source'] === 'homepage' && ($p['url'] ?? null) === $page['url'] && !isset($seen[$p['id']]) && empty($p['removed'])) {
                        $p = [...$p, 'removed' => true, 'updatedAt' => $at];
                        $db->put('price', $p['id'], $p);
                        $all[$p['id']] = $p;
                    }
                }
                $results[] = ['url' => $page['url'], 'ok' => true, 'count' => count($seen)];
            }
            // 取り込み元から外したページの項目も候補に出さない
            $urls = array_column($pages, 'url');
            foreach ($all as $p) {
                if ($p['source'] === 'homepage' && !empty($p['url']) && !in_array($p['url'], $urls, true) && empty($p['removed'])) {
                    $db->put('price', $p['id'], [...$p, 'removed' => true, 'updatedAt' => $at]);
                }
            }
            $db->setMeta('priceSync', ['at' => $at, 'results' => $results]);
        });
        if ($by) {
            Auth::audit($by, '料金表をホームページから取り込み');
        }
        return self::getPriceList();
    }

    // ---- スプレッドシートの読み込み元（Apps Script のウェブアプリ。「今すぐ取り込む」でこちらから読みに行く） ----

    public static function priceSheetSource(): ?array
    {
        self::init();
        $s = Db::i()->meta('priceSheetSource');
        return $s && !empty($s['url']) ? $s : null;
    }

    public static function priceSheetSourceInfo(): array
    {
        $s = self::priceSheetSource();
        return ['url' => $s['url'] ?? '', 'hasKey' => !empty($s['key'])];
    }

    public static function setPriceSheetSource(array $input, ?array $by = null): array
    {
        $url = js_trim($input['url']);
        if ($url !== '' && !preg_match('#^(https://[^\s/]+|http://127\.0\.0\.1(:\d+)?)(/\S*)?$#', $url)) {
            throw new StoreError('invalid', '読み込み元の URL は https:// で始まるものを入力してください');
        }
        $cur = self::priceSheetSource();
        $key = isset($input['key']) ? js_trim($input['key']) : ($cur['key'] ?? '');
        if ($url !== '' && $key === '') {
            throw new StoreError('invalid', 'KEY を入力してください');
        }
        Db::i()->setMeta('priceSheetSource', $url !== '' ? ['url' => $url, 'key' => $key] : null);
        if ($by) {
            Auth::audit($by, '料金表（スプレッドシート）の読み込み元を変更');
        }
        return self::priceSheetSourceInfo();
    }

    /** スプレッドシート（Apps Script のウェブアプリ）から料金を読みに行く。読み込み元が無ければ何もしない */
    private static function pullSheetPrices(): void
    {
        $src = self::priceSheetSource();
        if (!$src) {
            return;
        }
        $note = fn(bool $ok, int $count, ?string $error = null) => Db::i()->setMeta('priceSheetPull', ['at' => now_iso(), 'ok' => $ok, 'count' => $count] + ($error ? ['error' => $error] : []));
        $sep = str_contains($src['url'], '?') ? '&' : '?';
        $ch = curl_init($src['url'] . $sep . http_build_query(['key' => $src['key'], 'action' => 'prices']));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || $status < 200 || $status >= 300) {
            $note(false, 0, $status ? "読み込めませんでした（{$status}）" : '読み込めませんでした（通信エラー）');
            return;
        }
        if (strlen($body) > 3_000_000) {
            $note(false, 0, '大きすぎます');
            return;
        }
        try {
            $in = Schema::integrationPrices(json_decode($body, true, 32, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            $note(false, 0, 'KEY が違うか、形式が正しくありません');
            return;
        }
        self::receiveSheetPrices($in['sheet'], $in['items']);
        $note(true, count($in['items']));
    }

    public static function syncPricesIfDue(): void
    {
        if (self::priceSyncDue()) {
            self::syncPrices();
        }
    }

    private static function priceTextOf(?int $yen): string
    {
        return $yen === null ? '' : number_format($yen) . '円';
    }

    public static function createPriceItem(array $input, ?array $by = null): array
    {
        self::init();
        $manual = array_filter(Db::i()->all('price'), fn($p) => $p['source'] === 'manual');
        if (count($manual) >= 500) {
            throw new StoreError('invalid', '登録できる数を超えています');
        }
        $category = self::checkText('分類', $input['category'] ?? '', 60, false);
        $name = self::checkText('項目名', $input['name'] ?? '', 120, true);
        $yen = $input['priceYen'] ?? null;
        $p = [
            'id' => 'price-' . base_convert((string) (int) floor(microtime(true) * 1000), 10, 36) . '-' . bin2hex(random_bytes(4)),
            'source' => 'manual',
            'category' => $category !== '' ? $category : 'その他',
            'name' => $name,
            'priceYen' => $yen,
            'priceText' => self::priceTextOf($yen),
            'order' => ($manual ? max(array_map(fn($x) => $x['order'], $manual)) : -1) + 1,
            'updatedAt' => now_iso(),
        ];
        Db::i()->put('price', $p['id'], $p);
        if ($by) {
            Auth::audit($by, '料金表に項目を追加');
        }
        return $p;
    }

    private static function manualPrice(string $id): array
    {
        $cur = Db::i()->get('price', $id);
        if (!$cur || !empty($cur['removed'])) {
            throw new StoreError('not_found', '料金が見つかりません');
        }
        if ($cur['source'] !== 'manual') {
            throw new StoreError('invalid', 'ホームページから取り込んだ料金は、ホームページで修正してください');
        }
        return $cur;
    }

    public static function updatePriceItem(string $id, array $input, ?array $by = null): array
    {
        self::init();
        $next = [...self::manualPrice($id), 'updatedAt' => now_iso()];
        if (isset($input['category'])) {
            $c = self::checkText('分類', $input['category'], 60, false);
            $next['category'] = $c !== '' ? $c : 'その他';
        }
        if (isset($input['name'])) {
            $next['name'] = self::checkText('項目名', $input['name'], 120, true);
        }
        if (array_key_exists('priceYen', $input)) {
            $next['priceYen'] = $input['priceYen'];
            $next['priceText'] = self::priceTextOf($input['priceYen']);
        }
        Db::i()->put('price', $id, $next);
        if ($by) {
            Auth::audit($by, '料金表の項目を変更');
        }
        return $next;
    }

    public static function deletePriceItem(string $id, ?array $by = null): void
    {
        self::init();
        self::manualPrice($id);
        Db::i()->delete('price', $id);
        if ($by) {
            Auth::audit($by, '料金表の項目を削除');
        }
    }

    // ---- 同意書（ひな形は Google ドキュメントが正本。差し込み・署名はこのソフトの中で行う） ----

    private static function templateMeta(array $t): array
    {
        unset($t['html']);
        return $t;
    }

    public static function listConsentTemplates(): array
    {
        self::init();
        $out = array_values(array_map([self::class, 'templateMeta'], array_filter(Db::i()->all('consentTemplate'), fn($t) => empty($t['removed']))));
        usort($out, fn($a, $b) => strcmp($a['title'], $b['title']) ?: strcmp($a['id'], $b['id']));
        return $out;
    }

    public static function consentTemplatesReceivedAt(): ?string
    {
        self::init();
        return Db::i()->meta('consentTemplatesAt');
    }

    public static function getConsentTemplate(string $id): array
    {
        self::init();
        $t = Db::i()->get('consentTemplate', $id);
        if (!$t || !empty($t['removed'])) {
            throw new StoreError('not_found', '同意書のひな形が見つかりません');
        }
        return $t;
    }

    /** 同意書フォルダから送られてきたひな形で入れ替える。メニューとの結びつけは残す */
    public static function receiveConsentTemplates(array $templates): array
    {
        self::init();
        return Db::i()->transaction(function () use ($templates) {
            $db = Db::i();
            $at = now_iso();
            $all = $db->all('consentTemplate');
            $seen = [];
            foreach ($templates as $t) {
                $id = "ct-{$t['driveId']}";
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $cur = $all[$id] ?? null;
                $title = self::checkText('同意書の名前', $t['title'], 120, true);
                if ($cur && empty($cur['removed']) && $cur['title'] === $title && $cur['modifiedTime'] === $t['modifiedTime'] && $cur['html'] === $t['html']) {
                    continue;
                }
                $db->put('consentTemplate', $id, [
                    'id' => $id, 'driveId' => $t['driveId'], 'title' => $title, 'modifiedTime' => $t['modifiedTime'],
                    'menuIds' => $cur['menuIds'] ?? [], 'receivedAt' => $at, 'html' => $t['html'],
                ]);
            }
            $removed = 0;
            foreach ($all as $t) {
                // ファイルから取り込んだひな形は、ドライブのフォルダにないので消さない
                if (!isset($seen[$t['id']]) && empty($t['removed']) && !self::isUploadedTemplate($t)) {
                    $db->put('consentTemplate', $t['id'], [...$t, 'removed' => true, 'receivedAt' => $at]);
                    $removed++;
                }
            }
            $db->setMeta('consentTemplatesAt', $at);
            return ['count' => count($seen), 'removed' => $removed, 'at' => $at];
        });
    }

    /** ファイル（Word・HTML・Googleドキュメントの書き出し）から取り込んだひな形か */
    public static function isUploadedTemplate(array $t): bool
    {
        return str_starts_with($t['driveId'], 'upload-');
    }

    /** ファイルから同意書のひな形を取り込む。同じ名前のものは入れ替える（メニューとの結びつけは残す） */
    public static function importConsentTemplates(array $templates, ?array $by = null): array
    {
        self::init();
        Db::i()->transaction(function () use ($templates) {
            $at = now_iso();
            foreach ($templates as $t) {
                $title = self::checkText('同意書の名前', $t['title'], 120, true);
                $driveId = 'upload-' . substr(sha1(search_key($title)), 0, 16);
                $id = "ct-{$driveId}";
                $cur = Db::i()->get('consentTemplate', $id);
                Db::i()->put('consentTemplate', $id, [
                    'id' => $id, 'driveId' => $driveId, 'title' => $title, 'modifiedTime' => $at,
                    'menuIds' => $cur['menuIds'] ?? [], 'receivedAt' => $at, 'html' => $t['html'],
                ]);
            }
        });
        if ($by) {
            Auth::audit($by, '同意書のひな形をファイルから取り込み（' . count($templates) . '件）');
        }
        return ['count' => count($templates)];
    }

    public static function deleteConsentTemplate(string $id, ?array $by = null): void
    {
        self::init();
        $t = self::getConsentTemplate($id);
        if (!self::isUploadedTemplate($t)) {
            throw new StoreError('invalid', 'Google ドライブのひな形は、ドライブのフォルダから削除してください');
        }
        Db::i()->put('consentTemplate', $id, [...$t, 'removed' => true]);
        if ($by) {
            Auth::audit($by, "同意書のひな形「{$t['title']}」を削除");
        }
    }

    /** 共有されたGoogleスプレッドシート（CSV）・ドキュメント（HTML）を読む。患者の情報は送らない */
    public static function fetchGoogleExport(string $input): array
    {
        $target = google_export_url($input);
        if (!$target) {
            throw new StoreError('invalid', 'Google スプレッドシートかドキュメントの共有リンクを入力してください');
        }
        $url = $target['url'];
        $denied = '読み込めませんでした。共有の設定を「リンクを知っている全員（閲覧者）」にしてください';
        for ($i = 0; $i < 6; $i++) {
            $host = (string) parse_url($url, PHP_URL_HOST);
            if (!allowed_google_host($host) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
                throw new StoreError('invalid', $denied);
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HEADER => false,
                CURLOPT_USERAGENT => 'reserve-import',
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $next = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            curl_close($ch);
            if (!is_string($body)) {
                throw new StoreError('invalid', '読み込めませんでした（通信エラー）');
            }
            if ($status >= 300 && $status < 400 && $next !== '') {
                $url = $next;
                continue;
            }
            if ($status < 200 || $status >= 300) {
                throw new StoreError('invalid', $denied);
            }
            if (strlen($body) > 5_000_000) {
                throw new StoreError('invalid', '大きすぎて読み込めません（5MBまで）');
            }
            return ['kind' => $target['kind'], 'text' => $body];
        }
        throw new StoreError('invalid', '読み込めませんでした（リダイレクトが多すぎます）');
    }

    public static function setConsentTemplateMenus(string $id, array $menuIds, ?array $by = null): array
    {
        $t = self::getConsentTemplate($id);
        $ids = array_values(array_unique($menuIds));
        foreach ($ids as $m) {
            if (!isset(self::menus()[$m])) {
                throw new StoreError('invalid', 'メニューが見つかりません');
            }
        }
        $t['menuIds'] = $ids;
        Db::i()->put('consentTemplate', $id, $t);
        if ($by) {
            Auth::audit($by, "同意書「{$t['title']}」のメニューを変更");
        }
        return self::templateMeta($t);
    }

    private static function consentSummary(array $c): array
    {
        unset($c['html'], $c['signature']);
        return $c;
    }

    public static function listConsents(string $patientId): array
    {
        self::init();
        $out = array_values(array_map([self::class, 'consentSummary'], array_filter(
            Db::i()->where('consent', 'k2', $patientId),
            fn($c) => $c['patientId'] === $patientId && empty($c['deleted']),
        )));
        usort($out, fn($a, $b) => strcmp($b['date'], $a['date']) ?: strcmp($b['createdAt'], $a['createdAt']));
        return $out;
    }

    public static function createConsent(string $patientId, array $input, ?array $by = null): array
    {
        self::init();
        $p = self::patient($patientId);
        if (!empty($p['deleted'])) {
            throw new StoreError('invalid', '削除された患者には同意書を作成できません');
        }
        $t = self::getConsentTemplate($input['templateId']);
        $treatment = isset($input['treatment']) ? self::checkText('施術名', $input['treatment'], 120, false) : '';
        if (!empty($input['reservationId'])) {
            $r = Db::i()->get('reservation', $input['reservationId']);
            if (!$r || $r['patientId'] !== $patientId) {
                throw new StoreError('invalid', '予約が見つかりません');
            }
            if (!isset($input['treatment'])) {
                $treatment = implode('、', array_values(array_filter(array_map(fn($m) => self::menus()[$m]['name'] ?? '', $r['menuIds']))));
            }
        }
        $rec = ['id' => 'cs-' . base_convert((string) (int) floor(microtime(true) * 1000), 10, 36) . '-' . bin2hex(random_bytes(4)), 'patientId' => $patientId];
        if (!empty($input['reservationId'])) {
            $rec['reservationId'] = $input['reservationId'];
        }
        $rec += ['templateId' => $t['id'], 'title' => $t['title'], 'templateModifiedTime' => $t['modifiedTime'], 'date' => $input['date'] ?? now_in_clinic()['date']];
        if ($treatment !== '') {
            $rec['treatment'] = $treatment;
        }
        $rec['signed'] = !empty($input['signature']);
        if (!empty($input['signature'])) {
            $rec['signature'] = $input['signature'];
        }
        $rec['createdAt'] = now_iso();
        if ($by) {
            $rec['createdBy'] = $by;
        }
        $rec['html'] = $t['html'];
        Db::i()->put('consent', $rec['id'], $rec);
        if ($by) {
            Auth::audit($by, "同意書「{$t['title']}」を" . ($rec['signed'] ? '署名して保存' : '発行（紙で署名）'), $patientId);
        }
        return self::consentSummary($rec);
    }

    public static function getConsentView(string $id): array
    {
        self::init();
        $c = Db::i()->get('consent', $id);
        if (!$c || !empty($c['deleted'])) {
            throw new StoreError('not_found', '同意書が見つかりません');
        }
        $p = self::patient($c['patientId']);
        $html = $c['html'];
        unset($c['html']);
        return [
            'record' => $c,
            'html' => $html,
            'patient' => drop_null(['id' => $p['id'], 'name' => $p['name'], 'kana' => $p['kana'], 'chartNo' => $p['chartNo'], 'birthDate' => $p['birthDate'] ?? null]),
            'clinic' => self::clinic(),
        ];
    }

    public static function deleteConsent(string $id, ?array $by = null): void
    {
        self::init();
        $c = Db::i()->get('consent', $id);
        if (!$c || !empty($c['deleted'])) {
            throw new StoreError('not_found', '同意書が見つかりません');
        }
        $deleted = ['at' => now_iso()];
        if ($by) {
            $deleted['by'] = $by;
        }
        Db::i()->put('consent', $id, [...$c, 'deleted' => $deleted]);
        if ($by) {
            Auth::audit($by, "同意書「{$c['title']}」を削除", $c['patientId']);
        }
    }

    // ---- 同意書の読み込み元（その時々にドライブから最新を読む） ----

    public static function consentSource(): ?array
    {
        self::init();
        $s = Db::i()->meta('consentSource');
        return $s && !empty($s['url']) ? $s : null;
    }

    public static function consentSourceInfo(): array
    {
        $s = self::consentSource();
        return ['url' => $s['url'] ?? '', 'hasKey' => !empty($s['key'])];
    }

    public static function setConsentSource(array $input, ?array $by = null): array
    {
        $url = js_trim($input['url']);
        // https のみ（動作確認用に手元の 127.0.0.1 だけ http を許す）
        if ($url !== '' && !preg_match('#^(https://[^\s/]+|http://127\.0\.0\.1(:\d+)?)(/\S*)?$#', $url)) {
            throw new StoreError('invalid', '読み込み元の URL は https:// で始まるものを入力してください');
        }
        $cur = self::consentSource();
        $key = isset($input['key']) ? js_trim($input['key']) : ($cur['key'] ?? '');
        if ($url !== '' && $key === '') {
            throw new StoreError('invalid', 'KEY を入力してください');
        }
        Db::i()->setMeta('consentSource', $url !== '' ? ['url' => $url, 'key' => $key] : null);
        if ($by) {
            Auth::audit($by, '同意書の読み込み元を変更');
        }
        return self::consentSourceInfo();
    }

    private static function callConsentSource(array $params): mixed
    {
        $src = self::consentSource();
        if (!$src) {
            throw new RuntimeException('no source');
        }
        $sep = str_contains($src['url'], '?') ? '&' : '?';
        $url = $src['url'] . $sep . http_build_query(['key' => $src['key']] + $params);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => $params['action'] === 'list' ? 10 : 20,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || $status < 200 || $status >= 300 || strlen($body) > 4_000_000) {
            throw new RuntimeException('fetch failed');
        }
        return json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    }

    private static function validConsentHead(mixed $t): bool
    {
        return is_array($t) && is_string($t['driveId'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $t['driveId'])
            && is_string($t['title'] ?? null) && $t['title'] !== '' && js_length($t['title']) <= 200
            && is_string($t['modifiedTime'] ?? null) && strlen($t['modifiedTime']) <= 40;
    }

    /** 一覧をドライブとそろえる。読めなければ前回のまま。読めたら true */
    public static function refreshConsentList(): bool
    {
        if (!self::consentSource()) {
            return false;
        }
        try {
            $list = self::callConsentSource(['action' => 'list']);
            if (!is_array($list) || !array_is_list($list)) {
                return false;
            }
            foreach ($list as $t) {
                if (!self::validConsentHead($t)) {
                    return false;
                }
            }
            Db::i()->transaction(function () use ($list) {
                $db = Db::i();
                $all = $db->all('consentTemplate');
                $at = now_iso();
                $seen = [];
                foreach ($list as $t) {
                    $id = "ct-{$t['driveId']}";
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    $title = self::checkText('同意書の名前', $t['title'], 120, true);
                    $cur = $all[$id] ?? null;
                    if ($cur && empty($cur['removed']) && $cur['title'] === $title) {
                        continue;
                    }
                    $db->put('consentTemplate', $id, [
                        'id' => $id, 'driveId' => $t['driveId'], 'title' => $title, 'modifiedTime' => $cur['modifiedTime'] ?? $t['modifiedTime'],
                        'menuIds' => $cur['menuIds'] ?? [], 'receivedAt' => $cur['receivedAt'] ?? $at, 'html' => $cur['html'] ?? '',
                    ]);
                }
                foreach ($all as $t) {
                    if (!isset($seen[$t['id']]) && empty($t['removed']) && !self::isUploadedTemplate($t)) {
                        $db->put('consentTemplate', $t['id'], [...$t, 'removed' => true]);
                    }
                }
                $db->setMeta('consentTemplatesAt', $at);
            });
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** 本文をドライブから読む。読めなければ前回読めた本文（stale: true） */
    public static function loadConsentTemplate(string $id): array
    {
        $cached = self::getConsentTemplate($id);
        // ファイルから取り込んだひな形は、ドライブから読み込まない
        if (!self::consentSource() || self::isUploadedTemplate($cached)) {
            return $cached;
        }
        try {
            $doc = self::callConsentSource(['action' => 'doc', 'id' => $cached['driveId']]);
            if (!self::validConsentHead($doc) || !is_string($doc['html'] ?? null) || js_length($doc['html']) > 400_000 || $doc['driveId'] !== $cached['driveId']) {
                throw new RuntimeException('bad doc');
            }
            $title = self::checkText('同意書の名前', $doc['title'], 120, true);
            $next = [
                'id' => $id, 'driveId' => $doc['driveId'], 'title' => $title, 'modifiedTime' => $doc['modifiedTime'],
                'menuIds' => $cached['menuIds'] ?? [], 'receivedAt' => now_iso(), 'html' => $doc['html'],
            ];
            if ($cached['title'] !== $title || $cached['modifiedTime'] !== $doc['modifiedTime'] || $cached['html'] !== $doc['html']) {
                Db::i()->put('consentTemplate', $id, $next);
                return $next;
            }
            return $cached;
        } catch (Throwable) {
            return [...$cached, 'stale' => true];
        }
    }

    // ---- 見積書 ----

    private const MAX_ESTIMATE_YEN = 100_000_000;
    private const DEFAULT_ESTIMATE_VALID_DAYS = 30;

    /** 見積の行を確かめて整える（メニュー・スキンケアは登録にあるものだけ） */
    private static function checkEstimateLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            if ($l['kind'] === 'menu' && (empty($l['refId']) || !isset(self::menus()[$l['refId']]))) {
                throw new StoreError('invalid', 'メニューが見つかりません');
            }
            if ($l['kind'] === 'product' && (empty($l['refId']) || !isset(self::products()[$l['refId']]))) {
                throw new StoreError('invalid', 'スキンケア・内服の商品が見つかりません');
            }
            $name = self::checkText('項目名', $l['name'], 120, true);
            $row = ['kind' => $l['kind']];
            if ($l['kind'] !== 'custom') {
                $row['refId'] = $l['refId'];
            }
            $out[] = $row + ['name' => $name, 'unitYen' => $l['unitYen'], 'qty' => $l['qty']];
        }
        return $out;
    }

    private static function estimateTotal(array $lines): int
    {
        $total = 0;
        foreach ($lines as $l) {
            $total += $l['unitYen'] * $l['qty'];
        }
        if ($total < 0) {
            throw new StoreError('invalid', '合計がマイナスです（割引が大きすぎます）');
        }
        if ($total > self::MAX_ESTIMATE_YEN) {
            throw new StoreError('invalid', '合計が大きすぎます');
        }
        return $total;
    }

    private static function checkEstimateDates(string $date, string $validUntil): void
    {
        if (strcmp($validUntil, $date) < 0) {
            throw new StoreError('invalid', '有効期限は発行日より後にしてください');
        }
    }

    public static function listEstimates(string $patientId): array
    {
        self::init();
        $out = array_values(array_filter(
            Db::i()->where('estimate', 'k2', $patientId),
            fn($e) => $e['patientId'] === $patientId && empty($e['deleted']),
        ));
        usort($out, fn($a, $b) => strcmp($b['date'], $a['date']) ?: strcmp($b['no'], $a['no']));
        return $out;
    }

    private static function liveEstimate(string $id): array
    {
        $e = Db::i()->get('estimate', $id);
        if (!$e || !empty($e['deleted'])) {
            throw new StoreError('not_found', '見積書が見つかりません');
        }
        return $e;
    }

    public static function getEstimateView(string $id): array
    {
        self::init();
        $e = self::liveEstimate($id);
        $p = self::patient($e['patientId']);
        return [
            'estimate' => $e,
            'patient' => drop_null(['id' => $p['id'], 'name' => $p['name'], 'kana' => $p['kana'], 'chartNo' => $p['chartNo'], 'birthDate' => $p['birthDate'] ?? null]),
            'clinic' => self::clinic(),
        ];
    }

    public static function createEstimate(string $patientId, array $input, ?array $by = null): array
    {
        self::init();
        $e = Db::i()->transaction(function () use ($patientId, $input, $by) {
            $p = self::patient($patientId);
            if (!empty($p['deleted'])) {
                throw new StoreError('invalid', '削除された患者には見積書を作成できません');
            }
            if (!empty($input['reservationId'])) {
                $r = Db::i()->get('reservation', $input['reservationId']);
                if (!$r || $r['patientId'] !== $patientId) {
                    throw new StoreError('invalid', '予約が見つかりません');
                }
            }
            $date = $input['date'] ?? now_in_clinic()['date'];
            $validUntil = $input['validUntil'] ?? add_days($date, self::clinic()['estimateValidDays'] ?? self::DEFAULT_ESTIMATE_VALID_DAYS);
            self::checkEstimateDates($date, $validUntil);
            $lines = self::checkEstimateLines($input['lines']);
            $note = isset($input['note']) ? self::checkNote('備考', $input['note'], 1000) : '';
            // 見積番号は発行年ごとの通し番号
            $year = substr($date, 0, 4);
            $seqs = Db::i()->meta('estimateSeq') ?? [];
            $n = ($seqs[$year] ?? 0) + 1;
            $seqs[$year] = $n;
            Db::i()->setMeta('estimateSeq', $seqs);
            $e = [
                'id' => 'est-' . base_convert((string) (int) floor(microtime(true) * 1000), 10, 36) . '-' . bin2hex(random_bytes(4)),
                'no' => $year . '-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT),
                'patientId' => $patientId,
            ];
            if (!empty($input['reservationId'])) {
                $e['reservationId'] = $input['reservationId'];
            }
            $e += ['date' => $date, 'validUntil' => $validUntil, 'lines' => $lines, 'totalYen' => self::estimateTotal($lines)];
            if ($note !== '') {
                $e['note'] = $note;
            }
            $e['createdAt'] = now_iso();
            if ($by) {
                $e['createdBy'] = $by;
            }
            $e['version'] = 1;
            Db::i()->put('estimate', $e['id'], $e);
            return $e;
        });
        if ($by) {
            Auth::audit($by, "見積書を作成（No.{$e['no']}）", $patientId);
        }
        return $e;
    }

    public static function updateEstimate(string $id, array $input, ?array $by = null): array
    {
        self::init();
        $cur = self::liveEstimate($id);
        if ($cur['version'] !== $input['version']) {
            throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
        }
        $next = $cur;
        if (isset($input['date'])) {
            $next['date'] = $input['date'];
        }
        if (isset($input['validUntil'])) {
            $next['validUntil'] = $input['validUntil'];
        }
        self::checkEstimateDates($next['date'], $next['validUntil']);
        if (isset($input['lines'])) {
            $next['lines'] = self::checkEstimateLines($input['lines']);
            $next['totalYen'] = self::estimateTotal($next['lines']);
        }
        if (isset($input['note'])) {
            $note = self::checkNote('備考', $input['note'], 1000);
            if ($note !== '') {
                $next['note'] = $note;
            } else {
                unset($next['note']);
            }
        }
        $next['version'] = $cur['version'] + 1;
        $next['updatedAt'] = now_iso();
        if ($by) {
            $next['updatedBy'] = $by;
        }
        Db::i()->put('estimate', $id, $next);
        if ($by) {
            Auth::audit($by, "見積書を変更（No.{$next['no']}）", $next['patientId']);
        }
        return $next;
    }

    public static function deleteEstimate(string $id, array $input, ?array $by = null): array
    {
        self::init();
        $cur = self::liveEstimate($id);
        if ($cur['version'] !== $input['version']) {
            throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
        }
        $deleted = ['at' => now_iso()];
        if ($by) {
            $deleted['by'] = $by;
        }
        $next = [...$cur, 'deleted' => $deleted, 'version' => $cur['version'] + 1];
        Db::i()->put('estimate', $id, $next);
        if ($by) {
            Auth::audit($by, "見積書を削除（No.{$cur['no']}）", $cur['patientId']);
        }
        return $next;
    }

    // ---- 問診票（来院前の問診票ページ・LINE から。患者の情報はこちらからは送らない） ----

    private const FORBIDDEN_ALL = '/[\x{0000}-\x{001f}\x{007f}-\x{009f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u';
    private const FORBIDDEN_EXCEPT_NL = '/[\x{0000}-\x{0009}\x{000b}-\x{001f}\x{007f}-\x{009f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u';

    /** 外から来た1行の文字：使えない文字を外して長さをそろえる */
    private static function extLine(?string $v, int $max): string
    {
        return js_trim(js_slice(clean_name((string) preg_replace(self::FORBIDDEN_ALL, ' ', $v ?? '')), $max));
    }

    /** 外から来た複数行の文字 */
    private static function extBlock(?string $v, int $max): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", normalize_nfc($v ?? ''));
        return js_trim(js_slice(js_trim((string) preg_replace(self::FORBIDDEN_EXCEPT_NL, '', $s)), $max));
    }

    /** 氏名（またはフリガナ）が合い、さらに生年月日か電話番号（10桁以上）が合う患者がちょうど1人のときだけ結びつける */
    private static function matchQuestionnaire(string $name, string $kana, ?string $birthDate, string $phone, ?string $submittedAt = null): ?string
    {
        $keys = array_values(array_filter([search_key($name), search_key($kana)], fn($k) => $k !== ''));
        if (!$keys) {
            return null;
        }
        $tel = digits_only($phone);
        // 名前の索引は1回の受け取りにつき1回だけ作る（患者が多いと、回答ごとに全員の名前を整えると時間切れになるため）
        if (self::$nameIndex === null) {
            self::$nameIndex = [];
            foreach (self::patients() as $p) {
                if (!empty($p['deleted'])) {
                    continue;
                }
                foreach ([$p['name'], $p['kana'] ?? '', $p['nameAlt'] ?? ''] as $x) {
                    if ($x !== '') {
                        self::$nameIndex[search_key($x)][$p['id']] = true;
                    }
                }
            }
        }
        $ids = [];
        foreach ($keys as $k) {
            $ids += self::$nameIndex[$k] ?? [];
        }
        $hits = [];
        foreach (array_keys($ids) as $id) {
            $p = self::patients()[$id] ?? null;
            if (!$p || !empty($p['deleted'])) {
                continue;
            }
            // 初診の方は M3 のカルテ番号も患者の電話・生年月日もまだないことがある（Air から取り込んだばかりなど）。
            // そのときは、その方の予約に付いた予約申請（LINE）の電話・生年月日でも照合する
            [$births, $tels] = self::patientContacts($p);
            if (($birthDate !== null && in_array($birthDate, $births, true)) || (strlen($tel) >= 10 && in_array($tel, $tels, true))) {
                $hits[] = $p['id'];
            }
        }
        if (count($hits) === 1) {
            return $hits[0];
        }
        // 院長の決定（案A）：電話・生年月日で決まらなくても、氏名（かフリガナ）の合う患者が1人だけで、
        // 電話・生年月日が食い違わず（空欄は可）、問診票の日付の前後14日にその患者の予約があれば結びつける
        if ($hits || count($ids) !== 1 || $submittedAt === null) {
            return null;
        }
        $p = self::patients()[array_key_first($ids)] ?? null;
        if (!$p || !empty($p['deleted'])) {
            return null;
        }
        $pt = digits_only((string) ($p['phone'] ?? ''));
        if (($pt !== '' && strlen($tel) >= 10 && $pt !== $tel) || (!empty($p['birthDate']) && $birthDate !== null && $p['birthDate'] !== $birthDate)) {
            return null;
        }
        $qt = strtotime(str_replace('/', '-', substr($submittedAt, 0, 10)) . ' 00:00:00');
        if ($qt === false) {
            return null;
        }
        foreach (self::reservationsOf($p['id']) as $r) {
            $rt = strtotime(clinic_date_of($r['startAt']) . ' 00:00:00');
            if ($rt !== false && abs($rt - $qt) <= 14 * 86400) {
                return $p['id'];
            }
        }
        return null;
    }

    /** 患者の生年月日・電話（数字だけ）の候補：患者の欄と、予約に付いた予約申請の内容 */
    private static function patientContacts(array $p): array
    {
        $births = array_values(array_filter([(string) ($p['birthDate'] ?? '')]));
        $tels = array_values(array_filter([digits_only((string) ($p['phone'] ?? ''))]));
        $rids = [];
        foreach (self::reservationsOf($p['id']) as $r) {
            // 予約申請IDは申請IDの欄か、予約メモ（Air の予約メモから取り込んだもの）にある
            $text = ($r['requestId'] ?? '') . ' ' . strip_tags((string) ($r['memo'] ?? ''));
            if (preg_match_all('/R\d{14}[0-9A-F]{8}/i', $text, $m)) {
                foreach ($m[0] as $x) {
                    $rids[strtoupper($x)] = true;
                }
            }
        }
        foreach (array_slice(array_keys($rids), 0, 10) as $rid) {
            $rec = Intake::record($rid);
            $f = is_array($rec) && is_array($rec['intake'] ?? null) ? $rec['intake'] : [];
            // 申請の氏名・カナがこの患者と合うときだけ使う（申請IDの入れ間違いで別の人の電話を使わないため）
            $key = fn($x) => search_key(fold_name_variants((string) $x));
            $same = fn($a, $b) => $a !== '' && $a === $b;
            if (!$same($key($f['name'] ?? ''), $key($p['name'])) && !$same($key($f['kana'] ?? ''), $key($p['kana'] ?? '')) && !$same($key($f['kana'] ?? ''), $key($p['name']))) {
                continue;
            }
            if (($b = (string) ($f['birthDate'] ?? '')) !== '') {
                $births[] = $b;
            }
            if (($t = digits_only((string) ($f['phone'] ?? ''))) !== '') {
                $tels[] = $t;
            }
        }
        // 患者に生年月日があるのに申請と違うときは、申請の生年月日は使わない
        if (!empty($p['birthDate'])) {
            $births = [$p['birthDate']];
        }
        return [array_values(array_unique($births)), array_values(array_unique($tels))];
    }

    /** @param array<string, string> $forced 回答の key => 患者ID（LINE で本人確認済みの回答は、名前で探さずにその患者へ結びつける） */
    public static function receiveQuestionnaires(array $responses, array $forced = []): array
    {
        self::init();
        return Db::i()->transaction(function () use ($responses, $forced) {
            $known = [];
            foreach (Db::i()->all('questionnaire') as $q) {
                $known[$q['key']] = true;
            }
            $out = ['received' => 0, 'matched' => 0, 'unmatched' => 0, 'duplicates' => 0];
            foreach ($responses as $r) {
                $key = js_trim($r['key']);
                if (isset($known[$key])) {
                    $out['duplicates']++;
                    continue;
                }
                $known[$key] = true;
                $birthDate = !empty($r['birthDate']) && is_date_string($r['birthDate']) ? $r['birthDate'] : null;
                $name = self::extLine($r['name'], 60);
                $name = $name !== '' ? $name : '（氏名なし）';
                $kana = self::extLine($r['kana'] ?? '', 60);
                $phone = self::extLine($r['phone'] ?? '', 30);
                $patientId = isset($forced[$key]) && isset(self::patients()[$forced[$key]]) ? $forced[$key] : self::matchQuestionnaire($name, $kana, $birthDate, $phone, (string) ($r['submittedAt'] ?? ''));
                $answers = [];
                foreach ($r['answers'] as $a) {
                    $qq = self::extLine($a['q'], 200);
                    $aa = self::extBlock($a['a'], 2000);
                    if ($qq !== '' && $aa !== '') {
                        $answers[] = ['q' => $qq, 'a' => $aa];
                    }
                }
                $q = [
                    'id' => 'qn-' . base_convert((string) (int) floor(microtime(true) * 1000), 10, 36) . '-' . bin2hex(random_bytes(4)),
                    'key' => $key,
                    'patientId' => $patientId,
                    'submittedAt' => self::extLine($r['submittedAt'], 40),
                    'name' => $name,
                    'kana' => $kana !== '' ? $kana : null,
                    'birthDate' => $birthDate,
                    'phone' => $phone !== '' ? $phone : null,
                ];
                foreach (['history', 'medications', 'allergies'] as $f) {
                    $v = self::extBlock($r[$f] ?? '', 2000);
                    $q[$f] = $v !== '' ? $v : null;
                }
                $q['answers'] = $answers;
                $q['receivedAt'] = now_iso();
                $q = drop_null($q);
                Db::i()->put('questionnaire', $q['id'], $q);
                if ($patientId) {
                    self::fillPatientFromQuestionnaire($patientId, $q);
                }
                $out['received']++;
                $patientId ? $out['matched']++ : $out['unmatched']++;
            }
            return $out;
        });
    }

    private static function sortQuestionnaires(array $list): array
    {
        usort($list, fn($a, $b) => strcmp($b['submittedAt'], $a['submittedAt']) ?: strcmp($b['receivedAt'], $a['receivedAt']));
        return $list;
    }

    public static function listQuestionnaires(string $patientId): array
    {
        self::init();
        return self::sortQuestionnaires(array_values(array_filter(
            Db::i()->where('questionnaire', 'k2', $patientId),
            fn($q) => ($q['patientId'] ?? null) === $patientId && empty($q['deleted']),
        )));
    }

    /** 問診票の受付日（送り元の回答日時。読めなければ受け取った日）。YYYY-MM-DD */
    public static function questionnaireDay(array $q): string
    {
        $day = str_replace('/', '-', js_slice((string) ($q['submittedAt'] ?? ''), 10));
        if (!preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', $day)) {
            $day = clinic_date_of((string) ($q['receivedAt'] ?? ''));
        }
        [$y, $m, $d] = array_map('intval', explode('-', $day) + [0, 0, 0]);
        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    /**
     * 問診票の一覧（スタッフ全員が見る）。期間（受付日・両端を含む）と、氏名・フリガナ・電話・診察券番号で絞る。新しい順に最大 $limit 件。
     * 一覧には回答の全文を載せない（開いたときに getQuestionnaireView で読む）
     */
    public static function searchQuestionnaires(string $from, string $to, string $query = '', int $limit = 500): array
    {
        self::init();
        if (!is_date_string($from) || !is_date_string($to) || $from > $to) {
            throw new StoreError('invalid', '期間を正しく選んでください');
        }
        $norm = fn(string $s) => mb_convert_kana(preg_replace('/[\s　]+/u', '', mb_strtolower($s)), 'KVC');
        $q = $norm($query);
        $digits = preg_replace('/\D/', '', $query);
        $patients = self::patients();
        $items = [];
        foreach (Db::i()->all('questionnaire') as $r) {
            if (!empty($r['deleted'])) {
                continue;
            }
            $day = self::questionnaireDay($r);
            if ($day < $from || $day > $to) {
                continue;
            }
            $p = !empty($r['patientId']) ? ($patients[$r['patientId']] ?? null) : null;
            if ($q !== '') {
                $hit = str_contains($norm((string) ($r['name'] ?? '')), $q) || str_contains($norm((string) ($r['kana'] ?? '')), $q)
                    || ($p && (str_contains($norm((string) $p['name']), $q) || str_contains($norm((string) ($p['kana'] ?? '')), $q)));
                if (!$hit && strlen($digits) >= 3) {
                    $hit = str_contains(preg_replace('/\D/', '', (string) ($r['phone'] ?? '')), $digits)
                        || ($p && ((string) ($p['chartNo'] ?? '') === $digits || (string) ($p['m3ChartNo'] ?? '') === $digits));
                }
                if (!$hit) {
                    continue;
                }
            }
            $items[] = drop_null([
                'id' => $r['id'], 'day' => $day, 'submittedAt' => $r['submittedAt'] ?? '', 'name' => $r['name'] ?? '',
                'kana' => $r['kana'] ?? null, 'birthDate' => $r['birthDate'] ?? null, 'phone' => $r['phone'] ?? null,
                'patientId' => $p ? $r['patientId'] : null, 'patientName' => $p['name'] ?? null, 'chartNo' => $p['chartNo'] ?? null,
                'source' => str_starts_with((string) ($r['key'] ?? ''), 'liff-') ? 'line' : (str_starts_with((string) ($r['key'] ?? ''), 'web-') ? 'web' : 'form'),
            ]);
        }
        usort($items, fn($a, $b) => strcmp($b['day'], $a['day']) ?: strcmp((string) $b['submittedAt'], (string) $a['submittedAt']));
        return ['items' => array_slice($items, 0, $limit), 'total' => count($items)];
    }

    /** 問診票1件（回答の全文）と、結びついた患者の名前・診察券番号 */
    public static function getQuestionnaireView(string $id): array
    {
        self::init();
        $q = self::liveQuestionnaire($id);
        $p = !empty($q['patientId']) ? (self::patients()[$q['patientId']] ?? null) : null;
        return drop_null([...$q, 'patientName' => $p['name'] ?? null, 'chartNo' => $p['chartNo'] ?? null]);
    }

    public static function listUnmatchedQuestionnaires(): array
    {
        self::init();
        return self::sortQuestionnaires(array_values(array_filter(
            Db::i()->where('questionnaire', 'k2', ''),
            fn($q) => empty($q['patientId']) && empty($q['deleted']),
        )));
    }

    private static function liveQuestionnaire(string $id): array
    {
        $q = Db::i()->get('questionnaire', $id);
        if (!$q || !empty($q['deleted'])) {
            throw new StoreError('not_found', '問診票が見つかりません');
        }
        return $q;
    }

    public static function linkQuestionnaire(string $id, string $chartNo, ?array $by = null): array
    {
        self::init();
        $q = self::liveQuestionnaire($id);
        $no = js_trim($chartNo);
        $found = null;
        foreach ($no === '' ? [] : self::patients() as $p) {
            if (empty($p['deleted']) && $p['chartNo'] === $no) {
                $found = $p;
                break;
            }
        }
        if (!$found) {
            throw new StoreError('invalid', 'その診察券番号の患者が見つかりません');
        }
        $next = [...$q, 'patientId' => $found['id']];
        if ($by) {
            $next['linkedBy'] = $by;
        }
        Db::i()->put('questionnaire', $id, $next);
        if ($by) {
            Auth::audit($by, '問診票を患者に結びつけ', $found['id']);
        }
        self::fillPatientFromQuestionnaire($found['id'], $next);
        return $next;
    }

    /** 結びついている問診票を、患者の空いている欄へ写し直す（写す仕組みより前に結びついた回答のため。何度実行しても重ならない） */
    // ---- M3 の患者一覧との照合（漢字の氏名を補う） ----
    // 7万件の CSV はブラウザの中だけで読み、ここへは「照合できた患者の番号と補う値」だけが届く

    private const HAS_KANJI = '/\p{Han}/u';

    /** 氏名に漢字がない患者（Airリザーブからカタカナで入った人など）の、照合に使う欄だけ */
    public static function m3FillCandidates(): array
    {
        self::init();
        $out = [];
        foreach (self::patients() as $p) {
            if (!empty($p['deleted']) || preg_match(self::HAS_KANJI, $p['name'])) {
                continue;
            }
            $out[] = array_filter([
                'id' => $p['id'], 'name' => $p['name'], 'kana' => $p['kana'] ?? '', 'birthDate' => $p['birthDate'] ?? null,
                'phone' => $p['phone'] ?? null, 'chartNo' => $p['chartNo'] ?? '', 'm3ChartNo' => $p['m3ChartNo'] ?? null,
            ], fn($v) => $v !== null);
        }
        return $out;
    }

    /**
     * 照合できた患者へ漢字の氏名を入れる。サーバーでも決まりを確かめ直す：
     * 今の氏名に漢字がなく、新しい氏名に漢字があるときだけ氏名を書き換え、ほかの欄は空のときだけ埋める。
     * もとのカタカナの氏名は、フリガナが空ならフリガナへ残す
     */
    public static function applyM3Fill(array $items, array $by): array
    {
        self::init();
        $updated = 0;
        Db::i()->transaction(function () use ($items, &$updated) {
            foreach ($items as $it) {
                $cur = self::patients()[$it['id']] ?? null;
                if (!$cur || !empty($cur['deleted']) || preg_match(self::HAS_KANJI, $cur['name']) || !preg_match(self::HAS_KANJI, $it['name'] ?? '')) {
                    continue;
                }
                $wanted = ['name' => $it['name']];
                if (($cur['kana'] ?? '') === '') {
                    $wanted['kana'] = ($it['kana'] ?? '') !== '' ? $it['kana'] : $cur['name'];
                }
                foreach (['birthDate', 'phone', 'm3ChartNo'] as $k) {
                    if (($cur[$k] ?? '') === '' && ($it[$k] ?? '') !== '') {
                        $wanted[$k] = $it[$k];
                    }
                }
                $ok = [];
                foreach ($wanted as $k => $v) {
                    try {
                        self::patientFields([$k => $v], $cur['id']);
                        $ok[$k] = $v;
                    } catch (StoreError) {
                        // 形の合わない値・ほかの患者と重なる番号は入れない
                    }
                }
                if (!isset($ok['name'])) {
                    continue;
                }
                self::updatePatient($cur['id'], [...$ok, 'version' => $cur['version']], ['id' => 'm3-match', 'name' => 'M3照合']);
                $updated++;
            }
        });
        Auth::audit($by, "M3の患者一覧と照合して漢字の氏名を追加（{$updated}名）");
        return ['updated' => $updated, 'skipped' => count($items) - $updated];
    }

    /** M3 の患者一覧（CSV）で未確認の問診票を照合するための材料（画面の中で照合する。院長・管理者） */
    public static function m3QuestionnaireCandidates(): array
    {
        self::init();
        $qs = [];
        foreach (Db::i()->where('questionnaire', 'k2', '') as $q) {
            if (empty($q['patientId']) && empty($q['deleted'])) {
                $qs[] = array_filter(['id' => $q['id'], 'name' => $q['name'], 'kana' => $q['kana'] ?? null, 'birthDate' => $q['birthDate'] ?? null, 'phone' => $q['phone'] ?? null], fn($v) => $v !== null);
            }
        }
        $ps = [];
        foreach (self::patients() as $p) {
            if (empty($p['deleted'])) {
                $ps[] = array_filter([
                    'id' => $p['id'], 'name' => $p['name'], 'kana' => $p['kana'] ?? '', 'nameAlt' => $p['nameAlt'] ?? null, 'birthDate' => $p['birthDate'] ?? null, 'phone' => $p['phone'] ?? null,
                    'chartNo' => $p['chartNo'] ?? '', 'm3ChartNo' => $p['m3ChartNo'] ?? null,
                ], fn($v) => $v !== null);
            }
        }
        return ['questionnaires' => $qs, 'patients' => $ps];
    }

    /**
     * M3 の患者一覧で特定できた問診票を結びつける。items：{questionnaireId, m3ChartNo, patientId?（いる患者）| create?（M3 の行から新しく登録）}。
     * いる患者に M3 番号がなければ補う。新しく登録する前に、同じ M3 番号の患者がいればそちらへ結びつける
     */
    public static function applyM3Questionnaires(array $items, array $by): array
    {
        self::init();
        $out = ['linked' => 0, 'created' => 0, 'skipped' => 0];
        Db::i()->transaction(function () use ($items, $by, &$out) {
            foreach ($items as $it) {
                $q = Db::i()->get('questionnaire', (string) $it['questionnaireId']);
                if (!$q || !empty($q['deleted']) || !empty($q['patientId'])) {
                    $out['skipped']++;
                    continue;
                }
                $m3 = js_trim(normalize_width((string) ($it['m3ChartNo'] ?? '')));
                $pid = null;
                if (!empty($it['patientId'])) {
                    $p = self::patients()[$it['patientId']] ?? null;
                    $pid = $p && empty($p['deleted']) ? $p['id'] : null;
                }
                if ($pid === null && $m3 !== '') {
                    foreach (self::patients() as $p) {
                        if (empty($p['deleted']) && ($p['m3ChartNo'] ?? '') === $m3) {
                            $pid = $p['id'];
                            break;
                        }
                    }
                }
                if ($pid === null && is_array($it['create'] ?? null)) {
                    $c = $it['create'];
                    $fields = ['name' => (string) $c['name'], 'kana' => (string) ($c['kana'] ?? '')];
                    foreach (['birthDate', 'phone'] as $k) {
                        if (($c[$k] ?? '') !== '') {
                            $fields[$k] = (string) $c[$k];
                        }
                    }
                    if ($m3 !== '') {
                        $fields['m3ChartNo'] = $m3;
                    }
                    try {
                        $pid = self::createPatient($fields, $by)['id'];
                        $out['created']++;
                    } catch (StoreError) {
                        $out['skipped']++;
                        continue;
                    }
                }
                if ($pid === null) {
                    $out['skipped']++;
                    continue;
                }
                // 新しく登録したときは、登録の自動照合でもう結びついていることがある
                $q = Db::i()->get('questionnaire', $q['id']);
                if (empty($q['patientId'])) {
                    $next = [...$q, 'patientId' => $pid, 'linkedBy' => ['id' => 'm3-match', 'name' => 'M3照合']];
                    Db::i()->put('questionnaire', $q['id'], $next);
                    self::fillPatientFromQuestionnaire($pid, $next);
                }
                $cur = self::patients()[$pid];
                if ($m3 !== '' && ($cur['m3ChartNo'] ?? '') === '') {
                    try {
                        self::patientFields(['m3ChartNo' => $m3], $pid);
                        self::updatePatient($pid, ['m3ChartNo' => $m3, 'version' => $cur['version']], ['id' => 'm3-match', 'name' => 'M3照合']);
                    } catch (StoreError) {
                        // ほかの患者と重なる番号は入れない
                    }
                }
                $out['linked']++;
            }
        });
        Auth::audit($by, "M3の患者一覧で未確認の問診票を照合（結びつけ{$out['linked']}件・新規登録{$out['created']}名）");
        return $out;
    }

    /**
     * 未確認（患者と結びついていない）の問診票を、受け取ったときと同じ照合でもう一度探して結びつける。
     * $onlyPatientId を渡すと、その患者に合うものだけ（患者の登録・更新のあと）。戻り値は結びつけた件数
     */
    public static function relinkUnmatchedQuestionnaires(?string $onlyPatientId = null, ?array $by = null): array
    {
        self::init();
        return Db::i()->transaction(function () use ($onlyPatientId, $by) {
            self::$nameIndex = null;
            $list = array_values(array_filter(Db::i()->where('questionnaire', 'k2', ''), fn($q) => empty($q['patientId']) && empty($q['deleted'])));
            usort($list, fn($a, $b) => strcmp((string) $a['submittedAt'], (string) $b['submittedAt']));
            $linked = 0;
            $patients = [];
            foreach ($list as $q) {
                $pid = self::matchQuestionnaire((string) $q['name'], (string) ($q['kana'] ?? ''), $q['birthDate'] ?? null, (string) ($q['phone'] ?? ''), (string) ($q['submittedAt'] ?? ''));
                if ($pid === null || ($onlyPatientId !== null && $pid !== $onlyPatientId)) {
                    continue;
                }
                $next = [...$q, 'patientId' => $pid, 'autoLinkedAt' => now_iso()];
                Db::i()->put('questionnaire', $q['id'], $next);
                self::fillPatientFromQuestionnaire($pid, $next);
                $linked++;
                $patients[$pid] = true;
            }
            if ($by && $linked) {
                Auth::audit($by, '未確認の問診票を照合し直して結びつけ', $onlyPatientId ?? "{$linked}件");
            }
            return ['checked' => count($list), 'linked' => $linked, 'patients' => count($patients)];
        });
    }

    public static function refillFromQuestionnaires(array $by): array
    {
        self::init();
        $qs = array_values(array_filter(Db::i()->all('questionnaire'), fn($q) => !empty($q['patientId']) && empty($q['deleted'])));
        usort($qs, fn($a, $b) => strcmp($a['submittedAt'], $b['submittedAt']));
        $changed = [];
        Db::i()->transaction(function () use ($qs, &$changed) {
            foreach ($qs as $q) {
                $before = self::patients()[$q['patientId']]['version'] ?? null;
                self::fillPatientFromQuestionnaire($q['patientId'], $q);
                if ((self::patients()[$q['patientId']]['version'] ?? null) !== $before) {
                    $changed[$q['patientId']] = true;
                }
            }
        });
        Auth::audit($by, '問診票を患者の基本情報へ写し直し（問診票' . count($qs) . '件・患者' . count($changed) . '名）');
        return ['questionnaires' => count($qs), 'patients' => count($changed)];
    }

    // 問診票の見出しの見分け
    private const Q_KNOWN = '/性別|タイムスタンプ|timestamp|回答日時|お名前|氏名|名前|フリガナ|ふりがな|カナ|生年月日|電話|既往|病歴|治療中の病気|かかっている病気|内服|服用|飲んでいる薬|お薬|アレルギー|住所|郵便番号|〒|メール|e-?mail/iu';
    private const Q_NONE = '/^(なし|無し|ない|無い|特になし|特に無し|特にない|特にありません|ありません|いいえ|no|none|n\/a|[-ー－―]+)[。．.]?$/iu';

    /**
     * アレルギーの回答から、施術で気をつけるものだけを拾う（院長の決定）：アルコール・外用薬・内服薬（薬の名前を含む）・化粧品成分・金属。
     * 無し・動物・花粉症などは拾わない。区切りは読点・カンマ・中黒・スラッシュ・改行
     */
    private static function pickAllergies(?string $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        $parts = preg_split('/[、,，・\/／\n]+/u', $v) ?: [];
        $keep = array_filter(array_map('js_trim', $parts), fn($x) => $x !== '' && preg_match('/アルコール|外用|内服|薬|化粧品|金属/u', $x));
        return implode('、', $keep);
    }

    /** 「なし」などの回答は写さない */
    private static function answered(?string $v): bool
    {
        return $v !== null && $v !== '' && !preg_match(self::Q_NONE, (string) preg_replace('/[\s　]/u', '', $v));
    }

    /**
     * 結びついた問診票の回答を患者の基本情報へ写す（院長の決定：患者の欄が空のときだけ）。
     * 住所・電話・メール → 連絡先情報、アレルギー → 注意事項、既往歴・内服歴、どれにも当てはまらない回答 → その他の問診票情報（日付付きで足す）
     */
    private static function fillPatientFromQuestionnaire(string $patientId, array $q): void
    {
        $cur = self::patients()[$patientId] ?? null;
        if (!$cur || !empty($cur['deleted'])) {
            return;
        }
        $find = function (string $re, ?string $not = null) use ($q): ?string {
            foreach ($q['answers'] as $x) {
                if (preg_match($re, $x['q']) && !($not && preg_match($not, $x['q']))) {
                    return $x['a'];
                }
            }
            return null;
        };
        $address = $find('/住所/u', '/メール|郵便/u');
        $postal = $find('/郵便番号|〒/u', '/メール/u');
        if ($address !== null && preg_match('/^〒?\s*([0-9０-９]{3}[-－ー‐]?[0-9０-９]{4})\s*/u', $address, $m)) {
            $postal = $postal ?: $m[1];
            $address = substr($address, strlen($m[0]));
        }
        $wanted = [];
        if (empty($cur['phone']) && !empty($q['phone'])) {
            $wanted['phone'] = $q['phone'];
        }
        if (empty($cur['birthDate']) && !empty($q['birthDate'])) {
            $wanted['birthDate'] = $q['birthDate'];
        }
        // メール（フォームの「メールアドレスを収集する」の列や、メールを聞く設問）。リマインドをメールで送るときに使う
        $mailAnswer = $find('/メール|e-?mail/iu');
        if (empty($cur['email']) && $mailAnswer !== null && preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', normalize_width($mailAnswer), $mm) && filter_var($mm[0], FILTER_VALIDATE_EMAIL)) {
            $wanted['email'] = $mm[0];
        }
        $sexAnswer = $find('/性別/u');
        if (empty($cur['sex']) && $sexAnswer !== null && self::sexOf($sexAnswer) !== null) {
            $wanted['sex'] = $sexAnswer;
        }
        if (empty($cur['postalCode']) && $postal) {
            $wanted['postalCode'] = $postal;
        }
        if (empty($cur['address']) && self::answered($address)) {
            $wanted['address'] = (string) preg_replace('/\s*\n\s*/u', ' ', $address);
        }
        if (empty($cur['history']) && self::answered($q['history'] ?? null)) {
            $wanted['history'] = $q['history'];
        }
        if (empty($cur['medications']) && self::answered($q['medications'] ?? null)) {
            $wanted['medications'] = $q['medications'];
        }
        // アルコール・外用・内服・化粧品成分・金属だけを注意事項に出す（院長の決定）
        $allergies = self::pickAllergies($q['allergies'] ?? null);
        if (empty($cur['cautionNote']) && self::answered($allergies)) {
            $wanted['caution'] = true;
            $wanted['cautionNote'] = js_slice('アレルギー：' . $allergies, 500);
        }
        // 以前に自動で写した「アレルギー：…」が手を加えられずに残っていれば、拾い直したものに直す
        $autoNote = js_slice('アレルギー：' . ($q['allergies'] ?? ''), 500);
        if (!empty($cur['cautionNote']) && !empty($q['allergies']) && $cur['cautionNote'] === $autoNote && $allergies !== $q['allergies']) {
            if (self::answered($allergies)) {
                $wanted['cautionNote'] = js_slice('アレルギー：' . $allergies, 500);
            } else {
                $wanted['cautionNote'] = '';
                $wanted['caution'] = false;
            }
        }
        $other = [];
        foreach ($q['answers'] as $x) {
            if (!preg_match(self::Q_KNOWN, $x['q']) && self::answered($x['a'])) {
                $other[] = "{$x['q']}：{$x['a']}";
            }
        }
        $block = '【問診票 ' . js_slice($q['submittedAt'], 10) . "】\n" . implode("\n", $other);
        $prev = $cur['questionnaireOther'] ?? '';
        // 同じ回答をもう一度写しても重ならないように（写し直しの操作のため）
        if ($other && !str_contains($prev, $block)) {
            $wanted['questionnaireOther'] = js_slice($prev !== '' ? "{$prev}\n\n{$block}" : $block, 8000);
        }
        // 形の合わない値（電話番号の形など）は、その項目だけ写さない
        $ok = [];
        foreach ($wanted as $k => $v) {
            try {
                self::patientFields([$k => $v], $patientId);
                $ok[$k] = $v;
            } catch (StoreError) {
                // 写さない
            }
        }
        if (!$ok) {
            return;
        }
        self::updatePatient($patientId, [...$ok, 'version' => $cur['version']], ['id' => 'questionnaire', 'name' => '問診票（自動取り込み）']);
    }

    public static function deleteQuestionnaire(string $id, ?array $by = null): void
    {
        self::init();
        $q = self::liveQuestionnaire($id);
        $deleted = ['at' => now_iso()];
        if ($by) {
            $deleted['by'] = $by;
        }
        Db::i()->put('questionnaire', $id, [...$q, 'deleted' => $deleted]);
        if ($by) {
            Auth::audit($by, '問診票を削除', $q['patientId'] ?? null);
        }
    }

    // ---- カルテ（施術記録） ----

    /** 入力を検査して、保存する項目にそろえる（空の項目は持たない） */
    private static function chartFields(array $input, ?array $cur = null): array
    {
        $pick = fn(string $k) => array_key_exists($k, $input) ? $input[$k] : ($cur[$k] ?? '');
        $out = [
            'treatment' => self::checkText('施術名', $input['treatment'] ?? $cur['treatment'] ?? '', 120, true),
            'drugs' => array_map(function ($d) {
                $o = ['name' => self::checkText('薬剤名', $d['name'], 80, true)];
                $lot = self::checkText('ロット番号', $d['lot'] ?? '', 40, false);
                $amount = self::checkText('使用量', $d['amount'] ?? '', 40, false);
                if ($lot !== '') {
                    $o['lot'] = $lot;
                }
                if ($amount !== '') {
                    $o['amount'] = $amount;
                }
                return $o;
            }, $input['drugs'] ?? $cur['drugs'] ?? []),
        ];
        $vals = [
            'area' => self::checkText('部位', $pick('area'), 200, false),
            'settings' => self::checkNote('条件', $pick('settings'), 1000),
            'anesthesia' => self::checkText('麻酔', $pick('anesthesia'), 100, false),
            'findings' => self::checkNote('所見・経過', $pick('findings'), 8000),
            'nextPlan' => self::checkText('次回の予定', $pick('nextPlan'), 200, false),
            'operator' => self::checkText('施術者', $pick('operator'), 60, false),
        ];
        foreach ($vals as $k => $v) {
            if ($v !== '') {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    public static function listCharts(string $patientId): array
    {
        self::init();
        $out = array_values(array_filter(
            Db::i()->where('chart', 'k2', $patientId),
            fn($c) => $c['patientId'] === $patientId && empty($c['deleted']),
        ));
        usort($out, fn($a, $b) => strcmp($b['date'], $a['date']) ?: strcmp($a['createdAt'], $b['createdAt']));
        return $out;
    }

    private static function liveChart(string $id): array
    {
        $c = Db::i()->get('chart', $id);
        if (!$c || !empty($c['deleted'])) {
            throw new StoreError('not_found', 'カルテが見つかりません');
        }
        return $c;
    }

    public static function createChart(string $patientId, array $input, ?array $by = null): array
    {
        self::init();
        $p = self::patient($patientId);
        if (!empty($p['deleted'])) {
            throw new StoreError('invalid', '削除された患者にはカルテを作成できません');
        }
        if (!empty($input['reservationId'])) {
            $r = Db::i()->get('reservation', $input['reservationId']);
            if (!$r || $r['patientId'] !== $patientId) {
                throw new StoreError('invalid', '予約が見つかりません');
            }
        }
        $c = [
            'id' => 'chart-' . base_convert((string) (int) floor(microtime(true) * 1000), 10, 36) . '-' . bin2hex(random_bytes(4)),
            'patientId' => $patientId,
            'date' => $input['date'],
        ];
        if (!empty($input['reservationId'])) {
            $c['reservationId'] = $input['reservationId'];
        }
        $c += self::chartFields($input);
        $c['createdAt'] = now_iso();
        if ($by) {
            $c['createdBy'] = $by;
        }
        $c['version'] = 1;
        Db::i()->put('chart', $c['id'], $c);
        if ($by) {
            Auth::audit($by, "カルテを記入（{$c['date']} {$c['treatment']}）", $patientId);
        }
        return $c;
    }

    public static function updateChart(string $id, array $input, ?array $by = null): array
    {
        self::init();
        $cur = self::liveChart($id);
        if ($cur['version'] !== $input['version']) {
            throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
        }
        $next = ['id' => $cur['id'], 'patientId' => $cur['patientId'], 'date' => $input['date'] ?? $cur['date']];
        if (!empty($cur['reservationId'])) {
            $next['reservationId'] = $cur['reservationId'];
        }
        $next += self::chartFields($input, $cur);
        $next['createdAt'] = $cur['createdAt'];
        if (!empty($cur['createdBy'])) {
            $next['createdBy'] = $cur['createdBy'];
        }
        $next['updatedAt'] = now_iso();
        if ($by) {
            $next['updatedBy'] = $by;
        }
        $next['version'] = $cur['version'] + 1;
        Db::i()->put('chart', $id, $next);
        if ($by) {
            Auth::audit($by, "カルテを変更（{$next['date']} {$next['treatment']}）", $next['patientId']);
        }
        return $next;
    }

    /** カルテの削除：書いた本人か、管理操作のできるスタッフだけ */
    public static function deleteChart(string $id, int $version, array $staff): array
    {
        self::init();
        $cur = self::liveChart($id);
        if (!$staff['canManage'] && ($cur['createdBy']['id'] ?? null) !== $staff['id']) {
            throw new AuthError('forbidden', '作成者本人か、管理操作を許可されたスタッフのみ削除できます');
        }
        if ($cur['version'] !== $version) {
            throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
        }
        $actor = Auth::actorOf($staff);
        $next = [...$cur, 'deleted' => ['at' => now_iso(), 'by' => $actor], 'version' => $cur['version'] + 1];
        Db::i()->put('chart', $id, $next);
        Auth::audit($actor, "カルテを削除（{$cur['date']} {$cur['treatment']}）", $cur['patientId']);
        return $next;
    }

    public static function mergePatients(array $input, ?array $by = null): array
    {
        return Db::i()->transaction(function () use ($input, $by) {
            [$keep, $dup] = self::mergeTargets($input['keepId'], $input['dupId']);
            if ($keep['version'] !== $input['keepVersion'] || $dup['version'] !== $input['dupVersion']) {
                throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
            }
            $mismatch = self::identityMismatch($keep, $dup);
            if ($mismatch) {
                throw new StoreError('invalid', '姓名・セイメイ・生年月日がすべて一致する患者だけ統合できます（一致しない項目：' . implode('・', $mismatch) . '）');
            }
            $at = now_iso();
            $preview = self::previewMerge($keep['id'], $dup['id']);
            $db = Db::i();
            // 取り消せるように、動かしたものと統合前の統合先を控えておく（mergeUndo）
            $moved = ['reservation' => [], 'visitNote' => [], 'file' => [], 'consent' => [], 'estimate' => [], 'questionnaire' => [], 'chart' => []];

            foreach (self::reservationsOf($dup['id']) as $r) {
                $moved['reservation'][] = $r['id'];
                $n = [...$r, 'patientId' => $keep['id'], 'version' => $r['version'] + 1, 'updatedAt' => $at];
                if ($by) {
                    $n['updatedBy'] = $by;
                }
                self::putReservation($n);
            }
            foreach (self::notesOf($dup['id']) as $n) {
                $db->delete('visitNote', self::noteKey($dup['id'], $n['date']));
                $k = self::noteKey($keep['id'], $n['date']);
                $mine = $db->get('visitNote', $k);
                $moved['visitNote'][] = ['date' => $n['date'], 'dup' => $n, 'keepBefore' => $mine ?: null];
                if ($mine) {
                    $merged = [
                        ...$mine,
                        'note' => implode("\n", array_filter([$mine['note'], $n['note'] !== '' ? "（統合元 診察券{$dup['chartNo']}の記録）\n{$n['note']}" : ''])),
                        'skincare' => array_values(array_unique([...$mine['skincare'], ...$n['skincare']])),
                        'version' => $mine['version'] + 1,
                        'updatedAt' => $at,
                    ];
                    if ($by) {
                        $merged['updatedBy'] = $by;
                    }
                } else {
                    $merged = [...$n, 'patientId' => $keep['id'], 'version' => $n['version'] + 1, 'updatedAt' => $at];
                }
                $db->put('visitNote', $k, $merged);
            }

            // 写真・同意書などのファイルと見積書を移す
            foreach ($db->where('file', 'k2', $dup['id']) as $f) {
                if ($f['patientId'] === $dup['id']) {
                    $moved['file'][] = $f['id'];
                    $db->put('file', $f['id'], [...$f, 'patientId' => $keep['id']]);
                }
            }
            foreach ($db->where('consent', 'k2', $dup['id']) as $c) {
                if ($c['patientId'] === $dup['id']) {
                    $moved['consent'][] = $c['id'];
                    $db->put('consent', $c['id'], [...$c, 'patientId' => $keep['id']]);
                }
            }
            foreach ($db->where('estimate', 'k2', $dup['id']) as $e) {
                if ($e['patientId'] === $dup['id']) {
                    $moved['estimate'][] = $e['id'];
                    $ne = [...$e, 'patientId' => $keep['id'], 'version' => $e['version'] + 1, 'updatedAt' => $at];
                    if ($by) {
                        $ne['updatedBy'] = $by;
                    }
                    $db->put('estimate', $e['id'], $ne);
                }
            }
            foreach ($db->where('questionnaire', 'k2', $dup['id']) as $q) {
                if (($q['patientId'] ?? null) === $dup['id']) {
                    $moved['questionnaire'][] = $q['id'];
                    $db->put('questionnaire', $q['id'], [...$q, 'patientId' => $keep['id']]);
                }
            }
            foreach ($db->where('chart', 'k2', $dup['id']) as $c) {
                if ($c['patientId'] === $dup['id']) {
                    $moved['chart'][] = $c['id'];
                    $nc = [...$c, 'patientId' => $keep['id'], 'version' => $c['version'] + 1, 'updatedAt' => $at];
                    if ($by) {
                        $nc['updatedBy'] = $by;
                    }
                    $db->put('chart', $c['id'], $nc);
                }
            }

            $next = $keep;
            foreach (self::FILLABLE as $f) {
                if (empty($next[$f]) && !empty($dup[$f])) {
                    $next[$f] = $dup[$f];
                }
            }
            if (empty($next['nameAlt']) && search_key($dup['name']) !== search_key($keep['name'])) {
                $next['nameAlt'] = $dup['name'];
            }
            if (empty($next['lineUserId']) && !empty($dup['lineUserId'])) {
                $next['lineUserId'] = $dup['lineUserId'];
            }
            $next['caution'] = (!empty($keep['caution']) || !empty($dup['caution'])) ? true : null;
            $next['cautionNote'] = implode("\n", array_filter([$keep['cautionNote'] ?? '', $dup['cautionNote'] ?? ''])) ?: null;
            $next['memo'] = implode("\n", array_filter([$keep['memo'] ?? '', !empty($dup['memo']) ? "（統合元 診察券{$dup['chartNo']}）{$dup['memo']}" : ''])) ?: null;
            $next['history'] = implode("\n", array_filter([$keep['history'] ?? '', $dup['history'] ?? ''])) ?: null;
            $next['medications'] = implode("\n", array_filter([$keep['medications'] ?? '', $dup['medications'] ?? ''])) ?: null;
            $next['questionnaireOther'] = implode("\n\n", array_filter([$keep['questionnaireOther'] ?? '', $dup['questionnaireOther'] ?? ''])) ?: null;
            $next['version'] = $keep['version'] + 1;
            $next['updatedAt'] = $at;
            self::putPatient(drop_null($next));

            $deleted = ['at' => $at, 'reason' => "重複のため 診察券{$keep['chartNo']}（{$keep['name']}）に統合"];
            if ($by) {
                $deleted['by'] = $by;
            }
            $db->put('mergeUndo', $dup['id'], drop_null(['at' => $at, 'keepBefore' => $keep, 'keepAfter' => drop_null($next), 'lineUserId' => $dup['lineUserId'] ?? null, 'moved' => $moved]));
            $d = [...$dup, 'deleted' => $deleted, 'mergedInto' => $keep['id'], 'version' => $dup['version'] + 1, 'updatedAt' => $at];
            // LINEの紐付けは統合先へ移した（または統合先のものを残した）ので外す
            unset($d['lineUserId']);
            self::putPatient($d);

            $detail = array_filter([
                "予約{$preview['reservations']}件",
                "記録{$preview['visitNotes']}日分",
                $preview['filledFields'] ? '空欄を補完（' . implode('・', $preview['filledFields']) . '）' : null,
                $preview['lineConflict'] ? 'LINEは統合先の紐付けを残した' : null,
            ]);
            self::recordChange($keep['id'], ["診察券{$dup['chartNo']}（{$dup['name']}）を統合：" . implode('、', $detail)], $at, $by, "重複患者を統合（統合元 {$dup['id']}）");
            self::recordChange($dup['id'], ["診察券{$keep['chartNo']}（{$keep['name']}）へ統合"], $at, $by, "統合先へまとめた（統合先 {$keep['id']}）");
            return self::patients()[$keep['id']];
        });
    }

    /**
     * 統合を取り消す：統合元（dup）を元に戻し、移した予約・記録・ファイルなどを返し、統合先に補った欄を元に戻す。
     * 統合のときの控え（mergeUndo）があればそれで正確に戻す。古い統合で控えがなければ、統合の時刻・統合前のバックアップ・
     * 統合で書き足した印から見分ける（見分けられないものは統合先に残し、notes で知らせる）
     */
    public static function unmergePatient(string $dupId, int $version, ?array $by = null): array
    {
        return Db::i()->transaction(function () use ($dupId, $version, $by) {
            $dup = self::patient($dupId);
            if (empty($dup['mergedInto'])) {
                throw new StoreError('invalid', 'この患者は統合されていません');
            }
            if ($dup['version'] !== $version) {
                throw new StoreError('version_conflict', '他の端末で先に更新されました。画面を開き直してください');
            }
            $keep = self::patients()[$dup['mergedInto']] ?? null;
            if (!$keep || !empty($keep['deleted'])) {
                throw new StoreError('invalid', '統合先の患者が削除（または別の患者へ統合）されているため取り消せません。先に統合先を元に戻してください');
            }
            foreach (self::patients() as $p) {
                if ($p['id'] !== $dupId && empty($p['deleted']) && $dup['chartNo'] !== '' && $p['chartNo'] === $dup['chartNo']) {
                    throw new StoreError('invalid', '同じ診察券番号の患者がいるため取り消せません');
                }
            }
            $db = Db::i();
            $u = $db->get('mergeUndo', $dupId) ?? self::guessMergeUndo($dup, $keep);
            $at = now_iso();
            $count = ['reservation' => 0, 'visitNote' => 0, 'file' => 0, 'consent' => 0, 'estimate' => 0, 'questionnaire' => 0, 'chart' => 0];
            $stampBy = function (array $x) use ($by, $at): array {
                $x['version'] = ($x['version'] ?? 0) + 1;
                $x['updatedAt'] = $at;
                if ($by) {
                    $x['updatedBy'] = $by;
                }
                return $x;
            };

            foreach (['reservation', 'file', 'consent', 'estimate', 'questionnaire', 'chart'] as $kind) {
                foreach (array_unique($u['moved'][$kind] ?? []) as $id) {
                    $x = $db->get($kind, $id);
                    if (!$x || ($x['patientId'] ?? null) !== $keep['id']) {
                        continue;
                    }
                    $n = [...$x, 'patientId' => $dupId];
                    $db->put($kind, $id, in_array($kind, ['reservation', 'estimate', 'chart'], true) ? $stampBy($n) : $n);
                    $count[$kind]++;
                }
            }
            foreach ($u['moved']['visitNote'] ?? [] as $e) {
                $kk = self::noteKey($keep['id'], $e['date']);
                $cur = $db->get('visitNote', $kk);
                if ($e['keepBefore'] === null) {
                    // まるごと移した日の記録は、そのまま返す
                    if ($cur && $cur['patientId'] === $keep['id']) {
                        $db->delete('visitNote', $kk);
                        $db->put('visitNote', self::noteKey($dupId, $e['date']), $stampBy([...$cur, 'patientId' => $dupId]));
                        $count['visitNote']++;
                    }
                    continue;
                }
                // 同じ日に両方の記録があって書き足した日は、統合先を統合前に戻し、統合元の記録を作り直す
                if ($cur) {
                    $db->put('visitNote', $kk, $stampBy([...$e['keepBefore'], 'version' => $cur['version']]));
                }
                $db->put('visitNote', self::noteKey($dupId, $e['date']), $stampBy([...$e['dup'], 'patientId' => $dupId]));
                $count['visitNote']++;
            }

            // 統合先：統合で変わった欄のうち、その後に書き換えていないものだけ統合前に戻す
            $before = $u['keepBefore'];
            $after = $u['keepAfter'];
            $next = $keep;
            $restored = [];
            foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $k) {
                if (in_array($k, ['id', 'version', 'updatedAt', 'createdAt', 'deleted', 'mergedInto', 'chartNo', 'name'], true)) {
                    continue;
                }
                $b = $before[$k] ?? null;
                $a = $after[$k] ?? null;
                if ($a === $b || ($keep[$k] ?? null) !== $a) {
                    continue;
                }
                if ($b === null) {
                    unset($next[$k]);
                } else {
                    $next[$k] = $b;
                }
                $restored[] = self::FIELD_LABEL[$k] ?? $k;
            }
            $next['version'] = $keep['version'] + 1;
            $next['updatedAt'] = $at;
            self::putPatient($next);

            $d = $dup;
            unset($d['deleted'], $d['mergedInto']);
            $line = $u['lineUserId'] ?? null;
            if ($line) {
                $taken = false;
                foreach (self::patients() as $p) {
                    if ($p['id'] !== $dupId && ($p['lineUserId'] ?? null) === $line) {
                        $taken = true;
                    }
                }
                if (!$taken) {
                    $d['lineUserId'] = $line;
                }
            }
            $d['version'] = $dup['version'] + 1;
            $d['updatedAt'] = $at;
            self::putPatient($d);
            $db->delete('mergeUndo', $dupId);

            $detail = array_filter([
                "予約{$count['reservation']}件",
                "記録{$count['visitNote']}日分",
                $count['file'] ? "ファイル{$count['file']}件" : null,
                $count['consent'] ? "同意書{$count['consent']}件" : null,
                $count['estimate'] ? "見積書{$count['estimate']}件" : null,
                $count['chart'] ? "カルテ{$count['chart']}件" : null,
                $count['questionnaire'] ? "問診票{$count['questionnaire']}件" : null,
                $restored ? '補った欄を戻した（' . implode('・', $restored) . '）' : null,
            ]);
            self::recordChange($keep['id'], ["診察券{$dup['chartNo']}（{$dup['name']}）との統合を取り消し：" . implode('、', $detail) . 'を返した'], $at, $by, "患者の統合を取り消し（統合元 {$dupId}）");
            self::recordChange($dupId, ["診察券{$keep['chartNo']}（{$keep['name']}）との統合を取り消し"], $at, $by, "患者の統合を取り消し（統合先 {$keep['id']}）");
            return ['patient' => $d, 'counts' => $count, 'notes' => $u['notes'] ?? []];
        });
    }

    /** 控え（mergeUndo）のない古い統合の取り消し方を、統合の時刻・統合前のバックアップ・書き足した印から組み立てる */
    private static function guessMergeUndo(array $dup, array $keep): array
    {
        $db = Db::i();
        $at = $dup['deleted']['at'];
        $chart = $dup['chartNo'];
        $notes = [];
        $bk = $db->latestBackupBefore($at);
        $bkKeep = $bk ? ($db->readBackup($bk['file'], 'patient', null, $keep['id'])[$keep['id']] ?? null) : null;
        $bkDup = $bk ? ($db->readBackup($bk['file'], 'patient', null, $dup['id'])[$dup['id']] ?? null) : null;
        $moved = ['reservation' => [], 'visitNote' => [], 'file' => [], 'consent' => [], 'estimate' => [], 'questionnaire' => [], 'chart' => []];

        // 統合前のバックアップに統合元の持ち物として載っているもの
        if ($bk) {
            foreach (['reservation', 'file', 'consent', 'estimate', 'questionnaire', 'chart'] as $kind) {
                foreach ($db->readBackup($bk['file'], $kind, $dup['id']) as $id => $x) {
                    if (($x['patientId'] ?? null) === $dup['id']) {
                        $moved[$kind][$id] = true;
                    }
                }
            }
        }
        // 統合のときに書き換えたもの（更新時刻が統合の時刻と同じ）
        foreach (['reservation', 'estimate', 'chart'] as $kind) {
            foreach ($db->where($kind, 'k2', $keep['id']) as $id => $x) {
                if (($x['patientId'] ?? null) === $keep['id'] && ($x['updatedAt'] ?? '') === $at) {
                    $moved[$kind][$id] = true;
                }
            }
        }
        $dupDates = [];
        $keepDates = [];
        foreach (self::reservationsOf($keep['id']) as $r) {
            if (isset($moved['reservation'][$r['id']])) {
                $dupDates[clinic_date_of($r['startAt'])] = true;
            } else {
                $keepDates[clinic_date_of($r['startAt'])] = true;
            }
        }
        // 日ごとの記録
        $uncertain = 0;
        $mixedSkincare = 0;
        foreach (self::notesOf($keep['id']) as $n) {
            if (($n['updatedAt'] ?? '') !== $at) {
                continue;
            }
            $date = $n['date'];
            $marker = "（統合元 診察券{$chart}の記録）\n";
            $pos = strpos($n['note'], $marker);
            $bkKeepNote = $bk ? ($db->readBackup($bk['file'], 'visitNote', null, self::noteKey($keep['id'], $date))[self::noteKey($keep['id'], $date)] ?? null) : null;
            $bkDupNote = $bk ? ($db->readBackup($bk['file'], 'visitNote', null, self::noteKey($dup['id'], $date))[self::noteKey($dup['id'], $date)] ?? null) : null;
            if ($pos !== false || $bkKeepNote) {
                $keepNote = $pos === false ? $n['note'] : substr($n['note'], 0, max(0, $pos - 1));
                $dupNote = $pos === false ? ($bkDupNote['note'] ?? '') : substr($n['note'], $pos + strlen($marker));
                $moved['visitNote'][] = [
                    'date' => $date,
                    'keepBefore' => [...$n, 'note' => $keepNote, 'skincare' => $bkKeepNote['skincare'] ?? $n['skincare']],
                    'dup' => [...$n, 'patientId' => $dup['id'], 'note' => $dupNote, 'skincare' => $bkDupNote['skincare'] ?? []],
                ];
                if (!$bkDupNote && $n['skincare']) {
                    $mixedSkincare++;
                }
                $dupDates[$date] = true;
            } elseif ($bkDupNote || (isset($dupDates[$date]) && !isset($keepDates[$date]))) {
                $moved['visitNote'][] = ['date' => $date, 'keepBefore' => null];
                $dupDates[$date] = true;
            } else {
                $uncertain++;
            }
        }
        if ($uncertain) {
            $notes[] = "日ごとの記録のうち {$uncertain} 日分は、どちらの記録か見分けられないため統合先に残しました";
        }
        if ($mixedSkincare) {
            $notes[] = "同じ日に両方の記録があった {$mixedSkincare} 日分は、スキンケアの品目をどちらのものか分けられないため統合先に残しました（統合元の記録の文は戻しました）";
        }
        // ファイル・同意書：移した予約に結びついたもの、または統合元だけが来院した日のもの
        foreach (['file', 'consent'] as $kind) {
            foreach ($db->where($kind, 'k2', $keep['id']) as $id => $x) {
                if (($x['patientId'] ?? null) !== $keep['id'] || isset($moved[$kind][$id])) {
                    continue;
                }
                $newer = !$bk || ($x['createdAt'] ?? '9999') > $bk['at'];
                if (!empty($x['reservationId']) && isset($moved['reservation'][$x['reservationId']])) {
                    $moved[$kind][$id] = true;
                } elseif ($newer && isset($dupDates[$x['date'] ?? '']) && !isset($keepDates[$x['date'] ?? ''])) {
                    $moved[$kind][$id] = true;
                }
            }
        }
        if (!$bk) {
            $notes[] = '問診票は、どちらのものか見分けられないため統合先に残しました';
        }

        // 統合先の欄：統合で補った欄・書き足した文を外したものを「統合前」とみなす
        $before = $keep;
        $label = array_flip(self::FIELD_LABEL);
        foreach (Db::i()->get('patientHistory', $keep['id']) ?? [] as $h) {
            if (($h['at'] ?? '') === $at && preg_match('/空欄を補完（([^）]*)）/u', implode('', $h['fields']), $m)) {
                foreach (explode('・', $m[1]) as $l) {
                    $k = $label[$l] ?? null;
                    if ($k && ($keep[$k] ?? null) === ($dup[$k] ?? null)) {
                        $before[$k] = $bkKeep[$k] ?? null;
                    }
                }
            }
        }
        if (($keep['nameAlt'] ?? null) === $dup['name'] && search_key($dup['name']) !== search_key($keep['name'])) {
            $before['nameAlt'] = $bkKeep['nameAlt'] ?? null;
        }
        $strip = function (?string $cur, ?string $part, string $sep): ?string {
            if ($cur === null || $part === null || $part === '') {
                return $cur;
            }
            if ($cur === $part) {
                return null;
            }
            return str_ends_with($cur, $sep . $part) ? (substr($cur, 0, -strlen($sep . $part)) ?: null) : $cur;
        };
        $before['cautionNote'] = $strip($keep['cautionNote'] ?? null, $dup['cautionNote'] ?? null, "\n");
        $before['memo'] = $strip($keep['memo'] ?? null, !empty($dup['memo']) ? "（統合元 診察券{$chart}）{$dup['memo']}" : null, "\n");
        $before['history'] = $strip($keep['history'] ?? null, $dup['history'] ?? null, "\n");
        $before['medications'] = $strip($keep['medications'] ?? null, $dup['medications'] ?? null, "\n");
        $before['questionnaireOther'] = $strip($keep['questionnaireOther'] ?? null, $dup['questionnaireOther'] ?? null, "\n\n");
        if ($bkKeep) {
            $before['caution'] = $bkKeep['caution'] ?? null;
        } elseif (!empty($dup['caution']) && empty($before['cautionNote'])) {
            // 統合先に注意事項の文がなく、統合元に「注意事項あり」があったなら、統合元から来た印とみなす
            $before['caution'] = null;
        }
        $line = $bkDup['lineUserId'] ?? null;
        if ($line && ($keep['lineUserId'] ?? null) === $line && empty($bkKeep['lineUserId'])) {
            $before['lineUserId'] = null;
        } elseif (!$bk && !empty($keep['lineUserId'])) {
            $notes[] = 'LINEの紐付けは、どちらのものか見分けられないため統合先に残しました';
        }
        foreach ($moved as $kind => $ids) {
            if ($kind !== 'visitNote') {
                $moved[$kind] = array_map('strval', array_keys($ids));
            }
        }
        return ['at' => $at, 'keepBefore' => drop_null($before), 'keepAfter' => $keep, 'lineUserId' => $line, 'moved' => $moved, 'notes' => $notes];
    }

    // ---- 自動予約プログラム（ChatGPT など）の連携。鍵は 設定 → 外部機器の連携 で「自動予約」を発行 ----
    // 患者情報は予約に必要な最小限（氏名・フリガナ・生年月日・電話の下4桁）だけを返す

    /** 予約を入れるのに使うレーン・メニュー・診療時間 */
    public static function bookingOptions(): array
    {
        self::init();
        $c = self::clinic();
        return [
            'clinic' => ['name' => $c['name'] ?? '', 'slotMin' => $c['slotMin'] ?? 15, 'dayStartMin' => $c['dayStartMin'] ?? null, 'dayEndMin' => $c['dayEndMin'] ?? null],
            'lanes' => array_values(array_map(fn($l) => ['id' => $l['id'], 'name' => $l['name'], 'shortName' => $l['shortName'] ?? ''], array_filter(self::sortedLanes(), fn($l) => $l['active'] && empty($l['deleted'])))),
            'menus' => array_values(array_map(fn($m) => array_filter(['id' => $m['id'], 'name' => $m['name'], 'duration' => $m['duration'] ?? null], fn($v) => $v !== null), array_filter(self::sortedMenus(), fn($m) => !empty($m['active']) && empty($m['deleted'])))),
        ];
    }

    private static function bookingPatientView(?array $p): ?array
    {
        if (!$p) {
            return null;
        }
        $digits = digits_only((string) ($p['phone'] ?? ''));
        return array_filter([
            'id' => $p['id'],
            'name' => $p['name'],
            'kana' => $p['kana'] ?? '',
            'birthDate' => $p['birthDate'] ?? '',
            'phoneLast4' => $digits !== '' ? substr($digits, -4) : '',
            'chartNo' => $p['chartNo'] ?? '',
        ], fn($v) => $v !== '');
    }

    private static function bookingView(array $r): array
    {
        $memo = strip_tags((string) ($r['memo'] ?? ''));
        return array_filter([
            'id' => $r['id'],
            'version' => $r['version'],
            'status' => $r['status'],
            'startAt' => $r['startAt'],
            'endAt' => $r['endAt'],
            'laneId' => $r['laneId'],
            'menuIds' => $r['menuIds'],
            'patient' => self::bookingPatientView(self::patients()[$r['patientId']] ?? null),
            'requestId' => $r['requestId'] ?? null,
            'memo' => $memo !== '' ? $memo : null,
        ], fn($v) => $v !== null);
    }

    /** その日の予約（取り消し済みも status で分かる） */
    public static function bookingDay(string $date): array
    {
        self::init();
        return ['date' => $date, 'reservations' => array_map(fn($r) => self::bookingView($r), self::byStart(self::reservationsOn($date)))];
    }

    public static function bookingGet(string $id): array
    {
        self::init();
        return self::bookingView(self::reservation($id));
    }

    /** 患者を探す（氏名・フリガナ・電話・診察券番号・予約申請ID）。最大10人 */
    public static function bookingFindPatients(string $query): array
    {
        self::init();
        if (js_trim($query) === '') {
            throw new StoreError('invalid', '探す言葉（q）を入れてください');
        }
        return array_map(fn($p) => self::bookingPatientView($p), array_slice(self::searchPatients($query, 10), 0, 10));
    }

    /**
     * 患者を探して、いなければ新しく登録する。フリガナ＋生年月日、または氏名＋電話がちょうど1人と合えばその人。
     * 新しく登録した人には「要確認」の印を付け、スタッフが重複でないか確かめられるようにする
     */
    public static function bookingEnsurePatient(array $in, array $by): array
    {
        self::init();
        $name = self::checkText('氏名', $in['name'] ?? '', 120, true);
        $kana = js_trim((string) ($in['kana'] ?? ''));
        $birth = js_trim((string) ($in['birthDate'] ?? ''));
        $phone = digits_only((string) ($in['phone'] ?? ''));
        if ($kana === '' || ($birth === '' && $phone === '')) {
            throw new StoreError('invalid', 'フリガナと、生年月日か電話番号のどちらかを入れてください（同じ人を見分けるため）');
        }
        $norm = fn($x) => fold_name_variants(search_key((string) $x));
        $hits = [];
        foreach (self::patients() as $p) {
            if (!empty($p['deleted'])) {
                continue;
            }
            $byKana = $birth !== '' && ($p['birthDate'] ?? '') === $birth && $norm($p['kana'] ?? '') === $norm($kana);
            $byPhone = $phone !== '' && digits_only((string) ($p['phone'] ?? '')) === $phone && ($norm($p['name']) === $norm($name) || $norm($p['kana'] ?? '') === $norm($kana));
            if ($byKana || $byPhone) {
                $hits[$p['id']] = $p;
            }
        }
        // 性別（日曜の予約のレーザー脱毛・針脱毛で聞いたもの）：患者情報が空のときだけ入れる。問診票で入力済みにする（院長 11/21）
        $sex = self::sexOf((string) ($in['sex'] ?? '')) ?? '';
        if (count($hits) === 1) {
            $p = array_values($hits)[0];
            if ($sex !== '' && empty($p['sex'])) {
                self::updatePatient($p['id'], ['sex' => $sex, 'version' => $p['version']], $by);
                $p = self::patient($p['id']);
            }
            // メールアドレス：患者情報が空のときだけ入れる（次から予約ページで入力済みにする。院長 12/11）
            $mail = js_trim((string) ($in['email'] ?? ''));
            if ($mail !== '' && empty($p['email']) && preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $mail)) {
                self::updatePatient($p['id'], ['email' => $mail, 'version' => $p['version']], $by);
                $p = self::patient($p['id']);
            }
            return ['created' => false, 'patient' => self::bookingPatientView($p)];
        }
        if (count($hits) > 1) {
            throw new StoreError('conflict', '同じ方が複数登録されています。スタッフに確認してもらってください');
        }
        $p = self::createPatient(array_filter(['name' => $name, 'kana' => $kana, 'birthDate' => $birth, 'phone' => js_trim((string) ($in['phone'] ?? '')), 'email' => js_trim((string) ($in['email'] ?? '')), 'sex' => $sex], fn($v) => $v !== ''), $by);
        $p = self::patient($p['id']);
        if (self::similarPatients($p)) {
            self::putPatient([...$p, 'needsReview' => 'booking']);
        }
        return ['created' => true, 'patient' => self::bookingPatientView($p)];
    }

    /** 同じレーンで時間が重なる予約（取り消し・来院なしは除く） */
    private static function bookingOverlap(string $laneId, string $startAt, string $endAt, ?string $exceptId = null): ?array
    {
        $s = parse_ms($startAt);
        $e = parse_ms($endAt);
        foreach (self::reservationsOn(clinic_date_of($startAt)) as $r) {
            if ($r['id'] === $exceptId || $r['laneId'] !== $laneId || self::inactive($r)) {
                continue;
            }
            if (parse_ms($r['startAt']) < $e && parse_ms($r['endAt']) > $s) {
                return $r;
            }
        }
        return null;
    }

    public static function bookingCreate(array $in, array $by): array
    {
        self::init();
        if (parse_ms($in['startAt']) < time() * 1000) {
            throw new StoreError('invalid', '過ぎた時刻には予約できません');
        }
        if (self::bookingOverlap($in['laneId'], $in['startAt'], $in['endAt'])) {
            throw new StoreError('conflict', 'そのレーンのその時間には、すでに予約があります');
        }
        return self::bookingView(self::createReservation($in, $by));
    }

    private static function bookingEditable(array $cur, bool $restoring = false): void
    {
        if (self::inactive($cur) && !$restoring) {
            throw new StoreError('invalid', '取り消し済みの予約は変更できません（status を booked にすると予約に戻せます）');
        }
        if (!self::inactive($cur) && !in_array($cur['status'], ['booked'], true)) {
            throw new StoreError('invalid', '来院済みの予約は変更できません（受付で変更してください）');
        }
        if (parse_ms($cur['endAt']) < time() * 1000) {
            throw new StoreError('invalid', '終わった予約は変更できません');
        }
    }

    /** 日時・レーン・メニュー・メモを変える（version は直前に読んだ値） */
    public static function bookingUpdate(string $id, array $in, array $by): array
    {
        self::init();
        $cur = self::reservation($id);
        self::bookingEditable($cur, ($in['status'] ?? null) === 'booked');
        $start = isset($in['startAt']) ? normalize_iso($in['startAt']) : $cur['startAt'];
        $end = isset($in['endAt']) ? normalize_iso($in['endAt']) : $cur['endAt'];
        if ($start !== $cur['startAt'] && parse_ms($start) < time() * 1000) {
            throw new StoreError('invalid', '過ぎた時刻には変更できません');
        }
        $active = isset($in['status']) ? !in_array($in['status'], self::INACTIVE, true) : !self::inactive($cur);
        if ($active && self::bookingOverlap($in['laneId'] ?? $cur['laneId'], $start, $end, $id)) {
            throw new StoreError('conflict', 'そのレーンのその時間には、すでに予約があります');
        }
        return self::bookingView(self::updateReservation($id, $in, $by));
    }

    /** メニューを新しく作る（予約に付けたいメニューがないとき）。設定 → メニュー に並び、スタッフが直せる */
    public static function bookingCreateMenu(array $in, array $by): array
    {
        self::init();
        // 標準の時間を省いたときは、所要時間（範囲なら短いほう）にそろえる
        $d = $in['duration'] ?? null;
        if (!isset($in['defaultMinutes']) && is_array($d)) {
            $in['defaultMinutes'] = ($d['kind'] ?? '') === 'fixed' ? $d['minutes'] : ($d['min'] ?? 15);
        }
        $m = self::createMenu($in, $by);
        return array_filter(['id' => $m['id'], 'name' => $m['name'], 'duration' => $m['duration'] ?? null], fn($v) => $v !== null);
    }

    /**
     * LINE で確かめた予約者の LINE を、まだ LINE のない患者に紐付ける（LINE の中で開いた予約ページから）。
     * 別の LINE が紐付いている患者はそのまま（予約ごとの LINE には送る）。紐付けたら true
     */
    public static function bookingLinkLine(string $patientId, string $uid, string $why, array $by, ?string $phone = null): bool
    {
        $p = self::patients()[$patientId] ?? null;
        if (!$p || !empty($p['deleted']) || !empty($p['lineUserId']) || !preg_match('/^U[0-9a-f]{32}$/', $uid)) {
            return false;
        }
        // Web 予約の患者は、フリガナ＋生年月日だけでも同じ人とみなすため、LINE を付けるのは電話番号も合うときだけ
        // （他人の予約・取り消しの画面が見えないように。患者に電話番号がなければ付ける。点検 12/11）
        $have = digits_only((string) ($p['phone'] ?? ''));
        if ($phone !== null && $have !== '' && $have !== digits_only($phone)) {
            return false;
        }
        $now = now_iso();
        self::putPatient([...$p, 'lineUserId' => $uid, 'version' => $p['version'] + 1, 'updatedAt' => $now]);
        self::recordChange($patientId, [$why], $now, $by);
        return true;
    }

    /** 取り消す（記録は残る。カレンダーでは取り消しとして見える） */
    public static function bookingCancel(string $id, int $version, array $by): array
    {
        self::init();
        $cur = self::reservation($id);
        self::bookingEditable($cur);
        return self::bookingView(self::updateReservation($id, ['version' => $version, 'status' => 'cancelled'], $by));
    }
}

/**
 * 回数制限（問診票・オンラインカウンセリングの予約で使う）。$checks = [[種類, 鍵, [[期間ms, 上限], ...]], ...]。
 * どれか1つでも上限に達していれば何も数えずに false。達していなければ全部に今回を数えて true。
 * 鍵には IP・電話番号そのものではなく要約（ハッシュ）を渡す
 */
function rate_take(array $checks, int $now): bool
{
    $db = Db::i();
    $next = [];
    foreach ($checks as [$kind, $key, $limits]) {
        $keep = max(array_map(fn($l) => $l[0], $limits));
        $at = array_values(array_filter(($db->get($kind, $key) ?? [])['at'] ?? [], fn($t) => $t > $now - $keep));
        foreach ($limits as [$ms, $max]) {
            if (count(array_filter($at, fn($t) => $t > $now - $ms)) >= $max) {
                return false;
            }
        }
        $next[] = [$kind, $key, [...$at, $now]];
    }
    foreach ($next as [$kind, $key, $at]) {
        $db->put($kind, $key, ['at' => $at]);
    }
    return true;
}

/** 値が null の項目を除く（JavaScript の undefined の項目は JSON に出ないのと同じにする） */
function drop_null(array $a): array
{
    return array_filter($a, fn($v) => $v !== null);
}

/** JavaScript の trim() と同じ（全角空白なども除く） */
function js_trim(string $s): string
{
    return (string) preg_replace('/^[\s\x{00a0}\x{3000}\x{feff}]+|[\s\x{00a0}\x{3000}\x{feff}]+$/u', '', $s);
}

/** Google スプレッドシート・ドキュメントの共有リンク → 書き出しのアドレス */
function google_export_url(string $input): ?array
{
    $u = parse_url(trim($input));
    if (!is_array($u) || ($u['scheme'] ?? '') !== 'https' || ($u['host'] ?? '') !== 'docs.google.com' || isset($u['user']) || isset($u['port'])) {
        return null;
    }
    $path = ($u['path'] ?? '') . '/';
    $gid = preg_match('/(?:^|[#&?])gid=(\d{1,12})/', '?' . ($u['query'] ?? '') . '#' . ($u['fragment'] ?? ''), $g) ? $g[1] : '0';
    if (preg_match('#^/spreadsheets/d/e/([A-Za-z0-9_-]{10,200})/#', $path, $m)) {
        return ['kind' => 'sheet', 'url' => "https://docs.google.com/spreadsheets/d/e/{$m[1]}/pub?output=csv&gid={$gid}"];
    }
    if (preg_match('#^/spreadsheets/d/([A-Za-z0-9_-]{10,200})/#', $path, $m)) {
        return ['kind' => 'sheet', 'url' => "https://docs.google.com/spreadsheets/d/{$m[1]}/export?format=csv&gid={$gid}"];
    }
    if (preg_match('#^/document/d/e/([A-Za-z0-9_-]{10,200})/#', $path, $m)) {
        return ['kind' => 'doc', 'url' => "https://docs.google.com/document/d/e/{$m[1]}/pub"];
    }
    if (preg_match('#^/document/d/([A-Za-z0-9_-]{10,200})/#', $path, $m)) {
        return ['kind' => 'doc', 'url' => "https://docs.google.com/document/d/{$m[1]}/export?format=html"];
    }
    return null;
}

function allowed_google_host(string $host): bool
{
    return $host === 'docs.google.com' || preg_match('/^[a-z0-9-]+\.googleusercontent\.com$/', $host) === 1;
}

/** JavaScript の slice(0, n) と同じ（UTF-16 単位） */
function js_slice(string $s, int $n): string
{
    $u = (string) mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
    return (string) mb_convert_encoding(substr($u, 0, $n * 2), 'UTF-8', 'UTF-16LE');
}

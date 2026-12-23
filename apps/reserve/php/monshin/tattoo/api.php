<?php
/** 日曜の Web 予約（タトゥー・アートメイク除去と、院が許可した日曜メニュー）の受け口。GET：選べる時刻（area・visit、または item・visit）、POST：予約 */
declare(strict_types=1);

require __DIR__ . '/../../lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header_remove('X-Powered-By');

$out = function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
try {
    Store::init();
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    // デモ（院長 12/8）：スタッフ用のプレビューの印があるときだけ。オフのメニューも選べ、予約は最後まで進むが、何も残さず送らない
    $rawBody = $method === 'POST' ? (string) file_get_contents('php://input', false, null, 0, 20_000) : '';
    $pv = $method === 'POST' ? (json_decode($rawBody, true, 8)['preview'] ?? '') : ($_GET['preview'] ?? '');
    // 1本のページ（院長 12/9）：日曜メニュー限定日と水曜・祝日を同じページで受け、日付ごとにその日の形で計算する。
    // 本人の確認は開いた入口の LIFF（/tattoo/ は日曜の LIFF、/weekday/ は公開後の予約申請フォームの LIFF）
    $entryWeekday = defined('TT_WEEKDAY');
    // 「日曜日限定Web予約はこちら」から開いたページ（日曜メニュー限定日だけ）
    TattooBooking::$sundayOnly = ($method === 'POST' ? (json_decode($rawBody, true, 8)['sunday'] ?? '') : ($_GET['sunday'] ?? '')) === '1';
    TattooBooking::$entryLiff = TattooBooking::under($entryWeekday, fn() => TattooBooking::settings()['liffId']);
    if (is_string($pv) && $pv !== '' && TattooBooking::previewValid($pv)) {
        TattooBooking::$demo = true;
        TattooBooking::$demoAll = ($method === 'POST' ? (json_decode($rawBody, true, 8)['all'] ?? '') : ($_GET['all'] ?? '')) === '1';
    }
    // 水曜・祝日は、公開するまでスタッフのデモでしか使えない
    if ($entryWeekday && !TattooBooking::$demo && empty(Store::clinic()['weekdayLive'])) {
        $out(403, ['ok' => false, 'error' => 'closed']);
    }
    // 選べる時刻（GET の条件から）。予約の変更では、元の予約を空いているものとして同じ計算をする（院長 11/29）
    $slotsFor = function (array $q): array {
        $area = is_numeric($q['area'] ?? null) ? (float) $q['area'] : 0.0;
        $first = ($q['visit'] ?? '') === 'first';
        // 希望施術が複数・当日施術なし（相談のみ）：plan に施術ごとの一覧（JSON）。続けて取れる来院の時刻（院長 11/20）
        if (isset($q['plan'])) {
            $plan = json_decode(substr((string) $q['plan'], 0, 8000), true, 8);
            $sNow = TattooBooking::settings();
            try {
                $entries = TattooBooking::entriesOf(is_array($plan['entries'] ?? null) ? $plan['entries'] : [], (string) ($plan['clinicVisit'] ?? ''), (string) ($plan['status'] ?? ''), $sNow);
            } catch (StoreError $e) {
                return ['ok' => true, 'open' => TattooBooking::open(), 'slots' => (object) [], 'error' => $e->getMessage(), 'today' => now_in_clinic()['date']];
            }
            $jobs = TattooBooking::jobsOf($entries, $sNow);
            $chain = TattooBooking::planChain($jobs, (bool) array_filter($entries, fn($e) => $e['first']), $sNow);
            // 針脱毛の料金の概算（施術ごと）
            $est = array_map(fn($e) => $e['sameDay'] && $e['item'] !== null && !empty($e['item']['needle']) ? ((TattooBooking::needleEstimate($e['pick'], $e['first'])['text'] ?? '') !== '' ? TattooBooking::needleEstimate($e['pick'], $e['first'])['text'] . '（' . TattooBooking::ESTIMATE_NOTE . '）' : '') : '', $entries);
            return ['ok' => true, 'open' => TattooBooking::open(), 'slots' => (object) array_map(fn($l) => array_map(fn($c) => $c[0], $l), $chain), 'duration' => TattooBooking::chainDurationText($jobs), 'estimates' => $est, 'today' => now_in_clinic()['date']];
        }
        // 日曜メニュー（タトゥー以外）：item で選んだメニューの空き
        $itemId = (string) ($q['item'] ?? '');
        if ($itemId !== '') {
            $it = TattooBooking::item($itemId);
            // 部位ごと：group（何番目の区分）・parts（何番目の部位をカンマ区切り）、本数：count
            $pick = ['group' => $q['group'] ?? null, 'parts' => array_filter(explode(',', (string) ($q['parts'] ?? '')), 'is_numeric'), 'count' => $q['count'] ?? null, 'status' => $q['status'] ?? null, 'anesthesia' => $q['anesthesia'] ?? null,
                'sex' => $q['sex'] ?? null, 'needleAnes' => $q['needleAnes'] ?? null, 'countVio' => $q['countVio'] ?? null, 'countOther' => $q['countOther'] ?? null, 'cream' => $q['cream'] ?? null];
            if ($it && !empty($it['needle'])) {
                $pick['count'] = array_sum(TattooBooking::needleCounts($pick));
            }
            $plan = $it ? TattooBooking::planItem($it, $first, null, $pick) : [];
            // 針脱毛：料金の概算（税込）
            $est = $it && !empty($it['needle']) ? TattooBooking::needleEstimate($pick, $first) : null;
            return ['ok' => true, 'open' => TattooBooking::open(), 'slots' => (object) array_map(fn($l) => array_map(fn($c) => $c[0], $l), $plan), 'duration' => $it && TattooBooking::accepts($it, $first) ? TattooBooking::itemDurationText($it, $first, $pick) : '', 'estimate' => isset($est['text']) ? $est['text'] . '（' . TattooBooking::ESTIMATE_NOTE . '）' : '', 'today' => now_in_clinic()['date']];
        }
        $open = TattooBooking::ready();
        if ($area <= 0 || $area > 20_000) {
            return ['ok' => true, 'open' => $open, 'slots' => (object) [], 'today' => now_in_clinic()['date']];
        }
        return ['ok' => true, 'open' => $open, 'slots' => (object) TattooBooking::openTimes(TattooBooking::treatMinutes($area), $first), 'price' => TattooBooking::price($area), 'duration' => TattooBooking::durationText(TattooBooking::treatMinutes($area), $first), 'today' => now_in_clinic()['date']];
    };
    if ($method === 'GET') {
        $out(200, TattooBooking::across(fn() => $slotsFor($_GET)));
    }
    if ($method !== 'POST') {
        $out(405, ['ok' => false, 'error' => 'method_not_allowed']);
    }
    // ほかのサイトのページから勝手に送らせない（埋め込みは iframe の中のこのページから送るので同じサイトになる）
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $self = 'https://' . ($_SERVER['HTTP_HOST'] ?? '');
    if ($origin !== '' && $origin !== $self && !LineLink::testMode()) {
        $out(403, ['ok' => false, 'error' => 'forbidden']);
    }
    $in = json_decode($rawBody, true, 8);
    if (!is_array($in)) {
        $out(400, ['ok' => false, 'error' => 'invalid_json']);
    }
    // 友だち追加しているか（LINE の中で友だちかどうかを確かめられないとき、ページが本人の ID トークンで聞く）
    if (($in['action'] ?? '') === 'friend') {
        $out(200, ['ok' => true, 'friend' => TattooBooking::friendOf((string) ($in['idToken'] ?? ''))]);
    }
    // 本人の予約の確認・日時の変更・取り消し（LINE で開いた本人だけ。院長 11/29）
    $act = (string) ($in['action'] ?? '');
    // 予約する日の形（日曜メニュー限定日か水曜・祝日か）で決める
    $atDate = fn(callable $f) => TattooBooking::under(TattooBooking::modeOfDate((string) ($in['date'] ?? '')), $f);
    if (TattooBooking::$demo && $act !== '') {
        $out(403, ['ok' => false, 'error' => 'demo']); // デモでは本人の予約の変更・取り消しはしない
    }
    if (in_array($act, ['mine', 'profiles', 'visits', 'linkSelf', 'cancelVisit', 'visitSlots', 'moveVisit', 'changeSlots', 'change', 'cancel', 'changeLoad', 'changeQuery', 'changeFull'], true)) {
        $tok = (string) ($in['idToken'] ?? '');
        // キャンセル・日程変更の料金がかかるときは、同意のチェックが要る（院長 12/23）
        TattooBooking::$feeAgreed = !empty($in['agreeFee']);
        $bid = (string) ($in['bookingId'] ?? '');
        try {
            $r = match ($act) {
                'mine' => ['ok' => true, 'items' => TattooBooking::mine($tok)],
                // リッチメニューの「予約の変更・キャンセル」（院長 12/10）：どの入口の予約も。紐付けがなければ本人に入力してもらう
                'visits' => ['ok' => true, ...TattooBooking::visits($tok)],
                // LINE が紐付いた患者は、氏名などを入力済みで開く（院長 12/11）
                'profiles' => ['ok' => true, 'items' => TattooBooking::profiles($tok)],
                'linkSelf' => TattooBooking::linkSelf($tok, $in),
                // 予約申請・院内で入れた予約も、本人が空きから日時を変える（院長 12/16）
                'visitSlots' => TattooBooking::visitSlots($tok, is_array($in['ids'] ?? null) ? $in['ids'] : []),
                'moveVisit' => TattooBooking::moveVisit($tok, is_array($in['ids'] ?? null) ? $in['ids'] : [], (string) ($in['date'] ?? ''), (string) ($in['time'] ?? '')),
                'cancelVisit' => TattooBooking::cancelVisit($tok, is_array($in['ids'] ?? null) ? $in['ids'] : [], (string) ($in['reason'] ?? '')),
                'changeSlots' => TattooBooking::across(fn() => TattooBooking::changeSlots($tok, $bid)),
                'change' => $atDate(fn() => TattooBooking::change($tok, $bid, (string) ($in['date'] ?? ''), (string) ($in['time'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''))),
                'cancel' => TattooBooking::cancel($tok, $bid, (string) ($in['reason'] ?? '')),
                // 内容も変える：元の予約の内容（フォームに入れる）・元の予約を空いているものとした空き時刻・新しい内容で取り直す
                'changeLoad' => TattooBooking::changeLoad($tok, $bid),
                'changeQuery' => (function () use ($tok, $bid, $in, $slotsFor) {
                    parse_str(substr((string) ($in['query'] ?? ''), 0, 9000), $q);
                    return ['ok' => true, ...TattooBooking::withoutBooking($tok, $bid, fn() => TattooBooking::across(fn() => $slotsFor($q)))];
                })(),
                'changeFull' => $atDate(fn() => TattooBooking::changeFull($tok, $bid, $in, (string) ($_SERVER['REMOTE_ADDR'] ?? ''))),
            };
        } catch (StoreError $e) {
            $out($e->codeName === 'forbidden' ? 401 : 409, ['ok' => false, 'error' => $e->codeName, 'message' => $e->getMessage()]);
        }
        $out(($r['ok'] ?? false) ? 200 : 409, $r);
    }
    $r = $atDate(fn() => TattooBooking::$demo ? TattooBooking::demoBook($in, (string) ($_SERVER['REMOTE_ADDR'] ?? '')) : TattooBooking::book($in, (string) ($_SERVER['REMOTE_ADDR'] ?? '')));
    $status = $r['ok'] ? 201 : match ($r['error']) {
        'invalid' => 422, 'slot_taken' => 409, 'rate_limited' => 429, 'closed' => 403, 'line_auth' => 401, default => 409,
    };
    $out($status, $r);
} catch (Throwable $e) {
    error_log('tattoo-booking: ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    $out(500, ['ok' => false, 'error' => 'server_error']);
}

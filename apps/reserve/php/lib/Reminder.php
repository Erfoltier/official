<?php
declare(strict_types=1);

/**
 * リマインド（前日・当日朝のお知らせ）。設計は docs/saas-plan.md の第7章。
 * - 来院ごとに1通（同じ患者・同じ日の予約、または同じ visitId の予約を1回の来院とみなす）
 * - 送る回は院ごとに決める（何日前の何時、最大3回。既定は前日18時の1回）
 * - 送り先は患者の「連絡先の希望」（auto＝LINE がつながっていれば LINE、なければメール）
 * - LINE は送る前に今月の残り通数を確かめ、残しておく通数を下回るならメールに回す
 * - 同じ来院・同じ回・同じ時刻には二度送らない（reminderLog）。本文は残さない
 * - 院の設定で「有効」にするまで、自動では送らない
 */
final class Reminder
{
    private const LINE_API = 'https://api.line.me/v2/bot';
    /** この日（を含む）までの来院には自動配信しない（院長の指示による一時的な止め。過ぎれば効かない） */
    private const HOLD_UNTIL = '2026-10-12';
    private const DEFAULT_TEMPLATE = "{患者名} 様\n\n{院名}です。{いつ}のご予約のお知らせです。\n\n日時：{日付} {時刻}\n\n表示の時刻はご来院の目安です。ご変更・キャンセルは、ご予約いただいた方法（LINE・お電話など）でご連絡ください。";

    /** 試験用：送信を差し替える（null なら本当に送る） */
    public static $transport = null;
    /** 直前の送信で送れなかった理由（手動送信の画面表示用） */
    private static array $lastWhy = [];

    public static function defaults(): array
    {
        return [
            'enabled' => false,
            // 送る回：何日前（0＝当日）の何時。最大3回
            'rounds' => [['daysBefore' => 1, 'time' => '18:00']],
            'useLine' => true,
            'useEmail' => true,
            'fromEmail' => '',
            'fromName' => '',
            'replyTo' => '',
            // メールの送信サーバー（SMTP）。例：ロリポップのメール smtp.lolipop.jp・465（SSL）、ユーザー名は送信元のメールアドレス
            'smtpHost' => '',
            'smtpPort' => 465,
            'smtpUser' => '',
            'lineReserve' => 20,
            'template' => self::DEFAULT_TEMPLATE,
        ];
    }

    public static function settings(): array
    {
        $s = Db::i()->meta('reminderSettings');
        $s = [...self::defaults(), ...(is_array($s) ? $s : [])];
        unset($s['prevTime'], $s['dayTime']);
        return $s;
    }

    public static function lineToken(): string
    {
        $s = Db::i()->meta('reminderSecrets');
        return is_array($s) ? (string) ($s['lineToken'] ?? '') : '';
    }

    /** メールの送信サーバー（SMTP）のパスワード。画面には出さない */
    private static function smtpPassword(): string
    {
        $s = Db::i()->meta('reminderSecrets');
        return is_array($s) ? (string) ($s['smtpPassword'] ?? '') : '';
    }

    /** 画面に出す設定（鍵そのものは出さない） */
    public static function publicSettings(): array
    {
        $s = self::settings();
        $last = Db::i()->meta('reminderLastRun');
        return [
            ...$s,
            'lineConfigured' => self::lineToken() !== '',
            'smtpPasswordSet' => self::smtpPassword() !== '',
            'defaultTemplate' => self::DEFAULT_TEMPLATE,
            'lastRun' => is_array($last) ? $last : null,
            'cronSeenAt' => is_string($seen = Db::i()->meta('reminderCronSeen')) ? $seen : null,
            'lineRemaining' => self::lineToken() !== '' ? self::lineRemaining() : null,
        ];
    }

    public static function updateSettings(array $in, array $by): array
    {
        $next = self::settings();
        $time = function (mixed $v, string $label): ?string {
            if ($v === null || $v === '') {
                return null;
            }
            if (!is_string($v) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
                throw new StoreError('invalid', "{$label}は 18:00 のように入れてください");
            }
            return $v;
        };
        if (array_key_exists('enabled', $in)) {
            $next['enabled'] = (bool) $in['enabled'];
        }
        if (array_key_exists('rounds', $in)) {
            if (!is_array($in['rounds']) || count($in['rounds']) > 3) {
                throw new StoreError('invalid', '送信時刻は3回までにしてください');
            }
            $rounds = [];
            foreach ($in['rounds'] as $r) {
                $days = is_array($r) && is_int($r['daysBefore'] ?? null) ? $r['daysBefore'] : -1;
                if ($days < 0 || $days > 14) {
                    throw new StoreError('invalid', '送信日は当日〜14日前から選んでください');
                }
                $t = $time($r['time'] ?? null, '送る時刻');
                if ($t === null || $t < '06:00' || $t > '21:00') {
                    throw new StoreError('invalid', '送信時刻は 6:00〜21:00 の間で設定してください');
                }
                $rounds[$days . '@' . $t] = ['daysBefore' => $days, 'time' => $t];
            }
            // 早く送る回から並べる（何日前が大きい順、同じ日なら時刻順）
            usort($rounds, fn($a, $b) => ($b['daysBefore'] <=> $a['daysBefore']) ?: strcmp($a['time'], $b['time']));
            $next['rounds'] = array_values($rounds);
        }
        foreach (['useLine', 'useEmail'] as $k) {
            if (array_key_exists($k, $in)) {
                $next[$k] = (bool) $in[$k];
            }
        }
        foreach (['fromEmail' => '送信元メールアドレス', 'replyTo' => '返信先メールアドレス'] as $k => $label) {
            if (array_key_exists($k, $in)) {
                $v = trim((string) $in[$k]);
                if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    throw new StoreError('invalid', "{$label}の形式が正しくありません");
                }
                $next[$k] = $v;
            }
        }
        if (array_key_exists('smtpHost', $in)) {
            $h = trim((string) $in['smtpHost']);
            if ($h !== '' && !preg_match('/^[A-Za-z0-9.-]{3,253}$/', $h)) {
                throw new StoreError('invalid', '送信サーバー（SMTP）の名前の形式が正しくありません');
            }
            $next['smtpHost'] = $h;
        }
        if (array_key_exists('smtpPort', $in)) {
            if (!in_array((int) $in['smtpPort'], [465, 587], true)) {
                throw new StoreError('invalid', '送信サーバーのポートは 465（SSL）か 587（STARTTLS）を選んでください');
            }
            $next['smtpPort'] = (int) $in['smtpPort'];
        }
        if (array_key_exists('smtpUser', $in)) {
            $next['smtpUser'] = mb_substr(trim((string) $in['smtpUser']), 0, 200);
        }
        if (array_key_exists('fromName', $in)) {
            $next['fromName'] = mb_substr(preg_replace('/[\r\n<>"]/u', '', (string) $in['fromName']) ?? '', 0, 40);
        }
        if (array_key_exists('lineReserve', $in)) {
            $next['lineReserve'] = max(0, min(10000, (int) $in['lineReserve']));
        }
        if (array_key_exists('template', $in)) {
            $t = trim(str_replace("\r\n", "\n", (string) $in['template']));
            if ($t === '') {
                $t = self::DEFAULT_TEMPLATE;
            }
            if (mb_strlen($t) > 2000) {
                throw new StoreError('invalid', '文面は2000文字以内にしてください');
            }
            $next['template'] = $t;
        }
        Db::i()->setMeta('reminderSettings', $next);
        // LINE チャネルアクセストークン：文字が来たら入れ替え、空文字なら消す、来なければそのまま
        if (array_key_exists('lineToken', $in)) {
            $tok = trim((string) $in['lineToken']);
            if ($tok !== '' && !preg_match('/^[A-Za-z0-9+\/=._-]{20,1000}$/', $tok)) {
                throw new StoreError('invalid', 'LINE チャネルアクセストークンの形式が正しくありません');
            }
            $sec = Db::i()->meta('reminderSecrets');
            Db::i()->setMeta('reminderSecrets', [...(is_array($sec) ? $sec : []), 'lineToken' => $tok]);
            Auth::audit($by, $tok === '' ? 'リマインドの LINE チャネルアクセストークンを削除' : 'リマインドの LINE チャネルアクセストークンを保存');
        }
        if (array_key_exists('smtpPassword', $in)) {
            $pw = (string) $in['smtpPassword'];
            if (strlen($pw) > 200) {
                throw new StoreError('invalid', '送信サーバーのパスワードが長すぎます');
            }
            $sec = Db::i()->meta('reminderSecrets');
            Db::i()->setMeta('reminderSecrets', [...(is_array($sec) ? $sec : []), 'smtpPassword' => $pw]);
            Auth::audit($by, $pw === '' ? 'リマインドのメール送信サーバーのパスワードを削除' : 'リマインドのメール送信サーバーのパスワードを保存');
        }
        Auth::audit($by, 'リマインドの設定を変更');
        return self::publicSettings();
    }

    // ---- 来院のまとまり ----

    /** その日の来院（確定済み・キャンセルでない予約を、visitId か 患者ごとにまとめる） */
    public static function visitsOn(string $date): array
    {
        $day = Store::getDayBundle($date);
        $patients = array_column($day['patients'], null, 'id');
        $menus = array_column($day['menus'], null, 'id');
        $visits = [];
        foreach ($day['reservations'] as $r) {
            if (!empty($r['safePilotRevision']) || in_array($r['status'], Store::INACTIVE, true) || ($r['confirmation'] ?? 'confirmed') === 'pending') {
                continue;
            }
            $p = $patients[$r['patientId']] ?? null;
            if (!$p || !empty($p['deleted'])) {
                continue;
            }
            $key = $date . '|' . ($r['visitId'] ?? $r['patientId']);
            $v = $visits[$key] ?? ['key' => $key, 'date' => $date, 'patient' => $p, 'reservations' => [], 'menuNames' => [], 'menuIds' => [], 'arrivalAt' => null, 'createdAt' => null];
            $v['reservations'][] = $r;
            // LINE 予約フォームから入った予約は、申し込んだ LINE（予約ごとに記録）へ返す。名前での照合はしない
            if (empty($v['lineTo']) && !empty($r['lineUserId'])) {
                $v['lineTo'] = (string) $r['lineUserId'];
            }
            [$uid, $st] = empty($v['lineTo']) ? Store::reservationLine($r, $p) : [null, null];
            if ($st !== null) {
                if ($uid !== null) {
                    $v['lineTo'] = $uid;
                } elseif ($st === 'mismatch') {
                    $v['requestMismatch'] = true;
                } else {
                    $v['requestNotFound'] = true;
                }
            }
            $arrival = $r['arrivalAt'] ?? $r['startAt'];
            if ($v['arrivalAt'] === null || strcmp($arrival, $v['arrivalAt']) < 0) {
                $v['arrivalAt'] = $arrival;
            }
            if ($v['createdAt'] === null || strcmp($r['createdAt'], $v['createdAt']) < 0) {
                $v['createdAt'] = $r['createdAt'];
            }
            foreach ($r['menuIds'] as $mid) {
                $v['menuIds'][] = $mid;
                $n = trim((string) ($menus[$mid]['publicName'] ?? '')) ?: (string) ($menus[$mid]['name'] ?? '');
                if ($n !== '' && !in_array($n, $v['menuNames'], true)) {
                    $v['menuNames'][] = $n;
                }
            }
            $visits[$key] = $v;
        }
        return array_values($visits);
    }

    // ---- 自動実行（通信のついで・cron） ----

    /**
     * 決まった時刻を過ぎていたら送る。何度呼んでも、同じ来院・同じ回には二度送らない。
     * 通信のついでに呼ばれるので、5分に1回しか中身を見ない（$force で即時）
     */
    public static function tick(bool $force = false): array
    {
        $s = self::settings();
        if (!$s['enabled']) {
            return ['ran' => false, 'reason' => 'disabled'];
        }
        $db = Db::i();
        $nowTs = time();
        // cron と画面の通信が同時に始めても、二重に送らないよう、走っている印を1つだけ取る
        $claimed = $db->transaction(function () use ($db, $nowTs, $force) {
            $lock = $db->meta('reminderLock');
            $last = is_array($lock) ? (int) ($lock['ts'] ?? 0) : 0;
            if ($nowTs - $last < ($force ? 60 : 300)) {
                return false;
            }
            $db->setMeta('reminderLock', ['ts' => $nowTs]);
            return true;
        });
        if (!$claimed) {
            return ['ran' => false, 'reason' => 'throttled'];
        }
        @set_time_limit(120);
        $now = now_in_clinic();
        $result = ['ran' => true, 'rounds' => []];

        $quota = ['remaining' => null, 'checked' => false];
        foreach ($s['rounds'] as $r) {
            $at = ((int) substr($r['time'], 0, 2)) * 60 + (int) substr($r['time'], 3, 2);
            // 決めた時刻から3時間のあいだ（21時まで）に送る。それより遅くなったら、その回は送らない（夜遅く届かないように）
            if ($now['minutes'] < $at || $now['minutes'] >= min($at + 180, 21 * 60 + 30)) {
                continue;
            }
            $days = (int) $r['daysBefore'];
            $target = (new DateTimeImmutable($now['date'], jst()))->modify("+{$days} day")->format('Y-m-d');
            // 当日の回：まだ先（30分より後）の来院だけ、今日とった予約には送らない
            $label = ($days === 0 ? '当日' : ($days === 1 ? '前日' : "{$days}日前")) . ' ' . $r['time'];
            // 院長の指示で 2026-10-12 の来院までは自動では送らない（この日を過ぎれば何もしない）
            if ($target <= self::HOLD_UNTIL) {
                continue;
            }
            // 予約申請から LINE が分かった患者を紐付けてから送る（次回予約を受付で取った方にも届くように）。送る回のときだけ
            if (!isset($result['lineLinked'])) {
                try {
                    $result['lineLinked'] = Store::autoLinkLines()['linked'];
                } catch (Throwable) {
                    $result['lineLinked'] = 0;
                }
            }
            $result['rounds'][$label] = self::runRound('d' . $days, $target, $quota, $days === 0 ? $now['minutes'] + 30 : null);
        }
        $db->setMeta('reminderLastRun', ['at' => now_iso(), 'rounds' => $result['rounds']]);
        return $result;
    }

    /** @param int|null $afterMinute 当日の回：この時刻（分）より後に来院する人だけ */
    private static function runRound(string $round, string $date, array &$quota, ?int $afterMinute = null): array
    {
        $count = ['sent' => 0, 'skipped' => 0, 'failed' => 0];
        $nowMs = time() * 1000;
        foreach (self::visitsOn($date) as $v) {
            // 来院の時刻を過ぎた予約には送らない（自動配信を途中から「する」にしたときも、過去の予約には届かない）
            if (parse_ms((string) $v['arrivalAt']) <= $nowMs) {
                continue;
            }
            if ($afterMinute !== null && minutes_of_day($v['arrivalAt']) <= $afterMinute) {
                continue;
            }
            if ($round === 'd0' && clinic_date_of((string) $v['createdAt']) === $date) {
                continue;
            }
            $logId = hash('sha256', $v['key'] . '|' . $round . '|' . $v['arrivalAt']);
            if (Db::i()->get('reminderLog', $logId) !== null) {
                continue;
            }
            $r = self::deliver($v, $round, $quota, false);
            Db::i()->put('reminderLog', $logId, ['at' => now_iso(), 'date' => $date, 'round' => $round, 'channel' => $r['channel'], 'result' => $r['status'], 'reason' => $r['reason'] ?? null]);
            $count[$r['status']]++;
        }
        return $count;
    }

    /**
     * 送らずに、その日の来院ごとの送り先（LINE・メール・なし）と理由を見る（院長・管理者の確認用）。
     * 送り先の選び方は deliver と同じ。メールアドレスは一部を伏せて返す
     */
    public static function preview(string $date): array
    {
        $s = self::settings();
        $remaining = $s['useLine'] && self::lineToken() !== '' ? self::lineRemaining() : null;
        $lineLow = $remaining !== null && $remaining <= (int) $s['lineReserve'];
        $items = [];
        $count = ['sent' => 0, 'pending' => 0, 'failed' => 0, 'noMethod' => 0];
        foreach (self::visitsOn($date) as $v) {
            $p = $v['patient'];
            $pref = $p['contactPref'] ?? 'auto';
            $lineTo = $v['lineTo'] ?? ($p['lineUserId'] ?? '');
            $email = (string) ($p['email'] ?? '');
            $emailOk = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL);
            $canLine = $s['useLine'] && self::lineToken() !== '' && $lineTo !== '' && !$lineLow;
            $canMail = $s['useEmail'] && $s['fromEmail'] !== '' && $emailOk;
            $why = [];
            if (!empty($p['reminderOptOut']) || $pref === 'none') {
                $ch = 'none';
                $why[] = '送信不要の患者';
            } else {
                $order = $pref === 'email' ? ['email', 'line'] : ['line', 'email'];
                $ch = 'none';
                foreach ($order as $c) {
                    if (($c === 'line' && $canLine) || ($c === 'email' && $canMail)) {
                        $ch = $c;
                        break;
                    }
                }
                if ($ch !== 'line') {
                    $why[] = $lineTo === '' ? (!empty($v['requestNotFound']) ? '予約申請IDの LINE が見つからない' : (!empty($v['requestMismatch']) ? '申請の氏名・生年月日が患者と不一致' : 'LINE未連携'))
                        : (!$s['useLine'] ? 'LINE で送信「しない」設定' : (self::lineToken() === '' ? 'LINE チャネルアクセストークン未設定' : ($lineLow ? 'LINE の残り通数不足' : '')));
                }
                if ($ch !== 'email') {
                    $why[] = !$emailOk ? ($email === '' ? 'メールアドレス未回答' : 'メールアドレスの形式が不正')
                        : (!$s['useEmail'] ? 'メールで送信「しない」設定' : ($s['fromEmail'] === '' ? '送信元メールアドレス未設定' : ''));
                }
            }
            // 送信状況は予約に書いた結果から：送信済・送信失敗、それ以外（送らなかった・まだ）は未送信
            $rem = $v['reservations'][0]['reminder'] ?? [];
            $status = ($rem['status'] ?? '') === 'sent' ? 'sent' : (($rem['status'] ?? '') === 'failed' ? 'failed' : 'pending');
            $method = $status === 'sent' ? ($rem['channel'] ?? null) : ($ch === 'none' ? null : $ch);
            $count[$status]++;
            if ($status === 'pending' && $method === null) {
                $count['noMethod']++;
            }
            $items[] = [
                'time' => (new DateTimeImmutable((string) $v['arrivalAt']))->setTimezone(jst())->format('H:i'),
                'patientId' => $p['id'],
                'name' => (string) ($p['name'] ?? ''),
                'status' => $status,
                'method' => $method,
                'at' => $status !== 'pending' ? ($rem['updatedAt'] ?? null) : null,
                'line' => $lineTo !== '',
                'email' => $emailOk ? (string) preg_replace('/^(.{1,2})[^@]*@/u', '$1***@', $email) : null,
                'why' => array_values(array_filter($why)),
            ];
        }
        usort($items, fn($a, $b) => strcmp($a['time'], $b['time']));
        return ['date' => $date, 'lineRemaining' => $remaining, 'count' => $count, 'items' => $items];
    }

    /** スタッフが「今すぐ送る」：その予約の来院へ。不要の印があっても送る（スタッフの判断） */
    public static function sendNow(string $reservationId, array $by): array
    {
        $r = Db::i()->get('reservation', $reservationId);
        if (!$r) {
            throw new StoreError('not_found', '予約が見つかりません');
        }
        $date = clinic_date_of($r['startAt']);
        $key = $date . '|' . ($r['visitId'] ?? $r['patientId']);
        $visit = null;
        foreach (self::visitsOn($date) as $v) {
            if ($v['key'] === $key) {
                $visit = $v;
            }
        }
        if ($visit !== null && parse_ms((string) $visit['arrivalAt']) <= time() * 1000) {
            throw new StoreError('invalid', '来院の時刻を過ぎた予約には送れません');
        }
        if ($visit === null) {
            throw new StoreError('invalid', 'キャンセル・承認待ちの予約には送信できません');
        }
        $quota = ['remaining' => null, 'checked' => false];
        $days = (int) (new DateTimeImmutable(now_in_clinic()['date'], jst()))->diff(new DateTimeImmutable($date, jst()))->format('%r%a');
        $round = 'd' . max(0, $days);
        self::$lastWhy = [];
        $res = self::deliver($visit, $round, $quota, true);
        Auth::audit($by, 'リマインドを手動で送信（' . ($res['channel'] ?? 'なし') . '・' . $res['status'] . '）', $r['patientId']);
        if ($res['status'] !== 'sent') {
            $detail = ($res['reason'] ?? '') === 'no_contact' && self::$lastWhy ? '送信先がありません：' . implode('／', array_unique(self::$lastWhy)) : self::reasonText($res['reason'] ?? '');
            throw new StoreError('invalid', $detail);
        }
        return $res;
    }

    public static function reasonText(string $reason): string
    {
        return match ($reason) {
            'optout' => 'この患者は自動配信しない設定です',
            'no_contact' => '送信先がありません（LINE 連携・メールアドレス・送信方法の設定を確認してください）',
            'line_quota' => 'LINE の今月の残り通数が不足しているため、送信しませんでした',
            'line_token' => 'LINE チャネルアクセストークンが拒否されました（Messaging API チャネルの「チャネルアクセストークン（長期）」であるか、再発行で無効になっていないかを確認してください）',
            'line_400' => 'LINE で送信先が拒否されました（予約フォームと公式アカウントが同じプロバイダーか、患者が公式アカウントを友だち追加しているかを確認してください）',
            'line_403' => 'LINE でこの送信方法が許可されていません（チャネルの設定を確認してください）',
            'line_limit' => 'LINE の送信上限に達しました（今月の無料通数を使い切った可能性があります）',
            'request_mismatch' => '予約申請の氏名・生年月日がこの患者と一致しないため、LINE では送信しませんでした（予約申請IDを確認してください）',
            'mail_failed' => 'メールを送れませんでした（送信サーバー（SMTP）が未設定です）',
            'smtp_connect' => '送信サーバーにつながりませんでした（サーバー名・ポートを確認してください）',
            'smtp_auth' => '送信サーバーのユーザー名かパスワードが違います',
            'smtp_tls', 'smtp_greeting', 'smtp_ehlo' => '送信サーバーとのやりとりに失敗しました（ポートと暗号化の種類を確認してください）',
            'smtp_rcpt', 'smtp_rejected', 'smtp_data' => '送信サーバーがこのメールを受け付けませんでした（送信元アドレスがそのサーバーのものか確認してください）',
            default => '送信できませんでした' . ($reason !== '' ? "（{$reason}）" : ''),
        };
    }

    /** 1つの来院へ送る。送り先を順に試し、予約の reminder を書き換える */
    private static function deliver(array $v, string $round, array &$quota, bool $manual): array
    {
        $s = self::settings();
        $p = $v['patient'];
        $pref = $p['contactPref'] ?? 'auto';
        if (!$manual && (!empty($p['reminderOptOut']) || $pref === 'none')) {
            return self::mark($v, ['status' => 'skipped', 'channel' => null, 'reason' => 'optout'], $round);
        }
        // 送り先の LINE：その予約を申し込んだ LINE → スタッフが確かめて紐付けた患者の LINE の順
        $lineTo = $v['lineTo'] ?? ($p['lineUserId'] ?? '');
        $order = $pref === 'email' ? ['email', 'line'] : ['line', 'email'];
        $lastError = 'no_contact';
        $why = [];
        foreach ($order as $ch) {
            if ($ch === 'line') {
                if (!$s['useLine'] || self::lineToken() === '' || $lineTo === '') {
                    $why[] = !$s['useLine'] ? 'LINE で送信「しない」設定'
                        : (self::lineToken() === '' ? 'LINE チャネルアクセストークン未設定'
                        : (!empty($v['requestNotFound']) ? '予約申請ID（申請IDの欄・メモ）の LINE が見つからない'
                        : (!empty($v['requestMismatch']) ? '予約申請の氏名・生年月日が患者と不一致' : 'LINE未連携（申請IDなし）')));
                    continue;
                }
                if (!$quota['checked']) {
                    $quota['remaining'] = self::lineRemaining();
                    $quota['checked'] = true;
                }
                if ($quota['remaining'] !== null && $quota['remaining'] <= (int) $s['lineReserve']) {
                    $lastError = 'line_quota';
                    continue;
                }
                [$ok, $err] = self::pushLine((string) $lineTo, self::compose($v, $round, 'line')['text']);
                if ($ok) {
                    if ($quota['remaining'] !== null) {
                        $quota['remaining']--;
                    }
                    return self::mark($v, ['status' => 'sent', 'channel' => 'line'], $round);
                }
                if ($err === 'line_limit') {
                    // 上限に達したら、この回の残りの人には LINE を試さず、はじめからメールに回す
                    $quota = ['remaining' => 0, 'checked' => true];
                }
                $lastError = $err;
            } else {
                if (!$s['useEmail'] || $s['fromEmail'] === '' || empty($p['email']) || !filter_var($p['email'], FILTER_VALIDATE_EMAIL)) {
                    $why[] = !$s['useEmail'] ? 'メールで送信「しない」設定'
                        : ($s['fromEmail'] === '' ? '送信元メールアドレス未設定' : (empty($p['email']) ? 'メールアドレス未回答' : '患者のメールアドレスの形式が不正'));
                    continue;
                }
                $m = self::compose($v, $round, 'email');
                [$ok, $err] = self::sendMail((string) $p['email'], $m['subject'], $m['text']);
                if ($ok) {
                    return self::mark($v, ['status' => 'sent', 'channel' => 'email'], $round);
                }
                $lastError = $err;
            }
        }
        if ($lastError === 'no_contact' && !empty($v['requestMismatch'])) {
            $lastError = 'request_mismatch';
        }
        self::$lastWhy = $why;
        $status = in_array($lastError, ['no_contact', 'line_quota', 'request_mismatch'], true) ? 'skipped' : 'failed';
        return self::mark($v, ['status' => $status, 'channel' => null, 'reason' => $lastError], $round);
    }

    /** 同じ来院の予約すべてに、リマインドの状態を書く（予約の版は上げない＝画面の編集とぶつからない） */
    private static function mark(array $v, array $res, string $round): array
    {
        $now = now_iso();
        foreach ($v['reservations'] as $r) {
            $cur = Db::i()->get('reservation', $r['id']);
            if (!$cur) {
                continue;
            }
            $cur['reminder'] = array_filter(['status' => $res['status'], 'updatedAt' => $now, 'channel' => $res['channel'], 'round' => $round, 'reason' => $res['reason'] ?? null], fn($x) => $x !== null);
            Db::i()->put('reservation', $r['id'], $cur);
        }
        return $res;
    }

    // ---- 文面 ----

    public static function compose(array $v, string $round, string $channel): array
    {
        $s = self::settings();
        $clinic = Store::clinic();
        $d = (new DateTimeImmutable($v['arrivalAt']))->setTimezone(jst());
        $week = ['日', '月', '火', '水', '木', '金', '土'][(int) $d->format('w')];
        $vars = [
            '{患者名}' => (string) $v['patient']['name'],
            '{院名}' => (string) ($clinic['docName'] ?? '') ?: (string) $clinic['name'],
            '{院の電話}' => (string) ($clinic['phone'] ?? ''),
            '{いつ}' => match ((int) substr($round, 1)) {
                0 => '本日',
                1 => '明日',
                2 => '明後日',
                default => $d->format('n') . '月' . $d->format('j') . "日（{$week}）",
            },
            '{日付}' => $d->format('n') . '月' . $d->format('j') . "日（{$week}）",
            '{時刻}' => $d->format('G:i'),
            // 文面に {メニュー} を書いたときだけ入る。名前はメニューごとの「{メニュー} に表示する名前」（空ならメニュー名）
            '{メニュー}' => implode('・', $v['menuNames']),
            // 文面に {問診票} を書いたときだけ入る。初めての来院で問診票がまだの人にだけ、記入の入口を案内する（それ以外は空）
            '{問診票}' => self::questionnaireLine($v, $channel),
        ];
        $text = strtr((string) $s['template'], $vars);
        // タトゥー除去（日曜）の予約には、日曜のご来院の案内（入口・到着の連絡・呼び出し）を最後に足す
        if (TattooBooking::inVisit($v)) {
            $text = rtrim($text) . "\n\n【ご来院前のお願い】\n" . TattooBooking::NO_MAKEUP . "\n\n【日曜日・限定メニュー日のご来院について】\n" . implode("\n", TattooBooking::VISIT_NOTICE);
        }
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);
        return ['subject' => '【' . $vars['{院名}'] . '】' . $vars['{いつ}'] . 'のご予約のお知らせ', 'text' => $text];
    }

    private static function questionnaireLine(array $v, string $channel): string
    {
        $pid = (string) ($v['patient']['id'] ?? '');
        if ($pid === '' || Store::questionnaireState($pid, (string) $v['date']) !== 'missing') {
            return '';
        }
        // LINE は LINE の中で開く問診票（氏名などの記入が要らない）。メールは誰でも開ける問診票
        $url = $channel === 'line' ? LineLink::liffUrl() : (string) (config()['monshin_url'] ?? '');
        $url = $url !== '' ? $url : LineLink::liffUrl();
        return $url !== '' ? "問診票のご記入がまだでしたら、ご来院前にこちらからお願いいたします。\n{$url}" : '';
    }

    // ---- 送信 ----

    private static function http(string $method, string $url, array $headers, ?string $body): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($method, $url, $headers, $body);
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body ?? '',
            'timeout' => 10,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
        $line = is_array($http_response_header ?? null) ? (string) ($http_response_header[0] ?? '') : '';
        $code = preg_match('/\s(\d{3})\s/', $line, $m) ? (int) $m[1] : 0;
        return [$code, is_string($raw) ? $raw : ''];
    }

    private static function pushLine(string $to, string $text): array
    {
        $body = json_encode(['to' => $to, 'messages' => [['type' => 'text', 'text' => mb_substr($text, 0, 4900)]]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // 再送しても二重に届かないよう、1通ごとに UUID（v4）を付ける
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $retryKey = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
        [$code, $raw] = self::http('POST', self::LINE_API . '/message/push', [
            'Content-Type: application/json',
            'Authorization: Bearer ' . self::lineToken(),
            'X-Line-Retry-Key: ' . $retryKey,
        ], $body);
        if ($code === 200) {
            return [true, null];
        }
        // 患者情報を含まない理由だけを残す
        return [false, $code === 429 ? 'line_limit' : ($code === 401 ? 'line_token' : 'line_' . $code)];
    }

    /** 今月あと何通 LINE で送れるか（わからなければ null） */
    private static function lineRemaining(): ?int
    {
        $h = ['Authorization: Bearer ' . self::lineToken()];
        [$c1, $q] = self::http('GET', self::LINE_API . '/message/quota', $h, null);
        [$c2, $u] = self::http('GET', self::LINE_API . '/message/quota/consumption', $h, null);
        if ($c1 !== 200 || $c2 !== 200) {
            return null;
        }
        $q = json_decode($q, true);
        $u = json_decode($u, true);
        if (!is_array($q) || !is_array($u) || ($q['type'] ?? '') !== 'limited') {
            return null;
        }
        return max(0, (int) ($q['value'] ?? 0) - (int) ($u['totalUsage'] ?? 0));
    }

    /** 添付つきで1通送る（予約表の PDF など。添付はパスワード付きにしてから渡す） */
    public static function sendAttachment(string $to, string $subject, string $text, string $filename, string $bytes, string $type): array
    {
        return self::sendMail($to, $subject, $text, ['name' => $filename, 'bytes' => $bytes, 'type' => $type]);
    }

    /** LINE で文面を1通送る（LINE の中で開いた予約ページの確定の連絡）。送れれば [true, null]、だめなら [false, 理由] */
    public static function pushText(string $to, string $text): array
    {
        if (self::lineToken() === '' || !preg_match('/^U[0-9a-f]{32}$/', $to)) {
            return [false, 'line_unavailable'];
        }
        return self::pushLine($to, $text);
    }

    /**
     * 公式アカウントの友だち追加のアドレス（https://line.me/R/ti/p/@…）。Messaging API の bot/info の basicId から作り、1日覚えておく。わからなければ空
     */
    public static function friendUrl(): string
    {
        if (self::lineToken() === '') {
            return '';
        }
        $cache = Db::i()->meta('lineBotInfo');
        if (is_array($cache) && ($cache['basicId'] ?? '') !== '' && (time() - strtotime((string) $cache['at'])) < 86400) {
            return 'https://line.me/R/ti/p/' . rawurlencode($cache['basicId']);
        }
        [$code, $raw] = self::http('GET', self::LINE_API . '/info', ['Authorization: Bearer ' . self::lineToken()], '');
        $id = $code === 200 ? (string) (json_decode($raw, true)['basicId'] ?? '') : '';
        if (!preg_match('/^@[0-9a-z_.-]{2,40}$/i', $id)) {
            return is_array($cache) && ($cache['basicId'] ?? '') !== '' ? 'https://line.me/R/ti/p/' . rawurlencode($cache['basicId']) : '';
        }
        Db::i()->setMeta('lineBotInfo', ['basicId' => $id, 'at' => now_iso()]);
        return 'https://line.me/R/ti/p/' . rawurlencode($id);
    }

    /** その LINE の人が公式アカウントを友だち追加しているか（true／false。わからなければ null） */
    public static function isFriend(string $uid): ?bool
    {
        if (self::lineToken() === '' || !preg_match('/^U[0-9a-f]{32}$/', $uid)) {
            return null;
        }
        [$code] = self::http('GET', self::LINE_API . '/profile/' . $uid, ['Authorization: Bearer ' . self::lineToken()], '');
        return $code === 200 ? true : ($code === 404 ? false : null);
    }

    /** 文面だけのメールを1通送る（オンラインカウンセリングの予約の確定など） */
    public static function sendText(string $to, string $subject, string $text): array
    {
        return self::sendMail($to, $subject, $text);
    }

    /** メールを送れる設定か（送信元のアドレスがある） */
    public static function mailReady(): bool
    {
        return self::settings()['fromEmail'] !== '';
    }

    private static function sendMail(string $to, string $subject, string $text, ?array $attach = null): array
    {
        $s = self::settings();
        $from = $s['fromEmail'];
        $name = $s['fromName'] !== '' ? $s['fromName'] : (string) Store::clinic()['name'];
        $headers = ['From: ' . mb_encode_mimeheader($name, 'UTF-8') . " <{$from}>"];
        if ($s['replyTo'] !== '') {
            $headers[] = 'Reply-To: ' . $s['replyTo'];
        }
        if (self::$transport !== null) {
            [$code] = (self::$transport)('MAIL', $to, $headers, $subject . "\n\n" . $text);
            return $code === 200 ? [true, null] : [false, 'mail_failed'];
        }
        if ($s['smtpHost'] !== '') {
            return self::smtpSend($s, $from, $to, $headers, $subject, $text, $attach);
        }
        if ($attach !== null) {
            return [false, 'smtp_required'];
        }
        mb_language('uni');
        $ok = @mb_send_mail($to, $subject, $text, implode("\r\n", $headers), '-f' . $from);
        return $ok ? [true, null] : [false, 'mail_failed'];
    }

    /** SMTP で1通送る（465 は最初から TLS、587 は STARTTLS。証明書は必ず確かめる）。患者情報はログに残さない */
    private static function smtpSend(array $s, string $from, string $to, array $headers, string $subject, string $text, ?array $attach = null): array
    {
        $host = (string) $s['smtpHost'];
        $port = (int) $s['smtpPort'];
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $fp = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            return [false, 'smtp_connect'];
        }
        stream_set_timeout($fp, 20);
        $read = function () use ($fp): array {
            $all = '';
            while (($line = fgets($fp, 1024)) !== false) {
                $all .= $line;
                if (strlen($line) < 4 || $line[3] !== '-') {
                    break;
                }
            }
            return [(int) substr($all, 0, 3), $all];
        };
        $cmd = function (string $c, array $ok) use ($fp, $read): bool {
            fwrite($fp, $c . "\r\n");
            return in_array($read()[0], $ok, true);
        };
        try {
            if ($read()[0] !== 220) {
                return [false, 'smtp_greeting'];
            }
            $ehlo = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.-]/', '', (string) ($_SERVER['SERVER_NAME'] ?? '')) ?: 'localhost');
            if (!$cmd($ehlo, [250])) {
                return [false, 'smtp_ehlo'];
            }
            if ($port === 587) {
                if (!$cmd('STARTTLS', [220]) || !stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    return [false, 'smtp_tls'];
                }
                if (!$cmd($ehlo, [250])) {
                    return [false, 'smtp_ehlo'];
                }
            }
            $user = (string) ($s['smtpUser'] !== '' ? $s['smtpUser'] : $from);
            $pass = self::smtpPassword();
            if ($pass !== '') {
                if (!$cmd('AUTH LOGIN', [334]) || !$cmd(base64_encode($user), [334]) || !$cmd(base64_encode($pass), [235])) {
                    return [false, 'smtp_auth'];
                }
            }
            if (!$cmd('MAIL FROM:<' . $from . '>', [250]) || !$cmd('RCPT TO:<' . $to . '>', [250, 251])) {
                return [false, 'smtp_rcpt'];
            }
            if (!$cmd('DATA', [354])) {
                return [false, 'smtp_data'];
            }
            $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
            $msg = implode("\r\n", [
                ...$headers,
                'To: <' . $to . '>',
                'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8'),
                'Date: ' . date(DATE_RFC2822),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
                'MIME-Version: 1.0',
                ...($attach === null ? [
                    'Content-Type: text/plain; charset=UTF-8',
                    'Content-Transfer-Encoding: base64',
                    '',
                    rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", $text)), 76, "\r\n")),
                ] : (function () use ($attach, $text) {
                    $b = 'b' . bin2hex(random_bytes(12));
                    return [
                        "Content-Type: multipart/mixed; boundary=\"{$b}\"",
                        '',
                        "--{$b}",
                        'Content-Type: text/plain; charset=UTF-8',
                        'Content-Transfer-Encoding: base64',
                        '',
                        rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", $text)), 76, "\r\n")),
                        "--{$b}",
                        "Content-Type: {$attach['type']}; name=\"{$attach['name']}\"",
                        'Content-Transfer-Encoding: base64',
                        "Content-Disposition: attachment; filename=\"{$attach['name']}\"",
                        '',
                        rtrim(chunk_split(base64_encode($attach['bytes']), 76, "\r\n")),
                        "--{$b}--",
                    ];
                })()),
            ]);
            fwrite($fp, $msg . "\r\n.\r\n");
            if ($read()[0] !== 250) {
                return [false, 'smtp_rejected'];
            }
            $cmd('QUIT', [221]);
            return [true, null];
        } finally {
            fclose($fp);
        }
    }

    /** メールの送信を試す（設定画面の「テスト送信」）。送信先は院のアドレスだけ */
    public static function testMail(string $to, array $by): array
    {
        $s = self::settings();
        if ($s['fromEmail'] === '') {
            throw new StoreError('invalid', '送信元メールアドレスを先に保存してください');
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new StoreError('invalid', '送信先のメールアドレスの形式が正しくありません');
        }
        [$ok, $err] = self::sendMail($to, 'リマインドのテスト送信', "LANE RESERVE からのテスト送信です。\nこのメールが届いていれば、リマインドをメールで送れます。");
        Auth::audit($by, 'リマインドのメールをテスト送信（' . ($ok ? '成功' : '失敗 ' . $err) . '）');
        if (!$ok) {
            throw new StoreError('invalid', 'テスト送信に失敗しました（' . self::reasonText((string) $err) . '）');
        }
        return ['ok' => true];
    }
}

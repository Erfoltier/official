<?php
/**
 * ホームページ（WordPress）の「特別診療日の設定」に自動で書く3か月分の日付（院長 12/7）。
 * WordPress の追加機能 ishida-special-days-sync（wordpress/ishida-special-days-sync）が1日1回読む。
 * 祝日と診療日だけ（患者情報・秘密の値は無い）
 */
declare(strict_types=1);

require __DIR__ . '/../lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    echo json_encode(['ok' => true, 'months' => HomepageDays::homepageMonths()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false]);
}

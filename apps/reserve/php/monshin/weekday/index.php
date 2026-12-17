<?php
/**
 * 水曜・祝日の予約ページ（院長 12/9）。日曜の予約ページ（../tattoo/）と同じ画面・同じ予約の決め方を、水曜・祝日の形で出す。
 * 公開（予約申請フォームと入れ替え）するまでは、設定のプレビューの印（スタッフのデモ）でしか開かない（clinic.weekdayLive）
 */
declare(strict_types=1);

const TT_WEEKDAY = true;
require __DIR__ . '/../tattoo/index.php';

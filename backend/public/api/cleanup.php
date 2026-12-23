<?php

declare(strict_types=1);

// 避免 PHP 錯誤直接顯示給使用者，
// 防止伺服器路徑及內部資訊外洩。
ini_set('display_errors', '0');

// 載入現有的請求檢查及回應工具。
require_once dirname(__DIR__, 2) . '/src/request.php';

// 清理會涉及資料刪除，因此只接受 POST 請求。
// 使用者直接在瀏覽器輸入網址時，會被拒絕。
requireRequestMethod('POST');

try {
    // 載入現有的 CSRF 驗證、資料庫連線及會員管理函式。
    require_once dirname(__DIR__, 2) . '/src/csrf.php';
    require_once dirname(__DIR__, 2) . '/src/database.php';
    require_once dirname(__DIR__, 2) . '/src/user.php';

    // 第一步：確認請求來自允許的網站。
    // 沿用 app.php 裡面的 allowed_origins 設定。
    requireAllowedOrigin();

    // 第二步：確認這次操作具有有效的 CSRF Token。
    // 避免其他網站直接利用訪客的瀏覽器觸發操作。
    requireCsrfToken();

    // 第三步：釋放目前的 Session 鎖。
    // 清理工作不需要修改會員的登入狀態，
    // 因此讓其他 API 可以繼續使用這個 Session。
    session_write_close();

    // 第四步：取得會員清理設定。
    // 如果沒有 cleanup 設定，就使用空陣列。
    $cleanup = appConfig()['cleanup'] ?? [];

    // 如果沒有啟用清理功能，就直接結束。
    // 本機環境不需要連線資料庫執行清理。
    if (($cleanup['enabled'] ?? false) !== true) {
        sendSuccess([
            'enabled' => false,
            'membersRemoved' => false,
        ]);
    }

    // 第五步：建立資料庫連線。
    $pdo = connectDatabase();

    // 第六步：執行先前建立的每日清理函式。
    //
    // 這支函式會自行確認今天是否已經執行過，
    // 並負責篩選及清除符合條件的會員。
    // 前端無法自行指定要刪除的會員或保留天數。
    // 執行會員清理，並取得這次實際刪除的會員數量。
    //
    // 原本的 runDailyUserCleanup() 就有回傳數量，
    // 只是之前沒有使用變數接收這個結果。
    //
    // 例如：
    // 0 代表沒有刪除會員，或今天已經執行過清理。
    // 1 代表刪除了一位會員。
    // 2 代表刪除了兩位會員。
    $deletedCount = runDailyUserCleanup($pdo, $cleanup);

    // 第七步：將清理結果回傳給前端。
    sendSuccess([
        'enabled' => true,

        // > 0 代表判斷刪除數量是否大於零。
        //
        // 如果有刪除會員，就回傳 true。
        // 如果沒有刪除會員，就回傳 false。
        //
        // 前端只需要知道是否有人被清除，
        // 不需要知道刪除了誰或實際刪除幾人。
        'membersRemoved' => $deletedCount > 0,
    ]);
} catch (Throwable $error) {

    // 清理發生問題時，記錄到伺服器錯誤日誌。
    // 不將內部錯誤詳細資訊傳給一般使用者。
    error_log('LifeCharge daily user cleanup failed.');

    sendError(
        'CLEANUP_UNAVAILABLE',
        '會員清理功能暫時無法執行。',
        503
    );
}

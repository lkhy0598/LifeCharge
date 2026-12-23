<?php

// 本檔提供「查詢會員、確認登入、檢查註冊欄位」的共用工具。
// 會員 API 和購買 API 都會用到，避免每支重寫相同身份檢查。
// PDO 是資料庫連線工具；$pdo 由外面傳入，本檔不自行決定要連哪個資料庫。
// 查詢使用 prepare() 先準備 SQL，再 execute() 分開傳入資料，避免把輸入當查詢指令。

declare(strict_types=1);
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/response.php';

// ============================================================
// 計算展示會員的帳號到期時間
// ============================================================

// int $userId：目前會員的編號。
// string $createdAt：會員註冊時間。
//
// ?string 代表這個函式可能回傳兩種結果：
// 1. 字串，例如 2026-12-29T07:00:00Z，代表帳號到期時間。
// 2. null，代表帳號沒有到期限制。
function getMemberExpiresAt(int $userId, string $createdAt): ?string
{
    // 第一步：取得網站的會員清理設定。
    // 如果沒有設定 cleanup，就使用空陣列。
    $cleanup = appConfig()['cleanup'] ?? [];

    // 第二步：確認目前環境是否啟用會員清理。
    //
    // 本機環境沒有啟用，因此會員不會過期。
    // InfinityFree 有啟用，才會繼續計算期限。
    if (($cleanup['enabled'] ?? false) !== true) {
        return null;
    }

    // 第三步：取得永久保留的會員編號及保留天數。
    // 沿用原本的設定，避免不同地方分別設定天數。
    $protectedIds = $cleanup['protected_user_ids'] ?? null;
    $retentionDays = $cleanup['retention_days'] ?? null;

    // 確認保護名單設定正確，且包含原始六位會員。
    // 如果設定有誤，就停止計算，避免誤判會員期限。
    if (
        !is_array($protectedIds)
        || array_diff([1, 2, 3, 4, 5, 6], $protectedIds) !== []
    ) {
        throw new RuntimeException('會員保護設定錯誤。');
    }

    // 確認保留天數是大於零的整數。
    if (!is_int($retentionDays) || $retentionDays < 1) {
        throw new RuntimeException('會員保留天數設定錯誤。');
    }

    // 第四步：確認目前會員是否為永久保留會員。
    //
    // in_array() 用來判斷某個值是否存在於陣列中。
    // 第三個參數 true 代表數值及資料型別都必須相同。
    //
    // 如果會員編號存在於保護名單，就不設定到期時間。
    if (in_array($userId, $protectedIds, true)) {
        return null;
    }

    // 第五步：將資料庫中的註冊時間轉成 PHP 日期物件。
    //
    // 資料庫使用 UTC 時間，因此這裡也指定 UTC，
    // 避免因為伺服器所在國家的時區不同而算錯。
    $registeredAt = new DateTimeImmutable(
        $createdAt,
        new DateTimeZone('UTC')
    );

    // 第六步：將註冊時間加上設定的保留天數。
    //
    // 目前設定為 7 天，因此實際執行相當於 +7 days。
    // 即使會員重新登入，也不會重新計算註冊時間。
    $expiresAt = $registeredAt->modify("+{$retentionDays} days");

    // 第七步：轉成前端 JavaScript 可以辨識的日期格式。
    //
    // 例如 2026-12-29T07:00:00Z。
    // T 用來分隔日期與時間。
    // Z 代表這個時間採用 UTC 時區。
    return $expiresAt->format('Y-m-d\TH:i:s\Z');
}

// ============================================================
// 判斷會員帳號是否已經過期
// ============================================================

// ?string $expiresAt 代表傳入的資料可以是日期字串或 null。
//
// bool 代表這個函式只會回傳兩種結果：
// true：會員已過期。
// false：會員尚未過期，或永久保留。
function isMemberExpired(?string $expiresAt): bool
{
    // 如果沒有到期時間，代表這個會員不受期限限制。
    // 例如原始六位會員及本機環境的會員。
    if ($expiresAt === null) {
        return false;
    }

    // 將到期時間字串轉換成 PHP 可以比較的日期物件。
    $expiration = new DateTimeImmutable($expiresAt);

    // 取得伺服器目前的 UTC 時間。
    $now = new DateTimeImmutable(
        'now',
        new DateTimeZone('UTC')
    );

    // >= 代表大於或等於。
    //
    // 如果目前時間已經到達或超過會員到期時間，
    // 就回傳 true，表示會員已經過期。
    //
    // 如果目前時間還沒到達期限，
    // 就回傳 false，表示會員仍然可以使用。
    return $now >= $expiration;
}

// 用途：依會員編號取得可回傳前端的會員資料，並附上已擁有遊戲編號。
// 輸入是連線與會員編號；回傳會員陣列，找不到則 null。?array 就是可回陣列或 null。
// SELECT 只列公開欄位，沒有取密碼；AS displayName 把資料庫欄位換成前端名稱。
function findPublicUserById(PDO $pdo, int $userId): ?array
{
    // 第一步先準備固定 SQL；:id 是之後傳值的位置，不把會員編號直接拼成查詢指令。
    $statement = $pdo->prepare(
        'SELECT
            id,
            username,
            email,
            display_name AS displayName,
            avatar,
            created_at
         FROM users
         WHERE id = :id'
    );

    // 第二步分開提供會員編號再執行；fetch 讀出一位會員，找不到是 false，而不是空會員物件。
    $statement->execute(['id' => $userId]);
    $user = $statement->fetch();

    // 沒找到就 return null，交由呼叫者決定回 401 或其他處理；此函式不直接假造身份。
    if ($user === false) {
        return null;
    }

    // 第三步查該會員擁有權，只選 game_id 並固定排序，避免把全部會員的遊戲都回傳。
    $statement = $pdo->prepare(
        'SELECT game_id
         FROM user_games
         WHERE user_id = :user_id
         ORDER BY game_id'
    );

    $statement->execute(['user_id' => $userId]);

    // PDO 部分數值可能以字串回傳，用 (int) 明確轉整數，讓前端身份比較不因文字／數字不同失敗。
    $user['id'] = (int) $user['id'];
    // 使用會員編號及註冊時間，計算帳號到期時間。
    // 將結果放入 expiresAt 欄位，稍後一起回傳給前端。
    $user['expiresAt'] = getMemberExpiresAt(
        $user['id'],
        $user['created_at']
    );

    // created_at 只用來計算到期時間。
    // unset() 會移除陣列中的指定欄位，
    // 不會刪除資料庫裡面的註冊時間。
    unset($user['created_at']);
    // fetchAll(FETCH_COLUMN) 只取查詢結果第一欄，得到遊戲編號清單。
    // array_map() 對每一項做相同轉換；fn 是簡短函式，(int) 明確將編號轉成整數。
    $user['purchasedGames'] = array_map(
        static fn($id): int => (int) $id,
        $statement->fetchAll(PDO::FETCH_COLUMN)
    );

    return $user;
}

// 用途：登入時依帳號或 Email 找到編號與密碼雜湊，供 login.php 比對。
// 這份結果含 passwordHash，只在後端使用，不直接回傳網頁。
// 有 @ 視為 Email；SQL 欄位名稱只從固定選項挑選，使用者文字仍分開綁定。
function findLoginUser(PDO $pdo, string $identifier): ?array
{
    // 帳號禁止包含 @，因此可以明確區分 Email 與帳號。
    // 有 @ 選 email，否則 username；這個欄位名只來自兩個固定值，使用者輸入不會變成欄位或指令。
    $column = str_contains($identifier, '@')
        ? 'email'
        : 'username';

    // 欄位名稱只來自上面的固定選項；
    // 使用者輸入仍透過參數綁定。
    $statement = $pdo->prepare(
        "SELECT id, password_hash
         FROM users
         WHERE {$column} = :identifier
         LIMIT 1"
    );

    // 將登入 identifier 分開綁定到已準備的查詢，LIMIT 1 只取一位；密碼雜湊只供後端比對。
    $statement->execute([
        'identifier' => $identifier,
    ]);

    $user = $statement->fetch();

    if ($user === false) {
        return null;
    }

    // 回傳登入內部需要的 id 與 passwordHash；不是公開會員回應，login.php 會另外查公開欄位。
    return [
        'id' => (int) $user['id'],
        'passwordHash' => $user['password_hash'],
    ];
}

// ?int 表示有登入就回傳正整數編號，訪客則回傳 null。
// 這一步只讀 Session，帳號是否仍有效要等查到會員資料後才能判斷。
function getSessionMemberId(): ?int
{
    startAppSession();

    // 只從已開啟的後端 Session 取身份；?? null 在沒欄位時用 null，不接受前端自己指定會員。
    $userId = $_SESSION['user_id'] ?? null;

    // 兩個條件都符合才採用這個編號，避免把無效值拿去查資料庫。
    return is_int($userId) && $userId > 0 ? $userId : null;
}

// 報價和購買需要登入。訪客在這裡就會收到 401，不能繼續操作。
function requireMemberId(): int
{
    $userId = getSessionMemberId();
    if ($userId === null) {
        sendError(
            'UNAUTHENTICATED',
            '請先登入。',
            401
        );
    }

    return $userId;
}

// 用途：除了 Session 已登入，還確認資料庫中會員仍存在。
// 傳入 PDO，回傳完整公開會員；會員已刪除時清除舊身份並要求重新登入。
// 連線故障會發出錯誤，不當作會員自行登出。
function requireAuthenticatedMember(PDO $pdo): array
{
    // 第一步：取得目前登入會員的編號。
    // 如果沒有登入，requireMemberId() 會直接回傳 401，
    // 不會繼續執行下面的程式。
    $userId = requireMemberId();

    // 第二步：向資料庫取得這位會員的最新資料。
    // 即使瀏覽器仍保留登入狀態，
    // 也必須確認資料庫中是否還有這位會員。
    $user = findPublicUserById($pdo, $userId);

    // 第三步：取得會員帳號的到期時間。
    //
    // 如果資料庫中仍然存在這位會員，
    // 就優先使用資料庫計算出來的最新到期時間。
    if ($user !== null) {
        $expiresAt = $user['expiresAt'];

        // 同步更新 Session 裡面的到期時間。
        // 即使日後會員被背景清理刪除，
        // 仍然可以使用最後一次確認的到期時間。
        $_SESSION['expires_at'] = $expiresAt;
    } else {
        // 如果資料庫已經找不到這位會員，
        // 就改用登入時儲存在 Session 的到期時間。
        //
        // ?? null 表示如果 Session 沒有這個欄位，
        // 就使用 null，避免讀取不存在的資料。
        //
        // 例如網站更新前就已經登入的舊 Session，
        // 可能還沒有 expires_at 這個欄位。
        $expiresAt = $_SESSION['expires_at'] ?? null;
    }

    // 將取得的到期時間交給共用函式判斷。
    //
    // true：帳號已經過期。
    // false：尚未過期，或沒有可供判斷的到期時間。
    $expired = isMemberExpired($expiresAt);

    // 第四步：判斷是否需要強制登出。
    //
    // $user === null：會員已經不存在。
    // $expired：會員存在，但已經超過使用期限。
    //
    // || 代表只要其中一個條件成立，
    // 就必須解除目前的登入狀態。
    if ($user === null || $expired) {

        // 清空伺服器記錄的登入資料，
        // 包含會員編號、最後活動時間及 CSRF Token。
        $_SESSION = [];

        // 重新產生 Session 編號。
        // true 代表同時刪除舊的 Session 資料。
        //
        // 如果重新產生失敗，就交由外層處理錯誤。
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Session could not be renewed.');
        }

        // 第五步：如果確認是帳號已過期，
        // 就提供專屬的錯誤代碼及提示訊息。
        //
        // 前端收到 ACCOUNT_EXPIRED 後，
        // 就能知道這次登出是因為帳號使用期限已到。
        if ($expired) {
            sendError(
                'ACCOUNT_EXPIRED',
                '您的展示帳號已過期，請重新註冊。',
                401
            );
        }

        // 如果會員已經不存在，但無法確認刪除原因，
        // 則維持原本的未登入處理方式。
        sendError(
            'UNAUTHENTICATED',
            '請重新登入。',
            401
        );
    }

    // 第六步：會員存在且尚未過期，
    // 將會員資料交給後續程式繼續使用。
    return $user;
}

// 用途：把註冊輸入整理並檢查格式，通過才回傳帳號、Email、名稱與原密碼。
// $fields 收集各欄位錯誤，一次回給畫面；此函式不新增會員，也不負責查重。
// 密碼不能 trim，否則會擅自改掉使用者輸入；新會員至少 8 字元，最多 72 bytes。
function validateRegistration(array $input): array
{
    // 準備收集每個錯誤欄位，而不是檢查到第一個就停，讓前端可一次指出多處問題。
    $fields = [];

    // 先確認欄位是文字才去頭尾空白；?? null 避免欄位未提供時直接存取出錯。
    // 條件 ? 結果A : 結果B，這裡不合法的輸入先整理為空字串，接著統一檢查。
    $username = is_string($input['username'] ?? null)
        ? trim($input['username'])
        : '';

    $email = is_string($input['email'] ?? null)
        ? trim($input['email'])
        : '';

    $displayName = is_string($input['displayName'] ?? null)
        ? trim($input['displayName'])
        : '';

    // 密碼保持原樣，不移除前後空白。
    $password = is_string($input['password'] ?? null)
        ? $input['password']
        : '';

    // preg_match() 用一組格式規則檢查帳號：從頭到尾只能是指定字元，長度 3～50。
    // 這種用來描述文字格式的寫法稱為正規表示式，不是 SQL。
    // 正規表示式中的 \A／\z 要求整段帳號符合，{3,50} 是長度，字元清單只允許英文數字 _ -。
    if (!preg_match('/\A[A-Za-z0-9_-]{3,50}\z/', $username)) {
        $fields['username'] =
            '帳號須為 3～50 字元，只能使用英文字母、數字、底線與連字號。';
    }

    if (
        // Email 要合法格式且不能超過資料庫欄位 bytes；filter_var 的驗證失敗明確等於 false。
        strlen($email) > 254
        || filter_var($email, FILTER_VALIDATE_EMAIL) === false
    ) {
        $fields['email'] = '請輸入有效的 Email，最多 254 bytes。';
    }

    // mb_strlen(..., UTF-8) 計算文字字元數；strlen() 計算 bytes（儲存大小）。
    // 中文字通常占多個 bytes，因此「8 個字」和「8 bytes」不是同一件事。
    $displayNameLength = mb_strlen($displayName, 'UTF-8');

    // 名稱以字元數檢查 1～100，和 Email／密碼的 bytes 上限不同，不把每個中文字當一個 byte。
    if ($displayNameLength < 1 || $displayNameLength > 100) {
        $fields['displayName'] = '顯示名稱須為 1～100 字元。';
    }

    if (
        // 新密碼至少 8 個字元、最多 72 bytes；另外拒絕空白、特殊空白與空字元，避免輸入與雜湊處理不一致。
        mb_strlen($password, 'UTF-8') < 8
        || strlen($password) > 72
        || preg_match('/[\s\p{Z}\x{FEFF}]/u', $password) !== 0
        || str_contains($password, "\0")
    ) {
        $fields['password'] =
            '密碼至少 8 字元、最多 72 bytes，且不可包含空白或空字元。';
    }

    // 有任何欄位錯誤就回 400 並附 fields；沒有錯誤才到最後 return 正規化的四個欄位。
    if ($fields !== []) {
        sendError(
            'VALIDATION_FAILED',
            '請檢查註冊資料。',
            400,
            $fields
        );
    }

    // 驗證完成才交回帳號、Email、名稱與原密碼；這裡不查唯一性，也不執行 INSERT，後續 register.php 才寫入。
    return [
        'username' => $username,
        'email' => $email,
        'displayName' => $displayName,
        'password' => $password,
    ];
}

// ============================================================
// 自動清理會員：找出已超過保留期限的會員
// ============================================================

// PDO $pdo：接收已經建立好的資料庫連線。
// array $cleanup：接收 app.php 裡面的 cleanup 清理設定。
// : array：表示這支函式執行完畢後，會回傳一個陣列。
// 例如 [7, 8, 10]，代表這三位會員符合清理條件。
// 如果沒有人符合條件，就回傳空陣列 []。
// 這支函式只負責查詢，不會刪除任何資料。
function findExpiredUserIds(PDO $pdo, array $cleanup, int $now): array
{
    // 第一步：確認網站是否允許自動清理。

    // ?? false 表示如果沒有設定 enabled，就預設為關閉。
    // !== true 表示只要沒有明確設定為 true，就停止執行。
    // 避免本機環境沒有清理設定時，意外清除會員資料。
    if (($cleanup['enabled'] ?? false) !== true) {
        return [];
    }

    // 第二步：取得會員保留天數及受保護的會員編號。

    $retentionDays = $cleanup['retention_days'] ?? null;
    $protectedIds = $cleanup['protected_user_ids'] ?? null;

    // 第三步：檢查保留天數是否正確。

    // !is_int：檢查設定是否不是整數。
    // < 1：避免設定成 0 天或負數。
    // ||：只要其中一個條件成立，就停止執行。
    if (!is_int($retentionDays) || $retentionDays < 1) {
        throw new RuntimeException('會員保留天數設定錯誤。');
    }

    // 第四步：檢查受保護的會員清單。

    // 如果設定不是陣列，或清單內沒有任何會員，
    // 就停止執行，避免誤將原始會員列入清理名單。
    if (!is_array($protectedIds) || $protectedIds === []) {
        throw new RuntimeException('受保護會員清單設定錯誤。');
    }

    // 逐一確認會員編號都是大於 0 的整數。
    foreach ($protectedIds as $id) {
        if (!is_int($id) || $id < 1) {
            throw new RuntimeException('受保護會員編號格式錯誤。');
        }
    }

    // 額外確認原始 6 位會員都有受到保護。
    // array_diff 會找出第一個陣列中，第二個陣列沒有的值。
    // 如果結果不是空陣列，表示有原始會員被漏掉。
    if (array_diff([1, 2, 3, 4, 5, 6], $protectedIds) !== []) {
        throw new RuntimeException('原始會員保護設定不完整。');
    }

    // 第五步：產生 SQL 查詢需要的問號。

    // count：計算受保護的會員有幾位。
    // array_fill：依照會員數量建立相同數量的問號。
    // implode：將這些問號使用逗號串接起來。
    //
    // 目前有 6 位受保護會員，因此結果會是：
    // ?, ?, ?, ?, ?, ?
    //
    // 每個問號稍後都會由 PDO 安全地帶入實際數值。
    $placeholders = implode(
        ', ',
        array_fill(0, count($protectedIds), '?')
    );

    // 第六步：將 PHP 提供的時間轉換成資料庫使用的日期格式。
    //
    // $now 是前面傳入的 Unix 時間戳記。
    // gmdate() 會將時間戳記轉換成 UTC 日期時間。
    //
    // Y：年份，例如 2026
    // m：月份，例如 12
    // d：日期，例如 23
    // H：小時，使用 24 小時制
    // i：分鐘
    // s：秒數
    //
    // 轉換結果例如 2026-12-22 18:01:38。
    $currentTime = gmdate('Y-m-d H:i:s', $now);

    // 準備查詢符合清理條件的會員。
    //
    // SELECT id：只取得會員編號。
    // FROM users：從會員資料表查詢。
    // NOT IN：排除受保護的原始會員。
    // AND：兩個條件必須同時成立。
    //
    // DATE_SUB(? , INTERVAL ? DAY)：
    // 第一個問號是 PHP 提供的目前時間。
    // 第二個問號是設定檔指定的保留天數。
    // DATE_SUB 會將目前時間往前扣除指定天數。
    //
    // 假設現在是 12 月 23 日下午 3 點，
    // 保留天數為 7 天，就會取得 12 月 16 日下午 3 點。
    //
    // created_at <=：註冊時間早於或等於這個時間，
    // 就代表會員已經註冊滿 7 天，符合清理條件。
    //
    // ORDER BY id：依照會員編號由小到大排列。
    $statement = $pdo->prepare(
        "SELECT id
         FROM users
         WHERE id NOT IN ($placeholders)
           AND created_at <= DATE_SUB(?, INTERVAL ? DAY)
         ORDER BY id"
    );

    // 第七步：將實際數值依照順序帶入 SQL 的問號。
    //
    // array_values()：取得受保護的會員編號。
    // array_merge()：將兩組陣列合併成一組。
    //
    // 前面是受保護的會員編號。
    // 倒數第二個是 PHP 提供的目前時間。
    // 最後一個是會員保留天數。
    //
    // 例如 [1, 2, 3, 4, 5, 6, '2026-12-22 18:01:38', 7]。
    $statement->execute(
        array_merge(
            array_values($protectedIds),
            [$currentTime, $retentionDays]
        )
    );

    // 第八步：取得查詢結果並回傳會員編號。
    //
    // PDO::FETCH_COLUMN：只取查詢結果的第一個欄位。
    // array_map：逐一處理陣列中的每一個值。
    // intval：將會員編號轉換成整數。
    //
    // 最後可能得到 [7, 8, 10]，也可能是空陣列 []。
    return array_map(
        'intval',
        $statement->fetchAll(PDO::FETCH_COLUMN)
    );
}

// ============================================================
// 自動清理會員：刪除過期會員及相關資料
// ============================================================

// PDO $pdo：接收已經建立好的資料庫連線。
// array $cleanup：接收網站的會員清理設定。
// : int：表示這支函式執行完畢後，會回傳整數。
// 例如回傳 3，代表這次成功清除了 3 位會員。
// 如果沒有會員需要清除，則回傳 0。
function deleteExpiredUsers(PDO $pdo, array $cleanup): int
{
    // 第一步：呼叫前面建立的函式，取得過期會員編號。
    //
    // 這裡直接沿用先前的篩選功能，
    // 不需要重新撰寫保留天數及原始會員的檢查。
    // 取得 PHP 伺服器目前的時間。
    //
    // time() 會回傳從 1970 年 1 月 1 日 UTC 到現在
    // 經過的總秒數，這種表示方式稱為 Unix 時間戳記。
    //
    // 因為資料庫與 PHP 伺服器的時鐘可能存在差異，
    // 所以統一由 PHP 提供目前時間。
    //
    // 後續查詢過期會員及刪除前再次確認時，
    // 都使用這一次取得的時間，確保判斷基準一致。
    $now = time();

    // 將資料庫連線、清理設定及目前時間傳入函式，
    // 取得符合清理條件的會員編號。
    $expiredUserIds = findExpiredUserIds($pdo, $cleanup, $now);

    // 如果結果是空陣列，代表沒有需要清除的會員。
    // 直接回傳 0，不繼續執行後面的刪除程式。
    if ($expiredUserIds === []) {
        return 0;
    }

    // 第二步：確認目前沒有其他尚未完成的資料庫交易。
    //
    // inTransaction() 會檢查這條資料庫連線
    // 是否正在處理其他交易。
    // 避免清理功能干擾原本正在執行的結帳交易。
    if ($pdo->inTransaction()) {
        throw new RuntimeException('目前已有其他資料庫交易正在執行。');
    }

    // 記錄這次實際成功刪除的會員人數。
    // 一開始尚未刪除任何會員，所以從 0 開始。
    $deletedCount = 0;

    // 第三步：開始資料庫交易。
    //
    // 在 commit 之前，這些刪除操作還沒有正式提交。
    // 如果中途發生錯誤，可以透過 rollBack 撤銷。
    $pdo->beginTransaction();

    try {
        // 第四步：準備再次確認會員資格的查詢。
        //
        // id = ?：只查詢目前準備清除的這位會員。
        // created_at <=：再次確認註冊時間已滿保留期限。
        // FOR UPDATE：暫時鎖住這位會員的資料列。
        //
        // 如果會員剛好正在結帳，資料庫會協調執行順序，
        // 避免清理與結帳同時修改同一位會員的資料。
        // 將前面取得的 PHP 時間轉換成 UTC 日期格式。
        // 沿用第一次查詢使用的時間，避免兩次判斷基準不同。
        $currentTime = gmdate('Y-m-d H:i:s', $now);

        // 刪除前再次確認會員是否符合清理條件。
        //
        // 第一個 ?：準備刪除的會員編號。
        // 第二個 ?：PHP 提供的目前時間。
        // 第三個 ?：設定檔指定的保留天數。
        //
        // FOR UPDATE：暫時鎖定這筆會員資料，
        // 避免其他交易同時修改這筆資料。
        $lockUser = $pdo->prepare(
            'SELECT id
             FROM users
             WHERE id = ?
               AND created_at <= DATE_SUB(?, INTERVAL ? DAY)
             FOR UPDATE'
        );

        // 第五步：準備刪除會員擁有的遊戲紀錄。
        //
        // 只刪除 user_games 中屬於這位會員的紀錄，
        // 不會刪除 games 裡面的遊戲商品。
        $deleteUserGames = $pdo->prepare(
            'DELETE FROM user_games
             WHERE user_id = ?'
        );

        // 第六步：準備刪除會員的訂單明細。
        //
        // order_items 裡面沒有直接記錄會員編號，
        // 所以必須先從 orders 找出這位會員的訂單編號。
        //
        // IN 的意思是，只要訂單編號存在於查詢結果中，
        // 就刪除該筆訂單明細。
        $deleteOrderItems = $pdo->prepare(
            'DELETE FROM order_items
             WHERE order_id IN (
                 SELECT id
                 FROM orders
                 WHERE user_id = ?
             )'
        );

        // 第七步：準備刪除會員的訂單。
        //
        // 訂單明細清除之後，才可以刪除訂單本身，
        // 避免違反資料庫的外鍵限制。
        $deleteOrders = $pdo->prepare(
            'DELETE FROM orders
             WHERE user_id = ?'
        );

        // 第八步：準備刪除會員帳號。
        //
        // WHERE id = ? 確保只刪除指定的會員，
        // 不會一次刪除整張會員資料表。
        $deleteUser = $pdo->prepare(
            'DELETE FROM users
             WHERE id = ?'
        );

        // 第九步：逐一處理符合清理條件的會員。
        //
        // 假設 $expiredUserIds 是 [7, 9, 12]，
        // 第一次執行時 $userId 是 7，
        // 第二次是 9，第三次是 12。
        foreach ($expiredUserIds as $userId) {

            // 再次確認這位會員不在保護清單內。
            //
            // in_array：檢查指定的值是否存在於陣列中。
            // 第三個參數 true：連同資料型別一起比較。
            // continue：跳過這位會員，繼續處理下一位。
            if (in_array($userId, $cleanup['protected_user_ids'], true)) {
                continue;
            }

            // 依照 SQL 中三個問號的順序帶入實際資料。
            //
            // $userId：目前正在檢查的會員編號。
            // $currentTime：PHP 提供的 UTC 時間。
            // $cleanup['retention_days']：會員保留天數。
            $lockUser->execute([
                $userId,
                $currentTime,
                $cleanup['retention_days'],
            ]);

            // fetchColumn() 取得查詢結果的第一個欄位。
            // 如果回傳 false，代表會員已不存在，
            // 或現在已經不符合清理條件。
            $lockedId = $lockUser->fetchColumn();

            // 結束這次查詢結果的讀取，
            // 讓同一條資料庫連線可以繼續執行其他指令。
            // 會員資料列的鎖仍會保留至交易結束。
            $lockUser->closeCursor();

            if ($lockedId === false) {
                continue;
            }

            // 依照資料表之間的關聯順序執行刪除。
            // 每次都只帶入目前正在處理的會員編號。

            // 1. 清除會員擁有的遊戲紀錄。
            $deleteUserGames->execute([$userId]);

            // 2. 清除會員的訂單明細。
            $deleteOrderItems->execute([$userId]);

            // 3. 清除會員的訂單。
            $deleteOrders->execute([$userId]);

            // 4. 最後清除會員帳號。
            $deleteUser->execute([$userId]);

            // rowCount() 取得剛剛刪除會員帳號的筆數。
            // 正常情況下，每次應該只刪除一位會員。
            // 如果結果不符合預期，就停止並撤銷交易。
            if ($deleteUser->rowCount() !== 1) {
                throw new RuntimeException('會員清理筆數異常。');
            }

            // ++ 表示原本的數字加 1。
            // 每成功清除一位會員，就累計一次。
            $deletedCount++;
        }

        // 第十步：所有會員都處理完成，正式提交交易。
        $pdo->commit();

        // 回傳這次實際清除的會員人數。
        return $deletedCount;
    } catch (Throwable $error) {

        // Throwable 可以接住執行期間發生的例外及錯誤。
        // 例如資料庫指令失敗、外鍵限制或資料異常。

        // 如果交易尚未結束，就撤銷這次未提交的刪除操作。
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        // 將錯誤繼續交給呼叫這支函式的程式處理。
        // 避免清理失敗時，系統卻誤以為已經清理成功。
        throw $error;
    }
}

// ============================================================
// 自動清理會員：限制每天最多執行一次
// ============================================================

// PDO $pdo：接收已經建立好的資料庫連線。
// array $cleanup：接收網站的清理設定。
// : int 表示回傳整數，代表這次清除的會員人數。
// 如果今天已經執行過，或沒有啟用清理，就回傳 0。
function runDailyUserCleanup(PDO $pdo, array $cleanup): int
{
    // 第一步：確認是否啟用自動清理。
    // 本機沒有 cleanup 設定時，預設為關閉。
    if (($cleanup['enabled'] ?? false) !== true) {
        return 0;
    }

    // 第二步：取得存放清理紀錄的資料夾位置。
    //
    // __DIR__ 代表目前 user.php 所在的 backend/src。
    // dirname() 往上一層回到 backend。
    // 最後加上 /storage，組成 backend/storage。
    $directory = dirname(__DIR__) . '/storage';

    // 第三步：確認資料夾是否存在。
    //
    // !is_dir：資料夾不存在。
    // !mkdir：嘗試建立資料夾但失敗。
    // 再次檢查 !is_dir：避免其他訪客剛好已經建立完成。
    //
    // 三個條件都成立時，才代表真的無法使用資料夾。
    if (
        !is_dir($directory)
        && !@mkdir($directory, 0700, true)
        && !is_dir($directory)
    ) {
        throw new RuntimeException('無法建立清理紀錄資料夾。');
    }

    // 第四步：開啟清理日期紀錄檔。
    //
    // fopen 是 PHP 用來開啟檔案的函式。
    // c+ 代表檔案不存在時建立，存在時保留原本內容，
    // 並允許接下來讀取及寫入。
    $handle = @fopen($directory . '/last-cleanup.txt', 'c+');

    // 開啟失敗時停止執行，避免無法記錄清理日期。
    if ($handle === false) {
        throw new RuntimeException('無法開啟清理紀錄檔案。');
    }

    try {
        // 第五步：嘗試鎖住紀錄檔。
        //
        // 假設同時有 10 位訪客進入網站，
        // 只能讓其中一位負責執行清理。
        //
        // LOCK_EX：取得獨占鎖，其他人不能同時取得鎖。
        // LOCK_NB：如果已經有人取得鎖，就不等待。
        // |：將這兩個鎖定選項一起使用。
        if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            // 已經有其他請求正在執行清理，直接略過。
            if ($wouldBlock) {
                return 0;
            }

            throw new RuntimeException('無法鎖定清理紀錄檔案。');
        }

        // 第六步：取得今天的日期。
        //
        // 指定台灣時區，避免雲端主機位於其他國家，
        // 導致每天的日期切換時間與台灣不同。
        // Y-m-d 代表年、月、日，例如 2026-12-22。
        $today = (new DateTimeImmutable(
            'now',
            new DateTimeZone('Asia/Taipei')
        ))->format('Y-m-d');

        // 第七步：讀取上一次執行清理的日期。
        // stream_get_contents 會讀取已經開啟的檔案內容。
        $lastCleanup = stream_get_contents($handle);

        if ($lastCleanup === false) {
            throw new RuntimeException('無法讀取清理日期。');
        }

        // trim 會移除文字前後的空白及換行。
        // 如果紀錄日期與今天相同，代表今天已經執行過。
        if (trim($lastCleanup) === $today) {
            return 0;
        }

        // 第八步：先記錄今天已經嘗試執行清理。
        //
        // rewind：將讀寫位置移回檔案開頭。
        // ftruncate：清除檔案原本的文字內容。
        // fwrite：寫入今天的日期。
        // strlen：取得預期寫入的文字長度。
        // fflush：將暫存中的內容寫入檔案。
        //
        // 任一步驟失敗，都停止執行清理。
        if (
            !rewind($handle)
            || !ftruncate($handle, 0)
            || fwrite($handle, $today) !== strlen($today)
            || !fflush($handle)
        ) {
            throw new RuntimeException('無法儲存清理日期。');
        }

        // 第九步：呼叫前面建立的會員清理函式。
        // 只有今天第一次通過上述檢查的請求會執行到這裡。
        return deleteExpiredUsers($pdo, $cleanup);
    } finally {
        // finally 代表不論程式成功、失敗，
        // 或中途使用 return 離開，都一定會執行這一段。
        //
        // fclose 關閉檔案，同時釋放這次取得的檔案鎖。
        fclose($handle);
    }
}

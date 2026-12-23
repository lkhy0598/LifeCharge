// 集中保存前端的時間、後端開關與圖片網址。
// 這裡只提供設定，不會自行連線資料庫。

// 啟動提示最短顯示 2 秒。
export const STARTUP_MIN_DURATION_MS = 2000

// 健康檢查及預設 GET 請求最多等待 3 秒。
export const HEALTH_CHECK_TIMEOUT_MS = 3000

// 是否允許啟動時檢查 PHP 後端。
// 本機 npm run dev：允許。
// InfinityFree 建置：由 .env.infinityfree 設為 true。
// 一般 GitHub Pages 建置：沒有設定時維持 false，固定 Demo。
// 環境變數讀到的是文字，因此必須比對字串 'true'。
export const BACKEND_ENABLED =
    import.meta.env.DEV
    || import.meta.env.VITE_BACKEND_ENABLED === 'true'

// 有指定線上媒體網址就使用它；沒指定則保留本機網址。
// 遊戲與會員 Service 會把資料庫中的圖片相對路徑接到這裡。
// 這個網址是公開設定，不包含資料庫帳號或密碼。
export const DATABASE_MEDIA_BASE_URL =
    import.meta.env.VITE_DATABASE_MEDIA_BASE_URL
    || 'http://localhost:8080/lifecharge-backend/media/'
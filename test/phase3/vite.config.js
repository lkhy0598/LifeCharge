// 這是健康檢查測試頁的獨立建置設定，不是正式網站入口。
// mergeConfig 將正式 Vite 設定與這裡的覆寫合併，避免重複寫 base 等設定。
// fileURLToPath 把模組檔案網址轉成作業系統檔案路徑；import.meta.url 是本設定檔的位置。

import { fileURLToPath } from 'node:url'
import { defineConfig, mergeConfig } from 'vite'
import appConfig from '../../vite.config.js'

// 先取得同一環境下的主設定，再加上測試專用設定。
// configEnv 包含 mode、command 等本次執行資訊。
export default defineConfig(configEnv => mergeConfig(
    appConfig(configEnv),
    {
        build: {
            // 只清理這個測試輸出目錄。
            outDir: 'dist/phase3-check',
            emptyOutDir: true,
            rolldownOptions: {
                // 只建置模式判斷測試頁。
                input: fileURLToPath(
                    new URL('./index.html', import.meta.url)
                ),
            },
        },
    }
))
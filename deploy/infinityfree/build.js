// Node.js 內建的檔案操作工具，不需要另外安裝套件。
import {
    copyFileSync,
    cpSync,
    existsSync,
    mkdirSync,
} from 'node:fs'

// 用來組合檔案及資料夾的完整路徑。
import { resolve } from 'node:path'

// 將目前這支 JS 的檔案網址轉換成電腦上的實際路徑。
import { fileURLToPath } from 'node:url'

// 使用專案原本已經安裝的 Vite 建置前端。
import { build, loadEnv } from 'vite'


// ============================================================
// 第一步：確認專案及輸出資料夾的位置
// ============================================================

// build.js 位於 deploy/infinityfree/，因此往上兩層
// 就會回到 LifeCharge 專案根目錄。
const projectRoot = fileURLToPath(new URL('../../', import.meta.url))

// 雲端版本使用獨立的資料夾，避免影響 GitHub Pages 的 dist。
const outputDir = resolve(projectRoot, 'dist-infinityfree')

// 將專案內的相對路徑轉換成完整路徑。
function source(path) {
    return resolve(projectRoot, path)
}

// 將相對路徑轉換成打包資料夾內的完整路徑。
function destination(path) {
    return resolve(outputDir, path)
}


// ============================================================
// 第二步：檢查雲端部署需要的設定檔
// ============================================================

// 這些檔案缺少任何一個，都不應繼續打包。
const requiredFiles = [
    '.env.infinityfree',
    'deploy/infinityfree/.htaccess',
    'backend/config/app.infinityfree.php',
    'backend/config/database.infinityfree.local.php',
]

// 逐一檢查檔案是否存在，不讀取或顯示資料庫密碼。
for (const file of requiredFiles) {
    if (!existsSync(source(file))) {
        throw new Error(`缺少必要檔案：${file}`)
    }
}

// 讀取 InfinityFree 專用的前端環境設定。
const env = loadEnv('infinityfree', projectRoot, 'VITE_')

// 避免誤將 Demo 版本或本機圖片網址打包到雲端。
if (
    env.VITE_BACKEND_ENABLED !== 'true'
    || env.VITE_BASE_URL !== '/'
    || env.VITE_DATABASE_MEDIA_BASE_URL !== 'https://lifecharge.ct.ws/media/'
) {
    throw new Error('InfinityFree 前端環境設定不正確。')
}

console.log('雲端設定檔檢查通過。')


// ============================================================
// 第三步：建置 Vue 前端
// ============================================================

console.log('開始建置 InfinityFree 前端...')

await build({
    root: projectRoot,

    // 指定使用 .env.infinityfree 的環境設定。
    mode: 'infinityfree',

    // 不直接複製整個 public，避免帶入臨時測試檔案。
    publicDir: false,

    build: {
        // 將建置結果輸出至 dist-infinityfree。
        outDir: outputDir,

        // 每次重新打包前，清除上一次的打包結果。
        // 只清除指定的輸出資料夾，不影響原始程式。
        emptyOutDir: true,
    },
})

// 補上前端需要的公開圖示。
for (const file of ['favicon.svg', 'icons.svg']) {
    copyFileSync(source(`public/${file}`), destination(file))
}


// ============================================================
// 第四步：建立後端資料夾
// ============================================================

// recursive: true 表示上層資料夾不存在時也會一起建立。
const folders = [
    'backend/config',
    'backend/src',
    'backend/storage/rate-limits',
    'backend/public/api',
    'backend/public/media',
]

for (const folder of folders) {
    mkdirSync(destination(folder), { recursive: true })
}


// ============================================================
// 第五步：複製雲端設定檔
// ============================================================

// 將網站網址轉換及目錄保護規則放在網站根目錄。
copyFileSync(
    source('deploy/infinityfree/.htaccess'),
    destination('.htaccess')
)

// PHP 原本會讀取 app.php。
// 因此複製雲端專用設定時，將檔名改成 app.php。
copyFileSync(
    source('backend/config/app.infinityfree.php'),
    destination('backend/config/app.php')
)

// 同樣將雲端資料庫設定複製成 PHP 原本會讀取的檔名。
// 本機原本的 database.local.php 不會被修改或上傳。
copyFileSync(
    source('backend/config/database.infinityfree.local.php'),
    destination('backend/config/database.local.php')
)


// ============================================================
// 第六步：複製後端共用函式
// ============================================================

// 明確列出要部署的 PHP，避免誤將測試程式放到網站。
const backendFiles = [
    'checkout.php',
    'csrf.php',
    'database.php',
    'rateLimit.php',
    'request.php',
    'response.php',
    'session.php',
    'user.php',
]

for (const file of backendFiles) {
    copyFileSync(
        source(`backend/src/${file}`),
        destination(`backend/src/${file}`)
    )
}


// ============================================================
// 第七步：複製 API 入口
// ============================================================

const apiFiles = [
    'cleanup.php',
    'csrf.php',
    'games.php',
    'health.php',
    'login.php',
    'logout.php',
    'me.php',
    'purchases.php',
    'quote.php',
    'register.php',
]

for (const file of apiFiles) {
    copyFileSync(
        source(`backend/public/api/${file}`),
        destination(`backend/public/api/${file}`)
    )
}


// ============================================================
// 第八步：複製遊戲及會員圖片
// ============================================================

// recursive: true 表示連同所有子資料夾及檔案一起複製。
// 保留原本 gameDataWebp、usersDataWebp 的目錄結構。
cpSync(
    source('backend/public/media'),
    destination('backend/public/media'),
    { recursive: true }
)


// ============================================================
// 第九步：顯示打包結果
// ============================================================

console.log('')
console.log('InfinityFree 打包完成！')
console.log(`輸出位置：${outputDir}`)
console.log('請將資料夾內的所有內容上傳至 htdocs。')
console.log('注意：此資料夾包含私人資料庫設定，請勿公開分享。')
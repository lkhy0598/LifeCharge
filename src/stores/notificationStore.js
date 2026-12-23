// 本檔負責管理全站共用的通知訊息。
// 各個頁面只需要告訴它要顯示什麼文字、哪一種通知，
// 實際的顏色、圖示及顯示時間交給 App.vue 處理。

import { defineStore } from 'pinia'
import { ref } from 'vue'

export const useNotificationStore = defineStore('notification', () => {

    // 控制通知是否顯示。
    // false 表示關閉，true 表示顯示。
    const isOpen = ref(false)

    // 保存通知要顯示的文字，預設為空字串。
    const message = ref('')

    // 保存通知的類型。
    // success：成功通知，例如登入成功。
    // warning：警告通知，例如展示帳號過期。
    const type = ref('success')

    // 顯示通知訊息。
    //
    // text：要顯示的通知文字。
    // messageType：要使用的通知類型。
    //
    // = 'success' 代表沒有傳入第二個參數時，
    // 自動使用成功通知，原本的程式就不需要全部修改。
    //
    // 使用範例：
    // showMessage('登入成功')
    // showMessage('帳號已過期', 'warning')
    function showMessage(text, messageType = 'success') {

        // 第一步：設定這次要顯示的文字。
        message.value = text

        // 第二步：設定這次的通知類型。
        // 每次都重新設定，避免上一次的警告樣式影響下一次登入成功。
        type.value = messageType

        // 第三步：文字與類型都準備完成後，再開啟通知。
        isOpen.value = true
    }

    // 將狀態及函式提供給其他元件使用。
    return {
        isOpen,
        message,
        type,
        showMessage
    }
})
# 發言資格與廣告待審

## 誰能發言

網站與 API 共用同一條寫入路徑。完成驗信的本站會員須從伺服器 `users.created_at` 起滿 **604800 秒** 才能新投稿（文字或圖片）、留言或回覆，包括回覆外部平台的根留言。既有未滿期帳號也適用。以應用程式時區 `Asia/Taipei` 解讀資料庫時間，不依會員偏好時區、驗信日或首次發言日。核對資料庫連線讀寫時間的時區是否一致。缺值、零日期、無效日期或未來時間會暫停新發言並請會員聯絡管理員，不會回填註冊日。

- 未滿期時回傳 HTTP 403、`registration_wait`、`remaining_seconds`、含時差的 `available_at` 及 `preserve_input`。時間無法確認時是 `registration_time_unknown`。不寫入稿件、圖片、額度、處罰或待審案。
- 網站透過登入後的 `GET /api/social/cards/eligibility` 取得本人的限制，回應禁止快取。每頁共用一個計時器，依伺服器秒數及瀏覽器單調計時倒數。切回分頁、從歷史快取返回及到期會再確認。保留頁內草稿與選擇的檔案，不自動送出。無法讀取時可切回分頁重試。請勿讓代理快取個人化回應。
- 滿期後仍檢查權限、驗信、暫停發言、額度、重送、稽查及既有人機驗證。新戶首次高風險投稿補驗的 24 小時從可投稿時起算，是否執行由 `CHALLENGE_FIRST_SUBMISSION` 控制。留言及回覆不靠這項補驗。額度的新戶 24 小時仍按實際註冊時間，滿 7 天後適用一般額度。
- 閱讀、投票、檢舉、複核、原有編輯權限及外部同步不受帳齡限制。編輯仍重判文字。帳齡沒有環境開關，調整稽查模式不會提前開放。

## 本地稽查與開關

每項只接受 `enforce`、`observe` 或 `off`。前者對命中的高信心內容強制待審，第二項只觀察，第三項關閉該項。設定不會按日期轉換。下表為沒有明示覆寫且已更新設定快取時的行為。

| 環境名稱 | 預設 | 判定 |
| --- | --- | --- |
| `SOCIAL_CONTENT_SOLICITATION` | `enforce` | 商業招攬、行動要求與聯絡方式或目的網址的組合，或具體利益誘導搭配私訊、留言招募。首次即可命中 |
| `POSTING_REPEATED_REPLY` | `enforce` | 同一本站帳號 600 秒內在同一篇的 3 個不同根留言下回覆相似招攬，從觸發則起待審 |
| `POSTING_REPEATED_DESTINATION` | `observe` | 既有跨文規則。同帳號 600 秒內 3 篇不同文章、相似文案及共同目的地。混合投稿、留言及回覆也適用 |
| `POSTING_DESTINATION_BURST`、`POSTING_BULK_PROMOTION` | 各 `observe` | 既有多篇同目的地宣傳、單則多目的地宣傳 |
| `SOCIAL_SOURCE_CONTACT`、`SOCIAL_SOURCE_URL`、`SOCIAL_SOURCE_DOMAIN` | 各 `observe` | 已確認惡意的聯絡方式、精確網址或有其他風險佐證的網域。各自獨立 |

只有部分證據的 `weak_offer` 在單篇稽查開啟時最多記入觀察計數，無法單獨觸發補驗或待審。沒有獨立的低信心強制開關。其他已啟用規則仍可獨立命中。若要連同既有跨文判定強制執行，另設 `POSTING_REPEATED_DESTINATION=enforce`。額度、重送與其他舊規則沿用 [posting_guard.php](../config/posting_guard.php)、[social_moderation.php](../config/social_moderation.php) 與 [risk_challenge.php](../config/risk_challenge.php) 的有效值。

只在比對副本正規化全半形、空白、分隔和常見網址寫法，排除部分程式碼、錯誤追蹤及示警引用。保留原文，不抓網址、不外送分類，不建立帳號間關聯。辨識有範圍限制，未涵蓋圖片中的文字、所有語言、刻意變形或所有轉述。原案與原內容之外不另存敏感原文。沿用短期帳號內摘要、案件原因、來源摘要與每日規則計數。觀察計數不代表真實廣告率。

Facebook 的新增、變更與回覆，以及 Plurk 的新增和變更均在本地寫入交易中檢查文字與來源。相同內容再次同步尊重人工核准，變更後重新判定，已待審者不自動恢復，已拒絕、隱藏或取消者不以同步覆蓋處置。外部帳號不套用本地帳齡、額度及跨文比對。只控制本站副本，不變更平台。既有內容不回掃。

## 複核與復原

具權限的管理員在「廣告與檢舉複核」的待處理清單查看原因及遮蔽摘要。勾選要處置的項目，選擇理由後核准或拒絕。誤拒可透過原處置的復原功能回到待審，再核准。預覽過期請重讀。稽查不自動刪文或封號。

待審回應是 HTTP 202，不提供公開連結。首頁、詳情、文章與群審列表、留言串、圖檔及通知或外送路徑都受既有閘門限制。核准只解除該處置。原本未通過群審的新稿可重新出現在首頁「最新收到的投稿」、詳情與群審，仍不會出現在已通過列表或直接社群外送。既有已通過文章保留原狀態及票數。

## 版本查核與回退

本版不新增遷移。僅更新原始碼無法保證生效。依既有[部署說明](security/laravel-passport-upgrade.md)及[資料庫鎖查核](database-cache-locks.md)確認下列條件。

1. 版本一致的 PHP 程式與相依套件、持續使用原有應用金鑰。用 `php artisan migrate:status` 核對既有發言事件、複核、外送及快取鎖遷移。不得清空既有表。
2. 依鎖檔建置 `npm ci`、`npm run production`，整批交付 Mix 清單、分割 JS、CSS、字型、Livewire 與後台資產。依原規範保留授權投稿字型並用 `php deploy/check-card-assets.php` 確認。建置不會補齊站方字型。
3. 依站方原有發布程序更新設定、路由及檢視快取，重新載入長駐程序與佇列工作者。舊設定快取可能完全缺少新鍵，舊路由快取也會缺少資格端點。比對後台版本、`deploy/revision`、`php artisan route:list --path=api/social/cards/eligibility`，並在相同執行環境唯讀核對以下有效值。避免列印完整設定、金鑰或會員資料。

```sh
php artisan tinker --execute='dump(app()->configurationIsCached(), app()->routesAreCached(), config("app.timezone"), config("social_moderation.solicitation"), config("posting_guard.rules.repeated_reply.mode"), config("posting_guard.rules.repeated_destination.mode"), config("social_moderation.sources"), config("risk_challenge.first_submission"));'
```

只觀察新規則可設 `SOCIAL_CONTENT_SOLICITATION=observe` 及 `POSTING_REPEATED_REPLY=observe`，完全停用改為各自的 `off`。恢復用各自的 `enforce` 或移除覆寫並刷新快取。變更只作用於後續判定，待審案仍須複核。要撤回帳齡限制須回退相應後端、路由及前端資產並重建快取。若退到尚未認得新原因碼的版本，須保留本版 `ModerationGate::SIGNALS` 原因映射供後台讀取既有案件。保留既有資料、案件與遷移，不做批次放行。

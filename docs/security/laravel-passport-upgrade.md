# Laravel 13 與 Passport 13 升級說明

本次由 Laravel 8、Passport 10 升至 Laravel 13.49.0、Passport 13.14.0。以 [Composer 鎖檔](../../composer.lock) 和 [npm 鎖檔](../../package-lock.json) 為準。各分支最低版本為 PHP 8.3.38、8.4.29 和 8.5.14，詳見[專案版本檢查](php2shell.md)。

若主機支援按網站指定 PHP，可只調整本站。請在主機面板核對網站實際使用的 PHP-FPM 版本，並確認 Composer、Artisan、排程及 queue worker 都使用相符的 PHP 執行檔。`php -v` 只能確認目前命令列的版本。

## 上線前先做的事

1. 在隔離環境還原一份可用的資料庫備份並演練升級。包含 Passport、活動記錄及工作佇列監控使用的資料庫。確認 `PASSPORT_CONNECTION` 指向既有 OAuth 資料庫，未設定時沿用預設連線。
2. 安全備份原本的 `APP_KEY` 和 Passport 公私鑰。檢查 `PASSPORT_PRIVATE_KEY`、`PASSPORT_PUBLIC_KEY` 或 `storage/oauth-*.key` 的來源和讀取權限。現有系統請勿重新建立金鑰或執行 `passport:install`。
3. 確認每個 `authenticatable_type`、`authenticatable_id` 組合最多一筆雙重驗證資料。重複資料會中止升級，需先核對帳戶歸屬。確認有擁有者的 OAuth client 仍能對應到 `config/auth.php` 的 provider。
4. 預留資料表變更及密鑰轉換的維護時間。正式切換前先停止寫入、排空舊版工作並暫停 worker 和排程，再完成最後備份。佇列順序沿用 [README](../../README.md)。
5. 盤點會呼叫投票與管理發布 API 的程式。這兩個端點改用 POST，需要有效的登入 session 及 Laravel CSRF 驗證。

## 建置與驗證

在隔離建置目錄使用 Composer 2 和 Node.js 24。正式安裝使用 `composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader`。下列測試需含開發依賴，使用獨立測試金鑰和記憶體 SQLite。請勿在指向正式資料庫的環境執行測試。

```sh
composer validate --strict
composer check-platform-reqs --lock
composer install --prefer-dist --no-interaction --no-progress
php deploy/check-php.php
composer audit --locked --no-interaction --no-plugins
npm ci
npm audit --package-lock-only --audit-level=low
npm run production
vendor/bin/phpunit
```

前端使用 Vue 3、Chart.js 4、webpack 5 和 Livewire 3。發布時整批帶入 `public/js`、`public/css`、`public/fonts`、`public/mix-manifest.json` 及 Composer 發布的 `public/vendor/livewire`、`public/vendor/queue-monitor`。新版本目錄請勿沿用舊的 Laravel 快取、`public/hot` 或 Livewire 2 靜態檔。開發時可用 `npm run dev`、`npm run watch` 或 `npm run hot`。熱更新透過原網站輪詢建置檔案。

投稿圖片產生器會讀取伺服器上的字型原檔。請依 [ImagesGenerator](../../app/Domains/Social/Services/Image/ImagesGenerator.php) 核對並保留既有的 `public/fonts/`，包括 `Auraka.ttf` 等投稿字型。這些檔案不會由 npm 建置自動提供。請於建置完成、補入已授權字型後在每個產圖環境執行 `php deploy/check-card-assets.php`。非零結束碼表示 GD、字型或主題圖片不可用，請修復後再開放投稿。檢查能否載入未涵蓋所有字形，仍應以繁中樣稿抽驗。測試可用 `TEST_CARD_FONT` 指定有權使用的測試字型，勿隨程式散布。

保留 public 磁碟的 `ads/banner`（包括已換版的素材）與 local 磁碟的 `private/cards`。確認 Web 與 worker 讀取同一份資料，並維持 public 磁碟與 `public/storage` 的連結。編修文字稿時保留原始 `picture`，現用圖由 `config.display_image` 指向私有衍生檔。回退應將文字與該設定一起還原至對應版本，避免舊程式忽略衍生圖造成圖文不同步。

## 資料轉換和切換

已核對環境、金鑰和備份後，於維護期間從新版目錄執行下列步驟。

```sh
php artisan migrate:status
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

| Migration | 對既有資料的影響 |
| --- | --- |
| [監控表](../../database/migrations/2026_12_26_000001_upgrade_monitoring_tables.php) | 增加事件和批次欄位，將既有工作依失敗、完成和執行中分類，保留舊統計欄位。 |
| [Passport](../../database/migrations/2026_12_26_000002_upgrade_passport_clients.php) | 保留整數 ID、撤銷狀態及舊欄位，轉換擁有者、回呼網址和授權類別。既有明文 client secret 會雜湊，已雜湊的值不重複處理。 |
| [雙重驗證](../../database/migrations/2026_12_26_000003_encrypt_two_factor_credentials.php) | 以現有 `APP_KEY` 加密 TOTP 密鑰和復原碼，保留啟用時間、使用狀態及帳戶關聯。 |

* **登入狀態**會改用加密的 JSON session。請通知使用者重新登入。既有 PHP session 不能沿用。重新啟動 Web 和 worker 後，驗證一般及社群登入、雙重驗證與復原碼。啟用 CAPTCHA 時確認站台金鑰和密鑰均有設定。
* **OAuth** 保留 `web` 和 `api` 的 session 驗證，僅透過 `passport` guard 處理明確指定的 Token 驗證。沒有自動開放 OAuth 路由。確認現有 client 的授權類別符合使用方式，尤其是同時使用多個 grant 的自訂 client。用隔離金鑰測試簽發及撤銷。
* **網站功能**抽查投稿、投票、管理員權限、佇列監控及日誌頁面。需要跨來源的 API 呼叫時，核對 [CORS 清單](../../config/cors.php)。帳戶時間沿用儲存的時區，缺少有效值時使用網站時區，不再於登入時透過 IP 自動改寫。
* **回復**需要將程式碼、靜態檔、資料庫、`APP_KEY` 和 OAuth 金鑰還原到同一備份點，再重建快取、重啟服務。雜湊無法反向還原，密鑰升級也不會自動退回明文。請勿依賴 `migrate:rollback` 回復本次升級。

## 官方參考

[Laravel 13 升級指南](https://laravel.com/docs/13.x/upgrade) 說明 session、快取與框架變更。[Passport 13 升級指南](https://github.com/laravel/passport/blob/13.x/UPGRADE.md) 說明 client secret、整數 ID 和擁有者欄位。[Livewire 3 升級指南](https://livewire.laravel.com/docs/3.x/upgrading) 說明前端資源與 Alpine 整合。

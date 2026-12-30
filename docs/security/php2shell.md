# PHP2Shell 防護與部署檢查

PHP 核心在處理請求時可能因記憶體不足或工作行程殘留狀態而允許遠端執行程式碼。
部分處理發生在 Laravel 啟動前。請先升級實際處理 HTTP 請求的 PHP，再套用請求限制。

## PHP 版本

| 分支 | PHP2Shell 首次修補版本 | 本專案接受的最低修訂版 |
| --- | --- | --- |
| 8.2 | 8.2.35 | 不支援 |
| 8.3 | 8.3.36 | 8.3.38 |
| 8.4 | 8.4.27 | 8.4.29 |
| 8.5 | 8.5.12 | 8.5.14 |

[PHP 官方公告](https://www.php.net/archive/2026.php)列出 2026 年 10 月 21 日的兩項修補
（[CVE-2026-109618](https://github.com/php/php-src/security/advisories/GHSA-w8hw-w9fx-j79w)
與 [CVE-2026-109619](https://github.com/php/php-src/security/advisories/GHSA-6wmf-4rv5-p3rp)）。
[composer.json](../../composer.json) 依分支採用 12 月 17 日的安全更新為下限，接受同一分支後續修訂版。
目前支援 PHP 8.3、8.4 和 8.5，開發依賴 ParaTest 尚未支援 PHP 8.6。

## 建置及稽核

在專案根目錄使用 Composer 2。CI 與部署都使用已提交的 `composer.lock`。
`config.platform.php` 設為 `8.3.38`，讓較新的 PHP 也能解析出最低支援版本可用的套件。
[Composer 的平台檢查](https://getcomposer.org/doc/03-cli.md#check-platform-reqs)會忽略此設定，核對實際的 CLI 與擴充套件。
以下為正式環境建置檢查，測試環境安裝時請移除 `--no-dev`。

```sh
composer validate --strict
composer check-platform-reqs --lock --no-dev
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
php deploy/check-php.php
composer audit --locked --no-interaction --no-plugins
npm audit --package-lock-only --audit-level=low
```

[啟動檢查](../../deploy/check-php.php) 會驗證 CLI 版本符合完整的分支範圍。
Composer 產生的自動載入檢查只涵蓋最低版本，無法攔下較新分支的舊修訂版。

安全稽核和功能測試分開執行。稽核涵蓋開發與正式依賴，遇到安全公告會回傳失敗。
框架、驗證套件、資料庫和前端的更新步驟見 [Laravel 13 與 Passport 13 升級說明](laravel-passport-upgrade.md)。

## Web 與背景工作

1. 使用 [Procfile](../../Procfile) 時，Web 和 queue 行程啟動前都會檢查 PHP 版本。
   Web 透過 [Heroku 的 `-C` 和 `-F` 選項](https://devcenter.heroku.com/articles/custom-php-settings)
   載入 [Nginx 設定](../../nginx.conf) 與 [PHP-FPM pool 設定](../../deploy/php-fpm.conf)。
2. 其他主機請在 Nginx 的實際 `server` 或相應反向代理設定 32 MiB 請求上限。
   在目標 FPM pool 內引入上述設定，或把 [INI 範例](../../deploy/php-security.ini.example)
   合併至管理員控制的 PHP 設定。請勿依賴 `.user.ini` 或在 Laravel 內呼叫 `ini_set()`。
3. 部署前檢查實際 Nginx 和 PHP-FPM 設定（`nginx -t`、`php-fpm -t`）。
   升級後重新載入 Nginx，完整替換 PHP-FPM 和 queue 的舊行程。
4. 透過主機管理工具或受限的內部檢查，核對 Web 端的 PHP 版本及生效設定。
   確認 `session.upload_progress.enabled` 已關閉，POST 上限為 32 MiB，單檔上限為
   30 MiB，且 `max_multipart_body_parts` 為 1020。保留 Laravel 圖片投稿的 10 MiB 上限。
   確認正式環境 `APP_DEBUG=false`，避免公開 `phpinfo()` 或錯誤細節。

調整最低版本時，請同步核對 `require.php` 和 `config.platform.php`，更新鎖檔和[分支邊界測試](../../tests/Feature/PhpSecurityTest.php)，
並以 `vendor/bin/phpunit` 驗證。

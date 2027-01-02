# 資料庫快取鎖的升級與查核

[原有遷移](../database/migrations/2019_08_01_000003_create_cache_table.php)只建立快取值表。新安裝照常遷移即可。[補表遷移](../database/migrations/2027_01_02_000177_create_database_cache_locks.php)也適用於已執行原有遷移的站點。即使安裝時使用 file 或 array，也會準備 database store 的鎖表。

## 先唯讀比對

1. 逐一核對 Web、CLI、worker 的版本、設定快取和實際載入的設定。以 [config/cache.php](../config/cache.php) 為準，本專案用 `CACHE_DRIVER`，預設 file。不能只看 .env 或 `CACHE_STORE`。若發生資料庫鎖錯誤的行程本應使用其他 store，先查舊行程、錯版或設定漂移。
2. 對 database store，在受控的應用程式主控台僅檢視下列結果。不要列印整份設定、鎖鍵、擁有者或佇列內容。Laravel 依序選用 `lock_connection`、`connection`、預設資料庫。連線的表前綴與快取鍵前綴是兩回事。此版未直接讀取 `DB_CACHE_*` 環境變數。

```php
dump((static function () {
    $store = config('cache.stores.database');
    $db = Illuminate\Support\Facades\Cache::store('database')->getStore()->getLockConnection();
    return [app()->configurationIsCached(), config('cache.default'), $db->getName(),
        $db->getDatabaseName(), $db->getTablePrefix().($store['lock_table'] ?? 'cache_locks'),
        $store['prefix'] ?? config('cache.prefix')];
})());
```

3. 比對實際寫入端、資料庫與權限。在應用程式的遷移庫查下列紀錄，在鎖庫查表結構。SQL 以預設 MySQL／MariaDB 名稱示例，有前綴或自訂表名時換成核對過的實體名稱。先確認物件可見性，避免將權限問題視為缺表。

```sql
SELECT DATABASE();
SELECT migration, batch FROM migrations
WHERE migration IN ('2019_08_01_000003_create_cache_table', '2027_01_02_000177_create_database_cache_locks');
SELECT DATABASE(), TABLE_NAME FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cache_locks';
-- 僅在表存在時執行
SHOW CREATE TABLE cache_locks;
```

## 按查核結果處置

- 若指向錯庫、錯表或不同鍵前綴，先統一到原來有鎖的正確設定。依發布流程重建設定快取並替換長駐行程。避免新舊程序分別寫入不同鎖域。
- 確認目標正確、此次遷移待執行，且缺表或已有相容表時，先隔離發布入口、排程和 worker，備份並演練還原，經核准後由一個程序在對應版本目錄執行下方單檔遷移。沿用應用程式遷移連線，不要用 `--database` 任意切換預設連線。既有表需確認 key 具單欄唯一約束、key 與 owner 字串長度足夠、expiration 可存 Unix 秒數且無其他寫入限制。遷移僅檢查必要欄位和唯一索引，不改既有表。
- 若已有完成紀錄卻缺表、結構不符、無法確認現有鎖或有其他未解決的相依遷移，停止切換並另行核對備份及修復方案。勿刪遷移紀錄、重建舊快取表或執行全部待遷移項目。

```sh
php artisan migrate --path=database/migrations/2027_01_02_000177_create_database_cache_locks.php --force --no-interaction
```

## 驗證與回退

重查紀錄與結構。新表應有 key 主鍵、owner、帶索引的 bigint expiration。隔離庫可執行 `php vendor/bin/phpunit tests/Feature/DatabaseCacheLockTest.php`。此測試會重建測試庫，嚴禁指向正式庫。恢復服務前先核對存量工作、發布認領與平台連結，隔離無法確認送達的項目，留待人工對帳。不要清鎖、清快取、刪認領、重派或用真實貼文驗收。取得鎖失敗可能尚未入列，釋鎖失敗也可能發生在外送後。後台重新導向不能證明入列或送達，應核對佇列及例外監控。

回退時切回相容程式和原設定，保留表與資料。此遷移的 `down()` 刻意不刪表，可保護既有鎖及仍在執行的工作。不要為回退本修正而回退整個批次。

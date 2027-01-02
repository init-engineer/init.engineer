<p align="center"><a href="https://init.engineer" target="_blank"><img src="https://raw.githubusercontent.com/init-engineer/init.engineer/master/public/img/frontend/background/cute-banner.jpg" style="border-radius: 4px;"></a></p>
<p align="center">
<a href="https://github.com/init-engineer/init.engineer/actions"><img src="https://img.shields.io/github/checks-status/init-engineer/init.engineer/master?style=for-the-badge" alt="Check Status" /></a>
<a href="https://github.com/init-engineer/init.engineer/blob/master/LICENSE"><img src="https://img.shields.io/github/license/init-engineer/init.engineer?style=for-the-badge" alt="License" /></a>
<a href="https://discord.gg/tPhnrs2"><img src="https://img.shields.io/discord/508513350964084736?color=5865F2&label=DISCORD&style=for-the-badge" alt="Discord" /></a>
</p>

## 關於[純靠北工程師](https://init.engineer)開源專案
這是一份純靠北工程師的開源專案，基本上我們的官方網站的應用服務就是直接由本專案所構建出來的，也是專門為純靠北工程師量身打造的專案，這個專案開源的意義在於我自己忙不過來，有時候系統運作與想像中的不符，如果大家能幫忙除錯、修正那就好了，於是就開源出來了。

## 升級與部署

投稿、留言與回覆的 7 天資格、廣告待審開關、複核及版本查核見[發言資格與廣告待審](docs/posting-moderation.md)。

PHP 版本與主機設定見 [PHP2Shell 防護與部署檢查](docs/security/php2shell.md)。從 Laravel 8 升級前，請先閱讀 [Laravel 13 與 Passport 13 升級說明](docs/security/laravel-passport-upgrade.md)，特別是金鑰、備份及資料轉換部分。

### MariaDB 10.6.x

使用既有的 `mysql` 連線與 PHP `pdo_mysql`。在 [.env.example](.env.example) 保留 `DB_CONNECTION=mysql`，將 `DB_HOST`、`DB_PORT`、`DB_DATABASE`、`DB_USERNAME`、`DB_PASSWORD` 指向 MariaDB。請確認沒有其他 `DATABASE_URL` 或 `DB_SOCKET` 覆寫目標。本站未定義名為 `mariadb` 的連線。請使用 InnoDB，資料庫預設定序建議與[連線設定](config/database.php)一致，採用 `utf8mb4_unicode_ci`，保持嚴格模式與外鍵檢查。

空庫可執行 `php artisan migrate`。若先前在建立 `social_moderation_actions` 時遇到 1067，請先檢查遷移紀錄及是否已留下案件、檢舉表。既有資料應先備份，在隔離環境還原遷移前的狀態再驗證，勿直接清庫或回退。已完成該遷移的資料庫不會重建表。從 MySQL 8 轉入另須演練邏輯匯入、定序及 JSON 相容性，不能直接沿用資料目錄。

[Laravel 13](https://github.com/laravel/docs/blob/13.x/database.md) 支援 MariaDB 10.3 以上。本專案以 10.6.28 回歸，未逐版測試。依[官方維護政策](https://mariadb.org/about/maintenance-policy/)，10.6 社群版已於 2026-07-06 結束維護，新部署建議選用仍受維護的版本並另行驗收。

預設 `vendor/bin/phpunit` 使用記憶體 SQLite。重跑[伺服器回歸](.github/workflows/main.yml)時，請在隔離測試環境設定測試金鑰與測試帳密，匯出上述 DB 變數，使用 `127.0.0.1`、獨立連接埠與專用空庫 `ci_upgrade`。確認未快取其他連線設定後，執行 `TEST_DB_SERVER=mariadb:10.6.28 vendor/bin/phpunit` 或 `TEST_DB_SERVER=mysql:8.4 vendor/bin/phpunit`。**測試會清空並重建該庫**。另建 SQLite 的升級與雙程序測試仍使用自己的隔離資料庫。

### 後台 Git 版本

在乾淨的 checkout 或 worktree 執行 `composer install` 時，[建置腳本](deploy/write-revision.php) 會將本機 HEAD 的完整提交碼寫入 `deploy/revision`。未提交的修改不會反映在提交碼中。請將此檔案與同一次建置的程式一起交付，勿跨版本共用或從快取還原。後台版權列顯示前 12 碼，滑鼠移到提交碼上可核對完整值。缺檔、格式錯誤或沒有可信來源時顯示「版本未知」。

若建置目錄沒有 `.git`，請由建置系統傳入該份原始碼的完整 Git SHA（例如 [Heroku Git push 建置的 SOURCE_VERSION](https://devcenter.heroku.com/articles/buildpack-api)）。以下指令在來源 checkout 取得版本，並在由該提交匯出的乾淨目錄中安裝及核對，請沿用上方的部署檢查。

```sh
sha=$(git rev-parse --verify 'HEAD^{commit}') || exit 1
cd "$release_dir" || exit 1
SOURCE_VERSION="$sha" composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader || exit 1
test "$(cat deploy/revision)" = "$sha" || exit 1
```

若跳過 Composer scripts 或原地切版，請在開放流量前執行 `php deploy/write-revision.php`（無 `.git` 時同樣傳入該次的 `SOURCE_VERSION`），再核對檔案。不要將版本固定在共用的環境設定。每次執行都會覆寫舊值，無有效版本時寫入空檔。重建 Laravel 設定或視圖快取不會修改此檔案。回退時切回含對應版本檔的完整交付包，或在目標提交重新建置，並依部署流程替換舊行程。

## 常見問題
### Q: 我可以把這份專案下載下來，建立一個「靠北XX」網站嗎？
如同上面所說的，這份專案是為了[純靠北工程師](https://init.engineer)而量身打造的開源專案，因此不建議使用本專案來建立一個網頁應用服務，我們反而是推薦另一套由我們所建立的開源專案叫做「[哈啦狐 Forumfox](https://github.com/forumfox/forumfox)」，這將會是面向大眾、更適合作為投稿管理、提供匿名投稿的網頁應用系統。

### Q: 任務排程我該怎麼讓它依照優先順序來跑？
我們構思已久，將 `onQueue` 等級切分為「`highest`、`high`、`medium`、`low`、`lowest`」五個等級劃分，然後下 `worker` 的時候記得在最後補上 `default` 啊！不然沒有放 `onQuene` 的任務它是不會做事的，指令範例：`php artisan queue:work --queue=highest,high,medium,low,lowest,default`
| 等級    | 名稱 | 使用範圍           |
|---------|------|--------------------|
| highest | 最高 | 文章發表至社群平台 |
| high    | 高   | (暫無)             |
| medium  | 標準 | 社群文章更新留言   |
| low     | 低   | (暫無)             |
| lowest  | 次低 | 抓取社群平台留言   |

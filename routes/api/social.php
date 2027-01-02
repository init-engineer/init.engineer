<?php

use App\Domains\Social\Http\Controllers\Api\Cards\BlockadeController;
use App\Domains\Social\Http\Controllers\Api\Cards\CommentsController;
use App\Domains\Social\Http\Controllers\Api\Cards\LinksController;
use App\Domains\Social\Http\Controllers\Api\Cards\PublishController;
use App\Domains\Social\Http\Controllers\Api\Cards\ReviewController;
use App\Domains\Social\Http\Middleware\EnsureCardIsNotBlocked;
use App\Domains\Social\Http\Middleware\EnsureVerifiedContributor;
use App\Domains\Social\Http\Middleware\EnsureCanSpeak;
use App\Domains\Social\Http\Controllers\Api\Cards\ReportController;

/**
 * All route names are prefixed with 'api.social'.
 *
 * 主要文章功能
 */
Route::group([
    'prefix' => 'social',
    'as' => 'social.',
    'namespace' => 'Social',
], function () {
    /**
     * All route names are prefixed with 'api.social.cards'.
     *
     * 投稿相關的功能
     */
    Route::group([
        'prefix' => 'cards',
        'as' => 'cards.',
        'namespace' => 'Cards',
    ], function () {
        Route::get('/eligibility', [PublishController::class, 'eligibility'])->middleware('auth')->name('eligibility');

        /**
         * 文章投稿
         */
        Route::group([
            'prefix' => 'publish',
            'as' => 'publish.',
            'middleware' => [
                'auth',
                EnsureVerifiedContributor::class.':contribution',
                EnsureCanSpeak::class,
            ],
        ], function () {
            /**
             * 文字投稿
             */
            Route::post('/article', [PublishController::class, 'article'])->name('article');

            /**
             * 圖片投稿
             */
            Route::post('/picture', [PublishController::class, 'picture'])->name('picture');
        });

        /**
         * 文章資訊
         */
        Route::group(['prefix' => '{card}'], function () {
            /**
             * 獲得社群連結資訊
             */
            Route::get('/links', [LinksController::class, 'index'])->name('links')
                ->middleware(EnsureCardIsNotBlocked::class);

            /**
             * 獲得留言資訊
             */
            Route::get('/comments', [CommentsController::class, 'index'])->name('comments')
                ->middleware(EnsureCardIsNotBlocked::class);

            /**
             * 一般使用者可以進行的細部動作
             */
            Route::group([
                'middleware' => [
                    'auth',
                    EnsureCardIsNotBlocked::class,
                ],
            ], function () {
                /**
                 * 進行留言
                 */
                Route::post('/comments', [CommentsController::class, 'store'])->name('store')
                    ->middleware([EnsureVerifiedContributor::class.':contribution', EnsureCanSpeak::class]);

                Route::post('/report', [ReportController::class, 'store'])->name('report');
                Route::post('/comments/{comment}/report', [ReportController::class, 'store'])
                    ->whereNumber('comment')->name('comments.report');

                /**
                 * 獲得投票結果
                 */
                Route::get('/voted', [ReviewController::class, 'haveVoted'])->name('voted');

                /**
                 * 進行投票
                 */
                Route::post('/voting/{status}', [ReviewController::class, 'voting'])->whereIn('status', ['0', '1'])->name('voting');
            });

            /**
             * 管理員可以進行的細部動作
             */
            Route::group([
                'middleware' => [
                    'admin',
                ],
            ], function () {
                /**
                 * 指定文章發佈到社群平台
                 */
                Route::post('/publish', [PublishController::class, 'publish'])->name('publish');

                /**
                 * 封鎖指定文章
                 */
                Route::post('/blockade', [BlockadeController::class, 'unsupported'])->name('blockade');
            });
        });
    });

    /**
     * All route names are prefixed with 'api.social.comments'.
     *
     * 文章留言相關的功能
     */
    Route::group([
        'prefix' => 'comments',
        'as' => 'comments.',
        'namespace' => 'Comments',
    ], function () {
        /**
         * 文章留言資訊
         */
        Route::group(['prefix' => '{comment}'], function () {
            /**
             * 管理員可以進行的細部動作
             */
            Route::group([
                'middleware' => [
                    'admin',
                ],
            ], function () {
                /**
                 * 封鎖指定留言
                 */
                Route::post('/blockade', [BlockadeController::class, 'unsupported'])->name('blockade');
            });
        });
    });
});

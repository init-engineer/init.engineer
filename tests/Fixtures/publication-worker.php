<?php

use App\Domains\Auth\Models\User;
use App\Domains\Social\Jobs\Publish\DiscordPublishJob;
use App\Domains\Social\Models\Cards;
use App\Domains\Social\Models\Platform;
use App\Domains\Social\Notifications\Frontend\PublishNotification;
use App\Domains\Social\Services\CardsService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$file = config('database.connections.sqlite.database');
if (!$app->environment('testing') || DB::getDriverName() !== 'sqlite'
    || realpath(dirname($file)) !== realpath(storage_path('framework/testing'))
    || !str_starts_with(basename($file), 'publication-') || config('database.connections.sqlite.url')) {
    throw new RuntimeException('Only an isolated publication test database is allowed.');
}
Queue::fake();
Notification::fake();
Http::preventStrayRequests();
if ($argv[1] === 'prepare') {
    Artisan::call('migrate', ['--no-interaction' => true]);
    $author = User::factory()->user()->create();
    Cards::create([
        'model_type' => User::class, 'model_id' => $author->id, 'active' => false, 'content' => 'Synthetic post',
    ]);
    Platform::create([
        'name' => 'Synthetic publication', 'type' => Platform::TYPE_DISCORD,
        'active' => true, 'action' => Platform::ACTION_PUBLISH,
        'config' => ['webhook' => 'https://example.test/fake', 'discord_id' => '1', 'channel_id' => '2'],
    ]);

    return;
}

$card = Cards::sole();
$platform = Platform::sole();
touch($file.'.'.$argv[1]);
$deadline = microtime(true) + 10;
while (!is_file($file.'.'.(1 - (int) $argv[1]))) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('The second worker did not arrive.');
    }
    usleep(10000);
}
DB::transaction(function () use ($card) {
    $service = app(CardsService::class);
    $current = $service->lockForReview($card);
    usleep(50000);
    $service->approve($current);
}, 3);

// Run the duplicate workers only after both approval transactions and their
// after-commit callbacks complete. A job cannot run before it is dispatched.
touch($file.'.go'.$argv[1]);
while (!is_file($file.'.go'.(1 - (int) $argv[1]))) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('The approval callback did not finish.');
    }
    usleep(10000);
}

// Force two workers through handle(), independent of the cache lock.
Http::fake(['https://example.test/*' => function () {
    usleep(150000);

    return Http::response(['id' => '123']);
}]);
(new DiscordPublishJob($card, $platform))->handle();
echo json_encode([
    Notification::sent($card, PublishNotification::class)->count(),
    Queue::pushed(DiscordPublishJob::class)->count(),
    Http::recorded()->count(),
]);

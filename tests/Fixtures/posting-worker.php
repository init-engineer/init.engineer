<?php

use App\Domains\Auth\Models\User;
use App\Domains\Social\Services\Posting\PostingAttempt;
use App\Domains\Social\Services\Posting\PostingGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$file = config('database.connections.sqlite.database');
if (!$app->environment('testing') || DB::getDriverName() !== 'sqlite'
    || realpath(dirname($file)) !== realpath(storage_path('framework/testing'))
    || !str_starts_with(basename($file), 'posting-')) {
    throw new RuntimeException('Only an isolated posting test database is allowed.');
}
config(['posting_guard.rules.post_hour.mode' => 'enforce', 'posting_guard.rules.post_hour.limit' => 1]);
$actor = User::withoutEagerLoads()->findOrFail(1);
touch($file.'.'.$argv[2]);
$deadline = microtime(true) + 10;
while (!is_file($file.'.'.(1 - (int) $argv[2]))) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Second process did not reach the barrier.');
    }
    usleep(10000);
}
$result = app(PostingGuard::class)->run($actor, PostingAttempt::post('並行投稿', style: ['theme' => $argv[3], 'font' => 'auraka']), function () {
    usleep(150000);

    return DB::table('writes')->insertGetId(['id' => null]);
}, $argv[1]);
if ($result->decision->conflict) {
    exit('conflict');
}
echo $result->replayed ? 'replayed' : ($result->decision->rejected() ? 'limited' : 'created');

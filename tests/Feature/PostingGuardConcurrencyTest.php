<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PostingGuardConcurrencyTest extends TestCase
{
    public static function races(): array
    {
        return ['same operation' => [true, 'replayed'], 'changed style' => [true, 'conflict'], 'last slot' => [false, 'limited']];
    }

    #[DataProvider('races')]
    public function test_two_processes_cannot_create_or_charge_twice(bool $sameKey, string $other): void
    {
        $file = storage_path('framework/testing/posting-'.Str::uuid().'.sqlite');
        touch($file);
        $processes = [];
        try {
            config(['database.connections.posting_race' => ['driver' => 'sqlite', 'database' => $file]]);
            DB::usingConnection('posting_race', function () {
                Schema::connection('posting_race')->create('users', function (Blueprint $table) {
                    $table->id();
                    $table->timestamps();
                    $table->softDeletes();
                });
                DB::table('users')->insert(['id' => 1, 'created_at' => now()]);
                DB::statement('CREATE TABLE writes (id INTEGER PRIMARY KEY)');
                (require database_path('migrations/2027_01_02_000149_create_social_posting_events.php'))->up();
            });

            $env = [
                'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $file, 'DATABASE_URL' => false,
                'CACHE_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
                'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null',
            ];
            $first = (string) Str::uuid();
            foreach ([$first, $sameKey ? $first : (string) Str::uuid()] as $index => $key) {
                $process = new Process([PHP_BINARY, 'tests/Fixtures/posting-worker.php', $key, (string) $index,
                    $other === 'conflict' && $index ? 'black-yellow' : 'black-green'], base_path(), $env);
                $process->setTimeout(20)->start();
                $processes[] = $process;
            }
            $outcomes = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
                $outcomes[] = trim($process->getOutput());
            }
            $this->assertEqualsCanonicalizing(['created', $other], $outcomes);
            $this->assertSame(1, DB::connection('posting_race')->table('writes')->count());
            $this->assertSame(1, DB::connection('posting_race')->table('social_posting_events')->where('kind', 'post')->count());
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
            DB::purge('posting_race');
            foreach ([$file, $file.'.0', $file.'.1'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}

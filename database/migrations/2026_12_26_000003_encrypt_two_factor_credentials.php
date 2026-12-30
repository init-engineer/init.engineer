<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'two_factor_authentications';

    public function up(): void
    {
        $owners = ['authenticatable_type', 'authenticatable_id'];
        if (DB::table(self::TABLE)->select($owners)->groupBy($owners)->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Resolve duplicate two-factor credentials before upgrading.');
        }

        // Resolve the deployed APP_KEY before performing any schema changes.
        app('encrypter');
        $usesBytea = DB::connection()->getDriverName() === 'pgsql'
            && Schema::getColumnType(self::TABLE, 'shared_secret') === 'bytea';
        Schema::table(self::TABLE, function (Blueprint $table) use ($usesBytea) {
            $secret = $table->text('shared_secret')->change();
            if ($usesBytea) {
                $secret->using("convert_from(shared_secret, 'UTF8')");
            }
            $table->text('recovery_codes')->nullable()->change();
        });

        DB::table(self::TABLE)->chunkById(100, function ($accounts) {
            foreach ($accounts as $account) {
                $secret = $account->shared_secret;
                $codes = $account->recovery_codes;

                // On resumption, verify existing ciphertext with the same key instead of encrypting it again.
                if (! preg_match('/\A[A-Z2-7]+=*\z/', $secret)) {
                    Crypt::decryptString($secret);
                    if ($codes !== null) {
                        Crypt::decryptString($codes);
                    }

                    continue;
                }

                if ($codes !== null && ! is_array(json_decode($codes, true, flags: JSON_THROW_ON_ERROR))) {
                    throw new RuntimeException("Invalid recovery codes for two-factor record {$account->id}.");
                }

                DB::table(self::TABLE)->where('id', $account->id)->update([
                    'shared_secret' => Crypt::encryptString($secret),
                    'recovery_codes' => $codes === null ? null : Crypt::encryptString($codes),
                ]);
            }
        });

        if (! Schema::hasIndex(self::TABLE, $owners, 'unique')) {
            Schema::table(self::TABLE, function (Blueprint $table) use ($owners) {
                $table->unique($owners, 'two_factor_owner_unique');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the pre-upgrade database and APP_KEY to roll back two-factor credentials.');
    }
};

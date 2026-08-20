<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

return new class extends Migration
{
    /**
     * Hash legacy plaintext OAuth client secrets for Passport 13.
     */
    public function up(): void
    {
        DB::table('oauth_clients')
            ->whereNotNull('secret')
            ->orderBy('id')
            ->each(function (object $client): void {
                $secret = (string) $client->secret;

                if ($secret !== '' && password_get_info($secret)['algoName'] !== 'bcrypt') {
                    DB::table('oauth_clients')
                        ->where('id', $client->id)
                        ->update(['secret' => Hash::make($secret)]);
                }
            });
    }

    public function down(): void
    {
        // Bcrypt hashes are one-way, so legacy plaintext secrets cannot be restored.
    }
};

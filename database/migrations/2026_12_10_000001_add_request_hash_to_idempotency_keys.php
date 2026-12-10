<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G1: a key is bound to the request it was first sent with. EnsureIdempotency stores
 * the body's hash and refuses the same key with a different body (e.g. another
 * contract) instead of replaying the first answer. Older keys keep NULL: not checked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('idempotency_keys', function (Blueprint $table) {
            $table->char('request_hash', 64)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('idempotency_keys', function (Blueprint $table) {
            $table->dropColumn('request_hash');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client e-mail verification: a 6-digit code is mailed to the client and the
 * operator enters it while the client is present. Money is not disbursed to a
 * client whose e-mail is filled in but not verified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->timestamp('email_verified_at')->nullable()->after('email');
        });

        Schema::create('client_email_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('email');
            $table->string('code_hash');
            // dateTime, not timestamp: MySQL can give the first timestamp column
            // ON UPDATE CURRENT_TIMESTAMP, which expired the code on every wrong attempt.
            $table->dateTime('expires_at');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('verified_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['client_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_email_verifications');

        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn('email_verified_at');
        });
    }
};

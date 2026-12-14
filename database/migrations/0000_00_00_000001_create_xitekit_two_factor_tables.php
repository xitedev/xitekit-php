<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Xite\Xitekit\Laravel\TwoFactor\DatabaseTwoFactorStore;

// Two-factor authentication (D76) of DatabaseTwoFactorStore: one row per confirmed actor, the
// recovery-code hashes and the remembered devices. `owner` is the SHA-256 of the store's scope
// and the actor's typed identifier.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(DatabaseTwoFactorStore::TABLE, static function (Blueprint $table): void {
            $table->char('owner', 64)->primary();
            $table->text('secret');
            $table->unsignedBigInteger('last_step')->nullable();
            $table->unsignedBigInteger('created_at');
        });
        Schema::create(DatabaseTwoFactorStore::CODES, static function (Blueprint $table): void {
            $table->char('owner', 64);
            $table->char('hash', 64);
            $table->primary(['owner', 'hash']);
        });
        Schema::create(DatabaseTwoFactorStore::DEVICES, static function (Blueprint $table): void {
            $table->char('owner', 64);
            $table->char('token_hash', 64);
            $table->unsignedBigInteger('expires_at')->index();
            $table->primary(['owner', 'token_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(DatabaseTwoFactorStore::DEVICES);
        Schema::dropIfExists(DatabaseTwoFactorStore::CODES);
        Schema::dropIfExists(DatabaseTwoFactorStore::TABLE);
    }
};

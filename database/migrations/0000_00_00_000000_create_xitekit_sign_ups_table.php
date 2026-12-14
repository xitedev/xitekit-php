<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Xite\Xitekit\Laravel\SignUps;

// Pending sign-ups (D107, D158): one row per email until its mailed link finishes it. The key is
// the SHA-256 of the lowercased email, so no collation folds two spellings into one row.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(SignUps::TABLE, static function (Blueprint $table): void {
            $table->char('email_hash', 64)->primary();
            $table->string('email');
            $table->string('name');
            $table->string('token', 64);
            $table->unsignedBigInteger('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(SignUps::TABLE);
    }
};

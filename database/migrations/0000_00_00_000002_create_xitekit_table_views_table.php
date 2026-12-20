<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Xite\Xitekit\Laravel\Views\DatabaseViewStore;

// Saved table views (D246): personal to a user in a tenant. User, tenant, table and name are
// SHA-256 keys, so no collation folds two into one and a user's or tenant's views can be
// forgotten; `slot` (1 to the table's max) is unique per owner and table, so parallel saves
// never pass the limit. The state holds the pairs kept at save.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(DatabaseViewStore::TABLE, static function (Blueprint $table): void {
            $table->id();
            $table->string('view_id', 64)->unique();
            $table->char('user_key', 64);
            $table->char('tenant_key', 64);
            $table->char('table_key', 64);
            $table->unsignedTinyInteger('slot');
            $table->string('name');
            $table->char('name_hash', 64);
            $table->text('state');
            $table->boolean('is_default');
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('updated_at');
            $table->unique(['user_key', 'tenant_key', 'table_key', 'name_hash'], 'xitekit_table_views_name_unique');
            $table->unique(['user_key', 'tenant_key', 'table_key', 'slot'], 'xitekit_table_views_slot_unique');
            $table->index('tenant_key', 'xitekit_table_views_tenant_index');
            $table->index('table_key', 'xitekit_table_views_table_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(DatabaseViewStore::TABLE);
    }
};

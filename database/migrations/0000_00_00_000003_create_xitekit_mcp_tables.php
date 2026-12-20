<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Xite\Xitekit\Laravel\Mcp\McpTables;

// The MCP server (D241–D243): tokens, idempotency keys, OAuth clients, grants, codes and stored
// authorization requests. Only SHA-256 digests of secrets are kept. Owners, principals and keys
// are matched by SHA-256 keys, so no collation folds two into one. Times are Unix seconds.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(McpTables::TOKENS, static function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);
            $table->char('token_hash', 64)->unique();
            $table->string('prefix', 16);
            $table->char('owner_key', 64);
            $table->string('user_type', 64);
            $table->string('user_id', 64);
            $table->unsignedBigInteger('grant_id')->nullable();
            $table->string('name', 80)->nullable();
            $table->string('resource', 255)->nullable();
            $table->string('level', 8);
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('last_used_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->unsignedBigInteger('revoked_at')->nullable();
            $table->unsignedBigInteger('used_at')->nullable();
            $table->text('successor')->nullable();
            $table->index('owner_key', 'xk_mcp_tokens_owner_index');
            $table->index('grant_id', 'xk_mcp_tokens_grant_index');
            $table->index('expires_at', 'xk_mcp_tokens_expires_index');
            $table->index('revoked_at', 'xk_mcp_tokens_revoked_index');
        });
        Schema::create(McpTables::IDEMPOTENCY, static function (Blueprint $table): void {
            $table->id();
            $table->char('principal_key', 64);
            $table->char('key_hash', 64);
            $table->string('tool', 64);
            $table->char('args_digest', 64);
            $table->string('state', 8);
            $table->longText('outcome')->nullable();
            $table->unsignedBigInteger('created_at')->index('xk_mcp_idempotency_created_index');
            $table->unique(['principal_key', 'key_hash'], 'xk_mcp_idempotency_key_unique');
        });
        Schema::create(McpTables::CLIENTS, static function (Blueprint $table): void {
            $table->id();
            $table->char('client_key', 64)->unique();
            $table->string('client_id', 512);
            $table->string('kind', 16);
            $table->string('name', 100);
            $table->string('client_uri', 255)->nullable();
            $table->text('redirect_uris');
            $table->string('auth_method', 16);
            $table->char('secret_hash', 64)->nullable();
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('metadata_fetched_at')->nullable();
            $table->unsignedBigInteger('metadata_expires_at')->nullable();
            $table->unsignedBigInteger('disabled_at')->nullable();
            $table->unsignedBigInteger('last_used_at')->nullable();
        });
        Schema::create(McpTables::GRANTS, static function (Blueprint $table): void {
            $table->id();
            $table->char('owner_key', 64);
            $table->string('user_type', 64);
            $table->string('user_id', 64);
            $table->unsignedBigInteger('client_ref');
            $table->string('level', 8);
            $table->string('resource', 255);
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('activated_at')->nullable();
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('revoked_at')->nullable();
            $table->string('revoked_reason', 32)->nullable();
            $table->unsignedBigInteger('last_used_at')->nullable();
            $table->string('created_ip', 45)->nullable();
            $table->string('redirect_uri', 1024)->nullable();
            $table->index('owner_key', 'xk_mcp_grants_owner_index');
            $table->index('client_ref', 'xk_mcp_grants_client_index');
            $table->index('expires_at', 'xk_mcp_grants_expires_index');
            $table->index('revoked_at', 'xk_mcp_grants_revoked_index');
        });
        Schema::create(McpTables::CODES, static function (Blueprint $table): void {
            $table->id();
            $table->char('code_hash', 64)->unique();
            $table->unsignedBigInteger('grant_id')->index('xk_mcp_codes_grant_index');
            $table->string('redirect_uri', 1024);
            $table->char('code_challenge', 43);
            $table->unsignedBigInteger('expires_at')->index('xk_mcp_codes_expires_index');
            $table->unsignedBigInteger('used_at')->nullable();
        });
        Schema::create(McpTables::REQUESTS, static function (Blueprint $table): void {
            $table->id();
            $table->char('request_hash', 64)->unique();
            $table->char('session_hash', 64)->index('xk_mcp_requests_session_index');
            $table->char('owner_key', 64);
            $table->unsignedBigInteger('client_ref');
            $table->string('redirect_uri', 1024);
            $table->char('code_challenge', 43);
            $table->string('resource', 255);
            $table->string('state', 1024)->nullable();
            $table->string('level', 8);
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('expires_at')->index('xk_mcp_requests_expires_index');
            $table->unsignedBigInteger('used_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach ([McpTables::REQUESTS, McpTables::CODES, McpTables::GRANTS, McpTables::CLIENTS, McpTables::IDEMPOTENCY, McpTables::TOKENS] as $name) {
            Schema::dropIfExists($name);
        }
    }
};

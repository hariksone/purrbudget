<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_oauth_clients', function (Blueprint $table): void {
            $table->id();
            $table->foreignIdFor(User::class)->nullable()->constrained()->cascadeOnDelete();
            $table->string('client_id', 80)->unique();
            $table->string('client_secret_hash', 64)->nullable();
            $table->string('name', 120);
            $table->json('redirect_uris');
            $table->json('grant_types');
            $table->string('token_endpoint_auth_method', 32)->default('none');
            $table->boolean('is_dynamic')->default(true);
            $table->timestamps();
        });

        Schema::create('mcp_oauth_authorization_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('code_hash', 64)->unique();
            $table->foreignId('oauth_client_id')->constrained('mcp_oauth_clients')->cascadeOnDelete();
            $table->foreignIdFor(User::class)->constrained()->cascadeOnDelete();
            $table->string('redirect_uri', 500);
            $table->json('abilities');
            $table->json('scopes');
            $table->string('code_challenge', 128)->nullable();
            $table->string('code_challenge_method', 16)->nullable();
            $table->string('resource', 500)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['expires_at', 'used_at']);
        });

        Schema::table('mcp_tokens', function (Blueprint $table): void {
            $table->foreignId('oauth_client_id')
                ->nullable()
                ->after('user_id')
                ->constrained('mcp_oauth_clients')
                ->nullOnDelete();
            $table->string('refresh_token_hash', 64)
                ->nullable()
                ->unique()
                ->after('token_hash');
            $table->timestamp('refresh_expires_at')
                ->nullable()
                ->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('oauth_client_id');
            $table->dropUnique(['refresh_token_hash']);
            $table->dropColumn(['refresh_token_hash', 'refresh_expires_at']);
        });

        Schema::dropIfExists('mcp_oauth_authorization_codes');
        Schema::dropIfExists('mcp_oauth_clients');
    }
};

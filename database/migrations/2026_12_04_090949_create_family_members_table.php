<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('family_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('role', 20)->default('editor');
            $table->timestamp('joined_at')->useCurrent();
            $table->timestamps();

            $table->index(['family_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('family_members');
    }
};

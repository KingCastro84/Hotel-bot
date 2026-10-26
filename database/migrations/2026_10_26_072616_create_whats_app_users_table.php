<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whats_app_users', function (Blueprint $table) {
            $table->id();
            $table->string('phone_number')->unique(); // e.g., 254757277149
            $table->string('name')->nullable();
            $table->string('current_state')->default('WELCOME'); // Tracks user conversation flow
            $table->timestamp('last_active_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whats_app_users');
    }
};
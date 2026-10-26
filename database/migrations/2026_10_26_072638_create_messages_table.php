<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whats_app_user_id')->constrained('whats_app_users')->cascadeOnDelete();
            $table->enum('direction', ['inbound', 'outbound']); // Who sent it
            $table->text('body');
            $table->string('wamid')->nullable(); // Meta message ID for tracking
            $table->string('status')->default('received'); // received, sent, delivered, read
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};

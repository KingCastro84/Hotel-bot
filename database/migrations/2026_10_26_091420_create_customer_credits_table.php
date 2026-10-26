<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whats_app_user_id')->constrained('whats_app_users')->cascadeOnDelete();
            $table->decimal('outstanding_balance', 8, 2)->default(0.00); // Debt amount in KES
            $table->text('notes')->nullable(); // e.g., "Pending payment for Friday order"
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_credits');
    }
};
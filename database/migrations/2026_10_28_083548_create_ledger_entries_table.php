<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whats_app_user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type'); // charge, payment, credit, payout, adjustment
            $table->integer('amount'); // stored in whole KES (positive or negative)
            $table->string('method')->nullable(); // e.g., M-Pesa, cash
            $table->string('reference')->nullable()->unique(); // e.g., M-Pesa receipt code
            $table->text('description')->nullable();
            $table->string('created_by')->default('system'); // bot, admin, system
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whats_app_user_id')->constrained('whats_app_users')->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            // charge, payment, credit, payout, adjustment
            $table->string('type');
            // Signed whole KES. Positive: customer owes us more. Negative: we owe customer more.
            $table->integer('amount');
            $table->string('method')->nullable();      // cash | mpesa | ...
            $table->string('reference')->nullable()->unique(); // e.g. M-Pesa receipt code
            $table->string('description');
            $table->string('created_by')->default('system');
            $table->timestamps();

            $table->index(['whats_app_user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whats_app_user_id')->constrained('whats_app_users')->cascadeOnDelete();
            $table->text('order_summary');
            $table->decimal('total_amount', 8, 2);
            $table->string('payment_status')->default('paid'); // paid, credit
            $table->string('status')->default('pending'); // pending, preparing, delivered
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
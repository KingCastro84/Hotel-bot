<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mpesa_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('whats_app_user_id')->constrained('whats_app_users')->restrictOnDelete();
            $table->string('phone');                       // the number that received the prompt, 2547...
            $table->unsignedInteger('amount');             // whole KES requested
            $table->string('merchant_request_id')->nullable();
            $table->string('checkout_request_id')->unique();
            // pending, processing, paid, failed, expired
            $table->string('status')->default('pending');
            $table->integer('result_code')->nullable();
            $table->string('result_desc')->nullable();
            $table->string('receipt')->nullable()->unique(); // M-Pesa receipt, for example NLJ7RT61SV
            $table->timestamp('paid_at')->nullable();
            $table->json('callback_payload')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mpesa_payments');
    }
};

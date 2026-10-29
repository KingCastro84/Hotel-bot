<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whats_app_users', function (Blueprint $table) {
            $table->string('language', 5)->default('en');
            $table->string('default_address')->nullable();
            // Highest balance (whole KES) the customer may owe when ordering on account.
            $table->unsignedInteger('credit_limit')->default(0);
            // Tags a customer requires on every recommended item, e.g. ["vegetarian"].
            $table->json('dietary_preferences')->nullable();
            // Short-lived conversation context (selected item, pending quantity, ...).
            $table->json('state_data')->nullable();
            $table->boolean('marketing_opt_in')->default(true);
            $table->timestamp('last_order_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whats_app_users', function (Blueprint $table) {
            $table->dropColumn([
                'language', 'default_address', 'credit_limit',
                'dietary_preferences', 'state_data', 'marketing_opt_in', 'last_order_at',
            ]);
        });
    }
};

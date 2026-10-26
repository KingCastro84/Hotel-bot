<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->string('name'); // e.g., Ugali Nyama Choma
            $table->text('description')->nullable();
            $table->decimal('price', 8, 2); // Price in KES
            $table->string('category')->default('main'); // main, snack, drink
            $table->boolean('is_available')->default(true);
            $table->boolean('is_new')->default(false); // For owner promotions
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_items');
    }
};
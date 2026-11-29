<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->integer('sort_order')->default(0)->index();
            $table->json('settings')->nullable();
        });

        // اختياري: إن كان عمود description من نوع string(255) وتريد وصفاً أطول متعدد الأسطر،
        // أزل التعليق (على Laravel 9 وأقدم يلزم composer require doctrine/dbal):
        // Schema::table('ads', fn (Blueprint $t) => $t->text('description')->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->dropColumn(['sort_order', 'settings']);
        });
    }
};

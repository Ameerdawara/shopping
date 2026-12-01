<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * اللون أصبح اختيارياً: صورة "عامة" بدون لون = color NULL.
     * ملاحظة: في Laravel 10 أو أقدم يلزم تثبيت doctrine/dbal لاستخدام ->change()
     * (في Laravel 11+ يعمل مباشرة).
     */
    public function up(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->string('color', 50)->nullable()->change();
        });
    }

    public function down(): void
    {
        // نملأ القيم الفارغة قبل إعادة العمود إلى NOT NULL حتى لا يفشل التراجع
        DB::table('product_images')->whereNull('color')->update(['color' => '']);

        Schema::table('product_images', function (Blueprint $table) {
            $table->string('color', 50)->nullable(false)->change();
        });
    }
};

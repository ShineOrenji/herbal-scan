<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('herbals') && !Schema::hasColumn('herbals', 'reference_images')) {
            Schema::table('herbals', function (Blueprint $table) {
                $table->json('reference_images')->nullable()->after('image_url');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('herbals') && Schema::hasColumn('herbals', 'reference_images')) {
            Schema::table('herbals', function (Blueprint $table) {
                $table->dropColumn('reference_images');
            });
        }
    }
};

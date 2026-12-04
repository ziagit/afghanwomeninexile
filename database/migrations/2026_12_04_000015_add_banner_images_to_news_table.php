<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The news photo with the headline banner drawn on it, in English and Dari.
     */
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->string('banner_image')->nullable()->after('image');
            $table->string('banner_image_fa')->nullable()->after('banner_image');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropColumn(['banner_image', 'banner_image_fa']);
        });
    }
};

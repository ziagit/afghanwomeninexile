<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Metadata for automated and sourced news posts (credible source links and social hashtags).
     */
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->json('sources')->nullable()->after('body_fa');
            $table->text('hashtags')->nullable()->after('sources');
            $table->boolean('is_automated')->default(false)->after('hashtags');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropColumn(['sources', 'hashtags', 'is_automated']);
        });
    }
};

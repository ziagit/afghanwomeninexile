<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Search/social summaries for news and the automated fact-check record behind each AI post.
     */
    public function up(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->string('summary', 300)->nullable()->after('body_fa');
            $table->string('summary_fa', 300)->nullable()->after('summary');
            $table->json('fact_check')->nullable()->after('is_automated');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropColumn(['summary', 'summary_fa', 'fact_check']);
        });
    }
};

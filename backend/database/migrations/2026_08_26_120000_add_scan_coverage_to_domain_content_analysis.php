<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records how much of the site the check actually read.
 *
 * "No restricted content found" is only worth as much as the coverage behind it, and a
 * reviewer currently has no way to tell a thorough scan from a shallow one. Storing the
 * counts puts that on screen next to the verdict.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_content_analysis', function (Blueprint $table) {
            $table->unsignedInteger('sitemap_urls_seen')->nullable()->after('evidence_refs');
            $table->unsignedInteger('article_pages_read')->nullable()->after('sitemap_urls_seen');
        });
    }

    public function down(): void
    {
        Schema::table('domain_content_analysis', function (Blueprint $table) {
            $table->dropColumn(['sitemap_urls_seen', 'article_pages_read']);
        });
    }
};

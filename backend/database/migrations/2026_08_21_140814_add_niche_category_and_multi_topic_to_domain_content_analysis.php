<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_content_analysis', function (Blueprint $table) {
            // Fixed NicheCategory value. `niche` stays the human-readable label; rules
            // key off this instead, because matching model-authored prose is not a safe
            // rule input.
            $table->string('niche_category')->nullable()->after('niche');
            $table->boolean('is_multi_topic')->default(false)->after('niche_reason');
            $table->text('multi_topic_reason')->nullable()->after('is_multi_topic');
        });
    }

    public function down(): void
    {
        Schema::table('domain_content_analysis', function (Blueprint $table) {
            $table->dropColumn(['niche_category', 'is_multi_topic', 'multi_topic_reason']);
        });
    }
};

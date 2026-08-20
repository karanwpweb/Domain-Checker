<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_content_analysis', function (Blueprint $table) {
            // The site's actual subject matter (e.g. "Technology", "Personal Finance").
            // Distinct from `category`, which names a *restricted* category when one is
            // detected. Nullable: needs the AI classifier, which is optional.
            $table->string('niche')->nullable()->after('domain_check_id');
            $table->decimal('niche_confidence', 5, 4)->nullable()->after('niche');
            $table->text('niche_reason')->nullable()->after('niche_confidence');

            // rules | rules+ai — which layers actually produced this verdict, so a
            // result is interpretable later without guessing whether AI ran.
            $table->string('analysis_source')->default('rules')->after('reason');
            $table->string('classifier_error')->nullable()->after('analysis_source');
        });
    }

    public function down(): void
    {
        Schema::table('domain_content_analysis', function (Blueprint $table) {
            $table->dropColumn([
                'niche', 'niche_confidence', 'niche_reason',
                'analysis_source', 'classifier_error',
            ]);
        });
    }
};

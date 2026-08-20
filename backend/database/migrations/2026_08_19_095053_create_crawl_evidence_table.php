<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crawl_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crawl_run_id')->constrained('crawl_runs');
            $table->string('url');
            // homepage | nav | footer | category | sitemap | article | about |
            // write_for_us | guest_post | contributor | sponsored_content | advertise | editorial_policy | search
            $table->string('page_type');
            $table->text('excerpt')->nullable();
            $table->timestamp('fetched_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crawl_evidence');
    }
};

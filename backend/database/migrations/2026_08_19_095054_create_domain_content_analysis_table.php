<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_content_analysis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_check_id')->constrained('domain_checks');
            $table->string('category')->nullable();
            // found | not_found | unclear
            $table->string('status');
            $table->decimal('confidence', 5, 4)->nullable();
            $table->text('reason')->nullable();
            $table->json('evidence_refs')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_content_analysis');
    }
};

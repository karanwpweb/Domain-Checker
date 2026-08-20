<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qualification_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_check_id')->constrained('domain_checks');
            $table->string('ruleset_version');
            // pass | review | fail | error
            $table->string('automated_status');
            $table->text('reason');
            $table->boolean('exception_triggered')->default(false);
            $table->json('thresholds_used');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qualification_results');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained('domains');
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('bulk_job_id')->nullable()->constrained('bulk_jobs');
            // ERROR: invalid domain input. Queued/processing/completed mirror crawl/metric progress.
            $table->string('status')->default('queued');
            $table->timestamp('submitted_at')->useCurrent();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_checks');
    }
};

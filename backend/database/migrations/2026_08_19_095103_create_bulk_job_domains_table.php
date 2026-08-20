<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bulk_job_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bulk_job_id')->constrained('bulk_jobs');
            $table->foreignId('domain_check_id')->constrained('domain_checks');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_job_domains');
    }
};

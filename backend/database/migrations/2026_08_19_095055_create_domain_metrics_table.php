<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_check_id')->constrained('domain_checks');
            $table->unsignedInteger('dr')->nullable();
            $table->string('dr_source')->nullable();
            $table->timestamp('dr_fetched_at')->nullable();
            $table->unsignedBigInteger('worldwide_traffic')->nullable();
            $table->unsignedBigInteger('us_traffic')->nullable();
            $table->decimal('us_share', 7, 4)->nullable();
            $table->json('provider_status')->nullable();
            $table->json('errors')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_metrics');
    }
};

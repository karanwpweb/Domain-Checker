<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_logs', function (Blueprint $table) {
            $table->id();
            // ahrefs | semrush | ai_classifier
            $table->string('provider');
            $table->foreignId('domain_check_id')->nullable()->constrained('domain_checks');
            $table->json('request')->nullable();
            $table->json('response')->nullable();
            $table->string('status');
            $table->decimal('cost', 10, 4)->nullable();
            $table->timestamp('at')->useCurrent();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_logs');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_checks', function (Blueprint $table) {
            $table->string('raw_input')->nullable()->after('id');
            $table->unsignedBigInteger('domain_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('domain_checks', function (Blueprint $table) {
            $table->dropColumn('raw_input');
            $table->unsignedBigInteger('domain_id')->nullable(false)->change();
        });
    }
};

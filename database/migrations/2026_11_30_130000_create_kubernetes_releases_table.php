<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kubernetes_releases', function (Blueprint $table) {
            $table->string('version')->primary();
            $table->timestamp('prepared_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kubernetes_releases');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kubernetes_clusters', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('endpoint', 2048);
            $table->text('credentials');
            $table->string('cluster_uid')->nullable();
            $table->string('version')->nullable();
            $table->string('platform')->nullable();
            $table->boolean('is_connected')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'name']);
            $table->unique(['team_id', 'cluster_uid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kubernetes_clusters');
    }
};

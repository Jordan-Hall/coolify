<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kubernetes_namespaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // The namespace that the admin saw. One with the same name later gets nothing.
            $table->string('uid')->nullable();
            $table->boolean('is_writable')->default(false);
            $table->boolean('is_terminal_enabled')->default(false);
            $table->timestamps();
            $table->unique(['kubernetes_cluster_id', 'name']);
        });
        Schema::create('kubernetes_namespace_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kubernetes_namespace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->json('abilities');
            $table->timestamps();
            $table->unique(['kubernetes_namespace_id', 'team_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kubernetes_namespace_grants');
        Schema::dropIfExists('kubernetes_namespaces');
    }
};

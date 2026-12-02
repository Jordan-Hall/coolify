<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kubernetes_operations', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            // For whom, and who. A team or a person that is deleted later leaves the record.
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('object_uid');
            $table->string('kind');
            $table->string('namespace')->nullable();
            $table->string('name');
            $table->string('action');
            $table->json('options');
            $table->string('status');
            $table->text('message')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['kubernetes_cluster_id', 'object_uid', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kubernetes_operations');
    }
};

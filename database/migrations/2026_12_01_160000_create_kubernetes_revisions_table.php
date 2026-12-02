<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kubernetes_revisions', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_operation_id')->constrained()->cascadeOnDelete();
            // What was edited. It can be a parent of the object that the person looked at.
            $table->string('object_uid');
            $table->string('route');
            // Both are encrypted: a Secret is in them with its values.
            $table->longText('before');
            $table->longText('after');
            $table->json('paths');
            $table->foreignId('undo_of_id')->nullable()->constrained('kubernetes_revisions')->nullOnDelete();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
            $table->index(['kubernetes_cluster_id', 'object_uid', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kubernetes_revisions');
    }
};

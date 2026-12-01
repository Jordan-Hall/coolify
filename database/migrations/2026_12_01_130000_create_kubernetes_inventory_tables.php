<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kubernetes_clusters', function (Blueprint $table) {
            // The place in the changes of kubelink that the inventory has reached.
            $table->string('inventory_epoch')->nullable();
            $table->unsignedBigInteger('inventory_cursor')->default(0);
            $table->unsignedBigInteger('inventory_generation')->default(0);
            $table->timestamp('inventory_at')->nullable();
        });
        Schema::create('kubernetes_resources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('api_version');
            $table->string('plural');
            $table->string('kind');
            $table->string('state');
            $table->timestamp('seen_at')->nullable();
            $table->text('error')->nullable();
            $table->unique(['kubernetes_cluster_id', 'api_version', 'plural']);
        });
        Schema::create('kubernetes_objects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('uid');
            $table->string('api_version');
            $table->string('plural');
            $table->string('kind');
            $table->string('namespace')->nullable();
            $table->string('name');
            $table->json('owner')->nullable();
            $table->string('owner_uid')->nullable();
            $table->string('root_uid');
            $table->string('claimed_by')->nullable();
            $table->string('ownership')->default('observed');
            $table->string('controller')->nullable();
            $table->unsignedBigInteger('workload_id')->nullable()->index();
            $table->string('health');
            $table->json('status');
            $table->json('labels');
            $table->string('resource_version');
            $table->unsignedBigInteger('generation');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('observed_at');
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['kubernetes_cluster_id', 'uid']);
            $table->index(['kubernetes_cluster_id', 'kind', 'deleted_at']);
            $table->index(['kubernetes_cluster_id', 'namespace', 'name']);
            $table->index(['kubernetes_cluster_id', 'root_uid']);
            $table->index(['kubernetes_cluster_id', 'owner_uid']);
        });
        Schema::create('kubernetes_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('uid');
            $table->string('object_uid')->nullable();
            $table->string('kind');
            $table->string('namespace')->nullable();
            $table->string('name');
            $table->string('type');
            $table->string('reason')->nullable();
            $table->text('message');
            $table->unsignedInteger('count')->default(1);
            $table->unsignedBigInteger('generation');
            $table->timestamp('last_at')->nullable();
            $table->unique(['kubernetes_cluster_id', 'uid']);
            $table->index(['kubernetes_cluster_id', 'object_uid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kubernetes_events');
        Schema::dropIfExists('kubernetes_objects');
        Schema::dropIfExists('kubernetes_resources');
        Schema::table('kubernetes_clusters', function (Blueprint $table) {
            $table->dropColumn(['inventory_epoch', 'inventory_cursor', 'inventory_generation', 'inventory_at']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kubernetes_clusters', function (Blueprint $table): void {
            $table->json('observability_config')->nullable();
            $table->text('cloudflare_tunnel_token')->nullable();
        });

        Schema::table('image_sboms', function (Blueprint $table): void {
            $table->foreignId('server_id')->nullable()->change();
            $table->foreignId('kubernetes_cluster_id')->nullable()->after('server_id')->constrained('kubernetes_clusters')->cascadeOnDelete();
            $table->unique(['kubernetes_cluster_id', 'image_id']);
        });

        Schema::table('image_scans', function (Blueprint $table): void {
            $table->foreignId('server_id')->nullable()->change();
            $table->foreignId('kubernetes_cluster_id')->nullable()->after('server_id')->constrained('kubernetes_clusters')->cascadeOnDelete();
            $table->jsonb('scanner_metadata')->nullable()->after('error_context');
            $table->index(['kubernetes_cluster_id', 'image_id']);
        });

        Schema::table('github_runner_configs', function (Blueprint $table): void {
            $table->foreignId('server_id')->nullable()->change();
            $table->foreignId('kubernetes_cluster_id')->nullable()->unique()->after('server_id')->constrained('kubernetes_clusters')->cascadeOnDelete();
            $table->string('kubernetes_namespace')->nullable()->after('kubernetes_cluster_id');
        });

        Schema::table('github_runner_executions', function (Blueprint $table): void {
            $table->foreignId('github_app_id')->nullable()->change();
            $table->unsignedBigInteger('trigger_workflow_job_id')->nullable()->change();
            $table->foreignId('kubernetes_cluster_id')->nullable()->after('server_id')->constrained('kubernetes_clusters')->cascadeOnDelete();
            $table->string('kubernetes_namespace')->nullable()->after('kubernetes_cluster_id');
            $table->string('kubernetes_job_name')->nullable()->after('kubernetes_namespace');
            $table->index(['kubernetes_cluster_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('github_runner_executions', function (Blueprint $table): void {
            $table->dropIndex(['kubernetes_cluster_id', 'status']);
            $table->dropConstrainedForeignId('kubernetes_cluster_id');
            $table->dropColumn(['kubernetes_namespace', 'kubernetes_job_name']);
        });

        Schema::table('github_runner_configs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('kubernetes_cluster_id');
            $table->dropColumn('kubernetes_namespace');
        });

        Schema::table('image_scans', function (Blueprint $table): void {
            $table->dropIndex(['kubernetes_cluster_id', 'image_id']);
            $table->dropConstrainedForeignId('kubernetes_cluster_id');
            $table->dropColumn('scanner_metadata');
        });

        Schema::table('image_sboms', function (Blueprint $table): void {
            $table->dropUnique(['kubernetes_cluster_id', 'image_id']);
            $table->dropConstrainedForeignId('kubernetes_cluster_id');
        });

        Schema::table('kubernetes_clusters', function (Blueprint $table): void {
            $table->dropColumn(['observability_config', 'cloudflare_tunnel_token']);
        });
    }
};

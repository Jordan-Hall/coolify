<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kubernetes_clusters', function (Blueprint $table) {
            $table->string('preview_cpu_quota', 20)->nullable()->default('2');
            $table->string('preview_memory_quota', 20)->nullable()->default('2Gi');
            $table->unsignedInteger('preview_pod_quota')->default(10);
        });
        Schema::table('kubernetes_workloads', function (Blueprint $table) {
            $table->boolean('is_preview_deployments_enabled')->default(false);
            $table->boolean('is_pr_deployments_public_enabled')->default(false);
            $table->boolean('use_production_values_in_previews')->default(true);
            $table->string('preview_url_template')->default('{{pr_id}}.{{domain}}');
            $table->unsignedInteger('preview_ttl_hours')->nullable()->default(168);
            $table->timestamp('preview_expires_at')->nullable();
            $table->string('pull_request_html_url', 2048)->nullable();
            $table->string('pull_request_ref')->nullable();
            $table->string('preview_namespace', 63)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kubernetes_workloads', function (Blueprint $table) {
            $table->dropColumn([
                'is_preview_deployments_enabled', 'is_pr_deployments_public_enabled', 'use_production_values_in_previews',
                'preview_url_template', 'preview_ttl_hours', 'preview_expires_at',
                'pull_request_html_url', 'pull_request_ref', 'preview_namespace',
            ]);
        });
        Schema::table('kubernetes_clusters', function (Blueprint $table) {
            $table->dropColumn(['preview_cpu_quota', 'preview_memory_quota', 'preview_pod_quota']);
        });
    }
};

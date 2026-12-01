<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array CLUSTER = [
        'build_namespace', 'build_namespace_uid', 'build_repository', 'is_build_registry_insecure', 'build_node_selector', 'build_tolerations', 'build_cpu_limit', 'build_memory_limit', 'build_disk_limit',
        'build_timeout', 'concurrent_builds', 'is_build_network_private', 'build_networks',
    ];

    private const array WORKLOAD = [
        'build_pack', 'git_repository', 'git_branch', 'git_commit_sha', 'base_directory', 'dockerfile_location', 'dockerfile', 'publish_directory', 'build_target', 'install_command', 'build_command', 'build_start_command',
        'static_image', 'custom_nginx_configuration', 'is_spa', 'is_git_submodules_enabled', 'is_git_lfs_enabled', 'is_git_shallow_clone_enabled', 'watch_paths',
        'manual_webhook_secret_github', 'manual_webhook_secret_gitlab', 'manual_webhook_secret_bitbucket', 'manual_webhook_secret_gitea',
        'use_build_secrets', 'inject_build_args_to_dockerfile', 'include_source_commit_in_build', 'disable_build_cache', 'build_repository', 'is_pull_request_from_fork',
    ];

    public function up(): void
    {
        Schema::table('kubernetes_clusters', function (Blueprint $table) {
            $table->string('build_namespace', 63)->nullable();
            $table->string('build_namespace_uid')->nullable();
            $table->string('build_repository')->nullable();
            $table->foreignId('build_registry_credential_id')->nullable()->constrained('registry_credentials')->nullOnDelete();
            $table->boolean('is_build_registry_insecure')->default(false);
            $table->foreignId('build_cluster_id')->nullable()->constrained('kubernetes_clusters')->nullOnDelete();
            $table->json('build_node_selector')->nullable();
            $table->json('build_tolerations')->nullable();
            $table->string('build_cpu_limit', 20)->nullable();
            $table->string('build_memory_limit', 20)->nullable()->default('4Gi');
            $table->string('build_disk_limit', 20)->nullable()->default('20Gi');
            $table->unsignedInteger('build_timeout')->default(1800);
            $table->unsignedInteger('concurrent_builds')->default(2);
            $table->boolean('is_build_network_private')->default(true);
            $table->json('build_networks')->nullable();
        });
        Schema::table('kubernetes_workloads', function (Blueprint $table) {
            $table->string('build_pack', 20)->nullable();
            $table->string('git_repository', 2048)->nullable();
            $table->string('git_branch')->nullable();
            $table->string('git_commit_sha', 64)->nullable();
            $table->foreignId('github_app_id')->nullable()->constrained('github_apps')->restrictOnDelete();
            $table->foreignId('private_key_id')->nullable()->constrained('private_keys')->restrictOnDelete();
            $table->string('base_directory', 1024)->nullable();
            $table->string('dockerfile_location', 1024)->nullable();
            $table->longText('dockerfile')->nullable();
            $table->string('publish_directory', 1024)->nullable();
            $table->string('build_target')->nullable();
            $table->text('install_command')->nullable();
            $table->text('build_command')->nullable();
            $table->text('build_start_command')->nullable();
            $table->string('static_image', 1000)->nullable();
            $table->longText('custom_nginx_configuration')->nullable();
            $table->boolean('is_spa')->default(false);
            $table->boolean('is_git_submodules_enabled')->default(true);
            $table->boolean('is_git_lfs_enabled')->default(true);
            $table->boolean('is_git_shallow_clone_enabled')->default(true);
            $table->text('watch_paths')->nullable();
            foreach (['github', 'gitlab', 'bitbucket', 'gitea'] as $provider) {
                $table->text("manual_webhook_secret_$provider")->nullable();
            }
            $table->boolean('use_build_secrets')->default(false);
            $table->boolean('inject_build_args_to_dockerfile')->default(true);
            $table->boolean('include_source_commit_in_build')->default(false);
            $table->boolean('disable_build_cache')->default(false);
            $table->string('build_repository')->nullable();
            $table->foreignId('preview_of_id')->nullable()->constrained('kubernetes_workloads')->cascadeOnDelete();
            $table->unsignedInteger('pull_request_id')->nullable();
            $table->boolean('is_pull_request_from_fork')->default(false);
            $table->unique(['preview_of_id', 'pull_request_id']);
        });
        Schema::table('kubernetes_deployments', function (Blueprint $table) {
            $table->longText('build')->nullable();
            $table->string('build_hash', 64)->nullable();
            $table->foreignId('build_cluster_id')->nullable()->constrained('kubernetes_clusters')->nullOnDelete();
            $table->json('build_state')->nullable();
            $table->timestamp('build_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kubernetes_deployments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('build_cluster_id');
            $table->dropColumn(['build', 'build_hash', 'build_state', 'build_started_at']);
        });
        Schema::table('kubernetes_workloads', function (Blueprint $table) {
            $table->dropUnique(['preview_of_id', 'pull_request_id']);
            $table->dropConstrainedForeignId('preview_of_id');
            $table->dropConstrainedForeignId('github_app_id');
            $table->dropConstrainedForeignId('private_key_id');
            $table->dropColumn([...self::WORKLOAD, 'pull_request_id']);
        });
        Schema::table('kubernetes_clusters', function (Blueprint $table) {
            $table->dropConstrainedForeignId('build_registry_credential_id');
            $table->dropConstrainedForeignId('build_cluster_id');
            $table->dropColumn(self::CLUSTER);
        });
    }
};

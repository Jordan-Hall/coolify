<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kubernetes_stacks', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 64)->unique();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained('environments')->cascadeOnDelete();
            $table->foreignId('kubernetes_cluster_id')->constrained('kubernetes_clusters')->restrictOnDelete();
            $table->string('namespace', 63);
            $table->string('namespace_uid');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('template')->nullable();
            $table->longText('compose_raw');
            $table->json('compose_parsed')->nullable();
            $table->longText('variables')->nullable();
            $table->string('git_repository', 2048)->nullable();
            $table->string('git_branch')->nullable();
            $table->string('base_directory', 1024)->nullable();
            $table->string('compose_location', 1024)->nullable();
            $table->foreignId('github_app_id')->nullable()->constrained('github_apps')->restrictOnDelete();
            $table->foreignId('private_key_id')->nullable()->constrained('private_keys')->restrictOnDelete();
            $table->boolean('is_git_submodules_enabled')->default(true);
            $table->boolean('is_git_lfs_enabled')->default(true);
            $table->boolean('is_git_shallow_clone_enabled')->default(true);
            $table->boolean('is_raw_compose_deployment_enabled')->default(false);
            $table->string('deploy_status', 32)->nullable();
            $table->text('deploy_error')->nullable();
            $table->timestamp('deleting_at')->nullable();
            $table->timestamps();
            $table->index(['team_id', 'environment_id']);
        });

        Schema::table('kubernetes_workloads', function (Blueprint $table) {
            $table->foreignId('kubernetes_stack_id')->nullable()->constrained('kubernetes_stacks')->cascadeOnDelete();
            $table->string('stack_service_name', 100)->nullable();
            $table->index(['kubernetes_stack_id', 'stack_service_name']);
        });
    }

    public function down(): void
    {
        Schema::table('kubernetes_workloads', function (Blueprint $table) {
            $table->dropIndex(['kubernetes_stack_id', 'stack_service_name']);
            $table->dropConstrainedForeignId('kubernetes_stack_id');
            $table->dropColumn('stack_service_name');
        });
        Schema::dropIfExists('kubernetes_stacks');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kubernetes_clusters', function (Blueprint $table) {
            $table->string('ingress_class')->nullable();
            $table->string('ingress_namespace')->nullable();
            $table->string('cluster_issuer')->nullable();
            $table->string('storage_class')->nullable();
            $table->string('shared_storage_class')->nullable();
        });
        Schema::table('kubernetes_namespaces', function (Blueprint $table) {
            $table->boolean('is_deployable')->default(false);
        });

        Schema::create('kubernetes_workloads', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            // A cluster with workloads cannot be removed: they would run on with nobody who knows them.
            $table->foreignId('kubernetes_cluster_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('namespace');
            // The namespace that it was made in. Another one with the same name is not deployed to.
            $table->string('namespace_uid');
            $table->string('object_kind')->default('Deployment');
            $table->string('object_name');
            $table->json('adopted')->nullable();
            $table->text('secret_key');
            $table->string('image', 1024);
            $table->foreignId('registry_credential_id')->nullable()->constrained()->nullOnDelete();
            $table->string('desired_state')->default('running');
            $table->unsignedInteger('restarts')->default(0);

            $table->unsignedInteger('replicas')->default(1);
            $table->unsignedInteger('max_replicas')->nullable();
            $table->unsignedInteger('cpu_target')->default(80);
            $table->json('ports')->nullable();
            $table->json('published_ports')->nullable();
            $table->json('domain_routes')->nullable();
            $table->string('cpu_request')->nullable()->default('50m');
            $table->string('cpu_limit')->nullable();
            $table->string('memory_request')->nullable()->default('64Mi');
            $table->string('memory_limit')->nullable()->default('512Mi');
            $table->unsignedInteger('gpus')->default(0);
            $table->string('gpu_resource')->default('nvidia.com/gpu');
            $table->json('node_selector')->nullable();
            $table->string('pod_profile')->default('restricted');
            $table->unsignedBigInteger('run_as_user')->nullable();
            $table->unsignedBigInteger('fs_group')->nullable();
            $table->json('capabilities')->nullable();
            $table->boolean('read_only_root')->default(false);
            $table->json('command')->nullable();
            $table->json('arguments')->nullable();
            $table->json('custom_labels')->nullable();
            $table->unsignedInteger('drain_seconds')->default(15);
            $table->unsignedInteger('stop_seconds')->default(30);

            $table->boolean('health_check_enabled')->default(false);
            $table->string('health_check_type')->default('http');
            $table->text('health_check_command')->nullable();
            $table->string('health_check_path')->default('/');
            $table->unsignedInteger('health_check_port')->nullable();
            $table->string('health_check_host')->nullable();
            $table->string('health_check_scheme')->default('http');
            $table->unsignedInteger('health_check_interval')->default(5);
            $table->unsignedInteger('health_check_timeout')->default(5);
            $table->unsignedInteger('health_check_retries')->default(10);
            $table->unsignedInteger('health_check_start_period')->default(5);

            $table->text('pre_deployment_command')->nullable();
            $table->text('post_deployment_command')->nullable();
            $table->unsignedInteger('deployment_command_timeout')->default(3600);

            $table->string('www_redirect')->default('both');
            $table->boolean('force_https')->default(true);
            $table->boolean('permanent_redirect')->default(true);
            $table->boolean('is_http_basic_auth_enabled')->default(false);
            $table->string('http_basic_auth_username')->nullable();
            $table->text('http_basic_auth_password')->nullable();
            $table->text('http_basic_auth_password_hash')->nullable();
            $table->json('ingress_allowed_ips')->nullable();
            $table->json('ingress_request_headers')->nullable();
            $table->json('ingress_response_headers')->nullable();
            $table->boolean('is_gzip_enabled')->default(true);
            $table->boolean('is_stripprefix_enabled')->default(true);

            $table->boolean('is_maintenance_enabled')->default(false);
            $table->longText('maintenance_page')->nullable();
            $table->boolean('is_auto_cancel_enabled')->default(false);
            $table->boolean('is_auto_deploy_enabled')->default(true);

            $table->boolean('is_env_sorting_enabled')->default(false);
            $table->boolean('include_coolify_default_variables')->default(true);
            $table->boolean('redact_all_env_values_in_logs')->default(false);
            $table->timestamp('deleting_at')->nullable();
            $table->boolean('is_deleting_volumes')->default(false);
            $table->text('deletion_message')->nullable();
            $table->timestamps();
            // Two workloads would write the same object.
            $table->unique(['kubernetes_cluster_id', 'namespace', 'object_name']);
        });

        Schema::create('kubernetes_volumes', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('kubernetes_workload_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('mount_path', 1024);
            $table->string('size')->default('1Gi');
            $table->string('storage_class')->nullable();
            $table->boolean('is_shared')->default(false);
            $table->boolean('is_read_only')->default(false);
            $table->string('claim')->nullable();
            // The claim that the first deployment fills it from. Empty again when that is done.
            $table->json('copy_of')->nullable();
            $table->timestamp('detached_at')->nullable();
            $table->timestamps();
            $table->unique(['kubernetes_workload_id', 'name']);
        });

        Schema::create('kubernetes_files', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('kubernetes_workload_id')->constrained()->cascadeOnDelete();
            $table->string('mount_path', 512);
            $table->longText('content');
            $table->unsignedInteger('mode')->default(0444);
            $table->timestamps();
            $table->unique(['kubernetes_workload_id', 'mount_path']);
        });

        Schema::create('kubernetes_deployments', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('kubernetes_workload_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('rollback_of_id')->nullable()->constrained('kubernetes_deployments')->nullOnDelete();
            // The workload while this runs, so that two can never run at once.
            $table->unsignedBigInteger('active_workload_id')->nullable()->unique();
            $table->string('trigger');
            $table->string('image', 1024);
            $table->string('commit')->nullable();
            $table->longText('spec');
            $table->string('spec_hash');
            $table->string('status');
            $table->string('stage');
            $table->string('ending')->nullable();
            $table->text('ending_message')->nullable();
            $table->boolean('is_forced')->default(false);
            $table->unsignedBigInteger('applied_generation')->nullable();
            $table->timestamp('progressed_at')->nullable();
            $table->unsignedInteger('new_pods')->default(0);
            $table->unsignedInteger('old_pods')->default(0);
            $table->boolean('is_cancel_requested')->default(false);
            $table->text('message')->nullable();
            $table->longText('log')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['kubernetes_workload_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kubernetes_deployments');
        Schema::dropIfExists('kubernetes_files');
        Schema::dropIfExists('kubernetes_volumes');
        Schema::dropIfExists('kubernetes_workloads');
        Schema::table('kubernetes_namespaces', fn (Blueprint $table) => $table->dropColumn('is_deployable'));
        Schema::table('kubernetes_clusters', fn (Blueprint $table) => $table->dropColumn(['ingress_class', 'ingress_namespace', 'cluster_issuer', 'storage_class', 'shared_storage_class']));
    }
};

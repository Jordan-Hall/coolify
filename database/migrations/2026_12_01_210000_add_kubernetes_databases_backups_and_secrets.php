<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kubernetes_databases', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('namespace');
            $table->string('namespace_uid')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('engine');
            $table->string('image');
            $table->string('object_name');
            $table->string('status')->default('stopped');
            $table->unsignedInteger('replicas')->default(1);
            $table->string('storage_size')->default('10Gi');
            $table->string('storage_class')->nullable();
            $table->string('cpu_request')->default('100m');
            $table->string('cpu_limit')->nullable();
            $table->string('memory_request')->default('256Mi');
            $table->string('memory_limit')->default('1Gi');
            $table->text('credentials')->nullable();
            $table->text('engine_config')->nullable();
            $table->json('init_scripts')->nullable();
            $table->boolean('ssl_enabled')->default(false);
            $table->string('ssl_mode')->nullable();
            $table->string('ssl_cert_issuer')->nullable();
            $table->boolean('is_public')->default(false);
            $table->unsignedInteger('public_port')->nullable();
            $table->string('public_service_type')->default('NodePort');
            $table->boolean('operator_mode')->default(false);
            $table->timestamp('deleting_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'kubernetes_cluster_id']);
            $table->index(['kubernetes_cluster_id', 'namespace']);
        });

        Schema::create('kubernetes_backups', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('namespace');
            $table->string('backupable_type');
            $table->unsignedBigInteger('backupable_id');
            $table->string('name');
            $table->string('strategy')->default('dump');
            $table->string('frequency')->default('0 2 * * *');
            $table->boolean('enabled')->default(true);
            $table->foreignId('s3_storage_id')->nullable()->constrained('s3_storages')->nullOnDelete();
            $table->string('volume_snapshot_class')->nullable();
            $table->string('pvc_name')->nullable();
            $table->string('databases_to_backup')->nullable();
            $table->unsignedInteger('retention_count')->default(7);
            $table->unsignedInteger('retention_days')->default(30);
            $table->unsignedInteger('timeout')->default(3600);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index(['backupable_type', 'backupable_id']);
            $table->index(['team_id', 'kubernetes_cluster_id']);
        });

        Schema::create('kubernetes_backup_executions', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('kubernetes_backup_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('running');
            $table->string('strategy')->default('dump');
            $table->string('job_name')->nullable();
            $table->string('snapshot_name')->nullable();
            $table->string('s3_path')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('kubernetes_database_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_database_id')->constrained()->cascadeOnDelete();
            $table->string('source_type')->default('s3');
            $table->foreignId('s3_storage_id')->nullable()->constrained('s3_storages')->nullOnDelete();
            $table->string('source_path');
            $table->string('target_database');
            $table->boolean('overwrite_existing')->default(false);
            $table->string('job_name')->nullable();
            $table->string('status')->default('queued');
            $table->text('message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('kubernetes_external_secrets', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('resourceable_type');
            $table->unsignedBigInteger('resourceable_id');
            $table->string('provider')->default('external_secret_operator');
            $table->string('secret_store_name');
            $table->string('secret_store_kind')->default('SecretStore');
            $table->string('refresh_interval')->default('1h');
            $table->text('remote_refs')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index(['resourceable_type', 'resourceable_id'], 'k8s_ext_secrets_resourceable_idx');
        });

        Schema::table('scheduled_tasks', function (Blueprint $table): void {
            $table->foreignId('kubernetes_database_id')->nullable()->after('kubernetes_workload_id')->constrained('kubernetes_databases')->cascadeOnDelete();
            $table->foreignId('kubernetes_stack_id')->nullable()->after('kubernetes_database_id')->constrained('kubernetes_stacks')->cascadeOnDelete();
            $table->string('execution_mode')->default('cronjob')->after('use_shell');
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('kubernetes_stack_id');
            $table->dropConstrainedForeignId('kubernetes_database_id');
            $table->dropColumn('execution_mode');
        });
        Schema::dropIfExists('kubernetes_external_secrets');
        Schema::dropIfExists('kubernetes_database_imports');
        Schema::dropIfExists('kubernetes_backup_executions');
        Schema::dropIfExists('kubernetes_backups');
        Schema::dropIfExists('kubernetes_databases');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kubernetes_clusters', function (Blueprint $table): void {
            $table->json('failover_config')->nullable();
            $table->json('provisioning_config')->nullable();
            $table->string('runtime_class_name')->nullable();
        });

        Schema::table('kubernetes_workloads', function (Blueprint $table): void {
            $table->string('runtime_class_name')->nullable();
            $table->json('failover_config')->nullable();
        });

        Schema::create('kubernetes_servers', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->foreignId('private_key_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('ip');
            $table->unsignedInteger('port')->default(22);
            $table->string('user')->default('root');
            $table->string('role')->default('worker');
            $table->string('node_name')->nullable();
            $table->string('provider')->nullable();
            $table->string('provider_server_id')->nullable();
            $table->string('status')->default('pending');
            $table->string('ssh_host_key_fingerprint')->nullable();
            $table->string('host_key_check_mode')->default('strict');
            $table->json('os_info')->nullable();
            $table->boolean('build_enabled')->default(true);
            $table->json('settings')->nullable();
            $table->timestamp('last_validated_at')->nullable();
            $table->timestamp('last_patched_at')->nullable();
            $table->timestamps();

            $table->unique(['kubernetes_cluster_id', 'ip']);
            $table->index(['team_id', 'kubernetes_cluster_id']);
        });

        Schema::table('server_host_scans', function (Blueprint $table): void {
            $table->foreignId('server_id')->nullable()->change();
            $table->foreignId('kubernetes_server_id')->nullable()->unique()->after('server_id')->constrained('kubernetes_servers')->cascadeOnDelete();
        });

        Schema::create('kubernetes_cluster_layers', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('layer');
            $table->boolean('enabled')->default(true);
            $table->json('config')->nullable();
            $table->string('status')->default('pending');
            $table->timestamp('last_reconciled_at')->nullable();
            $table->timestamps();

            $table->unique(['kubernetes_cluster_id', 'layer']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kubernetes_cluster_layers');
        Schema::table('server_host_scans', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('kubernetes_server_id');
        });
        Schema::dropIfExists('kubernetes_servers');
        Schema::table('kubernetes_workloads', function (Blueprint $table): void {
            $table->dropColumn(['runtime_class_name', 'failover_config']);
        });
        Schema::table('kubernetes_clusters', function (Blueprint $table): void {
            $table->dropColumn(['failover_config', 'provisioning_config', 'runtime_class_name']);
        });
    }
};

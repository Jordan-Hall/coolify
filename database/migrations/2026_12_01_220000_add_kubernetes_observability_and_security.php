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

        Schema::create('kubernetes_image_scans', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_workload_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('image');
            $table->string('image_digest');
            $table->string('grype_job_name')->nullable();
            $table->string('syft_job_name')->nullable();
            $table->string('status')->default('running');
            $table->unsignedInteger('critical_count')->default(0);
            $table->unsignedInteger('high_count')->default(0);
            $table->unsignedInteger('medium_count')->default(0);
            $table->unsignedInteger('low_count')->default(0);
            $table->json('vulnerabilities')->nullable();
            $table->json('sbom')->nullable();
            $table->json('ignored_cves')->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'kubernetes_cluster_id']);
        });

        Schema::create('kubernetes_cluster_events', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('event_type');
            $table->string('severity')->default('info');
            $table->string('title');
            $table->text('message');
            $table->json('channels_notified')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'kubernetes_cluster_id', 'event_type'], 'k8s_events_team_cluster_type_idx');
        });

        Schema::create('kubernetes_dns_records', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_workload_id')->constrained()->cascadeOnDelete();
            $table->string('hostname');
            $table->string('record_type')->default('A');
            $table->string('target');
            $table->string('zone_name')->nullable();
            $table->string('status')->default('synced');
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['kubernetes_workload_id', 'hostname']);
        });

        Schema::create('kubernetes_github_runners', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('namespace');
            $table->string('name');
            $table->string('repository');
            $table->json('labels')->nullable();
            $table->string('job_name');
            $table->string('status')->default('pending');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'kubernetes_cluster_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kubernetes_github_runners');
        Schema::dropIfExists('kubernetes_dns_records');
        Schema::dropIfExists('kubernetes_cluster_events');
        Schema::dropIfExists('kubernetes_image_scans');
        Schema::table('kubernetes_clusters', function (Blueprint $table): void {
            $table->dropColumn(['observability_config', 'cloudflare_tunnel_token']);
        });
    }
};

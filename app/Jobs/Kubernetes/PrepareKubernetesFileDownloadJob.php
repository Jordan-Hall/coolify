<?php

namespace App\Jobs\Kubernetes;

use App\Jobs\PrepareFileDownloadJob;
use App\Models\User;
use App\Services\Kubernetes\KubernetesFilesystemService;
use App\Services\Kubernetes\TerminalTarget;

/** Puts a file of a pod in the download storage. The permission is asked again when it runs. */
class PrepareKubernetesFileDownloadJob extends PrepareFileDownloadJob
{
    public function __construct(
        string $downloadId,
        int $userId,
        public int $teamId,
        public string $clusterUuid,
        string $identifier,
        string $path,
        bool $isDir,
        string $downloadName,
        int $s3StorageId,
        bool $useHelper = false,
    ) {
        parent::__construct($downloadId, $userId, 0, $identifier, $path, $isDir, $downloadName, $s3StorageId, $useHelper);
    }

    protected function upload(string $url, array $headers): void
    {
        $target = TerminalTarget::find(User::findOrFail($this->userId), $this->teamId, $this->clusterUuid, (string) $this->container);
        (new KubernetesFilesystemService($target, $this->useHelper))->uploadToS3($this->path, $this->isDir, $url, $headers);
    }
}

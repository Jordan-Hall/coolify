<?php

namespace App\Models;

use App\Services\Kubernetes\Deploy\File;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A file that the pods of a workload have. */
class KubernetesFile extends BaseModel
{
    protected $fillable = ['mount_path', 'content', 'mode'];

    /** It may hold a secret. */
    protected $hidden = ['content'];

    protected $attributes = ['mode' => 0444];

    protected function casts(): array
    {
        return ['content' => 'encrypted', 'mode' => 'integer'];
    }

    public function workload(): BelongsTo
    {
        return $this->belongsTo(KubernetesWorkload::class, 'kubernetes_workload_id')->withoutGlobalScopes();
    }

    public function toSpec(): File
    {
        return new File($this->mount_path, $this->content, $this->mode);
    }
}

<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesFile;
use App\Models\KubernetesWorkload;
use App\Models\User;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Files that the pods of an application get with the next deployment. */
final class ManageFile
{
    /** @param array<string, mixed> $data mount_path, content, mode (octal text such as 0644) */
    public static function add(KubernetesWorkload $workload, array $data, User $user): KubernetesFile
    {
        return self::store($workload, $data, ['mount_path', 'content'], $user, fn (KubernetesWorkload $now, array $values): KubernetesFile => $now->files()->create($values));
    }

    /** @param array<string, mixed> $data */
    public static function update(KubernetesFile $file, array $data, User $user): KubernetesFile
    {
        return self::store($file->workload, $data, [], $user, function (KubernetesWorkload $now, array $values) use ($file): KubernetesFile {
            $file->update($values);

            return $file;
        }, $file);
    }

    public static function delete(KubernetesFile $file, User $user): void
    {
        self::store($file->workload, [], [], $user, fn (): ?bool => $file->delete());
    }

    /** @param list<string> $required */
    private static function store(KubernetesWorkload $workload, array $data, array $required, User $user, Closure $change, ?KubernetesFile $file = null): mixed
    {
        Gate::forUser($user)->authorize('update', $workload);
        $workload->isAdopted() && throw ValidationException::withMessages(['mount_path' => 'Coolify did not take over the files of this application.']);
        $rules = ['mount_path' => ['required', 'string', 'max:1024'], 'content' => ['present', 'nullable', 'string'], 'mode' => ['nullable', 'string', 'regex:/\A0?[0-7]{3}\z/']];
        $values = Validator::make($data, Arr::only($rules, [...$required, ...array_keys($data)]), ['mode.regex' => 'A mode is three digits such as 644.'])->validate();
        array_key_exists('content', $values) && $values['content'] = (string) $values['content'];
        if (array_key_exists('mode', $values)) {
            blank($values['mode']) ? Arr::forget($values, 'mode') : $values['mode'] = octdec($values['mode']);
        }
        $result = DB::transaction(function () use ($workload, $values, $change, $file): mixed {
            $now = KubernetesWorkload::withoutGlobalScopes()->lockForUpdate()->findOrFail($workload->id);
            $before = $now->spec()->problems();
            if (isset($values['mount_path']) && $now->files()->where('mount_path', $values['mount_path'])->when($file, fn ($query) => $query->whereKeyNot($file->id))->exists()) {
                throw ValidationException::withMessages(['mount_path' => 'Another file of the application has this path.']);
            }
            $result = $change($now, $values);
            $problems = array_diff($now->spec()->problems(), $before);
            $problems === [] || throw ValidationException::withMessages(['mount_path' => array_values($problems)]);

            return $result;
        });
        auditLog('kubernetes.workload.files', ['resource' => 'kubernetes_workload', 'team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid, 'audit_description' => "Files of {$workload->name} changed"]);

        return $result;
    }
}

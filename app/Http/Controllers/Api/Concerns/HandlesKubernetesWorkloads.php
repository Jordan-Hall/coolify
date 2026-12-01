<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

trait HandlesKubernetesWorkloads
{
    /** Another team has no such application, and neither has a token that does not reach it. */
    private function workload(string $uuid, string $ability): KubernetesWorkload
    {
        $workload = KubernetesWorkload::query()->where('team_id', (int) getTeamIdFromToken())->where('uuid', $uuid)->first() ?? abort(404, 'Application not found.');
        $this->authorize($ability, $workload);

        return $workload;
    }

    /** Runs an action, and gives what it refuses as the answer. */
    private function answer(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (ValidationException $exception) {
            return response()->json(['message' => 'Validation failed.', 'errors' => $exception->errors()], 422);
        } catch (KubernetesException $exception) {
            return response()->json(['message' => $exception->getMessage()], match ($exception->reason) {
                ErrorCode::Forbidden => 403,
                ErrorCode::NotFound => 404,
                ErrorCode::Invalid, ErrorCode::TooLarge => 422,
                ErrorCode::Conflict, ErrorCode::Expired, ErrorCode::Refused => 409,
                ErrorCode::Busy => 429,
                default => 502,
            });
        }
    }

    /**
     * What may be in the request. A field that nobody knows is refused, so a typing error is not silence.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function input(Request $request, array $rules): array
    {
        $data = $request->isMethod('GET') ? $request->query() : ($request->isJson() ? $request->json()->all() : $request->post());
        $errors = customApiValidator($data, $rules)->errors();
        $known = array_map(fn (string $key): string => explode('.', $key)[0], array_keys($rules));
        foreach (array_diff(array_keys($data), $known) as $field) {
            $errors->add((string) $field, 'This field is not allowed.');
        }
        $errors->isEmpty() || throw ValidationException::withMessages($errors->toArray());

        return $data;
    }

    private function readsSecrets(KubernetesWorkload $workload): bool
    {
        return request()->attributes->get('can_read_sensitive', false) === true && Gate::allows('viewSensitive', $workload);
    }

    /** @return array<string, mixed> */
    private function deploymentReport(KubernetesDeployment $deployment): array
    {
        return [
            'deployment_uuid' => $deployment->uuid, 'status' => $deployment->status->value, 'stage' => $deployment->stage->value, 'trigger' => $deployment->trigger,
            'message' => $deployment->message, 'image' => $deployment->image, 'commit' => $deployment->commit, 'is_forced' => $deployment->is_forced,
            'new_pods' => $deployment->new_pods, 'old_pods' => $deployment->old_pods,
            'created_at' => $deployment->created_at, 'started_at' => $deployment->started_at, 'finished_at' => $deployment->finished_at,
        ];
    }

    private function queued(KubernetesDeployment $deployment, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'deployment_uuid' => $deployment->uuid], 202);
    }
}

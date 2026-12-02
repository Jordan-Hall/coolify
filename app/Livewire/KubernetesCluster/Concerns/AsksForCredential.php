<?php

namespace App\Livewire\KubernetesCluster\Concerns;

use App\Actions\Kubernetes\ProbeKubernetesCluster;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\Discovery;
use App\Services\Kubernetes\Kubeconfig;
use App\Services\Kubernetes\KubernetesException;
use Closure;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

/** The form for the address and the login of a cluster. */
trait AsksForCredential
{
    public string $source = 'token';

    public string $endpoint = '';

    public string $ca = '';

    public string $token = '';

    public string $kubeconfig = '';

    public string $context = '';

    /** @var list<string> */
    #[Locked]
    public array $contexts = [];

    /** @var array{version: string, platform: string}|null */
    #[Locked]
    public ?array $found = null;

    /** What was found is only true for what was asked. */
    public function updatedAsksForCredential(string $property): void
    {
        if (! in_array($property, ['source', 'endpoint', 'ca', 'token', 'kubeconfig', 'context'], true)) {
            return;
        }
        $this->found = null;
        if ($property === 'kubeconfig') {
            $this->reset('context', 'contexts');
            rescue(fn () => $this->contexts = Kubeconfig::contexts($this->kubeconfig), report: false);
            $this->context = $this->contexts[0] ?? '';
        }
    }

    private function probe(): ?Discovery
    {
        return $this->attempt(function (): Discovery {
            $discovery = ProbeKubernetesCluster::run($this->credential());
            $this->found = ['version' => $discovery->version, 'platform' => $discovery->platform];

            return $discovery;
        });
    }

    private function credential(): Credential
    {
        $this->validate([
            'source' => ['required', Rule::in(['token', 'kubeconfig'])],
            'endpoint' => ['required_if:source,token', 'string', 'max:2048'],
            'ca' => ['nullable', 'string', 'max:65536'],
            'token' => ['required_if:source,token', 'string', 'max:16384'],
            'kubeconfig' => ['required_if:source,kubeconfig', 'string', 'max:1048576'],
        ], attributes: ['endpoint' => 'API endpoint', 'ca' => 'CA certificate']);
        if ($this->source === 'kubeconfig') {
            try {
                return Kubeconfig::credential($this->kubeconfig, $this->context ?: null);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['kubeconfig' => $exception->getMessage()]);
            }
        }

        return new Credential(trim($this->endpoint), trim($this->ca) ?: null, token: trim($this->token));
    }

    /**
     * Runs something that contacts the cluster. An address field must not become a tool to scan a network.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T|null
     */
    private function attempt(Closure $run): mixed
    {
        abort_unless(kubernetesEnabled(), 404);
        $this->resetErrorBag();
        $key = 'kubernetes-probe:'.auth()->id();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            $this->addError('endpoint', 'Too many tries. Wait a minute.');

            return null;
        }
        RateLimiter::hit($key);
        try {
            return $run();
        } catch (ValidationException $exception) {
            // With a kubeconfig there is no field for the address.
            $errors = $exception->errors();
            if ($this->source === 'kubeconfig' && isset($errors['endpoint'])) {
                $errors = ['kubeconfig' => $errors['endpoint']] + $errors;
            }
            $this->found = null;
            throw ValidationException::withMessages($errors);
        } catch (KubernetesException $exception) {
            $this->found = null;
            $this->addError($this->source === 'kubeconfig' ? 'kubeconfig' : 'endpoint', $exception->getMessage());

            return null;
        }
    }

    private function forgetCredential(): void
    {
        $this->reset('endpoint', 'ca', 'token', 'kubeconfig', 'context', 'contexts', 'found');
    }
}

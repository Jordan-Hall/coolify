<?php

namespace Tests\Support;

use App\Models\ApplicationSetting;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Component;
use ReflectionClass;
use ReflectionMethod;

/** Lists every function of Coolify that kubernetes/parity.json must answer, read from the source. */
class ParityInventory
{
    private const HOOKS = '/^(mount|render|rules|messages|validationAttributes|boot|booted|hydrate|dehydrate|updating|updated|exception|getListeners|getPollingInterval)/';

    /** @return list<string> */
    public static function items(): array
    {
        $items = [...self::screens(), ...self::routes(), ...self::tools(), ...self::settings()];
        sort($items);

        return array_values(array_unique($items));
    }

    /**
     * The actions a screen offers: its own and its traits' public methods, without Livewire's.
     *
     * @return list<string>
     */
    public static function methods(object|string $component): array
    {
        $methods = [];
        foreach ((new ReflectionClass($component))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isStatic() && ! method_exists(Component::class, $method->name) && ! preg_match(self::HOOKS, $method->name) && ! str_starts_with($method->name, '__')) {
                $methods[] = $method->name;
            }
        }
        sort($methods);

        return $methods;
    }

    /** @return list<string> */
    private static function screens(): array
    {
        $items = [];
        foreach (File::allFiles(app_path('Livewire')) as $file) {
            $name = Str::before($file->getRelativePathname(), '.php');
            $class = 'App\\Livewire\\'.str_replace('/', '\\', $name);
            if (is_subclass_of($class, Component::class)) {
                $items[] = "Screen $name";
                array_push($items, ...array_map(fn (string $method) => "Screen $name::$method", self::methods($class)));
            }
        }

        return $items;
    }

    /** @return list<string> */
    private static function routes(): array
    {
        $items = [];
        foreach (Route::getRoutes() as $route) {
            if (Str::is(['api/*', 'webhooks/*'], $route->uri())) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $items[] = "API $method {$route->uri()}";
                }
            }
        }

        return $items;
    }

    /** @return list<string> */
    private static function tools(): array
    {
        return array_map(fn ($file) => 'MCP '.$file->getBasename('.php'), File::allFiles(app_path('Mcp/Tools')));
    }

    /** @return list<string> */
    private static function settings(): array
    {
        $setting = new ApplicationSetting;

        return array_map(fn (string $name) => "App setting $name", array_diff([...$setting->getFillable(), ...array_keys($setting->getCasts())], ['id', 'application_id']));
    }
}

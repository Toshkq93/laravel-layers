<?php

declare(strict_types=1);

namespace Toshkq93\LaravelLayers\Generation;

/**
 * Module the layers are generated into (--module=Billing), instead of app/.
 */
final class TargetModule
{
    /** Where the input DTOs go by default: Data/ is public to other modules, requests are not their business. */
    private const INPUT = ['Data\\Input' => 'Http\\Data'];

    public function __construct(
        public readonly string $name,
        public readonly string $namespace,
        public readonly string $path,
    ) {}

    /**
     * config('layers.layers') for the module:
     *
     * - App\Services -> Modules\Billing\Services;
     * - App\Data\Input -> Modules\Billing\Http\Data: input DTOs are internal to
     *   the module, unlike Data/. A namespace changed in the config is kept;
     * - layers with their own path stay in the application, in a directory
     *   of the module, so composer and phpunit find them without changes:
     *   Database\Factories\Billing, Tests\Feature\Billing.
     *
     * @param  array<string, array{namespace: string, suffix?: string, extends?: string|null, path?: string}>  $layers
     * @return array<string, array{namespace: string, suffix?: string, extends?: string|null, path?: string}>
     */
    public function layers(array $layers, string $appNamespace): array
    {
        $app = trim($appNamespace, '\\').'\\';

        $result = [];

        foreach ($layers as $name => $layer) {
            $namespace = trim($layer['namespace'], '\\');

            if (isset($layer['path'])) {
                $layer['namespace'] = $namespace.'\\'.$this->name;
                $layer['path'] = rtrim($layer['path'], '/').'/'.$this->name;
            } elseif (str_starts_with($namespace.'\\', $app)) {
                $inner = substr($namespace, strlen($app));
                $inner = $name === Layer::Input->value ? self::INPUT[$inner] ?? $inner : $inner;
                $layer['namespace'] = rtrim($this->namespace.'\\'.$inner, '\\');
            }

            $result[$name] = $layer;
        }

        return $result;
    }

    /**
     * Where to look for the factory of a related table: this module, the
     * application, then the other modules (database/factories/Catalog).
     * Factories kept inside the modules are internal to them, so with such a
     * config the other modules are left out.
     *
     * @param  array{namespace: string, path?: string}  $factory  the layer config of the application
     * @param  list<string>  $modules  names of all modules
     * @return array<string, string|null> namespace => directory, null when only the class name is tried
     */
    public function factories(array $factory, array $modules): array
    {
        $namespace = trim($factory['namespace'], '\\');

        if (! isset($factory['path'])) {
            return [$namespace => null];
        }

        $path = rtrim($factory['path'], '/');
        $directories = [$namespace.'\\'.$this->name => $path.'/'.$this->name, $namespace => $path];

        foreach ($modules as $module) {
            $directories[$namespace.'\\'.$module] = $path.'/'.$module;
        }

        return $directories;
    }
}

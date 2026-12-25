<?php

declare(strict_types=1);

namespace Toshkq93\LaravelLayers\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use RuntimeException;
use Toshkq93\Boundaries\Modules\Module;
use Toshkq93\Boundaries\Modules\ModuleRegistry;
use Toshkq93\LaravelLayers\Generation\Action;
use Toshkq93\LaravelLayers\Generation\Blueprint;
use Toshkq93\LaravelLayers\Generation\Layer;
use Toshkq93\LaravelLayers\Generation\LayerGenerator;
use Toshkq93\LaravelLayers\Generation\ModelOrder;
use Toshkq93\LaravelLayers\Generation\Naming;
use Toshkq93\LaravelLayers\Generation\ProviderWriter;
use Toshkq93\LaravelLayers\Generation\RouteGroup;
use Toshkq93\LaravelLayers\Generation\RouteWriter;
use Toshkq93\LaravelLayers\Generation\StubRenderer;
use Toshkq93\LaravelLayers\Generation\TargetModule;
use Toshkq93\LaravelLayers\Schema\ModelInspector;

use function Laravel\Prompts\multiselect;

class MakeLayersCommand extends Command
{
    protected $signature = 'make:layers
        {model?* : Model names (Post, Blog/Post) or fully qualified classes; several are generated in one run}
        {--all-models : Every Eloquent model of the application (app/Models, or app/ without it) or of the module}
        {--module= : Generate into a module of toshkq93/laravel-boundaries (Billing)}
        {--all : Generate every layer except the gate, the contract and the middleware (add --gate, --contract, --middleware)}
        {--input : Input DTOs, one per action (validation)}
        {--output : Output DTO}
        {--resource : API resource returned by the controller}
        {--repository : Repository}
        {--contract : Repository interface, bound to the repository; services depend on it}
        {--service : Service}
        {--controller : Controller}
        {--gate : Policy + authorize() in the input DTOs}
        {--middleware : Middleware for the model routes (an empty handle() to fill in)}
        {--route : Routes in routes/api.php}
        {--factory : Model factory with Faker values matching the schema}
        {--test : Feature tests for the generated API}
        {--actions= : Comma-separated actions: index,show,store,update,destroy}
        {--force : Overwrite existing files and the route block}
        {--dry-run : Show what would be generated without writing anything}';

    protected $description = 'Generate architectural layers (DTOs, API resources, repository, service, controller, gate, middleware, routes, factory, tests) for one or more models';

    /** Command option => layer */
    private const OPTIONS = [
        'input' => Layer::Input,
        'output' => Layer::Output,
        'resource' => Layer::Resource,
        'repository' => Layer::Repository,
        'contract' => Layer::Contract,
        'service' => Layer::Service,
        'controller' => Layer::Controller,
        'gate' => Layer::Policy,
        'middleware' => Layer::Middleware,
        'route' => Layer::Route,
        'factory' => Layer::Factory,
        'test' => Layer::Test,
    ];

    /** Layers left out of --all and the defaults: generated only when asked for. */
    private const OPT_IN = [Layer::Policy, Layer::Contract, Layer::Middleware];

    private ?TargetModule $module = null;

    public function handle(Filesystem $files, ModelInspector $inspector): int
    {
        try {
            $this->module = $this->module();
            $definitions = ModelOrder::sort(array_map(
                fn (string $class) => $inspector->inspect($class),
                $this->models(),
            ));
            $layers = $this->layers();
            $actions = $this->actions();
            $namings = array_map(fn ($definition) => new Naming(
                $definition,
                $this->module?->layers(Naming::withDefaults(config('layers.layers')), $this->laravel->getNamespace()) ?? config('layers.layers'),
                $this->rootNamespace(),
                $this->rootPath(),
                config('layers.properties', Naming::PROPERTIES_CAMEL),
                base_path(),
                $this->relatedFactories(),
            ), $definitions);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($layers === [] || $actions === []) {
            $this->components->warn('Nothing to generate.');

            return self::SUCCESS;
        }

        // Related classes generated in this run count as existing (see Blueprint::relatedExists()).
        $batch = count($definitions) > 1
            ? array_combine(array_map(fn ($d) => $d->class, $definitions), array_map(fn ($d) => $d->table, $definitions))
            : [];
        $announced = [];

        foreach ($definitions as $i => $definition) {
            if (count($definitions) > 1) {
                $this->newLine();
                $this->line('  <options=bold>'.$definition->class.'</>');
            }

            $selected = new Blueprint(
                $definition,
                $namings[$i],
                $layers,
                $actions,
                RouteGroup::fromConfig(config('layers.routes.group')),
                batch: $batch,
            );
            $blueprint = $selected->withImplicitLayers();

            foreach ($blueprint->layers as $layer) {
                if (! in_array($layer, $layers, true) && ! isset($announced[$layer->value])) {
                    $announced[$layer->value] = true;
                    $this->components->info("Also generating {$layer->label()}: the selected layers depend on it.");
                }
            }

            $this->generate($files, $blueprint);
        }

        return self::SUCCESS;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function module(): ?TargetModule
    {
        $name = $this->option('module');

        if ($name === null) {
            return null;
        }

        if (! class_exists(ModuleRegistry::class)) {
            throw new InvalidArgumentException('--module needs toshkq93/laravel-boundaries: composer require toshkq93/laravel-boundaries');
        }

        $module = $this->laravel->make(ModuleRegistry::class)->find($name);

        if ($module === null) {
            throw new InvalidArgumentException("Module [{$name}] not found. Create it with: php artisan make:module {$name}");
        }

        return new TargetModule($module->name, $module->namespace, $module->path);
    }

    /**
     * Factories of the application and of the other modules, for foreign keys that leave the module.
     *
     * @return array<string, string|null>
     */
    private function relatedFactories(): array
    {
        $factory = config('layers.layers.factory');

        if ($this->module === null || $factory === null) {
            return [];
        }

        return $this->module->factories($factory, array_values(array_map(
            fn (Module $module) => $module->name,
            $this->laravel->make(ModuleRegistry::class)->all(),
        )));
    }

    /** Root namespace of the generated classes: App\ or Modules\Billing\ */
    private function rootNamespace(): string
    {
        return $this->module !== null ? $this->module->namespace.'\\' : $this->laravel->getNamespace();
    }

    /** Directory of the root namespace: app/ or modules/Billing, or a path inside it. */
    private function rootPath(string $path = ''): string
    {
        $root = $this->module !== null ? $this->module->path : app_path();

        return $path === '' ? $root : $root.'/'.$path;
    }

    private function generate(Filesystem $files, Blueprint $blueprint): void
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $generator = new LayerGenerator(new StubRenderer(base_path('stubs/layers')));

        foreach ($generator->generate($blueprint) as $file) {
            $relative = $this->relative($file->path);
            $exists = $files->exists($file->path);

            if ($exists && ! $force) {
                $this->components->twoColumnDetail($relative, '<fg=yellow>exists, skipped</>');

                continue;
            }

            if ($dryRun) {
                $this->components->twoColumnDetail($relative, '<fg=cyan>'.($exists ? 'would overwrite' : 'would create').'</>');

                if ($this->output->isVerbose()) {
                    $this->line($file->contents);
                }

                $this->notes($file->notes);

                continue;
            }

            $files->ensureDirectoryExists(dirname($file->path));
            $files->put($file->path, $file->contents);
            $this->components->twoColumnDetail($relative, $exists ? '<fg=green>overwritten</>' : '<fg=green>created</>');
            $this->notes($file->notes);
        }

        if ($blueprint->generates(Layer::Contract) && ! $blueprint->bindAttribute) {
            $this->writeBinding($files, $blueprint, $dryRun);
        }

        if ($blueprint->generates(Layer::Route)) {
            $this->writeRoutes($files, $blueprint, $dryRun, $force);
        }

        $this->policyHint($blueprint);
    }

    /** @param list<string> $notes */
    private function notes(array $notes): void
    {
        foreach ($notes as $note) {
            $this->components->warn($note);
        }
    }

    /** @return list<Layer> */
    private function layers(): array
    {
        $defaults = array_filter(self::OPTIONS, fn (Layer $l) => ! in_array($l, self::OPT_IN, true));
        $layers = [];

        foreach (self::OPTIONS as $option => $layer) {
            if ($this->option($option) || ($this->option('all') && isset($defaults[$option]))) {
                $layers[] = $layer;
            }
        }

        if ($layers !== [] || ! $this->input->isInteractive()) {
            return $layers ?: array_values($defaults);
        }

        $chosen = multiselect(
            label: 'Which layers should be generated?',
            options: collect(self::OPTIONS)->mapWithKeys(fn (Layer $l, string $option) => [$option => $l->label()])->all(),
            default: array_keys($defaults),
            scroll: 10,
        );

        return array_values(array_map(fn (string $option) => self::OPTIONS[$option], $chosen));
    }

    /** @return list<Action> */
    private function actions(): array
    {
        if ($this->option('actions') !== null) {
            return Action::parse($this->option('actions'));
        }

        $default = Action::parse(config('layers.actions', []));

        if (! $this->input->isInteractive() || $this->option('all') || $this->hasLayerOptions()) {
            return $default;
        }

        $chosen = multiselect(
            label: 'Which actions?',
            options: collect(Action::cases())->mapWithKeys(fn (Action $a) => [$a->value => $a->value])->all(),
            default: array_map(fn (Action $a) => $a->value, $default),
        );

        return Action::parse($chosen);
    }

    private function hasLayerOptions(): bool
    {
        foreach (array_keys(self::OPTIONS) as $option) {
            if ($this->option($option)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<class-string>
     */
    private function models(): array
    {
        $names = array_values(array_filter((array) $this->argument('model'), fn ($n) => trim((string) $n) !== ''));

        if ($this->option('all-models')) {
            $names = [...$names, ...$this->discoverModels()];
        }

        if ($names === []) {
            throw new InvalidArgumentException('Pass a model (make:layers Post) or --all-models.');
        }

        return array_values(array_unique(array_map(fn ($name) => $this->resolveModel((string) $name), $names)));
    }

    /**
     * Non-abstract Eloquent models in app/Models or the module's Models (or app/ when there is no
     * Models directory), the way Laravel's model:show looks them up.
     *
     * @return list<class-string>
     */
    private function discoverModels(): array
    {
        $dir = is_dir($this->rootPath('Models')) ? $this->rootPath('Models') : $this->rootPath();
        $models = [];

        foreach ((new \Symfony\Component\Finder\Finder)->files()->in($dir)->name('*.php')->sortByName() as $file) {
            $relative = str_replace(['/', '.php'], ['\\', ''], ltrim(substr($file->getPathname(), strlen($this->rootPath())), '/'));
            $class = $this->rootNamespace().$relative;

            if (class_exists($class) && is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)
                && ! (new \ReflectionClass($class))->isAbstract()) {
                $models[] = $class;
            }
        }

        if ($models === []) {
            throw new InvalidArgumentException("No Eloquent models found in {$this->relative($dir)}.");
        }

        return $models;
    }

    /** @return class-string */
    private function resolveModel(string $name): string
    {
        $name = trim(str_replace('/', '\\', $name), '\\');
        $root = $this->rootNamespace();

        foreach ([$name, $root.'Models\\'.$name, $root.$name] as $class) {
            if (class_exists($class)) {
                return $class;
            }
        }

        throw new InvalidArgumentException("Model [{$name}] not found".($this->module !== null ? " in the {$this->module->name} module. Pass the full class name for a model outside of it." : '.'));
    }

    /**
     * Without #[Bind] (Laravel 11) the contract is bound in a service provider.
     */
    private function writeBinding(Filesystem $files, Blueprint $blueprint, bool $dryRun): void
    {
        $provider = $this->rootNamespace().'Providers\\RepositoryServiceProvider';
        $path = $this->rootPath('Providers/RepositoryServiceProvider.php');
        $writer = new ProviderWriter($files, new StubRenderer(base_path('stubs/layers')));

        if ($dryRun) {
            $this->components->twoColumnDetail($this->relative($path), '<fg=cyan>would bind the contract</>');
            $this->line($writer->binding($blueprint));

            return;
        }

        $result = $writer->write($blueprint, $path, $provider, $this->laravel->getBootstrapProvidersPath());

        if ($result['status'] === ProviderWriter::NO_MARKER) {
            $this->components->warn("{$this->relative($path)} has no `// layers:bindings` marker. Add to \$bindings: {$writer->binding($blueprint)}");

            return;
        }

        $this->components->twoColumnDetail($this->relative($path), match ($result['status']) {
            ProviderWriter::SKIPPED => '<fg=yellow>binding exists, skipped</>',
            ProviderWriter::CREATED => '<fg=green>created, contract bound</>',
            default => '<fg=green>contract bound</>',
        });

        if ($result['registered']) {
            $this->components->twoColumnDetail('bootstrap/providers.php', '<fg=green>provider registered</>');
        }
    }

    private function writeRoutes(Filesystem $files, Blueprint $blueprint, bool $dryRun, bool $force): void
    {
        if (! $blueprint->has(Layer::Controller)) {
            $this->components->warn('Routes skipped: '.$blueprint->naming->fqcn(Layer::Controller).' does not exist. Generate it with --controller.');

            return;
        }

        $writer = new RouteWriter($files);
        $path = $this->module !== null ? $this->rootPath('routes/api.php') : base_path(config('layers.routes.file', 'routes/api.php'));

        if ($dryRun) {
            $this->components->twoColumnDetail($this->relative($path), '<fg=cyan>would add routes</>');
            $this->line($writer->block($blueprint));

            return;
        }

        $result = $writer->write($blueprint, $path, $force);

        $this->components->twoColumnDetail($this->relative($path), match ($result['status']) {
            RouteWriter::SKIPPED => '<fg=yellow>routes exist, skipped</>',
            RouteWriter::REPLACED => '<fg=green>routes replaced</>',
            default => '<fg=green>routes added</>',
        });

        // The service provider of a module loads its routes/api.php.
        if ($this->module !== null) {
            return;
        }

        $registered = $writer->ensureRegistered(base_path('bootstrap/app.php'), $path, base_path());

        if ($registered === true) {
            $this->components->twoColumnDetail('bootstrap/app.php', '<fg=green>api routes registered</>');
        } elseif ($registered === false) {
            $this->components->warn("Register {$this->relative($path)} in bootstrap/app.php (withRouting(api: ...)) or run `php artisan install:api`.");
        }
    }

    /**
     * Laravel discovers App\Policies\{Model}Policy for App\Models\{Model}
     * (and Modules\Billing\Policies for Modules\Billing\Models);
     * any other location must be registered by hand.
     */
    private function policyHint(Blueprint $blueprint): void
    {
        if (! $blueprint->generates(Layer::Policy)) {
            return;
        }

        $policy = $blueprint->naming->fqcn(Layer::Policy);
        $model = $blueprint->model->class;
        $root = $this->rootNamespace();
        $name = $blueprint->model->name();

        $discovered = in_array($model, [$root.'Models\\'.$name, $root.$name], true)
            && $policy === $root.'Policies\\'.$name.'Policy';

        if (! $discovered) {
            $this->components->warn("Register the policy in a service provider: Gate::policy(\\{$model}::class, \\{$policy}::class);");
        }
    }

    private function relative(string $path): string
    {
        return ltrim(str_replace(base_path(), '', $path), '/');
    }
}

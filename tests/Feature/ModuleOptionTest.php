<?php

declare(strict_types=1);

namespace Toshkq93\LaravelLayers\Tests\Feature;

use Illuminate\Database\Schema\Blueprint as Table;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Toshkq93\Boundaries\BoundariesServiceProvider;
use Toshkq93\Boundaries\Modules\ModuleRegistry;
use Toshkq93\LaravelLayers\Tests\TestCase;

/**
 * make:layers --module generates into a module of toshkq93/laravel-boundaries.
 */
class ModuleOptionTest extends TestCase
{
    private string $root;

    private string $modules;

    private string $factories;

    private \Closure $autoload;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), BoundariesServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // A fresh namespace per test: generated classes cannot be redeclared.
        $id = bin2hex(random_bytes(4));
        $this->root = sys_get_temp_dir().'/layers-module-'.$id;
        $this->modules = 'Modules'.$id;
        $this->factories = 'Factories'.$id;

        $this->app->setBasePath($this->root);
        config()->set('boundaries.namespace', $this->modules);
        config()->set('layers.layers.factory.namespace', 'Factories'.$id);
        config()->set('layers.layers.test.namespace', 'Tests'.$id);
        config()->set('layers.layers.test.extends', TestCase::class);

        // Application::getNamespace() reads it.
        $this->writeFile('composer.json', '{"autoload": {"psr-4": {"App\\\\": "app/"}}}');
        (new Filesystem)->ensureDirectoryExists($this->root.'/app');

        $directories = [
            $this->modules => 'modules',
            'Factories'.$id => 'database/factories',
            'Tests'.$id => 'tests/Feature',
        ];
        $this->autoload = function (string $class) use ($directories): void {
            [$namespace, $rest] = explode('\\', $class, 2) + [1 => ''];
            $file = $this->root.'/'.($directories[$namespace] ?? '-').'/'.str_replace('\\', '/', $rest).'.php';

            if (is_file($file)) {
                require $file;
            }
        };
        spl_autoload_register($this->autoload);

        Schema::create('users', fn (Table $t) => $t->id());
        Schema::create('invoices', function (Table $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('number');
            $table->timestamps();
        });

        $this->writeFile('modules/Billing/Models/Invoice.php', "<?php\nnamespace {$this->modules}\\Billing\\Models;\n\nclass Invoice extends \\Illuminate\\Database\\Eloquent\\Model\n{\n    protected \$fillable = ['user_id', 'number'];\n}\n");
        // The application's factory of a table outside the module.
        $this->writeFile('database/factories/UserFactory.php', "<?php\nnamespace Factories{$id};\n\nclass UserFactory extends \\Illuminate\\Database\\Eloquent\\Factories\\Factory\n{\n    protected \$model = \\Toshkq93\\LaravelLayers\\Tests\\Fixtures\\User::class;\n\n    public function definition(): array\n    {\n        return [];\n    }\n}\n");
        $this->app->make(ModuleRegistry::class)->flush();
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->autoload);
        (new Filesystem)->deleteDirectory($this->root);

        parent::tearDown();
    }

    private function writeFile(string $file, string $contents): void
    {
        (new Filesystem)->ensureDirectoryExists(dirname($this->root.'/'.$file));
        file_put_contents($this->root.'/'.$file, $contents);
    }

    /** @param array<string, mixed> $options */
    private function make(array $options): string
    {
        $code = Artisan::call('make:layers', $options + ['--module' => 'Billing']);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);

        return $output;
    }

    public function test_generates_a_working_api_inside_the_module(): void
    {
        $output = $this->make(['model' => ['Invoice'], '--all' => true, '--gate' => true]);

        foreach ([
            'modules/Billing/Http/Data/Invoice/StoreInvoiceData.php',
            'modules/Billing/Data/Output/InvoiceData.php',
            'modules/Billing/Http/Resources/InvoiceResource.php',
            'modules/Billing/Http/Controllers/Api/InvoiceController.php',
            'modules/Billing/Services/InvoiceService.php',
            'modules/Billing/Repositories/InvoiceRepository.php',
            'modules/Billing/Policies/InvoicePolicy.php',
            'modules/Billing/routes/api.php',
            'database/factories/Billing/InvoiceFactory.php',
            'tests/Feature/Billing/InvoiceApiTest.php',
        ] as $file) {
            $this->assertFileExists($this->root.'/'.$file);
        }

        // Only the output DTOs are in the public folder.
        $this->assertDirectoryDoesNotExist($this->root.'/modules/Billing/Data/Input');
        $this->assertSame([], (new Filesystem)->allFiles($this->root.'/app'));
        $this->assertFileDoesNotExist($this->root.'/routes/api.php');
        $this->assertStringNotContainsString('bootstrap/app.php', $output);

        // Laravel finds the policy next to the module's models by itself.
        $this->assertStringNotContainsString('Register the policy', $output);
        $model = $this->modules.'\\Billing\\Models\\Invoice';
        $this->assertInstanceOf($this->modules.'\\Billing\\Policies\\InvoicePolicy', Gate::getPolicyFor($model));

        // The related table has a factory in the application.
        $this->assertStringContainsString('UserFactory::new()', (string) file_get_contents($this->root.'/database/factories/Billing/InvoiceFactory.php'));
    }

    public function test_the_generated_api_answers_requests(): void
    {
        $this->make(['model' => ['Invoice'], '--all' => true, '--contract' => true]);
        $this->bindContract();

        Route::prefix('api')->middleware('api')->group($this->root.'/modules/Billing/routes/api.php');
        \DB::table('users')->insert(['id' => 1]);

        $this->postJson('/api/invoices', ['user_id' => 1, 'number' => 'A-1'])
            ->assertCreated()
            ->assertJsonPath('data.number', 'A-1');
        $this->getJson('/api/invoices/1')->assertOk()->assertJsonPath('data.number', 'A-1');
        $this->postJson('/api/invoices', [])->assertUnprocessable();
    }

    public function test_routes_of_the_module_may_import_a_controller_with_the_same_name(): void
    {
        $this->writeFile('modules/Billing/routes/api.php', "<?php\n\nuse App\\Http\\Controllers\\Api\\InvoiceController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('legacy-invoices', [InvoiceController::class, 'index']);\n");

        $this->make(['model' => ['Invoice'], '--all' => true]);

        // Two imports of one name are a fatal error here.
        Route::prefix('api')->middleware('api')->group($this->root.'/modules/Billing/routes/api.php');

        $uses = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uses[$route->uri()] ??= ltrim($route->getActionName(), '\\');
        }

        $this->assertSame('App\\Http\\Controllers\\Api\\InvoiceController@index', $uses['api/legacy-invoices']);
        $this->assertSame($this->modules.'\\Billing\\Http\\Controllers\\Api\\InvoiceController@index', $uses['api/invoices']);
        $this->getJson('/api/invoices')->assertOk();
    }

    public function test_an_input_namespace_set_in_the_config_is_kept(): void
    {
        config()->set('layers.layers.input.namespace', 'App\\Http\\Requests');

        $output = $this->make(['model' => ['Invoice'], '--input' => true, '--dry-run' => true]);

        $this->assertStringContainsString('modules/Billing/Http/Requests/Invoice/StoreInvoiceData.php', $output);
    }

    public function test_finds_the_factory_of_a_table_of_another_module(): void
    {
        $this->catalogWithProducts('products');

        $this->make(['model' => ['OrderLine'], '--all' => true]);

        $factory = (string) file_get_contents($this->root.'/database/factories/Billing/OrderLineFactory.php');
        $this->assertStringContainsString('\\Catalog\\ProductFactory;', $factory);
        $this->assertStringContainsString("'product_id' => ProductFactory::new()", $factory);
    }

    public function test_the_factory_of_another_module_is_found_by_the_table_of_its_model(): void
    {
        $this->catalogWithProducts('catalog_products');

        $this->make(['model' => ['OrderLine'], '--all' => true]);

        $factory = $this->factories.'\\Billing\\OrderLineFactory';
        $this->assertSame(1, $factory::new()->create()->product_id);
        $this->assertDatabaseCount('catalog_products', 1);
    }

    public function test_a_table_without_a_factory_in_any_module_is_left_to_do(): void
    {
        $this->catalogWithProducts('products', factory: false);

        $this->make(['model' => ['OrderLine'], '--factory' => true]);

        $this->assertStringContainsString(
            "'product_id' => null, // TODO: no factory for the [products] table",
            (string) file_get_contents($this->root.'/database/factories/Billing/OrderLineFactory.php'),
        );
    }

    /** Catalog\Product in $table, and Billing\OrderLine that refers to it. */
    private function catalogWithProducts(string $table, bool $factory = true): void
    {
        Schema::create($table, function (Table $t) {
            $t->id();
            $t->timestamps();
        });
        Schema::create('order_lines', function (Table $t) use ($table) {
            $t->id();
            $t->foreignId('product_id')->constrained($table);
            $t->string('title');
            $t->timestamps();
        });

        $this->writeFile('modules/Catalog/Models/Product.php', "<?php\nnamespace {$this->modules}\\Catalog\\Models;\n\nclass Product extends \\Illuminate\\Database\\Eloquent\\Model\n{\n    protected \$table = '{$table}';\n}\n");
        $this->writeFile('modules/Billing/Models/OrderLine.php', "<?php\nnamespace {$this->modules}\\Billing\\Models;\n\nclass OrderLine extends \\Illuminate\\Database\\Eloquent\\Model\n{\n    protected \$fillable = ['product_id', 'title'];\n}\n");

        if ($factory) {
            $this->writeFile('database/factories/Catalog/ProductFactory.php', "<?php\nnamespace {$this->factories}\\Catalog;\n\nclass ProductFactory extends \\Illuminate\\Database\\Eloquent\\Factories\\Factory\n{\n    protected \$model = \\{$this->modules}\\Catalog\\Models\\Product::class;\n\n    public function definition(): array\n    {\n        return [];\n    }\n}\n");
        }

        $this->app->make(ModuleRegistry::class)->flush();
    }

    public function test_all_models_takes_the_models_of_the_module(): void
    {
        $output = $this->make(['--all-models' => true, '--output' => true, '--dry-run' => true]);

        $this->assertStringContainsString('modules/Billing/Data/Output/InvoiceData.php', $output);
    }

    public function test_a_published_config_without_newer_layers_works(): void
    {
        $layers = config('layers.layers');
        unset($layers['resource'], $layers['contract']);
        config()->set('layers.layers', $layers);

        $output = $this->make(['model' => ['Invoice'], '--resource' => true, '--contract' => true, '--dry-run' => true]);

        $this->assertStringContainsString('modules/Billing/Http/Resources/InvoiceResource.php', $output);
        $this->assertStringContainsString('modules/Billing/Repositories/Contracts/InvoiceRepositoryInterface.php', $output);
    }

    public function test_unknown_modules_and_models_are_errors(): void
    {
        $this->artisan('make:layers', ['model' => ['Invoice'], '--module' => 'Nope', '--all' => true])
            ->expectsOutputToContain('Module [Nope] not found')
            ->assertFailed();

        $this->artisan('make:layers', ['model' => ['Nope'], '--module' => 'Billing', '--all' => true])
            ->expectsOutputToContain('Model [Nope] not found in the Billing module')
            ->assertFailed();
    }

    /** Laravel 11 has no #[Bind]: the binding is in the module's RepositoryServiceProvider. */
    private function bindContract(): void
    {
        if (! class_exists(\Illuminate\Container\Attributes\Bind::class)) {
            $this->app->register($this->modules.'\\Billing\\Providers\\RepositoryServiceProvider');
        }
    }
}

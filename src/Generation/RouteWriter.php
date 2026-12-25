<?php

declare(strict_types=1);

namespace Toshkq93\LaravelLayers\Generation;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * Adds the model's routes to routes/api.php inside a marked block:
 *
 *     // layers:Post:start
 *     Route::apiResource('posts', PostController::class)
 *         ->middleware(PostMiddleware::class);
 *     // layers:Post:end
 *
 * With a route group configured, the blocks live inside one shared group:
 *
 *     // layers:start
 *     Route::prefix('v1')->middleware(['auth:sanctum'])->group(function () {
 *         // layers:Post:start ... // layers:Post:end
 *     });
 *     // layers:end
 *
 * The model block is skipped when present, or replaced with $force.
 *
 * Classes are imported, unless the file already uses the short name for
 * another class: then the block has the fully qualified name.
 */
final class RouteWriter
{
    public const CREATED = 'created';
    public const SKIPPED = 'skipped';
    public const REPLACED = 'replaced';

    private const INDENT = '    ';
    private const FACADE = 'Illuminate\\Support\\Facades\\Route';

    public function __construct(
        private readonly Filesystem $files,
    ) {}

    /**
     * @param  array<string, string>  $names  FQCN => name to write in the block, the short name by default
     */
    public function block(Blueprint $blueprint, array $names = []): string
    {
        $name = fn (string $class): string => $names[$class] ?? class_basename($class);
        $naming = $blueprint->naming;
        $model = $blueprint->model->name();
        $uri = $blueprint->model->plural();
        $parameter = $blueprint->routeParameter();

        $calls = [];

        if (count($blueprint->actions) < count(Action::cases())) {
            $calls[] = 'only(['.implode(', ', array_map(fn (Action $a) => "'{$a->value}'", $blueprint->actions)).'])';
        }

        // apiResource names the parameter after the singular URI with "_": blog-posts -> {blog_post}.
        if (str_replace('-', '_', Str::singular($uri)) !== $parameter) {
            $calls[] = "parameters(['{$uri}' => '{$parameter}'])";
        }

        if ($blueprint->has(Layer::Middleware)) {
            $calls[] = 'middleware('.$name($naming->fqcn(Layer::Middleware)).'::class)';
        }

        $route = $name(self::FACADE)."::apiResource('{$uri}', ".$name($naming->fqcn(Layer::Controller)).'::class)'
            .implode('', array_map(fn (string $call) => "\n".self::INDENT."->{$call}", $calls)).';';

        return "// layers:{$model}:start\n{$route}\n// layers:{$model}:end";
    }

    /**
     * @return array{status: string, path: string}
     */
    public function write(Blueprint $blueprint, string $path, bool $force = false): array
    {
        $contents = $this->files->exists($path)
            ? $this->files->get($path)
            : "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n";

        $model = preg_quote($blueprint->model->name(), '/');
        $pattern = "/^([ \\t]*)\/\/ layers:{$model}:start.*?\/\/ layers:{$model}:end/ms";
        [$names, $imports] = $this->resolveNames($contents, array_filter([
            self::FACADE,
            $blueprint->naming->fqcn(Layer::Controller),
            $blueprint->has(Layer::Middleware) ? $blueprint->naming->fqcn(Layer::Middleware) : null,
        ]));
        $block = $this->block($blueprint, $names);
        $group = $blueprint->routeGroup;

        if (preg_match($pattern, $contents)) {
            if (! $force) {
                return ['status' => self::SKIPPED, 'path' => $path];
            }

            // Keep the block where it is (inside or outside the group) and its indentation.
            $contents = preg_replace_callback($pattern, fn (array $m) => $this->indent($block, $m[1]), $contents, 1);
            $status = self::REPLACED;
        } elseif ($group->isEmpty()) {
            $contents = rtrim($contents)."\n\n".$block."\n";
            $status = self::CREATED;
        } elseif (preg_match('/\n\}\);\n\/\/ layers:end/', $contents, $m, PREG_OFFSET_CAPTURE)) {
            $offset = $m[0][1];
            $contents = substr($contents, 0, $offset)."\n\n".$this->indent($block, self::INDENT).substr($contents, $offset);
            $status = self::CREATED;
        } else {
            $contents = rtrim($contents)."\n\n// layers:start\n".$group->opening($names[self::FACADE])."\n"
                .$this->indent($block, self::INDENT)."\n});\n// layers:end\n";
            $status = self::CREATED;
        }

        $contents = $this->addImports($contents, $imports);

        $this->files->ensureDirectoryExists(dirname($path));
        $this->files->put($path, $contents);

        return ['status' => $status, 'path' => $path];
    }

    private function indent(string $text, string $indent): string
    {
        return implode("\n", array_map(fn (string $line) => $line === '' ? '' : $indent.$line, explode("\n", $text)));
    }

    /**
     * How the block refers to each class: by the name the file already
     * imports it under, by its short name when that is free, or else by the
     * fully qualified name.
     *
     * @param  list<string>  $classes
     * @return array{array<string, string>, list<string>} FQCN => name, and the classes to import
     */
    private function resolveNames(string $contents, array $classes): array
    {
        $imported = $this->importedClasses($contents);
        // Class names are case-insensitive.
        $taken = array_change_key_case($imported);
        $names = [];
        $missing = [];

        foreach ($classes as $class) {
            $alias = array_search(strtolower($class), array_map(strtolower(...), $imported), true);
            $short = class_basename($class);

            if ($alias !== false) {
                $names[$class] = $alias;
            } elseif (isset($taken[strtolower($short)])) {
                $names[$class] = '\\'.$class;
            } else {
                $names[$class] = $short;
                $taken[strtolower($short)] = $class;
                $missing[] = $class;
            }
        }

        return [$names, $missing];
    }

    /**
     * Classes imported by the file, with aliases, comma lists and groups:
     * `use A\{B, C as D};`.
     *
     * @return array<string, string> name in the file => FQCN
     */
    private function importedClasses(string $contents): array
    {
        $statements = [];
        $current = null;

        foreach (\PhpToken::tokenize($contents) as $token) {
            if ($token->is(T_USE)) {
                $current = '';
            } elseif ($current === null) {
                continue;
            } elseif ($token->is(';')) {
                $statements[] = trim($current);
                $current = null;
            } elseif ($token->is('(')) {
                // function () use ($x)
                $current = null;
            } elseif (! $token->is([T_COMMENT, T_DOC_COMMENT])) {
                $current .= $token->is(T_WHITESPACE) ? ' ' : $token->text;
            }
        }

        $classes = [];

        foreach ($statements as $statement) {
            [$prefix, $list] = preg_match('/^(.*)\{(.*)\}$/', $statement, $m) ? [trim($m[1]), $m[2]] : ['', $statement];

            foreach (explode(',', $list) as $item) {
                // Functions and constants have names of their own.
                if (trim($item) === '' || preg_match('/^(function|const)\s/i', $prefix === '' ? $list : $prefix) || preg_match('/^\s*(function|const)\s/i', $item)) {
                    continue;
                }

                $parts = preg_split('/\s+as\s+/i', trim($item)) ?: [];
                $class = ltrim($prefix.$parts[0], '\\');
                $classes[$parts[1] ?? class_basename($class)] = $class;
            }
        }

        return $classes;
    }

    /**
     * @param  list<string>  $classes
     */
    private function addImports(string $contents, array $classes): string
    {
        if ($classes === []) {
            return $contents;
        }

        $lines = implode("\n", array_map(fn (string $class) => "use {$class};", $classes));

        // After the last top-level use statement, or right after <?php.
        if (preg_match_all('/^use [^;]+;$/m', $contents, $matches, PREG_OFFSET_CAPTURE)) {
            $last = end($matches[0]);
            $offset = $last[1] + strlen($last[0]);

            return substr($contents, 0, $offset)."\n".$lines.substr($contents, $offset);
        }

        return preg_replace('/^<\?php\s*/', "<?php\n\n{$lines}\n\n", $contents, 1);
    }

    /**
     * Laravel 11+ skeletons do not load routes/api.php until it is registered
     * in bootstrap/app.php. Adds `api:` next to `web:` when possible.
     *
     * @return bool|null true = registered now, false = could not register, null = already registered
     */
    public function ensureRegistered(string $bootstrapPath, string $routesPath, string $basePath): ?bool
    {
        if (! $this->files->exists($bootstrapPath)) {
            return false;
        }

        $contents = $this->files->get($bootstrapPath);
        $relative = ltrim(substr($routesPath, strlen(rtrim($basePath, '/'))), '/');

        if (str_contains($contents, basename($routesPath)) && preg_match('/\bapi\s*:/', $contents)) {
            return null;
        }

        $pattern = "/^([ \\t]*)web:[ \\t]*__DIR__[ \\t]*\\.[ \\t]*'[^']+',[ \\t]*$/m";

        if (! preg_match($pattern, $contents, $m)) {
            return false;
        }

        $line = "{$m[1]}api: __DIR__.'/../{$relative}',";
        $contents = preg_replace($pattern, '$0'."\n".str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $contents, 1);
        $this->files->put($bootstrapPath, $contents);

        return true;
    }
}

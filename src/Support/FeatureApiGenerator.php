<?php

namespace Arbp\LaravelApiGenerator\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class FeatureApiGenerator
{
    private const STUB_DIRECTORY = __DIR__ . '/../../stubs/fitur-api/';

    public function ensureApiResponseTrait(): void
    {
        $path = app_path('Traits/ApiResponse.php');

        if (File::exists($path)) {
            return;
        }

        File::ensureDirectoryExists(dirname($path));

        if (! File::copy(self::STUB_DIRECTORY.'api-response.stub', $path)) {
            throw new RuntimeException('Stub ApiResponse tidak dapat disalin ke aplikasi Laravel.');
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array{created: array<int, string>, updated: array<int, string>, endpoints: array<int, array{method: string, uri: string, controller: string, middleware: string}>}
     */
    public function generate(array $definition): array
    {
        $this->ensureApiResponseTrait();

        return ($definition['mode'] ?? 'crud') === 'manual'
            ? $this->generateManual($definition)
            : $this->generateCrud($definition);
    }

    /**
     * @return array<string, array{model_only: bool, has_routes: bool, has_model: bool, table_name: ?string}>
     */
    public function availableFeatures(): array
    {
        $directory = app_path('Models');
        $features = [];

        if (! File::isDirectory($directory)) {
            return $features;
        }

        foreach (File::files($directory) as $file) {
            $filename = $file->getFilenameWithoutExtension();

            if (! Str::endsWith($filename, 'M')) {
                continue;
            }

            $feature = substr($filename, 0, -1);
            $table = Str::snake(Str::pluralStudly($feature));
            $routePath = base_path('routes/api.php');
            $hasRoutes = File::exists($routePath)
                && str_contains(File::get($routePath), $this->routeMarker($feature));

            try {
                $hasTable = Schema::hasTable($table);
            } catch (\Throwable) {
                $hasTable = false;
            }

            $features[$feature] = [
                'model_only' => ! $hasRoutes && ! File::exists(app_path('Http/Controllers/Api/'.$feature.'C.php')),
                'has_routes' => $hasRoutes,
                'has_model' => true,
                'table_name' => $hasTable ? $table : null,
            ];
        }

        ksort($features);

        return $features;
    }

    /**
     * @return array{deleted: array<int, string>, updated: array<int, string>, dropped_tables: array<int, string>, remaining_model: bool}
     */
    public function deleteFeature(string $feature, bool $deleteModel, bool $deleteTable): array
    {
        $feature = Str::studly($feature);
        $table = Str::snake(Str::pluralStudly($feature));
        $deleted = [];
        $updated = [];
        $droppedTables = [];
        $files = [
            app_path('Http/Controllers/Api/'.$feature.'C.php'),
            app_path('Http/Requests/'.$feature.'Request.php'),
            app_path('Http/Resources/'.$feature.'Resource.php'),
        ];

        if ($deleteModel) {
            $files[] = app_path('Models/'.$feature.'M.php');
        }

        foreach ($files as $path) {
            if (File::exists($path)) {
                File::delete($path);
                $deleted[] = $this->relativePath($path);
            }
        }

        $routePath = base_path('routes/api.php');

        if (File::exists($routePath)) {
            $contents = File::get($routePath);
            $pattern = '/\s*\/\/ BEGIN ARBP API FEATURE: '.preg_quote($feature, '/').'.*?\/\/ END ARBP API FEATURE: '.preg_quote($feature, '/').'/s';
            $updatedContents = preg_replace($pattern, '', $contents) ?? $contents;

            if ($updatedContents !== $contents) {
                File::put($routePath, trim($updatedContents).PHP_EOL);
                $updated[] = 'routes/api.php';
            }
        }

        if ($deleteTable) {
            try {
                if (Schema::hasTable($table)) {
                    Schema::dropIfExists($table);
                    $droppedTables[] = $table;
                }
            } catch (\Throwable $exception) {
                throw new RuntimeException('Tabel tidak dapat dihapus: '.$exception->getMessage(), previous: $exception);
            }
        }

        $migrationPattern = database_path('migrations/*_create_'.$table.'_table.php');

        foreach (glob($migrationPattern) ?: [] as $migration) {
            File::delete($migration);
            $deleted[] = $this->relativePath($migration);
        }

        return [
            'deleted' => $deleted,
            'updated' => $updated,
            'dropped_tables' => $droppedTables,
            'remaining_model' => ! $deleteModel && File::exists(app_path('Models/'.$feature.'M.php')),
        ];
    }

    /** @param array<string, mixed> $definition */
    private function generateCrud(array $definition): array
    {
        $feature = Str::studly((string) $definition['name']);
        $this->ensureFeatureRoutesAvailable($feature);
        $table = Str::snake(Str::pluralStudly($feature));
        $isLogin = (bool) ($definition['is_login'] ?? false);
        $existingUserLogin = $isLogin && ($definition['login_model'] ?? null) === 'existing_user';
        $model = $existingUserLogin ? 'User' : $feature.'M';
        $controller = $feature.'C';
        $request = $feature.'Request';
        $resource = $feature.'Resource';
        $created = [];
        $updated = [];
        $endpoints = [];
        $fields = $definition['fields'] ?? [];

        if (! $existingUserLogin) {
            $this->writeNew(app_path('Models/'.$model.'.php'), $this->render('model.stub', [
                'imports' => 'use Illuminate\\Database\\Eloquent\\Model;'.($isLogin ? "\nuse Laravel\\Sanctum\\HasApiTokens;" : ''),
                'model' => $model,
                'base_class' => 'Model',
                'traits' => $isLogin ? "    use HasApiTokens;\n" : '',
                'table' => $table,
                'primary_key' => ($definition['primary_key'] ?? 'id') === 'id'
                    ? ''
                    : "    protected \$primaryKey = '{$definition['primary_key']}';\n",
                'fillable' => var_export(array_column($fields, 'name'), true),
                'casts' => var_export($this->casts($fields), true),
            ]), $created);

            $this->writeNew(database_path('migrations/'.date('Y_m_d_His').'_create_'.$table.'_table.php'), $this->render('migration.stub', [
                'table' => $table,
                'primary_key_column' => $this->migrationPrimaryKey((string) ($definition['primary_key'] ?? 'id')),
                'columns' => $this->migrationColumns($fields),
            ]), $created);
        } elseif ($isLogin) {
            $modelPath = app_path('Models/'.$model.'.php');

            if (! File::exists($modelPath)) {
                throw new RuntimeException('Model App\\Models\\User tidak ditemukan; buat atau pulihkan model tersebut sebelum membuat fitur login.');
            }

            $injector = new ControllerMethodInjector;
            $contents = File::get($modelPath);
            $updatedContents = $injector->injectImportedTrait($contents, 'Laravel\\Sanctum\\HasApiTokens');

            if ($contents !== $updatedContents) {
                File::put($modelPath, $updatedContents);
                $updated[] = $this->relativePath($modelPath);
            }
        }

        $this->writeNew(app_path('Http/Requests/'.$request.'.php'), $this->render('request.stub', [
            'request' => $request,
            'rules' => $this->requestRules($fields, $definition['required_columns'] ?? [], $isLogin),
        ]), $created);

        $registerRequest = null;

        if ($isLogin && ($definition['include_register'] ?? false)) {
            $registerRequest = $feature.'RegisterRequest';
            $registerFields = $existingUserLogin
                ? [
                    ['name' => 'name', 'type' => 'string'],
                    ['name' => 'email', 'type' => 'string'],
                    ['name' => 'password', 'type' => 'string'],
                ]
                : $fields;
            $registerRequired = $existingUserLogin
                ? ['name', 'email', 'password']
                : array_values(array_unique(array_merge($definition['required_columns'] ?? [], ['email', 'password'])));
            $registerTable = $existingUserLogin ? (new \App\Models\User)->getTable() : $table;

            $this->writeNew(app_path('Http/Requests/'.$registerRequest.'.php'), $this->render('request.stub', [
                'request' => $registerRequest,
                'rules' => $this->requestRules($registerFields, $registerRequired, false, true, $registerTable),
            ]), $created);
        }

        $resourceFields = $existingUserLogin
            ? ['id', 'name', 'email']
            : array_merge(
                [$definition['primary_key'] ?? 'id'],
                array_values(array_filter(array_column($fields, 'name'), fn (string $field): bool => ! in_array($field, ['password', 'password_confirmation'], true))),
            );
        $this->writeNew(app_path('Http/Resources/'.$resource.'.php'), $this->render('resource.stub', [
            'resource' => $resource,
            'fields' => $this->resourceFields($resourceFields),
        ]), $created);

        $controllerPath = null;
        $controllerClass = '\\App\\Http\\Controllers\\Api\\'.$controller;

        if (($definition['controller_choice'] ?? 'new') === 'existing') {
            $controllerPath = base_path((string) ($definition['existing_controller']['path'] ?? ''));
            if (! File::exists($controllerPath)) {
                throw new RuntimeException('Controller yang dipilih tidak ditemukan.');
            }
            $injector = new ControllerMethodInjector;
            $contents = File::get($controllerPath);
            $className = $injector->className($contents);

            if ($className === null) {
                throw new RuntimeException('Class controller yang dipilih tidak dapat dibaca.');
            }

            $controllerClass = '\\'.$className;
            $methods = $isLogin
                ? $this->loginMethod($model, $request, $resource)
                : $this->crudMethods($model, $request, $resource, $definition, $feature);

            if ($registerRequest !== null) {
                $methods .= "\n\n".$this->registerMethod($model, $registerRequest, $resource);
            }

            $contents = $injector->injectTrait($contents, '\\App\\Traits\\ApiResponse');
            $contents = $injector->injectMethods($contents, $methods);
            File::put($controllerPath, $contents);
            $updated[] = $this->relativePath($controllerPath);
        } else {
            $namespace = 'App\\Http\\Controllers\\Api';
            $template = $isLogin ? 'login-controller.stub' : 'controller.stub';
            $methods = $isLogin
                ? ''
                : $this->crudMethods($model, $request, $resource, $definition, $feature);
            $controllerContents = $this->render($template, [
                'namespace' => $namespace,
                'request' => $request,
                'resource' => $resource,
                'model' => $model,
                'controller' => $controller,
                'methods' => $methods,
                'register_request_import' => $registerRequest === null
                    ? ''
                    : 'use App\\Http\\Requests\\'.$registerRequest.';',
                'register_method' => $registerRequest === null
                    ? ''
                    : $this->registerMethod($model, $registerRequest, $resource),
            ]);
            $this->writeNew(app_path('Http/Controllers/Api/'.$controller.'.php'), $controllerContents, $created);
        }

        if ($isLogin) {
            $endpoints[] = ['method' => 'POST', 'uri' => '/api/login', 'controller' => $controllerClass.'@login', 'middleware' => 'public'];
            $route = $this->render('route-login.stub', [
                'route_facade' => 'Route',
                'controller' => $controllerClass,
                'method' => 'login',
            ]);

            if ($registerRequest !== null) {
                $registerRoute = $this->render('route-register.stub', [
                    'route_facade' => 'Route',
                    'controller' => $controllerClass,
                    'method' => 'register',
                ]);
                $route = str_replace('{{ register_route }}', $registerRoute, $route);
                $endpoints[] = ['method' => 'POST', 'uri' => '/api/register', 'controller' => $controllerClass.'@register', 'middleware' => 'public'];
            } else {
                $route = str_replace('{{ register_route }}', '', $route);
            }

            $this->appendRoutes($feature, $route, $created, $updated);
        } else {
            $routeName = Str::kebab(Str::pluralStudly($feature));
            $itemRoute = $routeName.'/{id}';
            $routeStub = ($definition['controller_choice'] ?? 'new') === 'existing'
                ? 'route-existing-resource.stub'
                : 'route-resource.stub';
            $route = $this->render($routeStub, [
                'route_facade' => 'Route',
                'route' => $routeName,
                'item_route' => $itemRoute,
                'controller' => $controllerClass,
                'index' => 'index',
                'store' => 'store',
                'show' => 'show',
                'update' => 'update',
                'destroy' => 'destroy',
            ]);
            $this->appendRoutes($feature, $route, $created, $updated);

            foreach ([
                ['GET', $routeName, 'index'],
                ['POST', $routeName, 'store'],
                ['GET', $itemRoute, 'show'],
                ['PUT', $itemRoute, 'update'],
                ['PATCH', $itemRoute, 'update'],
                ['DELETE', $itemRoute, 'destroy'],
            ] as [$method, $uri, $action]) {
                $endpoints[] = ['method' => $method, 'uri' => '/api/'.$uri, 'controller' => $controllerClass.'@'.$action, 'middleware' => 'auth:sanctum'];
            }
        }

        return compact('created', 'updated', 'endpoints');
    }

    /** @param array<string, mixed> $definition */
    private function generateManual(array $definition): array
    {
        $feature = Str::studly((string) $definition['name']);
        $this->ensureFeatureRoutesAvailable($feature);
        $controller = $feature.'C';
        $controllerClass = '\\App\\Http\\Controllers\\Api\\'.$controller;
        $created = [];
        $updated = [];
        $uri = trim((string) $definition['uri'], '/');
        $uri = preg_replace('/^api\//', '', $uri) ?? $uri;
        $behavior = $definition['manual_behavior'] ?? [];
        $method = (string) $definition['manual_method'];
        preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $uri, $matches);
        $routeParameters = $matches[1];
        $routeArguments = array_map(fn (string $parameter): string => 'string $'.$parameter, $routeParameters);
        $body = $this->manualMethodBody($behavior, $routeParameters);
        $signature = '\\Illuminate\\Http\\Request $request'.($routeArguments === [] ? '' : ', '.implode(', ', $routeArguments));
        $methodContents = $this->render('manual-method.stub', [
            'method' => $method,
            'signature' => $signature,
            'body' => $body,
        ]);

        if (($definition['controller_choice'] ?? 'new') === 'existing') {
            $controllerPath = base_path((string) ($definition['existing_controller']['path'] ?? ''));
            if (! File::exists($controllerPath)) {
                throw new RuntimeException('Controller yang dipilih tidak ditemukan.');
            }
            $injector = new ControllerMethodInjector;
            $controllerContents = $injector->injectTrait(File::get($controllerPath), '\\App\\Traits\\ApiResponse');
            $controllerContents = $injector->injectMethods($controllerContents, $methodContents);
            File::put($controllerPath, $controllerContents);
            $updated[] = $this->relativePath($controllerPath);
            $className = $injector->className($controllerContents);

            if ($className === null) {
                throw new RuntimeException('Class controller yang dipilih tidak dapat dibaca.');
            }

            $controllerClass = '\\'.$className;
        } else {
            $controllerContents = $this->render('manual-controller.stub', [
                'namespace' => 'App\\Http\\Controllers\\Api',
                'controller' => $controller,
                'methods' => $methodContents,
            ]);
            $this->writeNew(app_path('Http/Controllers/Api/'.$controller.'.php'), $controllerContents, $created);
        }

        $httpMethod = strtolower((string) $definition['http_method']);
        $route = $this->render('route-manual.stub', [
            'route_facade' => 'Route',
            'http_method' => $httpMethod,
            'uri' => $uri,
            'controller' => $controllerClass,
            'method' => $method,
        ]);
        $this->appendRoutes($feature, $route, $created, $updated);
        $endpoints = [[
            'method' => strtoupper($httpMethod),
            'uri' => '/api/'.$uri,
            'controller' => $controllerClass.'@'.$method,
            'middleware' => 'auth:sanctum',
        ]];

        return compact('created', 'updated', 'endpoints');
    }

    /** @param array<string, mixed> $definition */
    private function crudMethods(string $model, string $request, string $resource, array $definition, string $feature): string
    {
        $modelClass = '\\App\\Models\\'.$model;
        $requestClass = '\\App\\Http\\Requests\\'.$request;
        $resourceClass = '\\App\\Http\\Resources\\'.$resource;
        $methods = [];
        $methods[] = "    public function index(): \\Illuminate\\Http\\JsonResponse\n    {\n        return \$this->successResponse('Data {$feature} berhasil diambil.', {$resourceClass}::collection({$modelClass}::query()->paginate()));\n    }";
        $methods[] = "    public function store({$requestClass} \$request): \\Illuminate\\Http\\JsonResponse\n    {\n        \$data = \$request->validated();\n".$this->hashStatements($definition['hash_columns'] ?? [], 'data')."        \$item = {$modelClass}::query()->create(\$data);\n\n        return \$this->successResponse('Data {$feature} berhasil dibuat.', new {$resourceClass}(\$item), 201);\n    }";
        $methods[] = "    public function show(string \$id): \\Illuminate\\Http\\JsonResponse\n    {\n        \$item = {$modelClass}::query()->findOrFail(\$id);\n\n        return \$this->successResponse('Data {$feature} berhasil diambil.', new {$resourceClass}(\$item));\n    }";
        $methods[] = "    public function update({$requestClass} \$request, string \$id): \\Illuminate\\Http\\JsonResponse\n    {\n        \$item = {$modelClass}::query()->findOrFail(\$id);\n        \$data = \$request->validated();\n".$this->hashStatements($definition['hash_columns'] ?? [], 'data')."        \$item->update(\$data);\n\n        return \$this->successResponse('Data {$feature} berhasil diperbarui.', new {$resourceClass}(\$item->refresh()));\n    }";
        $methods[] = "    public function destroy(string \$id): \\Illuminate\\Http\\JsonResponse\n    {\n        {$modelClass}::query()->findOrFail(\$id)->delete();\n\n        return \$this->successResponse('Data {$feature} berhasil dihapus.');\n    }";

        return implode("\n\n", $methods);
    }

    private function loginMethod(string $model, string $request, string $resource): string
    {
        $modelClass = '\\App\\Models\\'.$model;
        $requestClass = '\\App\\Http\\Requests\\'.$request;
        $resourceClass = '\\App\\Http\\Resources\\'.$resource;

        return "    public function login({$requestClass} \$request): \\Illuminate\\Http\\JsonResponse\n    {\n        \$credentials = \$request->validated();\n        \$user = {$modelClass}::query()->where('email', \$credentials['email'])->first();\n\n        if (! \$user || ! \\Illuminate\\Support\\Facades\\Hash::check(\$credentials['password'], \$user->password)) {\n            return \$this->errorResponse('Email atau password tidak valid.', [], 401);\n        }\n\n        return \$this->successResponse('Login berhasil.', [\n            'token' => \$user->createToken('api-token')->plainTextToken,\n            'user' => new {$resourceClass}(\$user),\n        ]);\n    }";
    }

    private function registerMethod(string $model, string $request, string $resource): string
    {
        return $this->render('register-method.stub', [
            'method' => 'register',
            'request_class' => '\\App\\Http\\Requests\\'.$request,
            'model_class' => '\\App\\Models\\'.$model,
            'resource_class' => '\\App\\Http\\Resources\\'.$resource,
        ]);
    }

    /** @param array<string, mixed> $behavior */
    private function manualMethodBody(array $behavior, array $routeParameters): string
    {
        $operation = $behavior['operation'] ?? 'action';
        $modelClass = isset($behavior['model_class']) ? '\\'.ltrim((string) $behavior['model_class'], '\\') : null;
        $columns = $behavior['columns'] ?? [];
        $filterColumns = $behavior['filter_columns'] ?? [];
        $validation = '';

        if (isset($behavior['validation_rules']) && $behavior['validation_rules'] !== []) {
            $validatedVariable = in_array($operation, ['list', 'detail'], true) ? 'filters' : 'validated';
            $validation = '        $'.$validatedVariable.' = $request->validate('.var_export($behavior['validation_rules'], true).");\n\n";
        } elseif (($behavior['validate'] ?? false) && $columns !== []) {
            $rules = array_fill_keys($columns, ['required']);
            $validation = '        $validated = $request->validate('.var_export($rules, true).");\n\n";
        }

        $targetParameter = $routeParameters === [] ? '$id' : '$'.end($routeParameters);
        $selection = var_export($columns, true);
        $filterQuery = $filterColumns === [] ? '' : '->where($filters)';

        return match ($operation) {
            'list' => $validation."        $items = {$modelClass}::query(){$filterQuery}->get({$selection});\n\n        return \$this->successResponse('Data berhasil diambil.', \$items);",
            'detail' => $validation."        \$item = {$modelClass}::query(){$filterQuery}->findOrFail({$targetParameter}, {$selection});\n\n        return \$this->successResponse('Data berhasil diambil.', \$item);",
            'create' => $validation."        \$item = {$modelClass}::query()->create(\$validated);\n\n        return \$this->successResponse('Data berhasil dibuat.', \$item, 201);",
            'update' => $validation."        \$item = {$modelClass}::query()->findOrFail({$targetParameter});\n        \$item->update(\$validated);\n\n        return \$this->successResponse('Data berhasil diperbarui.', \$item->refresh());",
            'delete' => "        {$modelClass}::query()->findOrFail({$targetParameter})->delete();\n\n        return \$this->successResponse('Data berhasil dihapus.');",
            default => $validation."        return \$this->successResponse('Aksi berhasil diproses.');",
        };
    }

    private function hashStatements(array $columns, string $variable): string
    {
        $statements = '';
        foreach ($columns as $column) {
            $statements .= "        if (isset(\${$variable}['{$column}'])) {\n            \${$variable}['{$column}'] = \\Illuminate\\Support\\Facades\\Hash::make(\${$variable}['{$column}']);\n        }\n";
        }

        return $statements;
    }

    private function render(string $stub, array $values): string
    {
        $path = self::STUB_DIRECTORY.$stub;

        if (! File::exists($path)) {
            throw new RuntimeException("Template package tidak ditemukan: {$stub}");
        }

        $replacements = [];
        foreach ($values as $key => $value) {
            $replacements['{{ '.$key.' }}'] = (string) $value;
        }

        return strtr(File::get($path), $replacements);
    }

    private function writeNew(string $path, string $contents, array &$created): void
    {
        if (File::exists($path)) {
            throw new RuntimeException('File tujuan sudah ada dan tidak akan ditimpa: '.$this->relativePath($path));
        }

        File::ensureDirectoryExists(dirname($path));
        File::put($path, $contents);
        $created[] = $this->relativePath($path);
    }

    private function appendRoutes(string $feature, string $routes, array &$created, array &$updated): void
    {
        $path = base_path('routes/api.php');
        $fileExists = File::exists($path);
        File::ensureDirectoryExists(dirname($path));
        $contents = File::exists($path) ? rtrim(File::get($path)) : "<?php\n\n";
        $marker = $this->routeMarker($feature);

        if (str_contains($contents, $marker)) {
            throw new RuntimeException("Route untuk fitur {$feature} sudah tersedia.");
        }

        $contents = $this->ensureRouteImport($contents, $routes);
        $block = "\n\n// BEGIN ARBP API FEATURE: {$feature}\n".rtrim($routes)."\n// END ARBP API FEATURE: {$feature}";
        File::put($path, $contents.$block.PHP_EOL);
        if ($fileExists) {
            $updated[] = 'routes/api.php';
        } else {
            $created[] = 'routes/api.php';
        }
    }

    private function ensureFeatureRoutesAvailable(string $feature): void
    {
        $path = base_path('routes/api.php');

        if (File::exists($path) && str_contains(File::get($path), $this->routeMarker($feature))) {
            throw new RuntimeException("Route untuk fitur {$feature} sudah tersedia.");
        }
    }

    private function ensureRouteImport(string $contents, string &$routes): string
    {
        $contents = preg_replace('/\?>\s*$/', '', $contents) ?? $contents;
        $alias = 'Route';

        if (preg_match('/^\s*use\s+Illuminate\\\\Support\\\\Facades\\\\Route(?:\s+as\s+([A-Za-z_][A-Za-z0-9_]*))?\s*;/mi', $contents, $matches)) {
            $alias = $matches[1] ?? 'Route';
        } else {
            preg_match_all('/^\s*use\s+([^;]+);/mi', $contents, $imports);
            $usedAliases = [];

            foreach ($imports[1] as $import) {
                $import = trim($import);
                $shortName = preg_match('/\bas\s+([A-Za-z_][A-Za-z0-9_]*)$/i', $import, $aliasMatch)
                    ? $aliasMatch[1]
                    : substr($import, strrpos($import, '\\') === false ? 0 : strrpos($import, '\\') + 1);
                $usedAliases[] = strtolower($shortName);

                if (strcasecmp($shortName, 'Route') === 0) {
                    $alias = 'ArbpApiRoute';
                }
            }

            $aliasIndex = 1;

            while (in_array(strtolower($alias), $usedAliases, true)) {
                $alias = 'ArbpApiRoute'.$aliasIndex++;
            }

            $import = 'use Illuminate\\Support\\Facades\\Route'.($alias === 'Route' ? '' : ' as '.$alias).';';
            $contents = $this->insertRouteImport($contents, $import);
        }

        $routes = preg_replace('/\bRoute::/', $alias.'::', $routes) ?? $routes;

        return $contents;
    }

    private function insertRouteImport(string $contents, string $import): string
    {
        if (! preg_match('/^\s*<\?php\b/', $contents)) {
            return "<?php\n\n{$import}\n\n".$contents;
        }

        $headerPattern = '/\A(<\?php\s*(?:declare\s*\([^;]+\)\s*;\s*)?(?:namespace\s+[^;{]+;\s*)?(?:use\s+[^;]+;\s*)*)/s';

        if (preg_match($headerPattern, $contents, $matches)) {
            $offset = strlen($matches[1]);

            return substr($contents, 0, $offset).$import."\n".substr($contents, $offset);
        }

        $openTagEnd = strpos($contents, "\n");
        $offset = $openTagEnd === false ? strlen($contents) : $openTagEnd + 1;

        return substr($contents, 0, $offset)."\n{$import}\n".substr($contents, $offset);
    }

    private function routeMarker(string $feature): string
    {
        return '// BEGIN ARBP API FEATURE: '.$feature;
    }

    private function relativePath(string $path): string
    {
        return str_replace(base_path().DIRECTORY_SEPARATOR, '', $path);
    }

    private function migrationPrimaryKey(string $primaryKey): string
    {
        return $primaryKey === 'id'
            ? '$table->id();'
            : "\$table->string('{$primaryKey}')->primary();";
    }

    private function migrationColumns(array $fields): string
    {
        $lines = [];
        foreach ($fields as $field) {
            $name = $field['name'];
            $type = $field['type'];
            $lines[] = match ($type) {
                'text' => "            \$table->text('{$name}');",
                'integer' => "            \$table->integer('{$name}');",
                'bigInteger' => "            \$table->bigInteger('{$name}');",
                'boolean' => "            \$table->boolean('{$name}');",
                'date' => "            \$table->date('{$name}');",
                'dateTime' => "            \$table->dateTime('{$name}');",
                'decimal' => "            \$table->decimal('{$name}', 10, 2);",
                'enum' => "            \$table->enum('{$name}', ".var_export($field['enum_values'] ?? [], true).');',
                default => "            \$table->string('{$name}');",
            };
        }

        return implode("\n", $lines);
    }

    private function casts(array $fields): array
    {
        $casts = [];
        foreach ($fields as $field) {
            $cast = match ($field['type']) {
                'integer', 'bigInteger' => 'integer',
                'boolean' => 'boolean',
                'decimal' => 'decimal:2',
                'date' => 'date',
                'dateTime' => 'datetime',
                default => null,
            };
            if ($cast !== null) {
                $casts[$field['name']] = $cast;
            }
        }

        return $casts;
    }

    private function requestRules(array $fields, array $required, bool $isLogin, bool $forRegistration = false, string $table = ''): string
    {
        $rules = [];
        foreach ($fields as $field) {
            $name = $field['name'];
            $rules[$name] = [in_array($name, $required, true) || ($isLogin && in_array($name, ['email', 'password'], true)) ? 'required' : 'sometimes'];
            $rules[$name][] = match ($field['type']) {
                'integer', 'bigInteger' => 'integer',
                'boolean' => 'boolean',
                'decimal' => 'numeric',
                'date', 'dateTime' => 'date',
                'enum' => 'in:'.implode(',', $field['enum_values'] ?? []),
                default => 'string',
            };
            if ($name === 'email') {
                $rules[$name][] = 'email';

                if ($forRegistration) {
                    $rules[$name][] = 'unique:'.$table.',email';
                }
            }
            if ($forRegistration && $name === 'password') {
                $rules[$name][] = 'min:8';
                $rules[$name][] = 'confirmed';
            }
        }
        if ($isLogin && $fields === []) {
            $rules = ['email' => ['required', 'email'], 'password' => ['required', 'string']];
        }

        return implode("\n", array_map(fn (string $name, array $fieldRules): string => "            '{$name}' => ".var_export($fieldRules, true).',', array_keys($rules), $rules));
    }

    private function resourceFields(array $fields): string
    {
        return implode("\n", array_map(fn (string $field): string => "            '{$field}' => \$this->{$field},", array_unique($fields)));
    }
}
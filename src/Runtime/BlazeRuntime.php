<?php

namespace Livewire\Blaze\Runtime;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Foundation\Application;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Compilers\Compiler;
use Illuminate\View\ComponentAttributeBag;
use Livewire\Blaze\BladeService;
use Livewire\Blaze\Exceptions\UnsafeFoldException;
use Livewire\Blaze\Folder\FoldingErrorBag;
use Livewire\Blaze\FrontMatter;
use Livewire\Blaze\Support\Directives;
use Livewire\Blaze\Support\Utils;
use Livewire\Blaze\Debugger\Debugger;

/**
 * Runtime context shared with all Blaze-compiled components via $__blaze.
 */
class BlazeRuntime
{
    public bool $folding = false;

    // Lazily cached from config('view.compiled') on first access via __get.
    // This ensures parallel-testing per-worker path overrides are respected.
    protected ?string $compiledPath = null;

    protected array $paths = [];
    protected array $blazed = [];

    /**
     * @deprecated Kept for compatibility with previously compiled views. No longer used by the compiler.
     */
    protected array $required = [];

    protected array $dataStack = [];
    protected array $slotsStack = [];

    public function __construct(
        public Factory $env,
        public Application $app,
        public Debugger $debugger,
        protected BladeCompiler $compiler,
        protected BladeService $blade,
    ) {
    }

    /**
     * Compile a component if needed and return its compiled path.
     *
     * @param  string|null  $compiledPath  @deprecated Kept for compatibility with previously compiled views. No longer used.
     */
    public function compile(string $path, ?string $compiledPath = null): string
    {
        $compiled = $this->compiler->getCompiledPath($path);

        if (! file_exists($compiled) || filemtime($path) >= filemtime($compiled) || ! (new FrontMatter)->isCurrentVersion($compiled)) {
            $this->compiler->compile($path);
        }

        return $compiled;
    }

    /**
     * Compile a component if its source is newer than the cached output.
     *
     * @deprecated Kept for compatibility with previously compiled views. No longer emitted by the compiler.
     */
    public function ensureRequired(string $path, string $compiledPath): void
    {
        if (isset($this->required[$compiledPath])) {
            return;
        }

        if (function_exists(($this->folding ? '__' : '_') . basename($compiledPath, '.php'))) {
            $this->required[$compiledPath] = true;

            return;
        }

        require $this->compile($path);

        $this->required[$compiledPath] = true;
    }

    /**
     * Resolve a component name to its compiled hash, compiling if needed.
     *
     * Returns false when the component exists but is not Blaze-eligible
     * (no @blaze directive and not configured for compilation), so the
     * caller can fall back to standard Blade rendering.
     */
    public function resolve(string $component): string|false
    {
        if (isset($this->paths[$component])) {
            $path = $this->paths[$component];
        } else {
            $path = $this->paths[$component] = $this->blade->componentNameToPath($component);
        }

        if (! $this->isBlazeComponent($path)) {
            return false;
        }

        $hash = Utils::hash($path);

        if (! function_exists(($this->folding ? '__' : '_') . $hash)) {
            require $this->compile($path);
        }

        return $hash;
    }

    /**
     * Check if a component file is a Blaze component.
     */
    protected function isBlazeComponent(string $path): bool
    {
        if (isset($this->blazed[$path])) {
            return $this->blazed[$path];
        }

        if (! file_exists($path)) {
            return $this->blazed[$path] = false;
        }

        $directives = new Directives(file_get_contents($path));

        if ($directives->blaze()) {
            return $this->blazed[$path] = true;
        }

        $config = app('blaze.config');

        return $this->blazed[$path] = $config->shouldCompile($path)
            || $config->shouldMemoize($path)
            || $config->shouldFold($path);
    }

    /**
     * Get merged data from all stack levels for delegate forwarding.
     */
    public function currentComponentData(): array
    {
        return last($this->dataStack);
    }

    /**
     * Get merged slots from all stack levels for delegate forwarding.
     */
    public function mergedComponentSlots(): array
    {
        $result = [];

        for ($i = 0; $i < count($this->slotsStack); $i++) {
            $result = array_merge($result, $this->slotsStack[$i]);
        }

        return $result;
    }

    /**
     * Escape an attribute value like Blade, while folding.
     *
     * Escaping leaves a placeholder unchanged, so a PROP placeholder, which is restored raw,
     * is turned into an ATTR placeholder of the same attribute, which is restored escaped.
     *
     * @see \Livewire\Blaze\BladeRenderer::render()
     */
    public static function sanitizeFoldedAttribute(mixed $value): mixed
    {
        $sanitized = BladeCompiler::sanitizeComponentAttribute($value);

        // Like Blade, trusted HTML stays unescaped, so its placeholder stays raw
        if ($value instanceof Htmlable || ! is_string($sanitized)) {
            return $sanitized;
        }

        return str_replace('BLAZE_PLACEHOLDER_PROP_', 'BLAZE_PLACEHOLDER_ATTR_', $sanitized);
    }

    /**
     * Stop folding when a prop holds a placeholder, while folding.
     *
     * A prop can decide what a component renders, like an <a> or a <button> for an href,
     * so a placeholder there would decide it for every runtime value.
     *
     * @see \Livewire\Blaze\Folder\Folder::fold()
     */
    public static function ensureFoldableProps(array $props): void
    {
        foreach ($props as $name => $value) {
            if (is_string($value) && str_contains($value, 'BLAZE_PLACEHOLDER_')) {
                throw new UnsafeFoldException("Prop [{$name}] is dynamic.");
            }
        }
    }

    /**
     * Merge an attribute bag passed with :attributes into the component's own attributes.
     *
     * A value that's not a bag stays an attribute and is escaped like any other bound value.
     *
     * @see \Illuminate\View\ComponentAttributeBag::setAttributes()
     */
    public function mergeAttributes(array $attributes): array
    {
        $parent = $attributes['attributes'] ?? null;

        if (! $parent instanceof ComponentAttributeBag) {
            $attributes['attributes'] = $this->folding
                ? static::sanitizeFoldedAttribute($parent)
                : BladeCompiler::sanitizeComponentAttribute($parent);

            return $attributes;
        }

        unset($attributes['attributes']);

        $parentAttributes = $parent->getAttributes();

        // Merging into no attributes only changes class and style, so skip it when there are none.
        if ($attributes === [] && ! array_key_exists('class', $parentAttributes) && ! array_key_exists('style', $parentAttributes)) {
            return $parentAttributes;
        }

        return $parent->merge($attributes, false)->getAttributes();
    }

    /**
     * Push component data onto the stack for @aware lookups.
     */
    public function pushData(array $data): void
    {
        if ($attributes = $data['attributes'] ?? null) {
            unset($data['attributes']);

            $data = array_merge($attributes->all(), $data);
        }

        foreach ($data as $key => $value) {
            if (str_contains($key, '-')) {
                $data = $this->normalizeKeys($data);

                break;
            }
        }

        $this->dataStack[] = $data;
        $this->slotsStack[] = [];
    }

    /**
     * Normalize array keys from kebab-case to camelCase.
     */
    protected function normalizeKeys(array $data): array
    {
        $normalized = [];

        foreach ($data as $key => $value) {
            $normalized[Str::camel($key)] = $value;
        }

        return $normalized;
    }

    /**
     * Push slots onto the current stack level for delegate forwarding.
     */
    public function pushSlots(array $slots): void
    {
        if (count($this->slotsStack) > 0) {
            $this->slotsStack[count($this->slotsStack) - 1] = $slots;
        }
    }

    /**
     * Pop component data and slots from the stack.
     */
    public function popData(): void
    {
        array_pop($this->dataStack);
        array_pop($this->slotsStack);
    }

    /**
     * Walk the data stack to find a value for @aware, checking slots before data at each level.
     */
    public function getConsumableData(string $key, mixed $default = null): mixed
    {
        for ($i = count($this->dataStack) - 1; $i >= 0; $i--) {
            if (array_key_exists($key, $this->slotsStack[$i])) {
                return $this->slotsStack[$i][$key];
            }
            if (array_key_exists($key, $this->dataStack[$i])) {
                return $this->dataStack[$i][$key];
            }
        }

        return value($default);
    }

    /**
     * Process uncompiled unblaze tags passed through slots or components to handle whitespace.
     */
    public function processPassthroughContent(string $method, string $content): string
    {
        if (! in_array($method, ['ltrim', 'rtrim', 'trim'])) {
            return $content;
        }

        $pattern = '\[STARTCOMPILEDUNBLAZE:([0-9a-zA-Z]+)\].*?\[ENDCOMPILEDUNBLAZE:\1\]';

        // Starts and ends with unblaze, adds :trim
        $content = preg_replace_callback(
            '/^\s*'. $pattern .'\s*$/',
            fn ($m) => str_replace('COMPILEDUNBLAZE:'.$m[1], 'COMPILEDUNBLAZE:'.$m[1].':'.$method, $m[0]),
            $content,
        );

        // Starts with unblaze, adds :ltrim
        $content = preg_replace_callback(
            '/^\s*'. $pattern .'/',
            fn ($m) => $method !== 'rtrim' ? str_replace('COMPILEDUNBLAZE:'.$m[1], 'COMPILEDUNBLAZE:'.$m[1].':ltrim', $m[0]) : $m[0],
            $content,
        );

        // Ends with unblaze, adds :rtrim
        $content = preg_replace_callback(
            '/'. $pattern .'\s*$/',
            fn ($m) => $method !== 'ltrim' ? str_replace('COMPILEDUNBLAZE:'.$m[1], 'COMPILEDUNBLAZE:'.$m[1].':rtrim', $m[0]) : $m[0],
            $content,
        );
        
        return $content;
    }

    private function getCompiledPath(): string
    {
        return $this->compiledPath ??= config('view.compiled');
    }

    /**
     * Set the application instance (used by Octane to swap in the sandbox).
     */
    public function setApplication(Application $app): void
    {
        $this->app = $app;
    }

    /**
     * Clear the component data and slots stacks.
     */
    public function flushState(): void
    {
        $this->dataStack = [];
        $this->slotsStack = [];
    }

    /**
     * Lazy-load properties whose canonical values are set after BlazeRuntime is constructed
     * ($errors by middleware, compiledPath by parallel testing infrastructure).
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'errors' => $this->folding ? new FoldingErrorBag : ($this->env->getShared()['errors'] ?? new ViewErrorBag),
            'compiledPath' => $this->getCompiledPath(),
            default => throw new \InvalidArgumentException("Property {$name} does not exist"),
        };
    }
}

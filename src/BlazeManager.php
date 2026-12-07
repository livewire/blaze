<?php

namespace Livewire\Blaze;

use Illuminate\Support\Facades\Event;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Livewire\Blaze\Compiler\Wrapper;
use Livewire\Blaze\Compiler\Compiler;
use Livewire\Blaze\Debugger\Instrumenter;
use Livewire\Blaze\Memoizer\Memo;
use Livewire\Blaze\Runtime\BlazeRuntime;
use Livewire\Blaze\Directive\BlazeDirective;
use Livewire\Blaze\Events\ComponentFolded;
use Livewire\Blaze\Folder\Folder;
use Livewire\Blaze\Memoizer\Memoizer;
use Livewire\Blaze\Parser\Nodes\ComponentNode;
use Livewire\Blaze\Parser\Parser;
use Livewire\Blaze\Parser\Tokenizer;
use Livewire\Blaze\Parser\Walker;
use Livewire\Blaze\Support\Directives;
use Livewire\Blaze\Support\ComponentSource;
use Livewire\Blaze\Parser\Nodes\SlotNode;
use Livewire\Blaze\Support\AttributeParser;

class BlazeManager
{
    protected ?bool $enabled = null;
    protected ?bool $debug = null;

    protected bool $throw = false;
    protected bool $folding = false;
    
    protected $foldedEvents = [];
    protected $expiredMemo = [];
    protected $awareTemplates = [];

    protected Parser $parser;
    protected Walker $walker;
    protected Compiler $compiler;
    protected Folder $folder;
    protected Memoizer $memoizer;
    protected Wrapper $wrapper;
    protected Instrumenter $instrumenter;
    protected BladeRenderer $renderer;

    public function __construct(
        protected Config $config,
        protected BladeCompiler $bladeCompiler,
        protected BlazeRuntime $runtime,
        protected BladeService $blade,
    ) {
        $this->renderer = new BladeRenderer($bladeCompiler, app('view'), $this->runtime, $this);
        $this->parser = new Parser(new Tokenizer($this->blade), new AttributeParser($this->blade));
        $this->walker = new Walker;
        $this->compiler = new Compiler($config, $this->blade, $this);
        $this->folder = new Folder($config, $this->blade, $this->renderer, $this);
        $this->memoizer = new Memoizer($config, $this->compiler, $this->blade, $this);
        $this->wrapper = new Wrapper($this->blade, $this);
        $this->instrumenter = new Instrumenter($config, $this->blade);

        Event::listen(ComponentFolded::class, function (ComponentFolded $event) {
            $this->foldedEvents[] = $event;
        });
    }

    /**
     * Compile a Blade template through the full Blaze pipeline.
     */
    public function compile(string $template, ?string $path = null): string
    {
        $source = $template;

        $clean = $template;
        $clean = $this->blade->preStoreUncompiledBlocks($clean);
        $clean = $this->blade->compileComments($clean);

        $directives = new Directives($source);
        $isComponent = $path && ($directives->blaze() || $this->config->shouldCompile($path));

        $dataStack = [];

        $ast = $this->walker->walk(
            nodes: $this->parser->parse($clean),
            preCallback: function ($node) use (&$dataStack, $isComponent) {
                if ($node instanceof ComponentNode && $node->children) {
                    $dataStack[] = $node->attributes;

                    $node->hasAwareDescendants = $this->hasAwareDescendant($node);
                }

                if ($node instanceof ComponentNode) {
                    $node->setParentsAttributes(array_merge(...$dataStack));
                    $node->inComponentTemplate = $isComponent;
                }

                return $node;
            },
            postCallback: function ($node) use (&$dataStack) {
                if ($node instanceof ComponentNode && $node->children) {
                    array_pop($dataStack);
                }

                $wasComponent = $node instanceof ComponentNode;
                $componentName = $wasComponent ? $node->name : null;

                $beforeFold = $node;
                $node = $this->folder->fold($node);
                $wasFolded = $wasComponent && $node !== $beforeFold;

                $node = $this->memoizer->memoize($node);
                $node = $this->compiler->compile($node);

                if ($wasComponent && $this->isDebugging() && ! $this->isFolding()) {
                    $strategy = $wasFolded ? 'folded' : null;
                    $node = $this->instrumenter->profile($node, $componentName, $strategy);
                }

                return $node;
            },
        );

        $output = $this->render($ast);

        if ($isComponent) {
            $output = $this->wrapper->wrap($output, $path, $source);
        } elseif ($this->isDebugging() && ! $this->isFolding() && $path) {
            $output = $this->instrumenter->profileView($output, $path, $source);
        }

        $output = $this->blade->restoreRawBlocks($output);

        return $output;
    }

    /**
     * Compile a template within an @unblaze block (no folding, no wrapping).
     */
    public function compileForUnblaze(string $template): string
    {
        $template = $this->blade->preStoreUncompiledBlocks($template);
        $template = $this->blade->compileComments($template);

        $ast = $this->walker->walk(
            nodes: $this->parser->parse($template),
            preCallback: fn ($node) => $node,
            postCallback: function ($node) {
                $wasComponent = $node instanceof ComponentNode;
                $componentName = $wasComponent ? $node->name : null;

                $node = $this->memoizer->memoize($node);
                $node = $this->compiler->compile($node);

                if ($wasComponent && $this->isDebugging()) {
                    $node = $this->instrumenter->profile($node, $componentName);
                }

                return $node;
            },
        );

        $output = $this->render($ast);

        // We should not restore raw blocks here. Doing so would preemptively
        // flush all raw blocks stored in the original template and they
        // wouldn't be restored in the parent compile() method.

        return $output;
    }

    /**
     * Compile a template for debug-only mode (Blaze disabled).
     *
     * Parses the template to find components and wraps them with timer
     * calls, but does NOT fold, memoize, or compile — Blade handles that.
     * Also injects view-level timers for non-wrapped views.
     */
    public function compileForDebug(string $template, ?string $path = null): string
    {
        $source = $template;

        $clean = $template;
        $clean = $this->blade->preStoreUncompiledBlocks($clean);
        $clean = $this->blade->compileComments($clean);

        $ast = $this->walker->walk(
            nodes: $this->parser->parse($clean),
            preCallback: fn ($node) => $node,
            postCallback: function ($node) {
                if (! ($node instanceof ComponentNode)) {
                    return $node;
                }

                return $this->instrumenter->profile($node, $node->name, 'blade');
            },
        );

        $output = $this->render($ast);

        if ($path) {
            $output = $this->instrumenter->profileView($output, $path, $source);
        }

        $output = $this->blade->restoreRawBlocks($output);

        return $output;
    }

    /**
     * Compile for folding context - only tag compiler and component compiler.
     * No folding or memoization to avoid infinite recursion.
     */
    public function compileForFolding(string $template, ?string $path = null): string
    {
        $source = $template;

        $template = $this->blade->preStoreUncompiledBlocks($template);
        $template = $this->blade->compileComments($template);

        $ast = $this->walker->walk(
            nodes: $this->parser->parse($template),
            preCallback: fn ($node) => $node,
            postCallback: function ($node) {
                return $this->compiler->compile($node);
            },
        );

        $output = $this->render($ast);

        $output = $this->blade->restoreRawBlocks($output);

        if (! $path) {
            return $output;
        }

        $directives = new Directives($source);
        $shouldWrap = $this->config->shouldFold($path)
            || $this->config->shouldMemoize($path)
            || $this->config->shouldCompile($path);

        if ($directives->blaze() || $shouldWrap) {
            $output = $this->wrapper->wrap($output, $path, $source);
        }

        return $output;
    }

    /**
     * Flush and return all collected ComponentFolded events.
     */
    public function flushFoldedEvents()
    {
        return tap($this->foldedEvents, function ($events) {
            $this->foldedEvents = [];

            return $events;
        });
    }

    /**
     * Run a compilation callback and prepend front matter with the Blaze version and any folded components.
     */
    public function collectAndAppendFrontMatter($template, $callback)
    {
        $this->flushFoldedEvents();

        $output = $callback($template);

        $frontmatter = new FrontMatter;

        return $frontmatter->compileVersion()
            .$frontmatter->compileFromEvents($this->flushFoldedEvents())
            .$output;
    }

    /**
     * Check if a view's compiled output was compiled by another Blaze version or contains stale folded component references.
     */
    public function viewContainsExpiredFrontMatter($view): bool
    {
        $engine = $view->getEngine();
        $path = $view->getPath();

        if (isset($this->expiredMemo[$path])) {
            return $this->expiredMemo[$path];
        }

        if (! $engine instanceof CompilerEngine) {
            return $this->expiredMemo[$path] = false;
        }

        $compiler = $engine->getCompiler();
        $compiled = $compiler->getCompiledPath($path);
        $expired = $compiler->isExpired($path) ? false : (new FrontMatter)->isExpired($compiled);

        // Expired views are recompiled right after this check, so later renders don't need it.
        $this->expiredMemo[$path] = false;

        return $expired;
    }

    /**
     * Render an array of AST nodes to their string output.
     */
    public function render(array $nodes): string
    {
        return implode('', array_map(fn ($n) => $n->render(), $nodes));
    }

    /**
     * Enable Blaze compilation.
     */
    public function enable()
    {
        $this->enabled = true;
    }

    /**
     * Disable Blaze compilation.
     */
    public function disable()
    {
        $this->enabled = false;
    }

    /**
     * Enable throw mode.
     */
    public function throw()
    {
        $this->throw = true;
    }

    /**
     * Enable debug mode.
     */
    public function debug()
    {
        $this->debug = true;
    }

    /**
     * Mark the beginning of a fold operation.
     */
    public function startFolding(): void
    {
        $this->folding = true;
    }

    /**
     * Mark the end of a fold operation.
     */
    public function stopFolding(): void
    {
        $this->folding = false;
    }

    /**
     * Check if Blaze compilation is enabled.
     */
    public function isEnabled()
    {
        return $this->enabled ??= config('blaze.enabled', true);
    }

    /**
     * Check if Blaze compilation is disabled.
     */
    public function isDisabled()
    {
        return ! $this->isEnabled();
    }

    /**
     * Check if throw mode is active.
     */
    public function shouldThrow()
    {
        return $this->throw;
    }

    /**
     * Check if debug mode is active.
     */
    public function isDebugging()
    {
        return $this->debug ??= config('blaze.debug', false);
    }

    /**
     * Check if a fold operation is currently in progress.
     */
    public function isFolding(): bool
    {
        return $this->folding;
    }

    /**
     * Access the optimization configuration.
     */
    public function optimize(): Config
    {
        return $this->config;
    }

    /**
     * Recursively check if any descendant component uses @aware.
     */
    protected function hasAwareDescendant(ComponentNode|SlotNode $node): bool
    {
        foreach ($node->children as $child) {
            if ($child instanceof ComponentNode) {
                $source = ComponentSource::for($this->blade->componentNameToPath($child->name));

                if (str_ends_with($child->name, 'delegate-component')) {
                    return true;
                }

                if ($source->directives->has('aware')) {
                    return true;
                }

                // A child that isn't folded renders its own template at runtime, inside this component
                if ($this->templateAwareProps($source)) {
                    return true;
                }

                if ($this->hasAwareDescendant($child)) {
                    return true;
                }
            } elseif ($child instanceof SlotNode) {
                if ($this->hasAwareDescendant($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get the @aware props read by the components a component's own template renders.
     *
     * Delegate components are skipped, their variants read @aware from the component delegating to them.
     */
    public function templateAwareProps(ComponentSource $source): array
    {
        if (isset($this->awareTemplates[$source->path])) {
            return $this->awareTemplates[$source->path];
        }

        if (! $source->exists()) {
            return [];
        }

        // Guards against components that render themselves
        $this->awareTemplates[$source->path] = [];

        $props = [];
        $nodes = $this->parser->parse($this->blade->compileComments($source->content()));

        while ($node = array_shift($nodes)) {
            if ($node instanceof ComponentNode) {
                $child = ComponentSource::for($this->blade->componentNameToPath($node->name));

                $props = array_merge($props, $child->directives->aware(), $this->templateAwareProps($child));
            }

            if ($node instanceof ComponentNode || $node instanceof SlotNode) {
                array_push($nodes, ...$node->children);
            }
        }

        return $this->awareTemplates[$source->path] = array_values(array_unique($props));
    }

    /**
     * Reset all per-request mutable state.
     */
    public function flushState(): void
    {
        $this->foldedEvents = [];
        $this->expiredMemo = [];
        $this->awareTemplates = [];
    }
}

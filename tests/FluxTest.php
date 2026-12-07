<?php

use Flux\FluxServiceProvider;
use FluxPro\FluxProServiceProvider;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\ComponentAttributeBag;
use Livewire\LivewireServiceProvider;

beforeEach(fn () => App::register(LivewireServiceProvider::class));
beforeEach(fn () => App::register(FluxServiceProvider::class));
beforeEach(fn () => Artisan::call('view:clear'));

test('input', fn () => compare(<<<'BLADE'
    <flux:input label="Name" placeholder="Your name" />
    BLADE
));

test('button', fn () => compare(<<<'BLADE'
    <flux:button type="submit" variant="primary">Save changes</flux:button>
    BLADE
));

test('button with dynamic wire:click', fn () => compare(<<<'BLADE'
    <flux:button wire:click="save({{ $id }})">Save changes</flux:button>
    BLADE, ['id' => 1]
));

test('icon', fn () => compare(<<<'BLADE'
    <flux:icon icon="loading" />
    BLADE
));

test('modal', fn () => compare(<<<'BLADE'
    <flux:modal.trigger name="edit-profile">
        <flux:button>Edit profile</flux:button>
    </flux:modal.trigger>

    <flux:modal name="edit-profile" class="md:w-96">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">Update profile</flux:heading>
                <flux:text class="mt-2">Make changes to your personal details.</flux:text>
            </div>

            <flux:input label="Name" placeholder="Your name" />

            <flux:input label="Date of birth" type="date" />

            <div class="flex">
                <flux:spacer />

                <flux:button type="submit" variant="primary">Save changes</flux:button>
            </div>
        </div>
    </flux:modal>
    BLADE
));

test('select', fn () => compare(<<<'BLADE'
    <flux:select placeholder="Choose industries...">
        <flux:select.option>Photography</flux:select.option>
        <flux:select.option>Design services</flux:select.option>
        <flux:select.option>Web development</flux:select.option>
        <flux:select.option>Accounting</flux:select.option>
        <flux:select.option>Legal services</flux:select.option>
        <flux:select.option>Consulting</flux:select.option>
        <flux:select.option>Other</flux:select.option>
    </flux:select>
    BLADE
));

/**
 * Checks that bound attributes passed through delegate component aren't double escaped
 */
test('select with bound attribute with ampersand', fn () => compare(<<<'BLADE'
    <flux:select :placeholder="'Country & Region'" />
    BLADE
));

/**
 * Checks that bound attributes flux:with-field passes from its attribute bag to flux:error through @unblaze stay escaped
 */
test('input with bound error attribute', fn () => compare(<<<'BLADE'
    <flux:input label="Email" :error:aria-label="$value" />
    BLADE, ['value' => 'a"b<c>&d\'e']
));

test('folded wrapper binds its prop to an input error attribute', fn () => compare(<<<'BLADE'
    <x-foldable.flux-input-unblaze :error-label="$value" />
    BLADE, ['value' => 'a"b<c>&d\'e']
));

/**
 * Checks that attributes passed through delegate component are escaped exactly once, like in Blade
 */
test('delegate component forwards attributes like Blade', function (string $template, array $data = []) {
    Blade::anonymousComponentPath(fixture_path('views/flux'), 'flux');

    compare($template, $data);
})->with([
    'bound value with quotes and html' => ['<flux:checkbox :label="\'Label\'" :aria-label="$value" />', ['value' => 'a"b<c>&d\'e']],
    'static value with entities' => ['<flux:checkbox label="Label" aria-label="A &copy; &nbsp; &#169; &amp; B" />'],
    'forwarded attribute bag' => ['<flux:icon name="home" :attributes="$bag" />', ['bag' => new ComponentAttributeBag([
        'data-value' => e('q"><img src=x onerror=alert(1)>'),
        'data-label' => 'A &copy; B',
    ])]],
    'kebab-case prop' => ['<flux:delegated :foo-bar="$value" />', ['value' => 'a"b<c>&d\'e']],
    'kebab-case prop to non-Blaze target' => ['<flux:delegated variant="non-blaze" :foo-bar="$value" />', ['value' => 'a"b<c>&d\'e']],
    'echoed prop' => ['<flux:delegated foo-bar="Hi {{ $value }}" />', ['value' => 'a"b<c>&d\'e']],
    'echoed prop to non-Blaze target' => ['<flux:delegated variant="non-blaze" foo-bar="Hi {{ $value }}" />', ['value' => 'a"b<c>&d\'e']],
    'static prop with entities' => ['<flux:delegated foo-bar="A &amp; B" />'],
]);

/**
 * Checks that a delegate target without @blaze gets the props of its delegating component, not of the Blade component around it
 */
test('delegate component forwards props to non-Blaze target inside Blade component like Blade', function () {
    Blade::anonymousComponentPath(fixture_path('views/flux'), 'flux');

    compare('<x-delegated-wrapper foo-bar="outer" />');
});

test('button and menu item with a null bound href or tooltip', function (string $template, array $data) {
    compare($template, $data);
})->with([
    'button href' => ['<flux:button :href="$href">Download</flux:button>', ['href' => null]],
    'menu item href' => ['<flux:menu.item :href="$href">Download</flux:menu.item>', ['href' => null]],
    'button tooltip' => ['<flux:button :tooltip="$tooltip">Save</flux:button>', ['tooltip' => null]],
]);

/**
 * Checks that a select shows the invalid state of the request rendering it, not of the one that compiled it
 */
test('select shows the invalid state of the request rendering it', function (string $template, array $data) {
    $withError = (new ViewErrorBag)->put('default', new MessageBag(['status' => ['Required.']]));

    // Compiled on a request without errors, then rendered with one
    View::share('errors', new ViewErrorBag);
    Blade::render($template, $data);
    View::share('errors', $withError);
    expect(Blade::render($template, $data))->toContain('aria-invalid="true"');

    // Compiled on a request with an error, then rendered without one
    $template .= ' ';
    View::share('errors', $withError);
    Blade::render($template, $data);
    View::share('errors', new ViewErrorBag);
    expect(Blade::render($template, $data))->not->toContain('aria-invalid');
})->with([
    'echoed wire:model' => ['<flux:select wire:model="{{ $model }}"></flux:select>', ['model' => 'status']],
    'bound wire:model' => ['<flux:select :wire:model="$model"></flux:select>', ['model' => 'status']],
    'static wire:model' => ['<flux:select wire:model="status"></flux:select>', []],
    'static name' => ['<flux:select name="status"></flux:select>', []],
    'static wire:model with label' => ['<flux:select label="Status" wire:model="status"></flux:select>', []],
    'echoed wire:model.live with searchable and clearable' => ['<flux:select wire:model.live="{{ $model }}" placeholder="Pick" searchable clearable></flux:select>', ['model' => 'status']],
    'input with static wire:model' => ['<flux:input wire:model="status" />', []],
]);

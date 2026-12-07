<?php

use Illuminate\Support\Facades\Artisan;
use Livewire\Blaze\Blaze;
use Livewire\Blaze\BlazeManager;

beforeEach(fn () => Artisan::call('view:clear'));

test('compile preserves php directives', function () {
    $input = '@php /* uncompiled */ @endphp';

    expect(Blaze::compile($input))->toBe($input);
});

test('compileForDebug preserves php directives', function () {
    $input = '@php /* uncompiled */ @endphp';

    expect(Blaze::compileForDebug($input))->toBe($input);
});

test('compileForFolding preserves php directives', function () {
    $input = '@php /* uncompiled */ @endphp';

    expect(Blaze::compileForFolding($input))->toBe($input);
});

test('shouldParse skips plain views outside the optimized scope', function () {
    $template = str_repeat('Generated Scribe documentation. ', 90000);
    $path = fixture_path('views/plain.blade.php');

    expect(Blaze::shouldParse($template, $path))->toBeFalse();
});

test('shouldParse keeps component templates in the Blaze pipeline', function () {
    expect(Blaze::shouldParse('<x-button />'))->toBeTrue();
});

test('shouldParse keeps explicitly optimized views in the Blaze pipeline', function () {
    $path = fixture_path('views/blaze.blade.php');

    Blaze::optimize()->in($path);

    expect(Blaze::shouldParse('Plain component template.', $path))->toBeTrue();
});

test('shouldParse keeps explicitly marked views in the Blaze pipeline', function () {
    expect(Blaze::shouldParse('@blaze'))
        ->toBeTrue();
});

test('compileForUnblaze does not restore raw blocks', function () {
    $input = '@php /* uncompiled */ @endphp';

    // compileForUnblaze should only store raw blocks, not restore them.
    // They will be restored in the parent compile() method.
    expect(Blaze::compileForUnblaze($input))->toBe('@__raw_block_0__@');
});

test('viewContainsExpiredFrontMatter returns true when folded component source is updated', function () {
    $component = fixture_path('views/components/foldable/input.blade.php');
    $modified = filemtime($component);
    $manager = app(BlazeManager::class);
    $view = view('blaze');

    $view->render();
    $manager->flushState();

    touch($component, $modified + 10);

    expect($manager->viewContainsExpiredFrontMatter($view))->toBeTrue();

    touch($component, $modified);
});

test('viewContainsExpiredFrontMatter returns false when view isnt compiled', function () {
    $manager = app(BlazeManager::class);
    $view = view('blaze');

    expect($manager->viewContainsExpiredFrontMatter($view))->toBeFalse();
});

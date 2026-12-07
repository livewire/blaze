@blaze(fold: true)

@props(['heading' => null])

<div data-accordion-item>
@if ($heading)
    <button>{{ $heading }}</button>
    <x-foldable.accordion.content>{{ $slot }}</x-foldable.accordion.content>
@else
    {{ $slot }}
@endif
</div>

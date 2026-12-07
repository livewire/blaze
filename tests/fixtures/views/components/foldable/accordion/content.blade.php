@blaze(fold: true)

@aware(['transition' => false])

<div @if ($transition) x-show="open" x-collapse @endif data-accordion-content>{{ $slot }}</div>

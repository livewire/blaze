@blaze(fold: true)

@props(['href' => null])

@if ($href)
<a href="{{ $href }}" {{ $attributes }}>{{ $slot }}</a>
@else
<button type="button" {{ $attributes }}>{{ $slot }}</button>
@endif

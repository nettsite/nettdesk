{{-- Multi-line line-item description: wraps, and grows with its content. --}}
<textarea
    rows="2"
    x-data
    x-init="$nextTick(() => { $el.style.height = 'auto'; $el.style.height = $el.scrollHeight + 'px' })"
    x-on:input="$el.style.height = 'auto'; $el.style.height = $el.scrollHeight + 'px'"
    {{ $attributes->merge(['class' => 'block w-full resize-y border border-line rounded-sm px-2 py-1 text-xs focus:outline-hidden focus:ring-1 focus:ring-primary']) }}
></textarea>

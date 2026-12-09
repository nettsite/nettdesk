{{--
    The one select used everywhere: searchable, options sorted by label.

    Write it like a native select, options and all:

        <x-select wire:model="clientId">
            <option value="">— Select client —</option>
            @foreach($clients as $client)
                <option value="{{ $client->id }}">{{ $client->displayName }}</option>
            @endforeach
        </x-select>

    The option with an empty value is the placeholder and always stays on top.
    Add `unsorted` for a list with a natural order (months, workflow states).
    `size` is default, sm or xs. `class` goes on the outer element (e.g. max-w-xs);
    everything else (wire:model, wire:key, disabled…) goes on the real select.
--}}
@props([
    'size' => 'default',
    'unsorted' => false,
])

@php
    $model = collect($attributes->getAttributes())
        ->first(fn ($value, $name) => str_starts_with($name, 'wire:model'));

    $buttonSize = match ($size) {
        'xs' => 'h-7 px-2 text-xs rounded-sm border border-line bg-white dark:bg-white/10',
        'sm' => 'h-8 px-2.5 text-sm rounded-md border border-zinc-200 border-b-zinc-300/80 dark:border-white/10 bg-white dark:bg-white/10 shadow-2xs',
        default => 'h-10 px-3 text-sm rounded-lg border border-zinc-200 border-b-zinc-300/80 dark:border-white/10 bg-white dark:bg-white/10 shadow-2xs',
    };
@endphp

<div
    x-data="selectBox(@js(['model' => $model, 'sorted' => ! $unsorted]))"
    x-on:click.outside="open && close()"
    x-on:resize.window="open && place()"
    x-on:scroll.window.capture="open && place()"
    x-on:keydown.escape="if (open) { $event.preventDefault(); $event.stopPropagation(); close(true) }"
    x-on:keydown.arrow-down="if (open) { $event.preventDefault(); move(1) } else if ($event.target === $refs.button) { $event.preventDefault(); openPanel() }"
    x-on:keydown.arrow-up="if (open) { $event.preventDefault(); move(-1) } else if ($event.target === $refs.button) { $event.preventDefault(); openPanel() }"
    x-on:keydown.enter="if (open && $event.target === $refs.search) { $event.preventDefault(); chooseHighlighted() }"
    x-on:keydown.tab="open && close()"
    {{ $attributes->only('class')->merge(['class' => 'relative']) }}
>
    {{-- The real select: carries wire:model and the options; hidden. --}}
    <div x-ref="source" class="hidden" aria-hidden="true">
        <select tabindex="-1" {{ $attributes->except('class') }}>{{ $slot }}</select>
    </div>

    <button
        type="button"
        x-ref="button"
        data-flux-control
        role="combobox"
        aria-haspopup="listbox"
        x-bind:aria-expanded="open"
        x-bind:disabled="disabled"
        x-on:click="toggle()"
        class="w-full flex items-center justify-between gap-2 text-left text-ink disabled:opacity-50 disabled:cursor-not-allowed focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent {{ $buttonSize }}"
    >
        <span class="truncate" x-text="selectedLabel" x-bind:class="{ 'text-zinc-400': value === '' }"></span>
        <svg class="size-4 shrink-0 text-zinc-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 10.94l3.71-3.71a.75.75 0 111.06 1.06l-4.24 4.24a.75.75 0 01-1.06 0L5.21 8.29a.75.75 0 01.02-1.08z" clip-rule="evenodd"/></svg>
    </button>

    <div
        x-show="open"
        x-transition.opacity.duration.100ms
        x-bind:style="panelStyle"
        class="z-50 flex flex-col overflow-hidden rounded-lg border border-line bg-white dark:bg-zinc-800 shadow-lg"
        style="display: none;"
    >
        <input
            type="text"
            x-ref="search"
            x-model="query"
            x-on:input="highlighted = 0"
            placeholder="Search…"
            autocomplete="off"
            aria-label="Search options"
            class="m-2 rounded-md border border-line px-2 py-1.5 text-sm focus:outline-hidden"
        />
        <div x-ref="list" role="listbox" class="overflow-y-auto pb-1">
            <template x-for="(option, index) in filtered" x-bind:key="option.value">
                <button
                    type="button"
                    role="option"
                    x-bind:aria-selected="option.value === value"
                    x-bind:data-highlighted="index === highlighted"
                    x-bind:disabled="option.disabled"
                    x-on:click="choose(option)"
                    x-on:mouseenter="highlighted = index"
                    x-text="option.label"
                    class="block w-full px-3 py-1.5 text-left text-sm disabled:opacity-50"
                    x-bind:class="{
                        'bg-zinc-100 dark:bg-white/10': index === highlighted,
                        'font-medium': option.value === value,
                        'text-ink-muted': option.value === '',
                    }"
                ></button>
            </template>
            <div x-show="filtered.length === 0" class="px-3 py-2 text-sm text-ink-muted">No matches</div>
        </div>
    </div>
</div>

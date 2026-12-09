<?php

use Illuminate\Support\Facades\Blade;

it('renders a real select with the options and wire:model on it, so Livewire binding is unchanged', function (): void {
    $html = Blade::render(<<<'BLADE'
        <x-select wire:model.live="clientId" wire:key="client-select" class="max-w-xs">
            <option value="">— Select client —</option>
            <option value="b">Bravo</option>
            <option value="a">Alpha</option>
        </x-select>
    BLADE);

    expect($html)
        ->toMatch('/<select[^>]*wire:model\.live="clientId"[^>]*wire:key="client-select"/')
        ->toContain('<option value="b">Bravo</option>')
        ->toContain('<option value="a">Alpha</option>')
        ->toContain('— Select client —')
        // class belongs to the outer element, not to the hidden select
        ->toContain('class="relative max-w-xs"')
        ->not->toMatch('/<select[^>]*max-w-xs/');
});

it('sorts by label unless told not to', function (): void {
    $sorted = Blade::render('<x-select wire:model="x"><option value="1">A</option></x-select>');
    $ordered = Blade::render('<x-select wire:model="x" unsorted><option value="1">A</option></x-select>');

    expect($sorted)->toContain('\u0022sorted\u0022:true')
        ->and($ordered)->toContain('\u0022sorted\u0022:false');
});

it('tells the script which Livewire property to watch', function (): void {
    $html = Blade::render('<x-select wire:model.live.debounce.300ms="form.party_id"><option value="">None</option></x-select>');

    expect($html)->toContain('\u0022model\u0022:\u0022form.party_id\u0022');
});

it('has compact sizes for table rows and filters', function (): void {
    $xs = Blade::render('<x-select wire:model="x" size="xs"><option value="">—</option></x-select>');
    $sm = Blade::render('<x-select wire:model="x" size="sm"><option value="">—</option></x-select>');
    $default = Blade::render('<x-select wire:model="x"><option value="">—</option></x-select>');

    expect($xs)->toContain('h-7')
        ->and($sm)->toContain('h-8')
        ->and($default)->toContain('h-10');
});

it('is the only select in the app: no Flux or native selects left in our own views', function (): void {
    $offenders = collect([
        ...glob(resource_path('views/livewire/**/*.blade.php'), GLOB_BRACE),
        ...glob(resource_path('views/livewire/*/*/*.blade.php')),
        ...glob(resource_path('views/livewire/*/*.blade.php')),
        ...glob(resource_path('views/livewire/*.blade.php')),
        ...glob(resource_path('views/components/*.blade.php')),
        ...glob(resource_path('views/components/*/*.blade.php')),
        ...glob(resource_path('views/layouts/*.blade.php')),
    ])
        ->unique()
        ->reject(fn (string $path): bool => str_ends_with($path, 'components/select.blade.php'))
        // Blade comments may mention a select; only markup counts.
        ->filter(fn (string $path): bool => (bool) preg_match('/<flux:select|<select[\s>]/', preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents($path))))
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});

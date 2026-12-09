/*
 * The behaviour behind <x-select>. The component renders a real, hidden
 * <select> (so wire:model, wire:key and the rest keep working exactly as on a
 * native select) and this builds the searchable list from its <option>s,
 * sorted by label.
 */
const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

document.addEventListener('alpine:init', () => {
    window.Alpine.data('selectBox', ({ model = null, sorted = true } = {}) => ({
        open: false,
        query: '',
        options: [],
        value: '',
        disabled: false,
        highlighted: 0,
        panelStyle: '',

        init() {
            this.read();

            // Options change when Livewire re-renders (or replaces) the native select.
            new MutationObserver(() => this.read()).observe(this.$refs.source, {
                childList: true,
                subtree: true,
                characterData: true,
                attributes: true,
                attributeFilter: ['value', 'disabled'],
            });

            // Livewire sets the select's value without firing an event or touching an attribute.
            if (model && this.$wire) {
                this.$wire.$watch(model, () => this.$nextTick(() => this.read()));
            }

            // x-init on the native select (used to force its value) runs after this.
            this.$nextTick(() => this.read());
        },

        get native() {
            return this.$refs.source.querySelector('select');
        },

        read() {
            const native = this.native;

            if (native === null) {
                return;
            }

            const all = Array.from(native.options).map((option) => ({
                value: option.value,
                label: option.text.trim(),
                disabled: option.disabled,
            }));

            // The empty-value option is the placeholder ("— None —", "All suppliers"): it stays on top.
            const placeholder = all.filter((option) => option.value === '');
            const rest = all.filter((option) => option.value !== '');

            if (sorted) {
                rest.sort((a, b) => collator.compare(a.label, b.label));
            }

            this.options = [...placeholder, ...rest];
            this.value = native.value;
            this.disabled = native.disabled;
        },

        get selectedLabel() {
            const current = this.options.find((option) => option.value === this.value);

            return current ? current.label : '';
        },

        get filtered() {
            const query = this.query.trim().toLowerCase();

            if (query === '') {
                return this.options;
            }

            return this.options.filter((option) => option.value !== '' && option.label.toLowerCase().includes(query));
        },

        toggle() {
            this.open ? this.close() : this.openPanel();
        },

        openPanel() {
            if (this.disabled) {
                return;
            }

            this.read();
            this.query = '';
            this.open = true;
            this.highlighted = Math.max(0, this.filtered.findIndex((option) => option.value === this.value));

            this.$nextTick(() => {
                this.place();
                this.$refs.search.focus();
                this.scrollToHighlighted();

                // A mouse click can leave focus on the button once the list has opened.
                setTimeout(() => {
                    if (this.open && document.activeElement !== this.$refs.search) {
                        this.$refs.search.focus();
                    }
                }, 50);
            });
        },

        close(refocus = false) {
            this.open = false;

            if (refocus) {
                this.$refs.button.focus();
            }
        },

        // Fixed, so the list is not clipped by a modal or a scrolling panel; flips above when short of room below.
        place() {
            const rect = this.$refs.button.getBoundingClientRect();
            const below = window.innerHeight - rect.bottom - 8;
            const above = rect.top - 8;
            const flip = below < 220 && above > below;
            const maxHeight = Math.max(160, Math.min(320, flip ? above : below));

            this.panelStyle = [
                'position: fixed',
                `left: ${rect.left}px`,
                `min-width: ${rect.width}px`,
                flip ? `bottom: ${window.innerHeight - rect.top + 4}px` : `top: ${rect.bottom + 4}px`,
                `max-height: ${maxHeight}px`,
            ].join('; ');
        },

        choose(option) {
            if (option.disabled) {
                return;
            }

            const native = this.native;

            native.value = option.value;
            native.dispatchEvent(new Event('change', { bubbles: true }));

            this.value = option.value;
            this.close(true);
        },

        move(step) {
            const count = this.filtered.length;

            if (count === 0) {
                return;
            }

            this.highlighted = (this.highlighted + step + count) % count;
            this.scrollToHighlighted();
        },

        chooseHighlighted() {
            const option = this.filtered[this.highlighted];

            if (option) {
                this.choose(option);
            }
        },

        scrollToHighlighted() {
            this.$nextTick(() => {
                this.$refs.list?.querySelector('[data-highlighted="true"]')?.scrollIntoView({ block: 'nearest' });
            });
        },
    }));
});

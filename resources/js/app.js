/**
 * Read a time the way people type it: "6", "6pm", "6:30 p.m.", "630pm", "18:30", "noon".
 * Returns "HH:MM" (24-hour), or null when the text isn't a time.
 */
export function parseTime(text) {
    const value = String(text ?? '').trim().toLowerCase().replace(/\s+/g, '');

    if (value === '') return null;
    if (value === 'noon') return '12:00';
    if (value === 'midnight') return '00:00';

    const match = value.match(/^(\d{1,2})(?:[:.h]?(\d{2}))?(?:([ap])\.?(?:m\.?)?)?$/);

    if (! match) return null;

    let hours = Number(match[1]);
    const minutes = Number(match[2] ?? 0);
    const meridiem = match[3];

    if (minutes > 59) return null;

    if (meridiem) {
        if (hours < 1 || hours > 12) return null;
        hours = (hours % 12) + (meridiem === 'p' ? 12 : 0);
    } else if (hours > 23) {
        return null;
    }

    return `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
}

/** "18:30" → "6:30 PM". Anything that isn't "HH:MM" comes back unchanged. */
export function formatTime(value) {
    const match = String(value ?? '').match(/^(\d{2}):(\d{2})$/);

    if (! match) return value ?? '';

    const hours = Number(match[1]);

    return `${hours % 12 || 12}:${match[2]} ${hours < 12 ? 'AM' : 'PM'}`;
}

document.addEventListener('alpine:init', () => {
    /**
     * A time field people can type into freely. The text box keeps what they typed; the
     * Livewire property gets "HH:MM" when the text reads as a time, or the raw text when it
     * doesn't, so the server can say what's wrong.
     */
    window.Alpine.data('timeInput', (model) => ({
        value: model,
        text: '',
        unreadable: false,

        init() {
            this.text = formatTime(this.value);
            this.$watch('value', (value) => {
                if (document.activeElement !== this.$refs.input) {
                    this.text = formatTime(value);
                }
            });
        },

        typed() {
            const parsed = parseTime(this.text);
            this.unreadable = this.text.trim() !== '' && parsed === null;
            this.value = parsed ?? this.text.trim();
        },

        tidy() {
            this.typed();
            if (! this.unreadable) {
                this.text = formatTime(this.value);
            }
        },
    }));

    /**
     * A native date field that looks empty when it is empty (Safari shows today's date and
     * Chrome shows mm/dd/yyyy in the same color as a real value), and that notices a date
     * that's only partly typed, which the browser otherwise reports as no date at all.
     */
    window.Alpine.data('dateInput', () => ({
        empty: true,
        partial: false,

        init() {
            this.sync();
            this.$nextTick(() => this.sync());
        },

        sync() {
            const input = this.$refs.input;
            this.partial = input.validity.badInput;
            this.empty = input.value === '' && ! this.partial;
        },
    }));
});

/**
 * When any modal closes, put its forms back to blank in the browser too. Livewire only
 * rewrites an input when its property changes, so text the browser autofilled (or a value
 * that was typed but never sent) would otherwise linger into the next opening. Each modal's
 * Livewire component resets its own properties with wire:close.
 */
document.addEventListener('close', (event) => {
    if (event.target instanceof HTMLDialogElement && event.target.matches('[data-modal]')) {
        event.target.querySelectorAll('form').forEach((form) => form.reset());
    }
}, true);

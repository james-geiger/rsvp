<?php

use App\Enums\GuestStatus;
use App\Livewire\Forms\EventForm;
use App\Models\Event;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new class extends Component {
    use WithFileUploads;

    #[Locked]
    public ?Event $event = null;

    public EventForm $form;

    public ?TemporaryUploadedFile $cover = null;

    public bool $removeCover = false;

    public function mount(?Event $event = null): void
    {
        if ($event?->exists) {
            $this->authorize('update', $event);
            $this->event = $event->load('questions');
        } else {
            $this->event = null;
        }

        $this->form->setEvent($this->event);
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function counts(): array
    {
        return $this->event?->statusCounts() ?? [];
    }

    public function updatedCover(): void
    {
        $this->validate(['cover' => ['image', 'max:5120']], [
            'cover.image' => __('The cover must be an image file (JPG, PNG, GIF or WebP).'),
            'cover.max' => __('The cover image must be 5 MB or smaller.'),
        ]);
        $this->removeCover = false;
    }

    public function clearCover(): void
    {
        $this->cover = null;
        $this->removeCover = true;
    }

    public function addQuestion(): void
    {
        $this->form->addQuestion();
    }

    public function removeQuestion(int $index): void
    {
        $this->form->removeQuestion($index);
    }

    public function moveQuestion(int $index, int $direction): void
    {
        $this->form->moveQuestion($index, $direction);
    }

    public function save(): void
    {
        if ($this->event) {
            $this->authorize('update', $this->event);
        }

        try {
            $this->validate(['cover' => ['nullable', 'image', 'max:5120']], [
                'cover.image' => __('The cover must be an image file (JPG, PNG, GIF or WebP).'),
                'cover.max' => __('The cover image must be 5 MB or smaller.'),
            ]);

            $event = $this->form->save(Auth::user());
        } catch (ValidationException $e) {
            $this->dispatch('event-form-invalid');

            throw $e;
        }

        if ($this->cover || $this->removeCover) {
            if ($event->cover_image_path) {
                Storage::disk('public')->delete($event->cover_image_path);
            }

            $event->update(['cover_image_path' => $this->cover?->store('covers', 'public')]);
        }

        Flux::toast(variant: 'success', text: $this->event ? __('Event saved.') : __('Event created.'));

        $this->redirectRoute('events.show', $event, navigate: true);
    }

    public function render()
    {
        return $this->view()->title($this->event ? __('Edit :title', ['title' => $this->event->title]) : __('New event'));
    }
}; ?>

<div class="mx-auto w-full max-w-3xl">
    <form wire:submit="save" class="space-y-10" novalidate
          x-data
          x-on:event-form-invalid.window="setTimeout(() => $refs.errors?.scrollIntoView({ behavior: 'smooth', block: 'center' }))"
          x-on:submit.capture="const partial = $el.querySelector('input[data-partial]'); if (partial) { $event.preventDefault(); $event.stopImmediatePropagation(); partial.focus() }"
          x-init="if (! $wire.form.timezone || $wire.form.timezone === 'UTC') { $wire.form.timezone = Intl.DateTimeFormat().resolvedOptions().timeZone }">
        <div class="flex items-center justify-between gap-4">
            <div>
                @if ($event)
                    <flux:link :href="route('events.show', $event)" wire:navigate class="text-sm" variant="subtle">&larr; {{ $event->title }}</flux:link>
                @endif
                <flux:heading size="xl" level="1">{{ $event ? __('Edit event') : __('New event') }}</flux:heading>
            </div>
            <flux:button variant="primary" type="submit">{{ $event ? __('Save') : __('Create event') }}</flux:button>
        </div>

        @if ($errors->any())
            <div x-ref="errors" tabindex="-1">
                <flux:callout variant="danger" icon="exclamation-circle"
                              :heading="trans_choice('Fix this before saving:|Fix these :count things before saving:', count($errors->all()))">
                    <flux:callout.text>
                        <ul class="list-disc space-y-1 ps-5">
                            @foreach (array_unique($errors->all()) as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    </flux:callout.text>
                </flux:callout>
            </div>
        @endif

        {{-- Cover --}}
        <section class="space-y-3">
            <div class="relative overflow-hidden rounded-xl">
                @if ($cover && ! $errors->has('cover'))
                    <img src="{{ $cover->temporaryUrl() }}" alt="" class="aspect-[16/7] w-full object-cover" />
                @elseif ($event?->coverUrl() && ! $removeCover)
                    <img src="{{ $event->coverUrl() }}" alt="" class="aspect-[16/7] w-full object-cover" />
                @else
                    <div class="flex aspect-[16/7] w-full items-center justify-center bg-gradient-to-br from-rose-400 via-fuchsia-500 to-indigo-500">
                        <span class="text-3xl font-semibold text-white/90 drop-shadow">{{ $form->title ?: __('Your event') }}</span>
                    </div>
                @endif

                <div class="absolute bottom-3 end-3 flex gap-2">
                    <label class="inline-flex h-8 cursor-pointer items-center gap-2 rounded-lg bg-white/90 px-3 text-sm font-medium text-zinc-800 shadow-sm backdrop-blur hover:bg-white dark:bg-zinc-800/90 dark:text-white">
                        <flux:icon.photo variant="micro" />
                        {{ __('Choose cover') }}
                        <input type="file" wire:model="cover" accept="image/*" class="sr-only" />
                    </label>
                    @if ($cover || ($event?->cover_image_path && ! $removeCover))
                        <flux:button size="sm" icon="x-mark" wire:click="clearCover" :aria-label="__('Remove cover')" />
                    @endif
                </div>
                <div wire:loading wire:target="cover" class="absolute inset-0 flex items-center justify-center bg-black/30">
                    <flux:icon.loading class="text-white" />
                </div>
            </div>
            <flux:error name="cover" />
        </section>

        {{-- Details --}}
        <section class="space-y-6">
            <flux:input wire:model.live.debounce.400ms="form.title" :label="__('Title')" autofocus />
            <flux:textarea wire:model="form.description" :label="__('Description')" rows="4" :placeholder="__('What should guests know?')" />

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <x-date-input model="form.start_date" :label="__('Date')" />
                <x-time-input model="form.start_time" :label="__('Starts')" />
                <x-date-input model="form.end_date" :label="__('End date')" :badge="__('Optional')" />
                <x-time-input model="form.end_time" :label="__('Ends')" :badge="__('Optional')" />
            </div>

            <flux:select wire:model="form.timezone" :label="__('Time zone')">
                @foreach (DateTimeZone::listIdentifiers() as $tz)
                    <flux:select.option :value="$tz">{{ str_replace('_', ' ', $tz) }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <flux:input wire:model="form.location_name" :label="__('Place')" :placeholder="__('The Garden Room')" />
                <flux:input wire:model="form.location_address" :label="__('Address')" :placeholder="__('123 Main St, Springfield')" />
            </div>

            <flux:radio.group wire:model="form.state" :label="__('Status')" variant="segmented">
                <flux:radio value="draft" :label="__('Draft')" />
                <flux:radio value="published" :label="__('Published')" />
                <flux:radio value="cancelled" :label="__('Cancelled')" />
            </flux:radio.group>
        </section>

        <flux:separator />

        {{-- RSVP settings --}}
        <section class="space-y-8">
            <div>
                <flux:heading size="lg">{{ __('RSVP settings') }}</flux:heading>
                <flux:text>{{ __('Choose what guests can answer and what you want to know about each person.') }}</flux:text>
            </div>

            <flux:fieldset>
                <flux:legend>{{ __('Who can reply') }}</flux:legend>

                <flux:radio.group wire:model.live="form.access" class="mt-3">
                    <flux:radio value="invite_only" :label="__('Invited guests only')"
                                :description="__('Guests reply from their invitation. Anyone else who opens the shared link can\'t reply.')" />
                    <flux:radio value="open" :label="__('Anyone with the link')"
                                :description="__('People can reply from the shared link by entering their name, without an invitation.')" />
                </flux:radio.group>

                @if ($form->access === 'invite_only')
                    <div class="mt-6 border-t border-zinc-200 pt-5 dark:border-zinc-700">
                        <flux:switch wire:model="form.details_public" align="left"
                                     :label="__('Show event details on the shared link')"
                                     :description="__('When off, the shared link shows only the title and host. Guests see the date, place and description once they find their invitation.')" />
                    </div>
                @endif
            </flux:fieldset>

            <flux:fieldset>
                <flux:legend>{{ __('Response options') }}</flux:legend>
                <flux:description>{{ __('Turn off the answers you don\'t want to offer, and rename the ones you do.') }}</flux:description>

                <div class="mt-4 space-y-3">
                    @foreach (GuestStatus::offerable() as $status)
                        <div class="flex items-center gap-4" wire:key="option-{{ $status->value }}">
                            <flux:switch wire:model.live="form.response_options.{{ $status->value }}.enabled" :aria-label="$status->defaultLabel()" />
                            <flux:input wire:model.live.debounce.300ms="form.response_options.{{ $status->value }}.label"
                                        :disabled="! $form->response_options[$status->value]['enabled']"
                                        :placeholder="$status->defaultLabel()" class="max-w-xs" />
                            <x-chip :color="$status->color()" class="{{ $form->response_options[$status->value]['enabled'] ? '' : 'opacity-40' }}">
                                {{ $form->response_options[$status->value]['label'] ?: $status->defaultLabel() }}
                            </x-chip>
                        </div>
                        @if (! $form->response_options[$status->value]['enabled'] && ($this->counts[$status->value] ?? 0) > 0)
                            <flux:text size="sm" class="ms-14 text-amber-600 dark:text-amber-400">
                                {{ trans_choice(':count guest already chose this. They keep that answer until they change it.|:count guests already chose this. They keep that answer until they change it.', $this->counts[$status->value]) }}
                            </flux:text>
                        @endif
                    @endforeach
                </div>
                <flux:error name="form.response_options" />
            </flux:fieldset>

            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                <x-extra-guests-input model="form.default_extra_guests" unlimited-model="form.unlimited_extra_guests"
                                      :unlimited="$form->unlimited_extra_guests"
                                      :label="__('Extra guests per invitation')"
                                      :description="__('How many unnamed guests each household may add. You can change this per household.')" />
                <x-date-input model="form.rsvp_deadline" :label="__('Reply by')" :badge="__('Optional')"
                              :description="__('Guests can\'t change their answer after this day.')" />
            </div>

            <flux:switch wire:model="form.show_guest_list" :label="__('Show the guest list to guests')" align="left"
                         :description="__('Guests will see who else is going.')" />

            <flux:fieldset>
                <flux:legend>{{ __('Questions for each guest') }}</flux:legend>
                <flux:description>{{ __('Optional, asked of every attending guest — for example dietary needs or a meal choice.') }}</flux:description>

                <div class="mt-4 space-y-4">
                    @foreach ($form->questions as $i => $question)
                        <div class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" wire:key="question-{{ $question['id'] ?? 'new-'.$i }}">
                            <div class="flex items-start gap-3">
                                <div class="grid min-w-0 flex-1 grid-cols-1 gap-3 sm:grid-cols-[1fr_10rem]">
                                    <flux:input wire:model="form.questions.{{ $i }}.label" :placeholder="__('Question')" :aria-label="__('Question')" />
                                    <flux:select wire:model.live="form.questions.{{ $i }}.type" :aria-label="__('Answer type')">
                                        <flux:select.option value="text">{{ __('Short answer') }}</flux:select.option>
                                        <flux:select.option value="textarea">{{ __('Long answer') }}</flux:select.option>
                                        <flux:select.option value="select">{{ __('Choice') }}</flux:select.option>
                                        <flux:select.option value="checkbox">{{ __('Yes / no') }}</flux:select.option>
                                    </flux:select>
                                </div>
                                <div class="flex">
                                    <flux:button size="sm" variant="ghost" icon="chevron-up" wire:click="moveQuestion({{ $i }}, -1)" :disabled="$i === 0" :aria-label="__('Move up')" />
                                    <flux:button size="sm" variant="ghost" icon="chevron-down" wire:click="moveQuestion({{ $i }}, 1)" :disabled="$i === count($form->questions) - 1" :aria-label="__('Move down')" />
                                    @if ($question['id'])
                                        <flux:button size="sm" variant="ghost" icon="trash" wire:click="removeQuestion({{ $i }})"
                                                     wire:confirm="{{ __('Remove this question? Answers already given are deleted when you save.') }}" :aria-label="__('Remove question')" />
                                    @else
                                        <flux:button size="sm" variant="ghost" icon="trash" wire:click="removeQuestion({{ $i }})" :aria-label="__('Remove question')" />
                                    @endif
                                </div>
                            </div>

                            @if ($question['type'] === 'select')
                                <flux:input wire:model="form.questions.{{ $i }}.options" :placeholder="__('Chicken, Fish, Vegetarian')" :description="__('Choices, separated by commas')" />
                            @endif

                            <div class="flex flex-wrap items-center gap-4">
                                <flux:input wire:model="form.questions.{{ $i }}.help_text" :placeholder="__('Hint for guests (optional)')" class="min-w-0 flex-1" size="sm" />
                                <flux:checkbox wire:model="form.questions.{{ $i }}.required" :label="__('Required')" />
                            </div>
                            <flux:error name="form.questions.{{ $i }}.label" />
                            <flux:error name="form.questions.{{ $i }}.options" />
                        </div>
                    @endforeach

                    @if (count($form->questions) < 10)
                        <flux:button size="sm" icon="plus" wire:click="addQuestion">{{ __('Add a question') }}</flux:button>
                    @endif
                </div>
            </flux:fieldset>
        </section>

        <div class="flex justify-end gap-3 border-t border-zinc-200 pt-6 dark:border-zinc-700">
            <flux:button :href="$event ? route('events.show', $event) : route('events.index')" wire:navigate variant="ghost">{{ __('Cancel') }}</flux:button>
            <flux:button variant="primary" type="submit">{{ $event ? __('Save') : __('Create event') }}</flux:button>
        </div>
    </form>
</div>

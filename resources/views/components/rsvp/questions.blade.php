@props(['questions', 'prefix'])

<div class="space-y-4 border-t border-zinc-100 pt-4 dark:border-zinc-800">
    @foreach ($questions as $question)
        @php $field = $prefix.'.'.$question->id; @endphp
        <div wire:key="{{ $field }}">
            @switch($question->type)
                @case(\App\Enums\QuestionType::Textarea)
                    <flux:textarea wire:model="{{ $field }}" rows="2" :label="$question->label" :description="$question->help_text"
                                   :badge="$question->required ? __('Required') : null" />
                    @break
                @case(\App\Enums\QuestionType::Select)
                    <flux:select wire:model="{{ $field }}" :label="$question->label" :description="$question->help_text"
                                 :badge="$question->required ? __('Required') : null" :placeholder="__('Choose…')">
                        @foreach ($question->options ?? [] as $option)
                            <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @break
                @case(\App\Enums\QuestionType::Checkbox)
                    <flux:checkbox wire:model="{{ $field }}" :label="$question->label" :description="$question->help_text" />
                    @break
                @default
                    <flux:input wire:model="{{ $field }}" :label="$question->label" :description="$question->help_text"
                                :badge="$question->required ? __('Required') : null" />
            @endswitch
        </div>
    @endforeach
</div>

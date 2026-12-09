<?php

namespace App\Livewire\Forms;

use App\Enums\EventAccess;
use App\Enums\EventState;
use App\Enums\GuestStatus;
use App\Enums\QuestionType;
use App\Models\Event;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Form;

class EventForm extends Form
{
    public ?Event $event = null;

    public string $title = '';

    public string $description = '';

    public string $start_date = '';

    public string $start_time = '18:00';

    public string $end_date = '';

    public string $end_time = '';

    public string $timezone = '';

    public string $location_name = '';

    public string $location_address = '';

    public string $state = 'draft';

    public string $access = 'invite_only';

    public bool $details_public = true;

    public string $rsvp_deadline = '';

    /** @var array<string, array{enabled: bool, label: string}> */
    public array $response_options = [];

    public int $default_extra_guests = 0;

    public bool $unlimited_extra_guests = false;

    public bool $show_guest_list = false;

    /** @var array<int, array{id: int|null, label: string, type: string, options: string, required: bool, help_text: string}> */
    public array $questions = [];

    public function setEvent(?Event $event): void
    {
        $this->event = $event;
        $this->timezone = $event->timezone ?? config('app.timezone');
        $this->response_options = [];

        foreach (GuestStatus::offerable() as $status) {
            $this->response_options[$status->value] = [
                'enabled' => $event ? $event->offers($status) : true,
                'label' => $event ? $event->labelFor($status) : $status->defaultLabel(),
            ];
        }

        if ($event === null) {
            return;
        }

        $start = $event->localStartsAt();
        $end = $event->localEndsAt();

        $this->title = $event->title;
        $this->description = (string) $event->description;
        $this->start_date = $start->format('Y-m-d');
        $this->start_time = $start->format('H:i');
        $this->end_date = $end?->format('Y-m-d') ?? '';
        $this->end_time = $end?->format('H:i') ?? '';
        $this->location_name = (string) $event->location_name;
        $this->location_address = (string) $event->location_address;
        $this->state = $event->state->value;
        $this->access = $event->access->value;
        $this->details_public = $event->details_public;
        $this->rsvp_deadline = $event->rsvp_deadline?->setTimezone($event->timezone)->format('Y-m-d') ?? '';
        $this->default_extra_guests = $event->default_extra_guests ?? 1;
        $this->unlimited_extra_guests = $event->default_extra_guests === null;
        $this->show_guest_list = $event->show_guest_list;
        $this->questions = $event->questions->map(fn ($q) => [
            'id' => $q->id,
            'label' => $q->label,
            'type' => $q->type->value,
            'options' => implode(', ', $q->options ?? []),
            'required' => $q->required,
            'help_text' => (string) $q->help_text,
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'required_with:end_time'],
            'end_time' => ['nullable', 'date_format:H:i', 'required_with:end_date'],
            'timezone' => ['required', Rule::in(DateTimeZone::listIdentifiers())],
            'location_name' => ['nullable', 'string', 'max:255'],
            'location_address' => ['nullable', 'string', 'max:255'],
            'state' => ['required', Rule::enum(EventState::class)],
            'access' => ['required', Rule::enum(EventAccess::class)],
            'details_public' => ['boolean'],
            'rsvp_deadline' => ['nullable', 'date_format:Y-m-d'],
            'response_options' => ['array'],
            'response_options.*.enabled' => ['boolean'],
            'response_options.*.label' => ['required_if_accepted:response_options.*.enabled', 'nullable', 'string', 'max:40'],
            'default_extra_guests' => ['integer', 'min:0', 'max:20'],
            'unlimited_extra_guests' => ['boolean'],
            'show_guest_list' => ['boolean'],
            'questions' => ['array', 'max:10'],
            'questions.*.label' => ['required', 'string', 'max:120'],
            'questions.*.type' => ['required', Rule::enum(QuestionType::class)],
            'questions.*.options' => ['nullable', 'string', 'max:1000', 'required_if:questions.*.type,select'],
            'questions.*.required' => ['boolean'],
            'questions.*.help_text' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'start_date' => 'date',
            'start_time' => 'start time',
            'end_date' => 'end date',
            'end_time' => 'end time',
            'rsvp_deadline' => 'reply-by date',
            'location_name' => 'place',
            'location_address' => 'address',
            'default_extra_guests' => 'extra guests',
            'questions.*.label' => 'question',
            'questions.*.options' => 'choices',
            'response_options.*.label' => 'label',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'title.required' => 'Give your event a title.',
            'start_date.required' => 'Choose the date of your event.',
            'start_date.date_format' => 'Enter the event date as a full date.',
            'start_time.required' => 'Enter a start time, like 6:30 PM.',
            'start_time.date_format' => 'Enter the start time like 6:30 PM.',
            'end_date.required_with' => 'Choose an end date to go with the end time, or clear the end time.',
            'end_date.date_format' => 'Enter the end date as a full date.',
            'end_time.required_with' => 'Enter an end time to go with the end date, or clear the end date.',
            'end_time.date_format' => 'Enter the end time like 9:00 PM.',
            'timezone.required' => 'Choose a time zone.',
            'timezone.in' => 'Choose a time zone from the list.',
            'rsvp_deadline.date_format' => 'Enter the reply-by date as a full date.',
            'response_options.*.label.required_if_accepted' => 'Give each response you offer a label.',
            'default_extra_guests.min' => 'Extra guests can\'t be fewer than 0.',
            'default_extra_guests.max' => 'Allow at most 20 extra guests, or choose unlimited.',
            'questions.*.label.required' => 'Each question needs some text. Write one or remove the empty question.',
            'questions.*.options.required_if' => 'List the choices, separated by commas.',
        ];
    }

    /**
     * Checks that span several fields.
     *
     * @throws ValidationException
     */
    private function validateCrossFieldRules(): void
    {
        $errors = [];

        if (! collect($this->response_options)->contains(fn ($o) => $o['enabled'])) {
            $errors['form.response_options'] = 'Offer at least one response.';
        }

        $start = $this->startsAt();
        $end = $this->end_date !== '' ? $this->parseLocal($this->end_date, $this->end_time) : null;

        if ($start !== null && $end !== null && $end->lessThanOrEqualTo($start)) {
            $errors['form.end_time'] = 'The end must be after the start.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function addQuestion(): void
    {
        $this->questions[] = ['id' => null, 'label' => '', 'type' => 'text', 'options' => '', 'required' => false, 'help_text' => ''];
    }

    public function removeQuestion(int $index): void
    {
        unset($this->questions[$index]);
        $this->questions = array_values($this->questions);
    }

    public function moveQuestion(int $index, int $direction): void
    {
        $target = $index + $direction;

        if (! isset($this->questions[$index], $this->questions[$target])) {
            return;
        }

        [$this->questions[$index], $this->questions[$target]] = [$this->questions[$target], $this->questions[$index]];
    }

    public function save(User $host): Event
    {
        $this->validate();
        $this->validateCrossFieldRules();

        return DB::transaction(function () use ($host): Event {
            $event = $this->event ?? $host->events()->make();

            $event->fill([
                'title' => $this->title,
                'description' => $this->description ?: null,
                'starts_at' => $this->startsAt()?->utc(),
                'ends_at' => $this->end_date !== '' ? $this->parseLocal($this->end_date, $this->end_time)?->utc() : null,
                'timezone' => $this->timezone,
                'location_name' => $this->location_name ?: null,
                'location_address' => $this->location_address ?: null,
                'state' => $this->state,
                'access' => $this->access,
                'details_public' => $this->details_public,
                'rsvp_deadline' => $this->rsvp_deadline !== ''
                    ? CarbonImmutable::parse($this->rsvp_deadline, $this->timezone)->endOfDay()->utc()
                    : null,
                'response_options' => $this->responseOptionsForStorage(),
                'default_extra_guests' => $this->unlimited_extra_guests ? null : $this->default_extra_guests,
                'show_guest_list' => $this->show_guest_list,
            ]);
            $event->save();

            $this->syncQuestions($event);
            $this->setEvent($event->load('questions'));

            return $event;
        });
    }

    /**
     * @return list<array{status: string, label: string}>
     */
    private function responseOptionsForStorage(): array
    {
        $options = [];

        foreach (GuestStatus::offerable() as $status) {
            $option = $this->response_options[$status->value] ?? null;

            if ($option !== null && $option['enabled']) {
                $options[] = ['status' => $status->value, 'label' => trim($option['label']) ?: $status->defaultLabel()];
            }
        }

        return $options;
    }

    private function syncQuestions(Event $event): void
    {
        $keep = [];

        foreach ($this->questions as $position => $row) {
            $attributes = [
                'position' => $position,
                'label' => trim($row['label']),
                'type' => $row['type'],
                'options' => $row['type'] === 'select'
                    ? collect(explode(',', $row['options']))->map(fn ($o) => trim($o))->filter()->unique()->values()->all()
                    : null,
                'required' => $row['required'],
                'help_text' => trim($row['help_text']) ?: null,
            ];

            $question = $row['id'] ? $event->questions()->find($row['id']) : null;
            $question ??= $event->questions()->make();
            $question->fill($attributes)->save();
            $keep[] = $question->id;
        }

        $event->questions()->whereNotIn('id', $keep)->delete();
    }

    private function startsAt(): ?CarbonImmutable
    {
        return $this->parseLocal($this->start_date, $this->start_time);
    }

    private function parseLocal(string $date, string $time): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::createFromFormat('Y-m-d H:i', "$date $time", $this->timezone ?: 'UTC') ?: null;
        } catch (\Throwable) {
            return null;
        }
    }
}

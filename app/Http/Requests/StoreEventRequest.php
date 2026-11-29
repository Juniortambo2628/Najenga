<?php

namespace App\Http\Requests;

use App\Models\CalendarEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A meeting, site visit or flight: a day, and times unless it is all day,
 * entered in the display timezone.
 */
class StoreEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'project_id' => [$this->isMethod('post') ? 'required' : 'prohibited', 'integer', 'exists:projects,id'],
            'title' => ['required', 'string', 'max:191'],
            'kind' => ['sometimes', Rule::in(CalendarEvent::KINDS)],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:191'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'starts_time' => ['nullable', 'date_format:H:i'],
            'ends_time' => ['nullable', 'date_format:H:i'],
            'all_day' => ['sometimes', 'boolean'],
            'attendee_ids' => ['sometimes', 'array', 'max:100'],
            'attendee_ids.*' => ['integer', 'exists:users,id'],
            'reminders' => ['sometimes', 'nullable', 'array', 'max:3'],
            'reminders.*' => ['integer', 'min:0', 'max:20160'],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Give it a name.',
            'starts_on.required' => 'Pick the day.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            if (! $this->boolean('all_day') && ! $this->filled('starts_time')) {
                $v->errors()->add('starts_time', 'Pick a start time, or make it all day.');
            }
            if ($this->filled('starts_time') && $this->filled('ends_time') && $this->input('ends_time') <= $this->input('starts_time')) {
                $v->errors()->add('ends_time', 'It has to end after it starts.');
            }
        });
    }

    /** @return array{starts_at: CarbonImmutable, ends_at: ?CarbonImmutable, all_day: bool} in UTC */
    public function times(): array
    {
        $tz = config('app.display_timezone');
        $day = $this->input('starts_on');
        if ($this->boolean('all_day')) {
            return ['starts_at' => CarbonImmutable::parse($day, $tz)->utc(), 'ends_at' => null, 'all_day' => true];
        }

        return [
            'starts_at' => CarbonImmutable::parse($day . ' ' . $this->input('starts_time'), $tz)->utc(),
            'ends_at' => $this->filled('ends_time') ? CarbonImmutable::parse($day . ' ' . $this->input('ends_time'), $tz)->utc() : null,
            'all_day' => false,
        ];
    }
}

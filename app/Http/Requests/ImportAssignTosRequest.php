<?php

namespace App\Http\Requests;

use App\Rules\IsValidPeriodOfTime;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportAssignTosRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $rules = [
            'assignment_id' => ['required', Rule::exists('assignments', 'id')->where('course_id', $this->route('course')->id)],
            'shifting_method' => ['required', Rule::in(['none', 'period of time', 'first open date'])]
        ];
        if ($this->input('shifting_method') === 'period of time') {
            $rules['shift_by'] = ['required', function ($attribute, $value, $fail) {
                if (!(new IsValidPeriodOfTime(true))->passes($attribute, $value)) {
                    $fail($this->messages()['shift_by.required']);
                }
            }];
        }
        if ($this->input('shifting_method') === 'first open date') {
            $rules['open_date'] = 'required|date_format:Y-m-d';
            $rules['open_time'] = 'required|date_format:g:i A';
        }
        return $rules;
    }

    public function messages()
    {
        $open_time = 'The first open time should be a valid time such as 9:00 AM.';
        return ['assignment_id.required' => 'Please choose an assignment to import from.',
            'assignment_id.exists' => 'That assignment is not in this course.',
            'shift_by.required' => 'Shift by should be a valid period of time such as 7 days or -1 week.',
            'open_date.required' => 'Please choose the first open date.',
            'open_date.date_format' => 'Please choose a valid first open date.',
            'open_time.required' => $open_time,
            'open_time.date_format' => $open_time];
    }
}

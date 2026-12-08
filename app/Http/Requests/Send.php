<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class Send extends FormRequest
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
            'subject' => 'required',
            'text' => 'required'
        ];
        if ($this->type === 'contact_grader') {
            //a student can send their grader just a file
            $rules['text'] = 'required_without:attachment|nullable|string|max:5000';
            $rules['attachment'] = 'nullable|array';
            $rules['attachment.s3_key'] = 'required_with:attachment|string|max:255';
            $rules['attachment.filename'] = 'required_with:attachment|string|max:255';
        }
        if ($this->type !== 'contact_grader'){
            $rules['email'] = 'email';
            $rules['name'] = 'required';
        }
        if ($this->subject === 'Request Instructor Access Code') {
            $rules['school'] = 'required';
        }
        return $rules;

    }
}

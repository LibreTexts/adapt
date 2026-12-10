<?php

namespace App\Http\Requests;


use App\Assignment;
use App\AutoRelease;
use App\Course;
use App\Rules\HasNoRandomizedAssignmentQuestions;
use App\Rules\IsNotClickerAssessment;
use App\Rules\IsNotOpenOrNoSubmissions;
use App\Rules\IsPositiveInteger;
use App\Rules\isValidDefaultCompletionScoringType;
use App\Rules\IsValidFlashcardSettings;
use App\Rules\IsValidHintPenalty;
use App\Rules\IsValidNumberOfAllowedAttempts;
use App\Rules\IsValidNumberOfAllowedAttemptsPenalty;
use App\Rules\IsValidPeriodOfTime;
use App\Rules\IsADateLaterThan;
use App\Rules\IsValidAssesmentTypeForScoringType;
use App\Rules\SubmittedWorkFormatRule;
use App\Rules\TimeLimitCannotBeChangedOnceStarted;
use Illuminate\Foundation\Http\FormRequest;
use App\Helpers\SubmittedWorkScope;
use App\Helpers\AssignmentThrottle;
use Illuminate\Validation\Rule;


class StoreAssignmentProperties extends FormRequest
{


    /**
     * @var mixed
     */
    private $instructions;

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
     * Clear flashcard_settings when the assessment type is not flashcard.
     */
    protected function prepareForValidation(): void
    {
        if ($this->assessment_type !== 'flashcard') {
            $this->merge(['flashcard_settings' => null]);
        }
    }

    /**
     * @param Course $course
     * @return array
     */
    public function rules(Course $course): array
    {

        $formative = ($this->course_id && $course->find($this->course_id)->formative) || $this->formative;
        if ($this->user()->role === 5) {
            $unique = Rule::unique('assignments')
                ->where('course_id', $this->course_id);
            if ($this->route()->getActionMethod() === 'update') {
                $unique->ignore($this->route()->parameters()['assignment']->id);
            }
            $rules['name'] = ['required', 'max:255', $unique];
        } else {
            $rules = [
                'source' => Rule::in(['a', 'x']),
                'scoring_type' => Rule::in(['c', 'p']),
                'late_policy' => Rule::in(['not accepted', 'marked late', 'deduction']),
                'include_in_weighted_average' => Rule::in([0, 1]),
                'instructions' => 'max:10000',
                'default_open_ended_submission_type' => Rule::in(['file', 'scribble', 'rich text', 'audio', 0]),
                'notifications' => Rule::in([0, 1]),
                'formative' => Rule::in([0, 1]),
                'can_contact_instructor_auto_graded' => Rule::in(['always', 'before submission', 'before due date', 'after due date', 'never'])
            ];
            if (!$formative) {
                $rules['can_contact_instructor_auto_graded'] = ['required', Rule::in(['always', 'before submission', 'before due date', 'after due date', 'never'])];
                $rules['assignment_group_id'] = 'required|exists:assignment_groups,id';
                $rules['can_submit_work'] = ['required', Rule::in([0, 1])];
                if ($this->can_submit_work) {
                    $rules['submitted_work_format'] = ['required', new SubmittedWorkFormatRule()];
                    $rules['submitted_work_policy'] = ['required', Rule::in('optional', 'required with auto-approval', 'required with manual approval')];
                    $rules['submitted_work_question_types'] = ['required', 'array', 'min:1'];
                    $rules['submitted_work_question_types.*'] = [Rule::in(SubmittedWorkScope::QUESTION_TYPES)];
                }
                $auto_releases = ['auto_release_shown',
                    'auto_release_show_scores',
                    'auto_release_solutions_released',
                    'auto_release_students_can_view_assignment_statistics'];
                foreach ($auto_releases as $auto_release) {
                    if ($this->late_policy !== 'not accepted'
                        && $auto_release !== 'auto_release_shown'
                        && $this->{$auto_release . "_after"}) {
                        $rules[$auto_release] = 'required';
                    }
                    if ($this->{$auto_release}) {
                        $rules[$auto_release] = ['required', new IsValidPeriodOfTime()];
                        if ($auto_release !== 'auto_release_shown' && $this->late_policy !== 'not accepted') {
                            $rules[$auto_release . "_after"] = 'required';
                        }
                    }

                }
            }
            if ($this->is_template) {

                $unique = Rule::unique('assignment_templates')
                    ->where('user_id', $this->user()->id);
                if ($this->route()->getActionMethod() === 'update') {
                    $unique->ignore($this->route()->parameters()['assignmentTemplate']->id);
                }

                $rules['template_name'] = ['required', 'max:255', $unique];
                $rules['template_description'] = ['required', 'min:5', 'max:255'];
                $rules['assign_to_everyone'] = ['required', Rule::in([0, 1])];

            } else {
                if (!$this->formative && $course->find($this->course_id)->lms) {
                    $rules['lms_grade_passback'] = ['required', Rule::in(['automatic', 'manual'])];
                }
                $unique = Rule::unique('assignments')
                    ->where('course_id', $this->course_id);
                if ($this->route()->getActionMethod() === 'update') {
                    $unique->ignore($this->route()->parameters()['assignment']->id);
                }
                $rules['name'] = ['required', 'max:255', $unique];

            }

            $rules['textbook_url'] = 'nullable|url';

            //File Upload Mode is no longer chosen by the instructor: every delayed assignment lets students
            //upload per question or upload one PDF for multiple questions (stored as 'both').  Older clients may
            //still send a value, so it's accepted but ignored (see AssignmentProperties trait).
            if ($this->assessment_type === 'delayed') {
                $rules['file_upload_mode'] = ['nullable', Rule::in(['compiled_pdf', 'individual_assessment', 'both'])];
            }

            $rules['can_view_hint'] = ['required', Rule::in([0, 1])];
            if ((int)$this->can_view_hint === 1 && !$formative && $this->assessment_type !== 'clicker') {
                $rules['hint_penalty'] = [new IsValidHintPenalty()];
            }

            if ($formative) {
                $this->number_of_allowed_attempts_penalty = 0;
            }
            if (!$formative && in_array($this->assessment_type, ['real time', 'learning tree']) && $this->scoring_type === 'p') {
                $rules['number_of_allowed_attempts'] = ['required',new IsValidNumberOfAllowedAttempts()];
                if ($this->number_of_allowed_attempts !== '1') {
                    $rules['number_of_allowed_attempts_penalty'] = ['required', new IsValidNumberOfAllowedAttemptsPenalty($this->number_of_allowed_attempts)];
                }
                if ($this->assessment_type === 'real time') {
                    $rules['solutions_availability'] = ['required', Rule::in(['automatic', 'manual'])];
                }
            }
            $new_assign_tos = [];
            if (!$this->is_template && !$formative && $this->assessment_type !== 'clicker') {
                foreach ($this->assign_tos as $key => $assign_to) {
                    $new_assign_tos[$key]['available_from'] = "{$assign_to['available_from_date']} {$assign_to['available_from_time']}";
                    $new_assign_tos[$key]['due'] = "{$assign_to['due_date']} {$assign_to['due_time']}";
                    if ($this->late_policy !== 'not accepted') {
                        $rules['final_submission_deadline_' . $key] = new IsADateLaterThan($this->{'due_' . $key}, 'due', 'late policy deadline');
                        $rules['final_submission_deadline_time_' . $key] = 'date_format:g:i A';
                    }
                    $rules['due_' . $key] = new IsADateLaterThan($this->{'available_from_' . $key}, 'available on', 'due');
                    $rules['available_from_date_' . $key] = 'required|date';
                    $rules['available_from_time_' . $key] = 'required|date_format:g:i A';
                    $rules['due_time_' . $key] = 'required|date_format:g:i A';
                    $rules['groups_' . $key] = 'required';
                    // Personal time limit is optional per assign-to group, so
                    // only validate its format/bounds when one was actually set -
                    // no `required` here, unlike the fields above.
                    $rules['time_limit_' . $key] = [];
                    if ($this->{'time_limit_' . $key}) {
                        $rules['time_limit_' . $key][] = new IsValidPeriodOfTime();
                    }
                    // Unlike the format rule above, this has to run even when
                    // the submitted value is empty/absent - removing an
                    // existing time limit is exactly the kind of change this
                    // is meant to block once a real student has started.
                    if (!$this->is_template && $this->route()->getActionMethod() === 'update') {
                        $rules['time_limit_' . $key][] = new TimeLimitCannotBeChangedOnceStarted(
                            $this->route()->parameters()['assignment']->id,
                            $key
                        );
                    }
                }
            }
            switch ($this->source) {
                case('a'):
                    $rules['assessment_type'] = ['required', Rule::in('real time', 'delayed', 'clicker', 'learning tree', 'forge', 'flashcard')];
                    $rules['algorithmic'] = ['required', Rule::in(0, 1)];
                    $rules['points_per_question'] = ['required', Rule::in('number of points', 'question weight')];
                    if ($this->points_per_question === 'number of points') {
                        $rules['default_points_per_question'] = 'numeric|min:0|max:1000';
                    }
                    if ($this->points_per_question === 'question weight') {
                        $rules['total_points'] = ['numeric', 'min:0', 'not_in:0', 'max:1000'];
                        if (!$this->is_template && $this->route()->getActionMethod() === 'update') {
                            $assignment_id = $this->route()->parameters()['assignment']->id;
                            if (abs(Assignment::find($assignment_id)->total_points - $this->total_points) >= PHP_FLOAT_EPSILON) {
                                $rules['total_points'][] = new IsNotOpenOrNoSubmissions($new_assign_tos);
                            }
                        }
                    }
                    //threaded assignments: questions in order (see App\Helpers\AssignmentThrottle)
                    $rules['throttle'] = ['nullable', Rule::in(AssignmentThrottle::PROGRESS, AssignmentThrottle::SUBMISSIONS),
                        function ($attribute, $value, $fail) {
                            if ($value && !in_array($this->assessment_type, AssignmentThrottle::ASSESSMENT_TYPES)) {
                                $fail('Questions can only be required in order for real time, delayed and learning tree assignments.');
                            }
                        }];
                    $rules['throttle_requires_correct'] = ['nullable', Rule::in(0, 1, '0', '1', true, false),
                        function ($attribute, $value, $fail) {
                            if ($this->throttle && (int)$value === 1
                                && !in_array($this->assessment_type, AssignmentThrottle::CORRECT_ASSESSMENT_TYPES)) {
                                $fail('Requiring a correct answer before the next question only works when students see whether they are right: real time or learning tree assignments.');
                            }
                        }];
                    if ((int)($this->randomizations) === 1) {
                        $rules['number_of_randomized_assessments'] = ['required',
                            'integer',
                            'gt:0',
                            new IsNotClickerAssessment($this->assessment_type),
                        ];
                        if (!$this->is_template && $this->route()->getActionMethod() === 'update') {
                            $assignment_id = $this->route()->parameters()['assignment']->id;
                            if (Assignment::find($assignment_id)->number_of_randomized_assessments !== $this->number_of_randomized_assessments) {
                                $rules['number_of_randomized_assessments'][] = new HasNoRandomizedAssignmentQuestions($assignment_id);
                            }
                        }

                    }
                    break;
                case('x'):
                    $rules['external_source_points'] = 'required|integer|min:0|max:65000';
                    break;

            }
            if ($this->assessment_type === 'learning tree') {

                $rules['min_number_of_minutes_in_exposition_node'] = ['required', 'numeric', 'gte:0'];
                $rules['reset_node_after_incorrect_attempt'] = ['required', Rule::in(0, 1)];
                $rules['number_of_successful_paths_for_a_reset'] = ['required', new IsPositiveInteger('Minimum number of successful paths')];

            }
            if ($this->assessment_type === 'clicker') {
                $rules['default_clicker_time_to_submit'] = new IsValidPeriodOfTime();
                $rules['number_of_allowed_attempts'] = ['required',new IsValidNumberOfAllowedAttempts()];
            }
            if ($this->late_policy === 'deduction') {
                //has to be at least one or division by 0 issue in setScoreBasedOnLatePolicy
                //deducting 100% makes no sense!
                $rules['late_deduction_percent'] = 'required|integer|min:1|max:99';
                if (!$this->late_deduction_applied_once) {
                    $rules['late_deduction_application_period'] = new IsValidPeriodOfTime();
                }
            }

            if ($this->scoring_type === 'c') {
                $rules['scoring_type'] = ['required', new isValidAssesmentTypeForScoringType($this->assessment_type)];
                $rules['default_completion_scoring_mode'] = ['required', new isValidDefaultCompletionScoringType($this->completion_split_auto_graded_percentage)];

            }
            if ($this->assessment_type === 'flashcard') {
                $rules['flashcard_settings'] = ['required', new IsValidFlashcardSettings()];
            }
        }
        return $rules;
    }

    /**
     * @return array
     */
    public
    function messages(): array
    {
        $autoRelease = new AutoRelease();
        $messages = $autoRelease->requestMessages();
        if (!$this->is_template) {
            foreach ($this->assign_tos as $key => $assign_to) {
                $messages["groups_$key.required"] = 'The assign to field is required.';
                $messages["available_from_date_$key.required"] = 'This date is required.';
                $messages["available_from_time_$key.required"] = $this->getTimeFormatErrorMessage('available on');
                $messages["available_from_time_$key.date_format"] = $this->getTimeFormatErrorMessage('available on');
                $messages["due_time_$key.required"] = $this->getTimeFormatErrorMessage('due time');
                $messages["due_time_$key.date_format"] = $this->getTimeFormatErrorMessage('due time');
                $messages["final_submission_deadline_time_$key.date_format"] = $this->getTimeFormatErrorMessage('final submission deadline time');
            }
            $messages['name.unique'] = "Assignment names must be unique with a course.";
        } else {
            $messages['template_name.unique'] = "Template names must be unique.";
        }
        $messages['textbook_url.url'] = "The URL should be of the form https://my-textbook-url.com/some-page.";
        return $messages;
    }

    /**
     * @param string $field
     * @return string
     */
    public
    function getTimeFormatErrorMessage(string $field): string
    {
        return "Time for $field needs a valid time such as 9:00 AM.";
    }
}

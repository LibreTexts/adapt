@extends('beautymail::templates.sunny')

@section('content')

  @include ('beautymail::templates.sunny.heading' , [
      'heading' => 'Auto-Release On Hold',
      'level' => 'h1',
  ])

  @include('beautymail::templates.sunny.contentStart')
  <p>Hi {{ $name }},</p>
  <p>
    The auto-release date has passed for the {{ count($assignments) === 1 ? 'assignment' : 'assignments' }} below in
    <strong>{{ $course_name }}</strong>, but there are outstanding ungraded questions. Releasing now would be an
    incomplete picture of the {{ count($assignments) === 1 ? 'assignment' : 'assignments' }}, so ADAPT did not release
    the following:
  </p>
  <table cellpadding="6" cellspacing="0" style="border-collapse: collapse; width: 100%; font-size: 14px;">
    <tr style="background: #f2f2f2; text-align: left;">
      <th>Assignment</th>
      <th>Not released</th>
      <th>Submissions to grade</th>
    </tr>
    @foreach ($assignments as $assignment)
      <tr style="border-top: 1px solid #ddd;">
        <td><a href="{{ $assignment['grading_url'] }}">{{ $assignment['name'] }}</a></td>
        <td>{{ $assignment['items'] }}</td>
        <td>{{ $assignment['num_to_grade'] }}</td>
      </tr>
    @endforeach
  </table>
  <p>
    <strong>What to do:</strong> finish grading, then release {{ count($assignments) === 1 ? 'it' : 'them' }} manually
    from <a href="{{ $assignments_url }}">your assignments page</a> by clicking the orange
    {{ count($assignments) === 1 && strpos($assignments[0]['items'], ' and ') === false ? 'badge' : 'badges' }} under
    Released Status. ADAPT won't release {{ count($assignments) === 1 ? 'it' : 'them' }} automatically once the grading
    is done.
  </p>
  <p>
    <strong>Questions?</strong> Please don't reply to this email. Instead, open a support ticket at
    <a href="https://commons.libretexts.org/support/contact">commons.libretexts.org/support/contact</a>.
  </p>
  <p>-ADAPT support</p>
  @include('beautymail::templates.sunny.contentEnd')

@stop

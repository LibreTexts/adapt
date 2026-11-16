@extends('beautymail::templates.sunny')

@section('content')

  @include ('beautymail::templates.sunny.heading' , [
      'heading' => (count($pending) || count($removed)) ? 'Changes from Canvas Need Your OK' : (count($refused) ? 'Points Changed in Canvas' : 'Due Dates Changed in Canvas'),
      'level' => 'h1',
  ])

  @include('beautymail::templates.sunny.contentStart')
  <p>Hi {{ $name }},</p>

  @if (count($pending))
    <p>
      Someone changed {{ count($pending) === 1 ? 'this' : 'these' }} in Canvas. ADAPT hasn't changed anything yet:
      it waits for you, because ADAPT's settings decide students' access and grades.
    </p>
    <table cellpadding="6" cellspacing="0" style="border-collapse: collapse; width: 100%; font-size: 14px;">
      <tr style="background: #f2f2f2; text-align: left;">
        <th>Assignment</th>
        <th>What changed</th>
        <th>In ADAPT now</th>
        <th>In Canvas</th>
      </tr>
      @foreach ($pending as $change)
        <tr style="border-top: 1px solid #ddd;">
          <td><a href="{{ $change['url'] }}">{{ $change['assignment_name'] }}</a><br><small>{{ $change['course_name'] }}</small></td>
          <td>{{ $change['label'] }}</td>
          <td>{{ $change['adapt'] }}</td>
          <td>{{ $change['canvas'] }}</td>
        </tr>
      @endforeach
    </table>
    <p>
      <strong>What to do:</strong> open the course's assignments in ADAPT (use the links above). For each change,
      choose <strong>Accept</strong> (ADAPT takes Canvas's value) or <strong>Keep ADAPT's</strong> (Canvas is set back
      to match ADAPT). Until you decide, nothing changes in ADAPT. If a new due date would change late penalties,
      ADAPT shows you which students are affected before anything is recalculated.
    </p>
  @endif

  @if (count($removed))
    <p>
      {{ count($removed) === 1 ? 'This student was' : 'These students were' }} removed from the Canvas course but
      {{ count($removed) === 1 ? 'is' : 'are' }} still enrolled in ADAPT:
    </p>
    <ul>
      @foreach ($removed as $student)
        <li><a href="{{ $student['url'] }}">{{ $student['student_name'] }}</a> ({{ $student['course_name'] }})</li>
      @endforeach
    </ul>
    <p>
      Nothing has been changed. On the course's assignments page, choose <strong>Unenroll from ADAPT</strong> (this
      deletes their work in the course) or <strong>Keep in ADAPT</strong>.
    </p>
  @endif

  @if (count($refused))
    <p>
      Points were changed in Canvas, but ADAPT couldn't take them, so ADAPT kept its points and set Canvas back:
    </p>
    <table cellpadding="6" cellspacing="0" style="border-collapse: collapse; width: 100%; font-size: 14px;">
      <tr style="background: #f2f2f2; text-align: left;">
        <th>Assignment</th>
        <th>Canvas was set to</th>
        <th>ADAPT kept</th>
        <th>Why</th>
      </tr>
      @foreach ($refused as $change)
        <tr style="border-top: 1px solid #ddd;">
          <td><a href="{{ $change['url'] }}">{{ $change['assignment_name'] }}</a><br><small>{{ $change['course_name'] }}</small></td>
          <td>{{ $change['canvas'] }}</td>
          <td>{{ $change['adapt'] }}</td>
          <td>{{ $change['reason'] }}</td>
        </tr>
      @endforeach
    </table>
  @endif

  @if (count($assignments))
    <p>
      Due dates you accepted from Canvas changed some students' late penalties for the
      {{ count($assignments) === 1 ? 'assignment' : 'assignments' }} below.
    </p>
    <table cellpadding="6" cellspacing="0" style="border-collapse: collapse; width: 100%; font-size: 14px;">
      <tr style="background: #f2f2f2; text-align: left;">
        <th>Course</th>
        <th>Assignment</th>
        <th>Students affected</th>
      </tr>
      @foreach ($assignments as $assignment)
        <tr style="border-top: 1px solid #ddd;">
          <td>{{ $assignment['course_name'] }}</td>
          <td><a href="{{ $assignment['url'] }}">{{ $assignment['assignment_name'] }}</a></td>
          <td>{{ $assignment['num_students'] }}</td>
        </tr>
      @endforeach
    </table>
    <p>
      To review the changes and decide whether to recalculate those scores, open the course's assignments in ADAPT
      (use the links above). ADAPT will show you each student's current and new score before anything is changed.
    </p>
  @endif

  <p>You'll only get this email once for each change; if something changes in Canvas again, you'll hear from us again.</p>
  <p>-ADAPT support</p>
  @include('beautymail::templates.sunny.contentEnd')

@stop

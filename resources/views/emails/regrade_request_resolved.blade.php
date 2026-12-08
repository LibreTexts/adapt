@extends('beautymail::templates.sunny')

@section('content')

  @include ('beautymail::templates.sunny.heading' , [
      'heading' => $resolved ? 'Your Grader Answered' : 'Your Grader Replied',
      'level' => 'h1',
  ])

  @include('beautymail::templates.sunny.contentStart')

  <p>Hi {{ $student_first_name }},</p>
  @if ($resolved)
    <p>Your message about <strong>Question #{{ $question_number }}</strong> in
      <strong>{{ $assignment_name }}</strong> has been answered.</p>
  @else
    <p>Your grader replied to your message about <strong>Question #{{ $question_number }}</strong> in
      <strong>{{ $assignment_name }}</strong>.</p>
  @endif
  @if ($reply)
    <p><strong>Reply:</strong></p>
    <p style="white-space: pre-wrap;">{{ $reply }}</p>
  @endif
  @if ($has_attachment)
    <p>Your grader attached a file. You can open it with your messages on the question.</p>
  @endif
  @if ($link)
    <p>You can see your score and your messages to your grader on the question, and reply there if you have more to
      say: <a href="{{ $link }}">{{ $link }}</a></p>
  @else
    <p>You can see your score and your messages to your grader on the question, and reply there if you have more to
      say, when you open <strong>{{ $assignment_name }}</strong> from your course.</p>
  @endif
  <p>Replies to this email will not be answered.</p>

  <p>-ADAPT Support</p>
  @include('beautymail::templates.sunny.contentEnd')

@stop

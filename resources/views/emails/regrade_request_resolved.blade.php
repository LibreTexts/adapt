@extends('beautymail::templates.sunny')

@section('content')

  @include ('beautymail::templates.sunny.heading' , [
      'heading' => 'Your Grader Answered',
      'level' => 'h1',
  ])

  @include('beautymail::templates.sunny.contentStart')

  <p>Hi {{ $student_first_name }},</p>
  <p>Your message about <strong>Question #{{ $question_number }}</strong> in
    <strong>{{ $assignment_name }}</strong> has been answered.</p>
  @if ($reply)
    <p><strong>Reply:</strong></p>
    <p style="white-space: pre-wrap;">{{ $reply }}</p>
  @endif
  @if ($link)
    <p>You can see your score and your messages to your grader on the question: <a href="{{ $link }}">{{ $link }}</a></p>
  @else
    <p>You can also see your score and your messages to your grader on the question, when you open
      <strong>{{ $assignment_name }}</strong> from your course.</p>
  @endif
  <p>Replies to this email will not be answered.</p>

  <p>-ADAPT Support</p>
  @include('beautymail::templates.sunny.contentEnd')

@stop

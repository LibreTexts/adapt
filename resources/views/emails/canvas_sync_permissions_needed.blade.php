@extends('beautymail::templates.sunny')

@section('content')

  @include ('beautymail::templates.sunny.heading' , [
      'heading' => 'Canvas Permissions for ADAPT',
      'level' => 'h1',
  ])

  @include('beautymail::templates.sunny.contentStart')
  <p>Hello,</p>
  @if ($instructor_name || $instructor_email)
    <p>
      {{ $instructor_name ?: 'An instructor' }}{{ $instructor_email ? " ($instructor_email)" : '' }}{{ $school_name ? " at $school_name" : '' }}
      tried to turn on ADAPT's two-way sync with Canvas. It keeps
      ADAPT assignments and their Canvas assignments in step (publishing and due dates) and shows ADAPT rubric results
      in Canvas. Canvas refused because ADAPT's <strong>API</strong> developer key doesn't yet allow the Canvas API
      endpoints the sync uses.
    </p>
  @else
    <p>
      ADAPT now offers a two-way sync with Canvas{{ $school_name ? " for $school_name" : '' }}: it keeps ADAPT
      assignments and their Canvas assignments in step (publishing and due dates) and shows ADAPT rubric results in
      Canvas. For your instructors to use it, ADAPT's <strong>API</strong> developer key in your Canvas needs to allow a
      few more Canvas API endpoints.
    </p>
  @endif
  <p><strong>To enable them</strong> (a Canvas admin, about 5 minutes):</p>
  <ol>
    <li>In Canvas ({{ $canvas_url }}), go to <strong>Admin</strong>, choose your root account, then
      <strong>Developer Keys</strong>.</li>
    <li>Edit ADAPT's <strong>API key</strong> (not the LTI key)@if ($api_key_id): the one whose ID, in the
      <strong>Details</strong> column, is <strong>{{ $api_key_id }}</strong>@endif.</li>
    <li>If <strong>Enforce Scopes</strong> is <strong>off</strong>, there's nothing to change: every endpoint is
      already allowed. Please don't turn it on just for this, since that blocks every endpoint not checked, including
      the ones ADAPT already uses.</li>
    <li>If Enforce Scopes is <strong>on</strong>, add the scopes below, in addition to the ones already checked,
      and tick <strong>Allow Include Parameters</strong> (next to the Enforce Scopes toggle). Without it, Canvas leaves
      out the section and student details ADAPT needs.</li>
    <li>Save.</li>
  </ol>
  <p><strong>Finding each one:</strong> type part of its endpoint into the <strong>Search endpoints</strong> box at
    the top right of the scope list (for example <code>overrides</code>, <code>sections</code>,
    <code>group_categories</code> or <code>rubrics</code>) and check the matching endpoint, or open its category below
    with the <strong>›</strong> arrow. Please <strong>don't</strong> check a category's own box or "Read only": those
    select every endpoint in the category, far more than ADAPT needs.</p>
  <p style="color: #a94442;"><strong>Please check the whole path, not just the end.</strong> Canvas lists look-alike
    endpoints side by side, such as <code>/api/v1/<strong>sections/:section_id</strong>/assignments/.../submissions/:user_id</code>
    next to <code>/api/v1/<strong>courses/:course_id</strong>/assignments/.../submissions/:user_id</code>, or
    <code>/api/v1/<strong>accounts/:account_id</strong>/rubrics</code> next to
    <code>/api/v1/<strong>courses/:course_id</strong>/rubrics</code>. Only the exact path below counts; all but two of
    them start with <code>/api/v1/courses/:course_id/</code>.</p>
  <table cellpadding="4" cellspacing="0" style="border-collapse: collapse; width: 100%; font-size: 13px;">
    @foreach ($scopes_by_category as $category => $category_scopes)
      <tr style="background: #f2f2f2;">
        <td colspan="2"><strong>{{ $category }}</strong></td>
      </tr>
      @foreach ($category_scopes as $scope)
        <tr style="border-top: 1px solid #ddd;">
          <td>{{ $scope['name'] }}</td>
          <td style="font-family: monospace; font-size: 12px;">{{ $scope['scope'] }}</td>
        </tr>
      @endforeach
    @endforeach
  </table>
  <p style="font-size: 13px; color: #666;">Newer versions of Canvas also have a <strong>Paste Scopes</strong> option; if yours does,
    you can paste these instead, one per line:</p>
  <pre style="background: #f4f6f9; padding: 8px; font-size: 12px; white-space: pre-wrap; word-break: break-all;">{{ implode("\n", $scopes) }}</pre>
  <p><strong>Optional: creating sections.</strong> ADAPT can also create and rename sections in your instructors'
    Canvas courses, so a section added in ADAPT appears in Canvas too. It never moves students between Canvas
    sections. This is up to you: the sync works the same without it, and ADAPT then only matches its sections with
    the ones already in Canvas. To allow it, also check these two (under <strong>Sections</strong>):</p>
  <table cellpadding="4" cellspacing="0" style="border-collapse: collapse; width: 100%; font-size: 13px;">
    @foreach ($optional_scopes as $scope => $details)
      <tr style="border-top: 1px solid #ddd;">
        <td>{{ $details[1] }}</td>
        <td style="font-family: monospace; font-size: 12px;">{{ $scope }}</td>
      </tr>
    @endforeach
  </table>
  <p style="font-size: 13px; color: #666;">Instructors' Canvas roles also need to allow adding sections (teachers can by
    default). If you leave these two unchecked, nothing else changes.</p>
  <p style="font-size: 13px; color: #666;">Adding these doesn't end anyone's existing connection to ADAPT. Please don't
    remove any of the key's current endpoints: Canvas ends every connection made with a key when one is removed.
    Instructors who turn the sync on are asked once to grant ADAPT the new permissions. It takes them one click.</p>
  <p><strong>When you're done</strong>, ADAPT notices on its own within the hour. To check your setup yourself and let your instructors turn the sync on right away, use this link (no sign-in needed):</p>
  <p>
    <a href="{!! $confirm_url !!}"
       style="display: inline-block; background: #0060bc; color: #ffffff; padding: 6px 14px; border-radius: 4px; text-decoration: none; font-size: 14px;">
      Check my setup
    </a>
  </p>
  <p style="font-size: 13px; color: #666;">
    The page shows which permissions ADAPT still needs, if any, and checks with Canvas when you ask; it works for {{ \App\Mail\CanvasSyncPermissionsNeeded::CONFIRM_LINK_DAYS }} days.
    Instructors who don't use the sync aren't affected either way.
  </p>
  <p>
    <strong>Questions?</strong> Please don't reply to this email. Instead, open a support ticket at
    <a href="https://commons.libretexts.org/support/contact">commons.libretexts.org/support/contact</a>, and mention
    "ADAPT Canvas sync" and {{ $school_name ?: "your school's name" }} so it reaches the right people.
  </p>
  <p>-ADAPT support</p>
  @include('beautymail::templates.sunny.contentEnd')

@stop

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>ADAPT Canvas Sync</title>
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #212529; background: #f4f6f9; margin: 0; }
    .card { max-width: 560px; margin: 64px auto; background: #fff; border-radius: 8px; padding: 32px; box-shadow: 0 1px 4px rgba(0, 0, 0, .1); }
    h1 { font-size: 22px; margin-top: 0; }
    p { line-height: 1.5; }
    .muted { color: #6c757d; font-size: 14px; }
    button { background: #0060bc; color: #fff; border: 0; border-radius: 4px; padding: 6px 14px; font-size: 14px; cursor: pointer; }
    .done { color: #1e7e34; font-weight: 600; }
    .warn { color: #856404; }
    h2 { font-size: 17px; margin-top: 24px; }
    .checklist { list-style: none; padding-left: 0; }
    .checklist > li { margin-bottom: 10px; line-height: 1.5; }
    .checklist ul { margin-top: 6px; }
    .yes { color: #1e7e34; }
    .no { color: #b02a37; }
    .optional { color: #495057; }
    .no ul, .optional ul { color: #212529; }
    button.secondary { background: #fff; color: #0060bc; border: 1px solid #0060bc; }
    form { margin: 16px 0 8px; }
  </style>
</head>
<body>
<div class="card">
  <h1>ADAPT's Canvas Sync{{ $school ? " for $school" : '' }}</h1>
  <p class="muted">Canvas: {{ $canvas_url }}</p>
  @if ($confirmed)
    <p class="done">Thank you! ADAPT's Canvas sync is now available to your instructors.</p>
    <p class="muted">
      If Canvas still refuses ADAPT's sync permissions when an instructor turns it on, ADAPT will let you know by
      email.
    </p>
  @else
    @if ($checked === 'too_soon')
      <p class="muted">ADAPT checked a moment ago. Please wait 30 seconds before checking again.</p>
    @elseif ($checked === \App\Services\Canvas\CanvasScopeProbe::UNKNOWN)
      <p class="warn">Canvas didn't give ADAPT a clear answer just now, so nothing changed. Please try again in a few minutes.</p>
    @elseif ($checked)
      <p class="muted">Just checked with Canvas.</p>
    @endif

    <h2>Your setup</h2>
    <ul class="checklist">
      @if ($ready)
        <li class="yes"><span aria-hidden="true">&#10003;</span> All of the permissions the sync needs are enabled on ADAPT's API key.</li>
      @elseif ($missing)
        <li class="no"><span aria-hidden="true">&#10007;</span> Not done yet. These permissions still need to be enabled on ADAPT's API key:
          <ul>
            @foreach ($missing as $scope)
              <li>{{ $scope_names[$scope] ?? $scope }} <span class="muted">({{ $scope }})</span></li>
            @endforeach
          </ul>
        </li>
      @else
        <li class="no"><span aria-hidden="true">&#10007;</span> Not confirmed yet. Use "Check my setup" once you've enabled the permissions from ADAPT's email.</li>
      @endif
      @if ($sections_allowed === true)
        <li class="yes"><span aria-hidden="true">&#10003;</span> Optional: creating and renaming sections is enabled.</li>
      @elseif ($sections_allowed === false)
        <li class="optional"><span aria-hidden="true">&ndash;</span> Optional: creating and renaming sections isn't enabled. That's fine: instructors then manage sections in Canvas.</li>
      @endif
    </ul>
    @if ($checked_at)
      <p class="muted">Last checked {{ \Carbon\Carbon::parse($checked_at)->diffForHumans() }}.</p>
    @endif

    @if ($ready)
      <p class="done">You're all set. Your instructors can turn on ADAPT's two-way sync.</p>
    @endif
    <form method="post" action="{{ $action }}">
      <input type="hidden" name="action" value="check">
      <button type="submit">Check my setup</button>
    </form>
    <p class="muted">
      ADAPT asks Canvas which permissions its API key allows. Nobody is signed in and nothing is granted. The
      "Allow Include Parameters" setting can't be checked this way; if it's off, ADAPT tells the first instructor
      who syncs.
    </p>
    @if (!$ready && $checked === \App\Services\Canvas\CanvasScopeProbe::UNKNOWN)
      <p>If you're sure you've enabled everything, you can confirm it yourself instead:</p>
      <form method="post" action="{{ $action }}">
        <input type="hidden" name="action" value="confirm">
        <button type="submit" class="secondary">I've enabled the permissions</button>
      </form>
    @endif
  @endif
</div>
</body>
</html>

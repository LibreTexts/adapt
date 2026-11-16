<template>
  <div>
    <p>
      The sync keeps each ADAPT assignment and the Canvas assignment it's linked to the same. ADAPT is in charge:
      its settings decide when students can work and what their grades are, so nothing changes in ADAPT from
      Canvas without your OK (except publishing).
    </p>
    <table class="table table-bordered table-sm small">
      <thead class="thead-light">
        <tr>
          <th scope="col">
            What
          </th>
          <th scope="col">
            Changed in ADAPT
          </th>
          <th scope="col">
            Changed in Canvas
          </th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <th scope="row">
            Shown / published
          </th>
          <td>Copied to Canvas automatically.</td>
          <td>Copied to ADAPT automatically, so students can start (or stop) right away.</td>
        </tr>
        <tr>
          <th scope="row">
            Scores released
          </th>
          <td>
            Students' grades go to Canvas only once you release scores in ADAPT (by hand or with auto-release), so
            they can't see a grade in Canvas before they can in ADAPT. Hiding scores again removes the grades from
            Canvas until you release them, along with students' rubric results. Real-time and learning tree
            assignments always show scores, so their grades go straight away.
          </td>
          <td>
            Not synced: "Hide grades" and "Post grades" in Canvas don't change anything in ADAPT. Release and hide
            scores in ADAPT.
          </td>
        </tr>
        <tr>
          <th scope="row">
            Rubrics
          </th>
          <td>
            Copied to Canvas automatically, one row per question, so students can read the rubric there too. Their
            rubric results follow once scores are released. ADAPT's score is the grade, not the Canvas rubric.
          </td>
          <td>
            Put back: edit rubrics in ADAPT. If the rubric is edited or deleted in Canvas, or set to grade the
            assignment, the next sync puts ADAPT's rubric back and lists it in the sync's Log.
          </td>
        </tr>
        <tr>
          <th scope="row">
            Assignment name
          </th>
          <td>
            Copied to Canvas when you rename the assignment in ADAPT, with "(ADAPT)" added (that's how ADAPT finds its
            assignments in Canvas if a course is linked again). When you save, ADAPT shows you the new Canvas name first.
          </td>
          <td>
            Waits for your OK. Accepting renames the assignment in ADAPT (and its Beta assignments, for an Alpha
            assignment), and Canvas gets "(ADAPT)" added back. A Beta assignment's name comes from its Alpha
            assignment, so a rename in Canvas is set back.
          </td>
        </tr>
        <tr>
          <th scope="row">
            Available-from and due dates
            <div class="font-weight-normal text-muted">
              for everyone, sections, and individual students
            </div>
          </th>
          <td>Copied to Canvas. When you save, ADAPT shows you what will change in Canvas first.</td>
          <td>
            <strong>Waits for your OK.</strong> You'll see a note on this page and get an email summary within the
            hour. Accept it (ADAPT takes Canvas's dates) or keep ADAPT's (Canvas is set back). If a new due date
            changes late penalties, ADAPT shows you which students are affected before anything is recalculated.
          </td>
        </tr>
        <tr>
          <th scope="row">
            Final submission deadline (late work)
          </th>
          <td>
            Not copied: Canvas has nothing like it. Students who submit late in ADAPT are accepted (and penalized) by
            ADAPT's late policy, and the grade goes to Canvas as usual.
          </td>
          <td>
            Not synced: Canvas's "Until" date is left alone. If you set one, students can't open the assignment
            from Canvas after it, even to submit late or review their work in ADAPT.
          </td>
        </tr>
        <tr>
          <th scope="row">
            Points
          </th>
          <td>Copied to Canvas. When you save, ADAPT shows you what will change in Canvas first.</td>
          <td>
            <strong>Waits for your OK</strong>, and can only be taken when it won't quietly change grades:
            <ul class="mb-0 pl-3">
              <li>"Question weight" assignments: when the assignment isn't open (every question and score is scaled, so percentages stay the same). While it's open, the total can't be changed, as in ADAPT's own Properties form.</li>
              <li>"Number of points" assignments: only before any student has submitted (every question is scaled).</li>
            </ul>
            Otherwise ADAPT keeps its points, sets Canvas back, and emails you why.
          </td>
        </tr>
        <tr>
          <th scope="row">
            Which section a student is in
          </th>
          <td>
            Not sent to Canvas: Canvas is where the roster lives, and ADAPT never moves students between Canvas
            sections. ADAPT sections are matched with Canvas sections. If your school allows it and your Canvas role
            can add sections, ADAPT can also create and rename Canvas sections for you (you may be asked to reconnect
            to Canvas once first); otherwise, create any missing section in Canvas first.
          </td>
          <td>
            Students are placed in the ADAPT section matched with their Canvas section automatically, when they first
            open an assignment from Canvas and at every sync. Match sections under "Status and log".
          </td>
        </tr>
        <tr>
          <th scope="row">
            Students who haven't opened ADAPT yet
          </th>
          <td>Their scores are sent to Canvas like everyone else's, even before they open ADAPT from Canvas.</td>
          <td>
            Added to ADAPT from the Canvas roster at the next sync, in their matched section, and marked "Not started
            yet" on the Students page until they open ADAPT.
          </td>
        </tr>
        <tr>
          <th scope="row">
            Students removed from the course
          </th>
          <td>Not sent to Canvas.</td>
          <td>
            <strong>Waits for your OK:</strong> unenroll them from ADAPT (which deletes their work in the course) or
            keep them. Students who are concluded or deactivated in Canvas, as at the end of a term, are left alone.
          </td>
        </tr>
        <tr>
          <th scope="row">
            Grades
          </th>
          <td>Sent to Canvas as always.</td>
          <td>Never copied to ADAPT. ADAPT's scores are the official grades.</td>
        </tr>
        <tr>
          <th scope="row">
            Rubrics
          </th>
          <td>
            Shown on the Canvas assignment once scores are released, one row per question (for students to see
            only; they don't change the Canvas grade).
          </td>
          <td>Never copied to ADAPT.</td>
        </tr>
        <tr>
          <th scope="row">
            Discuss-it groups
          </th>
          <td>Not sent to Canvas.</td>
          <td>Used in ADAPT when you choose a Canvas group set for a Discuss-it question.</td>
        </tr>
      </tbody>
    </table>
    <ul class="small mb-0">
      <li>
        <strong>The first sync</strong>, when you turn the sync on, makes both sides the same. You choose which side
        wins where they differ, after seeing exactly what's different.
      </li>
      <li>
        <strong>Timing:</strong> changes you make in ADAPT go to Canvas right away. ADAPT checks Canvas for changes
        when you open this page, when a student opens an assignment from Canvas, and otherwise once an hour.
        "Sync now" checks straight away.
      </li>
      <li>
        <strong>If both sides change the same thing</strong>, the most recent change wins. If you change something in
        ADAPT while a change from Canvas is waiting for you, ADAPT's change is kept and sent to Canvas.
      </li>
      <li>
        <strong>Everything the sync changes</strong> is listed in the Log, under "Status and log".
      </li>
    </ul>
  </div>
</template>

<script>
export default {
  name: 'CanvasSyncExplanation'
}
</script>

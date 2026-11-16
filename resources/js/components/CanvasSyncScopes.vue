<template>
  <div class="mb-3">
    <p>
      Allow the scopes below. Those marked "Two-way sync" let ADAPT keep ADAPT and Canvas assignments in step
      (publishing and due dates), take Discuss-it groups from Canvas group sets, and show ADAPT rubric results in
      Canvas.
    </p>
    <p>
      If you leave <strong>Enforce Scopes</strong> off, every endpoint is allowed and there's nothing to check. If you
      turn it on, check all of the scopes below, including the "Linking and grades" ones; anything not checked is
      blocked. Also tick <strong>Allow Include Parameters</strong>, next to the Enforce Scopes toggle: without it,
      Canvas leaves out the section and student details ADAPT needs.
    </p>
    <p><strong>How to find each one:</strong></p>
    <ul>
      <li>
        Type part of its endpoint into the <strong>Search endpoints</strong> box at the top right of the scope list
        (for example <code>overrides</code>, <code>sections</code>, <code>group_categories</code> or
        <code>rubrics</code>), then check the endpoint with the same method and path.
      </li>
      <li class="text-danger">
        <strong>Check the whole path, not just the end.</strong> Canvas lists look-alike endpoints side by side, such
        as <code>/api/v1/<strong>sections/:section_id</strong>/assignments/…/submissions/:user_id</code> next to
        <code>/api/v1/<strong>courses/:course_id</strong>/assignments/…/submissions/:user_id</code>, or
        <code>/api/v1/<strong>accounts/:account_id</strong>/rubrics</code> next to
        <code>/api/v1/<strong>courses/:course_id</strong>/rubrics</code>. Only the exact path in the table counts;
        most of them start with <code>/api/v1/courses/:course_id/</code>.
      </li>
      <li>
        Or open its category, listed alphabetically as below, with the <strong>›</strong> arrow next to the category
        name.
      </li>
      <li>
        Don't check a <strong>category's own box</strong> or <strong>Read only</strong>: they select every endpoint in
        the category, far more than ADAPT needs.
      </li>
      <li>Scopes already checked can be left as they are.</li>
    </ul>
    <table class="table table-sm small">
      <thead>
        <tr>
          <th scope="col">Scope</th>
          <th scope="col">Endpoint</th>
          <th scope="col">Used for</th>
        </tr>
      </thead>
      <tbody>
        <template v-for="group in groupedScopes">
          <tr :key="`category-${group.category}`" class="table-active">
            <th colspan="3" scope="colgroup">{{ group.category }}</th>
          </tr>
          <tr v-for="scope in group.scopes" :key="scope.endpoint">
            <td>{{ scope.name }}</td>
            <td><code>{{ scope.endpoint }}</code></td>
            <td>{{ scope.optional ? 'Optional: creating sections' : (scope.sync ? 'Two-way sync' : 'Linking and grades') }}</td>
          </tr>
        </template>
      </tbody>
    </table>
    <p>
      <strong>Optional: creating sections.</strong> The two marked "Optional" let ADAPT create and rename sections in
      instructors' Canvas courses, so a section added in ADAPT appears in Canvas too. ADAPT never moves students
      between Canvas sections. Leave them unchecked if you'd rather not: the sync works the same, ADAPT then only
      matches its sections with the ones already in Canvas.
    </p>
    <p class="small text-muted">
      Newer versions of Canvas also have a <strong>Paste Scopes</strong> option. If yours does, you can paste these
      instead of checking them one by one
      <a href="#" @click.prevent="copyScopes">(copy them, one per line)</a>.
    </p>
  </div>
</template>

<script>
// every scope ADAPT asks for: keep in step with CanvasSyncPermission::BASE_SCOPES, CanvasCourseContext::SYNC_SCOPES
// and the optional CanvasSectionWrite::SCOPES
import { copyText } from '~/helpers/CopyText'

export default {
  name: 'CanvasSyncScopes',
  data: () => ({
    scopes: [
      { category: 'Assignment Groups', name: 'List assignment groups', endpoint: 'GET /api/v1/courses/:course_id/assignment_groups' },
      { category: 'Assignment Groups', name: 'Create an Assignment Group', endpoint: 'POST /api/v1/courses/:course_id/assignment_groups' },
      { category: 'Assignments', name: 'List assignments', endpoint: 'GET /api/v1/courses/:course_id/assignments' },
      { category: 'Assignments', name: 'Create an assignment', endpoint: 'POST /api/v1/courses/:course_id/assignments' },
      { category: 'Assignments', name: 'Edit an assignment', endpoint: 'PUT /api/v1/courses/:course_id/assignments/:id' },
      { category: 'Assignments', name: 'Delete an assignment', endpoint: 'DELETE /api/v1/courses/:course_id/assignments/:id' },
      { category: 'Courses', name: 'List your courses', endpoint: 'GET /api/v1/courses' },
      { category: 'Courses', name: 'Get a single course', endpoint: 'GET /api/v1/courses/:id' },
      { category: 'Assignments', name: 'Get a single assignment', endpoint: 'GET /api/v1/courses/:course_id/assignments/:id', sync: true },
      { category: 'Assignments', name: 'Create an assignment override', endpoint: 'POST /api/v1/courses/:course_id/assignments/:assignment_id/overrides', sync: true },
      { category: 'Assignments', name: 'Update an assignment override', endpoint: 'PUT /api/v1/courses/:course_id/assignments/:assignment_id/overrides/:id', sync: true },
      { category: 'Assignments', name: 'Delete an assignment override', endpoint: 'DELETE /api/v1/courses/:course_id/assignments/:assignment_id/overrides/:id', sync: true },
      { category: 'Sections', name: 'List course sections', endpoint: 'GET /api/v1/courses/:course_id/sections', sync: true },
      { category: 'Courses', name: 'List users in course', endpoint: 'GET /api/v1/courses/:course_id/users', sync: true },
      { category: 'Courses', name: 'Get single user', endpoint: 'GET /api/v1/courses/:course_id/users/:id', sync: true },
      { category: 'Group Categories', name: 'List group categories for a context', endpoint: 'GET /api/v1/courses/:course_id/group_categories', sync: true },
      { category: 'Group Categories', name: 'List groups in group category', endpoint: 'GET /api/v1/group_categories/:group_category_id/groups', sync: true },
      { category: 'Groups', name: "List group's users", endpoint: 'GET /api/v1/groups/:group_id/users', sync: true },
      { category: 'Rubrics', name: 'Get a single rubric', endpoint: 'GET /api/v1/courses/:course_id/rubrics/:id', sync: true },
      { category: 'Rubrics', name: 'Create a single rubric', endpoint: 'POST /api/v1/courses/:course_id/rubrics', sync: true },
      { category: 'Rubrics', name: 'Update a single rubric', endpoint: 'PUT /api/v1/courses/:course_id/rubrics/:id', sync: true },
      { category: 'Submissions', name: 'Grade or comment on a submission', endpoint: 'PUT /api/v1/courses/:course_id/assignments/:assignment_id/submissions/:user_id', sync: true },
      // optional (App\Services\Canvas\CanvasSectionWrite::SCOPES)
      { category: 'Sections', name: 'Create course section', endpoint: 'POST /api/v1/courses/:course_id/sections', sync: true, optional: true },
      { category: 'Sections', name: 'Edit a section', endpoint: 'PUT /api/v1/sections/:id', sync: true, optional: true }
    ]
  }),
  computed: {
    // Canvas lists its categories alphabetically
    groupedScopes () {
      const groups = {}
      for (const scope of this.scopes) {
        (groups[scope.category] = groups[scope.category] || []).push(scope)
      }
      return Object.keys(groups).sort().map(category => ({ category, scopes: groups[category] }))
    },
    // as Canvas writes them: url:GET|/api/v1/...
    scopeBlock () {
      return this.scopes.map(scope => 'url:' + scope.endpoint.replace(' ', '|')).join('\n')
    }
  },
  methods: {
    async copyScopes () {
      try {
        await copyText(this.scopeBlock)
        this.$noty.success('The scopes are copied, one per line.')
      } catch (error) {
        this.$noty.error(`We were not able to copy the scopes: ${error.message}`)
      }
    }
  }
}
</script>


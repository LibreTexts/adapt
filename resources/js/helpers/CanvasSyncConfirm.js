// "This will also change Canvas": before an instructor saves something the two-way Canvas sync copies to Canvas
// (shown, dates, points), they see what will change there and confirm.  Changes ADAPT makes on its own (auto-release)
// aren't asked about.  See App\Services\Canvas\CanvasAssignmentSync.
import axios from 'axios'

const enabledByCourse = {}

/**
 * Whether the course's sync is on (asked once per course per page load).
 */
export async function canvasSyncEnabled (courseId) {
  courseId = +courseId
  if (!courseId) {
    return false
  }
  if (enabledByCourse[courseId] === undefined) {
    try {
      const { data } = await axios.get(`/api/canvas-sync/courses/${courseId}`)
      enabledByCourse[courseId] = data.type === 'success' && Boolean(data.enabled) && Boolean(data.ready) && !data.needs_permission
    } catch (error) {
      enabledByCourse[courseId] = false
    }
  }
  return enabledByCourse[courseId]
}

/**
 * CanvasSyncSettings.vue keeps this current when the switch changes.
 */
export function setCanvasSyncEnabled (courseId, enabled) {
  enabledByCourse[+courseId] = Boolean(enabled)
}

/**
 * The parts of the assignment form the sync copies to Canvas, as they were when the form was opened.
 */
export function canvasSyncSnapshot (form) {
  return JSON.parse(JSON.stringify({
    assign_tos: (form.assign_tos || []).map(assignTo => ({
      groups: groupNames(assignTo),
      available_from: `${assignTo.available_from_date || ''} ${assignTo.available_from_time || ''}`.trim(),
      due: `${assignTo.due_date || ''} ${assignTo.due_time || ''}`.trim()
    })),
    points: formPoints(form),
    name: form.name || ''
  }))
}

function groupNames (assignTo) {
  return (assignTo.groups || []).map(group => group.text).filter(Boolean).sort().join(', ') || 'No one yet'
}

function formPoints (form) {
  if (form.source === 'x') {
    return form.external_source_points
  }
  if (form.points_per_question === 'question weight') {
    return form.total_points
  }
  return null
}

/**
 * A form date and time ('2026-09-03', '9:00 AM') as "Thu, Sep 3, 2026, 9:00 AM".
 */
function friendlyDate (dateTime) {
  const match = /^(\d{4})-(\d{2})-(\d{2})\s*(.*)$/.exec(dateTime || '')
  if (!match) {
    return dateTime || 'None'
  }
  const date = new Date(+match[1], +match[2] - 1, +match[3])
  const day = date.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })
  return match[4] ? `${day}, ${match[4]}` : day
}

/**
 * What saving the form will change in Canvas: [{ what, before, after }], empty if nothing the sync copies changed.
 */
export function canvasChangeLines (before, form) {
  if (!before) {
    return []
  }
  const after = canvasSyncSnapshot(form)
  const rows = []
  const beforeByGroups = {}
  before.assign_tos.forEach(assignTo => { beforeByGroups[assignTo.groups] = assignTo })
  const afterGroups = []
  after.assign_tos.forEach(assignTo => {
    afterGroups.push(assignTo.groups)
    const old = beforeByGroups[assignTo.groups]
    if (!old) {
      rows.push({ what: `Available from (${assignTo.groups})`, before: 'Not assigned', after: friendlyDate(assignTo.available_from) })
      rows.push({ what: `Due (${assignTo.groups})`, before: 'Not assigned', after: friendlyDate(assignTo.due) })
      return
    }
    if (old.available_from !== assignTo.available_from) {
      rows.push({ what: `Available from (${assignTo.groups})`, before: friendlyDate(old.available_from), after: friendlyDate(assignTo.available_from) })
    }
    if (old.due !== assignTo.due) {
      rows.push({ what: `Due (${assignTo.groups})`, before: friendlyDate(old.due), after: friendlyDate(assignTo.due) })
    }
  })
  before.assign_tos.forEach(assignTo => {
    if (!afterGroups.includes(assignTo.groups)) {
      rows.push({ what: assignTo.groups, before: `Due ${friendlyDate(assignTo.due)}`, after: 'Not assigned' })
    }
  })
  if (before.points !== null && after.points !== null && String(+before.points) !== String(+after.points)) {
    rows.push({ what: 'Points', before: String(+before.points), after: String(+after.points) })
  }
  // names only go from ADAPT to Canvas, with " (ADAPT)" added (CanvasAPI::addADAPT)
  if (before.name !== undefined && after.name && before.name.trim() !== after.name.trim()) {
    rows.push({
      what: 'Name in Canvas',
      before: canvasName(before.name),
      after: canvasName(after.name),
      note: 'Canvas gets this name, with "(ADAPT)" added.'
    })
  }
  return rows
}

function canvasName (name) {
  return `${name.split(' (ADAPT)').join('').trim()} (ADAPT)`
}

/**
 * Asks the instructor to confirm; resolves true straight away when nothing synced changes or the sync is off.
 */
export async function confirmCanvasChanges (vm, courseId, assignment, rows) {
  if (!rows.length || !assignment || !assignment.lms_assignment_id || !await canvasSyncEnabled(courseId)) {
    return true
  }
  const h = vm.$createElement
  const notes = rows.filter(row => row.note).map(row => row.note)
  const body = h('div', [
    h('p', { class: 'mb-3' }, [
      h('strong', assignment.name || 'This assignment'),
      ' is synced with Canvas, so saving will also make these changes in Canvas:'
    ]),
    h('table', { class: 'table table-sm table-bordered mb-2', style: 'font-size: 0.9rem' }, [
      h('thead', { class: 'thead-light' }, [h('tr', [
        h('th', { attrs: { scope: 'col' } }, 'What'),
        h('th', { attrs: { scope: 'col' } }, 'Now'),
        h('th', { attrs: { scope: 'col' } }, 'After saving')
      ])]),
      h('tbody', rows.map(row => h('tr', [
        h('td', { class: 'text-nowrap' }, row.what),
        h('td', { class: 'text-muted' }, row.before),
        h('td', { class: 'font-weight-bold' }, row.after)
      ])))
    ]),
    ...notes.map(note => h('p', { class: 'small mb-1' }, note)),
    h('p', { class: 'small text-muted mb-0' }, 'Canvas is updated within a minute or so.')
  ])
  return vm.$bvModal.msgBoxConfirm([body], {
    title: 'This Will Also Change Canvas',
    size: 'lg',
    buttonSize: 'sm',
    okTitle: 'Save and update Canvas',
    cancelTitle: 'Cancel',
    hideHeaderClose: true,
    noCloseOnBackdrop: true,
    noCloseOnEsc: true,
    centered: true
  })
}

/**
 * The row for showing or hiding an assignment.
 */
export function shownChangeLine (release) {
  return {
    what: 'Published in Canvas',
    before: release ? 'No' : 'Yes',
    after: release ? 'Yes' : 'No',
    note: release
      ? 'Students will be able to see the assignment in Canvas.'
      : "Canvas doesn't allow unpublishing once students have submitted there; if so, ADAPT will tell you."
  }
}

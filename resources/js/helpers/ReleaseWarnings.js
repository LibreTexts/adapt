// Ungraded submissions don't count toward the scores yet, so scores and statistics released early will be off.
// Matches AutoRelease::HELD_UNTIL_GRADED, which are the items that aren't auto-released in this case.
const linkText = 'outstanding ungraded questions'
const itemsNeedingGrades = {
  show_scores: 'scores',
  students_can_view_assignment_statistics: 'statistics'
}

export function submissionsToGrade (number) {
  return `${number} ${+number === 1 ? 'submission' : 'submissions'}`
}

export function ungradedReleaseMessage (assignment, key) {
  // '' means there's nothing to warn about
  const item = itemsNeedingGrades[key]
  if (!item || !(+assignment.num_to_grade > 0)) {
    return ''
  }
  let message = `This assignment has ${linkText} (${submissionsToGrade(assignment.num_to_grade)}). ` +
    `Releasing the ${item} now will be an incomplete picture of the assignment.`
  if (key === 'students_can_view_assignment_statistics' && !+assignment.show_scores) {
    message += ' Your students also can\'t view their own scores yet.'
  }
  return message
}

export function ungradedBulkReleaseMessage (assignments, key) {
  const item = itemsNeedingGrades[key]
  const ungraded = item ? assignments.filter(assignment => +assignment.num_to_grade > 0) : []
  if (!ungraded.length) {
    return ''
  }
  const names = ungraded.map(assignment => `${assignment.name} (${assignment.num_to_grade})`).join(', ')
  return `There are outstanding ungraded questions in: ${names}. Releasing the ${item} now will be an incomplete ` +
    `picture of ${ungraded.length === 1 ? 'the assignment' : 'the assignments'}.`
}

export async function confirmUngradedRelease (vm, assignment, key) {
  // true if the release should go ahead
  const message = ungradedReleaseMessage(assignment, key)
  if (!message) {
    return true
  }
  const id = 'modal-ungraded-release'
  const url = `/assignments/${assignment.id}/grading?view=ungraded`
  const [before, after] = message.split(linkText)
  let viewUngraded = false
  const link = vm.$createElement('a', {
    attrs: { href: url },
    on: {
      click: event => {
        if (event.metaKey || event.ctrlKey || event.shiftKey) {
          // let the browser open it in a new tab or window
          return
        }
        event.preventDefault()
        viewUngraded = true
        // closing it this way counts as a cancel, so nothing is released
        vm.$bvModal.hide(id)
      }
    }
  }, linkText)
  const release = await vm.$bvModal.msgBoxConfirm([before, link, after], {
    id,
    title: `Release ${itemsNeedingGrades[key]} for ${assignment.name}?`,
    size: 'md',
    buttonSize: 'sm',
    okTitle: 'Release Anyway',
    okVariant: 'danger',
    cancelTitle: 'Cancel',
    centered: true
  })
  if (viewUngraded) {
    vm.$router.push(url)
  }
  return Boolean(release)
}

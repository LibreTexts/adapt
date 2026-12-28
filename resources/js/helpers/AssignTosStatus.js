export function getStatusTextClass (status) {
  let statusTextClass = ''
  switch (status) {
    case ('Open'):
      statusTextClass = 'text-success'
      break
    case ('Late'):
      statusTextClass = 'text-warning'
      break
    case ('Closed'):
    case ('Released'):
      statusTextClass = 'dark-red'
      break
    case ('Upcoming'):
      statusTextClass = ''
  }
  return statusTextClass
}

// Row tint for the student and grader assignment lists (styles are in resources/sass/_custom.scss)
export function getStatusRowClass (status) {
  switch (status) {
    case ('Open'):
      return 'assignment-row-open'
    case ('Late'):
      return 'assignment-row-late'
    default:
      return ''
  }
}

// With several assign-to groups, the row is Open if any group is open and otherwise Late if any group is late
export function getAssignTosRowClass (assignTos) {
  const statuses = (assignTos || []).map(assignTo => assignTo.status)
  return getStatusRowClass(['Open', 'Late'].find(status => statuses.includes(status)))
}

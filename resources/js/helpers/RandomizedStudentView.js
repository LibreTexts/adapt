// In Student View of a randomized assignment, the instructor sees the questions a student would get. They can switch
// to all of the assignment's questions to try each one; that choice is remembered per assignment in this browser.
const storageKey = assignmentId => `adapt-show-all-randomized-questions-${assignmentId}`

export function getShowAllRandomizedQuestions (assignmentId) {
  try {
    return window.localStorage.getItem(storageKey(assignmentId)) === '1'
  } catch (error) {
    return false
  }
}

export function setShowAllRandomizedQuestions (assignmentId, showAll) {
  try {
    showAll
      ? window.localStorage.setItem(storageKey(assignmentId), '1')
      : window.localStorage.removeItem(storageKey(assignmentId))
  } catch (error) {
    // storage can be unavailable (private browsing, blocked cookies): the page then shows a student's questions
  }
}

// the params for GET /api/assignments/{assignment}/questions/view; the server ignores them for real students
export function randomizedQuestionsParams (assignmentId) {
  return getShowAllRandomizedQuestions(assignmentId) ? { show_all_randomized_questions: 1 } : {}
}

<template>
  <!-- the question in one piece, as before submitting, so lists and paragraphs keep their layout -->
  <div v-html="htmlWithFeedback" />
</template>

<script>
// the same icons as Bootstrap-Vue's check-circle-fill and x-circle-fill, as plain SVG so they can go inside the HTML
const icon = (name, label, colorClass, path) => `<svg viewBox="0 0 16 16" width="1em" height="1em" role="img" ` +
  `aria-label="${label}" fill="currentColor" class="bi-${name} b-icon bi ${colorClass}"><path fill-rule="evenodd" d="${path}"/></svg>`
const CORRECT_ICON = icon('check-circle-fill', 'Correct', 'text-success',
  'M16 8A8 8 0 1 1 0 8a8 8 0 0 1 16 0zm-3.97-3.03a.75.75 0 0 0-1.08.022L7.477 9.417 5.384 7.323a.75.75 0 0 0-1.06 1.06L6.97 11.03a.75.75 0 0 0 1.079-.02l3.992-4.99a.75.75 0 0 0-.01-1.05z')
const INCORRECT_ICON = icon('x-circle-fill', 'Incorrect', 'text-danger',
  'M16 8A8 8 0 1 1 0 8a8 8 0 0 1 16 0zM5.354 4.646a.5.5 0 1 0-.708.708L7.293 8l-2.647 2.646a.5.5 0 0 0 .708.708L8 8.707l2.646 2.647a.5.5 0 0 0 .708-.708L8.707 8l2.647-2.646a.5.5 0 0 0-.708-.708L8 7.293z')

export default {
  name: 'HighlightResponseFeedback',
  props: {
    highlightedText: {
      type: String,
      default: ''
    },
    responses: {
      type: Array,
      default: () => {
      }
    },
    showResponseFeedback: {
      type: Boolean,
      default: true
    },
    checkMarks: {
      type: String,
      default: 'correctly checked answers and correctly unchecked incorrect answers'
    }
  },
  data: () => ({
    htmlWithFeedback: ''
  }),
  // built once, before the first render, so the words are on the page when the viewer attaches its click handlers
  // (toggleSelected); the student's clicks change the page itself, so it must not be rebuilt under them
  created () {
    this.htmlWithFeedback = this.buildHtmlWithFeedback()
  },
  methods: {
    // a check mark or an X after each highlighted word, added in place rather than by cutting the HTML into pieces
    // (cutting it inside a list broke the list apart)
    buildHtmlWithFeedback () {
      const container = document.createElement('div')
      container.innerHTML = this.highlightedText
      if (!this.showResponseFeedback) {
        return container.innerHTML
      }
      container.querySelectorAll('span.response[id]').forEach(span => {
        const identifier = span.getAttribute('id')
        const correct = this.isCorrect(identifier) === 'correct' &&
          (this.checkMarks === 'correctly checked answers and correctly unchecked incorrect answers' ||
            this.correctAndChecked(identifier))
        const incorrect = this.isCorrect(identifier) === 'not correct'
        if (!correct && !incorrect) {
          return
        }
        const icon = document.createElement('span')
        icon.className = 'highlight-feedback ml-1'
        icon.innerHTML = correct ? CORRECT_ICON : INCORRECT_ICON
        // after the link that wraps the word (see addHighlights), or after the word itself
        const word = span.parentNode && span.parentNode.tagName === 'A' ? span.parentNode : span
        word.parentNode.insertBefore(icon, word.nextSibling)
      })
      return container.innerHTML
    },
    correctAndChecked (identifier) {
      let response = this.responses.find(item => item.identifier === identifier)
      if (response.correctResponse && response.selected) {
        return 'correct'
      }
      return null
    },
    isCorrect (identifier) {
      let response = this.responses.find(item => item.identifier === identifier)
      if (response.correctResponse && response.selected) {
        return 'correct'
      }
      if (response.correctResponse && response.selected === false) {
        return 'not correct'
      }
      if (!response.correctResponse && response.selected) {
        return 'not correct'
      }
      if (!response.correctResponse && response.selected === false) {
        return 'correct'
      }
      return null
    }
  }
}
</script>

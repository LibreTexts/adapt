<template>
  <b-card v-if="hasSolution" class="mb-3 grader-solution-card" no-body>
    <b-card-header class="d-flex align-items-center justify-content-between">
      <h2 class="h7 mb-0">
        Solution
      </h2>
      <b-button
        size="sm"
        variant="link"
        class="p-0"
        :aria-expanded="shown ? 'true' : 'false'"
        aria-controls="grader-solution-card-body"
        @click="toggle"
      >
        {{ shown ? 'Hide' : 'Show' }}
      </b-button>
    </b-card-header>
    <b-collapse id="grader-solution-card-body" :visible="shown">
      <b-card-body>
        <div v-if="solution && solution.solution_type === 'html'"
             ref="solutionHtml"
             :key="`grader-solution-html-${questionId}`"
             class="grader-solution-html"
             v-html="solutionHtml"
        />
        <div v-if="isUploadedFile">
          <audio-player v-if="isAudio" :src="solution.solution_file_url"/>
          <div v-else-if="isPdf">
            <iframe
              :key="`grader-solution-pdf-${questionId}`"
              :src="solution.solution_file_url"
              title="Solution file"
              width="100%"
              height="600"
              frameborder="0"
            />
          </div>
          <a :href="solution.solution_file_url"
             target="_blank"
             rel="noopener"
             class="d-inline-block mt-1"
          >
            {{ isPdf ? 'Open in a new tab' : (solution.original_filename || 'Open solution file') }}
          </a>
          <div v-if="solution.solution_text" class="pt-2" v-html="solution.solution_text"/>
        </div>
        <!-- native questions without a written solution: show the correct answer here (as the answer modal does) -->
        <div v-if="hasQtiAnswerOnly" class="grader-native-answer">
          <div v-if="isForgeAnswer"
               ref="solutionHtml"
               class="grader-solution-html"
               v-html="forgeSolutionHtml"
          />
          <QtiJsonQuestionViewer
            v-else
            :key="`grader-native-answer-${questionId}`"
            :qti-json="solution.qti_answer_json"
            :scribble-question-id="+questionId || 0"
            :show-qti-answer="true"
            :show-submit="false"
            :show-response-feedback="false"
            :preview-or-solution="true"
          />
        </div>
      </b-card-body>
    </b-collapse>
  </b-card>
</template>

<script>
import QtiJsonQuestionViewer from '~/components/QtiJsonQuestionViewer'
import { isScribbleQuestionItem } from '~/helpers/Questions'

const STORAGE_KEY = 'graderSolutionCardShown'

export default {
  name: 'GraderSolutionCard',
  components: {
    QtiJsonQuestionViewer
  },
  props: {
    // a solution object from /api/assignments/{assignment}/get-info-for-grading
    solution: {
      type: Object,
      default: null
    },
    questionId: {
      type: [Number, String],
      default: 0
    }
  },
  data: () => ({
    shown: true
  }),
  computed: {
    isUploadedFile () {
      return Boolean(this.solution && this.solution.solution_type === 'q' && this.solution.solution_file_url)
    },
    isAudio () {
      return this.isUploadedFile && this.solution.uploaded_solution_type === 'audio'
    },
    isPdf () {
      if (!this.isUploadedFile || this.isAudio) {
        return false
      }
      const name = this.solution.original_filename || this.solution.solution_file_url.split('?')[0]
      return /\.pdf$/i.test(name)
    },
    hasQtiAnswerOnly () {
      // a Scribbling question has no correct answer to show; its solution is an image in the solution HTML
      return Boolean(this.solution && !this.solution.solution_type && this.solution.qti_answer_json &&
        !isScribbleQuestionItem(this.solution))
    },
    parsedQtiAnswer () {
      if (!this.hasQtiAnswerOnly) {
        return null
      }
      try {
        return JSON.parse(this.solution.qti_answer_json)
      } catch (error) {
        return null
      }
    },
    isForgeAnswer () {
      return Boolean(this.parsedQtiAnswer && ['forge_iteration', 'forge'].includes(this.parsedQtiAnswer.questionType))
    },
    forgeSolutionHtml () {
      return this.isForgeAnswer ? (this.parsedQtiAnswer.solution_html || '') : ''
    },
    // Solutions start with their own big "Solution" heading (often inside <div class="mt-section">, after an empty
    // <span id="Solution">); the card already has that title, so the first heading that just says "Solution" goes
    solutionHtml () {
      const html = this.solution.solution_html || ''
      try {
        const doc = new DOMParser().parseFromString(`<div>${html}</div>`, 'text/html')
        const root = doc.body.firstElementChild
        const heading = [...root.querySelectorAll('h1, h2, h3')]
          .find(element => element.textContent.trim().toLowerCase() === 'solution')
        if (!heading) {
          return html
        }
        const previous = heading.previousElementSibling
        if (previous && previous.tagName === 'SPAN' && previous.id === 'Solution' && !previous.textContent.trim()) {
          previous.remove()
        }
        heading.remove()
        return root.innerHTML
      } catch (error) {
        return html
      }
    },
    // the card only shows when there is something to show
    hasSolution () {
      return Boolean(this.solution && (this.solution.solution_type || this.hasQtiAnswerOnly))
    }
  },
  watch: {
    // algorithmic WeBWorK questions swap in the solution rendered for the current student
    'solution.solution_html' () {
      this.renderMath()
    },
    questionId () {
      this.renderMath()
    }
  },
  mounted () {
    try {
      this.shown = localStorage.getItem(STORAGE_KEY) !== '0'
    } catch (error) {
      this.shown = true
    }
    this.renderMath()
  },
  methods: {
    toggle () {
      this.shown = !this.shown
      try {
        localStorage.setItem(STORAGE_KEY, this.shown ? '1' : '0')
      } catch (error) {
        // storage may be unavailable; the toggle still works for this page
      }
      if (this.shown) {
        this.renderMath()
      }
    },
    renderMath () {
      this.$nextTick(() => {
        const el = this.$refs.solutionHtml
        if (!el) {
          return
        }
        el.querySelectorAll('img').forEach(img => {
          img.style.maxWidth = '100%'
        })
        this.convertMathJaxV2ToV3(el)
        Promise.resolve(this.typesetMath(el)).catch(error => console.error(error))
      })
    }
  }
}
</script>

<style scoped>
.grader-solution-html {
  overflow-x: auto;
}
</style>

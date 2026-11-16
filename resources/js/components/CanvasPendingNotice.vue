<template>
  <b-alert v-if="changes.length" show variant="warning" class="d-flex align-items-start">
    <div class="flex-grow-1">
      <strong>{{ changes.length === 1 ? '1 change made in Canvas is' : `${changes.length} changes made in Canvas are` }}
        waiting for your OK for this assignment.</strong>
      Until you decide, ADAPT keeps its own values.
      <ul class="mb-0 mt-1 small">
        <li v-for="change in changes" :key="change.item">
          {{ change.label }}: {{ change.adapt }} in ADAPT, {{ change.canvas }} in Canvas
        </li>
      </ul>
    </div>
    <b-button size="sm" variant="primary" class="ml-3 text-nowrap" @click="review">
      Review now
    </b-button>
  </b-alert>
</template>

<script>
import axios from 'axios'

// On an assignment's own pages (questions, properties): what Canvas changed for this assignment that waits for the
// instructor's OK, with a way to the review popup on the course's assignments page.  Checked again every 10 seconds
// while the tab is visible, and when it comes back into focus, since a change here (e.g. removing a question) changes
// what's listed.
export default {
  name: 'CanvasPendingNotice',
  props: {
    assignmentId: {
      type: Number,
      required: true
    }
  },
  data: () => ({
    changes: [],
    courseId: null,
    timer: null
  }),
  mounted () {
    this.load()
    this.timer = setInterval(() => {
      if (!document.hidden) {
        this.load()
      }
    }, 10000)
    window.addEventListener('focus', this.load)
  },
  beforeDestroy () {
    clearInterval(this.timer)
    window.removeEventListener('focus', this.load)
  },
  methods: {
    async load () {
      if (!this.assignmentId) {
        return
      }
      try {
        const { data } = await axios.get(`/api/canvas-sync/assignments/${this.assignmentId}/pending`)
        if (data.type === 'success') {
          this.changes = data.changes || []
          this.courseId = data.course_id
        }
      } catch (error) {
        // a notice only: never in the way
      }
    },
    review () {
      this.$router.push({ name: 'instructors.assignments.index', params: { courseId: this.courseId }, query: { canvas_sync: 'review' } })
    }
  }
}
</script>

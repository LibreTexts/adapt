<template>
  <!-- In the open grader: this student's conversations with their grader about this question, answered right here -->
  <b-card v-if="messages.length"
          class="mb-3 grader-student-messages"
          :border-variant="openCount ? 'warning' : ''"
          header-html="<h2 class=&quot;h7 mb-0&quot;>Messages with this student</h2>"
  >
    <div v-for="(message, index) in messages"
         :key="`grader-student-message-${message.id}`"
         :class="{ 'border-top pt-2 mt-2': index > 0 }"
    >
      <div class="small mb-1">
        <b-badge v-if="message.status === 'open'" class="regrade-count">
          Open
        </b-badge>
        <b-badge v-else variant="success">
          Resolved {{ message.resolved_at_formatted }}<span v-if="message.resolved_by"> by {{ message.resolved_by }}</span>
        </b-badge>
      </div>
      <RegradeConversation :regrade-request="message"
                           :assignment-id="assignmentId"
                           viewer="grader"
                           @changed="conversationChanged"
      />
    </div>
    <!-- work through the assignment's open requests without going back to the list -->
    <div class="border-top pt-2 mt-3">
      <b-button v-if="nextRequest"
                size="sm"
                variant="outline-primary"
                @click="$emit('next')"
      >
        Next request: Question {{ nextRequest.question_number }} &middot; {{ nextRequest.student_name }}
        <b-icon icon="arrow-right" aria-hidden="true" />
      </b-button>
      <span v-else class="small text-muted">No other open requests on this assignment.</span>
    </div>
  </b-card>
</template>

<script>
import axios from 'axios'
import RegradeConversation from './RegradeConversation.vue'

export default {
  name: 'GraderStudentMessages',
  components: { RegradeConversation },
  props: {
    assignmentId: {
      type: [Number, String],
      required: true
    },
    questionId: {
      type: [Number, String],
      required: true
    },
    studentUserId: {
      type: [Number, String],
      required: true
    },
    // the assignment's next open request after this one, if any (from the open grader's list)
    nextRequest: {
      type: Object,
      default: null
    }
  },
  data: () => ({
    messages: []
  }),
  computed: {
    openCount () {
      return this.messages.filter(message => message.status === 'open').length
    },
    key () {
      return `${this.assignmentId}-${this.questionId}-${this.studentUserId}`
    }
  },
  watch: {
    key () {
      this.getMessages()
    }
  },
  mounted () {
    this.getMessages()
  },
  methods: {
    // only shown when there's something to show, so errors just leave it empty
    async getMessages () {
      const key = this.key
      if (!this.assignmentId || !this.questionId || !this.studentUserId) {
        this.messages = []
        return
      }
      try {
        const { data } = await axios.get(`/api/regrade-requests/assignment/${this.assignmentId}/question/${this.questionId}/student/${this.studentUserId}`)
        if (key === this.key) {
          this.messages = data.type === 'success' ? data.regrade_requests : []
        }
      } catch (error) {
        if (key === this.key) {
          this.messages = []
        }
      }
    },
    async conversationChanged () {
      await this.getMessages()
      this.$emit('changed')
    }
  }
}
</script>

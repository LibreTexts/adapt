<template>
  <!-- In the open grader: what this student sent with Contact Grader about this question, answered right here -->
  <b-card v-if="messages.length"
          class="mb-3 grader-student-messages"
          :border-variant="openCount ? 'warning' : ''"
          header-html="<h2 class=&quot;h7 mb-0&quot;>Messages from this student</h2>"
  >
    <div v-for="(message, index) in messages"
         :key="`grader-student-message-${message.id}`"
         :class="{ 'border-top pt-2 mt-2': index > 0 }"
    >
      <div class="small text-muted">
        Sent {{ message.created_at_formatted }}
        <b-badge v-if="message.status === 'open'" variant="warning" class="ml-1">
          Open
        </b-badge>
        <b-badge v-else variant="success" class="ml-1">
          Resolved {{ message.resolved_at_formatted }}<span v-if="message.resolved_by"> by {{ message.resolved_by }}</span>
        </b-badge>
      </div>
      <div class="grader-student-message-text">{{ message.message }}</div>
      <!-- a reopened request keeps the reply the student was already sent -->
      <div v-if="message.response" class="mt-1">
        <strong>{{ message.status === 'open' ? 'Earlier reply:' : 'Reply:' }}</strong>
        <span class="grader-student-message-text">{{ message.response }}</span>
      </div>

      <div v-if="message.status === 'open'" class="mt-2">
        <div v-if="replyingTo === message.id">
          <b-form-group label="Reply to the student (optional)"
                        :label-for="`grader-student-message-reply-${message.id}`"
                        class="mb-1"
          >
            <b-form-textarea :id="`grader-student-message-reply-${message.id}`"
                             v-model="reply"
                             rows="3"
                             max-rows="8"
            />
          </b-form-group>
          <p class="small text-muted mb-2">
            The student is emailed that their request was answered, with your reply if you write one. Your name isn't
            included.
          </p>
          <b-button size="sm" @click="cancelReply">
            Cancel
          </b-button>
          <b-button size="sm" variant="primary" :disabled="saving" @click="resolve(message)">
            Resolve
          </b-button>
        </div>
        <b-button v-else size="sm" variant="primary" @click="startReply(message)">
          Resolve
        </b-button>
      </div>
      <div v-else class="mt-2">
        <b-button size="sm" variant="outline-secondary" :disabled="saving" @click="reopen(message)">
          Reopen
        </b-button>
      </div>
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

export default {
  name: 'GraderStudentMessages',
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
    messages: [],
    replyingTo: null,
    reply: '',
    saving: false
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
      this.cancelReply()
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
    // a reopened request starts with the reply already sent, so resolving again doesn't lose it
    startReply (message) {
      this.replyingTo = message.id
      this.reply = message.response || ''
    },
    cancelReply () {
      this.replyingTo = null
      this.reply = ''
    },
    async resolve (message) {
      this.saving = true
      try {
        const { data } = await axios.patch(`/api/regrade-requests/${message.id}/resolve`, { response: this.reply })
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          await this.getMessages()
          this.$emit('changed')
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.saving = false
    },
    async reopen (message) {
      this.saving = true
      try {
        const { data } = await axios.patch(`/api/regrade-requests/${message.id}/reopen`)
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          await this.getMessages()
          this.$emit('changed')
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.saving = false
    }
  }
}
</script>

<style scoped>
.grader-student-message-text {
  white-space: pre-wrap;
}
</style>

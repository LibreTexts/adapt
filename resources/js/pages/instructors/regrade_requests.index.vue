<template>
  <div>
    <PageTitle title="Regrade Requests"
               info-modal-id="modal-regrade-requests-info"
               info-tooltip="About regrade requests"
    />
    <b-modal id="modal-regrade-requests-info"
             title="Regrade Requests"
             ok-only
             ok-title="Close"
             size="lg"
    >
      <p>
        Every message a student sends with <strong>Contact Grader</strong> appears here. The grader it was sent to
        still gets the email, but anyone who grades the assignment can handle it here.
      </p>
      <p>
        Use <strong>Open Grader</strong> to see the student's work and change their score. You can reply to
        the student there or here, with a file if you need to show them something, and <strong>Resolve</strong> the
        request when you're done. Your replies are emailed to the student, without your name.
      </p>
      <p>
        Each student has one conversation per question. If they reply, or use Contact Grader again on that question,
        it's added to the conversation and the request opens again.
      </p>
    </b-modal>

    <b-modal id="modal-regrade-conversation"
             :title="`${resolving.student_name || ''}, ${resolving.assignment_name || ''}, Question #${resolving.question_number || ''}`"
             size="lg"
    >
      <div v-if="loadingConversation" class="text-center my-3">
        <b-spinner small /> Loading the conversation...
      </div>
      <b-alert v-else-if="conversationError" show variant="danger">
        {{ conversationError }}
      </b-alert>
      <template v-else-if="conversation">
        <div class="small mb-2">
          <b-badge v-if="conversation.status === 'open'" class="regrade-count">
            Open
          </b-badge>
          <b-badge v-else variant="success">
            Resolved {{ conversation.resolved_at_formatted }}<span v-if="conversation.resolved_by"> by {{ conversation.resolved_by }}</span>
          </b-badge>
        </div>
        <RegradeConversation :regrade-request="conversation"
                             :assignment-id="resolving.assignment_id"
                             viewer="grader"
                             @changed="conversationChanged"
        />
      </template>
      <template #modal-footer>
        <b-button size="sm" @click="$bvModal.hide('modal-regrade-conversation')">
          Close
        </b-button>
      </template>
    </b-modal>

    <div class="vld-parent">
      <loading :active.sync="isLoading"
               :can-cancel="true"
               :is-full-page="true"
               :width="128"
               :height="128"
               color="#007BFF"
               background="#FFFFFF"
      />
      <div v-if="!isLoading">
        <b-alert v-if="errorMessage" show variant="danger">
          {{ errorMessage }}
        </b-alert>
        <div v-else>
          <div class="d-flex flex-wrap align-items-center mb-3">
            <b-form-select v-model="statusFilter"
                           :options="statusOptions"
                           size="sm"
                           class="mr-2 mb-2"
                           style="width:170px"
                           aria-label="Filter by status"
            />
            <b-form-select v-model="assignmentFilter"
                           :options="assignmentOptions"
                           size="sm"
                           class="mr-2 mb-2"
                           style="width:280px"
                           aria-label="Filter by assignment"
            />
            <span class="ml-auto mb-2 text-muted small">
              {{ openCount }} open, {{ resolvedCount }} resolved
            </span>
          </div>

          <b-alert v-if="!regradeRequests.length" show variant="info">
            No students have sent regrade requests in this course yet.
          </b-alert>
          <b-alert v-else-if="!filteredRequests.length" show variant="info">
            No requests match these filters.
          </b-alert>
          <b-alert v-if="filteredRequests.some(request => request.student_name_is_stand_in)" show variant="info">
            <span class="font-weight-bold">
              {{ filteredRequests.every(request => request.student_name_is_stand_in)
                ? 'Your instructor has chosen to keep student names anonymous.'
                : 'Your instructor has chosen to keep student names anonymous on some of these assignments.' }}
              Names marked "Anonymous" are randomly generated, and match the names you see in the Open Grader.
            </span>
          </b-alert>
          <b-table v-if="filteredRequests.length"
                   :items="filteredRequests"
                   :fields="fields"
                   striped
                   hover
                   responsive
                   small
                   class="regrade-requests-table"
          >
            <template #cell(created_at)="data">
              <span class="text-nowrap">{{ data.item.created_at_formatted }}</span>
            </template>
            <template #cell(student_name)="data">
              {{ data.item.student_name }}
              <template v-if="data.item.student_name_is_stand_in">
                <br><span class="text-muted small">Anonymous</span>
              </template>
            </template>
            <template #cell(assignment)="data">
              {{ data.item.assignment_name }}<br>
              <span class="text-muted small">Question #{{ data.item.question_number }}</span>
            </template>
            <template #cell(message)="data">
              <div class="regrade-request-text"
                   :class="{ 'regrade-request-text--clamped': isLong(data.item) && !expanded[data.item.id] }"
              >{{ data.item.message }}</div>
              <div v-if="data.item.message_count > 1"
                   class="small mt-1 regrade-request-text"
                   :class="{ 'regrade-request-text--clamped': isLong(data.item) && !expanded[data.item.id] }"
              ><span class="text-muted">{{ data.item.message_count }} messages &middot; latest from {{ data.item.last_from === 'grader' ? 'a grader' : 'the student' }}, {{ data.item.last_message_at_formatted }}:</span> <template v-if="data.item.last_message">{{ data.item.last_message }}</template><span v-else-if="data.item.last_message_has_attachment" class="text-muted"><b-icon icon="paperclip" aria-hidden="true" /> a file</span></div>
              <b-button v-if="isLong(data.item)"
                        variant="link"
                        size="sm"
                        class="p-0"
                        @click="$set(expanded, data.item.id, !expanded[data.item.id])"
              >
                {{ expanded[data.item.id] ? 'Show less' : 'Show more' }}
              </b-button>
            </template>
            <template #cell(status)="data">
              <span v-if="data.item.status === 'open'">
                <b-badge class="regrade-count">Open</b-badge>
                <div v-if="data.item.message_count > 1 && data.item.last_from === 'student'"
                     class="small text-muted text-nowrap"
                >
                  Student replied
                </div>
              </span>
              <span v-else>
                <b-badge variant="success">Resolved</b-badge>
                <div class="small text-muted text-nowrap">
                  {{ data.item.resolved_by }}<br>{{ data.item.resolved_at_formatted }}
                </div>
              </span>
            </template>
            <template #cell(actions)="data">
              <div class="text-nowrap">
                <a :href="data.item.open_grader_url"
                   target="_blank"
                   rel="noopener"
                   class="btn btn-sm btn-outline-primary"
                >
                  Open Grader
                </a>
                <b-button v-if="data.item.status === 'open'"
                          size="sm"
                          variant="primary"
                          class="ml-1"
                          @click="openConversation(data.item)"
                >
                  Reply or resolve
                </b-button>
                <b-button v-else
                          size="sm"
                          variant="outline-secondary"
                          class="ml-1"
                          :disabled="saving"
                          @click="reopen(data.item)"
                >
                  Reopen
                </b-button>
              </div>
            </template>
          </b-table>
        </div>
      </div>
    </div>
  </div>
</template>

<script>
import axios from 'axios'
import Loading from 'vue-loading-overlay'
import 'vue-loading-overlay/dist/vue-loading.css'
import PageTitle from '~/components/PageTitle.vue'
import RegradeConversation from '~/components/RegradeConversation.vue'

export default {
  components: { Loading, PageTitle, RegradeConversation },
  metaInfo () {
    return { title: 'Regrade Requests' }
  },
  middleware: 'auth',
  data: () => ({
    courseId: 0,
    isLoading: true,
    errorMessage: '',
    regradeRequests: [],
    statusFilter: 'open',
    statusOptions: [
      { value: 'open', text: 'Open' },
      { value: 'resolved', text: 'Resolved' },
      { value: 'all', text: 'All statuses' }
    ],
    assignmentFilter: 'all',
    resolving: {},
    conversation: null,
    loadingConversation: false,
    conversationError: '',
    expanded: {},
    saving: false,
    fields: [
      { key: 'created_at', label: 'Received', sortable: true },
      { key: 'student_name', label: 'Student', sortable: true },
      { key: 'assignment', label: 'Assignment' },
      { key: 'message', label: 'Message' },
      { key: 'sent_to', label: 'Sent to', sortable: true },
      { key: 'status', label: 'Status' },
      { key: 'actions', label: 'Actions' }
    ]
  }),
  computed: {
    assignmentOptions () {
      const assignments = new Map()
      this.regradeRequests.forEach(request => assignments.set(request.assignment_id, request.assignment_name))
      return [{ value: 'all', text: 'All assignments' }]
        .concat([...assignments].map(([value, text]) => ({ value, text })).sort((a, b) => a.text.localeCompare(b.text)))
    },
    filteredRequests () {
      return this.regradeRequests.filter(request =>
        (this.statusFilter === 'all' || request.status === this.statusFilter) &&
        (this.assignmentFilter === 'all' || request.assignment_id === this.assignmentFilter))
    },
    openCount () {
      return this.regradeRequests.filter(request => request.status === 'open').length
    },
    resolvedCount () {
      return this.regradeRequests.filter(request => request.status === 'resolved').length
    }
  },
  mounted () {
    this.courseId = this.$route.params.courseId
    // from an assignment's "open requests" badge: start filtered to that assignment
    if (this.$route.query.assignment) {
      this.assignmentFilter = +this.$route.query.assignment
    }
    this.getRegradeRequests()
  },
  methods: {
    // long enough to shorten in the list: more than about 6 lines at the column's width
    isLong (request) {
      const text = `${request.message || ''}\n${request.message_count > 1 ? request.last_message || '' : ''}`
      return text.length > 360 || text.split('\n').length > 7
    },
    async getRegradeRequests () {
      try {
        const { data } = await axios.get(`/api/regrade-requests/course/${this.courseId}`)
        if (data.type !== 'success') {
          this.errorMessage = data.message
          return
        }
        this.regradeRequests = data.regrade_requests
      } catch (error) {
        this.errorMessage = error.message
      } finally {
        this.isLoading = false
      }
    },
    // the dashboard has each request's first and latest message; the whole conversation comes from the open grader's endpoint
    async openConversation (regradeRequest) {
      this.resolving = regradeRequest
      this.conversation = null
      this.conversationError = ''
      this.$bvModal.show('modal-regrade-conversation')
      await this.getConversation()
    },
    async getConversation () {
      const request = this.resolving
      this.loadingConversation = !this.conversation
      try {
        const { data } = await axios.get(`/api/regrade-requests/assignment/${request.assignment_id}/question/${request.question_id}/student/${request.student_user_id}`)
        if (request !== this.resolving) {
          return
        }
        if (data.type !== 'success') {
          this.conversationError = data.message
          return
        }
        this.conversation = data.regrade_requests.find(one => one.id === request.id) || null
        if (!this.conversation) {
          this.conversationError = 'This request could not be found.  It may have been removed.'
        }
      } catch (error) {
        this.conversationError = error.message
      } finally {
        this.loadingConversation = false
      }
    },
    // the row behind the dialog shows the new status right away; the dialog keeps its own copy, so it stays put
    async conversationChanged () {
      await Promise.all([this.getConversation(), this.getRegradeRequests()])
    },
    async reopen (regradeRequest) {
      this.saving = true
      try {
        const { data } = await axios.patch(`/api/regrade-requests/${regradeRequest.id}/reopen`)
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          await this.getRegradeRequests()
        }
      } catch (error) {
        this.$noty.error(error.message)
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
/* messages and replies keep their line breaks and wrap within the column, long words (pasted links) included */
.regrade-request-text {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  max-width: 420px;
}
/* a long one shows its first 6 lines until Show more */
.regrade-request-text--clamped {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 6;
  overflow: hidden;
}
</style>

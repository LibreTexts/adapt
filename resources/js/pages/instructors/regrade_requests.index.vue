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
        Use <strong>View in Open Grader</strong> to see the student's work and change their score, then
        <strong>Resolve</strong> the request. Your reply is emailed to the student, without your name. A student can
        have one open request per question.
      </p>
    </b-modal>

    <b-modal id="modal-resolve-regrade-request"
             :title="`Resolve: ${resolving.student_name || ''}, ${resolving.assignment_name || ''}, Question #${resolving.question_number || ''}`"
             size="lg"
             @hidden="resolveReply = ''"
    >
      <p class="mb-1 text-muted small">
        {{ resolving.created_at_formatted }}
      </p>
      <!-- the message's own line breaks are kept, so no spacing around it -->
      <blockquote class="border-left pl-3 text-muted" style="white-space: pre-wrap;">{{ resolving.message }}</blockquote>
      <b-form-group label="Reply to the student (optional)" label-for="regrade-request-reply">
        <b-form-textarea id="regrade-request-reply"
                         v-model="resolveReply"
                         rows="4"
                         max-rows="8"
        />
      </b-form-group>
      <p class="small text-muted mb-0">
        The student is emailed that their request was answered, with your reply if you write one. Your name isn't
        included.
      </p>
      <template #modal-footer>
        <b-button size="sm" @click="$bvModal.hide('modal-resolve-regrade-request')">
          Cancel
        </b-button>
        <b-button size="sm" variant="primary" :disabled="saving" @click="resolve">
          Resolve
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
              <div v-if="data.item.response"
                   class="small mt-1 regrade-request-text"
                   :class="{ 'regrade-request-text--clamped': isLong(data.item) && !expanded[data.item.id] }"
              ><strong>{{ data.item.status === 'open' ? 'Earlier reply:' : 'Reply:' }}</strong> {{ data.item.response }}</div>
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
              <b-badge v-if="data.item.status === 'open'" variant="warning">
                Open
              </b-badge>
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
                  View in Open Grader
                </a>
                <b-button v-if="data.item.status === 'open'"
                          size="sm"
                          variant="primary"
                          class="ml-1"
                          @click="initResolve(data.item)"
                >
                  Resolve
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

export default {
  components: { Loading, PageTitle },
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
    resolveReply: '',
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
      const text = `${request.message || ''}\n${request.response || ''}`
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
    // a reopened request starts with the reply already sent, so resolving again doesn't lose it
    initResolve (regradeRequest) {
      this.resolving = regradeRequest
      this.resolveReply = regradeRequest.response || ''
      this.$bvModal.show('modal-resolve-regrade-request')
    },
    async resolve () {
      this.saving = true
      try {
        const { data } = await axios.patch(`/api/regrade-requests/${this.resolving.id}/resolve`, { response: this.resolveReply })
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          this.$bvModal.hide('modal-resolve-regrade-request')
          await this.getRegradeRequests()
        }
      } catch (error) {
        this.$noty.error(error.message)
      } finally {
        this.saving = false
      }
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

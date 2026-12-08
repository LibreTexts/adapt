<template>
  <div>
    <PageTitle title="Messages to Grader"/>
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
          <b-alert v-if="!regradeRequests.length" show variant="info">
            You haven't sent any messages to your grader in this course.
          </b-alert>
          <b-table v-else
                   :items="regradeRequests"
                   :fields="fields"
                   striped
                   responsive
                   small
          >
            <template #cell(created_at)="data">
              <span class="text-nowrap">{{ data.item.created_at_formatted }}</span>
            </template>
            <template #cell(question)="data">
              <a :href="data.item.question_url">{{ data.item.assignment_name }}, Question #{{
                  data.item.question_number
                }}</a>
            </template>
            <template #cell(conversation)="data">
              <div class="my-request-message">
                <span class="small text-muted">{{ lastMessage(data.item).author }}:</span>
                <span v-if="lastMessage(data.item).message" class="my-request-message-text">{{ lastMessage(data.item).message }}</span>
                <span v-else-if="lastMessage(data.item).attachment_filename" class="text-muted">
                  <b-icon icon="paperclip" aria-hidden="true" /> {{ lastMessage(data.item).attachment_filename }}
                </span>
              </div>
              <b-button variant="link"
                        size="sm"
                        class="p-0"
                        :aria-expanded="data.detailsShowing ? 'true' : 'false'"
                        @click="data.toggleDetails"
              >
                {{ data.detailsShowing ? 'Hide conversation' : `Show conversation and reply (${data.item.messages.length})` }}
              </b-button>
            </template>
            <template #cell(status)="data">
              <b-badge v-if="data.item.status === 'open'" class="regrade-count">
                Waiting for a reply
              </b-badge>
              <span v-else>
                <b-badge variant="success">Answered</b-badge>
                <div class="small text-muted text-nowrap">{{ data.item.resolved_at_formatted }}</div>
              </span>
            </template>
            <template #row-details="data">
              <b-card class="my-request-conversation">
                <RegradeConversation :regrade-request="data.item"
                                     :assignment-id="data.item.assignment_id"
                                     viewer="student"
                                     @changed="getMyRequests"
                />
              </b-card>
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
    return { title: 'Messages to Grader' }
  },
  middleware: 'auth',
  data: () => ({
    courseId: 0,
    isLoading: true,
    errorMessage: '',
    regradeRequests: [],
    fields: [
      // the page title already has a line under it, so the table's header gets no top border
      { key: 'created_at', label: 'Sent', thClass: 'border-top-0' },
      { key: 'question', label: 'Question', thClass: 'border-top-0' },
      { key: 'conversation', label: 'Latest message', thClass: 'border-top-0' },
      { key: 'status', label: 'Status', thClass: 'border-top-0' }
    ]
  }),
  mounted () {
    this.courseId = this.$route.params.courseId
    this.getMyRequests()
  },
  methods: {
    lastMessage (regradeRequest) {
      const messages = regradeRequest.messages || []
      return messages.length
        ? messages[messages.length - 1]
        : { author: 'You', message: regradeRequest.message }
    },
    async getMyRequests () {
      try {
        const { data } = await axios.get(`/api/regrade-requests/mine/course/${this.courseId}`)
        if (data.type !== 'success') {
          this.errorMessage = data.message
          return
        }
        // a reply reloads the list; conversations that were showing stay open
        const showing = this.regradeRequests.filter(request => request._showDetails).map(request => request.id)
        this.regradeRequests = data.regrade_requests.map(request => ({
          ...request,
          _showDetails: showing.includes(request.id)
        }))
      } catch (error) {
        this.errorMessage = error.message
      } finally {
        this.isLoading = false
      }
    }
  }
}
</script>

<style scoped>
.my-request-message-text {
  white-space: pre-wrap;
}

.my-request-message {
  max-width: 420px;
  overflow-wrap: anywhere;
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.my-request-conversation {
  max-width: 760px;
}
</style>

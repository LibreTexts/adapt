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
            <template #cell(message)="data">
              <div class="my-request-message">{{ data.item.message }}</div>
            </template>
            <template #cell(status)="data">
              <b-badge v-if="data.item.status === 'open'" variant="warning">
                Waiting for a reply
              </b-badge>
              <span v-else>
                <b-badge variant="success">Answered</b-badge>
                <div class="small text-muted text-nowrap">{{ data.item.resolved_at_formatted }}</div>
              </span>
            </template>
            <template #cell(response)="data">
              <div class="my-request-message"><span v-if="data.item.response"><strong v-if="data.item.status === 'open'">Earlier reply: </strong>{{ data.item.response }}</span><span v-else-if="data.item.status === 'resolved'" class="text-muted">No reply was added.</span><span v-else class="text-muted">No reply yet</span></div>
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
      { key: 'message', label: 'Your message', thClass: 'border-top-0' },
      { key: 'status', label: 'Status', thClass: 'border-top-0' },
      { key: 'response', label: 'Reply', thClass: 'border-top-0' }
    ]
  }),
  mounted () {
    this.courseId = this.$route.params.courseId
    this.getMyRequests()
  },
  methods: {
    async getMyRequests () {
      try {
        const { data } = await axios.get(`/api/regrade-requests/mine/course/${this.courseId}`)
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
    }
  }
}
</script>

<style scoped>
.my-request-message {
  white-space: pre-wrap;
  max-width: 360px;
}
</style>

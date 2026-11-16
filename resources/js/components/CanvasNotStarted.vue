<template>
  <!-- only for courses linked to Canvas whose roster ADAPT can read (the two-way sync's permissions) -->
  <b-card v-if="loaded" class="mt-3" header="default" header-html="<h2 class=&quot;h7&quot;>In Canvas, Not Started in ADAPT</h2>">
    <b-card-text>
      <b-alert :show="Boolean(error)" variant="danger">
        {{ error }}
      </b-alert>
      <div v-if="!error">
        <p v-if="!students.length" class="mb-0">
          Every student in the Canvas course has opened ADAPT.
        </p>
        <div v-else>
          <div class="d-flex justify-content-between align-items-center flex-wrap mb-2">
            <span>
              <strong>{{ students.length === 1 ? '1 student' : `${students.length} students` }}</strong>
              in the Canvas course {{ students.length === 1 ? "hasn't" : "haven't" }} opened an ADAPT assignment yet.
              <QuestionCircleTooltip :id="'canvas-not-started-tooltip'" />
              <b-tooltip target="canvas-not-started-tooltip" triggers="hover focus" delay="500">
                Students are enrolled in ADAPT automatically the first time they open an ADAPT assignment from Canvas;
                that's also what lets their scores go back to Canvas. Until then they aren't in ADAPT, so they don't
                appear in the list above. Students who are concluded or deactivated in Canvas aren't shown.
              </b-tooltip>
            </span>
            <span>
              <b-button v-if="emails.length" size="sm" variant="outline-primary" @click="copyEmails">
                Copy emails
              </b-button>
              <b-button size="sm" variant="outline-secondary" class="ml-1" :disabled="loading" @click="load">
                Refresh
              </b-button>
            </span>
          </div>
          <b-table striped
                   small
                   :fields="fields"
                   :items="students"
                   title="Students in Canvas who haven't started in ADAPT"
          >
            <template v-slot:cell(name)="data">
              {{ data.item.name }}
              <b-badge v-if="data.item.invited" variant="secondary" class="ml-1">
                Hasn't accepted the Canvas invitation
              </b-badge>
            </template>
            <template v-slot:cell(email)="data">
              {{ data.item.email || 'Not available' }}
            </template>
          </b-table>
        </div>
      </div>
    </b-card-text>
  </b-card>
</template>

<script>
import axios from 'axios'
import QuestionCircleTooltip from '~/components/QuestionCircleTooltip.vue'
import { copyText } from '~/helpers/CopyText'

export default {
  name: 'CanvasNotStarted',
  components: { QuestionCircleTooltip },
  props: {
    courseId: {
      type: Number,
      required: true
    }
  },
  data: () => ({
    loaded: false,
    loading: false,
    error: '',
    students: [],
    fields: [
      { key: 'name', label: 'Name', isRowHeader: true },
      'email',
      { key: 'sections', label: 'Canvas section' }
    ]
  }),
  computed: {
    emails () {
      return this.students.map(student => student.email).filter(Boolean)
    }
  },
  mounted () {
    this.load()
  },
  methods: {
    async load () {
      this.loading = true
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/not-started`)
        if (data.type === 'unavailable' || !data.type) {
          // not a Canvas course ADAPT can read the roster of: nothing to show
          this.loaded = false
        } else {
          this.error = data.type === 'success' ? '' : data.message
          this.students = data.students || []
          this.loaded = true
        }
      } catch (error) {
        this.loaded = false
      }
      this.loading = false
    },
    async copyEmails () {
      try {
        await copyText(this.emails.join(', '))
        this.$noty.success(this.emails.length === 1 ? 'The email has been copied.' : `${this.emails.length} emails have been copied.`)
      } catch (error) {
        this.$noty.error('The emails could not be copied.')
      }
    }
  }
}
</script>

<template>
  <!-- Grade Tracking: who changed which scores, for a course or one assignment, newest first -->
  <b-card :header="scope === 'course' ? 'default' : null"
          :header-html="scope === 'course' ? '<h2 class=&quot;h7 mb-0&quot;>Grade Tracking</h2>' : null"
          class="grade-tracking"
  >
    <p class="small text-muted">
      Every score a person changes: in the Open Grader, with a gradebook override, with the Regrader, by overriding
      or uploading assignment totals, or by changing a rubric. Scores students earn from their own submissions
      aren't listed.
    </p>
    <b-form-row class="mb-2">
      <b-col v-if="scope === 'course'" md="4" class="mb-2">
        <b-form-select v-model="filter.assignment_id"
                       :options="withAll(options.assignments, 'All assignments')"
                       size="sm"
                       aria-label="Assignment"
                       @change="filterChanged"
        />
      </b-col>
      <b-col v-else md="3" class="mb-2">
        <b-form-select v-model="filter.question_id"
                       :options="withAll(options.questions, 'All questions')"
                       size="sm"
                       aria-label="Question"
                       @change="filterChanged"
        />
      </b-col>
      <b-col md="3" class="mb-2">
        <b-form-select v-model="filter.student_user_id"
                       :options="withAll(options.students, 'All students')"
                       size="sm"
                       aria-label="Student"
                       @change="filterChanged"
        />
      </b-col>
      <b-col md="3" class="mb-2">
        <b-form-select v-model="filter.changed_by_user_id"
                       :options="withAll(options.changed_by, 'Changed by anyone')"
                       size="sm"
                       aria-label="Changed by"
                       @change="filterChanged"
        />
      </b-col>
      <b-col :md="scope === 'course' ? 2 : 3" class="mb-2">
        <b-form-select v-model="filter.method"
                       :options="withAll(options.methods, 'Any method')"
                       size="sm"
                       aria-label="Method"
                       @change="filterChanged"
        />
      </b-col>
    </b-form-row>
    <div class="d-flex flex-wrap align-items-center mb-2">
      <label for="grade-tracking-from" class="small mb-0 mr-1">From</label>
      <b-form-input id="grade-tracking-from"
                    v-model="filter.from"
                    type="date"
                    size="sm"
                    class="grade-tracking-date mr-2"
                    @change="filterChanged"
      />
      <label for="grade-tracking-to" class="small mb-0 mr-1">to</label>
      <b-form-input id="grade-tracking-to"
                    v-model="filter.to"
                    type="date"
                    size="sm"
                    class="grade-tracking-date mr-2"
                    @change="filterChanged"
      />
      <b-button v-if="filtersSet" size="sm" variant="link" class="p-0" @click="clearFilters">
        Clear filters
      </b-button>
      <a class="btn btn-sm btn-primary link-outline-primary-btn ml-auto"
         :href="downloadUrl"
      >
        <b-icon-download class="mr-1" aria-hidden="true" />Download
      </a>
    </div>

    <b-alert v-if="errorMessage" show variant="danger">
      {{ errorMessage }}
    </b-alert>
    <b-table ref="table"
             :aria-label="scope === 'course' ? 'Grade changes in this course' : 'Grade changes in this assignment'"
             striped
             hover
             small
             responsive
             show-empty
             no-local-sorting
             :busy="isLoading"
             :items="rows"
             :fields="fields"
             :sort-by.sync="sortBy"
             :sort-desc.sync="sortDesc"
             sort-icon-left
             @sort-changed="sortChanged"
    >
      <template #empty>
        <p class="text-muted text-center my-3 mb-0">
          {{ filtersSet ? 'No score changes match these filters.' : 'No scores have been changed by hand yet.' }}
        </p>
      </template>
      <template #table-busy>
        <div class="text-center my-3">
          <b-spinner small class="mr-1" /> Loading...
        </div>
      </template>
      <template #cell(question)="data">
        <span :title="data.item.question_title || null">{{ data.item.question }}</span>
      </template>
      <template #cell(student)="data">
        <span :title="data.item.student_email">{{ data.item.student }}</span>
      </template>
    </b-table>
    <div v-if="total > perPage" class="d-flex flex-wrap align-items-center">
      <b-pagination v-model="page"
                    :total-rows="total"
                    :per-page="perPage"
                    size="sm"
                    class="mb-0"
                    aria-label="Pages of score changes"
                    @input="getLog"
      />
      <span class="small text-muted ml-2">{{ total }} changes</span>
    </div>
  </b-card>
</template>

<script>
import axios from 'axios'

const EMPTY_FILTER = {
  assignment_id: null,
  question_id: null,
  student_user_id: null,
  changed_by_user_id: null,
  method: null,
  from: '',
  to: ''
}

export default {
  name: 'GradeTracking',
  props: {
    // 'course' (Course Properties) or 'assignment' (Assignment Information)
    scope: {
      type: String,
      required: true
    },
    id: {
      type: [Number, String],
      required: true
    }
  },
  data: () => ({
    rows: [],
    total: 0,
    page: 1,
    perPage: 50,
    sortBy: 'date',
    sortDesc: true,
    filter: { ...EMPTY_FILTER },
    options: { assignments: [], questions: [], students: [], changed_by: [], methods: [] },
    isLoading: false,
    errorMessage: '',
    loadNumber: 0
  }),
  computed: {
    fields () {
      const fields = [
        { key: 'date', label: 'Date', sortable: true, thClass: 'text-nowrap', tdClass: 'text-nowrap' },
        { key: 'assignment', label: 'Assignment', sortable: true },
        { key: 'question', label: 'Question', sortable: true, tdClass: 'text-nowrap' },
        { key: 'student', label: 'Student', sortable: true, isRowHeader: true, tdClass: 'font-weight-normal' },
        { key: 'changed_by', label: 'Changed By', sortable: true },
        { key: 'method', label: 'Method', sortable: true },
        { key: 'old_score', label: 'Original', sortable: true, thClass: 'text-right', tdClass: 'text-right' },
        { key: 'new_score', label: 'New', sortable: true, thClass: 'text-right', tdClass: 'text-right' }
      ]
      return this.scope === 'course' ? fields : fields.filter(field => field.key !== 'assignment')
    },
    endpoint () {
      return `/api/grade-logs/${this.scope}/${this.id}`
    },
    params () {
      const params = { sort_by: this.sortBy, sort_desc: this.sortDesc ? 1 : 0 }
      Object.keys(this.filter).forEach(key => {
        if (this.filter[key] !== null && this.filter[key] !== '') {
          params[key] = this.filter[key]
        }
      })
      return params
    },
    downloadUrl () {
      return `${this.endpoint}?${new URLSearchParams({ ...this.params, download: 1 }).toString()}`
    },
    filtersSet () {
      return Object.keys(EMPTY_FILTER).some(key => this.filter[key] !== EMPTY_FILTER[key])
    }
  },
  mounted () {
    this.getLog()
  },
  methods: {
    withAll (options, text) {
      return [{ value: null, text }, ...(options || [])]
    },
    // sorting is done by the server, across every page of the log
    sortChanged (context) {
      this.sortBy = context.sortBy || 'date'
      this.sortDesc = context.sortDesc
      this.page = 1
      this.getLog()
    },
    filterChanged () {
      this.page = 1
      this.getLog()
    },
    clearFilters () {
      this.filter = { ...EMPTY_FILTER }
      this.filterChanged()
    },
    async getLog () {
      // only the latest request fills the table, so quick filter changes can't show an older answer
      const loadNumber = ++this.loadNumber
      this.isLoading = true
      this.errorMessage = ''
      try {
        const { data } = await axios.get(this.endpoint, {
          params: { ...this.params, page: this.page, per_page: this.perPage }
        })
        if (loadNumber !== this.loadNumber) {
          return
        }
        if (data.type !== 'success') {
          this.errorMessage = data.message
          this.rows = []
          this.total = 0
        } else {
          this.rows = data.rows
          this.total = data.total
          this.options = { ...this.options, ...data.filters }
        }
      } catch (error) {
        if (loadNumber === this.loadNumber) {
          this.errorMessage = error.message
        }
      }
      if (loadNumber === this.loadNumber) {
        this.isLoading = false
      }
    }
  }
}
</script>

<style scoped>
.grade-tracking-date {
  width: 160px;
}
</style>

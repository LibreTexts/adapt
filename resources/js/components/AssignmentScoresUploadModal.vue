<template>
  <b-modal
    id="modal-upload-assignment-scores"
    title="Upload Assignment Scores"
    size="lg"
    @show="reset"
  >
    <p>
      Uploaded scores replace each student's <strong>total</strong> for this assignment, the same as clicking a
      student's Total Points.<span v-if="!isExternal"> Question scores aren't changed.</span>
    </p>
    <div class="mb-3">
      <span class="font-weight-bold">Step 1: Download the template.</span>
      It lists your students with their current scores (a dash means no score yet).
      <a class="btn btn-sm btn-primary link-outline-primary-btn float-right"
         :href="`/api/assignments/download-users-for-assignment-override/${assignmentId}`"
      >
        <b-icon-download class="mr-1" aria-hidden="true"/>Download Template
      </a>
    </div>
    <div class="mb-3">
      <p class="font-weight-bold mb-1">
        Step 2: Fill in the Score column and upload the file.
      </p>
      <p class="small text-muted mb-2">
        Change the scores you want to update and keep the User Id, Name, and Score header. Scores you leave as they
        are, blanks, and dashes are skipped.
      </p>
      <b-form-file
        v-model="file"
        accept=".csv"
        placeholder="Choose a csv file or drop it here..."
        drop-placeholder="Drop file here..."
        :state="errorMessage ? false : null"
        @input="errorMessage = ''; changes = []"
      />
      <b-form-invalid-feedback :state="errorMessage ? false : null">
        {{ errorMessage }}
      </b-form-invalid-feedback>
      <div class="text-right mt-2">
        <b-button size="sm" variant="info" :disabled="!file || uploading" @click="upload">
          <b-spinner v-if="uploading" small type="grow"/>
          <b-icon-upload v-else class="mr-1" aria-hidden="true"/>Upload
        </b-button>
      </div>
    </div>
    <div v-if="uploaded">
      <p class="font-weight-bold mb-1">
        Step 3: Review and save.
      </p>
      <p v-if="!changes.length" class="text-muted">
        The file has no scores to update.
      </p>
      <b-table
        v-else
        aria-label="Scores to update"
        striped
        small
        sticky-header="400px"
        :fields="changeFields"
        :items="changes"
      />
    </div>
    <template #modal-footer>
      <b-button size="sm" variant="secondary" @click="$bvModal.hide('modal-upload-assignment-scores')">
        Cancel
      </b-button>
      <b-button size="sm"
                variant="primary"
                :disabled="!changes.length || saving"
                @click="save"
      >
        <b-spinner v-if="saving" small type="grow"/>
        Save {{ changes.length }} {{ changes.length === 1 ? 'Score' : 'Scores' }}
      </b-button>
    </template>
  </b-modal>
</template>

<script>
import axios from 'axios'

export default {
  name: 'AssignmentScoresUploadModal',
  props: {
    assignmentId: {
      type: [Number, String],
      required: true
    },
    isExternal: {
      type: Boolean,
      default: false
    }
  },
  data: () => ({
    file: null,
    uploading: false,
    uploaded: false,
    saving: false,
    errorMessage: '',
    changes: [],
    changeFields: [
      { key: 'name', label: 'Name' },
      { key: 'current_score', label: 'Current Total' },
      { key: 'override_score', label: 'New Total' }
    ]
  }),
  methods: {
    reset () {
      this.file = null
      this.uploading = false
      this.uploaded = false
      this.saving = false
      this.errorMessage = ''
      this.changes = []
    },
    async upload () {
      this.errorMessage = ''
      this.changes = []
      this.uploaded = false
      this.uploading = true
      try {
        const formData = new FormData()
        formData.append('overrideScoresFile', this.file)
        formData.append('_method', 'put')
        const { data } = await axios.post(`/api/scores/${this.assignmentId}/upload-override-scores`, formData)
        if (data.type === 'error') {
          this.errorMessage = data.override_score_errors
            ? 'These students have scores that are not numbers of 0 or more: ' + data.override_score_errors.join(', ')
            : data.message
        } else {
          // blank and dashed scores come back as '' and are left alone
          this.changes = data.from_to_scores.filter(row => row.override_score !== '' && row.override_score !== null)
          this.uploaded = true
        }
      } catch (error) {
        this.errorMessage = error.message.includes('status code 413') ? 'The maximum size allowed is 10MB.' : error.message
      }
      this.uploading = false
    },
    async save () {
      this.saving = true
      try {
        const { data } = await axios.patch(`/api/scores/override-scores/${this.assignmentId}`,
          { overrideScores: this.changes })
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          this.$bvModal.hide('modal-upload-assignment-scores')
          this.$emit('scores-updated')
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.saving = false
    }
  }
}
</script>

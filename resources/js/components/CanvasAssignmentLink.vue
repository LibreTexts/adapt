<template>
  <b-modal id="modal-canvas-assignment-link"
           :title="assignment ? `${assignment.name}: Link to Canvas` : 'Link to Canvas'"
           size="lg"
           hide-header-close
           no-close-on-backdrop
           no-close-on-esc
  >
    <div v-if="loading" class="text-center my-3">
      <b-spinner small /> Getting the assignments from Canvas...
    </div>
    <p v-else-if="error" class="text-danger">
      {{ error }}
    </p>
    <template v-else-if="info && info.linked">
      <p v-if="!info.missing">
        <strong>{{ assignment.name }}</strong> is linked to the Canvas assignment
        <strong>{{ info.lms_assignment.name }}</strong><span v-if="courseName"> in your Canvas course
          <strong>{{ courseName }}</strong></span>.
        <a v-if="info.lms_assignment.url" :href="info.lms_assignment.url" target="_blank" rel="noopener">Open it in Canvas</a>
      </p>
      <p v-else class="text-danger">
        <strong>{{ assignment.name }}</strong> is linked to a Canvas assignment that no longer exists (it was probably
        deleted in Canvas), so it isn't synced. Nothing was deleted in ADAPT. To fix it, either restore the assignment
        in Canvas (go to your Canvas course's address followed by /undelete) and the sync carries on by itself, or
        unlink it here and link it to another Canvas assignment or create a new one.
      </p>
      <p class="small text-muted mb-0">
        Unlinking doesn't delete anything in Canvas. Grades stop going to Canvas for this assignment, and so does the
        two-way sync, until it's linked again. ADAPT remembers which Canvas assignment it was, so linking it again
        offers the same one first, even if it's been renamed in Canvas.
      </p>
    </template>
    <template v-else-if="info">
      <p>
        <strong>{{ assignment.name }}</strong> isn't linked to a Canvas assignment, so students can't open it from
        Canvas and grades aren't sent there. Choose the Canvas assignment to link it to:
      </p>
      <b-form-radio-group v-model="choice" stacked>
        <b-form-radio v-for="option in info.options" :key="`canvas-option-${option.id}`" :value="option.id">
          {{ option.name }}
          <span v-if="option.id === info.suggested_id" class="text-muted small">
            ({{ info.suggested_reason === 'previous' ? 'linked to it before' : 'same name' }})
          </span>
        </b-form-radio>
        <b-form-radio value="new">
          Create a new Canvas assignment
        </b-form-radio>
      </b-form-radio-group>
      <p v-if="!info.options.length" class="small text-muted mt-2 mb-0">
        Every assignment in your Canvas course is already linked to an ADAPT assignment.
      </p>
      <p v-if="choice && choice !== 'new' && !(choice === info.suggested_id && info.suggested_reason === 'previous')"
         class="small text-muted mt-2 mb-0"
      >
        This Canvas assignment's settings will be made to match ADAPT's, as when a course is linked.
      </p>
    </template>
    <template #modal-footer>
      <b-button size="sm" @click="$bvModal.hide('modal-canvas-assignment-link')">
        {{ info && !info.linked ? 'Cancel' : 'Close' }}
      </b-button>
      <b-button v-if="info && info.linked"
                size="sm"
                variant="danger"
                :disabled="working"
                @click="unlink"
      >
        Unlink
      </b-button>
      <b-button v-if="info && !info.linked"
                size="sm"
                variant="primary"
                :disabled="working || !choice"
                @click="link"
      >
        <b-spinner v-if="working" small />
        <span v-else>Link</span>
      </b-button>
    </template>
  </b-modal>
</template>

<script>
import axios from 'axios'

// The assignments page's link icon, for a course linked through the Canvas API: what one assignment is linked to (with
// a way to unlink it), or which Canvas assignment to link it to (LmsAssignmentLinkController,
// AssignmentController::unlinkFromLMS and linkToLMS).
export default {
  name: 'CanvasAssignmentLink',
  props: {
    courseName: {
      type: String,
      default: ''
    }
  },
  data: () => ({
    assignment: null,
    info: null,
    loading: false,
    error: '',
    choice: null,
    working: false
  }),
  methods: {
    async open (assignment) {
      this.assignment = assignment
      this.info = null
      this.error = ''
      this.choice = null
      this.loading = true
      this.$bvModal.show('modal-canvas-assignment-link')
      try {
        const { data } = await axios.get(`/api/assignments/${assignment.id}/lms-link`)
        if (data.type !== 'success') {
          this.error = data.message
        } else {
          this.info = data
          this.choice = data.linked ? null : (data.suggested_id || (data.options.length ? null : 'new'))
        }
      } catch (error) {
        this.error = error.message
      }
      this.loading = false
    },
    async unlink () {
      const confirmed = await this.$bvModal.msgBoxConfirm(
        `Unlink ${this.assignment.name} from Canvas? Nothing is deleted in Canvas, but grades and the sync stop for this assignment until it's linked again.`, {
          title: 'Unlink from Canvas?',
          buttonSize: 'sm',
          okVariant: 'danger',
          okTitle: 'Unlink',
          cancelTitle: 'Cancel',
          hideHeaderClose: true,
          noCloseOnBackdrop: true,
          noCloseOnEsc: true,
          centered: true
        })
      if (!confirmed) {
        return
      }
      this.working = true
      try {
        const { data } = await axios.patch(`/api/assignments/${this.assignment.id}/unlink-from-lms`)
        this.$noty[data.type === 'error' ? 'error' : 'info'](data.message)
        if (data.type !== 'error') {
          this.$bvModal.hide('modal-canvas-assignment-link')
          this.$emit('changed')
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.working = false
    },
    async link () {
      this.working = true
      try {
        const payload = this.choice === 'new' ? { create_new: true } : { lms_assignment_id: this.choice }
        const { data } = await axios.patch(`/api/assignments/${this.assignment.id}/link-to-lms`, payload)
        if (data.type === 'success') {
          this.$noty.success(`${this.assignment.name} is linked to Canvas.`)
          this.$bvModal.hide('modal-canvas-assignment-link')
          this.$emit('changed')
        } else {
          this.$noty.error(data.message)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.working = false
    }
  }
}
</script>

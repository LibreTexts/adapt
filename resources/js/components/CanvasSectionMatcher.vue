<template>
  <div>
    <div v-if="loading" class="text-center my-3">
      <b-spinner small /> Getting the sections from Canvas...
    </div>
    <b-alert :show="!loading && Boolean(error)" variant="danger">
      {{ error }}
    </b-alert>
    <div v-if="!loading && !error">
      <p>
        Match each ADAPT section with its Canvas section. Students are then placed in the ADAPT section that goes with
        their Canvas section, and each section's dates are kept the same on both sides. Once matched, an
        ADAPT section takes its Canvas section's name.
      </p>
      <CanvasSectionsPermissionNote :course-id="courseId" :status="sectionsInCanvas"/>
      <table class="table table-sm small">
        <thead>
          <tr>
            <th scope="col">
              ADAPT section
            </th>
            <th scope="col">
              Canvas section
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="section in adaptSections" :key="`match-${section.id}`">
            <td class="align-middle">
              {{ section.name }}
              <span class="text-muted">({{ section.students === 1 ? '1 student' : `${section.students} students` }})</span>
            </td>
            <td>
              <b-form-select v-model="choices[section.id]"
                             size="sm"
                             :aria-label="`Canvas section for ${section.name}`"
              >
                <b-form-select-option :value="null" disabled>
                  Choose a Canvas section...
                </b-form-select-option>
                <b-form-select-option v-for="canvasSection in canvasSections"
                                      :key="`option-${section.id}-${canvasSection.id}`"
                                      :value="canvasSection.id"
                                      :disabled="takenByOther(canvasSection.id, section.id)"
                >
                  {{ canvasSection.name }} ({{ canvasSection.students === 1 ? '1 student' : `${canvasSection.students} students` }})
                </b-form-select-option>
                <b-form-select-option v-if="sectionsInCanvas === 'allowed' && !section.canvas_section_id" value="new">
                  Create it in Canvas as "{{ section.name }}"
                </b-form-select-option>
                <b-form-select-option value="">
                  Leave unmatched (ADAPT only)
                </b-form-select-option>
              </b-form-select>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-if="toCreate.length" class="small mb-2">
        <strong>Created in Canvas when you save:</strong> {{ toCreate.join(', ') }}. Students you add to them in Canvas
        are then placed in them in ADAPT.
      </p>
      <p v-if="leftOutAdapt.length" class="small mb-2">
        <strong>Left unmatched in ADAPT:</strong> {{ leftOutAdapt.join(', ') }}. Their dates aren't sent to Canvas,
        and students aren't placed in them automatically (you can still move students there yourself).
      </p>
      <div v-if="notChosenCanvas.length" class="small mb-2">
        <strong>Canvas sections not matched with an ADAPT section:</strong>
        <div v-for="section in notChosenCanvas" :key="`canvas-${section.id}`" class="d-flex align-items-center mt-1">
          <span class="mr-2">{{ section.name }} ({{ section.students === 1 ? '1 student' : `${section.students} students` }})</span>
          <b-form-checkbox v-model="addInAdapt" :value="section.id" size="sm">
            Add it to ADAPT as a new section
          </b-form-checkbox>
        </div>
        <span v-if="leftOutCanvas.length" class="d-block mt-1">
          Students in a Canvas section that isn't matched stay in whichever ADAPT section they're in.
        </span>
      </div>
      <p v-if="!complete" class="small text-danger mb-0">
        Please choose a Canvas section, or "Leave unmatched", for each ADAPT section.
      </p>
    </div>
  </div>
</template>

<script>
import axios from 'axios'
import CanvasSectionsPermissionNote from '~/components/CanvasSectionsPermissionNote.vue'

export default {
  name: 'CanvasSectionMatcher',
  components: { CanvasSectionsPermissionNote },
  props: {
    courseId: {
      type: Number,
      required: true
    },
    syncEnabled: {
      type: Boolean,
      default: false
    }
  },
  data: () => ({
    loading: true,
    error: '',
    adaptSections: [],
    canvasSections: [],
    choices: {},
    original: {},
    unmatched: 0,
    sectionsInCanvas: null,
    // Canvas sections to add to ADAPT as new sections, matched with them
    addInAdapt: []
  }),
  computed: {
    complete () {
      return this.adaptSections.every(section => this.choices[section.id] !== null && this.choices[section.id] !== undefined)
    },
    chosen () {
      return Object.values(this.choices).filter(choice => choice && choice !== 'new')
    },
    toCreate () {
      return this.adaptSections.filter(section => this.choices[section.id] === 'new').map(section => section.name)
    },
    leftOutAdapt () {
      return this.adaptSections.filter(section => this.choices[section.id] === '').map(section => section.name)
    },
    notChosenCanvas () {
      return this.canvasSections.filter(section => !this.chosen.includes(section.id))
    },
    leftOutCanvas () {
      return this.notChosenCanvas
        .filter(section => !this.addInAdapt.includes(section.id) && section.students > 0)
        .map(section => `${section.name} (${section.students === 1 ? '1 student' : `${section.students} students`})`)
    }
  },
  mounted () {
    this.load()
  },
  methods: {
    async load () {
      this.loading = true
      this.error = ''
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/sections`)
        if (data.type !== 'success') {
          this.error = data.message || "ADAPT couldn't get the Canvas sections."
        } else {
          this.adaptSections = data.adapt_sections
          this.canvasSections = data.canvas_sections
          this.unmatched = data.unmatched
          this.sectionsInCanvas = data.sections_in_canvas || null
          const choices = {}
          data.adapt_sections.forEach(section => {
            choices[section.id] = section.canvas_section_id ||
              section.suggested_canvas_section_id ||
              (section.unpaired ? '' : null)
          })
          // each side has one section: they go together
          if (data.adapt_sections.length === 1 && data.canvas_sections.length === 1 && choices[data.adapt_sections[0].id] === null) {
            choices[data.adapt_sections[0].id] = data.canvas_sections[0].id
          }
          this.choices = choices
          this.original = Object.assign({}, choices)
          this.addInAdapt = []
        }
      } catch (error) {
        this.error = error.message
      }
      this.loading = false
      this.$emit('loaded', { unmatched: this.unmatched, error: this.error })
    },
    takenByOther (canvasSectionId, sectionId) {
      return Object.keys(this.choices).some(id => +id !== +sectionId && this.choices[id] === canvasSectionId)
    },
    /**
     * Saves the pairs; resolves true when saved.
     */
    async save () {
      if (!this.complete) {
        return false
      }
      // changing a pair that students were already placed by moves them: say so first
      const changed = this.adaptSections.filter(section =>
        section.canvas_section_id && this.choices[section.id] !== section.canvas_section_id && section.students > 0)
      if (changed.length && this.syncEnabled) {
        const confirmed = await this.$bvModal.msgBoxConfirm(
          `You changed the Canvas section for ${changed.map(section => section.name).join(', ')}. Students will be moved to match their Canvas sections, which can change which dates apply to them.`, {
            title: 'Move Students?',
            buttonSize: 'sm',
            okTitle: 'Save and move students',
            cancelTitle: 'Cancel',
            hideHeaderClose: true,
            noCloseOnBackdrop: true,
            noCloseOnEsc: true,
            centered: true
          })
        if (!confirmed) {
          return false
        }
      }
      // ADAPT changing Canvas: say what will be added there first
      if (this.toCreate.length) {
        const confirmed = await this.$bvModal.msgBoxConfirm(
          `These sections will be added to your Canvas course: ${this.toCreate.join(', ')}. ADAPT can't delete sections in Canvas, so removing one later is done in Canvas.`, {
            title: 'Create Sections in Canvas?',
            buttonSize: 'sm',
            okTitle: 'Save and create in Canvas',
            cancelTitle: 'Cancel',
            hideHeaderClose: true,
            noCloseOnBackdrop: true,
            noCloseOnEsc: true,
            centered: true
          })
        if (!confirmed) {
          return false
        }
      }
      try {
        const pairs = {}
        this.adaptSections.forEach(section => {
          pairs[section.id] = this.choices[section.id] || null
        })
        const added = this.notChosenCanvas.filter(section => this.addInAdapt.includes(section.id)).map(section => section.id)
        const unpaired = this.notChosenCanvas.filter(section => !added.includes(section.id)).map(section => section.id)
        const { data } = await axios.post(`/api/canvas-sync/courses/${this.courseId}/sections`, {
          pairs,
          unpaired_canvas_section_ids: unpaired,
          add_in_adapt_canvas_section_ids: added
        })
        if (!data || !data.type) {
          this.$noty.error('ADAPT could not save the sections. Please try again.')
          return false
        }
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          this.$emit('saved')
          return true
        }
        if (data.saved) {
          // saved, except a section Canvas wouldn't create: show where things stand now
          await this.load()
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      return false
    }
  }
}
</script>

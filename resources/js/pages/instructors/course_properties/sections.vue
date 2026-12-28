<template>
  <div>
    <AllFormErrors :all-form-errors="allFormErrors" :modal-id="'modal-form-errors-sections'"/>
    <b-modal id="modal-sections-match-canvas"
             title="Match Sections with Canvas"
             size="lg"
             hide-header-close
             no-close-on-backdrop
             no-close-on-esc
    >
      <CanvasSectionMatcher v-if="matcherShown"
                            ref="sectionMatcher"
                            :course-id="+courseId"
                            :sync-enabled="true"
                            @saved="matchingSaved"
      />
      <template #modal-footer>
        <b-button size="sm" @click="$bvModal.hide('modal-sections-match-canvas'); matcherShown = false">
          Cancel
        </b-button>
        <b-button size="sm" variant="primary" :disabled="savingMatches" @click="saveMatches">
          Save
        </b-button>
      </template>
    </b-modal>
    <b-modal
      id="modal-delete-section"
      ref="modal"
      title="Confirm Delete Section"
      ok-title="Yes, delete section!"
      hide-header-close
      no-close-on-backdrop
      no-close-on-esc
    >
      <template v-if="numberOfEnrolledUsers">
        <p>By deleting the section, you will also delete:</p>
        <ol>
          <li>All assignments associated with the section</li>
          <li>All submitted student responses</li>
          <li>All student scores</li>
        </ol>
      </template>
      <p v-if="deletingMatched">
        <strong>Its Canvas section stays in Canvas:</strong> ADAPT doesn't delete Canvas sections or change who's in
        them. If students are still in that Canvas section, they're still in the Canvas course, so the next sync adds
        them back to this course, in its first section, without the work they had in this section (it's deleted with
        it). If the section should go, move its students in Canvas first, or remove the section in Canvas too
        (Canvas course Settings, then Sections).
      </p>
      <b-alert :show="numberOfEnrolledUsers > 0" variant="danger">
        <span class="font-weight-bold">Warning! You are about to remove {{ numberOfEnrolledUsers }} {{ numberOfEnrolledUsers === 1 ? 'student' : 'students' }} from this section along with all of their submission data and scores.  This action cannot be undone.
        </span>
      </b-alert>
      <b-form-group label-for="delete-section-confirm" class="mb-0">
        <template v-slot:label>
          To confirm, type the section's name, <strong>{{ deletingName }}</strong>:
        </template>
        <b-form-input id="delete-section-confirm"
                      v-model="deleteConfirmText"
                      size="sm"
                      autocomplete="off"
                      @keydown.enter.prevent="deleteConfirmed && handleDeleteSection()"
        />
      </b-form-group>
      <template #modal-footer>
        <b-button
          size="sm"
          class="float-right"
          @click="$bvModal.hide('modal-delete-section')"
        >
          Cancel
        </b-button>
        <b-button
          variant="danger"
          size="sm"
          class="float-right"
          :disabled="!deleteConfirmed"
          @click="handleDeleteSection"
        >
          Delete section
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-section"
             ref="modal"
             :title="sectionId ? 'Edit Section Name' : 'Add Section'"
    >
      <template v-if="canvasSyncOn && !sectionId">
        <div v-if="sectionsInCanvas === 'allowed'" class="mb-3">
          <b-form-checkbox v-model="sectionForm.create_in_canvas" size="sm">
            Also create it in your Canvas course, and match the two
          </b-form-checkbox>
          <p class="small text-muted mt-1 mb-0">
            <span v-if="sectionForm.create_in_canvas">Students you add to it in Canvas are then placed in it in ADAPT.</span>
            <span v-else>It's then in ADAPT only, and nobody is placed in it automatically until you match it with a
              Canvas section ("Match sections" on the course's assignments page).</span>
          </p>
        </div>
        <p v-else class="small">
          This course's sections come from Canvas. A section added here isn't created in Canvas: create it in Canvas
          too (Canvas course Settings, then Sections), then match the two on the course's assignments page ("Match
          sections"). Until then, nobody is placed in it automatically.
        </p>
      </template>
      <template v-if="canvasNamed">
        <p v-if="sectionsInCanvas === 'allowed'" class="small">
          This section's name comes from its Canvas section, so renaming it here renames it in Canvas too.
        </p>
        <p v-else class="small">
          This section's name comes from its Canvas section, so it can't be changed here: rename it in Canvas (Canvas
          course Settings, then Sections), and ADAPT picks up the new name at the next sync.
        </p>
      </template>
      <RequiredText/>
      <b-form-group
        label-cols-sm="5"
        label-cols-lg="4"
        label-for="section_name"
      >
        <template v-slot:label>
          Section Name*
        </template>
        <b-form-input
          id="section_name"
          v-model="sectionForm.name"
          :disabled="canvasNamed && sectionsInCanvas !== 'allowed'"
          type="text"
          required
          placeholder=""
          :class="{ 'is-invalid': sectionForm.errors.has('name') }"
          @keydown="sectionForm.errors.clear('name')"
        />
        <has-error :form="sectionForm" field="name"/>
      </b-form-group>
      <b-form-group
        label-cols-sm="5"
        label-cols-lg="4"
        label-for="crn"
      >
        <template v-slot:label>
          CRN*
        </template>

        <b-form-input
          id="crn"
          v-model="sectionForm.crn"
          type="text"
          placeholder=""
          required
          :class="{ 'is-invalid': sectionForm.errors.has('crn') }"
          @keydown="sectionForm.errors.clear('crn')"
        />
        <has-error :form="sectionForm" field="crn"/>
      </b-form-group>
      <template #modal-footer>
        <b-button
          size="sm"
          class="float-right"
          @click="$bvModal.hide('modal-section')"
        >
          Cancel
        </b-button>
        <b-button
          variant="primary"
          size="sm"
          class="float-right"
          @click="submitSectionForm()"
        >
          Submit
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
      <div v-if="!isLoading && user.role === 2">
        <div v-if="!viewStudentAccessCodes">
          <b-alert :show="true" variant="info">
            <span class="font-weight-bold">You current don't have the ability to create new sections.</span>
          </b-alert>
        </div>
        <div v-else>
          <WhitelistedDomains :course-id="+courseId"/>
          <b-card header="default" header-html="<h2 class=&quot;h7&quot;>General Information</h2>">
            <b-card-text>
              <div v-if="user.email !== 'commons@libretexts.org'">
                <p>
                  This course currently runs from
                  <span class="font-weight-bold">{{
                      $moment(courseStartDate, 'YYYY-MM-DD').format('MMMM DD, YYYY')
                    }}</span> to
                  <span class="font-weight-bold">{{
                      $moment(courseEndDate, 'YYYY-MM-DD').format('MMMM DD, YYYY')
                    }}</span>.
                  <span v-if="!canvasSyncOn">The access codes will only be valid within the start and end dates of
                  this course.</span> If you need to change these dates, you can always do so
                  <a href="" @click.prevent="$router.push({name: 'course_properties.general_info'})">here</a>.
                </p>
                <p v-if="canvasSyncOn">
                  <span class="font-weight-bold">Sections come from Canvas.</span> This course's two-way Canvas sync
                  is on, so students are placed in the section matched with their Canvas section, and no access
                  codes are needed. A new Canvas section shows up below with a "Match sections" button (you can
                  also match sections from the course's assignments page, "Status and log" &rarr;
                  "Sections"). A matched section has its Canvas section's name, and a section renamed in Canvas
                  is renamed here at the next sync.
                </p>
                <CanvasSectionsPermissionNote v-if="canvasSyncOn" :course-id="+courseId" :status="sectionsInCanvas"/>
                <b-alert v-if="canvasSyncOn && newCanvasSections.length" show variant="info">
                  <strong>{{ newCanvasSections.length === 1 ? 'A Canvas section isn\'t' : `${newCanvasSections.length} Canvas sections aren't` }}
                    matched with an ADAPT section yet:</strong>
                  {{ newCanvasSections.map(section => `${section.name} (${section.students === 1 ? '1 student' : `${section.students} students`})`).join(', ') }}.
                  For now, students in {{ newCanvasSections.length === 1 ? 'it' : 'them' }} go into
                  {{ sections.length ? sections[0].name : 'the first section' }}. Once you match
                  {{ newCanvasSections.length === 1 ? 'it' : 'them' }} with an ADAPT section, the next sync moves
                  those students there automatically: they get that section's dates, and anything they've already
                  submitted stays as it is.
                  <div class="mt-2">
                    <b-button size="sm" variant="primary" @click="openMatcher">
                      Match sections
                    </b-button>
                  </div>
                </b-alert>
                <div v-if="canvasSyncOn" class="mb-2">
                  <b-button size="sm" variant="outline-primary" :disabled="checkingCanvas" @click="checkCanvasSections">
                    <b-spinner v-if="checkingCanvas" small/>
                    <span v-else>Check Canvas for section changes</span>
                  </b-button>
                  <p class="small text-muted mt-1 mb-0">
                    Cross-listed sections work like any other: once a Canvas admin cross-lists a section into this
                    course, click the button above and match it, and its students are placed in it in ADAPT.
                  </p>
                </div>
                <b-table striped hover :fields="tableFields" :items="sections" title="Sections">
                  <template v-slot:head(access_code)>
                    Access Code  <QuestionCircleTooltip id="access_code_for_non_lms_entry_tooltip"
                                                        v-show="isLMS && !isLmsOnlyEntry && sections.length === 1"/>
                      <b-tooltip target="access_code_for_non_lms_entry_tooltip"
                                 delay="500"
                                 triggers="hover focus"
                      >
                       Your students can either use your school's LMS or use the ADAPT website directly to access their homework.  If they enter through your school's LMS, they
                        will be enrolled automatically in your course upon entering the first assignment and won't need an access code.<br><br>However, if they
                        enroll in the course through the ADAPT website, they will need to enter this access code in order to complete their enrollment.
                      </b-tooltip>
                  </template>
                  <template v-slot:head(crn)>
                    CRN
                    <QuestionCircleTooltip :id="'crn-tooltip'"/>
                    <b-tooltip target="crn-tooltip" triggers="hover focus" delay="500">
                      The Course Reference Number is the number that identifies a specific section of a course being
                      offered.<span v-if="canvasSyncOn"> It isn't used to match sections with Canvas: sections are
                      matched by name (the first time only) or by you under "Match sections".</span>
                    </b-tooltip>
                  </template>
                  <template v-slot:cell(name)="data">
                    {{ data.item.name }}
                    <b-badge v-if="canvasSyncOn && !data.item.lms_section_id"
                             v-b-tooltip.hover="{ title: 'This section isn\'t matched with a Canvas section, so the sync doesn\'t place students in it or copy its dates to Canvas. To match it, create the section in Canvas and then use Match sections (Status and log → Sections, on the assignments page).', delay: '500' }"
                             variant="secondary"
                             class="ml-2"
                             tabindex="0"
                             :aria-label="`${data.item.name} is only in ADAPT: not matched with a Canvas section`"
                    >
                      Only in ADAPT
                    </b-badge>
                  </template>
                  <template v-slot:cell(access_code)="data">
                    <div v-if="!isLMS || (isLMS && !isLmsOnlyEntry) || (sections.length > 1 && !canvasSyncOn)">
                      <span :id="`access_code-${data.item.id}`">
                        {{ data.item.access_code ? data.item.access_code : 'None Available' }}
                      </span>
                      <span v-if="data.item.access_code">
                        <a
                          href=""
                          class="pr-1"
                          :aria-label="`Copy access code for ${data.item.name}`"
                          @click.prevent="doCopy(`access_code-${data.item.id}`)"
                        >
                          <font-awesome-icon :icon="copyIcon"/>
                        </a>
                        </span>
                    </div>
                    <div v-else>
                      No access code required.
                      <QuestionCircleTooltip id="no_access_code_required_tooltip"/>
                      <b-tooltip target="no_access_code_required_tooltip"
                                 delay="500"
                                 triggers="hover focus"
                      >
                        <span v-if="canvasSyncOn">
                          Students don't need an access code: ADAPT enrolls them automatically when they open their
                          first assignment from Canvas, and places them in the section matched with their Canvas
                          section.
                        </span>
                        <span v-else>
                          You do not need to provide an access code for courses served through an LMS that only have a
                          single section. ADAPT will automatically enroll your students when they enter their first
                          assignment through your LMS.
                        </span>
                      </b-tooltip>
                    </div>
                  </template>
                  <template v-slot:cell(crn)="data">
                    {{ data.item.crn ? data.item.crn : 'None Provided' }}
                  </template>
                  <template v-slot:cell(actions)="data">
                    <div class="mb-0">
                      <b-tooltip :target="getTooltipTarget('edit',data.item.id)"
                                 delay="500"
                                 triggers="hover focus"
                      >
                        Edit Section
                      </b-tooltip>
                      <a :id="getTooltipTarget('edit',data.item.id)"
                         href=""
                         class="pr-1"
                         @click.prevent="initEditSection(data.item)"
                      >
                        <b-icon icon="pencil" class="text-muted" :aria-label="`Edit ${data.item.name}`"/>
                      </a>

                      <span v-if="data.index >0">
                        <b-tooltip :target="getTooltipTarget('deleteSection',data.item.id)"
                                   delay="500"
                                   triggers="hover focus"
                        >
                          Delete Section
                        </b-tooltip>
                        <a :id="getTooltipTarget('deleteSection',data.item.id)"
                           href=""
                           class="pr-1"
                           @click.prevent="confirmDeleteSection(data.item.id)"
                        >
                          <b-icon icon="trash"
                                  class="text-muted"
                                  :aria-label="`Delete ${data.item.name}`"
                          />
                        </a>
                      </span>
                      <span v-show="!canvasSyncOn && (!isLMS || sections.length >1)" class="text-info">
                        <b-tooltip :target="getTooltipTarget('refreshAccessCode',data.item.id)"
                                   delay="500"
                                   triggers="hover"
                        >

                          You can refresh the access code if you would like to render the current access code invalid.

                        </b-tooltip>
                        <a :id="getTooltipTarget('refreshAccessCode',data.item.id)"
                           href=""
                           class="pr-1"
                           @click.prevent="refreshAccessCode(data.item.id)"
                        >
                          <b-icon icon="arrow-repeat"
                                  class="text-muted"
                                  :aria-label="`Refresh access code for ${data.item.name}`"
                          />
                        </a>
                      </span>
                    </div>
                  </template>
                </b-table>
                <b-button class="float-right" size="sm" variant="primary" @click="initAddSection">
                  Add Section
                </b-button>
              </div>
              <div v-else>
                <b-alert :show="true" variant="info">
                  <span class="font-weight-bold">You cannot invite students to courses in the Commons.</span>
                </b-alert>
              </div>
            </b-card-text>
          </b-card>
        </div>
      </div>
    </div>
  </div>
</template>
<script>
import { getTooltipTarget, initTooltips } from '~/helpers/Tooptips'
import { canvasSyncEnabled } from '~/helpers/CanvasSyncConfirm'
import CanvasSectionsPermissionNote from '~/components/CanvasSectionsPermissionNote.vue'
import CanvasSectionMatcher from '~/components/CanvasSectionMatcher.vue'
import WhitelistedDomains from '~/components/WhitelistedDomains.vue'
import axios from 'axios'
import Form from 'vform'
import { mapGetters } from 'vuex'
import Loading from 'vue-loading-overlay'
import 'vue-loading-overlay/dist/vue-loading.css'
import AllFormErrors from '~/components/AllFormErrors'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { faCopy } from '@fortawesome/free-regular-svg-icons'
import { doCopy } from '~/helpers/Copy'
import { fixInvalid } from '~/helpers/accessibility/FixInvalid'

export default {
  middleware: 'auth',
  components: {
    Loading,
    WhitelistedDomains,
    AllFormErrors,
    FontAwesomeIcon,
    CanvasSectionsPermissionNote,
    CanvasSectionMatcher
  },
  metaInfo () {
    return { title: 'Course Sections' }
  },
  data: () => ({
    // Canvas sections not matched with an ADAPT section, and not left unmatched on purpose
    newCanvasSections: [],
    checkingCanvas: false,
    matcherShown: false,
    savingMatches: false,
    isLmsOnlyEntry: true,
    canvasSyncOn: false,
    sectionsInCanvas: null,
    editedSectionMatched: false,
    copyIcon: faCopy,
    allFormErrors: [],
    isLMS: false,
    courseId: '',
    courseStartDate: '',
    courseEndDate: '',
    viewStudentAccessCodes: true,
    sectionForm: new Form({
      name: '',
      crn: '',
      create_in_canvas: true,
      rename_in_canvas: true
    }),
    numberOfEnrolledUsers: 0,
    deleteConfirmText: '',
    sections: [],
    sectionId: false,
    isLoading: true,
    fields: [
      {
        key: 'name',
        label: 'Section',
        isRowHeader: true
      },
      'crn',
      'access_code',
      'actions'
    ]
  }),
  computed: {
    ...mapGetters({
      user: 'auth/user'
    }),
    // with the Canvas sync on, students are placed from Canvas: no access codes
    tableFields () {
      if (!this.canvasSyncOn) {
        return this.fields
      }
      return this.fields.filter(field => field !== 'access_code')
    },
    // editing a matched section's name with the sync on: the name is Canvas's
    canvasNamed () {
      return Boolean(this.canvasSyncOn && this.sectionId && this.editedSectionMatched)
    },
    deletingName () {
      const section = this.sections.find(section => +section.id === +this.sectionId)
      return section ? section.name : ''
    },
    // the instructor typed the section's name
    deleteConfirmed () {
      return Boolean(this.deletingName) && this.deleteConfirmText.trim() === this.deletingName.trim()
    },
    // the section being deleted, if it's matched with a Canvas section
    deletingMatched () {
      const section = this.sections.find(section => +section.id === +this.sectionId)
      return Boolean(this.canvasSyncOn && section && section.lms_section_id)
    }
  },
  async mounted () {
    this.doCopy = doCopy
    this.courseId = this.$route.params.courseId
    this.getTooltipTarget = getTooltipTarget
    initTooltips(this)
    this.courseId = this.$route.params.courseId
    await this.getSections(this.courseId)
    await this.canCreateStudentAccessCodes()
    this.canvasSyncOn = await canvasSyncEnabled(this.courseId)
    if (this.canvasSyncOn) {
      await this.getSectionsInCanvas()
      this.checkCanvasSections()
    }
    this.isLoading = false
  },
  methods: {
    // Canvas's sections, live: any not matched with an ADAPT section (and not left unmatched on purpose)
    async checkCanvasSections () {
      this.checkingCanvas = true
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/sections`)
        this.newCanvasSections = data.type === 'success'
          ? data.canvas_sections.filter(section => !section.paired && !section.unpaired)
          : []
        if (data.type === 'success') {
          // matched sections take their Canvas names when Canvas is checked
          await this.getSections(this.courseId)
        }
      } catch (error) {
        this.newCanvasSections = []
      }
      this.checkingCanvas = false
    },
    openMatcher () {
      this.matcherShown = true
      this.$bvModal.show('modal-sections-match-canvas')
    },
    async saveMatches () {
      this.savingMatches = true
      await this.$refs.sectionMatcher.save()
      this.savingMatches = false
    },
    async matchingSaved () {
      this.$bvModal.hide('modal-sections-match-canvas')
      this.matcherShown = false
      await this.getSections(this.courseId)
      await this.checkCanvasSections()
    },
    async canCreateStudentAccessCodes () {
      try {
        const { data } = await axios.get('/api/sections/can-create-student-access-codes')
        this.viewStudentAccessCodes = data.can_create_student_access_codes
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async confirmDeleteSection (sectionId) {
      this.sectionId = sectionId
      this.deleteConfirmText = ''
      try {
        const { data } = await axios.get(`/api/sections/real-enrolled-users/${this.sectionId}`)
        if (data.type === 'error') {
          this.$noty.error(data.message)
          return false
        }

        this.numberOfEnrolledUsers = data.has_enrolled_users ? data.number_of_enrolled_users : 0
        // a section matched with Canvas: always say what happens there first
        data.has_enrolled_users || this.deletingMatched
          ? this.$bvModal.show('modal-delete-section')
          : await this.handleDeleteSection()
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
        }
      }
    },
    async handleDeleteSection () {
      this.isLoading = true
      try {
        const { data } = await axios.delete(`/api/sections/${this.sectionId}`)
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          await this.getSections(this.courseId)
          this.$bvModal.hide('modal-delete-section')
        }
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
        }
      }
      this.isLoading = false
    },
    // whether ADAPT can create and rename this course's Canvas sections (optional, up to the school)
    async getSectionsInCanvas () {
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}`)
        this.sectionsInCanvas = data.type === 'success' ? (data.sections_in_canvas || null) : null
      } catch (error) {
        this.sectionsInCanvas = null
      }
    },
    initAddSection () {
      this.sectionId = false
      this.sectionForm.create_in_canvas = true
      this.sectionForm.crn = ''
      this.sectionForm.name = ''
      this.sectionForm.errors.clear()
      this.$bvModal.show('modal-section')
    },
    async submitSectionForm () {
      // only ask for a Canvas section if the instructor was actually offered the checkbox
      this.sectionForm.create_in_canvas = Boolean(this.sectionForm.create_in_canvas &&
        this.canvasSyncOn && this.sectionsInCanvas === 'allowed')
      try {
        const { data } = !this.sectionId ? await this.sectionForm.post(`/api/sections/${this.courseId}`)
          : await this.sectionForm.patch(`/api/sections/${this.sectionId}`)
        this.$noty[data.type](data.message)
        if (data.type !== 'error') {
          await this.getSections(this.courseId)
          this.$bvModal.hide('modal-section')
        }
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
        } else {
          this.$nextTick(() => fixInvalid())
          this.allFormErrors = this.sectionForm.errors.flatten()
          this.$bvModal.show('modal-form-errors-sections')
        }
      }
    },
    initEditSection (section) {
      this.sectionForm.errors.clear()
      this.sectionId = section.id
      this.editedSectionMatched = Boolean(section.lms_section_id)
      this.sectionForm.rename_in_canvas = true
      this.sectionForm.name = section.name
      this.sectionForm.crn = section.crn
      this.$bvModal.show('modal-section')
    },
    async getSections (courseId) {
      const { data } = await axios.get(`/api/sections/${courseId}`)
      if (data.type === 'error') {
        this.$noty.error(data.message)
        return false
      }
      this.sections = data.sections
      this.courseStartDate = data.course_start_date
      this.courseEndDate = data.course_end_date
      this.isLMS = data.is_lms
      this.isLmsOnlyEntry = data.is_lms_only_entry
    },
    async refreshAccessCode (sectionId) {
      try {
        const { data } = await axios.patch(`/api/sections/refresh-access-code/${sectionId}`)
        if (data.type === 'error') {
          this.$noty.error('We were not able to refresh your access code.')
          return false
        }
        this.$noty.success(data.message)
        await this.getSections(this.courseId)
      } catch (error) {
        this.$noty.error(error.message)
      }
    }
  }
}
</script>
<style>
body, html {
  overflow: visible;

}

svg:focus, svg:active:focus {
  outline: none !important;

}
</style>

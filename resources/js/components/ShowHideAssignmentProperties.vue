<template>
  <div>
    <div v-if="property ==='solutions_released'">
      <b-modal :id="`modal-confirm-release-assignment-solutions-with-non-released-questions-${assignment.id}`"
               title="Override non-released question solutions"
               no-close-on-esc
      >
        <p>
          You are about to release the solutions. In this assignment, some of your clicker questions can be viewed by your
          students but
          you are currently not sharing the solution with them.
        </p>
        <p>
          By releasing the solutions at the assignment level, the individual solutions
          will be released as well.
        </p>
        <template #modal-footer>
          <b-button
            size="sm"
            class="float-right"
            @click="$bvModal.hide(`modal-confirm-release-assignment-solutions-with-non-released-questions-${assignment.id}`);assignment['solutions_released'] = false"
          >
            Cancel
          </b-button>
          <b-button
            variant="primary"
            size="sm"
            class="float-right"
            @click="handleSubmitShowHideAssignmentProperty()"
          >
            Release All Solutions
          </b-button>
        </template>
      </b-modal>
    </div>
    <div v-if="thingToHide">
      <b-modal :id="`modal-deactivate-auto-release-${assignment.id}-${property}`"
               :title="`Deactivate Auto-Release for ${assignment.name}`"
               no-close-on-esc
      >
        <p>
          You are about to manually hide your {{ thingToHide }}. {{ autoReleaseTimingMessage }}
        </p>
        <p>
          In addition to hiding your {{ thingToHide }} would you like to deactivate this auto-release?
        </p>
        <b-form-radio-group
          id="remove-auto-release"
          v-model="deactivateAutoRelease"
          class="mt-2"
          stacked
          label="Deactivate Auto-Release"
        >
          <b-form-radio value="1">
            Yes
          </b-form-radio>
          <b-form-radio value="0">
            No
          </b-form-radio>
        </b-form-radio-group>
        <template #modal-footer>
          <b-button
            size="sm"
            class="float-right"
            @click="$bvModal.hide(`modal-deactivate-auto-release-${assignment.id}-${property}`)"
          >
            Cancel
          </b-button>
          <b-button
            variant="primary"
            size="sm"
            class="float-right"
            @click="handleSubmitShowHideAssignmentProperty()"
          >
            Submit
          </b-button>
        </template>
      </b-modal>
    </div>
    <b-modal :id="`modal-show-assignment-statistics-${assignment.id}`"
             title="Show Assignment Statistics"
    >
      <p>
        It looks like you want to show the assignment statistics but your students can't view their own scores.
        Are you sure that you want to show the assignment statistics?
      </p>
      <template #modal-footer>
        <b-button
          size="sm"
          class="float-right"
          @click="$bvModal.hide(`modal-show-assignment-statistics-${assignment.id}`)"
        >
          Cancel
        </b-button>
        <b-button
          variant="primary"
          size="sm"
          class="float-right"
          @click="submitShowHideAssignmentProperty('students_can_view_assignment_statistics')"
        >
          Yes, I want to show the assignment statistics.
        </b-button>
      </template>
    </b-modal>

    <b-modal :id="`modal-hide-scores-${assignment.id}-${property}`"
             title="Hide Scores"
    >
      <p>
        This is a "<strong>{{ assessmentType }}</strong>" assignment. Typically
        for this type of assignment, students get immediate feedback.
        Are you sure that you want to hide the scores?
      </p>
      <template #modal-footer>
        <b-button
          size="sm"
          class="float-right"
          @click="$bvModal.hide(`modal-hide-scores-${assignment.id}-${property}`)"
        >
          Cancel
        </b-button>
        <b-button
          variant="primary"
          size="sm"
          class="float-right"
          @click="submitShowHideAssignmentProperty('show_scores')"
        >
          Yes, I want to hide the scores!
        </b-button>
      </template>
    </b-modal>

    <b-modal :id="`modal-hide-solutions-${assignment.id}`"
             title="Show Solutions"
    >
      <p>
        This is a "<strong>{{ assessmentType }}</strong>" assignment. By releasing the solutions, all students will be
        able to see them immediately,
        even if you chose "Automatic" as your option for Solutions Availability (see the Properties tab). Are you sure
        you want to show the solutions?
      </p>
      <template #modal-footer>
        <b-button
          size="sm"
          class="float-right"
          @click="$bvModal.hide(`modal-hide-solutions-${assignment.id}`)"
        >
          Cancel
        </b-button>
        <b-button
          variant="primary"
          size="sm"
          class="float-right"
          @click="submitShowHideAssignmentProperty('solutions_released')"
        >
          Yes, I want to show the solutions!
        </b-button>
      </template>
    </b-modal>
    <div v-if="scoresAlwaysReleased">
      Released
    </div>
    <div v-else-if="solutionsUnavailable" class="d-flex align-items-start text-muted solutions-unavailable">
      <div>
        <b-form-checkbox
          :id="`${property}-${assignment.id}`"
          :checked="false"
          disabled
        >
          Manual
        </b-form-checkbox>
        <b-form-checkbox
          :id="`auto-release-activated-${property}-${assignment.id}`"
          :checked="false"
          disabled
        >
          Auto
        </b-form-checkbox>
        <span class="sr-only">Unavailable: {{ solutionsUnavailable }}</span>
      </div>
      <QuestionCircleTooltip :id="`solutions-unavailable-${assignment.id}`" class="ml-1"/>
      <b-tooltip :target="`solutions-unavailable-${assignment.id}`"
                 delay="250"
                 triggers="hover focus"
      >
        {{ solutionsUnavailable }}
      </b-tooltip>
    </div>
    <div v-else>
      <b-form-checkbox
        :id="`${property}-${assignment.id}`"
        :key="property"
        v-model="assignment[property]"
        :name="`${property}`"
        value="1"
        unchecked-value="0"
        class="custom-checkbox"
        @change="initShowHideAssignmentProperty"
      >
        Manual
      </b-form-checkbox>
      <div class="d-flex align-items-center">
        <b-form-checkbox
          :id="`auto-release-activated-${property}-${assignment.id}`"
          :key="`auto-release-activated-${property}`"
          v-model="assignment['auto_release_activated_' + property]"
          :name="`auto-release-activated-${property}`"
          value="1"
          :disabled="disabled || updatingAutoRelease"
          unchecked-value="0"
          @change="updateAutoReleaseActivated"
        >
          Auto<span v-if="disabled" class="sr-only"> (unavailable: {{ autoReleaseUnavailableReason }})</span>
        </b-form-checkbox>
        <!--
          A disabled checkbox gives no hint as to why it's disabled (and doesn't fire hover events), so the reason
          sits in a (?) right next to it.
        -->
        <template v-if="disabled && showAutoUnavailableReason">
          <QuestionCircleTooltip :id="`auto-release-unavailable-${property}-${assignment.id}`" class="ml-1" />
          <b-tooltip :target="`auto-release-unavailable-${property}-${assignment.id}`"
                     delay="250"
                     triggers="hover focus"
          >
            {{ autoReleaseUnavailableReason }}
          </b-tooltip>
        </template>
      </div>
    </div>
  </div>
</template>

<script>
import 'vue-loading-overlay/dist/vue-loading.css'
import { confirmCanvasChanges, shownChangeLine } from '~/helpers/CanvasSyncConfirm'
import axios from 'axios'
import QuestionCircleTooltip from './QuestionCircleTooltip.vue'
import { solutionsUnavailableReason } from '~/helpers/AssignmentProperties'
import { confirmUngradedRelease, submissionsToGrade, ungradedReleaseMessage } from '~/helpers/ReleaseWarnings'

// how each property is referred to in the "why is Auto unavailable" message
const propertyDescriptions = {
  shown: 'the assignment',
  show_scores: 'scores',
  solutions_released: 'solutions',
  students_can_view_assignment_statistics: 'statistics'
}

export default {
  name: 'ShowHideAssignmentProperties',
  components: { QuestionCircleTooltip },
  props: {
    assignment:
      {
        type: Object,
        default: function () {
        }
      },
    property: {
      type: String,
      default: ''
    },
    // false hides the (?) next to a greyed-out Auto box; the Control Panel explains it in its column headers instead
    showAutoUnavailableReason: {
      type: Boolean,
      default: true
    }
  },
  data: () => ({
    toggleColors: window.config.toggleColors,
    updatingAutoRelease: false,
    assessmentType: '',
    deactivateAutoRelease: 1,
    thingToHide: '',
    autoReleaseTimingMessage: ''
  }),
  computed: {
    solutionsUnavailable () {
      // '' unless this is the Solutions setting of an assignment that has no ADAPT solutions (external assignments)
      return this.property === 'solutions_released' ? solutionsUnavailableReason(this.assignment) : ''
    },
    scoresAlwaysReleased () {
      return this.property === 'show_scores' && ['real time', 'learning tree'].includes(this.assignment.assessment_type)
    },
    autoReleaseUnavailableReason () {
      // '' means Auto can be used
      if (this.assignment.assessment_type === 'clicker') {
        return 'Auto isn\'t available for clicker assignments, since you open them yourself during class.'
      }
      if (this.property === 'solutions_released' && this.assignment.solutions_availability === 'automatic') {
        // the properties modal greys out the solutions auto-release timing in this case too
        return 'Auto isn\'t available because Solutions Availability is set to Automatic in this assignment\'s ' +
          'properties, so solutions are already shown to students automatically.'
      }
      if (!this.assignment['auto_release_' + this.property]) {
        const item = propertyDescriptions[this.property] || 'this item'
        return `Auto isn't available because there's no auto-release timing for ${item}. To use it, open this ` +
          `assignment's properties (the gear icon) and set when ${item} should be released.`
      }
      return ''
    },
    disabled () {
      // computed (rather than set once when mounted) so it stays right after the assignment's properties change
      return Boolean(this.autoReleaseUnavailableReason)
    }
  },
  mounted () {
    this.assessmentType = this.assignment.assessment_type
  },
  methods: {
    async updateAutoReleaseActivated (value) {
      const key = 'auto_release_activated_' + this.property
      const activating = Boolean(+value)
      // locked until this is done since the endpoint flips the current value
      this.updatingAutoRelease = true
      let updated = false
      try {
        if (!activating || await this.confirmImmediateRelease()) {
          const { data } = await axios.patch(`/api/auto-release/activated/${this.assignment.id}`, {
            property: this.property
          })
          updated = data.type !== 'error'
          if (updated) {
            this.assignment[key] = activating ? 1 : 0
            data.message += this.addAutoReleaseMessage(this.property)
          }
          this.$noty[data.type](data.message)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      if (!updated) {
        // let the checkbox's own change go through first, then put it back
        await this.$nextTick()
        this.assignment[key] = activating ? 0 : 1
      }
      this.updatingAutoRelease = false
    },
    async confirmImmediateRelease () {
      // If the release date has already passed, turning on auto releases the item the next time the auto-release job runs.
      if (+this.assignment[this.property]) {
        return true
      }
      const courseId = this.assignment.course_id || this.$route.params.courseId
      const { data } = await axios.get(`/api/auto-release/global-update/course/${courseId}/immediate-releases`,
        { params: { update_item: this.assignment.id } })
      if (data.type === 'error') {
        this.$noty.error(data.message)
        return false
      }
      const held = data.held_releases.find(item => item.keys.includes(this.property))
      if (held) {
        return this.$bvModal.msgBoxConfirm(
          `The release date has already passed, but ${submissionsToGrade(held.num_to_grade)} in ${this.assignment.name} still ` +
          `${held.num_to_grade === 1 ? 'needs' : 'need'} to be graded. If you turn on auto, the ` +
          `${propertyDescriptions[this.property]} won't be released automatically: we'll email the course instructor, ` +
          'and you\'ll need to release them manually.',
          {
            title: 'Submissions Still Need Grading',
            size: 'md',
            buttonSize: 'sm',
            okTitle: 'Turn On',
            cancelTitle: 'Cancel',
            centered: true
          })
      }
      if (!data.immediate_releases.some(item => item.keys.includes(this.property))) {
        return true
      }
      const dateKey = this.property === 'shown' ? 'show_date' : `${this.property}_date`
      const releaseDate = this.assignment.auto_release_show_dates && this.assignment.auto_release_show_dates[dateKey]
      const formattedDate = releaseDate
        ? ` (${this.$moment(releaseDate, 'YYYY-MM-DD HH:mm:ss A').format('M/D/YY h:mm A')})`
        : ''
      const item = this.property === 'shown'
        ? `the assignment ${this.assignment.name}`
        : `the ${propertyDescriptions[this.property]} for ${this.assignment.name}`
      return this.$bvModal.msgBoxConfirm(
        `If you turn on auto, ${item} will be released to your students within about a minute, because the release date${formattedDate} has already passed.`,
        {
          title: 'Release Date Has Already Passed',
          size: 'md',
          buttonSize: 'sm',
          okTitle: 'Turn On',
          cancelTitle: 'Cancel',
          centered: true
        })
    },
    async initShowHideAssignmentProperty (value) {
      this.deactivateAutoRelease = 0
      if (+value && ungradedReleaseMessage(this.assignment, this.property)) {
        // let the checkbox's own change go through first, then uncheck it until the release is confirmed
        await this.$nextTick()
        this.assignment[this.property] = 0
        if (await confirmUngradedRelease(this, this.assignment, this.property)) {
          // the message already covers scores that students can't see yet, so there's no second confirmation
          await this.submitShowHideAssignmentProperty(this.property)
        }
        return
      }
      if (this.property === 'solutions_released' && !this.assignment[this.property]) {
        const allSolutionsReleasedWhenClosed = await this.allSolutionsReleasedWhenClosed()
        if (allSolutionsReleasedWhenClosed === 'error') {
          return
        }
        if (!allSolutionsReleasedWhenClosed) {
          this.$bvModal.show(`modal-confirm-release-assignment-solutions-with-non-released-questions-${this.assignment.id}`)
          return
        }
      }
      await this.handleSubmitShowHideAssignmentProperty()
    },
    async allSolutionsReleasedWhenClosed () {
      try {
        const { data } = await axios.get(`/api/assignments/${this.assignment.id}/all-solutions-released-when-closed`)
        if (data.type === 'error') {
          this.$noty.error(data.message)
          return 'error'
        } else {
          return data.all_solutions_released_when_closed
        }
      } catch (error) {
        this.$noty.error(error.message)
        return 'error'
      }
    },
    async handleSubmitShowHideAssignmentProperty () {
      switch (this.property) {
        case ('shown'):
          await this.submitShowHideAssignmentProperty('shown')
          break
        case ('solutions_released'):
          this.assessmentType === 'real time' && !this.assignment.solutions_released && this.assignment.solutions_availability === 'automatic'
            ? this.$bvModal.show(`modal-hide-solutions-${this.assignment.id}`)
            : await this.submitShowHideAssignmentProperty('solutions_released')
          break
        case ('show_scores'):
          this.assessmentType !== 'delayed' && Boolean(this.assignment.show_scores)
            ? this.$bvModal.show(`modal-hide-scores-${this.assignment.id}-${this.property}`)
            : await this.submitShowHideAssignmentProperty('show_scores')
          break
        case ('students_can_view_assignment_statistics'):
          !this.assignment.students_can_view_assignment_statistics && !this.assignment.show_scores
            ? this.$bvModal.show(`modal-show-assignment-statistics-${this.assignment.id}`)
            : await this.submitShowHideAssignmentProperty('students_can_view_assignment_statistics')
          break
      }
    },
    addAutoReleaseMessage (property) {
      let message
      message = ''
      if (Boolean(this.assignment[property]) && this.assignment['auto_release_activated_' + property]) {
        message += '<br><br>Note that since this property is manually shown, auto-release has no effect.'
      }
      return message
    },
    async submitShowHideAssignmentProperty (property) {
      let url = ''
      let initModal = ''
      if (property === 'shown' && !await confirmCanvasChanges(this,
        this.assignment.course_id || (this.$route && this.$route.params.courseId),
        this.assignment,
        [shownChangeLine(!+this.assignment.shown)])) {
        // put the switch back
        this.$emit('refreshPage')
        return false
      }
      try {
        switch (property) {
          case ('shown'):
            url = `/api/assignments/${this.assignment.id}/show-assignment`
            break
          case ('solutions_released'):
            url = `/api/assignments/${this.assignment.id}/solutions-released`
            initModal = `modal-hide-solutions-${this.assignment.id}`
            break
          case ('show_scores'):
            url = `/api/assignments/${this.assignment.id}/show-scores`
            initModal = `modal-hide-scores-${this.assignment.id}`
            break
          case ('students_can_view_assignment_statistics'):
            url = `/api/assignments/${this.assignment.id}/show-assignment-statistics`
            initModal = `modal-show-assignment-statistics-${this.assignment.id}`
            break
          default:
            alert(`${property} is not a valid toggle property.`)
        }
        this.assignment[property] = !this.assignment[property]
        if (this.deactivateAutoRelease) {
          this.assignment['auto_release_activated_' + property] = '0'
        }
        const { data } = await axios.patch(url, { deactivate_auto_release: this.deactivateAutoRelease })
        if (data.type === 'success') {
          data.message += this.addAutoReleaseMessage(property)
        }
        this.$noty[data.type](data.message)

        if (data.type === 'error') {
          this.$bvModal.hide(initModal)
          this.$bvModal.hide(`modal-deactivate-auto-release-${this.assignment.id}-${this.property}`)
          this.assignment[property] = !this.assignment[property]
          if (this.deactivateAutoRelease) {
            this.assignment['auto_release_activated_' + property] = '1'
          }
          return false
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.$bvModal.hide(initModal)
      this.$bvModal.hide(`modal-deactivate-auto-release-${this.assignment.id}-${this.property}`)
      this.$emit('refreshPage')
    }
  }
}
</script>

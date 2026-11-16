<template>
  <div>
    <b-alert :show="errorMessage !==''" variant="danger">
      <span class="font-weight-bold">{{ errorMessage }}</span>
    </b-alert>
    <div v-if="user.role === 3">
      <b-alert show variant="info">
        This assignment is not yet linked to an ADAPT assignment.  Please contact your instructor to let them know.
      </b-alert>
    </div>
    <div v-if="user.role === 2">
      <b-alert :show="showNoAssignments" variant="info">
        <span class="font-weight-bold">
          You can link assignments from courses where you have indicated that they
          are LMS courses under Course Properties in your ADAPT Account.
          Currently, you have no assignments that you can link to your LMS.</span>
      </b-alert>
      <b-modal id="modal-lti-linked-assignments"
               title="Linked Assignments"
               size="lg"
               no-close-on-backdrop
               no-close-on-esc
               hide-header-close
               @hidden="getCoursesAndAssignmentsByUser"
      >
        <div v-show="ltiLinkedAssignments.length">
          <p>Below you can find your currently linked assignments for {{ activeCourse.text }}.</p>
          <p>
            If you've accidentally linked an ADAPT assignment to the wrong assignment in your LMS, you can always
            unlink it here and then relink it to the correct one.
          </p>
          <b-table
            aria-label="'Linked assignments"
            striped
            hover
            :no-border-collapse="true"
            :fields="ltiLinkedAssignmentfields"
            :items="ltiLinkedAssignments"
          >
            <template v-slot:cell(actions)="data">
              <b-button size="sm" variant="danger" @click="unlinkLtiAssignment(data.item.value)">
                Unlink Assignment
              </b-button>
            </template>
          </b-table>
        </div>
        <div v-show="!ltiLinkedAssignments.length">
          <b-alert show variant="info">
            You have no assignments in this course that are currently linked to your LMS.
          </b-alert>
        </div>
        <template #modal-footer>
          <b-button
            variant="primary"
            size="sm"
            class="float-right"
            @click="$bvModal.hide('modal-lti-linked-assignments')"
          >
            OK
          </b-button>
        </template>
      </b-modal>
      <b-modal
        id="link-assignment"
        ref="modal"
        title="Link Assignment To LMS"
        size="lg"
        no-close-on-backdrop
        no-close-on-esc
        hide-header-close
      >
        <p>
          Below you can find the list of courses which you have enabled as LMS courses in the Course Properties panel
          within ADAPT.
        </p>
        <p>
          Once your assignment is linked, your students will be able to complete the assignment within your LMS with
          scores automatically passed back from ADAPT to your LMS. If your LMS provides an option for the number of
          submissions, please choose "unlimited" within the LMS. Failure
          to do so may mean that some scores will not be passed back. You can control the number of student submissions
          allowed
          using ADAPT's Assignment Properties.
        </p>
        <b-form-group
          id="course"
          label-cols-sm="3"
          label-cols-lg="2"
          label="Course"
          label-for="course"
        >
          <b-form-row>
            <b-col lg="10">
              <b-form-select id="course"
                             v-model="courseId"
                             :options="courseOptions"
                             :disabled="copying"
                             @change="initCourseAssignments()"
              />
            </b-col>
          </b-form-row>
        </b-form-group>
        <b-alert :show="courseCheck.action === 'refuse' || courseCheck.action === 'share'" variant="warning">
          <p class="font-weight-bold">
            {{ courseCheck.message }}
          </p>
          <p>
            A copy has the same assignments and questions, with no students or scores, and is used only with
            {{ hereName }}.
          </p>
          <b-button variant="primary" size="sm" :disabled="copying" @click="copyCourseForCanvas()">
            <b-spinner v-if="copying" small class="mr-1" />
            Make a copy of {{ activeCourseName }} for {{ hereName }}
          </b-button>
          <div v-if="courseCheck.action === 'share'" class="mt-3">
            <b-form-checkbox v-model="shareConfirmed" :disabled="copying">
              Both Canvas courses should share this ADAPT course (for example, separate sections with one gradebook)
            </b-form-checkbox>
          </div>
        </b-alert>
        <b-form-group
          v-if="courseCheck.action !== 'refuse'"
          id="assignment"
          label-cols-sm="3"
          label-cols-lg="2"
          label="Assignment"
          label-for="assignment"
        >
          <b-form-row>
            <b-col lg="10">
              <b-form-select v-if="assignmentId !== 0"
                             id="assignment"
                             v-model="assignmentId"
                             :options="assignmentOptions"
                             :disabled="copying"
                             @change="assignmentChanged()"
              />
              <div class="pt-2">
                <span v-if="assignmentId === 0" class="font-weight-bold">This course has no available assignments to link.</span>
              </div>
            </b-col>
          </b-form-row>
          <b-form-checkbox v-if="hasMovableLinked"
                           v-model="showLinkedElsewhere"
                           class="mt-2 small"
                           @change="initCourseAssignments()"
          >
            Also list assignments already linked to another assignment in {{ hereName }} (to move the link)
          </b-form-checkbox>
          <a v-show="ltiLinkedAssignments.length"
             href="#"
             class="small ml-auto"
             @click.prevent="viewLTILinkedAssignments()"
          >View Linked Assignments</a>
        </b-form-group>
        <b-alert :show="assignmentCheck !== null && assignmentCheck.action === 'move'" variant="warning">
          <p class="font-weight-bold">
            {{ assignmentCheck ? assignmentCheck.message : '' }}
          </p>
          <b-form-checkbox v-model="moveConfirmed">
            The other Canvas assignment is no longer used
          </b-form-checkbox>
        </b-alert>
        <b-alert :show="serverMessage !== ''" variant="warning">
          <span class="font-weight-bold">{{ serverMessage }}</span>
        </b-alert>
        <b-alert :show="courseHasApiKey && courseCheck.action !== 'refuse'" variant="info">
          This course is integrated with your LMS via its API.  Instead of manually linking assignments, please just create them in ADAPT
          and they will automatically be sent back to your LMS.
        </b-alert>
        <template #modal-footer>
          <b-button
            :variant="isMove ? 'danger' : 'primary'"
            size="sm"
            class="float-right"
            :disabled="!canLink"
            @click="linkAssignmentToLMS()"
          >
            {{ isMove ? 'Move the link' : 'Link Assignment' }}
          </b-button>
        </template>
      </b-modal>
      <div v-if="![2,3].includes(user.role)">
        <b-alert show variant="info">
          You do not have a supported role for this LMS context.  Please contact ADAPT support.
        </b-alert>
      </div>
    </div>
  </div>
</template>

<script>
import axios from 'axios'
import { getLTIUser } from '~/helpers/lti'
import { mapGetters } from 'vuex'

export default {
  metaInfo () {
    return { title: 'Link Assignment To LMS' }
  },
  data: () => ({
    ltiLinkedAssignmentfields: [
      {
        key: 'text',
        label: 'name'
      },
      'lms_resource_link_id',
      'actions'
    ],
    activeCourse: { name: '' },
    courseHasApiKey: false,
    ltiLinkedAssignments: [],
    errorMessage: '',
    courseId: 0,
    assignmentId: 0,
    courseAssignments: [],
    courses: [],
    assignments: [],
    showNoAssignments: false,
    lmsResourceLinkId: 0,
    linkCheck: { canvas_course: null, canvas_assignment_name: '', courses: {}, assignments: {} },
    showLinkedElsewhere: false,
    shareConfirmed: false,
    moveConfirmed: false,
    serverMessage: '',
    copying: false
  }),
  computed: {
    ...mapGetters({
      user: 'auth/user'
    }),
    hereName () {
      return this.linkCheck.canvas_course || 'this Canvas course'
    },
    activeCourseName () {
      const course = this.courses.find(course => course.value === this.courseId)
      return course ? course.text : 'this course'
    },
    courseCheck () {
      return this.linkCheck.courses[this.courseId] || { action: 'ok', message: '', here: false }
    },
    assignmentCheck () {
      return this.linkCheck.assignments[this.assignmentId] || null
    },
    isMove () {
      return this.assignmentCheck !== null && this.assignmentCheck.action === 'move'
    },
    canLink () {
      if (this.copying || this.assignmentId === 0 || this.courseCheck.action === 'refuse') {
        return false
      }
      if (this.assignmentCheck && this.assignmentCheck.action === 'refuse') {
        return false
      }
      if (this.courseCheck.action === 'share' && !this.shareConfirmed) {
        return false
      }
      return !this.isMove || this.moveConfirmed
    },
    hasMovableLinked () {
      return this.ltiLinkedAssignments.some(assignment => this.linkCheck.assignments[assignment.value] &&
        this.linkCheck.assignments[assignment.value].action === 'move')
    },
    courseOptions () {
      return this.courses.map(course => {
        const check = this.linkCheck.courses[course.value]
        let note = ''
        if (check && check.here) {
          note = ` (used with ${this.hereName})`
        } else if (check && check.action === 'refuse') {
          note = ` (used with the Canvas course ${check.other}: can't be linked here)`
        } else if (check && check.action === 'share') {
          note = ` (already used with the Canvas course ${check.other})`
        }
        return { value: course.value, text: course.text + note }
      })
    },
    assignmentOptions () {
      return this.courseAssignments.map(assignment => {
        const check = this.linkCheck.assignments[assignment.value]
        if (!check) {
          return { value: assignment.value, text: assignment.text }
        }
        return check.action === 'refuse'
          ? { value: assignment.value, text: `${assignment.text} (linked in another Canvas course)`, disabled: true }
          : { value: assignment.value, text: `${assignment.text} (already linked to ${check.elsewhere})` }
      })
    }
  },
  created () {
    this.getLTIUser = getLTIUser
  },
  async mounted () {
    this.lmsResourceLinkId = this.$route.params.lmsResourceLinkId
    if (!localStorage.launchInNewWindow) {
      // they haven't been logged in yet.  Using the window session
      let success = await this.getLTIUser()
      if (success) {
        await this.getCoursesAndAssignmentsByUser()
      }
    } else {
      await this.getCoursesAndAssignmentsByUser()
    }
  },
  methods: {
    async unlinkLtiAssignment (assignmentId) {
      try {
        const { data } = await axios.patch(`/api/assignments/${assignmentId}/unlink-lti`)
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          await this.initCourseAssignments()
          this.ltiLinkedAssignments = this.ltiLinkedAssignments.filter(assignment => assignment.value !== assignmentId)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    viewLTILinkedAssignments () {
      try {
        this.activeCourse = this.courses.find(item => item.value === this.courseId)
        this.$bvModal.show('modal-lti-linked-assignments')
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    assignmentChanged () {
      this.moveConfirmed = false
      this.serverMessage = ''
    },
    initCourseAssignments () {
      this.shareConfirmed = false
      this.assignmentChanged()
      this.courseHasApiKey = this.courses.find(course => course.value === this.courseId).has_api_key
      this.courseAssignments = this.assignments[this.courseId].filter(assignment => assignment.lms_resource_link_id === null ||
        (this.showLinkedElsewhere && this.linkCheck.assignments[assignment.value] &&
          this.linkCheck.assignments[assignment.value].action === 'move'))
      this.ltiLinkedAssignments = this.assignments[this.courseId].filter(assignment => assignment.lms_resource_link_id !== null)
      // the assignment with the Canvas assignment's name, else the first one not linked anywhere
      const free = this.courseAssignments.filter(assignment => !this.linkCheck.assignments[assignment.value])
      const byName = free.find(assignment => assignment.text === this.linkCheck.canvas_assignment_name)
      const first = byName || free[0]
      this.assignmentId = first ? first.value : 0
    },
    async getLinkCheck () {
      try {
        const { data } = await axios.get('/api/lti/link-check')
        if (data.type === 'success') {
          this.linkCheck = data
        }
      } catch (error) {
        // the page still works without the check; linking is checked again when it's saved
      }
    },
    pickCourse () {
      // a course already used with this Canvas course, else one not used with another Canvas course
      const check = course => this.linkCheck.courses[course.value]
      const here = this.courses.find(course => check(course) && check(course).here)
      const free = this.courses.find(course => !check(course) || check(course).action === 'ok')
      return (here || free || this.courses[0])['value']
    },
    async getCoursesAndAssignmentsByUser (courseId = null) {
      try {
        const { data } = await axios.get('/api/courses/assignments')
        if (data.type === 'success') {
          this.courses = data.courses.filter(course => parseInt(course.lms) === 1)
          if (!this.courses.length) {
            this.showNoAssignments = true
            return false
          }
          await this.getLinkCheck()
          this.assignments = data.assignments
          this.courseId = courseId && this.courses.find(course => course.value === courseId)
            ? courseId
            : this.pickCourse()
          this.initCourseAssignments()
          this.$bvModal.show('link-assignment')
        } else {
          this.$noty.error(data.message)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async copyCourseForCanvas () {
      this.copying = true
      this.serverMessage = ''
      try {
        const { data } = await axios.post(`/api/lti/copy-course-for-canvas/${this.courseId}`)
        if (data.type !== 'success') {
          this.serverMessage = data.message
          return
        }
        this.$noty.success(data.message, { timeout: 15000 })
        if (data.assignment_id) {
          await this.$router.push({
            name: 'questions.view',
            params: { assignmentId: data.assignment_id }
          })
          return
        }
        await this.getCoursesAndAssignmentsByUser(data.course_id)
      } catch (error) {
        this.serverMessage = error.message
      } finally {
        this.copying = false
      }
    },
    async linkAssignmentToLMS () {
      this.serverMessage = ''
      try {
        const { data } = await axios.post(`/api/lti/link-assignment-to-lms/${this.assignmentId}`,
          {
            'lms_resource_link_id': this.lmsResourceLinkId,
            'confirmed': this.shareConfirmed || this.moveConfirmed
          })
        if (['link_refused', 'confirm_needed'].includes(data.type)) {
          // the page's check was out of date: show what the server said
          this.serverMessage = data.message
          await this.getLinkCheck()
          return
        }
        if (data.type === 'success') {
          await this.$router.push({
            name: 'questions.view',
            params: { assignmentId: data.assignment_id }
          })
        } else {
          this.$bvModal.hide('link-assignment')
          this.errorMessage = data.message
        }
      } catch (error) {
        this.errorMessage = error.message
      }
    }
  }
}
</script>

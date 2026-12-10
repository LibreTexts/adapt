<template>
  <div class="row">
    <div v-if="user.role === 2" class="col-md-3">
      <!-- grouped like the Assignment Information menu: one card per group -->
      <template v-if="!isLoading">
        <b-card v-for="(group, groupIndex) in shownGroups"
                :key="`course-properties-group-${groupIndex}`"
                :header-html="groupIndex === 0 ? '<h2 class=&quot;h7&quot;>Course Properties</h2>' : null"
                :class="groupIndex === 0 ? 'properties-card mb-2' : 'mb-2'"
                body-class="p-0"
        >
          <ul class="nav flex-column nav-pills">
            <li v-for="tab in group" :key="tab.name" class="nav-item">
              <a v-if="tab.href" :href="tab.href" class="nav-link">
                <span class="hover-underline">{{ tab.name }}</span>
              </a>
              <router-link v-else
                           :to="{ name: tab.route, params: tab.params || {} }"
                           class="nav-link"
                           active-class="active"
              >
                <span class="hover-underline">{{ tab.name }}</span>
              </router-link>
            </li>
          </ul>
        </b-card>
      </template>
    </div>

    <div class="col-md-9">
      <transition name="fade" mode="out-in">
        <router-view/>
      </transition>
    </div>
  </div>
</template>

<script>

import { mapGetters } from 'vuex'
import axios from 'axios'

export default {
  middleware: 'auth',
  data: () => ({
    isCoInstructor: false,
    lms: false,
    courseId: 0,
    formative: 0,
    isLoading: true
  }),
  computed: {
    ...mapGetters({
      user: 'auth/user'
    }),
    // the menu's groups, in order; formative: true marks what formative courses (no grades) also have
    groups () {
      return [
        [
          { name: 'General Settings', route: 'course_properties.general_info', formative: true },
          { name: 'Sections', route: 'course_properties.sections' },
          { name: 'Tethered Courses', route: 'course_properties.tethered_courses' }
        ],
        [
          { name: 'Co-Instructors', route: 'course_properties.co_instructors', formative: true },
          { name: 'Graders', route: 'course_properties.graders' },
          { name: 'Testers', route: 'course_properties.testers' },
          { name: 'Students', route: 'course_properties.students' }
        ],
        [
          { name: 'Assignment Dates', route: 'course_properties.edit_assignment_dates' },
          { name: 'Auto-Release', route: 'course_properties.auto_release' }
        ],
        [
          { name: 'Embed Properties', route: 'course_properties.iframe_properties', formative: true },
          { name: 'A11y Redirect', route: 'course_properties.a11y_redirect' },
          {
            name: 'Question Revisions',
            route: 'course_properties.non_updated_question_revisions',
            params: { courseId: this.courseId }
          }
        ],
        [
          { name: 'Grade Tracking', route: 'course_properties.grade_tracking' },
          { name: 'Ungraded Submissions', route: 'course_properties.ungraded_submissions' },
          { name: 'Analytics', href: `/courses/${this.courseId}/analytics` },
          { name: 'Grading Rubric', route: 'course_properties.letter_grades' },
          { name: 'Course Gradebook', href: `/courses/${this.courseId}/gradebook` }
        ],
        [
          { name: 'Reset Course', route: 'course_properties.reset_course' }
        ]
      ]
    },
    shownGroups () {
      return this.groups
        .map(group => group.filter(tab => (!this.formative || tab.formative) &&
          !(this.isCoInstructor && tab.name === 'Co-Instructors')))
        .filter(group => group.length)
    }
  },
  created () {
    this.courseId = this.$route.params.courseId
  },
  mounted () {
    if (![2, 5].includes(this.user.role)) {
      this.$router.push({ name: 'no.access' })
      return false
    }
    this.getCourseInfo()
  },
  methods: {
    async getCourseInfo () {
      try {
        const { data } = await axios.get(`/api/courses/${this.courseId}`)
        if (data.type === 'error') {
          this.$noty.error(data.message)
          this.isLoading = false
          return false
        }
        this.formative = data.course.formative
        this.isCoInstructor = Boolean(data.course.co_instructors.find(item => item.id === this.user.id))
        this.isLoading = false
        this.$forceUpdate()
      } catch (error) {
        this.$noty.error(error.message)
      }
    }
  }
}
</script>

<style>
.properties-card .card-body {
  padding: 0;
}
</style>

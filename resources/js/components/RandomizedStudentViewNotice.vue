<template>
  <b-alert v-if="randomizedQuestions && user && user.fake_student"
           show
           variant="info"
           class="randomized-student-view-notice"
  >
    <span v-if="randomizedQuestions.showing_all">
      You are seeing all {{ randomizedQuestions.number_in_assignment }} questions so you can try each one.
      Each student gets only {{ randomizedQuestions.number_chosen }} of them, picked at random.
    </span>
    <span v-else>
      Each student gets {{ randomizedQuestions.number_chosen }} of the
      {{ randomizedQuestions.number_in_assignment }} questions in this assignment, picked at random.
      You are seeing the {{ randomizedQuestions.number_chosen }} picked for this Student View.
    </span>
    <b-button variant="link"
              size="sm"
              class="p-0 ml-1 align-baseline"
              @click="toggle"
    >
      <span v-if="randomizedQuestions.showing_all">Show only a student's {{ randomizedQuestions.number_chosen }}</span>
      <span v-else>Show all {{ randomizedQuestions.number_in_assignment }} questions</span>
    </b-button>
  </b-alert>
</template>

<script>
import { mapGetters } from 'vuex'
import { setShowAllRandomizedQuestions } from '~/helpers/RandomizedStudentView'

export default {
  name: 'RandomizedStudentViewNotice',
  props: {
    assignmentId: {
      type: [Number, String],
      required: true
    },
    // randomized_questions from GET /api/assignments/{assignment}/questions/view
    randomizedQuestions: {
      type: Object,
      default: null
    },
    // where to go after switching; the question being viewed may not be among the other set of questions
    reloadUrl: {
      type: String,
      required: true
    }
  },
  computed: mapGetters({
    user: 'auth/user'
  }),
  methods: {
    toggle () {
      setShowAllRandomizedQuestions(this.assignmentId, !this.randomizedQuestions.showing_all)
      window.location.href = this.reloadUrl
    }
  }
}
</script>

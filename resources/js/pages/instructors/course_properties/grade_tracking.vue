<template>
  <GradeTracking v-if="user && user.role === 2" scope="course" :id="+$route.params.courseId" />
</template>

<script>
import { mapGetters } from 'vuex'
import GradeTracking from '~/components/GradeTracking.vue'

export default {
  middleware: 'auth',
  components: { GradeTracking },
  metaInfo () {
    return { title: 'Course Grade Tracking' }
  },
  computed: {
    ...mapGetters({ user: 'auth/user' })
  }
}
</script>

<template>
  <div>
    <PageTitle title="Grade Tracking" />
    <GradeTracking v-if="user && user.role === 2" scope="assignment" :id="+$route.params.assignmentId" />
    <b-alert v-else show variant="info">
      Only the course's instructors can see Grade Tracking.
    </b-alert>
  </div>
</template>

<script>
import { mapGetters } from 'vuex'
import GradeTracking from '~/components/GradeTracking.vue'

export default {
  middleware: 'auth',
  components: { GradeTracking },
  metaInfo () {
    return { title: 'Grade Tracking' }
  },
  computed: {
    ...mapGetters({ user: 'auth/user' })
  }
}
</script>

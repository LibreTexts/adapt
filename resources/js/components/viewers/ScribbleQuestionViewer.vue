<template>
  <!-- students: the prompt is enough, and the drawing area comes right after it on the page -->
  <div v-if="!isStudent" class="mt-2">
    <b-alert show variant="info" class="mb-2">
      <span v-if="canvas === 'image'">Students answer by drawing on the image below.</span>
      <span v-else>Students answer by drawing on a bare canvas.</span>
    </b-alert>
    <p v-if="canvas === 'image' && !backgroundPreviewUrl && !questionId" class="text-muted small">
      Upload the image students draw on to see it here.
    </p>
    <!-- the drawing tools students get, to try out; nothing drawn here is saved -->
    <ScribbleModal v-else
                   preview
                   :assignment-id="0"
                   :question-id="questionId || 0"
                   :user-id="user ? user.id : 0"
                   :is-scribble-question="canvas === 'image'"
                   :background-src="canvas === 'image' ? backgroundPreviewUrl : ''"
    />
  </div>
</template>

<script>
import { mapGetters } from 'vuex'
import ScribbleModal from '../ScribbleModal.vue'

export default {
  name: 'ScribbleQuestionViewer',
  components: { ScribbleModal },
  props: {
    qtiJson: { type: Object, required: true },
    // not known while a new question is being previewed in the editor
    questionId: { type: [Number, String], default: 0 },
    // the editor passes the image it just uploaded, before the question is saved
    backgroundPreviewUrl: { type: String, default: '' }
  },
  computed: {
    ...mapGetters({ user: 'auth/user' }),
    isStudent () {
      return this.user && +this.user.role === 3
    },
    canvas () {
      return this.qtiJson.canvas === 'image' ? 'image' : 'blank'
    }
  }
}
</script>

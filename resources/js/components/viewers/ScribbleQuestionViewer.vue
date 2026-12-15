<template>
  <!-- students: the prompt is enough, and the drawing area comes right after it on the page -->
  <div v-if="!isStudent" class="mt-2">
    <!-- graders: just the image students draw on (nothing to show for a bare canvas) -->
    <template v-if="imageOnly">
      <img v-if="imageSrc" :src="imageSrc" alt="The image students draw on" class="img-fluid border">
      <p v-else-if="loadingImage" class="text-muted small">
        <b-spinner small type="grow" /> Loading the image students draw on...
      </p>
      <p v-else-if="canvas === 'image'" class="text-muted small">
        The image students draw on couldn't be shown.
      </p>
      <p v-else-if="canvas === 'upload'" class="text-muted small">
        Each student uploads their own image and draws on it.
      </p>
    </template>
    <p v-else-if="canvas === 'image' && !backgroundPreviewUrl && !questionId" class="text-muted small">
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
                   :student-upload="canvas === 'upload'"
    />
  </div>
</template>

<script>
import axios from 'axios'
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
    backgroundPreviewUrl: { type: String, default: '' },
    // grading: show the image students draw on, without the drawing tools
    imageOnly: { type: Boolean, default: false }
  },
  data: () => ({
    imageSrc: '',
    loadingImage: false
  }),
  computed: {
    ...mapGetters({ user: 'auth/user' }),
    isStudent () {
      return this.user && +this.user.role === 3
    },
    canvas () {
      return ['image', 'upload'].includes(this.qtiJson.canvas) ? this.qtiJson.canvas : 'blank'
    }
  },
  mounted () {
    if (this.imageOnly && !this.isStudent && this.canvas === 'image') {
      this.loadImage()
    }
  },
  methods: {
    async loadImage () {
      if (this.backgroundPreviewUrl) {
        this.imageSrc = this.backgroundPreviewUrl
        return
      }
      if (!+this.questionId) {
        return
      }
      this.loadingImage = true
      try {
        const { data } = await axios.get(`/api/scribble/questions/${this.questionId}/background`)
        if (data.type === 'success' && data.data_url) {
          this.imageSrc = data.data_url
        }
      } catch (error) {
        // the message says the image couldn't be shown
      }
      this.loadingImage = false
    }
  }
}
</script>

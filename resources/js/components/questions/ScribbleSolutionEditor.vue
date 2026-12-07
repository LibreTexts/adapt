<template>
  <!-- the solution to a Scribbling question: an image the author uploads, or draws on the question's own image.
       It's kept as the question's solution HTML, so it's shown wherever solutions are shown. -->
  <div class="mt-2">
    <p class="small text-muted mb-2">
      Upload an image of the solution<span v-if="canDrawOnImage">, or draw it on the question's image</span>.
    </p>
    <div v-if="solutionSrc && !drawing" class="mb-2">
      <img :src="solutionSrc" alt="The solution" class="img-fluid border" style="max-height:300px">
    </div>
    <div v-show="!drawing">
      <input ref="fileInput"
             type="file"
             accept=".png,.jpg,.jpeg,.gif"
             class="d-none"
             aria-label="Image of the solution"
             @change="upload"
      >
      <b-button size="sm" variant="primary" :disabled="saving" @click="$refs.fileInput.click()">
        <span v-if="saving"><b-spinner small type="grow" /> Saving...</span>
        <span v-else>{{ solutionSrc ? 'Replace with an Image' : 'Upload an Image' }}</span>
      </b-button>
      <b-button v-if="canDrawOnImage"
                size="sm"
                variant="outline-primary"
                class="ml-1"
                :disabled="saving"
                @click="drawing = true"
      >
        Draw on the Question's Image
      </b-button>
      <b-button v-if="solutionHtml"
                size="sm"
                variant="outline-danger"
                class="ml-1"
                :disabled="saving"
                @click="$emit('update', '')"
      >
        Remove Solution
      </b-button>
      <span class="small text-muted ml-2">PNG, JPEG or GIF, up to 2 MB.</span>
    </div>
    <ScribbleModal v-if="drawing"
                   solution
                   :assignment-id="0"
                   :question-id="0"
                   :user-id="0"
                   is-scribble-question
                   :background-src="backgroundSrc"
                   @drawn="useDrawing"
                   @cancel="drawing = false"
    />
    <ErrorMessage v-if="errorMessage" :message="errorMessage" />
  </div>
</template>

<script>
import axios from 'axios'
import ErrorMessage from '~/components/ErrorMessage.vue'
import ScribbleModal from '~/components/ScribbleModal.vue'

const MAX_BYTES = 2000000

export default {
  name: 'ScribbleSolutionEditor',
  components: { ErrorMessage, ScribbleModal },
  props: {
    // the question's solution HTML
    solutionHtml: { type: String, default: '' },
    // the image students draw on, ready to draw on here; empty for a bare canvas or while it loads
    backgroundSrc: { type: String, default: '' }
  },
  data: () => ({
    drawing: false,
    saving: false,
    errorMessage: ''
  }),
  computed: {
    canDrawOnImage () {
      return Boolean(this.backgroundSrc)
    },
    // the solution's image: the first one in the solution
    solutionSrc () {
      if (!this.solutionHtml) {
        return ''
      }
      const img = new DOMParser().parseFromString(this.solutionHtml, 'text/html').querySelector('img')
      return img ? img.getAttribute('src') : ''
    }
  },
  watch: {
    canDrawOnImage (canDraw) {
      if (!canDraw) {
        this.drawing = false
      }
    }
  },
  methods: {
    async upload (event) {
      const file = event.target.files[0]
      event.target.value = ''
      if (!file) {
        return
      }
      this.errorMessage = ''
      if (!/\.(png|jpe?g|gif)$/i.test(file.name)) {
        this.errorMessage = 'Please upload a PNG, JPEG or GIF image.'
        return
      }
      if (file.size > MAX_BYTES) {
        this.errorMessage = 'Please upload an image smaller than 2 MB.'
        return
      }
      await this.save(file, file.name)
    },
    async useDrawing (png) {
      if (png.size > MAX_BYTES) {
        this.errorMessage = 'The drawing is larger than 2 MB.  Please try a smaller image for the question.'
        return
      }
      if (await this.save(png, 'solution.png')) {
        this.drawing = false
      }
    },
    // the same upload the editor uses for images in the question text
    async save (image, fileName) {
      this.errorMessage = ''
      this.saving = true
      try {
        const formData = new FormData()
        formData.append('upload', image, fileName)
        const { data } = await axios.post('/api/ckeditor/upload&responseType=json', formData)
        if (!data || data.uploaded !== '1' || !data.url) {
          throw new Error('The image could not be saved.  Please check that it is a PNG, JPEG or GIF smaller than 2 MB.')
        }
        const src = data.url.replace(/&/g, '&amp;').replace(/"/g, '&quot;')
        this.$emit('update', `<p><img src="${src}" alt="Solution"></p>`)
        this.saving = false
        return true
      } catch (error) {
        this.errorMessage = error.message
      }
      this.saving = false
      return false
    }
  }
}
</script>

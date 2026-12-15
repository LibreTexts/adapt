<template>
  <b-card header="default" header-html="<h2 class=&quot;h7 mb-0&quot;>What Students Draw On</h2>" class="mt-3">
    <b-form-radio-group :checked="qtiJson.canvas"
                        stacked
                        name="scribble-canvas"
                        aria-label="What students draw on"
                        @change="setCanvas"
    >
      <b-form-radio v-for="choice in canvasChoices" :key="choice.value" :value="choice.value">
        {{ choice.label }}
        <QuestionCircleTooltip :id="`scribble-canvas-${choice.value}-tooltip`" :aria-label="`About ${choice.label}`" />
        <b-tooltip :target="`scribble-canvas-${choice.value}-tooltip`" delay="250" triggers="hover focus">
          {{ choice.description }}
        </b-tooltip>
      </b-form-radio>
    </b-form-radio-group>
    <div v-if="qtiJson.canvas === 'image'" class="mt-3">
      <input ref="fileInput"
             type="file"
             accept=".png,.jpg,.jpeg,.gif"
             class="d-none"
             aria-label="Image for students to draw on"
             @change="upload"
      >
      <b-button size="sm" variant="primary" :disabled="uploading" @click="$refs.fileInput.click()">
        <span v-if="uploading"><b-spinner small type="grow" /> Uploading...</span>
        <span v-else>{{ qtiJson.backgroundImageS3Key ? 'Replace Image' : 'Upload Image' }}</span>
      </b-button>
      <span class="small text-muted ml-2">PNG, JPEG or GIF, up to 2 MB.</span>
      <div v-if="previewUrl" class="mt-2">
        <img :src="previewUrl" alt="The image students draw on" class="img-fluid border" style="max-height:240px">
      </div>
      <div v-else-if="loadingSaved" class="mt-2 small text-muted">
        <b-spinner small type="grow" /> Loading the image...
      </div>
      <div v-else-if="qtiJson.backgroundImageS3Key" class="mt-2 small text-muted">
        {{ loadFailed ? 'An image has been uploaded, but it could not be shown here.' : 'An image has been uploaded.' }}
      </div>
    </div>
    <ErrorMessage v-if="errorMessage" :message="errorMessage" />
  </b-card>
</template>

<script>
import axios from 'axios'
import ErrorMessage from '~/components/ErrorMessage.vue'
import QuestionCircleTooltip from '~/components/QuestionCircleTooltip.vue'

const MAX_BYTES = 2000000

export default {
  name: 'ScribbleQuestionEditor',
  components: { ErrorMessage, QuestionCircleTooltip },
  props: {
    qtiJson: { type: Object, required: true },
    // the saved question being edited (0 for a new one): its image is loaded to show here
    questionId: { type: Number, default: 0 },
    // validation message from the server for the question's settings
    serverError: { type: String, default: '' }
  },
  data: () => ({
    canvasChoices: [
      { value: 'blank', label: 'Students draw on empty canvas', description: 'Students scribble from scratch.' },
      { value: 'image', label: 'Students draw on image that instructor uploads', description: 'Students scribble over the image you upload.' },
      {
        value: 'upload',
        label: 'Students draw on image that student uploads',
        description: 'Each student uploads an image, such as a photo of their work, then draws on it.'
      }
    ],
    uploading: false,
    previewUrl: '',
    loadingSaved: false,
    loadFailed: false,
    uploadError: ''
  }),
  computed: {
    errorMessage () {
      return this.uploadError || this.serverError
    }
  },
  watch: {
    'qtiJson.canvas' () {
      this.loadSavedImage()
    },
    'qtiJson.backgroundImageS3Key' () {
      this.loadSavedImage()
    },
    questionId () {
      this.loadSavedImage()
    }
  },
  mounted () {
    this.loadSavedImage()
  },
  methods: {
    async loadSavedImage () {
      // the image saved with the question: fetched through ADAPT so it can be drawn on in the preview
      if (this.previewUrl || this.loadingSaved || !this.questionId ||
        this.qtiJson.canvas !== 'image' || !this.qtiJson.backgroundImageS3Key) {
        return
      }
      this.loadingSaved = true
      this.loadFailed = false
      try {
        const { data } = await axios.get(`/api/scribble/questions/${this.questionId}/background`)
        if (data.type === 'success' && data.data_url && !this.previewUrl) {
          this.previewUrl = data.data_url
          this.$emit('previewUrl', data.data_url)
        } else if (!this.previewUrl) {
          this.loadFailed = true
        }
      } catch (error) {
        this.loadFailed = true
      }
      this.loadingSaved = false
    },
    readAsDataUrl (file) {
      return new Promise((resolve, reject) => {
        const reader = new FileReader()
        reader.onload = () => resolve(reader.result)
        reader.onerror = () => reject(new Error('The image could not be read.'))
        reader.readAsDataURL(file)
      })
    },
    setCanvas (canvas) {
      this.uploadError = ''
      this.$emit('updateQtiJson', 'canvas', canvas)
      this.$emit('clearError')
    },
    async upload (event) {
      const file = event.target.files[0]
      event.target.value = ''
      if (!file) {
        return
      }
      this.uploadError = ''
      if (!/\.(png|jpe?g|gif)$/i.test(file.name)) {
        this.uploadError = 'Please upload a PNG, JPEG or GIF image.'
        return
      }
      if (file.size > MAX_BYTES) {
        this.uploadError = 'Please upload an image smaller than 2 MB.'
        return
      }
      this.uploading = true
      try {
        // the same upload the question editor uses for images in the question text
        const formData = new FormData()
        formData.append('upload', file)
        const { data } = await axios.post('/api/ckeditor/upload&responseType=json', formData)
        if (!data || data.uploaded !== '1' || !data.fileName) {
          throw new Error('The image could not be uploaded.  Please check that it is a PNG, JPEG or GIF smaller than 2 MB.')
        }
        // the preview draws on the file itself: an image from another site (S3) can't be drawn on in the browser
        const localCopy = await this.readAsDataUrl(file)
        this.previewUrl = localCopy
        this.loadFailed = false
        this.$emit('updateQtiJson', 'backgroundImageS3Key', `uploads/images/${data.fileName}`)
        this.$emit('previewUrl', localCopy)
        this.$emit('clearError')
      } catch (error) {
        this.uploadError = error.message
      }
      this.uploading = false
    }
  }
}
</script>

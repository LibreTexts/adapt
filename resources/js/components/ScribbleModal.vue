<template>
  <!-- a window students draw their answer in (the "draw your answer" option on other question types);
       with inline, right in the page under a Scribbling question's prompt;
       with preview, in the page too but saving nothing, so instructors can see and try what students get;
       with solution, in the question editor: the author draws the solution and gets the drawing back -->
  <component :is="inPage ? 'div' : 'b-modal'"
             v-bind="inPage ? { class: preview ? 'scribble-preview' : 'scribble-inline' } : modalAttributes"
             v-on="inPage ? {} : { shown: open, hide: close }"
  >
    <!-- Everything here is shown and hidden with v-show, never v-if: marker.js breaks if Vue moves its element in
         the page, which Vue can do when elements before it come and go -->
    <p v-show="loadingMessage" class="text-muted">
      <b-spinner small /> {{ loadingMessage }}
    </p>
    <div v-show="errorMessage" class="alert alert-danger" role="alert">
      {{ errorMessage }}
    </div>
    <div v-show="ready" class="scribble-tools d-flex flex-wrap align-items-center mb-2">
      <b-button-group size="sm" class="mr-3 mb-1" aria-label="Drawing tools">
        <b-button v-for="option in tools"
                  :key="option.value"
                  v-b-tooltip.hover
                  :pressed="tool === option.value"
                  variant="outline-secondary"
                  :title="option.title"
                  :aria-label="option.title"
                  @click="useTool(option.value)"
        >
          <b-icon :icon="option.icon" :scale="option.scale || 1" aria-hidden="true" />
        </b-button>
      </b-button-group>
      <span class="mr-3 mb-1 d-inline-flex align-items-center" role="group" aria-label="Ink color">
        <button v-for="swatch in colors"
                :key="swatch.value"
                type="button"
                class="scribble-swatch"
                :class="{ active: color === swatch.value }"
                :style="{ backgroundColor: swatch.value }"
                :aria-label="`${swatch.name} ink`"
                :aria-pressed="color === swatch.value ? 'true' : 'false'"
                :title="swatch.name"
                @click="useColor(swatch.value)"
        />
      </span>
      <b-button-group size="sm" class="mr-3 mb-1" aria-label="Line and text size">
        <b-button v-for="option in sizes"
                  :key="option.value"
                  :pressed="size === option.value"
                  variant="outline-secondary"
                  :aria-label="`${option.name} lines and text`"
                  @click="useSize(option.value)"
        >
          {{ option.label }}
        </b-button>
      </b-button-group>
      <b-button-group size="sm" class="mb-1" aria-label="Edit">
        <b-button v-b-tooltip.hover title="Undo" aria-label="Undo" variant="outline-secondary"
                  :disabled="!canUndo" @click="undo"
        >
          <b-icon icon="arrow-counterclockwise" aria-hidden="true" />
        </b-button>
        <b-button v-b-tooltip.hover title="Redo" aria-label="Redo" variant="outline-secondary"
                  :disabled="!canRedo" @click="redo"
        >
          <b-icon icon="arrow-clockwise" aria-hidden="true" />
        </b-button>
        <b-button v-b-tooltip.hover title="Delete the selected marks" aria-label="Delete the selected marks"
                  variant="outline-secondary" :disabled="!hasSelection" @click="deleteSelected"
        >
          <b-icon icon="backspace" aria-hidden="true" />
        </b-button>
        <b-button v-b-tooltip.hover title="Start over" aria-label="Start over" variant="outline-secondary"
                  :disabled="!hasMarks" @click="startOver"
        >
          <b-icon icon="trash" aria-hidden="true" />
        </b-button>
      </b-button-group>
    </div>
    <div v-show="ready" ref="editorWrap" class="scribble-editor-wrap">
      <div ref="editorContainer" class="scribble-editor" :style="boxStyle" />
    </div>
    <p v-show="ready && solution" class="small text-muted mt-2 mb-0">
      Draw the solution on the question's image, then <strong>Use as Solution</strong>.
    </p>
    <p v-show="ready && preview" class="small text-muted mt-2 mb-0">
      This is what students draw with. Try it: nothing you draw here is saved.
    </p>
    <p v-show="ready && !preview && !solution" class="small text-muted mt-2 mb-0">
      Your drawing is kept in this browser, so you can {{ inline ? 'leave this page' : 'close this window' }}, come
      back and keep editing it; submit it again to replace your earlier drawing.
      To erase a mark, choose <b-icon icon="cursor" aria-hidden="true" /> Select, click the mark, then
      <b-icon icon="backspace" aria-hidden="true" />.
    </p>
    <div v-if="inline" v-show="ready" class="mt-2">
      <b-button variant="primary"
                size="sm"
                :disabled="!ready || saving || !submitButtonActive"
                @click="submit"
      >
        <span v-if="saving"><b-spinner small type="grow" /> Submitting...</span>
        <span v-else>Submit</span>
      </b-button>
    </div>
    <div v-if="solution" v-show="ready" class="mt-2">
      <b-button variant="primary" size="sm" :disabled="!ready || saving" @click="useAsSolution">
        <span v-if="saving"><b-spinner small type="grow" /> Saving...</span>
        <span v-else>Use as Solution</span>
      </b-button>
      <b-button size="sm" class="ml-1" :disabled="saving" @click="$emit('cancel')">
        Cancel
      </b-button>
    </div>
    <template #modal-footer>
      <b-button size="sm" @click="$bvModal.hide(modalId)">
        Cancel
      </b-button>
      <b-button variant="primary"
                size="sm"
                :disabled="!ready || saving || !submitButtonActive"
                @click="submit"
      >
        <span v-if="saving"><b-spinner small type="grow" /> Submitting...</span>
        <span v-else>Submit Drawing</span>
      </b-button>
    </template>
  </component>
</template>

<script>
import axios from 'axios'
import { MarkerArea, Renderer } from '@markerjs/markerjs3'

// a bare canvas: landscape, large enough to write on comfortably
const BLANK_WIDTH = 1600
const BLANK_HEIGHT = 1000
// a bare canvas fills the width of the page, but is never more than 4 times as wide as it is high
const BLANK_WIDEST = 4
// a very large background is scaled down so the saved PNG stays a reasonable size
const MAX_SIDE = 2400
// how much a small image may be enlarged to fill the drawing area
const BOX_MAX_ENLARGE = 2

export default {
  name: 'ScribbleModal',
  props: {
    modalId: { type: String, default: 'modal-scribble' },
    assignmentId: { type: [Number, String], required: true },
    questionId: { type: [Number, String], required: true },
    userId: { type: [Number, String], required: true },
    // a Scribbling question may have an image to draw on; other questions get a bare canvas
    isScribbleQuestion: { type: Boolean, default: false },
    submitButtonActive: { type: Boolean, default: true },
    // in the page instead of a window, for instructors: nothing is kept or submitted
    preview: { type: Boolean, default: false },
    // in the page for students: drawn, kept and submitted like the window, without opening one
    inline: { type: Boolean, default: false },
    // in the page, in the question editor: the author's drawing is handed back (drawn), not submitted
    solution: { type: Boolean, default: false },
    // the image to draw on, when it's known here (an editor's upload not saved yet); otherwise it's fetched
    backgroundSrc: { type: String, default: '' }
  },
  data: () => ({
    ready: false,
    saving: false,
    loadingMessage: '',
    errorMessage: '',
    markerArea: null,
    targetImageSrc: '',
    imageSize: { width: BLANK_WIDTH, height: BLANK_HEIGHT },
    boxStyle: {},
    // a bare canvas (no image): its shape follows the space it's shown in until something is drawn on it
    isBlank: false,
    reshaping: false,
    holderObserver: null,
    tool: 'FreehandMarker',
    color: '#000000',
    size: 'medium',
    canUndo: false,
    canRedo: false,
    hasSelection: false,
    hasMarks: false,
    tools: [
      { value: 'FreehandMarker', icon: 'pencil', title: 'Draw' },
      { value: 'ArrowMarker', icon: 'arrow-up-right', title: 'Arrow' },
      { value: 'LineMarker', icon: 'slash', scale: 1.6, title: 'Straight line' },
      { value: 'TextMarker', icon: 'type', title: 'Text' },
      { value: 'select', icon: 'cursor', title: 'Select: click a mark, or drag a box around several' }
    ],
    colors: [
      { value: '#000000', name: 'Black' },
      { value: '#1a5fb4', name: 'Blue' },
      { value: '#c01c28', name: 'Red' },
      { value: '#26a269', name: 'Green' }
    ],
    sizes: [
      { value: 'small', label: 'S', name: 'Small', factor: 0.6 },
      { value: 'medium', label: 'M', name: 'Medium', factor: 1 },
      { value: 'large', label: 'L', name: 'Large', factor: 2 }
    ]
  }),
  computed: {
    modalAttributes () {
      return { id: this.modalId, title: 'Scribble Your Answer', size: 'xl', noCloseOnBackdrop: true }
    },
    inPage () {
      return this.preview || this.inline || this.solution
    },
    // nothing is kept in the browser between visits
    keepsNoDraft () {
      return this.preview || this.solution
    },
    draftKey () {
      return `adapt-scribble-draft-${this.userId}-${this.assignmentId}-${this.questionId}`
    }
  },
  watch: {
    // the editor's preview follows a new image or a switch between image and bare canvas
    backgroundSrc () {
      this.reopenPreview()
    },
    isScribbleQuestion () {
      this.reopenPreview()
    }
  },
  mounted () {
    if (this.inPage) {
      this.open()
    }
  },
  beforeDestroy () {
    this.close()
  },
  methods: {
    async open () {
      this.errorMessage = ''
      this.ready = false
      this.loadingMessage = 'Getting the canvas ready...'
      try {
        this.targetImageSrc = await this.getTargetImageSrc()
      } catch (error) {
        this.loadingMessage = ''
        this.errorMessage = error.message
        return
      }
      const img = await this.loadImage(this.targetImageSrc)
      this.imageSize = { width: img.naturalWidth, height: img.naturalHeight }
      this.mountEditor(img)
      this.loadingMessage = ''
      this.ready = true
      await this.$nextTick()
      this.fitBox()
      window.addEventListener('resize', this.fitBox)
      // the page may show this before it has its full width (or while it's still hidden): refit when it changes
      const holder = this.$refs.editorWrap && this.$refs.editorWrap.parentElement
      if (holder && window.ResizeObserver && !this.holderObserver) {
        this.holderObserver = new ResizeObserver(() => this.fitBox())
        this.holderObserver.observe(holder)
      }
    },
    // the drawing area takes the image's shape, so there's no empty band around the image
    fitBox () {
      const wrap = this.$refs.editorWrap
      if (!wrap || !wrap.clientWidth) {
        return
      }
      if (this.isBlank && this.markerArea && !this.reshaping && !this.markerArea.getState().markers.length) {
        // nothing drawn yet: give the bare canvas the shape of the space it now has
        const { height } = this.blankSize()
        if (Math.abs(height - this.imageSize.height) > 10) {
          this.reshapeBlank()
          return
        }
      }
      const { width, height } = this.imageSize
      // up to the width available and 60% of the window's height; a small image is enlarged at most twice
      const scale = Math.min(wrap.clientWidth / width, (window.innerHeight * 0.6) / height, BOX_MAX_ENLARGE)
      // + the 1px border on each side
      this.boxStyle = {
        width: `${Math.floor(width * scale) + 2}px`,
        height: `${Math.floor(height * scale) + 2}px`
      }
      this.$nextTick(() => {
        if (this.markerArea) {
          this.markerArea.autoZoom()
        }
      })
    },
    async reshapeBlank () {
      this.reshaping = true
      this.close()
      await this.open()
      this.reshaping = false
    },
    // as soon as the window starts to close: the modal re-renders while it closes, which would move marker.js's element
    close () {
      window.removeEventListener('resize', this.fitBox)
      if (this.holderObserver) {
        this.holderObserver.disconnect()
        this.holderObserver = null
      }
      this.saveDraft()
      if (this.markerArea && this.markerArea.parentNode) {
        this.markerArea.parentNode.removeChild(this.markerArea)
      }
      this.markerArea = null
      this.ready = false
    },
    reopenPreview () {
      if (this.keepsNoDraft) {
        this.close()
        this.open()
      }
    },
    async getTargetImageSrc () {
      this.isBlank = false
      if (this.backgroundSrc) {
        return this.fitImage(this.backgroundSrc)
      }
      if (this.isScribbleQuestion && this.questionId) {
        const { data } = await axios.get(`/api/scribble/questions/${this.questionId}/background`)
        if (data.type !== 'success') {
          throw new Error(data.message)
        }
        if (data.data_url) {
          return this.fitImage(data.data_url)
        }
      }
      this.isBlank = true
      return this.blankImageSrc()
    },
    // a bare canvas as wide as the space it's shown in, at most 60% of the window high
    blankSize () {
      const draft = this.readDraft()
      if (draft && draft.width === BLANK_WIDTH && draft.height > 0 && draft.markers && draft.markers.length) {
        // keep the shape a drawing was started on, so it comes back as it was
        return { width: BLANK_WIDTH, height: draft.height }
      }
      // the drawing area itself is still hidden, so measure what holds it
      const holder = this.$refs.editorWrap && this.$refs.editorWrap.parentElement
      const available = holder ? holder.clientWidth : 0
      if (!available) {
        return { width: BLANK_WIDTH, height: BLANK_HEIGHT }
      }
      const shape = Math.min(BLANK_WIDEST, Math.max(BLANK_WIDTH / BLANK_HEIGHT, available / (window.innerHeight * 0.6)))
      return { width: BLANK_WIDTH, height: Math.round(BLANK_WIDTH / shape) }
    },
    blankImageSrc () {
      const { width, height } = this.blankSize()
      const canvas = document.createElement('canvas')
      canvas.width = width
      canvas.height = height
      const context = canvas.getContext('2d')
      context.fillStyle = '#ffffff'
      context.fillRect(0, 0, width, height)
      return canvas.toDataURL('image/png')
    },
    // a white page under the image (transparent PNGs would otherwise save with black behind them), scaled down if huge
    async fitImage (src) {
      const img = await this.loadImage(src)
      const scale = Math.min(1, MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight))
      const canvas = document.createElement('canvas')
      canvas.width = Math.round(img.naturalWidth * scale)
      canvas.height = Math.round(img.naturalHeight * scale)
      const context = canvas.getContext('2d')
      context.fillStyle = '#ffffff'
      context.fillRect(0, 0, canvas.width, canvas.height)
      context.drawImage(img, 0, 0, canvas.width, canvas.height)
      return canvas.toDataURL('image/png')
    },
    loadImage (src) {
      return new Promise((resolve, reject) => {
        const img = document.createElement('img')
        img.onload = () => resolve(img)
        img.onerror = () => reject(new Error('The image to draw on could not be loaded.'))
        img.src = src
      })
    },
    mountEditor (img) {
      const markerArea = new MarkerArea()
      markerArea.targetImage = img
      // edit at the image's own size so the saved drawing doesn't depend on the screen
      markerArea.targetWidth = this.imageSize.width
      markerArea.targetHeight = this.imageSize.height
      markerArea.autoZoomOut = true
      markerArea.autoZoomIn = true
      markerArea.addEventListener('areastatechange', () => this.updateState())
      markerArea.addEventListener('markerselect', () => this.updateState())
      markerArea.addEventListener('markerdeselect', () => this.updateState())
      markerArea.addEventListener('pointerup', () => setTimeout(() => this.updateState(), 0))
      markerArea.addEventListener('markercreate', () => {
        // drawing, arrows and lines stay on, so several strokes don't need several clicks
        if (this.tool !== 'TextMarker') {
          setTimeout(() => this.armTool(), 0)
        }
        setTimeout(() => {
          // a new text box opens with "Text" selected-to-replace, so the first keystroke starts the student's text
          const field = markerArea.shadowRoot && markerArea.shadowRoot.activeElement
          if (field && field.tagName === 'TEXTAREA') {
            field.select()
          }
        }, 0)
      })
      this.$refs.editorContainer.appendChild(markerArea)
      const draft = this.readDraft()
      if (draft && draft.width === this.imageSize.width && draft.height === this.imageSize.height) {
        markerArea.restoreState(draft)
      }
      this.markerArea = markerArea
      this.armTool()
      this.updateState()
    },
    updateState () {
      const markerArea = this.markerArea
      if (!markerArea) {
        return
      }
      this.canUndo = markerArea.isUndoPossible
      this.canRedo = markerArea.isRedoPossible
      this.hasSelection = markerArea.selectedMarkerEditors.length > 0
      this.hasMarks = markerArea.getState().markers.length > 0
      this.saveDraft()
    },
    useTool (tool) {
      this.tool = tool
      this.armTool()
    },
    armTool () {
      if (!this.markerArea) {
        return
      }
      if (this.tool === 'select') {
        this.markerArea.switchToSelectMode()
        return
      }
      const editor = this.markerArea.createMarker(this.tool)
      if (editor) {
        this.applyColor(editor)
        this.applySize(editor)
      }
    },
    applyColor (editor) {
      if ('color' in editor) {
        editor.color = this.color // text
      } else if ('strokeColor' in editor) {
        editor.strokeColor = this.color // drawing, arrows, lines
      }
    },
    // sizes follow the canvas: about 2% of its longer side for text
    applySize (editor) {
      const option = this.sizes.find(item => item.value === this.size)
      const longerSide = Math.max(this.imageSize.width, this.imageSize.height)
      if ('fontSize' in editor) {
        editor.fontSize = { value: Math.max(12, Math.round(longerSide * 0.02 * option.factor)), units: 'px', step: 1 }
      } else if ('strokeWidth' in editor) {
        editor.strokeWidth = Math.max(2, Math.round(longerSide * 0.0025 * option.factor))
      }
    },
    useColor (color) {
      this.color = color
      this.restyleSelection()
    },
    useSize (size) {
      this.size = size
      this.restyleSelection()
    },
    restyleSelection () {
      if (!this.markerArea) {
        return
      }
      const selected = this.markerArea.selectedMarkerEditors
      selected.forEach(editor => {
        this.applyColor(editor)
        this.applySize(editor)
      })
      if (!selected.length) {
        this.armTool()
      }
      this.updateState()
    },
    undo () {
      this.markerArea && this.markerArea.undo()
      this.updateState()
    },
    redo () {
      this.markerArea && this.markerArea.redo()
      this.updateState()
    },
    deleteSelected () {
      this.markerArea && this.markerArea.deleteSelectedMarkers()
      this.updateState()
    },
    startOver () {
      if (!this.markerArea) {
        return
      }
      this.markerArea.restoreState({ ...this.markerArea.getState(), markers: [] }, true)
      this.armTool()
      this.updateState()
    },
    readDraft () {
      if (this.keepsNoDraft) {
        return null
      }
      try {
        const draft = window.localStorage.getItem(this.draftKey)
        return draft ? JSON.parse(draft) : null
      } catch (error) {
        return null
      }
    },
    saveDraft () {
      if (!this.markerArea || this.keepsNoDraft) {
        return
      }
      try {
        window.localStorage.setItem(this.draftKey, JSON.stringify(this.markerArea.getState()))
      } catch (error) {
        // no storage (private browsing, full): the drawing just isn't kept between visits
      }
    },
    async rasterize () {
      const state = this.markerArea.getState()
      const renderer = new Renderer()
      renderer.targetImage = await this.loadImage(this.targetImageSrc)
      renderer.naturalSize = true
      renderer.imageType = 'image/png'
      const dataUrl = await renderer.rasterize(state)
      const response = await fetch(dataUrl)
      return response.blob()
    },
    // the marks that count as an answer: a text box left empty doesn't
    hasAnswer () {
      return this.markerArea.getState().markers
        .some(marker => marker.typeName !== 'TextMarker' || (marker.text || '').trim())
    },
    async useAsSolution () {
      if (!this.markerArea) {
        return
      }
      if (!this.hasAnswer()) {
        this.$noty.info('Please draw the solution first.')
        return
      }
      this.saving = true
      try {
        // finish any text still being typed
        this.markerArea.switchToSelectMode()
        this.$emit('drawn', await this.rasterize())
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.saving = false
    },
    async submit () {
      if (!this.markerArea || this.keepsNoDraft) {
        return
      }
      if (!this.hasAnswer()) {
        this.$noty.info('Please draw your answer before you submit it.')
        return
      }
      this.saving = true
      try {
        if (this.inline) {
          // the window does this check when it opens; in the page it's done on submit
          const { data: check } = await axios.post('/api/submission-files/can-submit-file-submission', {
            assignmentId: this.assignmentId,
            questionId: this.questionId
          })
          if (check.type === 'error') {
            this.$noty.error(check.message)
            this.saving = false
            return
          }
        }
        // finish any text still being typed
        this.markerArea.switchToSelectMode()
        const png = await this.rasterize()
        const { data } = await axios.post('/api/s3/pre-signed-url', {
          assignment_id: this.assignmentId,
          upload_file_type: 'submission',
          file_name: 'scribble.png'
        })
        if (data.type === 'error') {
          this.$noty.error(data.message)
          this.saving = false
          return
        }
        const upload = await fetch(data.preSignedURL, {
          method: 'PUT',
          headers: { 'Content-Type': 'image/png' },
          body: png
        })
        if (!upload.ok) {
          throw new Error('We were not able to save your drawing to our server.  Please try again or contact us if the problem persists.')
        }
        this.saveDraft()
        this.$emit('uploaded', { s3Key: data.s3_key, originalFilename: 'scribble.png' })
        if (!this.inline) {
          this.$bvModal.hide(this.modalId)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.saving = false
    }
  }
}
</script>

<style scoped>
.scribble-editor {
  /* fitBox sets the size to the image's shape; this is until it does */
  width: 100%;
  height: 60vh;
  max-width: 100%;
  margin: 0 auto;
  border: 1px solid #ced4da;
  background: #f1f3f5;
  overflow: hidden;
}

.scribble-swatch {
  width: 24px;
  height: 24px;
  border-radius: 50%;
  border: 2px solid #fff;
  box-shadow: 0 0 0 1px #adb5bd;
  margin-right: 6px;
  padding: 0;
  cursor: pointer;
}

.scribble-swatch.active {
  box-shadow: 0 0 0 2px #007bff;
}
</style>

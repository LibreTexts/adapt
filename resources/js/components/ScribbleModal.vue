<template>
  <!-- a window students draw their answer in (the "draw your answer" option on other question types);
       with inline, right in the page under a Scribble question's prompt;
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
    <!-- Upload file and draw: first the image, then the drawing tools on it -->
    <div v-show="choosingImage" class="scribble-choose-image">
      <input ref="studentImageInput"
             type="file"
             accept="image/*"
             class="d-none"
             aria-label="The image to draw on"
             @change="useStudentImage"
      >
      <b-button variant="primary" size="sm" :disabled="saving" @click="$refs.studentImageInput.click()">
        Upload an Image
      </b-button>
    </div>
    <!-- a wrapper does the hiding: d-flex's display: flex !important would win over v-show -->
    <div v-show="ready">
      <div class="scribble-tools d-flex flex-wrap align-items-center mb-2">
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
            <!-- this version of the icons has no eraser -->
            <svg v-if="option.value === 'eraser'"
                 viewBox="0 0 16 16"
                 width="1em"
                 height="1em"
                 fill="currentColor"
                 aria-hidden="true"
                 class="b-icon bi"
            >
              <path
                d="M8.09 1.65a1.5 1.5 0 0 1 2.12 0l4.14 4.14a1.5 1.5 0 0 1 0 2.12L8.6 13.66H13.5a.5.5 0 0 1 0 1H5.03a1.5 1.5 0 0 1-1.06-.44L1.65 11.9a1.5 1.5 0 0 1 0-2.12L8.09 1.65zM6.53 4.62 2.36 8.79a.5.5 0 0 0 0 .7l2.32 2.33a.5.5 0 0 0 .35.14h2.16l3.42-3.42-4.08-3.92z"
              />
            </svg>
            <b-icon v-else :icon="option.icon" :scale="option.scale || 1" aria-hidden="true" />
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
    </div>
    <div v-show="ready" ref="editorWrap" class="scribble-editor-wrap">
      <div ref="editorContainer" class="scribble-editor" :style="boxStyle" />
      <div v-show="eraserRing.shown"
           class="scribble-eraser-ring"
           :style="{ left: `${eraserRing.x}px`, top: `${eraserRing.y}px`, width: `${eraserRing.size}px`, height: `${eraserRing.size}px` }"
      />
    </div>
    <p v-show="ready && solution" class="small text-muted mt-2 mb-0">
      Draw the solution on the question's image, then <strong>Use as Solution</strong>.
    </p>
    <div v-show="ready && studentUpload" class="mt-2">
      <b-button size="sm" variant="outline-primary" :disabled="saving" @click="chooseDifferentImage">
        Use a Different Image
      </b-button>
    </div>
    <p v-show="ready && !preview && !solution" class="small text-muted mt-2 mb-0">
      To erase, use the eraser and drag over what you want to erase, or choose
      <b-icon icon="cursor" aria-hidden="true" /> Select, click a mark, then <b-icon icon="backspace" aria-hidden="true" />.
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
// Upload file and draw: an uploaded image (a phone photo can be 4000 pixels wide or more) is scaled down to this width
const UPLOAD_MAX_WIDTH = 1600
// how much a small image may be enlarged to fill the drawing area
const BOX_MAX_ENLARGE = 2

// Erasing, as in a paint program: strokes are cut where the eraser passes; a line, an arrow or a text box it
// touches is removed whole. Works on the drawing's state (image coordinates); true when something was erased.
function eraseAt (state, point, radius) {
  let changed = false
  const markers = []
  for (const marker of state.markers) {
    const reach = radius + (marker.strokeWidth || 0) / 2
    if (marker.typeName === 'FreehandMarker' && Array.isArray(marker.points)) {
      const pieces = cutStroke(marker.points, point, reach, radius)
      if (pieces === null) {
        markers.push(marker)
      } else {
        changed = true
        pieces.forEach(points => markers.push({ ...marker, points }))
      }
    } else if (['LineMarker', 'ArrowMarker'].includes(marker.typeName) && 'x1' in marker) {
      if (distanceToSegment(point, { x: marker.x1, y: marker.y1 }, { x: marker.x2, y: marker.y2 }) <= reach) {
        changed = true
      } else {
        markers.push(marker)
      }
    } else if ('left' in marker && 'width' in marker) {
      const nearestX = Math.max(marker.left, Math.min(point.x, marker.left + marker.width))
      const nearestY = Math.max(marker.top, Math.min(point.y, marker.top + marker.height))
      if (Math.hypot(point.x - nearestX, point.y - nearestY) <= radius) {
        changed = true
      } else {
        markers.push(marker)
      }
    } else {
      markers.push(marker)
    }
  }
  state.markers = markers
  return changed
}

// the parts of a stroke left after erasing around point (null: the eraser didn't touch it)
function cutStroke (points, point, reach, radius) {
  if (!points.some((p, i) => i && distanceToSegment(point, points[i - 1], p) <= reach) &&
    !(points.length === 1 && Math.hypot(points[0].x - point.x, points[0].y - point.y) <= reach)) {
    return null
  }
  // points close together, so the cut follows the eraser rather than the stroke's original points
  const step = Math.max(1, radius / 3)
  const dense = [points[0]]
  for (let i = 1; i < points.length; i++) {
    const a = points[i - 1]
    const b = points[i]
    const parts = Math.ceil(Math.hypot(b.x - a.x, b.y - a.y) / step)
    for (let part = 1; part <= parts; part++) {
      dense.push({ x: a.x + (b.x - a.x) * part / parts, y: a.y + (b.y - a.y) * part / parts })
    }
  }
  const pieces = []
  let piece = []
  for (const p of dense) {
    if (Math.hypot(p.x - point.x, p.y - point.y) <= reach) {
      if (piece.length > 1) {
        pieces.push(piece)
      }
      piece = []
    } else {
      piece.push(p)
    }
  }
  if (piece.length > 1) {
    pieces.push(piece)
  }
  return pieces
}

function distanceToSegment (p, a, b) {
  const dx = b.x - a.x
  const dy = b.y - a.y
  const lengthSquared = dx * dx + dy * dy
  const t = lengthSquared ? Math.max(0, Math.min(1, ((p.x - a.x) * dx + (p.y - a.y) * dy) / lengthSquared)) : 0
  return Math.hypot(p.x - (a.x + t * dx), p.y - (a.y + t * dy))
}

export default {
  name: 'ScribbleModal',
  props: {
    modalId: { type: String, default: 'modal-scribble' },
    assignmentId: { type: [Number, String], required: true },
    questionId: { type: [Number, String], required: true },
    userId: { type: [Number, String], required: true },
    // a Scribble question may have an image to draw on; other questions get a bare canvas
    isScribbleQuestion: { type: Boolean, default: false },
    submitButtonActive: { type: Boolean, default: true },
    // in the page instead of a window, for instructors: nothing is kept or submitted
    preview: { type: Boolean, default: false },
    // in the page for students: drawn, kept and submitted like the window, without opening one
    inline: { type: Boolean, default: false },
    // in the page, in the question editor: the author's drawing is handed back (drawn), not submitted
    solution: { type: Boolean, default: false },
    // the image to draw on, when it's known here (an editor's upload not saved yet); otherwise it's fetched
    backgroundSrc: { type: String, default: '' },
    // Upload file and draw: the student uploads the image (a photo of their work, say), then draws on it
    studentUpload: { type: Boolean, default: false }
  },
  data: () => ({
    // the drawing so far, kept only while the student stays on the page (closing the window and opening it again
    // brings it back); nothing is kept in the browser, so leaving the page without submitting loses it
    draft: null,
    // the image the student uploaded (Upload file and draw), kept while they stay on the page like the drawing
    uploadedSrc: '',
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
    // red, so marks stand out on the image
    color: '#c01c28',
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
      { value: 'CalloutMarker', icon: 'chat-square-text', title: 'Callout: text in a bubble that points to a spot' },
      { value: 'eraser', title: 'Eraser: drag over what you want to erase (S, M and L set its size)' },
      { value: 'select', icon: 'cursor', title: 'Select: click a mark, or drag a box around several' }
    ],
    // erasing: the drawing being erased, whether it changed, and where the pointer was last
    erasing: false,
    eraseWork: null,
    eraseChanged: false,
    eraseLast: null,
    eraseFrame: 0,
    eraserRing: { shown: false, x: 0, y: 0, size: 0 },
    // touch pointers on the drawing area, and pointers kept from marker.js (they would pan or zoom the image)
    touchPointers: [],
    blockedPointers: [],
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
    // Upload file and draw, before the image is chosen
    choosingImage () {
      return this.studentUpload && !this.uploadedSrc && !this.loadingMessage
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
    // the image stays put: these listeners run before marker.js's, which would pan or zoom it
    const container = this.$refs.editorContainer
    container.addEventListener('wheel', this.keepWheelForPage, true)
    container.addEventListener('pointerdown', this.onPointerDown, true)
    container.addEventListener('pointermove', this.onPointerMove, true)
    container.addEventListener('pointerup', this.onPointerUp, true)
    container.addEventListener('pointercancel', this.onPointerUp, true)
    container.addEventListener('pointerleave', this.hideEraserRing)
    if (this.inPage) {
      this.open()
    }
  },
  beforeDestroy () {
    const container = this.$refs.editorContainer
    if (container) {
      container.removeEventListener('wheel', this.keepWheelForPage, true)
      container.removeEventListener('pointerdown', this.onPointerDown, true)
      container.removeEventListener('pointermove', this.onPointerMove, true)
      container.removeEventListener('pointerup', this.onPointerUp, true)
      container.removeEventListener('pointercancel', this.onPointerUp, true)
      container.removeEventListener('pointerleave', this.hideEraserRing)
    }
    this.close()
  },
  methods: {
    async open () {
      if (!this.keepsNoDraft) {
        this.forgetStoredDraft()
      }
      this.errorMessage = ''
      this.ready = false
      if (this.studentUpload && !this.uploadedSrc) {
        // first the image: the drawing tools open once it's chosen
        this.loadingMessage = ''
        return
      }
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
      if (this.studentUpload) {
        return this.fitImage(this.uploadedSrc, UPLOAD_MAX_WIDTH)
      }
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
    async fitImage (src, maxWidth = MAX_SIDE) {
      const img = await this.loadImage(src)
      const scale = Math.min(1, MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight), maxWidth / img.naturalWidth)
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
      // the image always fills the drawing area: it can't be dragged around (marker.js pans an enlarged image when
      // an empty spot is dragged)
      markerArea.panTo = () => {}
      markerArea.addEventListener('areastatechange', () => this.updateState())
      markerArea.addEventListener('markerselect', () => this.updateState())
      markerArea.addEventListener('markerdeselect', () => this.updateState())
      markerArea.addEventListener('pointerup', () => setTimeout(() => this.updateState(), 0))
      markerArea.addEventListener('markercreate', () => {
        // drawing, arrows and lines stay on, so several strokes don't need several clicks
        if (!['TextMarker', 'CalloutMarker'].includes(this.tool)) {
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
    keepWheelForPage (event) {
      // scrolling over the drawing scrolls the page instead of moving the image
      event.stopPropagation()
    },
    onPointerDown (event) {
      if (event.pointerType === 'touch') {
        this.touchPointers.push(event.pointerId)
      }
      // a second finger (pinch), the middle button or Alt+drag would pan or zoom the image
      const pansOrZooms = (event.pointerType === 'touch' && this.touchPointers.length > 1) ||
        (event.pointerType !== 'touch' && (event.button === 1 || (event.button === 0 && event.altKey)))
      if (pansOrZooms) {
        this.blockedPointers.push(event.pointerId)
        event.stopPropagation()
        event.preventDefault()
        return
      }
      if (this.tool === 'eraser' && this.markerArea && event.button === 0) {
        event.stopPropagation()
        event.preventDefault()
        this.startErasing(event)
      }
    },
    onPointerMove (event) {
      if (this.blockedPointers.includes(event.pointerId)) {
        event.stopPropagation()
        return
      }
      if (this.tool === 'eraser') {
        this.showEraserRing(event)
        if (this.erasing) {
          event.stopPropagation()
          event.preventDefault()
          this.eraseAlong(event)
        }
      }
    },
    onPointerUp (event) {
      this.touchPointers = this.touchPointers.filter(id => id !== event.pointerId)
      if (this.blockedPointers.includes(event.pointerId)) {
        this.blockedPointers = this.blockedPointers.filter(id => id !== event.pointerId)
        event.stopPropagation()
        return
      }
      if (this.erasing) {
        event.stopPropagation()
        this.finishErasing()
      }
    },
    // the image as it's shown: where a point on the screen is on the image, and how many image pixels a screen pixel is
    imageOnScreen () {
      const root = this.markerArea && this.markerArea.shadowRoot
      const images = root ? [...root.querySelectorAll('img')] : []
      const shown = images.map(img => img.getBoundingClientRect()).filter(rect => rect.width > 0)
      const rect = shown.length
        ? shown.reduce((largest, next) => next.width * next.height > largest.width * largest.height ? next : largest)
        : this.$refs.editorContainer.getBoundingClientRect()
      return { rect, scale: this.imageSize.width / rect.width }
    },
    eraserScreenRadius () {
      return { small: 8, medium: 14, large: 28 }[this.size] || 14
    },
    showEraserRing (event) {
      const wrap = this.$refs.editorWrap.getBoundingClientRect()
      const size = this.eraserScreenRadius() * 2
      this.eraserRing = { shown: true, x: event.clientX - wrap.left - size / 2, y: event.clientY - wrap.top - size / 2, size }
    },
    hideEraserRing () {
      this.eraserRing = { ...this.eraserRing, shown: false }
    },
    startErasing (event) {
      this.erasing = true
      this.eraseChanged = false
      this.eraseLast = null
      // the drawing as it is before this erase, so Undo brings it back
      this.markerArea.undoRedoManager && this.markerArea.undoRedoManager.addUndoStep(this.markerArea.getState())
      this.eraseWork = JSON.parse(JSON.stringify(this.markerArea.getState()))
      try {
        this.$refs.editorContainer.setPointerCapture(event.pointerId)
      } catch (error) {
        // the pointer may already be gone
      }
      this.eraseAlong(event)
    },
    // erases along the way from the last point, so a fast stroke doesn't skip anything
    eraseAlong (event) {
      const { rect, scale } = this.imageOnScreen()
      const point = { x: (event.clientX - rect.left) * scale, y: (event.clientY - rect.top) * scale }
      const radius = this.eraserScreenRadius() * scale
      const from = this.eraseLast || point
      const steps = Math.max(1, Math.ceil(Math.hypot(point.x - from.x, point.y - from.y) / (radius / 2)))
      for (let step = 1; step <= steps; step++) {
        const at = { x: from.x + (point.x - from.x) * step / steps, y: from.y + (point.y - from.y) * step / steps }
        if (eraseAt(this.eraseWork, at, radius)) {
          this.eraseChanged = true
        }
      }
      this.eraseLast = point
      if (this.eraseChanged && !this.eraseFrame) {
        this.eraseFrame = window.requestAnimationFrame(() => {
          this.eraseFrame = 0
          if (this.markerArea && this.erasing) {
            this.markerArea.restoreState(JSON.parse(JSON.stringify(this.eraseWork)), false)
          }
        })
      }
    },
    finishErasing () {
      this.erasing = false
      if (this.eraseFrame) {
        window.cancelAnimationFrame(this.eraseFrame)
        this.eraseFrame = 0
      }
      if (this.markerArea && this.eraseChanged) {
        // one undo step for the whole erase
        this.markerArea.restoreState(JSON.parse(JSON.stringify(this.eraseWork)), true)
        this.markerArea.switchToSelectMode()
      }
      this.eraseWork = null
      this.eraseLast = null
      this.updateState()
    },
    armTool () {
      if (!this.markerArea) {
        return
      }
      if (this.tool === 'select' || this.tool === 'eraser') {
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
      if (editor.marker && editor.marker.typeName === 'CalloutMarker') {
        // the text and the bubble's outline in the color; a white bubble, so it can be read over any image
        editor.color = this.color
        editor.strokeColor = this.color
        editor.fillColor = '#ffffff'
      } else if ('color' in editor) {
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
      return this.keepsNoDraft ? null : this.draft
    },
    saveDraft () {
      if (!this.markerArea || this.keepsNoDraft) {
        return
      }
      this.draft = this.markerArea.getState()
    },
    // drawings used to be kept in the browser between visits: remove any left there
    forgetStoredDraft () {
      try {
        window.localStorage.removeItem(this.draftKey)
      } catch (error) {
        // no storage: nothing to remove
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
      // Upload file and draw: the uploaded image (a photo of their work) is an answer even without marks
      return Boolean(this.studentUpload && this.uploadedSrc) || this.markerArea.getState().markers
        .some(marker => !['TextMarker', 'CalloutMarker'].includes(marker.typeName) || (marker.text || '').trim())
    },
    async useStudentImage (event) {
      const file = event.target.files[0]
      event.target.value = ''
      if (!file) {
        return
      }
      this.errorMessage = ''
      if (!/^image\//.test(file.type)) {
        this.errorMessage = 'Please choose an image, such as a photo (JPEG) or a PNG.'
        return
      }
      let src
      try {
        src = await new Promise((resolve, reject) => {
          const reader = new FileReader()
          reader.onload = () => resolve(reader.result)
          reader.onerror = () => reject(new Error('read'))
          reader.readAsDataURL(file)
        })
        // only an image the browser can show can be drawn on (some phones' HEIC photos can't be, outside Safari)
        await this.loadImage(src)
      } catch (error) {
        this.errorMessage = 'That image could not be opened here.  Please try a JPEG or PNG.'
        return
      }
      this.close()
      this.draft = null
      this.uploadedSrc = src
      await this.open()
    },
    async chooseDifferentImage () {
      const drawn = this.markerArea && this.markerArea.getState().markers.length
      if (drawn) {
        const confirmed = await this.$bvModal.msgBoxConfirm('What you drew on this image will be lost.', {
          title: 'Use a different image?',
          okTitle: 'Use a Different Image',
          okVariant: 'danger',
          cancelTitle: 'Cancel',
          buttonSize: 'sm',
          size: 'md'
        })
        if (!confirmed) {
          return
        }
      }
      this.$refs.studentImageInput.click()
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
.scribble-editor-wrap {
  position: relative;
}

.scribble-editor {
  /* fitBox sets the size to the image's shape; this is until it does */
  width: 100%;
  height: 60vh;
  max-width: 100%;
  margin: 0 auto;
  border: 1px solid #ced4da;
  background: #fff;
  overflow: hidden;
  touch-action: none;
}

.scribble-eraser-ring {
  position: absolute;
  border: 1px solid #495057;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.4);
  pointer-events: none;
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

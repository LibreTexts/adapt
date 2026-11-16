<template>
  <!-- small when ADAPT can create sections in Canvas; full size otherwise, so it isn't missed under "Sections come
       from Canvas" (which reads as if everything about sections syncs) -->
  <p :class="status === 'allowed' ? 'small text-muted' : ''">
    <template v-if="status === 'allowed'">
      Your school lets ADAPT create and rename sections in Canvas, so a section added in ADAPT can be added to Canvas
      too. ADAPT never moves students between Canvas sections: that's still done in Canvas.
    </template>
    <template v-else-if="status === 'reconnect'">
      <strong>ADAPT can't create sections in Canvas yet.</strong>
      Your school lets ADAPT create and rename sections in Canvas, but your Canvas connection was made before that.
      To use it, <a href="#" @click.prevent="checkWithCanvas">give ADAPT permission once more</a> (this takes you to
      Canvas and back). Until then, sections go one way: create any missing section in Canvas first (Canvas course
      Settings, then Sections), then match it with its ADAPT section.
    </template>
    <template v-else-if="status === 'ask'">
      <strong>ADAPT can't create sections in Canvas yet.</strong>
      Your school may let ADAPT create sections in Canvas for you; ADAPT has to ask Canvas to find out
      (<a href="#" @click.prevent="checkWithCanvas">check with Canvas</a>, which takes you to Canvas and back).
      Until then, sections go one way: create any missing section in Canvas first (Canvas course Settings, then
      Sections), then match it with its ADAPT section.
    </template>
    <template v-else>
      <strong>ADAPT can't create sections in Canvas.</strong>
      Sections go one way: ADAPT matches its sections with Canvas sections, but your school's Canvas doesn't let it
      create sections there, or move students between them. Create any missing section in Canvas first (Canvas course
      Settings, then Sections), then match it with its ADAPT section.
      <span v-if="status === 'not_allowed'">
        If your Canvas administrator allows it later, ADAPT notices on its own.
      </span>
    </template>
  </p>
</template>

<script>
import axios from 'axios'

// Whether ADAPT can create and rename this course's Canvas sections: optional, up to the school's Canvas admin
// (App\Services\Canvas\CanvasSectionWrite).  status: 'allowed', 'reconnect', 'ask', 'not_allowed' or null (no sync).
export default {
  name: 'CanvasSectionsPermissionNote',
  props: {
    courseId: {
      type: Number,
      required: true
    },
    status: {
      type: String,
      default: null
    }
  },
  methods: {
    async checkWithCanvas () {
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/permission-url`, { params: { sections_check: 1 } })
        if (data.type !== 'success' || !data.oauth_url) {
          this.$noty.error(data.message || 'ADAPT could not reach Canvas. Please try again.')
          return
        }
        location.href = data.oauth_url
      } catch (error) {
        this.$noty.error(error.message)
      }
    }
  }
}
</script>

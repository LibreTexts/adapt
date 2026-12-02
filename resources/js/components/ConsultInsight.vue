<template>
  <span class="tooltip-wrapper">
    <a
      :id="tooltipId"
      ref="link"
      :href="modalId ? '#' : url"
      :class="[formattingClass, 'info-link']"
      :target="modalId ? null : '_blank'"
      :role="modalId ? 'button' : null"
      :aria-label="label"
      @click="onClick"
    >
      <font-awesome-icon :icon="infoIcon"/>
    </a>

    <b-tooltip
      :target="tooltipId"
      delay="250"
      triggers="hover focus"
    >
      {{ label }}
    </b-tooltip>
  </span>
</template>

<script>
import { faInfoCircle } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'

export default {
  name: 'ConsultInsight',
  components: {
    FontAwesomeIcon
  },
  props: {
    url: {
      type: String,
      default: ''
    },
    formattingClass: {
      type: String,
      default: 'ml-auto mr-1'
    },
    // open this modal instead of an Insight page (same icon, e.g. the gradebook's Grading Information)
    modalId: {
      type: String,
      default: ''
    },
    tooltip: {
      type: String,
      default: ''
    }
  },
  data () {
    return {
      infoIcon: faInfoCircle
    }
  },
  computed: {
    tooltipId () {
      return `consult-insight-tooltip-${this._uid}`
    },
    label () {
      return this.tooltip || 'Consult Insight'
    }
  },
  methods: {
    onClick (event) {
      if (this.modalId) {
        event.preventDefault()
        this.$bvModal.show(this.modalId)
      }
      this.$refs.link.blur()
    }
  }
}
</script>

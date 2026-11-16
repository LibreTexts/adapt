<template>
  <b-form-group
    label-cols-sm="5"
    label-cols-lg="4"
    label-size="sm"
    label-align="left"
  >
    <template #label>
      Groups from Canvas
      <QuestionCircleTooltip :id="`canvas-group-set-tooltip-${questionId}`" />
      <b-tooltip :target="`canvas-group-set-tooltip-${questionId}`" triggers="hover focus" delay="500">
        Use the groups from one of your Canvas group sets (in Canvas: People, then Groups; each tab there is a group
        set, and its groups are listed under it). There will be one discussion group per Canvas group, and
        students go to the group they're in on Canvas. A student moved in Canvas is in their new group the next time
        they open the question; renamed or added groups are picked up within the hour, or right away with "Refresh
        from Canvas". Students who have already commented stay in their group so they still see their comments, and
        the sync's Status lists them. This can only be chosen before students comment.
      </b-tooltip>
    </template>
    <div class="d-inline-flex align-items-center">
      <b-form-select v-model="selectedGroupSetId"
                     :options="groupSetOptions"
                     size="sm"
                     style="width:400px;max-width:100%"
                     :disabled="saving || (discussionCommentsExist && !boundGroupSet)"
                     @change="save"
      />
      <b-spinner v-if="saving" small class="ml-2" />
    </div>
    <div v-if="boundGroupSet" class="small text-muted mt-1">
      {{ boundGroupSet.groups.length }} groups: {{ boundGroupSet.groups.map(group => group.name).join(', ') }}
      <b-button variant="link" size="sm" class="p-0 ml-2 align-baseline" :disabled="refreshing" @click="refresh">
        <b-spinner v-if="refreshing" small />
        <span v-else>Refresh from Canvas</span>
      </b-button>
    </div>
    <div v-if="boundGroupSet && boundGroupSet.message" class="small text-danger mt-1">
      {{ boundGroupSet.message }}
    </div>
  </b-form-group>
</template>

<script>
import axios from 'axios'
import QuestionCircleTooltip from '~/components/QuestionCircleTooltip.vue'

export default {
  name: 'CanvasGroupSetPicker',
  components: { QuestionCircleTooltip },
  props: {
    assignmentId: {
      type: Number,
      required: true
    },
    questionId: {
      type: Number,
      required: true
    },
    // from the discuss-it settings: the group set in use, or null
    groupSet: {
      type: Object,
      default: null
    },
    discussionCommentsExist: {
      type: Boolean,
      default: false
    }
  },
  data: () => ({
    groupSets: [],
    selectedGroupSetId: null,
    boundGroupSet: null,
    saving: false,
    refreshing: false
  }),
  computed: {
    groupSetOptions () {
      const options = [{ value: null, text: 'None (ADAPT assigns groups)' }]
      for (const groupSet of this.groupSets) {
        // the set's own name is what Canvas shows as a tab on People > Groups; its groups are what instructors know
        let groups = ''
        if (groupSet.group_names && groupSet.group_names.length) {
          const names = groupSet.group_names.slice(0, 4).join(', ') + (groupSet.group_names.length > 4 ? ', ...' : '')
          groups = `: ${groupSet.group_names.length} ${groupSet.group_names.length === 1 ? 'group' : 'groups'} (${names})`
        } else if (groupSet.group_names) {
          groups = ': no groups yet'
        } else if (groupSet.groups_count !== null && groupSet.groups_count !== undefined) {
          groups = `: ${groupSet.groups_count} groups`
        }
        options.push({ value: groupSet.id, text: `Group set "${groupSet.name}"${groups}` })
      }
      return options
    }
  },
  watch: {
    groupSet: {
      immediate: true,
      handler (groupSet) {
        this.boundGroupSet = groupSet
        this.selectedGroupSetId = groupSet ? groupSet.id : null
      }
    }
  },
  mounted () {
    this.getGroupSets()
  },
  methods: {
    async getGroupSets () {
      try {
        const { data } = await axios.get(`/api/canvas-sync/assignments/${this.assignmentId}/group-sets`)
        if (data.type === 'error') {
          this.$noty.error(data.message)
          return false
        }
        this.groupSets = data.group_sets
        if (this.boundGroupSet && !this.groupSets.find(groupSet => groupSet.id === this.boundGroupSet.id)) {
          this.groupSets.push({ id: this.boundGroupSet.id, name: this.boundGroupSet.name || 'Current group set', groups_count: this.boundGroupSet.groups.length })
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    // picks up students moved, groups renamed or added in Canvas right away (otherwise: when students open the
    // question, and at least hourly)
    async refresh () {
      this.refreshing = true
      try {
        const { data } = await axios.post(`/api/canvas-sync/assignments/${this.assignmentId}/questions/${this.questionId}/group-set/refresh`)
        this.$noty[data.type](data.message)
        if (data.group_set) {
          // the discussion shows the groups' names and number from here
          this.boundGroupSet = data.group_set
          this.$emit('bound', data.group_set.groups.length, this.boundGroupSet)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.refreshing = false
    },
    async save () {
      this.saving = true
      const previousId = this.boundGroupSet ? this.boundGroupSet.id : null
      try {
        const { data } = await axios.patch(`/api/canvas-sync/assignments/${this.assignmentId}/questions/${this.questionId}/group-set`,
          { lms_group_category_id: this.selectedGroupSetId })
        this.$noty[data.type](data.message)
        if (data.type === 'error') {
          this.selectedGroupSetId = previousId
        } else if (this.selectedGroupSetId) {
          const groupSet = this.groupSets.find(groupSet => groupSet.id === this.selectedGroupSetId)
          this.boundGroupSet = {
            id: this.selectedGroupSetId,
            name: groupSet ? groupSet.name : '',
            groups: data.groups,
            message: null
          }
          this.$emit('bound', data.number_of_groups, this.boundGroupSet)
        } else {
          this.boundGroupSet = null
          this.$emit('unbound')
        }
      } catch (error) {
        this.selectedGroupSetId = previousId
        this.$noty.error(error.message)
      }
      this.saving = false
    }
  }
}
</script>

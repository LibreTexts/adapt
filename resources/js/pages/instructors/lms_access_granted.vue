<template>
  <div>
    <b-modal id="modal-error"
             title="Error"
             ok-only
             :ok-title="courseId ? 'Back to the course' : 'OK'"
             button-size="sm"
             hide-header-close
             no-close-on-backdrop
             no-close-on-esc
             @hidden="backToCourse"
    >
      <p>Your LMS returned the following error:</p>
      <p> {{ errorDescription }}</p>
    </b-modal>
    <b-modal id="modal-canvas-permissions-missing"
             title="ADAPT Can't Connect to Canvas Yet"
             ok-only
             ok-title="Back to the course"
             button-size="sm"
             hide-header-close
             no-close-on-backdrop
             no-close-on-esc
             @hidden="backToCourse"
    >
      <p>
        Your school's Canvas isn't set up to give ADAPT the permissions it needs. Your Canvas administrator can fix
        this in a few minutes; once they have, use "Grant Access" on the course page again.
      </p>
      <p class="mb-0">
        In the meantime, you can still work on your ADAPT assignments.
      </p>
      <template v-if="missingScopes.length">
        <b-button v-b-toggle.collapse-missing-scopes variant="link" size="sm" class="px-0 mt-2">
          Details for your Canvas administrator
        </b-button>
        <b-collapse id="collapse-missing-scopes">
          <p class="small mb-1">
            Canvas didn't allow {{ missingScopes.length }} {{ missingScopes.length === 1 ? 'scope' : 'scopes' }} on
            ADAPT's API key:
          </p>
          <ul class="small pl-3 mb-2">
            <li v-for="scope in missingScopes" :key="scope"><code>{{ scope }}</code></li>
          </ul>
          <b-button size="sm" variant="outline-primary" @click="copyMissingScopes">
            Copy the list
          </b-button>
        </b-collapse>
      </template>
    </b-modal>
    <b-modal id="modal-canvas-sync-not-allowed"
             title="Canvas Sync Not Allowed Yet"
             ok-only
             ok-title="Back to the course"
             button-size="sm"
             hide-header-close
             no-close-on-backdrop
             no-close-on-esc
             @hidden="backToCourse"
    >
      <p>{{ syncMessage }}</p>
      <div v-if="adminEmail">
        <p class="mb-2">
          Your Canvas administrator: <strong>{{ adminEmail }}</strong>
        </p>
        <b-button v-if="adminMailto" size="sm" variant="info" :href="adminMailto">
          Email your administrator
        </b-button>
        <p class="small text-muted mt-2 mb-0">
          This opens an email to them, already written, with the steps and the permissions to enable. Once they've
          made the change, use "Check again" next to the Canvas sync on your course's assignments page.
        </p>
      </div>
    </b-modal>
  </div>
</template>

<script>
import axios from 'axios'
import { copyText } from '~/helpers/CopyText'

export default {
  name: 'LmsAccessGranted',
  data: () => ({
    errorDescription: '',
    missingScopes: [],
    syncMessage: '',
    adminEmail: '',
    adminMailto: '',
    courseId: 0,
    sections: false
  }),
  mounted () {
    const queryString = window.location.search
    const urlParams = new URLSearchParams(queryString)
    // state is the course id, with "-sync" when the instructor was turning on the Canvas sync, then "-sections" when
    // it also asked for the optional permission to create Canvas sections
    // (App\Services\Canvas\CanvasSyncPermission::oauthUrl)
    const state = urlParams.get('state') || ''
    const sync = state.includes('-sync')
    this.sections = state.endsWith('-sections')
    this.courseId = parseInt(state)
    if (urlParams.has('error')) {
      if (sync && this.courseId) {
        this.syncPermissionRefused(urlParams.get('error'), urlParams.get('error_description'))
        return
      }
      if (urlParams.get('error') === 'invalid_scope' && this.courseId) {
        // the school was marked ready for the sync but Canvas doesn't allow its permissions after all: record that
        // and ask again for just ADAPT's usual permissions (once)
        this.retryWithoutSyncPermissions()
        return
      }
      this.errorDescription = urlParams.get('error_description')
      this.$bvModal.show('modal-error')
    } else {
      this.getAccessToken(this.courseId, urlParams.get('code'), sync)
    }
  },
  methods: {
    async getAccessToken (courseId, code, sync) {
      try {
        const query = [sync ? 'sync=1' : '', this.sections ? 'sections=1' : ''].filter(Boolean).join('&')
        const { data } = await axios.get(`/api/lms-api/access-token/course/${courseId}/code/${code}${query ? '?' + query : ''}`)
        try {
          sessionStorage.removeItem(`canvas-access-retry-${courseId}`)
        } catch (error) {
        }
        if (data.type !== 'success') {
          this.errorDescription = data.message
          this.$bvModal.show('modal-error')
        } else {
          if (data.message) {
            this.$noty.success(data.message)
          }
          // the sync's permissions were just granted: the course page finishes turning the sync on (first-sync choice)
          await this.$router.push({
            name: 'instructors.assignments.index',
            params: { courseId: courseId },
            query: data.canvas_sync_choose ? { canvas_sync: 'turn-on' } : {}
          })
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async syncPermissionRefused (error, errorDescription) {
      try {
        const { data } = await axios.post(`/api/canvas-sync/courses/${this.courseId}/permission-refused`,
          { error: error, error_description: errorDescription, sections: this.sections })
        if (data.type === 'retry' && data.oauth_url) {
          // Canvas refused only the optional permission to create sections: ask again without it
          location.href = data.oauth_url
          return
        }
        if (data.type === 'error') {
          throw new Error(data.message)
        }
        this.syncMessage = data.message
        // set when ADAPT couldn't email the administrator itself
        this.adminEmail = data.admin_email || ''
        this.adminMailto = data.mailto || ''
      } catch (axiosError) {
        // ADAPT couldn't record the refusal (so nobody was emailed): still say what Canvas said
        this.syncMessage = error === 'invalid_scope'
          ? "Your school's Canvas doesn't allow ADAPT's sync yet: your Canvas administrator needs to enable a few " +
            'permissions for ADAPT. We were not able to notify them automatically, so please contact us and we\'ll ' +
            'reach out to them.'
          : `Canvas did not give ADAPT permission for the sync${errorDescription ? ': ' + errorDescription : ''}. ` +
            'Please try again or contact us for assistance.'
      }
      this.$bvModal.show('modal-canvas-sync-not-allowed')
    },
    async retryWithoutSyncPermissions () {
      const retryKey = `canvas-access-retry-${this.courseId}`
      const errorDescription = new URLSearchParams(window.location.search).get('error_description') || ''
      try {
        // retry once: a retry started in the last 2 minutes means Canvas refused that one too
        const lastRetry = Number(sessionStorage.getItem(retryKey) || 0)
        if (Date.now() - lastRetry > 2 * 60 * 1000) {
          sessionStorage.setItem(retryKey, String(Date.now()))
          await axios.post(`/api/canvas-sync/courses/${this.courseId}/permission-refused`,
            { error: 'invalid_scope', error_description: errorDescription })
          const { data } = await axios.get(`/api/lms-api/oauth-url/${this.courseId}`)
          if (data.type === 'success' && data.oauth_url) {
            location.href = data.oauth_url
            return
          }
        }
      } catch (error) {
        // fall through to the message below
      }
      try {
        sessionStorage.removeItem(retryKey)
      } catch (error) {
      }
      // Canvas lists what it wouldn't grant: url:GET|/api/v1/...
      this.missingScopes = [...new Set((decodeURIComponent(errorDescription).match(/url:[A-Z]+\|\/api\/v1\/[^\s,;"']+/g) || [])
        .map(scope => scope.replace(/\.$/, '')))]
      this.$bvModal.show('modal-canvas-permissions-missing')
    },
    async copyMissingScopes () {
      try {
        await copyText(this.missingScopes.join('\n'))
        this.$noty.success('Copied, one per line.')
      } catch (error) {
        this.$noty.error(`We were not able to copy the list: ${error.message}`)
      }
    },
    async backToCourse () {
      if (!this.courseId) {
        return
      }
      await this.$router.push({ name: 'instructors.assignments.index', params: { courseId: this.courseId } })
    }
  }
}
</script>

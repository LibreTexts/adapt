<template>
  <!-- One regrade request's conversation, oldest message first, with a box to reply and attach a file -->
  <div class="regrade-conversation">
    <div v-for="message in messages"
         :key="`regrade-conversation-message-${message.id}`"
         class="regrade-conversation-message"
         :class="message.author_role === 'grader' ? 'regrade-conversation-message--grader' : 'regrade-conversation-message--student'"
    >
      <div class="small text-muted">
        <strong class="regrade-conversation-author">{{ message.author }}</strong> &middot; {{ message.created_at_formatted }}
      </div>
      <div v-if="message.message" class="regrade-conversation-text">{{ message.message }}</div>
      <b-button v-if="message.attachment_filename"
                variant="link"
                size="sm"
                class="p-0 regrade-conversation-attachment"
                :disabled="openingAttachmentId === message.id"
                @click="openAttachment(message)"
      >
        <b-icon icon="paperclip" aria-hidden="true" />
        {{ message.attachment_filename }}
      </b-button>
    </div>

    <div v-if="!replying" class="mt-2">
      <!-- a student who wrote last and hasn't heard back is adding to their message, not replying -->
      <b-button size="sm" variant="outline-primary" @click="startReply">
        <b-icon :icon="addingToOwnMessage ? 'plus' : 'reply'" aria-hidden="true" />
        {{ addingToOwnMessage ? 'Add a message' : 'Reply' }}
      </b-button>
      <template v-if="viewer === 'grader'">
        <b-button v-if="isOpen"
                  size="sm"
                  variant="primary"
                  class="ml-1"
                  :disabled="saving"
                  @click="resolveWithoutReply"
        >
          Resolve
        </b-button>
        <b-button v-else
                  size="sm"
                  variant="outline-secondary"
                  class="ml-1"
                  :disabled="saving"
                  @click="reopen"
        >
          Reopen
        </b-button>
      </template>
    </div>

    <div v-else class="mt-2 regrade-conversation-reply">
      <b-form-group :label="viewer === 'grader' ? 'Reply to the student' : (addingToOwnMessage ? 'Add to your message to your grader' : 'Reply to your grader')"
                    :label-for="`regrade-conversation-reply-${regradeRequest.id}`"
                    class="mb-2"
      >
        <b-form-textarea :id="`regrade-conversation-reply-${regradeRequest.id}`"
                         v-model="text"
                         rows="3"
                         max-rows="8"
                         :disabled="saving"
        />
      </b-form-group>
      <b-form-group :label-for="`regrade-conversation-file-${regradeRequest.id}`"
                    class="mb-2"
                    :description="`Optional. A PDF or an image (${allowedTypesText}), up to 10 MB.`"
      >
        <template #label>
          <span class="small">Attach a file</span>
        </template>
        <b-form-file :id="`regrade-conversation-file-${regradeRequest.id}`"
                     :key="fileInputKey"
                     v-model="file"
                     :accept="allowedExtensions.map(extension => `.${extension}`).join(',')"
                     size="sm"
                     placeholder="No file chosen"
                     class="regrade-conversation-file"
                     :disabled="saving"
        />
        <b-button v-if="file"
                  variant="link"
                  size="sm"
                  class="p-0 ml-2"
                  :disabled="saving"
                  @click="clearFile"
        >
          Remove file
        </b-button>
      </b-form-group>
      <b-alert v-if="errorMessage" show variant="danger" class="py-1 px-2 small">
        {{ errorMessage }}
      </b-alert>
      <p class="small text-muted mb-2">
        <template v-if="viewer === 'grader'">
          The student is emailed your reply, without your name, and can reply to it.
        </template>
        <template v-else-if="isOpen">
          Your grader is emailed your {{ addingToOwnMessage ? 'message' : 'reply' }}.
        </template>
        <template v-else>
          Your grader is emailed your {{ addingToOwnMessage ? 'message' : 'reply' }}, and your request is opened again.
        </template>
      </p>
      <b-button size="sm" :disabled="saving" @click="cancelReply">
        Cancel
      </b-button>
      <b-button size="sm"
                :variant="viewer === 'grader' && isOpen ? 'outline-primary' : 'primary'"
                :disabled="saving || !hasContent"
                @click="send(false)"
      >
        <b-spinner v-if="saving && !resolving" small class="mr-1" />
        {{ viewer === 'grader' ? 'Reply' : (addingToOwnMessage ? 'Send' : 'Send reply') }}
      </b-button>
      <b-button v-if="viewer === 'grader' && isOpen"
                size="sm"
                variant="primary"
                :disabled="saving"
                @click="hasContent ? send(true) : resolveWithoutReply()"
      >
        <b-spinner v-if="saving && resolving" small class="mr-1" />
        {{ hasContent ? 'Reply and resolve' : 'Resolve' }}
      </b-button>
    </div>
  </div>
</template>

<script>
import axios from 'axios'

const ALLOWED_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'gif']
const MAX_BYTES = 10 * 1024 * 1024

export default {
  name: 'RegradeConversation',
  props: {
    // a regrade request with its messages, from the regrade request endpoints
    regradeRequest: {
      type: Object,
      required: true
    },
    assignmentId: {
      type: [Number, String],
      required: true
    },
    // 'student' or 'grader'
    viewer: {
      type: String,
      default: 'student'
    }
  },
  data: () => ({
    replying: false,
    text: '',
    file: null,
    fileInputKey: 0,
    saving: false,
    resolving: false,
    errorMessage: '',
    openingAttachmentId: 0,
    allowedExtensions: ALLOWED_EXTENSIONS
  }),
  computed: {
    messages () {
      return this.regradeRequest.messages || []
    },
    addingToOwnMessage () {
      const last = this.messages[this.messages.length - 1]
      return this.viewer === 'student' && (!last || last.author_role === 'student')
    },
    isOpen () {
      return this.regradeRequest.status === 'open'
    },
    hasContent () {
      return this.text.trim() !== '' || !!this.file
    },
    allowedTypesText () {
      return ALLOWED_EXTENSIONS.join(', ')
    }
  },
  watch: {
    // a new file clears the complaint about the last one
    file () {
      this.errorMessage = ''
    },
    // another request (another student or question) starts with an empty reply box
    'regradeRequest.id' () {
      this.cancelReply()
    }
  },
  methods: {
    startReply () {
      this.replying = true
      this.$nextTick(() => {
        const textarea = document.getElementById(`regrade-conversation-reply-${this.regradeRequest.id}`)
        if (textarea) {
          textarea.focus()
        }
      })
    },
    cancelReply () {
      this.replying = false
      this.text = ''
      this.errorMessage = ''
      this.clearFile()
    },
    clearFile () {
      this.file = null
      this.fileInputKey++
    },
    fileError (file) {
      const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : ''
      if (!ALLOWED_EXTENSIONS.includes(extension)) {
        return `Please attach a PDF or an image (${this.allowedTypesText}).`
      }
      if (file.size > MAX_BYTES) {
        return 'Files can be at most 10 MB.'
      }
      return ''
    },
    // the file goes straight to S3; the server checks it's there before adding it to the conversation
    async uploadFile (file) {
      const { data } = await axios.post('/api/s3/pre-signed-url', {
        upload_file_type: 'regrade-request',
        file_name: file.name,
        assignment_id: this.assignmentId
      })
      if (data.type !== 'success') {
        throw new Error(data.message)
      }
      const result = await fetch(data.preSignedURL, {
        method: 'PUT',
        body: file,
        headers: { 'Content-Type': file.type || 'application/octet-stream' }
      })
      if (!result.ok) {
        throw new Error('We were not able to upload your file.  Please try again or contact us if the problem persists.')
      }
      return { s3_key: data.s3_key, filename: file.name }
    },
    async send (resolve) {
      this.errorMessage = this.file ? this.fileError(this.file) : ''
      if (this.errorMessage) {
        return
      }
      this.saving = true
      this.resolving = resolve
      try {
        const attachment = this.file ? await this.uploadFile(this.file) : null
        const { data } = await axios.post(`/api/regrade-requests/${this.regradeRequest.id}/messages`, {
          message: this.text,
          attachment,
          resolve
        })
        if (data.type === 'success') {
          this.$noty.success(data.message)
          this.cancelReply()
          this.$emit('changed')
        } else {
          this.errorMessage = data.message
        }
      } catch (error) {
        this.errorMessage = error.message
      }
      this.saving = false
      this.resolving = false
    },
    async resolveWithoutReply () {
      this.saving = true
      this.resolving = true
      try {
        const { data } = await axios.patch(`/api/regrade-requests/${this.regradeRequest.id}/resolve`, { response: '' })
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          this.cancelReply()
          this.$emit('changed')
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.saving = false
      this.resolving = false
    },
    async reopen () {
      this.saving = true
      try {
        const { data } = await axios.patch(`/api/regrade-requests/${this.regradeRequest.id}/reopen`)
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          this.$emit('changed')
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.saving = false
    },
    // the link only lasts a few minutes, so it's fetched when the file is opened. The tab is opened right away so
    // the browser doesn't block it as a pop-up.
    async openAttachment (message) {
      const tab = window.open('', '_blank')
      this.openingAttachmentId = message.id
      try {
        const { data } = await axios.get(`/api/regrade-requests/messages/${message.id}/attachment`)
        if (data.type === 'success') {
          if (tab) {
            tab.opener = null
            tab.location.href = data.url
          } else {
            window.location.href = data.url
          }
        } else {
          if (tab) {
            tab.close()
          }
          this.$noty.error(data.message)
        }
      } catch (error) {
        if (tab) {
          tab.close()
        }
        this.$noty.error(error.message)
      }
      this.openingAttachmentId = 0
    }
  }
}
</script>

<style scoped>
.regrade-conversation-message {
  border-left: 3px solid #dee2e6;
  padding: 0.25rem 0 0.25rem 0.6rem;
  margin-bottom: 0.5rem;
}

.regrade-conversation-message--grader {
  border-left-color: #007bff;
  background-color: #f5f9ff;
}

.regrade-conversation-text {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.regrade-conversation-attachment {
  overflow-wrap: anywhere;
  text-align: left;
}

.regrade-conversation-file {
  max-width: 360px;
}
</style>

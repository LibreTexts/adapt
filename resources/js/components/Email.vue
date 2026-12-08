<template>
  <div>
    <AllFormErrors :all-form-errors="allFormErrors" :modal-id="modalFormErrorsId"/>
    <b-modal
      :id="id"
      ref="modal"
      type="type"
      extra-params="extraParams"
      :title="title"
      size="lg"

    >
      <p>{{ extraEmailModalText }}</p>
      <b-form ref="form">
        <RequiredText v-show="type !== 'contact_grader'"/>
        <b-form-group
          v-show="showRequestInstructorAccessCode"
          label-cols-sm="3"
          label-cols-lg="2"
          label="Subject"
          label-for="subject"
        >
          <template v-slot:label>
            Subject*
          </template>
          <div v-if="showSubjectOptions">
            <b-form-select id="subject"
                           v-model="sendEmailForm.subject"
                           required
                           :options="subjectOptions"
                           style="width:280px"
                           @change="checkIfRequestInstructorAccessCode($event)"
            />
          </div>
          <div v-if="!showSubjectOptions">
            <b-form-input
              id="subject"
              v-model="sendEmailForm.subject"
              required
              class="col-8"
              type="text"
              :class="{ 'is-invalid': sendEmailForm.errors.has('subject') }"
              @keydown="sendEmailForm.errors.clear('subject')"
            />
            <has-error :form="sendEmailForm" field="subject"/>
          </div>
        </b-form-group>
        <div v-show="false">
          <b-form-input
            id="subject"
            v-model="sendEmailForm.subject"
            required
            class="col-8"
            type="text"
            :class="{ 'is-invalid': sendEmailForm.errors.has('subject') }"
            @keydown="sendEmailForm.errors.clear('subject')"
          />
          <has-error :form="sendEmailForm" field="subject"/>
        </div>
        <b-form-group
          v-if="sendEmailForm.subject !== 'Email Change' && type !== 'contact_grader'"
          label-cols-sm="3"
          label-cols-lg="2"
          label="Name*"
          label-for="email_from_name"
        >
          <b-form-input
            id="email_from_name"
            v-model="sendEmailForm.name"
            required
            class="col-6"
            type="text"
            :class="{ 'is-invalid': sendEmailForm.errors.has('name') }"
            @keydown="sendEmailForm.errors.clear('name')"
          />
          <has-error :form="sendEmailForm" field="name"/>
        </b-form-group>
        <b-form-group
          v-if="sendEmailForm.subject !== 'Email Change' && type !== 'contact_grader'"
          label-cols-sm="3"
          label-cols-lg="2"
          label="Email*"
          label-for="email_in_contact_us_form"
        >
          <b-form-input
            id="email_in_contact_us_form"
            v-model="sendEmailForm.email"
            required
            class="col-6"
            type="text"
            :class="{ 'is-invalid': sendEmailForm.errors.has('email') }"
            @keydown="sendEmailForm.errors.clear('email')"
          />
          <has-error :form="sendEmailForm" field="email"/>
        </b-form-group>
        <b-form-group
          v-if="showSchool"
          label-cols-sm="3"
          label-cols-lg="2"
          label="School*"
          label-for="school"
        >
          <b-form-input
            id="school"
            v-model="sendEmailForm.school"
            required
            class="col-6"
            type="text"
            :class="{ 'is-invalid': sendEmailForm.errors.has('school') }"
            @keydown="sendEmailForm.errors.clear('school')"
          />
          <has-error :form="sendEmailForm" field="school"/>
        </b-form-group>
        <div v-if="sendEmailForm.subject === 'Email Change'">
          <p>
            If you are a student and need your emailed changed, please contact your instructor directly. They can update
            your email by going to Course Properties->Students.
          </p>
        </div>

        <b-form-group
          v-if="sendEmailForm.subject !== 'Email Change'"
          label-cols-sm="3"
          label-cols-lg="2"
          label-for="message"
        >
          <template #label>
            <span class="ml-1">Message<span v-show="type !== 'contact_grader'">*</span></span>
          </template>
          <b-form-textarea
            id="message"
            v-model="sendEmailForm.text"
            required
            placeholder="Enter something..."
            rows="6"
            max-rows="6"
            :class="{ 'is-invalid': sendEmailForm.errors.has('text') }"
            @keydown="sendEmailForm.errors.clear('text')"
          />
          <has-error :form="sendEmailForm" field="text"/>
        </b-form-group>
        <!-- a student can show their grader something: a photo of their work, a marked-up PDF -->
        <b-form-group
          v-if="type === 'contact_grader'"
          label-cols-sm="3"
          label-cols-lg="2"
          label-for="contact-grader-file"
          description="Optional. A PDF or an image (pdf, png, jpg, jpeg, gif), up to 10 MB."
        >
          <template #label>
            <span class="ml-1">Attach a file</span>
          </template>
          <b-form-file id="contact-grader-file"
                       :key="fileInputKey"
                       v-model="attachmentFile"
                       accept=".pdf,.png,.jpg,.jpeg,.gif"
                       placeholder="No file chosen"
                       :disabled="sendingEmail"
                       class="contact-grader-file"
          />
          <b-button v-if="attachmentFile"
                    variant="link"
                    size="sm"
                    class="p-0 ml-2"
                    :disabled="sendingEmail"
                    @click="clearAttachment"
          >
            Remove file
          </b-button>
          <div v-if="attachmentError" class="text-danger small mt-1">
            {{ attachmentError }}
          </div>
        </b-form-group>
        <div v-if="sendingEmail" class="float-right">
          <b-spinner small type="grow"/>
          Sending Email...
        </div>
      </b-form>
      <template #modal-footer="{  ok }">
        <b-button size="sm"
                  variant="primary"
                  :disabled="sendEmailForm.subject === 'Email Change'"
                  @click="submitSendEmail()"
        >
          Submit
        </b-button>
      </template>
    </b-modal>
  </div>
</template>
<script>

import axios from 'axios'
import Form from 'vform'
import AllFormErrors from '~/components/AllFormErrors'
import _ from 'lodash'
import { fixInvalid } from '../helpers/accessibility/FixInvalid'

export default {
  components: { AllFormErrors },
  props: {
    fromUser: {
      type: Object,
      default: function () {
        return {}
      }
    },
    title: {
      type: String,
      default: ''
    },
    subject: {
      type: String,
      default: ''
    },
    id: {
      type: String,
      default: ''
    },
    extraEmailModalText: {
      type: String,
      default: ''
    },
    type: {
      type: String,
      default: ''
    }
  },
  data: () => ({
    showRequestInstructorAccessCode: true,
    showSchool: false,
    subjectOptions: [
      { value: 'General Inquiry', text: 'General Inquiry' },

      { value: 'Technical Issue', text: 'Technical Issue' },
      { value: 'Email Change', text: 'Email Change' },
      { value: 'Request Instructor Access Code', text: 'Request Instructor Access Code' },
      { value: 'Integrating ADAPT with LMS', text: 'Integrating ADAPT with LMS' },
      { value: 'Other', text: 'Other' }
    ],
    showSubjectOptions: false,
    modalFormErrorsId: '',
    allFormErrors: [],
    showSendEmailModal: false,
    sendEmailForm: new Form({
      name: '',
      email: '',
      subject: '',
      text: '',
      school: ''
    }),
    sendingEmail: false,
    attachmentFile: null,
    attachmentError: '',
    fileInputKey: 0
  }),
  watch: {
    attachmentFile () {
      this.attachmentError = ''
    }
  },
  created () {
    this.modalFormErrorsId = 'modal-form-errors-' + this.id
    if (this.type === 'contact_us') {
      this.showSubjectOptions = true
    }
    if (this.subject === 'Request Instructor Access Code') {
      this.sendEmailForm.subject = 'Request Instructor Access Code'
      this.showSchool = true
    }
  },
  methods: {
    checkIfRequestInstructorAccessCode (option) {
      this.showSchool = option === 'Request Instructor Access Code'
    },
    resetSendEmailModal () {
      this.sendEmailForm.name = !_.isEmpty(this.fromUser) && this.fromUser.email !== 'anonymous' ? this.fromUser.first_name + ' ' + this.fromUser.last_name : ''
      this.sendEmailForm.email = !_.isEmpty({}) && this.fromUser.email !== 'anonymous' ? this.fromUser.email : ''
      this.sendEmailForm.text = ''
      this.sendEmailForm.school = ''
      this.showSchool = false
      this.sendEmailForm.errors.clear()
      this.clearAttachment()
    },
    clearAttachment () {
      this.attachmentFile = null
      this.attachmentError = ''
      this.fileInputKey++
    },
    // Contact Grader: the file goes straight to S3 first; the server checks it's there before saving the message
    async uploadAttachment () {
      const file = this.attachmentFile
      const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : ''
      if (!['pdf', 'png', 'jpg', 'jpeg', 'gif'].includes(extension)) {
        throw new Error('Please attach a PDF or an image (pdf, png, jpg, jpeg, gif).')
      }
      if (file.size > 10 * 1024 * 1024) {
        throw new Error('Files can be at most 10 MB.')
      }
      const { data } = await axios.post('/api/s3/pre-signed-url', {
        upload_file_type: 'regrade-request',
        file_name: file.name,
        assignment_id: this.sendEmailForm.extraParams ? this.sendEmailForm.extraParams.assignment_id : 0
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
    openSendEmailModal (toUserId = 0) {
      this.showSendEmailModal = true
      this.resetSendEmailModal()
      this.sendEmailForm.to_user_id = toUserId
      this.sendEmailForm.subject = this.subject
      if (this.subject === 'Request Instructor Access Code') {
        this.showSchool = true
        this.showRequestInstructorAccessCode = false
      }
      if (this.type === 'contact_grader') {
        this.showRequestInstructorAccessCode = false
      }
      this.sendEmailForm.type = this.type
      this.$bvModal.show(this.id)
    },
    setExtraParams (extraParams) {
      this.sendEmailForm.extraParams = extraParams
    },
    async submitSendEmail () {
      if (this.sendingEmail) {
        this.$noty.info('Please be patient while we send the email.')
        return false
      }
      this.sendingEmail = true
      if (this.type === 'contact_grader') {
        try {
          this.sendEmailForm.attachment = this.attachmentFile ? await this.uploadAttachment() : null
        } catch (error) {
          this.attachmentError = error.message
          this.sendingEmail = false
          return false
        }
      }
      try {
        const { data } = await this.sendEmailForm.post('/api/email/send')
        if (data.type === 'success') {
          this.$bvModal.hide(this.id)
          this.$emit('sent')
        }
        this.$noty[data.type](data.message)
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
        } else {
          this.$nextTick(() => fixInvalid())
          this.allFormErrors = this.sendEmailForm.errors.flatten()
          this.$bvModal.show(this.modalFormErrorsId)
        }
      }
      this.sendingEmail = false
    }
  }
}
</script>

<style scoped>
.contact-grader-file {
  max-width: 420px;
}
</style>

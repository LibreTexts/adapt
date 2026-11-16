<template>
  <div>
    <AllFormErrors :modal-id="'modal-form-errors-comments'" :all-form-errors="allFormErrors" />
    <AllFormErrors :modal-id="'modal-form-errors-discussion-settings'" :all-form-errors="allFormErrors" />
    <b-modal id="modal-discuss-it-participation-warnings"
             title="Confirm Settings"
             no-close-on-backdrop
    >
      <p v-if="participationWarnings.length === 1">
        {{ participationWarnings[0] }}
      </p>
      <ul v-else class="pl-3">
        <li v-for="(warning, warningIndex) in participationWarnings" :key="`participation-warning-${warningIndex}`">
          {{ warning }}
        </li>
      </ul>
      <p class="mb-0">
        Students who haven't met the completion criteria yet won't be able to complete this question. Anyone who
        already has credit keeps it.
      </p>
      <template #modal-footer>
        <b-button size="sm" @click="$bvModal.hide('modal-discuss-it-participation-warnings')">
          Cancel
        </b-button>
        <b-button size="sm" variant="primary" @click="saveDiscussItSettingsAnyway">
          Save Anyway
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-linked-discussion-notice"
             title="This Discussion Is Shared"
             no-close-on-backdrop
    >
      <p>
        This discussion is shared with other assignments in your course, so you'll see comments from those
        assignments here.
      </p>
      <p class="mb-0">
        The comment you're about to write will count toward
        <strong>{{ assignmentName || 'this assignment' }}</strong> only. If you meant to get credit in a different
        assignment, open the question from that assignment instead.
      </p>
      <template #modal-footer>
        <b-button size="sm" @click="cancelLinkedDiscussionNotice">
          Cancel
        </b-button>
        <b-button size="sm" variant="primary" @click="acknowledgeLinkedDiscussionNotice">
          Continue
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-cannot-delete-comment"
             title="Cannot delete comment"
             size="lg"
             no-close-on-backdrop
    >
      <p>
        You cannot delete this comment since it would cause you to lose the credit received for this question.
        However, you may reach out to your instructor and ask them to delete it for you.
      </p>
      <template #modal-footer>
        <b-button size="sm"
                  variant="primary"
                  @click="$bvModal.hide('modal-cannot-delete-comment')"
        >
          OK
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-discussion-comment-submission-not-accepted"
             title="Submission Not Accepted"
             size="lg"
             hide-footer
             no-close-on-backdrop
    >
      <b-alert show variant="danger">
        {{ discussionCommentSubmissionResultsError }}
      </b-alert>
      <template #modal-footer>
        <b-button size="sm"
                  variant="primary"
                  @click="$bvModal.hide('modal-discussion-comment-submission-not-accepted')"
        >
          OK
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-discussion-comment-submission-accepted"
             title="Submission Accepted"
             size="lg"
             no-close-on-backdrop
             :hide-footer="!+discussItSettingsForm.completion_criteria"
    >
      <div v-if="false">
        {{ discussionCommentSubmissionResults }}
        {{ completionRequirements }}
      </div>
      <table v-if="+discussItSettingsForm.completion_criteria" class="table table-striped table-responsive">
        <thead>
        <tr>
          <th scope="col">
            Description
          </th>
          <th scope="col">
            Minimum Number Required
          </th>
          <th scope="col">
            Number Submitted
          </th>
          <th scope="col">
            Requirement Satisfied
          </th>
        </tr>
        </thead>
        <tr
          v-show="completionRequirements.find(item => item.key === 'min_number_of_initiated_discussion_threads')"
          :class="discussionCommentSubmissionResults.satisfied_min_number_of_initiated_discussion_threads_requirement ? 'text-success' : 'text-danger'"
        >
          <th>Initiate Thread</th>
          <th>{{ discussionCommentSubmissionResults.min_number_of_initiated_discussion_threads }}</th>
          <th>{{ discussionCommentSubmissionResults.number_of_initiated_discussion_threads }}</th>
          <th>
            {{
              discussionCommentSubmissionResults.satisfied_min_number_of_initiated_discussion_threads_requirement ? 'Yes' : 'No'
            }}
          </th>
        </tr>
        <tr
          v-show="completionRequirements.find(item => item.key === 'min_number_of_replies')"
          :class="discussionCommentSubmissionResults.satisfied_min_number_of_replies_requirement ? 'text-success' : 'text-danger'"
        >
          <th>Reply to Thread</th>
          <th>
            {{
              discussionCommentSubmissionResults.min_number_of_replies
            }}
          </th>
          <th>{{ discussionCommentSubmissionResults.number_of_replies_that_satisfied_the_requirements }}</th>
          <th>
            {{
              discussionCommentSubmissionResults.satisfied_min_number_of_replies_requirement ? 'Yes' : 'No'
            }}
          </th>
        </tr>
        <tr
          v-show="completionRequirements.find(item => item.key === 'min_number_of_initiate_or_reply_in_threads')"
          :class="discussionCommentSubmissionResults.satisfied_min_number_of_initiate_or_reply_in_threads_requirement ? 'text-success' : 'text-danger'"
        >
          <th>Participate (Initiate/Reply)</th>
          <th>
            {{
              discussionCommentSubmissionResults.min_number_of_initiate_or_reply_in_threads
            }}
          </th>
          <th>
            {{
              discussionCommentSubmissionResults.number_of_initiate_or_reply_in_threads_that_satisfied_the_requirements
            }}
          </th>
          <th>
            {{
              discussionCommentSubmissionResults.satisfied_min_number_of_initiate_or_reply_in_threads_requirement ? 'Yes' : 'No'
            }}
          </th>
        </tr>
        <tr
          v-show="completionRequirements.find(item => item.key === 'min_number_of_attached_files')"
          :class="discussionCommentSubmissionResults.satisfied_min_number_of_attached_files_requirement ? 'text-success' : 'text-danger'"
        >
          <th>Attach Files</th>
          <th>{{ discussionCommentSubmissionResults.min_number_of_attached_files }}</th>
          <th>{{ discussionCommentSubmissionResults.number_of_attached_files }}</th>
          <th>
            {{ discussionCommentSubmissionResults.satisfied_min_number_of_attached_files_requirement ? 'Yes' : 'No' }}
          </th>
        </tr>
      </table>
      <template #modal-footer>
        <b-button size="sm"
                  variant="primary"
                  @click="$bvModal.hide('modal-discussion-comment-submission-accepted')"
        >
          OK
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-update-text-comment"
             :title="`Comment created by ${activeDiscussionComment.created_by_name} on ${activeDiscussionComment.created_at}`"
             size="lg"
             no-close-on-backdrop
    >
      <DiscussItSatisfiesRequirement v-if="+discussItSettingsForm.completion_criteria"
                                     :min-number-of-words="+minNumberOfWords"
                                     :comment-form-text="commentForm.text"
                                     :comment-type="'text'"
      />

      <div v-if="editTimestamps.length" class="mb-2">
        <span class="small text-muted mr-1">Timestamp:</span>
        <b-badge v-for="(timestamp, timestampIndex) in editTimestamps"
                 :key="`edit-timestamp-${timestamp.id}`"
                 variant="info"
                 class="mr-1 discuss-it-timestamp-chip"
        >
          {{ timestamp.referenced_created_by_name }} {{ formatSeconds(timestamp.seconds) }}
          <a href=""
             class="text-white ml-1"
             :aria-label="`Remove the ${formatSeconds(timestamp.seconds)} timestamp`"
             @click.prevent="editTimestamps.splice(timestampIndex, 1)"
          >&times;</a>
        </b-badge>
      </div>
      <ckeditor
        id="discuss_it_text"
        ref="discuss_it_text"
        v-model="commentForm.text"
        tabindex="0"
        required
        :config="discussItEditorConfig"
        :class="{ 'is-invalid': commentForm.errors.has('text')}"
        class="mb-2"
        @namespaceloaded="onCKEditorNamespaceLoaded"
        @ready="handleFixCKEditorWithPasteWarning"
        @keydown="commentForm.errors.clear('text')"
      />
      <div v-if="studentsCanAttachFiles || editAttachments.length" class="mb-2">
        <div class="small font-weight-bold mb-1">Attached files</div>
        <div v-for="(attachment, attachmentIndex) in editAttachments"
             :key="`edit-attachment-${attachment.id}`"
             class="small mb-1"
        >
          <b-icon-paperclip aria-hidden="true" />
          {{ attachment.original_filename }}
          <a href=""
             class="ml-1 text-danger"
             :aria-label="`Remove ${attachment.original_filename}`"
             @click.prevent="editAttachments.splice(attachmentIndex, 1)"
          >&times;</a>
        </div>
        <DiscussItFileUpload v-if="studentsCanAttachFiles"
                             v-model="newEditAttachments"
                             :files-still-needed="editAttachedFilesStillNeeded"
                             :assignment-id="+assignmentId"
                             :allowed-file-types="discussItSettingsForm.allowed_file_types || []"
                             :existing-count="editAttachments.length"
                             @uploading="attachmentUploading = $event"
        />
      </div>
      <template #modal-footer>
        <b-button size="sm"
                  @click="$bvModal.hide('modal-update-text-comment')"
        >
          Cancel
        </b-button>
        <b-button size="sm"
                  variant="primary"
                  :disabled="attachmentUploading"
                  @click="saveComment()"
        >
          Save
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-confirm-delete-comment"
             title="Confirm Delete Comment"
             size="lg"
             no-close-on-backdrop
    >
      <b-alert :show="alreadyScoredWarning.length > 0" variant="danger">
        {{ alreadyScoredWarning }}
      </b-alert>
      <p>Please confirm that would like to delete the comment {{ confirmDeleteCommentText }}:</p>
      <div v-show="activeDiscussionComment.text" v-html="activeDiscussionComment.text" />
      <div v-if="activeDiscussionComment.file">
        <iframe
          v-resize="{ log: false }"
          :src="`/discussion-comments/media-player/filename/${activeDiscussionComment.file}/is-phone/${+this.isPhone()}`"
          width="100%"
          frameborder="0"
          allowfullscreen
        />
      </div>
      <template #modal-footer>
        <b-button size="sm"
                  @click="$bvModal.hide('modal-confirm-delete-comment')"
        >
          Cancel
        </b-button>
        <b-button size="sm"
                  variant="danger"
                  @click="deleteComment()"
        >
          Delete
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-listen-or-view-comment"
             :title="`Comment by ${activeDiscussionComment.created_by_name} at ${activeDiscussionComment.created_at}`"
             size="lg"
             no-close-on-backdrop
             @shown="currentFile = ''"
             @hidden="onListenOrViewCommentHidden"
    >
      <iframe v-if="!reRecording"
              :key="`transcript-key-${listenOrViewCommentKey}`"
              v-resize="{ log: false }"
              :src="listenOrViewCommentSrc"
              width="100%"
              frameborder="0"
              allowfullscreen
      />
      <!-- shown every time: the moment a reply points to is wherever the player is now, which is
           usually a little past what the student wants to respond to -->
      <b-alert v-if="canTimestampActiveComment"
               show
               variant="info"
               class="p-2 mt-2 mb-0 small discuss-it-reply-at-hint"
      >
        Your reply will point to <strong>{{ formatSeconds(mediaCurrentTime) }}</strong> in
        {{ activeDiscussionComment.created_by_name }}'s comment. If the part you're responding to has already
        passed, use the <strong>Back 10s</strong> button under the player to go back to it, then click
        "{{ timestampButtonText }}".
      </b-alert>
      <DiscussItSatisfiesRequirement v-if="reRecording && Boolean(+discussItSettingsForm.completion_criteria)"
                                     ref="discussItSatisfiesRequirementReRecord"
                                     :key="`discussItSatisfiesRequirement-${discussItSatisfiesRequirementKey}`"
                                     :milliseconds-time-until-requirement-satisfied="millisecondsTimeUntilRequirementSatisfied"
                                     :human-readable-time-until-requirement-satisfied="humanReadableTimeUntilRequirementSatisfied"
                                     :comment-type="commentType"
                                     :show-satisfies-requirement-timer="showSatisfiesRequirementTimer"
                                     @setRequirementSatisfied="setRequirementSatisfied"
      />

      <div v-if="commentType === 'audio'">
        <DiscussItCommentAndSubmitWorkUpload v-if="reRecording"
                                             :key="'re-record-audio'"
                                             :comment-type="'audio'"
                                             :assignment-id="assignmentId"
                                             :question-id="questionId"
                                             @saveUploadedAudioVideoComment="saveUploadedAudioVideoComment"
        />
        <div v-if="isPhone()">
          <NativeAudioVideoRecorder v-if="reRecording"
                                    :key="`new-comment-${commentType}`"
                                    :recording-type="'audio'"
                                    :assignment-id="+assignmentId"
                                    @saveComment="saveComment"
                                    @startVideoRecording="startVideoRecording"
                                    @stopVideoRecording="stopVideoRecording"
                                    @updateDiscussionCommentVideo="updateDiscussionCommentVideo"
          />
        </div>
        <div v-else>
          <audio-recorder
            v-if="reRecording"
            id="discuss-it-recorder"
            ref="recorderReRecord"
            :upload-url="`/api/discussion-comments/assignment/${assignmentId}/question/${questionId}/audio`"
            :attempts="1"
            :time="3"
            class="m-auto"
            :show-download-button="false"
            :after-recording="afterRecording"
            :before-recording="beforeRecording"
            :successful-upload="successfulRecordingUpload"
            :failed-upload="failedRecordingUpload"
            :mic-failed="micFailed"
          />
        </div>
      </div>
      <div v-if="commentType === 'video'">
        <DiscussItCommentAndSubmitWorkUpload v-if="reRecording"
                                             :key="'re-record-video'"
                                             :comment-type="'video'"
                                             :assignment-id="assignmentId"
                                             :question-id="questionId"
                                             @saveUploadedAudioVideoComment="saveUploadedAudioVideoComment"
        />
        <NativeAudioVideoRecorder v-if="reRecording"
                                  key="update-video-comment"
                                  :recording-type="'video'"
                                  :assignment-id="+assignmentId"
                                  :active-discussion-comment="activeDiscussionComment"
                                  @saveComment="saveComment"
                                  @startVideoRecording="startVideoRecording"
                                  @stopVideoRecording="stopVideoRecording"
        />
      </div>
      <div v-if="user.role === 2 && !reRecording">
        <Transcript :active-transcript="activeDiscussionComment.transcript"
                    :active-media="activeDiscussionComment"
                    :model="'DiscussionComment'"
                    @hideMediaModal="hideMediaModal"
                    @updateTranscriptInMedia="updateTranscriptInMedia"
                    @removeCurrentTranscript="removeCurrentTranscript"
        />
      </div>
      <div v-if="!reRecording && showAction('editComment', activeDiscussionComment.created_by_user_id, activeDiscussionComment)"
           class="mt-3"
      >
        <div v-if="studentsCanAttachFiles || editAttachments.length" class="mb-2">
          <div class="small font-weight-bold mb-1">Attached files</div>
          <div v-for="(attachment, attachmentIndex) in editAttachments"
               :key="`edit-attachment-${attachment.id}`"
               class="small mb-1"
          >
            <b-icon-paperclip aria-hidden="true" />
            {{ attachment.original_filename }}
            <a href=""
               class="ml-1 text-danger"
               :aria-label="`Remove ${attachment.original_filename}`"
               @click.prevent="editAttachments.splice(attachmentIndex, 1)"
            >&times;</a>
          </div>
          <DiscussItFileUpload v-if="studentsCanAttachFiles"
                               v-model="newEditAttachments"
                               :files-still-needed="editAttachedFilesStillNeeded"
                               :assignment-id="+assignmentId"
                               :allowed-file-types="discussItSettingsForm.allowed_file_types || []"
                               :existing-count="editAttachments.length"
                               @uploading="attachmentUploading = $event"
          />
          <b-button v-if="attachmentsChanged()"
                    size="sm"
                    variant="primary"
                    class="mt-2"
                    :disabled="attachmentUploading"
                    @click="saveListenOrViewAttachments"
          >
            Save attached files
          </b-button>
        </div>
      </div>
      <template #modal-footer>
        <span v-show="commentType === 'video' || !reRecording || (commentType === 'audio' && !stoppedAudioRecording)">
          <b-button v-if="showAction('editComment', activeDiscussionComment.created_by_user_id, activeDiscussionComment)" variant="danger"
                    size="sm"
                    @click="reRecording=true"
          >
            Re-record
          </b-button>
          <span v-if="activeDiscussionComment.transcript">
            <a v-show="false" id="download-transcript"
               :href="`/api/discussion-comments/${activeDiscussionComment.id}/download-transcript`"
            >Download transcript</a>
            <b-button size="sm" variant="info" @click="downloadTranscript"> Download Transcript</b-button>
          </span>
          <b-button v-if="canTimestampActiveComment"
                    size="sm"
                    variant="success"
                    @click="timestampActiveComment"
          >
            {{ timestampButtonText }}
          </b-button>
          <b-button size="sm" variant="primary"
                    @click="$bvModal.hide('modal-listen-or-view-comment')"
          >
            OK
          </b-button>
        </span>
        <span v-show="reRecording && commentType === 'audio' && stoppedAudioRecording">
          <span class="mr-2">
            <b-button
              variant="primary"
              size="sm"
              @click="saveAudio"
            >
              Save
            </b-button>
          </span>
          <b-button
            size="sm"
            variant="outline-danger"
            @click="reRecordAudio"
          >
            Delete and re-record
          </b-button>
        </span>
      </template>
    </b-modal>
    <b-modal id="modal-discuss-it-settings"
             title="Settings"
             size="lg"
             no-close-on-backdrop
             @hidden="getDiscussItSettings"
             @shown="initDiscussItSettings"
    >
      <b-container>
        <b-card v-if="linkedDiscussItSettings.length" class="mb-3">
          <template #header>
            <h2 class="h7">
              Copy Settings
              <QuestionCircleTooltip id="copy-settings-tooltip" />
              <b-tooltip target="copy-settings-tooltip" triggers="hover focus" delay="500">
                Fills in the form with this question's settings from the chosen assignment. Nothing is saved until
                you click Save. The new-thread and reply options aren't copied, so each assignment can open or close
                commenting on its own.
              </b-tooltip>
            </h2>
          </template>
          <b-card-text>
            <p class="small">
              Start from this question's settings in another linked assignment.
            </p>
            <div class="d-inline-flex">
              <b-form-select v-model="copyFromAssignmentId"
                             :options="copyFromOptions"
                             size="sm"
                             style="width:250px"
                             class="mr-2"
              />
              <b-button size="sm"
                        variant="outline-primary"
                        :disabled="!copyFromAssignmentId"
                        @click="copyDiscussItSettingsFrom"
              >
                Copy
              </b-button>
            </div>
          </b-card-text>
        </b-card>
        <b-card header="default" header-html="<h2 class='h7'>General</h2>" class="mb-3">
          <b-card-text>
            <b-form-group
              label-cols-sm="5"
              label-cols-lg="4"
              label-for="number_of_groups"
              label-size="sm"
              label-align="left"
            >
              <template #label>
                Number of Groups
                <QuestionCircleTooltip :id="'number-of-groups-tooltip'" />
                <b-tooltip target="number-of-groups-tooltip" triggers="hover focus" delay="500">
                  If you choose more than 1 group, ADAPT will randomly assign students to the different groups allowing
                  for more manageable discussions in larger classes.
                </b-tooltip>
              </template>
              <div class="flex d-inline-flex">
                <b-form-input
                  v-model="discussItSettingsForm.number_of_groups"
                  style="width:50px"
                  size="sm"
                  :disabled="Boolean(canvasGroupSet)"
                  :class="{ 'is-invalid': discussItSettingsForm.errors.has('number_of_groups') }"
                  @keydown="discussItSettingsForm.errors.clear('number_of_groups')"
                />
                <ErrorMessage
                  :message="discussItSettingsForm.errors.get('number_of_groups')"
                />
              </div>
            </b-form-group>
            <CanvasGroupSetPicker
              v-if="user && user.role === 2 && canvasGroupSetsAvailable"
              :key="`canvas-group-set-picker-${assignmentId}-${questionId}`"
              :assignment-id="+assignmentId"
              :question-id="+questionId"
              :group-set="canvasGroupSet"
              :discussion-comments-exist="Boolean(discussionCommentsExist)"
              @bound="canvasGroupSetBound"
              @unbound="canvasGroupSet = null"
            />
            <b-form-group
              label-cols-sm="5"
              label-cols-lg="4"
              label-size="sm"
              label-align="left"
            >
              <template #label>
                Language
                <QuestionCircleTooltip :id="'language-tooltip'" />
                <b-tooltip target="language-tooltip" triggers="hover focus" delay="500">
                  We use AI to create audio/video transcriptions. To obtain the best quality transcription, please
                  specify
                  the language of the audio/video comments. If the comments may contain multiple languages, then
                  please
                  choose the 'Multiple' option. Note that in this case transcription results may not be as expected.
                </b-tooltip>
              </template>
              <b-form-select v-model="discussItSettingsForm.language"
                             :options="languageOptions"
                             size="sm"
                             :class="{ 'is-invalid': discussItSettingsForm.errors.has('language') }"
                             style="width:200px"
                             @change="discussItSettingsForm.errors.clear('language')"
              />
              <has-error :form="discussItSettingsForm" field="language'" />
            </b-form-group>
            <b-form-radio-group v-model="discussItSettingsForm.auto_grade"
                                class="mb-2"
            >
              <label class="col-sm-5 col-lg-4 col-form-label col-form-label-sm pl-0">Auto-grade
                <QuestionCircleTooltip :id="'autograde-tooltip'" />
                <b-tooltip target="autograde-tooltip" triggers="hover focus" delay="500">
                  If you choose "yes", once a student completes the criteria above, they will get full credit for the
                  question.
                </b-tooltip>
              </label>
              <b-form-radio name="auto-grade-discuss-it" value="1">
                Yes
              </b-form-radio>
              <b-form-radio name="auto-grade-discuss-it" value="0">
                No
              </b-form-radio>
            </b-form-radio-group>
            <b-form-radio-group v-model="discussItSettingsForm.completion_criteria"
                                class="mb-2"
            >
              <label class="col-sm-5 col-lg-4 col-form-label col-form-label-sm pl-0">Completion Criteria
                <QuestionCircleTooltip :id="'show-completion-criteria-tooltip'" />
                <b-tooltip target="show-completion-criteria-tooltip" triggers="hover focus" delay="500">
                  Please choose "yes" if you would like to show your students the completion criteria (minimum number of
                  words
                  or minimum length of audio).
                </b-tooltip>
              </label>
              <b-form-radio name="show-completion-criteria" value="1">
                Yes
              </b-form-radio>
              <b-form-radio name="show-completion-criteria" value="0">
                No
              </b-form-radio>
            </b-form-radio-group>
          </b-card-text>
          <div v-if="!+discussItSettingsForm.completion_criteria"
               class="pb-1 flex d-inline-flex col-form-label col-form-label-sm"
          >
            <label for="response-modes" class="mr-2">Students may respond using:
              <QuestionCircleTooltip
                id="response-modes-tooltip"
              />
              <b-tooltip target="response-modes-tooltip"
                         delay="250"
                         triggers="hover focus"
              >Choose the type of comments that students are allowed to make.
              </b-tooltip>
            </label>
            <b-form-checkbox-group
              id="response-modes"
              v-model="discussItSettingsForm.response_modes"
              :options="responseModeOptions"
              class="mb-3"
              value-field="item"
              text-field="name"
              @change="discussItSettingsForm.errors.clear('response_modes')"
            />
            <ErrorMessage :message="discussItSettingsForm.errors.get('response_modes')" />
          </div>
        </b-card>
        <b-card class="mb-3">
          <template #header>
            <h2 class="h7">
              Linking This Question
              <QuestionCircleTooltip id="linking-this-question-tooltip" />
              <b-tooltip target="linking-this-question-tooltip" triggers="hover focus" delay="500">
                Linking shares this question's discussion with the same question in other assignments. Only this
                question is linked, not the whole assignment. Each assignment keeps its own settings and dates, and
                only comments made in an assignment count toward it.
              </b-tooltip>
            </h2>
          </template>
          <b-card-text>
            <div v-if="discussItLinks.is_beta_assignment">
              <b-alert show variant="info" class="small">
                This is a Beta assignment, so linking for this question is managed by the Alpha course.
              </b-alert>
              <p v-if="discussItLinks.is_linked" class="small">
                This question is linked with the same question in:
                {{ discussItLinks.linked_assignments.map(item => item.name).join(', ') }}
              </p>
            </div>
            <div v-else>
              <div v-if="discussItLinks.is_linked" class="mb-2">
                <p class="small mb-1">
                  This question is linked with the same question in:
                  <strong>{{ discussItLinks.linked_assignments.map(item => item.name).join(', ') }}</strong>
                </p>
                <b-button size="sm"
                          variant="outline-danger"
                          :disabled="!discussItLinks.can_unlink"
                          @click="unlinkDiscussItQuestion"
                >
                  Unlink This Question
                </b-button>
                <span v-if="!discussItLinks.can_unlink" class="small text-muted ml-2">
                  {{ discussItLinks.unlink_blocked_reason || 'Students have already commented on this question in this assignment, so it can no longer be unlinked.' }}
                </span>
              </div>
              <div v-if="!discussItLinks.is_linked && discussItLinks.chain_exists" class="mb-2">
                <p class="small mb-1">
                  This question is already linked in other assignments:
                  <strong>{{ discussItLinks.linked_assignments.map(item => item.name).join(', ') }}</strong>
                </p>
                <b-button size="sm" variant="outline-primary" @click="linkDiscussItQuestion">
                  Link This Question With Them
                </b-button>
              </div>
              <div v-if="discussItLinks.unlinked_assignments.length">
                <b-form-group
                  :label="discussItLinks.is_linked || discussItLinks.chain_exists ? 'Also link this question with the same question in:' : 'Link this question with the same question in:'"
                  label-size="sm"
                  class="mb-1"
                >
                  <b-form-checkbox-group
                    v-model="assignmentIdsToLink"
                    :options="discussItLinks.unlinked_assignments"
                    value-field="id"
                    text-field="name"
                    stacked
                    size="sm"
                  />
                </b-form-group>
                <b-button size="sm"
                          variant="outline-primary"
                          :disabled="!assignmentIdsToLink.length"
                          @click="linkDiscussItQuestion"
                >
                  Link Question
                </b-button>
              </div>
              <p v-if="!discussItLinks.is_linked && !discussItLinks.chain_exists && !discussItLinks.unlinked_assignments.length"
                 class="small text-muted mb-0"
              >
                This question is not in any other assignment in this course.
              </p>
            </div>
          </b-card-text>
        </b-card>
        <b-card header="default" header-html="<h2 class='h7'>Student Actions</h2>">
          <b-card-text>
            <b-form-group
              label-cols-sm="5"
              label-cols-lg="4"
              label-for="students_can_edit_comments"
              label="Students can edit comments"
              label-size="sm"
              label-align="left"
            >
              <template #label>
                Students can edit comments
                <QuestionCircleTooltip id="edit-comments-tooltip" />
                <b-tooltip target="edit-comments-tooltip"
                           delay="250"
                           triggers="hover focus"
                >
                  With this option enabled, students can edit their comments if the assignment is open. Instructors can
                  edit
                  comments
                  at any time.
                </b-tooltip>
              </template>
              <b-form-radio-group
                id="students_can_edit_comments"
                v-model="discussItSettingsForm.students_can_edit_comments"
                class="pt-1"
                @change="discussItSettingsForm.errors.clear('students_can_edit_comments')"
              >
                <b-form-radio name="students_can_edit_comments" value="1">
                  Yes
                </b-form-radio>
                <b-form-radio name="students_can_edit_comments" value="0">
                  No
                </b-form-radio>
              </b-form-radio-group>
              <ErrorMessage :message="discussItSettingsForm.errors.get('students_can_edit_comments')" />
            </b-form-group>
            <b-form-group
              label-cols-sm="5"
              label-cols-lg="4"
              label-for="students_can_delete_comments"
              label-size="sm"
              label-align="left"
            >
              <template #label>
                Students can delete comments
                <QuestionCircleTooltip id="delete-comments-tooltip" />
                <b-tooltip target="delete-comments-tooltip"
                           delay="250"
                           triggers="hover focus"
                >
                  With this option enabled, students can delete their comments if the assignment is open. Instructors
                  can
                  delete comments
                  at any time.
                </b-tooltip>
              </template>
              <b-form-radio-group
                id="students_can_delete_comments"
                v-model="discussItSettingsForm.students_can_delete_comments"
                class="pt-1"
                @change="discussItSettingsForm.errors.clear('students_can_delete_comments')"
              >
                <b-form-radio name="students_can_delete_comments" value="1">
                  Yes
                </b-form-radio>
                <b-form-radio name="students_can_delete_comments" value="0">
                  No
                </b-form-radio>
              </b-form-radio-group>
              <ErrorMessage :message="discussItSettingsForm.errors.get('students_can_delete_comments')" />
              <has-error :form="discussItSettingsForm" field="students_can_delete_comments" />
            </b-form-group>
            <b-form-group
              label-cols-sm="5"
              label-cols-lg="4"
              label-for="students_can_start_threads"
              label-size="sm"
              label-align="left"
            >
              <template #label>
                Students can start new threads<QuestionCircleTooltip id="start-threads-tooltip" class="ml-1"/>
                <b-tooltip target="start-threads-tooltip"
                           delay="250"
                           triggers="hover focus"
                >
                  Applies to this assignment only. Turning this off is useful when the question is linked in other
                  assignments and students should now be commenting in a different one. If the completion criteria
                  require initiating threads, you'll be asked to confirm.
                </b-tooltip>
              </template>
              <b-form-radio-group
                id="students_can_start_threads"
                v-model="discussItSettingsForm.students_can_start_threads"
                class="pt-1"
                @change="clearStudentActionErrors"
              >
                <b-form-radio name="students_can_start_threads" value="1">
                  Yes
                </b-form-radio>
                <b-form-radio name="students_can_start_threads" value="0">
                  No
                </b-form-radio>
              </b-form-radio-group>
              <ErrorMessage :message="discussItSettingsForm.errors.get('students_can_start_threads')" />
            </b-form-group>
            <b-form-group
              label-cols-sm="5"
              label-cols-lg="4"
              label-for="students_can_reply_to_threads"
              label-size="sm"
              label-align="left"
            >
              <template #label>
                Students can reply to threads
                <QuestionCircleTooltip id="reply-to-threads-tooltip" />
                <b-tooltip target="reply-to-threads-tooltip"
                           delay="250"
                           triggers="hover focus"
                >
                  Applies to this assignment only. If the completion criteria require replies, you'll be asked to
                  confirm.
                </b-tooltip>
              </template>
              <b-form-radio-group
                id="students_can_reply_to_threads"
                v-model="discussItSettingsForm.students_can_reply_to_threads"
                class="pt-1"
                @change="clearStudentActionErrors"
              >
                <b-form-radio name="students_can_reply_to_threads" value="1">
                  Yes
                </b-form-radio>
                <b-form-radio name="students_can_reply_to_threads" value="0">
                  No
                </b-form-radio>
              </b-form-radio-group>
              <ErrorMessage :message="discussItSettingsForm.errors.get('students_can_reply_to_threads')" />
            </b-form-group>
            <b-form-group
              label-cols-sm="5"
              label-cols-lg="4"
              label-for="students_must_post_before_viewing"
              label-size="sm"
              label-align="left"
            >
              <template #label>
                Students must post before seeing classmates' comments
                <QuestionCircleTooltip id="must-post-before-viewing-tooltip" />
                <b-tooltip target="must-post-before-viewing-tooltip"
                           delay="250"
                           triggers="hover focus"
                >
                  Students won't see other students' threads or comments until they've started a thread that meets
                  the completion criteria, so they can't copy what others wrote. Your comments are always visible.
                  Requires the completion criteria to include starting at least 1 thread.
                </b-tooltip>
              </template>
              <b-form-radio-group
                id="students_must_post_before_viewing"
                v-model="discussItSettingsForm.students_must_post_before_viewing"
                class="pt-1"
                @change="discussItSettingsForm.errors.clear('students_must_post_before_viewing')"
              >
                <b-form-radio name="students_must_post_before_viewing" value="1">
                  Yes
                </b-form-radio>
                <b-form-radio name="students_must_post_before_viewing" value="0">
                  No
                </b-form-radio>
              </b-form-radio-group>
              <!-- shown as soon as it's turned on, so the instructor doesn't first find out when saving -->
              <b-alert v-if="mustPostBeforeViewingMissing.length"
                       show
                       variant="warning"
                       class="mt-2 mb-0 p-2 small"
              >
                For this to work, also:
                <ul class="mb-0 pl-3">
                  <li v-for="missing in mustPostBeforeViewingMissing" :key="missing">
                    {{ missing }}
                  </li>
                </ul>
              </b-alert>
              <ErrorMessage v-else :message="discussItSettingsForm.errors.get('students_must_post_before_viewing')" />
            </b-form-group>
            <b-form-group
              label-cols-sm="5"
              label-cols-lg="4"
              label-for="students_can_attach_files"
              label-size="sm"
              label-align="left"
            >
              <template #label>
                Students can attach files to comments
                <QuestionCircleTooltip id="attach-files-tooltip" />
                <b-tooltip target="attach-files-tooltip" delay="250" triggers="hover focus">
                  Students can add up to 5 files (25 MB each) to any text, audio or video comment.
                </b-tooltip>
              </template>
              <b-form-radio-group
                id="students_can_attach_files"
                v-model="discussItSettingsForm.students_can_attach_files"
                class="pt-1"
                @change="discussItSettingsForm.errors.clear('students_can_attach_files');discussItSettingsForm.errors.clear('min_number_of_attached_files')"
              >
                <b-form-radio name="students_can_attach_files" value="1">
                  Yes
                </b-form-radio>
                <b-form-radio name="students_can_attach_files" value="0">
                  No
                </b-form-radio>
              </b-form-radio-group>
              <div v-if="studentsCanAttachFiles" class="mt-1">
                <b-form-checkbox-group v-model="discussItSettingsForm.allowed_file_types"
                                       :options="fileTypeOptions"
                                       aria-label="File types students may attach"
                                       size="sm"
                                       @change="discussItSettingsForm.errors.clear('allowed_file_types')"
                />
                <ErrorMessage :message="discussItSettingsForm.errors.get('allowed_file_types')" />
              </div>
            </b-form-group>
          </b-card-text>
        </b-card>
        <div v-if="+discussItSettingsForm.completion_criteria" class="pt-3">
          <b-card header="default" header-html="<h2 class='h7'>Completion Criteria</h2>">
            <b-card-text>
              <b-alert :show="discussionCommentsExist" variant="info">
                Students have already submitted discussion comments which may cause a mismatch in student scores if you
                change the settings below.
                Any scoring issues that may arise can be fixed
                using the Open Grader.
              </b-alert>
              <div class="d-flex flex-wrap align-items-center discuss-it-criteria-sentence">
                <span class="col-form-label col-form-label-sm pr-2">Initiate</span>
                <div class="flex d-inline-flex">
                  <b-form-input
                    v-model="discussItSettingsForm.min_number_of_initiated_discussion_threads"
                    aria-label="Number of discussion threads to initiate"
                    style="width:50px"
                    size="sm"
                    :class="{ 'is-invalid': discussItSettingsForm.errors.has('min_number_of_initiated_discussion_threads') }"
                    @keydown="discussItSettingsForm.errors.clear('min_number_of_initiated_discussion_threads')"
                  />
                  <div class="col-form-label col-form-label-sm text-right pl-2">
                    {{
                      +discussItSettingsForm.min_number_of_initiated_discussion_threads === 1
                        ? 'discussion thread with new comment(s)' : 'discussion threads with new comment(s)'
                    }}
                    <QuestionCircleTooltip :id="'discussion-thread-tooltip'" />
                    <b-tooltip target="discussion-thread-tooltip" triggers="hover focus" delay="500">
                      A discussion thread can be initiated by either you or any student. If you enter a 0, this will not
                      be considered in the
                      completion criteria.<br><br>Note that by initiating a thread, a student will also be submitting a
                      comment on that thread.
                    </b-tooltip>
                  </div>
                </div>
              </div>
              <div>
                <ErrorMessage
                  :message="discussItSettingsForm.errors.get('min_number_of_initiated_discussion_threads')"
                />
              </div>
              <div class="d-flex flex-wrap align-items-center discuss-it-criteria-sentence">
                <span class="col-form-label col-form-label-sm pr-2">Submit</span>
                <div class="flex d-inline-flex">
                  <b-form-input
                    v-model="discussItSettingsForm.min_number_of_replies"
                    aria-label="Number of replies to submit"
                    style="width:50px"
                    size="sm"
                    :class="{ 'is-invalid': discussItSettingsForm.errors.has('min_number_of_replies') }"
                    @keydown="discussItSettingsForm.errors.clear('min_number_of_replies')"
                  />
                  <div class="col-form-label col-form-label-sm text-right pl-2">
                    {{
                      +discussItSettingsForm.min_number_of_replies === 1
                        ? 'reply to comments in existing threads' : 'replies to comments in existing threads'
                    }}
                    <QuestionCircleTooltip :id="'min-number-of-min-replies-tooltip'" />
                    <b-tooltip target="min-number-of-min-replies-tooltip" triggers="hover focus" delay="500">
                      If you enter a 0, this will not be considered in the
                      completion criteria.
                    </b-tooltip>
                  </div>
                </div>
              </div>
              <div>
                <ErrorMessage
                  :message="discussItSettingsForm.errors.get('min_number_of_replies')"
                />
              </div>
              <div class="d-flex flex-wrap align-items-center discuss-it-criteria-sentence">
                <span class="col-form-label col-form-label-sm pr-2">Participate (initiate or reply) in</span>
                <div class="flex d-inline-flex">
                  <b-form-input
                    v-model="discussItSettingsForm.min_number_of_initiate_or_reply_in_threads"
                    aria-label="Number of threads to participate in"
                    style="width:50px"
                    size="sm"
                    :class="{ 'is-invalid': discussItSettingsForm.errors.has('min_number_of_initiate_or_reply_in_threads') }"
                    @keydown="discussItSettingsForm.errors.clear('min_number_of_initiate_or_reply_in_threads')"
                  />
                  <div class="col-form-label col-form-label-sm text-right pl-2">
                    {{
                      +discussItSettingsForm.min_number_of_initiate_or_reply_in_threads === 1
                        ? 'thread' : 'different threads'
                    }}
                    <QuestionCircleTooltip :id="'initiate-or-reply-tooltip'" />
                    <b-tooltip target="initiate-or-reply-tooltip" triggers="hover focus" delay="500">
                      If you enter a 0, this will not be considered in the
                      completion criteria.
                    </b-tooltip>
                  </div>
                </div>
              </div>
              <div>
                <ErrorMessage
                  :message="discussItSettingsForm.errors.get('min_number_of_initiate_or_reply_in_threads')"
                />
              </div>
              <div v-if="studentsCanAttachFiles" class="d-flex flex-wrap align-items-center discuss-it-criteria-sentence">
                <span class="col-form-label col-form-label-sm pr-2">Attach</span>
                <div class="flex d-inline-flex">
                  <b-form-input
                    v-model="discussItSettingsForm.min_number_of_attached_files"
                    aria-label="Number of files to attach"
                    style="width:50px"
                    size="sm"
                    :class="{ 'is-invalid': discussItSettingsForm.errors.has('min_number_of_attached_files') }"
                    @keydown="discussItSettingsForm.errors.clear('min_number_of_attached_files')"
                  />
                  <div class="col-form-label col-form-label-sm pl-2">
                    {{ +discussItSettingsForm.min_number_of_attached_files === 1 ? 'file' : 'files' }} to their comments
                    <QuestionCircleTooltip id="min-number-of-attached-files-tooltip" />
                    <b-tooltip target="min-number-of-attached-files-tooltip" triggers="hover focus" delay="500">
                      Counts every file attached to the student's comments (threads and replies) in this assignment.
                      If you enter a 0, this will not be considered in the completion criteria.
                    </b-tooltip>
                  </div>
                </div>
              </div>
              <div>
                <ErrorMessage :message="discussItSettingsForm.errors.get('min_number_of_attached_files')" />
              </div>
              <div v-if="showSubmitAtLeastXComments" class="d-flex flex-wrap align-items-center discuss-it-criteria-sentence">
                <span class="col-form-label col-form-label-sm pr-2">Submit at least</span>
                <div class="flex d-inline-flex">
                  <div class="flex d-inline-flex">
                    <b-form-input
                      v-model="discussItSettingsForm.min_number_of_comments"
                      aria-label="Number of comments to submit"
                      style="width:50px"
                      size="sm"
                      :class="{ 'is-invalid': discussItSettingsForm.errors.has('min_number_of_comments') }"
                      @keydown="discussItSettingsForm.errors.clear('min_number_of_comments')"
                    />
                    <div class="col-form-label col-form-label-sm text-right pl-2">
                      {{ +discussItSettingsForm.min_number_of_comments === 1 ? 'comment' : 'comments' }}
                    </div>
                  </div>
                </div>
                <QuestionCircleTooltip :id="'submit-comments-tooltip'" class="ml-1" />
                <b-tooltip target="submit-comments-tooltip" triggers="hover focus" delay="500">
                  You or any of your students can submit comments. Each comment can be text or audio/video. Comments
                  are
                  then grouped
                  within discussion threads.
                  <br><br>If you enter a 0, this will not
                  be considered in the
                  completion criteria.
                </b-tooltip>
              </div>
              <ErrorMessage :message="discussItSettingsForm.errors.get('min_number_of_comments')" />
              <div class="pb-1 flex d-inline-flex col-form-label col-form-label-sm">
                <label for="response-modes" class="mr-2">Students may respond using:
                  <QuestionCircleTooltip
                    id="response-modes-tooltip"
                  />
                  <b-tooltip target="response-modes-tooltip"
                             delay="250"
                             triggers="hover focus"
                  >Choose the type of comments that students are allowed to make.
                  </b-tooltip>
                </label>
                <b-form-checkbox-group
                  id="response-modes"
                  v-model="discussItSettingsForm.response_modes"
                  :options="responseModeOptions"
                  class="mb-3"
                  value-field="item"
                  text-field="name"
                  @change="discussItSettingsForm.errors.clear('response_modes')"
                />
                <ErrorMessage :message="discussItSettingsForm.errors.get('response_modes')" />
              </div>
              <!-- one row per response type: what a comment of that type needs in order to count -->
              <div v-if="discussItSettingsForm.response_modes && discussItSettingsForm.response_modes.length"
                   class="border rounded p-3"
              >
                <div class="col-form-label col-form-label-sm pt-0 pb-2 font-weight-bold">
                  A comment counts toward completion if it's:
                </div>
                <div v-show="discussItSettingsForm.response_modes.includes('text')" class="discuss-it-criteria-row">
                  <span class="discuss-it-criteria-label">Text</span>
                  <div>
                    <div class="d-flex align-items-center">
                      <span class="mr-2">at least</span>
                      <b-input-group :append="+discussItSettingsForm.min_number_of_words === 1 ? 'word' : 'words'"
                                     size="sm"
                                     style="width:130px"
                      >
                        <b-form-input v-model="discussItSettingsForm.min_number_of_words"
                                      aria-label="Minimum number of words for a text comment"
                                      :class="{ 'is-invalid': discussItSettingsForm.errors.has('min_number_of_words') }"
                                      @keydown="discussItSettingsForm.errors.clear('min_number_of_words')"
                        />
                      </b-input-group>
                    </div>
                    <ErrorMessage :message="discussItSettingsForm.errors.get('min_number_of_words')" />
                  </div>
                </div>
                <div v-show="getAudioVideoLabel()" class="discuss-it-criteria-row">
                  <span class="discuss-it-criteria-label">{{ getAudioVideoLabel() }}</span>
                  <div>
                    <div class="d-flex align-items-center">
                      <span class="mr-2">at least</span>
                      <b-form-input id="audio_video_length"
                                    v-model="discussItSettingsForm.min_length_of_audio_video"
                                    aria-label="Minimum length of an audio or video comment"
                                    size="sm"
                                    placeholder="Ex. 1 minute"
                                    style="width:160px"
                                    :class="{ 'is-invalid': discussItSettingsForm.errors.has('min_length_of_audio_video') }"
                                    @keydown="discussItSettingsForm.errors.clear('min_length_of_audio_video')"
                      />
                      <span class="ml-2">long</span>
                    </div>
                    <ErrorMessage :message="discussItSettingsForm.errors.get('min_length_of_audio_video')" />
                  </div>
                </div>
              </div>
            </b-card-text>
          </b-card>
        </div>
        <b-card v-if="linkedDiscussItSettings.length" class="mt-3 mb-3">
          <template #header>
            <h2 class="h7">
              Apply to Linked Assignments
              <QuestionCircleTooltip id="apply-to-linked-tooltip" />
              <b-tooltip target="apply-to-linked-tooltip" triggers="hover focus" delay="500">
                Also saves these settings in each checked assignment, all or none. Assignments where students have
                commented can't be changed here. The new-thread and reply options aren't changed, so each assignment
                can open or close commenting on its own.
              </b-tooltip>
            </h2>
          </template>
          <b-card-text>
            <p class="small">
              Also save these settings for this question in:
            </p>
            <b-form-checkbox-group v-model="discussItSettingsForm.apply_to_assignment_ids"
                                   stacked
                                   size="sm"
            >
              <b-form-checkbox v-for="linkedAssignment in linkedDiscussItSettings"
                               :key="`apply-to-${linkedAssignment.id}`"
                               :value="linkedAssignment.id"
                               :disabled="linkedAssignment.has_real_student_comments"
              >
                {{ linkedAssignment.name }}
                <span v-if="linkedAssignment.has_real_student_comments" class="text-muted">
                  (Students have already commented. Change this assignment's settings directly.)
                </span>
              </b-form-checkbox>
            </b-form-checkbox-group>
          </b-card-text>
        </b-card>
      </b-container>
      <template #modal-footer="{ ok }">
        <b-button size="sm"
                  @click="$bvModal.hide(`modal-discuss-it-settings`)"
        >
          Cancel
        </b-button>
        <b-button size="sm" variant="primary"
                  @click="saveDiscussItSettings"
        >
          Save
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-discuss-it-file-comment"
             :title="activeFileComment.original_filename || 'File'"
             size="xl"
             @hidden="activeFileComment = {}"
    >
      <VuePdfEmbed v-if="activeFileComment.file_kind === 'pdf' && activeFileComment.file_url"
                   annotation-layer
                   text-layer
                   :source="activeFileComment.file_url"
      />
      <img v-if="activeFileComment.file_kind === 'image' && activeFileComment.file_url"
           :src="activeFileComment.file_url"
           :alt="activeFileComment.original_filename"
           class="d-block mx-auto"
           style="max-width: 100%"
      >
      <template #modal-footer>
        <a v-if="activeFileComment.download_url"
           :href="activeFileComment.download_url"
           class="btn btn-sm btn-outline-primary mr-auto"
        ><b-icon-download aria-hidden="true" /> Download</a>
        <b-button size="sm" variant="primary" @click="$bvModal.hide('modal-discuss-it-file-comment')">
          OK
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-confirm-paste-into-ckeditor"
             title="Pasted Content"
             no-close-on-esc
             no-close-on-backdrop
             hide-header-close
    >
      <p>
        You have just pasted content into the text discussion comment. We will tag your submission
        so that your instructor is aware of this.
      </p>
      <p>Alternatively, you may start the process again and type in your response directly.</p>
      <template #modal-footer>
        <span class="mr-2">
          <b-button
            variant="primary"
            size="sm"
            @click="keepPastedContent"
          >
            Keep Pasted Content
          </b-button>
        </span>
        <b-button
          size="sm"
          variant="outline-danger"
          @click="startAgain"
        >
          Start Again
        </b-button>
      </template>
    </b-modal>

    <b-container>
      <div v-if="loaded
        && !previewingQuestion && user.role === 2
        && discussItSettingsForm.response_modes
        && discussItSettingsForm.response_modes.length === 0"
      >
        <b-alert variant="warning" show>
          Currently your students cannot respond to this question because you have not chosen any response mode in
          your Discuss-it settings. Please choose whether your students can respond using text, audio, or video.
        </b-alert>
      </div>

      <div v-if="!previewingQuestion && user.role === 2 && discussItLinks.is_linked" class="small text-muted mb-2">
        <b-icon-link45deg aria-hidden="true" />
        This question is linked with the same question in
        <span v-for="(linkedAssignment, linkedAssignmentIndex) in discussItLinks.linked_assignments"
              :key="`linked-assignment-${linkedAssignment.id}`"
        ><a :href="`/assignments/${linkedAssignment.id}/questions/view/${questionId}`">{{ linkedAssignment.name }}</a><span
          v-if="linkedAssignmentIndex < discussItLinks.linked_assignments.length - 1"
        >, </span></span>
      </div>
      <div v-html="qtiJson.prompt" />
      <hr>
      <b-row>
        <b-col :cols="previewingQuestion ? 12 : 8" class="border border-dark" :class="previewingQuestion ? '' : 'mr-2'">
          <div class="mt-2">
            <b-pagination
              v-show="questionMediaUploads.length >1"
              id="discuss-it-pagination"
              v-model="currentMediaUploadOrder"
              :total-rows="questionMediaUploads.length"
              :per-page="1"
              pills
              align="center"
              first-number
              last-number
              limit="17"
              @change="updateDiscussions($event)"
            />
            <hr v-show="questionMediaUploads.length >1">
          </div>
          <div v-if="currentDiscussionMedia && /\.(mp3|mp4)$/.test(currentDiscussionMedia.s3_key)">
            <iframe
              :key="`discussion-media`"
              v-resize="{ log: false }"
              aria-label="Discussion Media"
              width="100%"
              allowtransparency="true"
              :src="`/question-media-player/${currentDiscussionMedia.s3_key}${previewingQuestion ? '' : '?skip_controls=1'}`"
              frameborder="0"
              allowfullscreen
              class="mb-2"
            />
          </div>
          <div v-if="currentDiscussionMedia && /\.(pdf)$/.test(currentDiscussionMedia.s3_key)">
            <VuePdfEmbed annotation-layer text-layer :source="currentDiscussionMedia.temporary_url" />
          </div>
          <div v-if="currentDiscussionMedia && currentDiscussionMedia.text"
               :class="!previewingQuestion ? 'ml-2 mr-2' : ''"
               v-html="currentDiscussionMedia.text"
          />
        </b-col>
        <b-col v-if="!previewingQuestion" class="border p-2 border-dark discuss-it-sticky-col" style="font-size:small">
          <b-alert v-if="user.role === 3 && isLinked" show variant="info" class="p-2 mb-2">
            This discussion is shared with other assignments in your course. Comments from those assignments appear
            here, but only the comments you make in this assignment count toward it.
          </b-alert>
          <div class="mb-2">
            <b-card v-if="+discussItSettingsForm.completion_criteria" header="default"
                    header-html="<h2 class='h7'>Submission Information</h2>"
            >
              <p>
                To count towards completion credit: {{
                  completionRequirementsToolTipText
                }}
              </p>
              <ul style="list-style: none;padding:0">
                <li
                  v-for="(completionRequirement,completionRequirementIndex) in completionRequirements.filter(item =>item.show)"
                  :key="`completion-requirement-${completionRequirementIndex}`"
                >
                  <CompletedIcon :completed="completionRequirement.requirement_satisfied" />
                  <span :class="completionRequirement.requirement_satisfied ? 'text-success' : 'text-danger'">
                    {{ completionRequirement.text }} <span
                    v-if="completionRequirement.key === 'min_number_of_initiated_discussion_threads'"
                  >   <QuestionCircleTooltip
                    id="min-number-of-initiated-discussion-threads-tooltip"
                  />
                      <b-tooltip target="min-number-of-initiated-discussion-threads-tooltip"
                                 delay="250"
                                 triggers="hover focus"
                      >

                        {{ numberOfInitiatedDiscussionThreadsMessage }}
                      </b-tooltip></span>
                    <span v-if="completionRequirement.key === 'min_number_of_replies'">   <QuestionCircleTooltip
                      id="min-number-of-replies-tooltip"
                    />
                      <b-tooltip target="min-number-of-replies-tooltip"
                                 delay="250"
                                 triggers="hover focus"
                      >
                        {{ numberOfRepliesMessage }}
                      </b-tooltip></span>
                    <span v-if="completionRequirement.key === 'min_number_of_initiate_or_reply_in_threads'">   <QuestionCircleTooltip
                      id="min-number-of-initiate-or-reply-in-threads-tooltip"
                    />
                      <b-tooltip target="min-number-of-initiate-or-reply-in-threads-tooltip"
                                 delay="250"
                                 triggers="hover focus"
                      >
                        {{ numberOfInitiateOrReplyInThreadsMessage }}
                      </b-tooltip></span>
                    <span v-if="completionRequirement.key === 'min_number_of_comments'">   <QuestionCircleTooltip
                      id="min-number-of-comments-tooltip"
                    />
                      <b-tooltip target="min-number-of-comments-tooltip"
                                 delay="250"
                                 triggers="hover focus"
                      >
                        {{ numberOfCommentsSubmittedMessage }}
                      </b-tooltip></span>
                  </span>
                </li>
              </ul>
              <hr v-if="discussionCommentSubmissionResults.submission_summary">
              <ul v-if="discussionCommentSubmissionResults.submission_summary" style="list-style: none;padding-left:0">
                <li>
                  <span class="font-weight-bold">Date Completed:</span>
                  {{ discussionCommentSubmissionResults.submission_summary.date_submitted }}
                </li>
                <li>
                  <span class="font-weight-bold">Date Graded:</span>
                  {{ discussionCommentSubmissionResults.submission_summary.date_graded }}
                </li>
                <li>
                  <span class="font-weight-bold">Score:</span>
                  {{ discussionCommentSubmissionResults.submission_summary.score }}
                </li>
                <li v-if="discussionCommentSubmissionResults.submission_summary.text_feedback">
                  <span class="font-weight-bold">Feedback:</span>
                  <span v-html="discussionCommentSubmissionResults.submission_summary.text_feedback" />
                </li>
                <li v-if="discussionCommentSubmissionResults.submission_summary.file_feedback">
                  <strong>{{ discussionCommentSubmissionResults.submission_summary.file_feedback_type }} Feedback:
                    <a :href="discussionCommentSubmissionResults.submission_summary.file_feedback_url"
                       target="”_blank”"
                    >
                      {{
                        discussionCommentSubmissionResults.submission_summary.file_feedback_type === 'Audio' ? 'Listen To Feedback' : 'View Feedback'
                      }}
                    </a>
                  </strong>
                </li>
              </ul>
              <div
                v-if="discussionCommentSubmissionResults.submission_summary && discussionCommentSubmissionResults.submission_summary.grader_id"
                class="pr-2"
              >
                <hr>
                <b-button size="sm" variant="outline-primary"
                          @click="$emit('openContactGraderModal','discuss-it')"
                >
                  Contact Grader
                </b-button>
              </div>
            </b-card>
          </div>
          <hr v-if="discussions.length && canStartDiscussionOrAddComments && !previewingQuestion">
          <div v-if="canStartDiscussionOrAddComments && !previewingQuestion" class="mb-3">
            <span v-if="groupOptions.length > 1 && user.role === 2" class="mr-2">
              <b-form-select id="group"
                             v-model="group"
                             :options="groupOptions"
                             size="sm"
                             style="width:100px"
                             @change="updateGroup($event)"
              />
            </span>
            <b-button
              v-if="studentsCanStartThreads"
              variant="success"
              size="sm"
              @click="startDiscussion"
            >
              New Thread
            </b-button>
            <span v-if="user.role === 3 && (!studentsCanStartThreads || !studentsCanReplyToThreads)"
                  class="small text-muted"
            >
              {{ studentActionsClosedMessage }}
            </span>
            <span v-show="discussions.length > 1" class="float-right">
              <b-button variant="outline-info" size="sm" @click="showAllDiscussions">Show All</b-button> <b-button
              size="sm" @click="hideAllDiscussions"
            >Hide All</b-button>
            </span>
          </div>
          <div v-if="showComposePanel && !activeDiscussion.id"
               id="discuss-it-compose-panel-new-thread"
               class="discuss-it-compose-panel border rounded p-3 mb-3"
          >
            <div v-if="responseModeMissingError">
              <b-alert variant="info" show>
                The response mode (text, audio, video) for this Discuss-it question has not yet been set.
                <span v-show="user && user.role === 3"> Please contact your instructor.</span>
                <span v-show="user && user.role === 2"> Please add at least one response mode in your Discuss-it settings.</span>
              </b-alert>
            </div>
            <div v-if="!responseModeMissingError">
              <b-form-group>
                <b-form-radio-group
                  v-model="commentType"
                  stacked
                  required
                  label="Comment Type:"
                >
                  <b-form-radio v-show="showCommentTypeOption('text')" name="comment-type" value="text">
                    Text
                  </b-form-radio>
                  <b-form-radio v-show="showCommentTypeOption('audio')" name="comment-type"
                                value="audio"
                  >
                    Audio
                  </b-form-radio>
                  <b-form-radio v-show="showCommentTypeOption('video')" name="comment-type"
                                value="video"
                  >
                    Video
                  </b-form-radio>
                </b-form-radio-group>
              </b-form-group>
              <!-- chosen before the comment is saved (audio/video comments save as soon as the recording stops) -->
              <div v-if="studentsCanAttachFiles" class="mb-3">
                <DiscussItFileUpload v-model="pendingAttachments"
                                     :files-still-needed="attachedFilesStillNeeded"
                                     :assignment-id="+assignmentId"
                                     :allowed-file-types="discussItSettingsForm.allowed_file_types || []"
                                     @uploading="attachmentUploading = $event"
                />
              </div>
              <div v-if="commentType === 'text'">
                <DiscussItSatisfiesRequirement v-if="+discussItSettingsForm.completion_criteria"
                                               :min-number-of-words="+minNumberOfWords"
                                               :comment-form-text="commentForm.text"
                                               :comment-type="'text'"
                />
                <ckeditor
                  id="discuss_it_text"
                  ref="discuss_it_text"
                  v-model="commentForm.text"
                  tabindex="0"
                  required
                  :config="discussItEditorConfig"
                  :class="{ 'is-invalid': commentForm.errors.has('text')}"
                  class="mb-2"
                  @namespaceloaded="onCKEditorNamespaceLoaded"
                  @ready="handleFixCKEditorWithPasteWarning"
                  @keydown="commentForm.errors.clear('text')"
                />
              </div>
              <div v-if="commentType === 'audio'">
                <div v-if="!discussionCommentAudio">
                  <DiscussItSatisfiesRequirement v-if="+discussItSettingsForm.completion_criteria"
                                                 ref="discussItSatisfiesRequirementNew"
                                                 :key="`discussItSatisfiesRequirement-${discussItSatisfiesRequirementKey}`"
                                                 :milliseconds-time-until-requirement-satisfied="millisecondsTimeUntilRequirementSatisfied"
                                                 :human-readable-time-until-requirement-satisfied="humanReadableTimeUntilRequirementSatisfied"
                                                 :comment-type="'audio'"
                                                 :show-satisfies-requirement-timer="showSatisfiesRequirementTimer"
                                                 @setRequirementSatisfied="setRequirementSatisfied"
                  />
                  <DiscussItCommentAndSubmitWorkUpload :key="'new-audio'"
                                                       :comment-type="'audio'"
                                                       :assignment-id="assignmentId"
                                                       :question-id="questionId"
                                                       @saveUploadedAudioVideoComment="saveUploadedAudioVideoComment"
                  />
                  <div v-if="isPhone()">
                    <NativeAudioVideoRecorder :key="`new-comment-${commentType}`"
                                              :recording-type="'audio'"
                                              :assignment-id="+assignmentId"
                                              @saveComment="saveComment"
                                              @startVideoRecording="startVideoRecording"
                                              @stopVideoRecording="stopVideoRecording"
                                              @updateDiscussionCommentVideo="updateDiscussionCommentVideo"
                    />
                  </div>
                  <div v-else class="discuss-it-recorder-scroll">
                    <audio-recorder
                      id="discuss-it-recorder"
                      ref="recorderNew"
                      :upload-url="`/api/discussion-comments/assignment/${assignmentId}/question/${questionId}/audio`"
                      :attempts="1"
                      :time="3"
                      :show-download-button="false"
                      :after-recording="afterRecording"
                      :before-recording="beforeRecording"
                      :successful-upload="successfulRecordingUpload"
                      :failed-upload="failedRecordingUpload"
                      :mic-failed="micFailed"
                    />
                  </div>
                </div>
                <div v-if="discussionCommentAudio">
                  <iframe v-resize="{ log: false }"
                          :src="`/discussion-comments/media-player/discussion-comment-id/${activeDiscussionCommentId}/is-phone/${+this.isPhone()}`"
                          width="100%"
                          frameborder="0"
                          allowfullscreen
                  />
                  <div class="pb-4">
                    <b-button v-if="false"
                              class="float-right mr-2"
                              size="sm"
                              variant="danger"
                              @click="confirmDeleteComment('audio')"
                    >
                      Delete
                    </b-button>
                  </div>
                </div>
              </div>
              <div v-show="commentType === 'video'">
                <DiscussItSatisfiesRequirement
                  v-if="!discussionCommentVideo && Boolean(+discussItSettingsForm.completion_criteria)"
                  ref="discussItSatisfiesRequirementNew"
                  :key="`discussItSatisfiesRequirement-${discussItSatisfiesRequirementKey}`"
                  :milliseconds-time-until-requirement-satisfied="millisecondsTimeUntilRequirementSatisfied"
                  :human-readable-time-until-requirement-satisfied="humanReadableTimeUntilRequirementSatisfied"
                  :comment-type="commentType"
                  :show-satisfies-requirement-timer="showSatisfiesRequirementTimer"
                  @setRequirementSatisfied="setRequirementSatisfied"
                />
                <DiscussItCommentAndSubmitWorkUpload :key="'new-video'"
                                                     :comment-type="'video'"
                                                     :assignment-id="assignmentId"
                                                     :question-id="questionId"
                                                     @saveUploadedAudioVideoComment="saveUploadedAudioVideoComment"
                />
                <NativeAudioVideoRecorder :key="`new-comment-${commentType}`"
                                          :recording-type="'video'"
                                          :assignment-id="+assignmentId"
                                          @saveComment="saveComment"
                                          @startVideoRecording="startVideoRecording"
                                          @stopVideoRecording="stopVideoRecording"
                                          @updateDiscussionCommentVideo="updateDiscussionCommentVideo"
                />
              </div>
              <div class="mt-2">
                <span v-show="commentType === 'audio' && stoppedAudioRecording">
                  <span class="mr-2">
                    <b-button
                      variant="primary"
                      size="sm"
                      @click="saveAudio"
                    >
                      Save
                    </b-button>
                  </span>
                  <b-button
                    size="sm"
                    variant="outline-danger"
                    @click="reRecordAudio"
                  >
                    Delete and re-record
                  </b-button>
                </span>
                <span v-show="commentType === 'text'">
                  <b-button size="sm"
                            variant="primary"
                            :disabled="attachmentUploading"
                            @click="saveComment()"
                  >
                    Save
                  </b-button>
                </span>
                <b-button
                  size="sm"
                  class="float-right"
                  @click="closeComposePanel"
                >
                  Cancel
                </b-button>
              </div>
            </div>
          </div>
          <b-alert v-if="commentsHiddenUntilPosted" show variant="info" class="p-2">
            Your classmates' comments will appear once you start a thread that meets the requirements.
            <span v-if="completionRequirementsToolTipText">{{ completionRequirementsToolTipText }}</span>
          </b-alert>
          <div v-if="discussions.length">
            <div class="accordion" role="tablist">
              <div class="clearfix mb-2" />
              <b-card v-for="(discussion, discussionIndex) in discussions" :key="`discussion-${discussionIndex}`"
                      no-body
                      class="mb-1"
              >
                <b-card-header header-tag="header" class="p-1" role="tab">
                  <b-button v-b-toggle="`accordion-${discussionIndex}`" block variant="info">
                    {{ discussion.started_by }} on
                    {{ discussion.created_at }} <span class="float-right"><b-icon-eye
                    v-show="!isOpen(discussionIndex)"
                  /> <b-icon-eye-slash v-show="isOpen(discussionIndex)" />
                    </span>
                  </b-button>
                </b-card-header>
                <b-collapse :id="`accordion-${discussionIndex}`"
                            role="tabpanel"
                            :visible="isOpen(discussionIndex)"
                            @shown="$set(openStates, discussionIndex, true)"
                            @hidden="$set(openStates, discussionIndex, false)"
                >
                  <b-card-body>
                    <b-card-text>
                      <div v-for="(comment, commentsIndex) in discussion.comments"
                           :key="`comments-${discussion.id}-${commentsIndex}`"
                      >
                        <user-initials
                          v-b-tooltip="{title: `${comment.created_by_name}`,delay: '500'}"
                          :user-name="comment.created_by_name"
                          :is-user="comment.created_by_user_id === user.id"
                          style="cursor: pointer"
                        />
                        <span class="text-muted">{{ comment.created_at }}</span>
                        <b-badge v-if="isFromAnotherLinkedAssignment(comment)"
                                 variant="light"
                                 class="ml-1 border"
                        >
                          {{ comment.assignment_name }}
                        </b-badge>
                        <div v-if="comment.timestamps && comment.timestamps.length" class="mt-1">
                          <b-button v-for="timestamp in comment.timestamps"
                                    :key="`timestamp-${timestamp.id}`"
                                    size="sm"
                                    variant="outline-secondary"
                                    class="mr-1 mb-1 py-0 discuss-it-timestamp-chip"
                                    :aria-label="`Play ${timestamp.referenced_created_by_name}'s comment from ${formatSeconds(timestamp.seconds)}`"
                                    @click="openTimestamp(timestamp)"
                          >
                            <b-icon-play-fill aria-hidden="true" />
                            {{ timestamp.referenced_created_by_name }} {{ formatSeconds(timestamp.seconds) }}
                          </b-button>
                        </div>
                        <div v-show="comment.text" v-html="comment.text" />
                        <div v-if="comment.attachments && comment.attachments.length" class="mt-1">
                          <div v-for="attachment in comment.attachments" :key="`attachment-${attachment.id}`" class="small mb-1">
                            <img v-if="attachment.file_kind === 'image' && attachment.file_url"
                                 :src="attachment.file_url"
                                 :alt="`Image attached by ${comment.created_by_name}: ${attachment.original_filename}`"
                                 class="discuss-it-comment-image d-block mb-1"
                                 role="button"
                                 @click="viewFileComment(attachment)"
                            >
                            <b-icon-paperclip aria-hidden="true" />
                            <!-- PDFs and images open in a window with a Download button; Office files download -->
                            <a v-if="['pdf', 'image'].includes(attachment.file_kind)"
                               href=""
                               @click.prevent="viewFileComment(attachment)"
                            >{{ attachment.original_filename }}</a>
                            <a v-else :href="attachment.download_url">{{ attachment.original_filename }}</a>
                          </div>
                        </div>
                        <div class="mt-1">
                          <b-button v-if="comment.file"
                                    size="sm"
                                    variant="outline-info"
                                    @click="listenOrViewComment(comment)"
                          >
                            {{ listenOrViewCommentText(comment) }}
                          </b-button>
                          <a v-if="showAction('editComment', comment.created_by_user_id, comment)"
                             :id="getTooltipTarget('editComment',comment.id)"
                             href=""
                             :aria-label="`Edit comment by ${ comment.created_by_name }, created on ${comment.created_at }`"
                             @click.prevent="initEditComment(comment)"
                          >
                            <b-icon-pencil class="font-weight-bold" />
                          </a>
                          <a v-if="showAction('deleteComment', comment.created_by_user_id, comment)"
                             :id="getTooltipTarget('deleteComment',comment.id)"
                             href=""
                             :aria-label="`Delete comment by ${ comment.created_by_name }, created on ${comment.created_at }`"
                             @click.prevent="initDeleteComment(comment)"
                          >
                            <b-icon-trash class="font-weight-bold" />
                          </a>
                        </div>
                        <b-tooltip v-if="showAction('deleteComment', comment.created_by_user_id, comment)"
                                   :target="getTooltipTarget('deleteComment',comment.id)"
                                   delay="500"
                                   triggers="hover"
                        >
                          Delete comment by {{ comment.created_by_user_id === user.id ? 'you' : comment.created_by_name }}, created
                          on {{ comment.created_at }}
                        </b-tooltip>
                        <hr>
                      </div>
                      <b-button v-if="canStartDiscussionOrAddComments && studentsCanReplyToThreads"
                                size="sm"
                                class="mb-3"
                                @click="newComment(discussion)"
                      >
                        New Comment
                      </b-button>
                      <div v-if="showComposePanel && activeDiscussion.id === discussion.id"
                           :id="`discuss-it-compose-panel-${discussion.id}`"
                           class="discuss-it-compose-panel border rounded p-3 mb-3"
                      >
                        <div v-if="pendingTimestamps.length" class="mb-2">
                          <span class="small text-muted mr-1">Timestamp:</span>
                          <b-badge v-for="(timestamp, timestampIndex) in pendingTimestamps"
                                   :key="`pending-timestamp-${timestampIndex}`"
                                   variant="info"
                                   class="mr-1 discuss-it-timestamp-chip"
                          >
                            {{ timestamp.created_by_name }} {{ formatSeconds(timestamp.seconds) }}
                            <a href=""
                               class="text-white ml-1"
                               :aria-label="`Remove the ${formatSeconds(timestamp.seconds)} timestamp`"
                               @click.prevent="pendingTimestamps.splice(timestampIndex, 1)"
                            >&times;</a>
                          </b-badge>
                          <div class="small text-muted">
                            A reply can have one timestamp. To use a different moment, open a video or audio comment in
                            this thread, go to the part you're responding to (Back 10s helps if it has just passed), and
                            click "Use".
                          </div>
                        </div>
                        <div v-if="responseModeMissingError">
                          <b-alert variant="info" show>
                            The response mode (text, audio, video) for this Discuss-it question has not yet been set.
                            <span v-show="user && user.role === 3"> Please contact your instructor.</span>
                            <span v-show="user && user.role === 2"> Please add at least one response mode in your Discuss-it settings.</span>
                          </b-alert>
                        </div>
                        <div v-if="!responseModeMissingError">
                          <b-form-group>
                            <b-form-radio-group
                              v-model="commentType"
                              stacked
                              required
                              label="Comment Type:"
                            >
                              <b-form-radio v-show="showCommentTypeOption('text')" name="comment-type" value="text">
                                Text
                              </b-form-radio>
                              <b-form-radio v-show="showCommentTypeOption('audio')" name="comment-type"
                                            value="audio"
                              >
                                Audio
                              </b-form-radio>
                              <b-form-radio v-show="showCommentTypeOption('video')" name="comment-type"
                                            value="video"
                              >
                                Video
                              </b-form-radio>
                            </b-form-radio-group>
                          </b-form-group>
                          <!-- chosen before the comment is saved (audio/video comments save as soon as the recording stops) -->
                          <div v-if="studentsCanAttachFiles" class="mb-3">
                            <DiscussItFileUpload v-model="pendingAttachments"
                                                 :files-still-needed="attachedFilesStillNeeded"
                                                 :assignment-id="+assignmentId"
                                                 :allowed-file-types="discussItSettingsForm.allowed_file_types || []"
                                                 @uploading="attachmentUploading = $event"
                            />
                          </div>
                          <div v-if="commentType === 'text'">
                            <DiscussItSatisfiesRequirement v-if="+discussItSettingsForm.completion_criteria"
                                                           :min-number-of-words="+minNumberOfWords"
                                                           :comment-form-text="commentForm.text"
                                                           :comment-type="'text'"
                            />
                            <ckeditor
                              id="discuss_it_text"
                              ref="discuss_it_text"
                              v-model="commentForm.text"
                              tabindex="0"
                              required
                              :config="discussItEditorConfig"
                              :class="{ 'is-invalid': commentForm.errors.has('text')}"
                              class="mb-2"
                              @namespaceloaded="onCKEditorNamespaceLoaded"
                              @ready="handleFixCKEditorWithPasteWarning"
                              @keydown="commentForm.errors.clear('text')"
                            />
                          </div>
                          <div v-if="commentType === 'audio'">
                            <div v-if="!discussionCommentAudio">
                              <DiscussItSatisfiesRequirement v-if="+discussItSettingsForm.completion_criteria"
                                                             :ref="`discussItSatisfiesRequirementReply-${discussion.id}`"
                                                             :key="`discussItSatisfiesRequirement-${discussItSatisfiesRequirementKey}`"
                                                             :milliseconds-time-until-requirement-satisfied="millisecondsTimeUntilRequirementSatisfied"
                                                             :human-readable-time-until-requirement-satisfied="humanReadableTimeUntilRequirementSatisfied"
                                                             :comment-type="'audio'"
                                                             :show-satisfies-requirement-timer="showSatisfiesRequirementTimer"
                                                             @setRequirementSatisfied="setRequirementSatisfied"
                              />
                              <DiscussItCommentAndSubmitWorkUpload :key="'new-audio'"
                                                                   :comment-type="'audio'"
                                                                   :assignment-id="assignmentId"
                                                                   :question-id="questionId"
                                                                   @saveUploadedAudioVideoComment="saveUploadedAudioVideoComment"
                              />
                              <div v-if="isPhone()">
                                <NativeAudioVideoRecorder :key="`new-comment-${commentType}`"
                                                          :recording-type="'audio'"
                                                          :assignment-id="+assignmentId"
                                                          @saveComment="saveComment"
                                                          @startVideoRecording="startVideoRecording"
                                                          @stopVideoRecording="stopVideoRecording"
                                                          @updateDiscussionCommentVideo="updateDiscussionCommentVideo"
                                />
                              </div>
                              <div v-else class="discuss-it-recorder-scroll">
                                <audio-recorder
                                  id="discuss-it-recorder"
                                  :ref="`recorderReply-${discussion.id}`"
                                  :upload-url="`/api/discussion-comments/assignment/${assignmentId}/question/${questionId}/audio`"
                                  :attempts="1"
                                  :time="3"
                                  :show-download-button="false"
                                  :after-recording="afterRecording"
                                  :before-recording="beforeRecording"
                                  :successful-upload="successfulRecordingUpload"
                                  :failed-upload="failedRecordingUpload"
                                  :mic-failed="micFailed"
                                />
                              </div>
                            </div>
                            <div v-if="discussionCommentAudio">
                              <iframe v-resize="{ log: false }"
                                      :src="`/discussion-comments/media-player/discussion-comment-id/${activeDiscussionCommentId}/is-phone/${+this.isPhone()}`"
                                      width="100%"
                                      frameborder="0"
                                      allowfullscreen
                              />
                              <div class="pb-4">
                                <b-button v-if="false"
                                          class="float-right mr-2"
                                          size="sm"
                                          variant="danger"
                                          @click="confirmDeleteComment('audio')"
                                >
                                  Delete
                                </b-button>
                              </div>
                            </div>
                          </div>
                          <div v-show="commentType === 'video'">
                            <DiscussItSatisfiesRequirement
                              v-if="!discussionCommentVideo && Boolean(+discussItSettingsForm.completion_criteria)"
                              :ref="`discussItSatisfiesRequirementReply-${discussion.id}`"
                              :key="`discussItSatisfiesRequirement-${discussItSatisfiesRequirementKey}`"
                              :milliseconds-time-until-requirement-satisfied="millisecondsTimeUntilRequirementSatisfied"
                              :human-readable-time-until-requirement-satisfied="humanReadableTimeUntilRequirementSatisfied"
                              :comment-type="commentType"
                              :show-satisfies-requirement-timer="showSatisfiesRequirementTimer"
                              @setRequirementSatisfied="setRequirementSatisfied"
                            />
                            <DiscussItCommentAndSubmitWorkUpload :key="'new-video'"
                                                                 :comment-type="'video'"
                                                                 :assignment-id="assignmentId"
                                                                 :question-id="questionId"
                                                                 @saveUploadedAudioVideoComment="saveUploadedAudioVideoComment"
                            />
                            <NativeAudioVideoRecorder :key="`new-comment-${commentType}`"
                                                      :recording-type="'video'"
                                                      :assignment-id="+assignmentId"
                                                      @saveComment="saveComment"
                                                      @startVideoRecording="startVideoRecording"
                                                      @stopVideoRecording="stopVideoRecording"
                                                      @updateDiscussionCommentVideo="updateDiscussionCommentVideo"
                            />
                          </div>
                          <div class="mt-2">
                            <span v-show="commentType === 'audio' && stoppedAudioRecording">
                              <span class="mr-2">
                                <b-button
                                  variant="primary"
                                  size="sm"
                                  @click="saveAudio"
                                >
                                  Save
                                </b-button>
                              </span>
                              <b-button
                                size="sm"
                                variant="outline-danger"
                                @click="reRecordAudio"
                              >
                                Delete and re-record
                              </b-button>
                            </span>
                            <span v-show="commentType === 'text'">
                              <b-button size="sm"
                                        variant="primary"
                                        :disabled="attachmentUploading"
                                        @click="saveComment()"
                              >
                                Save
                              </b-button>
                            </span>
                            <b-button
                              size="sm"
                              class="float-right"
                              @click="closeComposePanel"
                            >
                              Cancel
                            </b-button>
                          </div>
                        </div>
                      </div>
                    </b-card-text>
                  </b-card-body>
                </b-collapse>
              </b-card>
            </div>
          </div>
        </b-col>
      </b-row>
    </b-container>
  </div>
</template>

<script>
import VuePdfEmbed from 'vue-pdf-embed/dist/vue2-pdf-embed'
import axios from 'axios'
import { mapGetters } from 'vuex'
import Form from 'vform'
import AllFormErrors from '../AllFormErrors.vue'
import ErrorMessage from '../ErrorMessage.vue'
import { getTooltipTarget } from '../../helpers/Tooptips'
import UserInitials from '../UserInitials.vue'
import CompletedIcon from '../CompletedIcon.vue'
import DiscussItSatisfiesRequirement from '../DiscussItSatisfiesRequirement.vue'
import { updateModalToggleIndex } from '~/helpers/accessibility/fixCKEditor'
import CKEditor from 'ckeditor4-vue'
import Transcript from '../Transcript.vue'
import DiscussItCommentAndSubmitWorkUpload from '../DiscussItCommentAndSubmitWorkUpload.vue'
import NativeAudioVideoRecorder from '../NativeAudioVideoRecorder.vue'
import DiscussItFileUpload from '../DiscussItFileUpload.vue'
import CanvasGroupSetPicker from '../CanvasGroupSetPicker.vue'
import { isPhone } from '~/helpers/isPhone'
import { handleFixCKEditorWithPasteWarning } from '~/helpers/ckeditor.js'

// how far before a reply's timestamp playback starts when someone clicks it (same in the Open Grader)
const TIMESTAMP_LEAD_IN_SECONDS = 5

export default {
  name: 'DiscussItViewer',
  components: {
    CanvasGroupSetPicker,
    NativeAudioVideoRecorder,
    DiscussItFileUpload,
    DiscussItCommentAndSubmitWorkUpload,
    Transcript,
    DiscussItSatisfiesRequirement,
    CompletedIcon,
    ErrorMessage,
    AllFormErrors,
    UserInitials,
    VuePdfEmbed,
    ckeditor: CKEditor.component
  },
  props: {
    previewingQuestion: {
      type: Boolean,
      default: false
    },
    qtiJson: {
      type: Object,
      default: () => {
      }
    },
    assignmentId: {
      type: Number,
      default: 0
    },
    questionId: {
      type: Number,
      default: 0
    },
    canStartDiscussionOrAddComments: {
      type: Boolean,
      default: true
    }
  },
  data: () => ({
    canvasGroupSet: null,
    canvasGroupSetsAvailable: false,
      showComposePanel: false,
      pastedContent: true,
      loaded: false,
      responseModeMissingError: false,
      showSubmitAtLeastXComments: false,
      numberOfInitiatedDiscussionThreadsMessage: '',
      numberOfRepliesMessage: '',
      numberOfInitiateOrReplyInThreadsMessage: '',
      group: 1,
      groupOptions: [{ value: 1, text: 'Group 1' }],
      languageOptions: [
        { text: 'Choose a Language', value: null },
        { text: 'English', value: 'en' },
        { text: 'French', value: 'fr' },
        { text: 'Spanish', value: 'es' },
        { text: 'German', value: 'de' },
        { text: 'Mandarin Chinese', value: 'zh' },
        { text: 'Arabic', value: 'ar' },
        { text: 'Italian', value: 'it' },
        { text: 'Russian', value: 'ru' },
        { text: 'Portuguese', value: 'pt' },
        { text: 'Japanese', value: 'ja' },
        { text: 'Hindi', value: 'hi' },
        { text: 'Bengali', value: 'bn' },
        { text: 'Lahnda (Punjabi)', value: 'pa' },
        { value: '--------------', text: '--------------------', disabled: true },
        { text: 'Multiple', value: 'multiple' }
      ],
      responseModeOptions: [
        { item: 'text', name: 'Text' },
        { item: 'audio', name: 'Audio' },
        { item: 'video', name: 'Video' }],
      fileTypeOptions: [
        { value: 'pdf', text: 'PDF' },
        { value: 'image', text: 'Images' },
        { value: 'word', text: 'Word' },
        { value: 'excel', text: 'Excel' },
        { value: 'powerpoint', text: 'PowerPoint' }],
      // students who haven't started a qualifying thread yet only see instructors' and their own comments
      commentsHiddenUntilPosted: false,
      activeFileComment: {},
      // files to attach to the comment being written, and while editing: the ones kept and the ones added
      pendingAttachments: [],
      editAttachments: [],
      newEditAttachments: [],
      attachmentUploading: false,
      listenOrViewCommentKey: 0,
      currentFile: '',
      fileRequirementSatisfied: false,
      alreadyScoredWarning: '',
      discussionCommentsExist: false,
      millisecondsTimeUntilRequirementSatisfied: 0,
      humanReadableTimeUntilRequirementSatisfied: '',
      discussItEditorConfig: {
        toolbar: [
          { name: 'image', items: ['Image'] },
          { name: 'math', items: ['Mathjax'] }
        ],
        // Configure the Enhanced Image plugin to use classes instead of styles and to disable the
        // resizer (because image size is controlled by widget styles or the image takes maximum
        // 100% of the editor width).
        image2_alignClasses: ['image-align-left', 'image-align-center', 'image-align-right'],
        image2_altRequired: true,
        removeButtons: '',
        extraPlugins: 'mathjax,embed,dialog,contextmenu,liststyle,image2,autogrow',
        mathJaxLib: 'https://cdnjs.cloudflare.com/ajax/libs/mathjax/2.7.4/MathJax.js?config=TeX-AMS_HTML',
        embed_provider: '//ckeditor.iframe.ly/api/oembed?url={url}&callback={callback}',
        filebrowserUploadUrl: '/api/ckeditor/upload',
        filebrowserUploadMethod: 'form',
        format_tags: 'p;h2;h3;pre',
        allowedContent: true,
        disableNativeSpellChecker: false
      },
      questionMediaUploads: [],
      discussionCommentSubmissionResultsError: '',
      openStates: [true],
      openIndex: 0,
      discussionCommentVideo: false,
      discussItSatisfiesRequirementKey: 0,
      showSatisfiesRequirementTimer: false,
      minNumberOfWords: 0,
      discussionCommentSubmissionResults: { min_number_of_discussion_threads: '' },
      numberOfThreadsParticipatedInMessage: '',
      numberOfCommentsSubmittedMessage: '',
      completionRequirementsToolTipText: '',
      hasCompletionRequirements: false,
      currentDiscussionMedia: {},
      reRecording: false,
      confirmDeleteCommentText: '',
      discussItSettingsForm: new Form({
        response_modes: [],
        language: null,
        min_number_of_comments: '',
        students_can_edit_comments: '',
        students_can_delete_comments: '',
        students_can_start_threads: '1',
        students_can_reply_to_threads: '1',
        students_must_post_before_viewing: '0',
        students_can_attach_files: '0',
        allowed_file_types: ['pdf', 'image', 'word', 'excel', 'powerpoint'],
        min_number_of_attached_files: '0'
      }),
      activeDiscussionComment: {},
      activeDiscussionCommentId: 0,
      discussItLinks: {
        is_linked: false,
        chain_exists: false,
        linked_assignments: [],
        unlinked_assignments: [],
        can_unlink: true,
        is_beta_assignment: false
      },
      assignmentIdsToLink: [],
      linkedDiscussItSettings: [],
      copyFromAssignmentId: null,
      isLinked: false,
      assignmentName: '',
      participationWarnings: [],
      linkedDiscussionNoticeAcknowledged: false,
      discussionAwaitingNotice: null,
      audioHeaders: {},
      discussionCommentAudio: false,
      stoppedAudioRecording: false,
      showPDF: true,
      activeUserId: 0,
      discussionsByUserId: [],
      activeDiscussion: {},
      allFormErrors: [],
      commentForm: new Form({
        text: '',
        commentType: 'text'
      }),
      commentType: 'text',
      discussions: [],
      currentMediaUploadOrder: 1,
      numPages: 0,
      completionRequirements: [],
      // timestamped replies: the moment in an audio/video comment (same thread) that a reply points to (at most one)
      pendingTimestamps: [],
      pendingTimestampToAdd: null,
      editTimestamps: [],
      mediaCurrentTime: 0,
      mediaTimeReported: false,
      mediaStartTime: 0,
      composerStateBeforeViewing: null
    }
  ),
  computed: {
    ...mapGetters({
      user: 'auth/user'
    }),
    studentsCanAttachFiles () {
      return +this.discussItSettingsForm.students_can_attach_files === 1
    },
    // files the completion criteria still need across all of this student's comments (0 when none are required,
    // or the requirement is already met), so the upload box doesn't call a required file "optional"
    // the same, while editing a comment: files kept on it still count, and removing one can make the requirement unmet
    editAttachedFilesStillNeeded () {
      if (!this.completionRequirements.find(item => item.key === 'min_number_of_attached_files')) {
        return 0
      }
      const results = this.discussionCommentSubmissionResults
      const removed = Math.max(0, (this.activeDiscussionComment.attachments || []).length - this.editAttachments.length)
      return Math.max(0, (+results.min_number_of_attached_files || 0) - ((+results.number_of_attached_files || 0) - removed))
    },
    attachedFilesStillNeeded () {
      // instructors see the same wording as students, matching the requirements card they're shown
      const requirement = this.completionRequirements.find(item => item.key === 'min_number_of_attached_files')
      if (!requirement || requirement.requirement_satisfied) {
        return 0
      }
      const results = this.discussionCommentSubmissionResults
      return Math.max(1, (+results.min_number_of_attached_files || 0) - (+results.number_of_attached_files || 0))
    },
    // what still needs changing for "students must post before seeing classmates' comments" to be saved
    // (the same rules as Helper::discussItMustPostBeforeViewingError on the server)
    mustPostBeforeViewingMissing () {
      const form = this.discussItSettingsForm
      if (+form.students_must_post_before_viewing !== 1) {
        return []
      }
      const missing = []
      if (+form.students_can_start_threads === 0) {
        missing.push('Set "Students can start new threads" to Yes.')
      }
      if (+form.completion_criteria !== 1) {
        missing.push('Turn on the completion criteria and require students to initiate at least 1 discussion thread.')
      } else if (!(+form.min_number_of_initiated_discussion_threads >= 1)) {
        missing.push('Under Completion Criteria, require students to initiate at least 1 discussion thread.')
      }
      return missing
    },
    listenOrViewCommentSrc () {
      // the modal is still fading out when a reply is started, so don't point the player at a missing comment
      if (!this.activeDiscussionComment.id) {
        return 'about:blank'
      }
      const startTime = this.mediaStartTime > 0 ? `?start_time=${this.mediaStartTime}` : ''
      return `/discussion-comments/media-player/discussion-comment-id/${this.activeDiscussionComment.id}/is-phone/${+this.isPhone()}${startTime}`
    },
    // the reply box is already open in the thread of the comment being viewed, so the button sets its timestamp
    isAddingToOpenReply () {
      return Boolean(this.showComposePanel &&
        this.activeDiscussion.id &&
        this.activeDiscussion.id === this.activeDiscussionComment.discussion_id)
    },
    canTimestampActiveComment () {
      return !this.previewingQuestion &&
        !this.reRecording &&
        Boolean(this.activeDiscussionComment.file) &&
        Boolean(this.activeDiscussionComment.discussion_id) &&
        this.mediaTimeReported &&
        this.canStartDiscussionOrAddComments &&
        this.studentsCanReplyToThreads
    },
    timestampButtonText () {
      const time = this.formatSeconds(this.mediaCurrentTime)
      return this.isAddingToOpenReply ? `Use ${time} in your reply` : `Reply at ${time}`
    },
    // instructors can always start threads and reply
    studentsCanStartThreads () {
      return this.user.role !== 3 || +this.discussItSettingsForm.students_can_start_threads !== 0
    },
    studentsCanReplyToThreads () {
      return this.user.role !== 3 || +this.discussItSettingsForm.students_can_reply_to_threads !== 0
    },
    copyFromOptions () {
      return [{ value: null, text: 'Choose a linked assignment' }]
        .concat(this.linkedDiscussItSettings.map(item => ({ value: item.id, text: item.name })))
    },
    studentActionsClosedMessage () {
      if (!this.studentsCanStartThreads && !this.studentsCanReplyToThreads) {
        return 'New threads and replies are closed in this assignment.'
      }
      return !this.studentsCanStartThreads
        ? 'New threads are closed in this assignment, but you can still reply.'
        : 'Replies are closed in this assignment, but you can still start a new thread.'
    }
  },
  watch: {
    // a saved error about this setting is out of date once the settings it depends on change
    mustPostBeforeViewingMissing () {
      this.discussItSettingsForm.errors.clear('students_must_post_before_viewing')
    },
    'discussItSettingsForm.auto_grade': {
      handler (newValue) {
        this.$forceUpdate()
        if (+newValue === 1 && +this.discussItSettingsForm.completion_criteria !== 1) {
          this.$noty.info('Auto-graded questions must have a completion criteria associated with it.')
          this.$nextTick(() =>
            this.discussItSettingsForm.completion_criteria = 1
          )
        }
      },
      deep: true
    },
    'discussItSettingsForm.completion_criteria': {
      handler (newValue) {
        if (+newValue === 0 && +this.discussItSettingsForm.auto_grade === 1) {
          this.$noty.info('Auto-graded questions must have a completion criteria associated with it.')
          this.$nextTick(() =>
            this.discussItSettingsForm.completion_criteria = 1
          )
        }
      },
      deep: true
    }
  },
  beforeDestroy () {
    window.removeEventListener('message', this.handleMediaTimeUpdate)
  },
  async mounted () {
    // the media player (in an iframe) reports its playback position, used for timestamped replies
    window.addEventListener('message', this.handleMediaTimeUpdate)
    if (this.assignmentId && this.questionId) {
      if (this.user.role === 2) {
        this.group = 1
      } else {
        await this.getDiscussionGroupByAssignmentIdQuestionIdUserId()
      }
      const questionMediaUploads = await this.getMediaUploadsByQuestionId()
      if (questionMediaUploads !== false) {
        this.questionMediaUploads = questionMediaUploads
        await this.$nextTick(() => {
          this.updateDiscussions(1)
          this.getDiscussItSettings()
        })
      }
    } else {
      if (this.qtiJson) {
        if (this.previewingQuestion) {
          if (this.qtiJson.media_uploads) {
            await this.getTemporaryUrls(this.qtiJson.media_uploads)
          } else {
            this.questionMediaUploads = this.qtiJson.question_media_uploads
          }
        }
      }
    }
  },
  methods: {
    handleFixCKEditorWithPasteWarning,
    isPhone,
    updateModalToggleIndex,
    keepPastedContent () {
      this.pastedContent = true
      this.$bvModal.hide('modal-confirm-paste-into-ckeditor')
    },
    startAgain () {
      this.$bvModal.hide('modal-confirm-paste-into-ckeditor')
      this.closeComposePanel()
      this.$bvModal.hide('update-text-comment')
      this.pastedContent = false
    },
    closeComposePanel () {
      this.showComposePanel = false
    },
    async updateGroup (group) {
      this.group = group
      await this.getDiscussionsByMediaUploadId()
    },
    async getDiscussionGroupByAssignmentIdQuestionIdUserId () {
      try {
        const { data } = await axios.get(`/api/discussion-groups/assignment/${this.assignmentId}/question/${this.questionId}`)
        if (data.type === 'error') {
          this.$noty.error(data.message)
        }
        this.group = data.group
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    updateNumberOfGroups () {
      // groups from a Canvas group set go by their Canvas names
      const canvasName = (i) => {
        const canvasGroup = this.canvasGroupSet && this.canvasGroupSet.groups
          ? this.canvasGroupSet.groups.find(group => +group.group === i)
          : null
        return canvasGroup ? canvasGroup.name : `Group ${i}`
      }
      this.groupOptions = [{ value: 1, text: canvasName(1) }]
      const numberOfGroups = +this.discussItSettingsForm.number_of_groups
      if (numberOfGroups > 1) {
        for (let i = 2; i <= numberOfGroups; i++) {
          this.groupOptions.push({ value: i, text: canvasName(i) })
        }
      }
    },
    canvasGroupSetBound (numberOfGroups, groupSet) {
      this.canvasGroupSet = groupSet
      this.discussItSettingsForm.number_of_groups = numberOfGroups
      this.updateNumberOfGroups()
    },
    removeCurrentTranscript () {
      this.activeDiscussionComment.transcript = ''
      this.activeDiscussionComment.re_processed_transcript = 1
      this.activeTranscript = []
    },
    downloadTranscript () {
      document.getElementById('download-transcript').click()
    },
    attachmentsChanged () {
      return this.newEditAttachments.length > 0 ||
        this.editAttachments.length !== (this.activeDiscussionComment.attachments || []).length
    },
    async saveAttachments (discussionCommentId) {
      try {
        const { data } = await axios.patch(`/api/discussion-comments/${discussionCommentId}/attachments`, {
          keep_attachment_ids: this.editAttachments.map(attachment => attachment.id),
          attachments: this.newEditAttachments,
          viewing_assignment_id: this.assignmentId
        })
        if (data.type === 'error') {
          this.$noty.error(data.message)
          return false
        }
        this.newEditAttachments = []
        return true
      } catch (error) {
        this.$noty.error(error.message)
        return false
      }
    },
    async saveListenOrViewAttachments () {
      if (await this.saveAttachments(this.activeDiscussionComment.id)) {
        this.$noty.success('The attached files have been updated.')
        this.$bvModal.hide('modal-listen-or-view-comment')
        await this.getDiscussionsByMediaUploadId()
        await this.getSatisfiedRequirements()
      }
    },
    viewFileComment (comment) {
      this.activeFileComment = comment
      this.$bvModal.show('modal-discuss-it-file-comment')
    },
    saveUploadedAudioVideoComment (file, fileRequirementSatisfied) {
      this.fileRequirementSatisfied = fileRequirementSatisfied
      this.saveComment(file)
    },
    getTooltipTarget,
    showCommentTypeOption (option) {
      return this.discussItSettingsForm.response_modes.includes(option) && this.discussItSettingsForm.response_modes.length > 1
    },
    getAudioVideoLabel () {
      let label
      label = ''
      if (this.discussItSettingsForm.response_modes.length) {
        if (this.discussItSettingsForm.response_modes.includes('audio') && this.discussItSettingsForm.response_modes.includes('video')) {
          label = 'Audio/Video'
        } else if (this.discussItSettingsForm.response_modes.includes('audio')) {
          label = 'Audio'
        } else if (this.discussItSettingsForm.response_modes.includes('video')) {
          label = 'Video'
        }
      }
      return label
    },
    async hideMediaModal () {
      this.$bvModal.hide('modal-listen-or-view-comment')
      await this.getDiscussionsByMediaUploadId(false)
    },
    async getTemporaryUrls (questionMediaUploads) {
      if (questionMediaUploads[0]) {
        try {
          const { data } = await axios.patch(`/api/question-media/temporary-urls`, { question_media_uploads: questionMediaUploads })
          if (data.type === 'error') {
            this.$noty.error(data.message)
          } else {
            this.questionMediaUploads = data.question_media_uploads
          }
        } catch (error) {
          this.$noty.error(error.message)
        }
        this.currentDiscussionMedia = this.questionMediaUploads[0]
      }
    },
    setRequirementSatisfied () {
      this.fileRequirementSatisfied = true
    },
    onCKEditorNamespaceLoaded (CKEDITOR) {
      CKEDITOR.addCss('.cke_editable { font-size: 15px; }')
    },
    async getMediaUploadsByQuestionId () {
      try {
        const { data } = await axios.get(`/api/question-media/assignments/${this.assignmentId}/questions/${this.questionId}`)
        if (data.type === 'error') {
          this.$noty.error(data.message)
          return false
        }
        return data.question_media_uploads
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    showAllDiscussions () {
      this.openStates = this.openStates.map(() => true)
    },
    hideAllDiscussions () {
      this.openStates = this.openStates.map(() => false)
    },
    isOpen (index) {
      return this.openStates[index] || false
    },
    updateDiscussionCommentVideo () {
      this.discussionCommentVideo = true
    },
    // The DiscussItSatisfiesRequirement component is rendered in three different
    // places (starting a new discussion, replying to an existing discussion, and
    // re-recording an existing comment), each with its own ref. The "reply" ref
    // additionally lives inside a v-for, so Vue always exposes it as an array on
    // $refs (even when only one is currently rendered) - this resolves the
    // correct instance for whichever flow is currently active and unwraps that
    // array when needed.
    getSatisfiesRequirementRef () {
      let ref
      if (this.reRecording) {
        ref = this.$refs.discussItSatisfiesRequirementReRecord
      } else if (this.activeDiscussion && this.activeDiscussion.id) {
        ref = this.$refs[`discussItSatisfiesRequirementReply-${this.activeDiscussion.id}`]
      } else {
        ref = this.$refs.discussItSatisfiesRequirementNew
      }
      return Array.isArray(ref) ? ref[0] : ref
    },
    stopVideoRecording () {
      const satisfiesRequirementRef = this.getSatisfiesRequirementRef()
      if (satisfiesRequirementRef) {
        satisfiesRequirementRef.endCountDown()
      }
    },
    startVideoRecording () {
      this.discussionCommentVideo = false
      this.showSatisfiesRequirementTimer = true
    },
    async getSatisfiedRequirements () {
      try {
        const { data } = await axios.get(`/api/discussion-comments/assignment/${this.assignmentId}/question/${this.questionId}/user/${this.user.id}/satisfied`)
        if (data.type === 'error') {
          this.$noty.error(data.message)
        } else {
          const satisfiedRequirements = data.satisfied_requirements
          if (this.completionRequirements.find(item => item.key === 'min_number_of_initiated_discussion_threads')) {
            this.completionRequirements.find(item => item.key === 'min_number_of_initiated_discussion_threads').requirement_satisfied = satisfiedRequirements.satisfied_min_number_of_initiated_discussion_threads_requirement
            this.numberOfInitiatedDiscussionThreadsMessage = satisfiedRequirements.number_of_initiated_discussion_threads_message
          }
          if (this.completionRequirements.find(item => item.key === 'min_number_of_replies')) {
            this.completionRequirements.find(item => item.key === 'min_number_of_replies').requirement_satisfied = satisfiedRequirements.satisfied_min_number_of_replies_requirement
            this.numberOfRepliesMessage = satisfiedRequirements.number_of_replies_message
          }
          if (this.completionRequirements.find(item => item.key === 'min_number_of_initiate_or_reply_in_threads')) {
            this.completionRequirements.find(item => item.key === 'min_number_of_initiate_or_reply_in_threads').requirement_satisfied = satisfiedRequirements.satisfied_min_number_of_initiate_or_reply_in_threads_requirement
            this.numberOfInitiateOrReplyInThreadsMessage = satisfiedRequirements.number_of_initiate_or_reply_in_threads_message
          }
          if (this.completionRequirements.find(item => item.key === 'min_number_of_attached_files')) {
            this.completionRequirements.find(item => item.key === 'min_number_of_attached_files').requirement_satisfied = satisfiedRequirements.satisfied_min_number_of_attached_files_requirement
          }
          if (this.completionRequirements.find(item => item.key === 'min_number_of_comments')) {
            this.completionRequirements.find(item => item.key === 'min_number_of_comments').requirement_satisfied = satisfiedRequirements.satisfied_min_number_of_comments_requirement
            this.numberOfCommentsSubmittedMessage = satisfiedRequirements.number_of_comments_submitted_message
          }
          this.discussionCommentSubmissionResults = satisfiedRequirements
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    initEditComment (comment) {
      this.activeDiscussionComment = comment
      this.editAttachments = (comment.attachments || []).slice()
      this.newEditAttachments = []
      // timestamps can be removed while editing, but only added from the video/audio window
      this.editTimestamps = (comment.timestamps || []).slice()
      if (comment.text) {
        this.commentForm.text = comment.text
        this.commentForm.type = 'text'
        this.$bvModal.show('modal-update-text-comment')
      } else {
        this.listenOrViewComment(comment)
      }
    },
    async deleteComment () {
      try {
        const { data } = await axios.delete(`/api/discussion-comments/${this.activeDiscussionComment.id}`,
          { params: { viewing_assignment_id: this.assignmentId } })
        this.$noty[data.type](data.message)
        if (data.type !== 'error') {
          this.$bvModal.hide('modal-confirm-delete-comment')
          this.activeDiscussionComment = {}
          await this.getDiscussionsByMediaUploadId()
          await this.getSatisfiedRequirements()
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    listenOrViewCommentText (comment) {
      if (comment.file) {
        return comment.recording_type === 'audio' ? 'Listen to Comment' : 'View Video'
      } else {
        return ''
      }
    },
    async initDeleteComment (discussionComment) {
      this.activeDiscussionComment = discussionComment
      this.alreadyScoredWarning = ''
      const canDeleteComment = !await this.deletingWillMakeRequirementsNotSatisfied(discussionComment)
      if (canDeleteComment) {
        this.confirmDeleteCommentText = discussionComment.created_by_user_id === this.user.id
          ? `you created on ${this.activeDiscussionComment.created_at}`
          : `created by ${this.activeDiscussionComment.created_by_name} at ${this.activeDiscussionComment.created_at}`
        this.$bvModal.show('modal-confirm-delete-comment')
      } else {
        if (this.user.role === 3) {
          this.$bvModal.show('modal-cannot-delete-comment')
        } else {
          this.alreadyScoredWarning = 'This question has already been automatically scored. After the deleting this comment, this student\'s submission will no longer satisfy the scoring criteria. You may optionally adjust the score in the Open Grader.'
          this.$bvModal.show('modal-confirm-delete-comment')
        }
      }
    },
    async deletingWillMakeRequirementsNotSatisfied (discussionComment) {
      try {
        const { data } = await axios.get(`/api/discussion-comments/${discussionComment.id}/deleting-will-make-requirements-not-satisfied`,
          { params: { viewing_assignment_id: this.assignmentId } })
        if (data.type === 'error') {
          this.$noty.error(data.message)
          return false
        }
        return data.deleting_will_make_requirements_not_satisfied
      } catch (error) {
        this.$noty.error(error.message)
      }
      return false
    },
    isFromAnotherLinkedAssignment (comment) {
      return Boolean(comment.assignment_id && comment.assignment_name && +comment.assignment_id !== +this.assignmentId)
    },
    showAction (action, userId, comment = {}) {
      let showAction
      showAction = false
      if (this.user.role === 3 && this.isFromAnotherLinkedAssignment(comment)) {
        // students can only change comments made in the assignment they're working in
        return false
      }
      switch (action) {
        case ('editComment'):
          showAction = (this.canStartDiscussionOrAddComments && this.user.role === 3 && userId === this.user.id && this.discussItSettingsForm.students_can_edit_comments) ||
            this.user.role === 2
          break
        case ('deleteComment'):
          showAction = (this.canStartDiscussionOrAddComments && this.user.role === 3 && userId === this.user.id && this.discussItSettingsForm.students_can_delete_comments) ||
            this.user.role === 2
          break
      }
      return showAction
    },
    async linkDiscussItQuestion () {
      try {
        const { data } = await axios.post(`/api/assignments/${this.assignmentId}/question/${this.questionId}/discuss-it-link`,
          { assignment_ids: this.assignmentIdsToLink })
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          await this.refreshAfterLinkChange()
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async unlinkDiscussItQuestion () {
      try {
        const { data } = await axios.delete(`/api/assignments/${this.assignmentId}/question/${this.questionId}/discuss-it-link`)
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          await this.refreshAfterLinkChange()
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async refreshAfterLinkChange () {
      // linking can change the number of groups and which discussions show
      await this.getDiscussItSettings()
      await this.getDiscussionsByMediaUploadId()
    },
    initDiscussItSettings () {
      this.discussItSettingsForm.errors.clear()
      this.getDiscussItSettings()
    },
    async getDiscussItSettings () {
      try {
        const { data } = await axios.get(`/api/assignments/${this.assignmentId}/question/${this.questionId}/discuss-it-settings`)
        if (data.type === 'success') {
          this.discussionCommentsExist = data.discussion_comments_exist
          this.isLinked = Boolean(data.is_linked)
          this.canvasGroupSet = data.canvas_group_set || null
          this.canvasGroupSetsAvailable = Boolean(data.canvas_group_sets_available)
          if (data.discuss_it_links) {
            this.discussItLinks = data.discuss_it_links
            this.assignmentIdsToLink = []
          }
          // settings saved before these options existed don't have them; both default to allowed
          this.discussItSettingsForm = new Form({
            students_can_start_threads: '1',
            students_can_reply_to_threads: '1',
            students_must_post_before_viewing: '0',
            students_can_attach_files: '0',
            allowed_file_types: ['pdf', 'image', 'word', 'excel', 'powerpoint'],
            min_number_of_attached_files: '0',
            ...JSON.parse(data.discuss_it_settings),
            // other linked assignments to save the same settings in (not a setting itself)
            apply_to_assignment_ids: [],
            // set only after the instructor confirms the participation warnings
            confirm_participation_warnings: false
          })
          // "file" was briefly a response mode before files became attachments; there's no checkbox for it any more
          if (Array.isArray(this.discussItSettingsForm.response_modes)) {
            this.discussItSettingsForm.response_modes = this.discussItSettingsForm.response_modes.filter(mode => mode !== 'file')
          }
          this.linkedDiscussItSettings = data.linked_discuss_it_settings || []
          this.copyFromAssignmentId = null
          this.assignmentName = data.assignment_name || ''
          if (this.user.role === 2) {
            this.updateNumberOfGroups()
          }
          if (!this.discussItSettingsForm.language) {
            this.discussItSettingsForm.language = null
          }
          this.showSubmitAtLeastXComments = data.show_submit_at_least_x_comments
          this.humanReadableTimeUntilRequirementSatisfied = this.discussItSettingsForm.min_length_of_audio_video
          this.millisecondsTimeUntilRequirementSatisfied = this.discussItSettingsForm.min_length_of_audio_video_in_milliseconds
          this.completionRequirements = [
            { key: 'min_number_of_initiated_discussion_threads', requirement_satisfied: false, show: true },
            { key: 'min_number_of_replies', requirement_satisfied: false, show: true },
            { key: 'min_number_of_initiate_or_reply_in_threads', requirement_satisfied: false, show: true },
            {
              key: 'min_number_of_comments',
              requirement_satisfied: false,
              show: this.discussItSettingsForm.hasOwnProperty('min_number_of_comments')
            },
            { key: 'min_number_of_attached_files', requirement_satisfied: false, show: true },
            { key: 'min_number_of_words', show: false },
            { key: 'min_length_of_audio_video', show: false }
          ]
          this.completionRequirementsToolTipText = ''
          if (+this.discussItSettingsForm.completion_criteria) {
            for (let i = 0; i < this.completionRequirements.length; i++) {
              const key = this.completionRequirements[i].key
              const requirementExists = this.discussItSettingsForm[key] !== undefined &&
                this.discussItSettingsForm[key] !== '' && +this.discussItSettingsForm[key] !== 0 &&
                (key !== 'min_number_of_attached_files' || this.studentsCanAttachFiles)
              this.completionRequirements[i].requirementExists = requirementExists
              if (requirementExists) {
                const value = this.discussItSettingsForm[key]
                const plural = +value === 1 ? '' : 's'
                switch (key) {
                  case ('min_number_of_initiated_discussion_threads'):
                    this.completionRequirements[i].text = `Initiate ${value} discussion thread${plural} with new comment(s).`
                    break
                  case ('min_number_of_replies'):
                    const reply = plural ? 'replies' : 'reply'
                    this.completionRequirements[i].text = `Submit ${value} ${reply} to comments in existing threads.`
                    break
                  case ('min_number_of_initiate_or_reply_in_threads'):
                    const sAtEnd = plural ? 's' : ''
                    this.completionRequirements[i].text = `Participate (initiate or reply) in ${value} thread${sAtEnd}.`
                    break
                  case ('min_number_of_comments'):
                    this.completionRequirements[i].text = `Submit at least ${value} comment${plural}.`
                    break
                  case ('min_number_of_attached_files'):
                    this.completionRequirements[i].text = `Attach ${value} file${plural} to your comments.`
                    break
                  case ('min_number_of_words'):
                    if (this.discussItSettingsForm && this.discussItSettingsForm.response_modes.includes('text')) {
                      this.completionRequirementsToolTipText += `Text comments need to be at least ${value} word${plural}.  `
                    }
                    this.minNumberOfWords = value
                    break
                  case ('min_length_of_audio_video'):
                    const audioVideoLabel = this.getAudioVideoLabel()
                    if (audioVideoLabel) {
                      this.completionRequirementsToolTipText += `${audioVideoLabel} comments need to be at least ${value}.`
                    }
                    break
                }
              }
            }
            this.completionRequirements = this.completionRequirements.filter(item => item.requirementExists)
            await this.getSatisfiedRequirements()
          }
        } else {
          this.$noty.error(data.message)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.loaded = true
    },
    async saveDiscussItSettings () {
      try {
        const { data } = await this.discussItSettingsForm.patch(`/api/assignments/${this.assignmentId}/question/${this.questionId}/discuss-it-settings`)
        if (data.type === 'confirm') {
          // nothing was saved; keep the form as it is so the instructor can confirm or go back and adjust
          this.participationWarnings = data.participation_warnings
          this.$bvModal.show('modal-discuss-it-participation-warnings')
          return
        }
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          this.$bvModal.hide('modal-discuss-it-settings')
        }
        await this.getDiscussItSettings()
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
        } else {
          this.allFormErrors = this.discussItSettingsForm.errors.flatten()
          this.$bvModal.show('modal-form-errors-discussion-settings')
        }
      }
    },
    async saveDiscussItSettingsAnyway () {
      this.$bvModal.hide('modal-discuss-it-participation-warnings')
      this.discussItSettingsForm.confirm_participation_warnings = true
      try {
        await this.saveDiscussItSettings()
      } finally {
        this.discussItSettingsForm.confirm_participation_warnings = false
      }
    },
    async updateTranscriptInMedia () {
      const activeComment = this.activeDiscussionComment
      await this.getDiscussionsByMediaUploadId(false)
      this.listenOrViewCommentKey++
      this.activeDiscussionComment = activeComment
    },
    listenOrViewComment (comment, startSeconds = 0) {
      // viewing a comment reuses some of the reply box's state, so remember it while the reply box is open
      if (this.showComposePanel && !this.composerStateBeforeViewing) {
        this.composerStateBeforeViewing = {
          activeDiscussionComment: this.activeDiscussionComment,
          commentType: this.commentType,
          fileRequirementSatisfied: this.fileRequirementSatisfied,
          stoppedAudioRecording: this.stoppedAudioRecording
        }
      }
      this.mediaStartTime = startSeconds
      this.mediaCurrentTime = startSeconds
      this.mediaTimeReported = false
      this.listenOrViewCommentKey++
      this.activeDiscussionComment = comment
      this.editAttachments = (comment.attachments || []).slice()
      this.newEditAttachments = []
      this.fileRequirementSatisfied = false
      this.commentType = comment.recording_type
      this.stoppedAudioRecording = false
      this.$bvModal.show('modal-listen-or-view-comment')
    },
    onListenOrViewCommentHidden () {
      this.reRecording = false
      this.restoreComposerState()
    },
    restoreComposerState () {
      if (!this.composerStateBeforeViewing) {
        return
      }
      if (this.showComposePanel) {
        const state = this.composerStateBeforeViewing
        this.activeDiscussionComment = state.activeDiscussionComment
        this.commentType = state.commentType
        this.fileRequirementSatisfied = state.fileRequirementSatisfied
        this.stoppedAudioRecording = state.stoppedAudioRecording
      }
      this.composerStateBeforeViewing = null
    },
    handleMediaTimeUpdate (event) {
      if (!event.data || event.data.type !== 'videoTimeUpdate') return
      if (!this.activeDiscussionComment.id || event.data.mediaId !== `media_id-${this.activeDiscussionComment.id}`) return
      this.mediaCurrentTime = +event.data.currentTime || 0
      this.mediaTimeReported = true
    },
    pauseMedia (discussionCommentId) {
      window.document.querySelectorAll('iframe').forEach(iframe => {
        iframe.contentWindow.postMessage({
          type: 'mediaPlayerPause',
          mediaId: `media_id-${discussionCommentId}`
        }, '*')
      })
    },
    formatSeconds (totalSeconds) {
      totalSeconds = Math.floor(+totalSeconds || 0)
      const hours = Math.floor(totalSeconds / 3600)
      const minutes = Math.floor((totalSeconds % 3600) / 60)
      const seconds = String(totalSeconds % 60).padStart(2, '0')
      return hours ? `${hours}:${String(minutes).padStart(2, '0')}:${seconds}` : `${minutes}:${seconds}`
    },
    timestampActiveComment () {
      const comment = this.activeDiscussionComment
      const timestamp = {
        discussion_comment_id: comment.id,
        seconds: Math.round(this.mediaCurrentTime * 100) / 100,
        created_by_name: comment.created_by_name
      }
      this.pauseMedia(comment.id)
      if (this.isAddingToOpenReply) {
        // a reply has one timestamp, so this replaces any it already has
        this.pendingTimestamps = [timestamp]
        this.restoreComposerState()
        this.$bvModal.hide('modal-listen-or-view-comment')
        return
      }
      const discussionIndex = this.discussions.findIndex(discussion => discussion.id === comment.discussion_id)
      if (discussionIndex === -1) {
        this.$noty.error('We were unable to find the thread for this comment.  Please refresh the page and try again.')
        return
      }
      // starting a new reply, so whatever the reply box held before is replaced
      this.composerStateBeforeViewing = null
      this.pendingTimestampToAdd = timestamp
      this.$set(this.openStates, discussionIndex, true)
      this.$bvModal.hide('modal-listen-or-view-comment')
      this.initCommentOrDiscussionAfterNotice(this.discussions[discussionIndex])
    },
    openTimestamp (timestamp) {
      let referencedComment = null
      for (const discussion of this.discussions) {
        referencedComment = discussion.comments.find(comment => comment.id === timestamp.referenced_discussion_comment_id)
        if (referencedComment) {
          break
        }
      }
      if (!referencedComment) {
        this.$noty.info('That comment is no longer available.')
        return
      }
      // start a few seconds early so the listener hears the lead-up to the moment being discussed
      // (students often stop the player a little after the part they're responding to)
      this.listenOrViewComment(referencedComment, Math.max(0, timestamp.seconds - TIMESTAMP_LEAD_IN_SECONDS))
    },
    confirmDeleteComment (test) {

    },
    async saveAudio () {
      if (!document.getElementsByClassName('ar__uploader')[0]) {
        this.$noty.info('Please first record some audio by clicking on the mic icon and then clicking the stop icon when you have completed your recording.')
      } else {
        document.getElementsByClassName('ar__uploader')[0].click()
      }
    },
    // Mirrors getSatisfiesRequirementRef(): the audio-recorder is also rendered
    // in three places (new / reply / re-record), and the "reply" one lives
    // inside a v-for so Vue exposes it as an array on $refs.
    getRecorderRef () {
      let ref
      if (this.reRecording) {
        ref = this.$refs.recorderReRecord
      } else if (this.activeDiscussion && this.activeDiscussion.id) {
        ref = this.$refs[`recorderReply-${this.activeDiscussion.id}`]
      } else {
        ref = this.$refs.recorderNew
      }
      return Array.isArray(ref) ? ref[0] : ref
    },
    reRecordAudio () {
      this.discussionCommentAudio = false
      this.discussItSatisfiesRequirementKey++
      this.showSatisfiesRequirementTimer = false
      try {
        this.getRecorderRef().removeRecord()
      } catch (error) {
        console.log('Does not exist if done multiple times.')
      }
      this.stoppedAudioRecording = false
      this.$noty.info('The recording has been deleted.')
    },
    afterRecording () {
      this.$nextTick(() => {
        document.getElementsByClassName('ar-records__record')[0].click()
      })
      this.stoppedAudioRecording = true
      const satisfiesRequirementRef = this.getSatisfiesRequirementRef()
      if (satisfiesRequirementRef) {
        satisfiesRequirementRef.endCountDown()
      }
    },
    beforeRecording () {
      this.discussionCommentAudio = false
      this.showSatisfiesRequirementTimer = true
    },
    successfulRecordingUpload (response) {
      const data = response.data
      data.type === 'success' ? this.saveComment(data.file) : this.$noty.error(data.message)
    },
    failedRecordingUpload (response) {
      this.$noty[response.data.type](response.data.message)
    },
    micFailed () {
      this.$noty.error('We are unable to access your mic.')
    },
    updateDiscussions (currentMediaUploadOrder) {
      this.currentDiscussionMedia = this.questionMediaUploads.find(mediaUpload => mediaUpload.order === currentMediaUploadOrder)
      if (!this.previewingQuestion) {
        this.$nextTick(() => {
          this.getDiscussionsByMediaUploadId()
        })
      }
    },
    openComposePanel () {
      this.showComposePanel = true
      this.currentFile = ''
      this.$nextTick(() => {
        const panelId = this.activeDiscussion && this.activeDiscussion.id
          ? `discuss-it-compose-panel-${this.activeDiscussion.id}`
          : 'discuss-it-compose-panel-new-thread'
        const panel = document.getElementById(panelId)
        if (panel) {
          panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
        }
      })
    },
    initCommentOrDiscussion (discussion = {}) {
      this.responseModeMissingError = false
      this.pendingTimestamps = []
      this.pendingAttachments = []
      const pendingTimestampToAdd = this.pendingTimestampToAdd
      this.pendingTimestampToAdd = null
      if (!this.discussItSettingsForm.response_modes.length) {
        this.responseModeMissingError = true
        this.openComposePanel()
        return
      }
      if (this.discussItSettingsForm.response_modes.includes('text')) {
        this.commentType = 'text'
        this.commentForm = new Form({
          text: ''
        })
      } else if (this.discussItSettingsForm.response_modes.includes('audio')) {
        this.commentType = 'audio'
      } else {
        this.commentType = 'video'
      }
      this.activeDiscussion = {}
      this.activeDiscussionComment = {}
      this.discussionCommentAudio = false
      this.discussionCommentVideo = false
      this.discussItSatisfiesRequirementKey++
      this.showSatisfiesRequirementTimer = false
      this.fileRequirementSatisfied = false

      this.activeDiscussion = discussion.id ? discussion : {}
      if (pendingTimestampToAdd && discussion.id) {
        this.pendingTimestamps.push(pendingTimestampToAdd)
      }
      this.openComposePanel()
    },
    startDiscussion () {
      this.initCommentOrDiscussionAfterNotice()
    },
    newComment (discussion) {
      this.initCommentOrDiscussionAfterNotice(discussion)
    },
    initCommentOrDiscussionAfterNotice (discussion = {}) {
      // for linked questions, remind students (once per visit) which assignment the comment counts toward
      if (this.user.role === 3 && this.isLinked && !this.linkedDiscussionNoticeAcknowledged) {
        this.discussionAwaitingNotice = discussion
        this.$bvModal.show('modal-linked-discussion-notice')
        return
      }
      this.initCommentOrDiscussion(discussion)
    },
    cancelLinkedDiscussionNotice () {
      this.discussionAwaitingNotice = null
      this.pendingTimestampToAdd = null
      this.$bvModal.hide('modal-linked-discussion-notice')
    },
    acknowledgeLinkedDiscussionNotice () {
      this.linkedDiscussionNoticeAcknowledged = true
      this.$bvModal.hide('modal-linked-discussion-notice')
      const discussion = this.discussionAwaitingNotice || {}
      this.discussionAwaitingNotice = null
      this.initCommentOrDiscussion(discussion)
    },
    copyDiscussItSettingsFrom () {
      const linkedAssignment = this.linkedDiscussItSettings.find(item => item.id === this.copyFromAssignmentId)
      if (!linkedAssignment) {
        return
      }
      // a deep copy, so editing the form doesn't change the linked assignment's stored settings
      const copiedSettings = JSON.parse(JSON.stringify(linkedAssignment.discuss_it_settings || {}))
      // these stay per assignment
      delete copiedSettings.students_can_start_threads
      delete copiedSettings.students_can_reply_to_threads
      this.discussItSettingsForm = new Form({
        ...this.discussItSettingsForm.data(),
        ...copiedSettings,
        apply_to_assignment_ids: this.discussItSettingsForm.apply_to_assignment_ids
      })
      this.copyFromAssignmentId = null
      this.$noty.info(`The settings from ${linkedAssignment.name} are in the form. Click Save to keep them.`)
    },
    clearStudentActionErrors () {
      // a conflict with the completion criteria can be fixed from either setting
      this.discussItSettingsForm.errors.clear('students_can_start_threads')
      this.discussItSettingsForm.errors.clear('students_can_reply_to_threads')
    },
    getMediaUploadId () {
      return this.questionMediaUploads.find(mediaUpload => mediaUpload.order === this.currentMediaUploadOrder).id
    },
    async saveComment (file = '', recordingType = '') {
      if (this.currentFile) {
        // hack to stop the audio recorder from double recording
        return
      } else {
        this.currentFile = file
      }
      this.reRecording = false
      const mediaUploadId = this.getMediaUploadId()
      const discussionId = this.activeDiscussion.id ? this.activeDiscussion.id : 0
      const action = this.activeDiscussionComment.id ? 'patch' : 'post'
      const group = this.user.role === 2 ? this.group : 0 // server side check for students
      const url = this.activeDiscussionComment.id
        ? `/api/discussion-comments/${this.activeDiscussionComment.id}`
        : `/api/discussions/assignment/${this.assignmentId}/question/${this.questionId}/${mediaUploadId}/${discussionId}/${group}`
      this.commentForm.type = this.commentType
      this.commentForm.viewing_assignment_id = this.assignmentId
      if (this.commentForm.type === 'text') {
        this.commentForm.pasted_comment = +this.pastedContent
      }
      if (file || ['audio', 'video'].includes(this.commentType)) {
        if (file) {
          if (file.endsWith('.mp3')) {
            recordingType = 'audio'
          }
          if (file.endsWith('.mp4')) {
            recordingType = 'video'
          }
        }
        this.commentForm.file = file
        this.commentForm.type = file ? 'file' : this.commentType
        this.commentForm.recording_type = recordingType
        this.commentForm.file_requirement_satisfied = this.fileRequirementSatisfied
      }
      // timestamps: new replies send the ones added from the video/audio window;
      // editing a text comment sends the ones still kept (removed ones are deleted);
      // re-recording an audio/video comment leaves them as they are
      delete this.commentForm.timestamps
      delete this.commentForm.keep_timestamp_ids
      delete this.commentForm.attachments
      // a recording can finish while a file is still uploading; wait so the file is included
      while (this.attachmentUploading) {
        await new Promise(resolve => setTimeout(resolve, 200))
      }
      // attached files: new comments send theirs; edited text comments save theirs separately once the text is saved
      const editedCommentId = this.activeDiscussionComment.id
      const saveEditedAttachments = action === 'patch' && this.commentForm.type === 'text' && this.attachmentsChanged()
      if (action === 'post') {
        this.commentForm.attachments = this.pendingAttachments
        this.commentForm.timestamps = discussionId
          ? this.pendingTimestamps.map(item => ({ discussion_comment_id: item.discussion_comment_id, seconds: item.seconds }))
          : []
      } else if (this.commentForm.type === 'text') {
        this.commentForm.keep_timestamp_ids = this.editTimestamps.map(item => item.id)
      }

      try {
        await this.getDiscussionsByMediaUploadId(false)
        this.closeComposePanel()
        this.$bvModal.hide('modal-update-text-comment')
        this.$bvModal.hide('modal-listen-or-view-comment')
        const { data } = await this.commentForm[action](url)
        this.activeDiscussionCommentId = data.discussion_comment_id
        if (data.type !== 'error') {
          if (saveEditedAttachments) {
            await this.saveAttachments(editedCommentId)
          }
          this.pendingAttachments = []
          this.pendingTimestamps = []
          this.editTimestamps = []
          await this.getSatisfiedRequirements()
          this.$bvModal.show('modal-discussion-comment-submission-accepted')
          await this.getDiscussionsByMediaUploadId()
        } else {
          this.discussionCommentSubmissionResultsError = data.message
          this.$bvModal.show('modal-discussion-comment-submission-not-accepted')
        }
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
        } else {
          this.allFormErrors = this.commentForm.errors.flatten()
          this.$bvModal.show('modal-form-errors-comments')
        }
      }
    },
    async getDiscussionsByMediaUploadId (resetOpenStates = true) {
      const mediaUploadId = this.getMediaUploadId()
      try {
        const { data } = await axios.get(`/api/discussions/assignment/${this.assignmentId}/question/${this.questionId}/media-upload/${mediaUploadId}`)
        if (['error', 'info'].includes(data.type)) {
          this.$noty[data.type](data.message)
          return false
        }
        this.discussions = data.discussions.filter(item => item.group === this.group)
        this.commentsHiddenUntilPosted = Boolean(data.comments_hidden_until_posted)

        await this.typesetMath()
        if (resetOpenStates) {
          for (let i = 0; i < this.discussions.length; i++) {
            this.openStates[i] = i === 0
          }
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    }
  }
}
</script>
<style scoped>
.discuss-it-criteria-row {
  display: flex;
  align-items: flex-start;
  font-size: 0.875rem;
  padding: 0.25rem 0;
}

/* each label and the first line of its controls share one 31px line (the height of a small input) */
.discuss-it-criteria-label {
  flex: 0 0 110px;
  font-weight: 600;
  line-height: 31px;
}

.discuss-it-criteria-row > div > .d-flex {
  min-height: 31px;
}

.discuss-it-criteria-sentence {
  font-size: 0.875rem;
}

.discuss-it-comment-image {
  max-width: 100%;
  max-height: 240px;
  border-radius: 4px;
}

.discuss-it-timestamp-chip {
  font-weight: normal;
}

.discuss-it-sticky-col {
  /* Keeps the discussion/compose column in view while the person scrolls
     through a long attachment on the left. It stays pinned near the top
     of the viewport as the page scrolls, and lets go once the bottom of
     the row (i.e. the end of the attachment column) reaches that point.
     max-height + overflow-y give it its own scrollbar in the rare case
     where the column's own content is taller than the viewport. */
  position: sticky;
  top: 1rem;
  max-height: calc(100vh - 2rem);
  overflow-y: auto;
}

.discuss-it-compose-panel {
  background-color: #fff;
  max-height: 70vh;
  overflow-y: auto;
}

.discuss-it-recorder-scroll {
  /* vue-audio-recorder is built at a fixed width (.ar is 420px, its
     .ar-player child is 380px, etc.) with no responsive sizing at all.
     `zoom` shrinks the whole widget - visuals *and* the layout space it
     reserves - together, so nothing overflows or gets clipped. Fall back
     to horizontal scroll for the rare pre-2024 browser that ignores zoom. */
  overflow-x: auto;
  padding-bottom: 4px;
}

.discuss-it-recorder-scroll #discuss-it-recorder {
  zoom: 0.7;
}
</style>

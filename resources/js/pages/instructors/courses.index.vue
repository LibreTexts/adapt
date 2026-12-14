<template>
  <div>
    <ImportingCourseModal :importing-course="importingCourse"
                          :importing-course-message="importingCourseMessage"
                          :imported-course="importedCourse"
                          :import-actioning="courseToImportForm.action === 'clone' ? 'Cloning' : 'Importing'"
    />
    <AllFormErrors :all-form-errors="allFormErrors" modal-id="modal-form-errors-course" />
    <AllFormErrors :all-form-errors="allFormErrors" modal-id="modal-form-errors-delete-course" />
    <b-modal id="modal-discuss-it-or-clicker-or-open-ended-in-realtime-questions-exist"
             title="Question Settings Within Assignments"
             no-close-on-esc
             no-close-on-backdrop
             size="lg"
    >
      <p>When importing this course, please let us know how you would like us to handle the following.</p>
      <b-form-group
        label-cols-sm="5"
        label-cols-lg="4"
        label-for="reset_discuss_it_settings_to_default"
      >
        <template #label>
          Reset Discuss-it Settings
          <QuestionCircleTooltip :id="'discuss-it-settings-tooltip'" />
          <b-tooltip target="discuss-it-settings-tooltip"
                     delay="250"
                     triggers="hover focus"
          >
            Regardless of which option you choose, you can adjust the settings at the usage level.
          </b-tooltip>
        </template>
        <b-form-radio-group
          v-show="discussItQuestionsExist"
          id="reset_discuss_it_settings_to_default"
          v-model="resetDiscussItSettingsToDefault"
          class="mt-2"
        >
          <b-form-radio value="1">
            Yes
          </b-form-radio>
          <b-form-radio value="0">
            No
          </b-form-radio>
        </b-form-radio-group>
      </b-form-group>
      <b-form-group
        v-show="clickerQuestionsExist"
        label-cols-sm="5"
        label-cols-lg="4"
        label="Reset Clicker Settings"
        label-for="reset_clicker_settings_to_default"
      >
        <template #label>
          Reset Clicker Settings
          <QuestionCircleTooltip :id="'discuss-it-settings-tooltip'" />
          <b-tooltip target="discuss-it-settings-tooltip"
                     delay="250"
                     triggers="hover focus"
          >
            Regardless of which option you choose, you can adjust the settings at the usage level.
          </b-tooltip>
        </template>
        <b-form-radio-group
          id="reset_clicker_settings_to_default"
          v-model="resetClickerSettingsToDefault"
          class="mt-2"
        >
          <b-form-radio value="1">
            Yes
          </b-form-radio>
          <b-form-radio value="0">
            No
          </b-form-radio>
        </b-form-radio-group>
      </b-form-group>
      <b-form-group
        v-show="openEndedQuestionsInRealTimeAssignmentExist"
        id="remove_open_ended_questions_in_real_time_assignment_in_real_time_assignments"
        label-cols-sm="5"
        label-cols-lg="4"
        label="Open-ended Questions"
      >
        <b-form-radio-group
          v-model="removeOpenEndedQuestionsFromRealTimeAssignments"
          stacked
        >
          <b-form-radio value="1">
            Remove open-ended questions from real time assignments (recommended)
          </b-form-radio>
          <b-form-radio value="0">
            Keep open-ended questions in real time assignments
          </b-form-radio>
        </b-form-radio-group>
      </b-form-group>
      <template #modal-footer>
        <b-button
          variant="primary"
          size="sm"
          class="float-right"
          @click="continueToCloneOrImport"
        >
          Submit
        </b-button>
      </template>
    </b-modal>
    <b-modal id="modal-shift-assignments"
             title="Shift Assignments"
             size="lg"
    >
      <p>
        After cloning this course, you can easily
      </p>
      <b-form-group
        label-cols-sm="3"
        label-cols-lg="2"
        label="Shift Dates"
        label-for="shift_dates"
      >
        <b-form-radio-group
          id="shift_dates"
          v-model="courseToImportForm.shift_dates"
          class="mt-2"
        >
          <b-form-radio value="1">
            Yes
          </b-form-radio>
          <b-form-radio value="0">
            No
          </b-form-radio>
        </b-form-radio-group>
      </b-form-group>
      <b-form-group
        v-if="courseToImportForm.shift_dates === '1'"
        label-cols-sm="4"
        label-cols-lg="3"
        label-for="available_from"
        label="New First Available On"
      >
        <b-form-row>
          <b-col lg="7">
            <b-form-datepicker
              id="available_from"
              v-model="courseToImportForm.due_date"
              required
              tabindex="0"
              :min="min"
              class="datepicker"
              :class="{ 'is-invalid': courseToImportForm.errors.has('due_date') }"
            />
            <has-error :form="courseToImportForm" field="due_date" />
          </b-col>
          <b-col>
            <vue-timepicker v-model="courseToImportForm.due_time"
                            format="h:mm A"
                            manual-input
                            :class="{ 'is-invalid': courseToImportForm.errors.has('due_time') }"
                            input-class="custom-timepicker-class"
                            @input="courseToImportForm.errors.clear('due_time')"
                            @shown="courseToImportForm.errors.clear('due_time')"
            >
              <template v-slot:icon>
                <b-icon-clock />
              </template>
            </vue-timepicker>
            <ErrorMessage :message="courseToImportForm.errors.get('due_time')" />
          </b-col>
        </b-form-row>
      </b-form-group>

      <template #modal-footer>
        <b-button
          size="sm"
          class="float-right"
          @click="$bvModal.hide('modal-shift-assignments')"
        >
          Cancel
        </b-button>
        <b-button
          variant="primary"
          size="sm"
          class="float-right"
          @click="checkForBeta"
        >
          Submit
        </b-button>
      </template>
    </b-modal>
    <b-modal
      id="modal-clone-beta"
      ref="modal"
      title="Clone Beta Course"
    >
      <p>
        This course is a Beta course. You can clone this as another tethered Beta course, using the current state of the
        associated Alpha course
        or you can clone this as an untethered course.
      </p>
      <b-form-group label="Clone the course"
                    label-cols-sm="5"
                    label-cols-lg="4"
                    label-for="clone-the-course-options"
      >
        <b-form-radio-group id="clone-the-course-options"
                            v-model="cloneCourseOption"
                            class="mt-2"
        >
          <b-form-radio name="clone-course-options" value="as-beta">
            as another Beta course
          </b-form-radio>
          <b-form-radio name="clone-course-options" value="untethered">
            an an untethered course
          </b-form-radio>
        </b-form-radio-group>
      </b-form-group>
      <template #modal-footer>
        <b-button
          size="sm"
          class="float-right"
          @click="$bvModal.hide('modal-clone-beta')"
        >
          Cancel
        </b-button>
        <b-button
          variant="primary"
          size="sm"
          class="float-right"
          @click="checkedForDiscussItOrClickerOrOpenEndedInRealTimeQuestions = false;clone(courseToClone)"
        >
          Submit
        </b-button>
      </template>
    </b-modal>

    <b-modal
      id="modal-import-course"
      ref="modal"
      title="Import Course"
      size="lg"
    >
      <div id="course_to_import">
        <v-select
          id="course-to-import"
          v-model="courseToImport"
          class="mb-2"
          :options="formattedImportableCourses"
          label="formatted_course"
          :reduce="option => option.course_id"
          placeholder="Enter a course or instructor name"
          @input="getImportCourseWarnings($event)"
        />
      </div>
      <div v-if="showFormativeMessage">
        <b-alert show variant="info">
          The course you are about to import is a formative course. The questions and solutions are already available to
          students
          without logging in.
        </b-alert>
      </div>
      <b-form-group
        v-if="showImportAsBeta"
        id="beta"
        label-cols-sm="4"
        label-cols-lg="3"
        label-for="beta"
      >
        <template v-slot:label>
          Import as Beta Course
          <span id="beta_course_tooltip">
            <b-icon class="text-muted" icon="question-circle" /></span>
          <b-tooltip target="beta_course_tooltip"
                     delay="250"
          >
            <ImportAsBetaText />
          </b-tooltip>
        </template>
        <b-form-radio-group v-model="courseToImportForm.import_as_beta" class="mt-2">
          <b-form-radio name="beta" value="1">
            Yes
          </b-form-radio>
          <b-form-radio name="beta" value="0">
            No
          </b-form-radio>
        </b-form-radio-group>
      </b-form-group>
      <b-form-group
        label-cols-sm="3"
        label-cols-lg="2"
      >
        <template #label>
          Auto-release
          <a id="explanation_of_auto_release"
             v-b-tooltip="'This course has auto-releases set for at least one assignment (when the assignment is shown, solutions are released, statistics can be viewed for students, and when scores are released). Auto-releases can always be changed at the assignment level after you import the course.'"
             href="#"
             aria-label="Explanation of auto-release"
          >
            <b-icon class="text-muted"
                    icon="question-circle"
            />
          </a>
        </template>
        <b-form-radio-group v-model="courseToImportForm.auto_releases" class="mt-2">
          <b-form-radio name="auto-releases" value="use existing">
            Use existing release dates
          </b-form-radio>
          <b-form-radio name="auto-releases" value="clear existing">
            Clear all existing release dates
          </b-form-radio>
        </b-form-radio-group>
      </b-form-group>
      <b-form-group
        label-cols-sm="3"
        label-cols-lg="2"
      >
        <template #label>
          Add to
          <a id="explanation_of_import_list_status"
             v-b-tooltip="'Put a course in your Sandbox if you are bringing it in to look through rather than to teach. It stays out of your Active courses, and you can move it at any time.'"
             href="#"
             aria-label="Explanation of where the imported course goes"
          >
            <b-icon class="text-muted"
                    icon="question-circle"
            />
          </a>
        </template>
        <b-form-radio-group v-model="courseToImportForm.list_status" class="mt-2">
          <b-form-radio name="import-list-status" value="active">
            My Active courses
          </b-form-radio>
          <b-form-radio name="import-list-status" value="sandbox">
            My Sandbox
          </b-form-radio>
        </b-form-radio-group>
      </b-form-group>
      <template #modal-footer>
        <b-button
          size="sm"
          class="float-right"
          @click="$bvModal.hide('modal-import-course')"
        >
          Cancel
        </b-button>
        <b-button
          variant="primary"
          size="sm"
          class="float-right"
          :disabled="disableYesImportCourse || importingCourse"
          @click="checkedForDiscussItOrClickerOrOpenEndedInRealTimeQuestions=false;handleImportCourse()"
        >
          Yes, import course!
        </b-button>
      </template>
    </b-modal>
    <PageTitle v-if="canViewCourses"
               :consult-insight-url="'https://commons.libretexts.org/insight/course-properties-overview'"
               title="My Courses"
    >
      <template #actions>
        <!-- the page itself says these are courses, so the buttons stay short (same as the assignments page) -->
        <b-button v-if="user && [2,5].includes(user.role)"
                  v-b-tooltip.hover.bottom="'Create a new course'"
                  size="sm"
                  variant="primary"
                  aria-label="Add course"
                  @click="$bvModal.show('modal-course-details')"
        >
          Add
        </b-button>
        <b-button v-if="user && [2,5].includes(user.role)"
                  v-b-tooltip.hover.bottom="'Import a course, such as one from the Commons or another instructor'"
                  class="ml-1"
                  size="sm"
                  variant="primary"
                  aria-label="Import course"
                  @click="initImportCourse"
        >
          Import
        </b-button>
        <b-button v-if="user && user.role === 4"
                  v-b-modal.modal-course-grader-access-code
                  v-b-tooltip.hover.bottom="'Join a course as a grader using the access code from the instructor'"
                  size="sm"
                  variant="primary"
                  aria-label="Add course as a grader"
        >
          Add
        </b-button>
      </template>
    </PageTitle>

    <b-modal
      id="modal-course-details"
      ref="modal"
      size="lg"
      :no-close-on-backdrop="true"
      @hidden="resetModalForms"
    >
      <template #modal-header>
        <div class="d-flex align-items-center w-100">
          <h5 class="modal-title mb-0 mr-1">
            Course Details
          </h5>
          <ConsultInsight
            :url="'https://commons.libretexts.org/insight/adapt-course-properties---general-information'"
            class="mr-2"
          />
          <button type="button"
                  class="close ml-auto"
                  aria-label="Close"
                  @click="$bvModal.hide('modal-course-details')"
          >
            <span aria-hidden="true">&times;</span>
          </button>
        </div>
      </template>
      <CourseForm :form="newCourseForm" />
      <template #modal-footer>
        <b-button
          size="sm"
          class="float-right"
          @click="$bvModal.hide('modal-course-details')"
        >
          Cancel
        </b-button>
        <b-button
          size="sm"
          variant="primary"
          class="float-right"
          @click="createCourse"
        >
          Save
        </b-button>
      </template>
    </b-modal>
    <b-modal
      id="modal-cannot-delete-course-with-at-least-one-tethered-beta-course"
      ref="cannotDeleteCourseWithTetheredBetaCourse"
      title="Cannot Delete Course"
      size="sm"
      hide-footer
    >
      <p>
        This is an Alpha course with at least one Beta course so it cannot be deleted. You can always hide this
        course from your students.
      </p>
    </b-modal>
    <b-modal
      id="modal-delete-course"
      ref="modal"
      :title="`Confirm Delete ${courseName}`"
      size="lg"
      @hidden="resetModalForms"
    >
      <b-form ref="form">
        <b-alert show variant="danger">
          <span class="font-weight-bold">Once a course is deleted, it can not be retrieved!</span>
        </b-alert>
        <p>By deleting the course <strong>{{ courseName }}</strong>, you will also delete:</p>
        <ol>
          <li>All assignments associated with the course</li>
          <li>All submitted student responses</li>
          <li>All student scores</li>
        </ol>
        <RequiredText :plural="false" />
        <b-form-group
          label-cols-sm="1"
          label-cols-lg="2"
          label-for="Confirmation"
        >
          <template v-slot:label>
            Confirmation*
          </template>
          <b-form-input
            id="confirmation"
            v-model="deleteCourseForm.confirmation"
            class="col-8"
            required
            placeholder="Please enter the name of the course."
            type="text"
            :class="{ 'is-invalid': deleteCourseForm.errors.has('confirmation') }"
            @keydown="deleteCourseForm.errors.clear('confirmation')"
          />
          <has-error :form="deleteCourseForm" field="confirmation" />
        </b-form-group>
      </b-form>
      <template #modal-footer>
        <b-button
          size="sm"
          class="float-right"
          @click="$bvModal.hide('modal-delete-course')"
        >
          Cancel
        </b-button>
        <b-button
          variant="primary"
          size="sm"
          class="float-right"
          :disabled="processingDeletingCourse"
          @click="handleDeleteCourse"
        >
          <span v-if="!processingDeletingCourse">Yes, delete course!</span>
          <span v-if="processingDeletingCourse"><b-spinner small type="grow" />
            Deleting Course...
          </span>
        </b-button>
      </template>
    </b-modal>

    <b-modal
      id="modal-show-course-warning"
      ref="modal"
      ok-title="I understand"
      title="Verify your course start and end dates"
    >
      <p>
        You are about to unhide this course. Please verify the start and end dates of this course as
        being accurate.
      </p>
      <p class="font-weight-bold">
        Students will not be able to enroll in the course outside of the course dates.
      </p>
      <template #modal-footer>
        <b-button
          variant="primary"
          size="sm"
          class="float-right"
          @click="submitShowCourse();$bvModal.hide('modal-show-course-warning');"
        >
          I understand
        </b-button>
      </template>
    </b-modal>
    <b-modal
      id="modal-course-grader-access-code"
      ref="modal"
      ok-title="Submit"
      title="Enroll as Grader"
      @ok="submitAddGraderToCourse"
    >
      <b-form ref="form">
        <p>To become a course grader, please provide the course access code given to you by your instructor.</p>
        <b-form-group
          id="access_code"
          label-cols-sm="4"
          label-cols-lg="3"
          label="Access Code"
          label-for="access_code"
        >
          <b-form-input
            id="access_code"
            v-model="graderForm.access_code"
            type="text"
            :class="{ 'is-invalid': graderForm.errors.has('access_code') }"
            @keydown="graderForm.errors.clear('access_code')"
          />
          <has-error :form="graderForm" field="access_code" />
        </b-form-group>
      </b-form>
    </b-modal>

    <div v-if="hasCourses">
      <div v-if="user.role === 2 && hasBetaCourses && showBetaCourseDatesWarning">
        <b-alert variant="info" :show="true">
          <p>
            <span class="font-weight-bold">
              You currently have at least one Beta course.  Double check that the course
              dates are accurate as ADAPT uses this information to tether the Alpha assignments to your Beta assignments.
            </span>
          </p>
          <b-button size="sm" variant="info" @click="doNotShowBetaCourseDatesWarnings()">
            Don't Show This Again
          </b-button>
        </b-alert>
      </div>
      <div v-if="canSortIntoLists" class="d-flex align-items-center flex-wrap mb-2">
        <!-- a course dragged by its handle can be dropped on another list's tab to move it there -->
        <ul class="nav nav-tabs flex-grow-1 course-list-tabs" aria-label="Which courses to show">
          <li v-for="list in courseLists"
              :key="list.status"
              class="nav-item"
          >
            <a href="#"
               class="nav-link"
               :class="{
                 active: listStatus === list.status,
                 'course-list-drop-target': draggedCourse && list.status !== courseListStatus(draggedCourse),
                 'course-list-drop-over': draggedCourse && dropOverStatus === list.status && list.status !== courseListStatus(draggedCourse)
               }"
               :aria-current="listStatus === list.status ? 'page' : null"
               :data-list-status="list.status"
               @click.prevent="listStatus = list.status"
               @dragenter="courseDragOver($event, list.status)"
               @dragover="courseDragOver($event, list.status)"
               @dragleave="courseDragLeave(list.status)"
               @drop="courseDrop($event, list.status)"
            >
              {{ list.label }}
              <b-badge :variant="listStatus === list.status ? 'primary' : 'light'" class="ml-1">
                {{ courseCounts[list.status] }}
              </b-badge>
            </a>
          </li>
        </ul>
        <a id="course_lists_explanation"
           v-b-tooltip="courseListsTooltip"
           href="#"
           class="ml-2"
           aria-label="Explanation of Active, Sandbox and Archived courses"
           @click.prevent
        ><b-icon class="text-muted" icon="question-circle" /></a>
      </div>
      <div v-if="canSortIntoLists && !visibleCourses.length" class="mt-3">
        <b-alert show variant="info">
          <span v-if="listStatus === 'active'">
            You have no active courses. Courses in your Sandbox or Archived courses can be moved back here with
            the <b-icon icon="archive" /> button.
          </span>
          <span v-else-if="listStatus === 'sandbox'">
            Your Sandbox is empty. When you import a course just to look through it, choose "My Sandbox" so it stays out
            of your Active courses.
          </span>
          <span v-else>
            You have no archived courses. Archive a course you are done with using the <b-icon icon="archive" /> button;
            it stays available here and nothing changes for your students.
          </span>
        </b-alert>
      </div>
      <div v-show="!canSortIntoLists || visibleCourses.length" class="table-responsive">
        <table class="table table-striped courses-table" aria-label="Course List">
          <thead>
          <tr>
            <th scope="col">
              Name
            </th>
            <th v-if="[2,4].includes(user.role)" style="width:100px">
                <span v-show="user.role === 2">
                  Shown <a id="course_shown"
                           v-b-tooltip="showCourseShownTooltip"
                           href="#"
                           aria-label="Toggle courses shown"
                ><b-icon class="text-muted"
                         icon="question-circle"
                /></a></span>
              <span v-show="user.role === 4">
                  Sections
                </span>
            </th>
            <th v-if="[2,4].includes(user.role)">
              Term
            </th>
            <th :style="[2,4].includes(user.role) ? 'width:145px' : ''">
              Actions
            </th>
          </tr>
          </thead>
          <tbody is="draggable" v-model="visibleCourses" tag="tbody"
                 :options="{disabled : user.role === 4, handle: '.handle'}"
                 @start="courseDragStart"
                 @end="courseDragEnd"
          >
          <tr v-for="course in visibleCourses"
              :key="course.id"
              :style="!course.shown && user.role === 2 ? 'background: #ffe8e7' : ''"
          >
            <th scope="row">
              <div class="mb-0">
                <b-icon v-if="user.role === 2" icon="list" class="handle" />
                <span v-show="parseInt(course.alpha) === 1"
                      :id="getTooltipTarget('alphaCourse',course.id)"
                      class="text-muted"
                >&alpha; </span>
                <b-tooltip :target="getTooltipTarget('alphaCourse',course.id)"
                           delay="500"
                >
                  This course is an Alpha course. Adding/removing assignments or assessments from this
                  course will be directly reflected in the associated Beta courses.
                </b-tooltip>
                <span v-if="course.is_co_instructor">
                    <b-tooltip :target="getTooltipTarget('coInstructor',course.id)"
                               delay="500"
                    >
                      You are a co-instructor in this course. The main instructor is {{ course.main_instructor_name }}.
                    </b-tooltip>
                    <font-awesome-icon :id="getTooltipTarget('coInstructor',course.id)"
                                       :icon="coInstructorIcon"
                                       class="text-muted"
                    />
                  </span>
                <span v-show="parseInt(course.is_beta_course) === 1"
                      :id="getTooltipTarget('betaCourse',course.id)"
                      class="text-muted"
                >&beta; </span>
                <b-tooltip :target="getTooltipTarget('betaCourse',course.id)"
                           delay="500"
                >
                  This course is a Beta course. Since it is tethered to an Alpha course, assignments/assessments which
                  are
                  added/removed in the Alpha course will be directly reflected in this course.
                </b-tooltip>
                <span v-if="parseInt(course.lms) === 1 || course.lms_course_id"
                      :id="getTooltipTarget('canvasLinked',course.id)"
                      tabindex="0"
                      :aria-label="course.lms_course_id
                        ? `${course.name} is linked to the Canvas course ${course.lms_course_name || ''}`
                        : (parseInt(course.has_lti_linked_assignments) === 1
                          ? `${course.name} has assignments linked to Canvas one at a time`
                          : `${course.name} isn't linked to an LMS course yet`)"
                ><font-awesome-icon :icon="linkIcon"
                                    :class="course.lms_course_id ? 'text-success' : (parseInt(course.has_lti_linked_assignments) === 1 ? 'text-primary' : 'dark-red')"
                /> </span>
                <b-tooltip v-if="parseInt(course.lms) === 1 || course.lms_course_id"
                           :target="getTooltipTarget('canvasLinked',course.id)"
                           triggers="hover focus"
                           delay="500"
                >
                  <span v-if="course.lms_course_id">
                    This course is linked to the Canvas course
                    <strong v-if="course.lms_course_name">{{ course.lms_course_name }}</strong><span v-else>(name not known yet: open the course's properties to look it up)</span>.
                    <template v-if="course.canvas_sync_shown">
                      <span v-if="parseInt(course.lms_sync_enabled) === 1">The Canvas sync is on.</span>
                      <span v-else>The Canvas sync is off.</span>
                    </template>
                  </span>
                  <span v-else-if="parseInt(course.has_lti_linked_assignments) === 1">
                    This course's assignments are linked to your LMS one at a time<span v-if="course.lms_course_name">
                      (in <strong>{{ course.lms_course_name }}</strong>)</span>, so students can open them there and
                    their scores are sent back.<span v-if="course.canvas_sync_shown"> If your school has connected ADAPT
                      to Canvas through the Canvas API, you can also link the whole course in Course Properties to use
                      the two-way Canvas sync.</span>
                  </span>
                  <span v-else>
                    This course is set up for your LMS, but none of its assignments are linked to it yet.
                  </span>
                </b-tooltip>
                <a :href="`/instructors/courses/${course.id}/assignments`">{{ course.name }}</a>
              </div>
            </th>

            <td v-if="[2,4].includes(user.role)">
                <span v-if="user.role === 2">
                  <toggle-button
                    tabindex="0"
                    :width="57"
                    :value="Boolean(course.shown)"
                    :aria-checked="Boolean(course.shown)"
                    :aria-label="Boolean(course.shown) ? `${course.name} shown` : `${course.name} not shown`"
                    :sync="true"
                    :font-size="14"
                    :margin="4"
                    :color="toggleColors"
                    :labels="{checked: 'Yes', unchecked: 'No'}"
                    @change="showCourseWarning(course)"
                  />
                </span>
              <span v-if="user.role === 4">
                  {{ course.sections }}
                </span>
            </td>
            <td v-if="[2,4].includes(user.role)">
              {{ course.term }}
            </td>
            <td>
              <div class="mb-0">
                  <span v-if="[2,4].includes(user.role)" class="pr-1">
                    <b-tooltip :target="getTooltipTarget('gradebook',course.id)"
                               delay="500"
                               triggers="hover focus"
                    >
                      Gradebook
                    </b-tooltip>
                    <a :id="getTooltipTarget('gradebook',course.id)"
                       href=""
                       @click.prevent="showGradebook(course.id)"
                    >
                      <b-icon class="text-muted"
                              icon="file-spreadsheet"
                              :aria-label="`Gradebook for ${course.name}`"
                      />
                    </a>
                  </span>
                <span v-if="user && [2,5].includes(user.role)">
                    <span class="pr-1">
                      <b-tooltip :target="getTooltipTarget('properties',course.id)"
                                 delay="500"
                                 triggers="hover focus"
                      >
                        Course Properties
                      </b-tooltip>
                      <a :id="getTooltipTarget('properties',course.id)"
                         href=""
                         @click.prevent="getProperties(course)"
                      >
                        <b-icon class="text-muted"
                                icon="gear"
                                :aria-label="`Course properties for ${course.name}`"
                        />
                      </a>
                    </span>
                    <span class="pr-1">
                      <a :id="getTooltipTarget('clone',course.id)"
                         href=""
                         @click.prevent="initCloneCourse(course)"
                      >
                        <font-awesome-icon
                          class="text-muted"
                          :icon="copyIcon"
                          :aria-label="`Clone ${course.name}`"
                        />
                      </a>
                      <b-tooltip :target="getTooltipTarget('clone',course.id)"
                                 delay="500"
                      >
                        Clone {{ course.name }}
                      </b-tooltip>
                    </span>

                    <span class="pr-1">
                      <b-dropdown :id="getTooltipTarget('moveCourse',course.id)"
                                  variant="link"
                                  size="sm"
                                  no-caret
                                  boundary="window"
                                  toggle-class="p-0 border-0 align-baseline"
                                  class="move-course-dropdown"
                      >
                        <template #button-content>
                          <b-icon class="text-muted"
                                  icon="archive"
                                  :aria-label="`Move ${course.name} to another list`"
                          />
                        </template>
                        <b-dropdown-header>Move to</b-dropdown-header>
                        <b-dropdown-item v-for="list in courseLists.filter(list => list.status !== courseListStatus(course))"
                                         :key="list.status"
                                         @click="moveCourse(course, list.status)"
                        >
                          {{ list.label }}
                        </b-dropdown-item>
                      </b-dropdown>
                    </span>

                    <b-tooltip :target="getTooltipTarget('deleteCourse',course.id)"
                               delay="500"
                               triggers="hover focus"
                    >
                      Delete Course
                    </b-tooltip>
                    <a :id="getTooltipTarget('deleteCourse',course.id)"
                       href=""
                       @click.prevent="deleteCourse(course)"
                    >
                      <b-icon class="text-muted"
                              icon="trash"
                              :aria-label="`Delete ${course.name}`"
                      />
                    </a>

                  </span>
              </div>
            </td>
          </tr>
          </tbody>
        </table>
      </div>
    </div>
    <div v-else>
      <br>
      <div class="mt-4">
        <b-alert :show="showNoCoursesAlert" variant="warning">
          <a href="#" class="alert-link">You currently have no
            courses.
          </a>
        </b-alert>
      </div>
    </div>
  </div>
</template>

<script>
import axios from 'axios'
import { mapGetters } from 'vuex'
import { getTooltipTarget, initTooltips } from '~/helpers/Tooptips'
import CourseForm from '~/components/CourseForm'
import Form from 'vform'
import { fixInvalid } from '~/helpers/accessibility/FixInvalid'
import { ToggleButton } from 'vue-js-toggle-button'
import ImportAsBetaText from '~/components/ImportAsBetaText'
import AllFormErrors from '~/components/AllFormErrors'
import draggable from 'vuedraggable'
import { faCopy } from '@fortawesome/free-regular-svg-icons'
import { faUsers, faLink } from '@fortawesome/free-solid-svg-icons'
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { isMobile } from '~/helpers/mobileCheck'
import ImportingCourseModal from '~/components/ImportingCourseModal.vue'
import VueTimepicker from 'vue2-timepicker'
import 'vue2-timepicker/dist/VueTimepicker.css'
import ErrorMessage from '~/components/ErrorMessage.vue'
import { initCentrifuge } from '~/helpers/Centrifuge'
import ConsultInsight from '../../components/ConsultInsight.vue'

export default {
  components: {
    ConsultInsight,
    ErrorMessage,
    VueTimepicker,
    ImportingCourseModal,
    CourseForm,
    ToggleButton,
    FontAwesomeIcon,
    ImportAsBetaText,
    AllFormErrors,
    draggable
  },
  middleware: 'auth',
  data: () => ({
    openEndedQuestionsInRealTimeAssignmentExist: false,
    coInstructorIcon: faUsers,
    linkIcon: faLink,
    discussItQuestionsExist: false,
    clickerQuestionsExist: false,
    importType: '',
    resetDiscussItSettingsToDefault: '1',
    resetClickerSettingsToDefault: '1',
    removeOpenEndedQuestionsFromRealTimeAssignments: '1',
    checkedForDiscussItOrClickerOrOpenEndedInRealTimeQuestions: false,
    centrifuge: {},
    importedCourse: { name: '', id: 0 },
    importingCourseMessage: {},
    showFormativeMessage: false,
    timeZones: [],
    form: new Form({
      time_zone: ''
    }),
    cloneCourseOption: null,
    courseToClone: {},
    copyIcon: faCopy,
    processingDeletingCourse: false,
    deleteCourseForm: new Form({
      confirmation: ''
    }),
    courseName: '',
    importingCourse: false,
    toggleColors: window.config.toggleColors,
    currentOrderedCourses: [],
    allFormErrors: [],
    showBetaCourseDatesWarning: true,
    hasBetaCourses: false,
    disableYesImportCourse: true,
    importAsBeta: 0,
    showImportAsBeta: false,
    formattedImportableCourses: [],
    importableCourses: [],
    courseToImport: null,
    showCourseShownTooltip: {
      fallbackPlacement: ['right'],
      placement: 'right',
      title: 'Show or hide a course on the student\'s homepage.  If you are embedding assignments, please show/hide individual assignments; hiding the course won\'t hide the individually embedded assignments.'
    },
    fields: [],
    courses: [],
    course: null,
    hasCourses: false,
    courseId: false, // if there's a courseId if it's an update
    showNoCoursesAlert: false,
    canViewCourses: false,
    modalHidden: false,
    min: '',
    graderForm: new Form({
      access_code: ''
    }),
    courseToImportForm: new Form({
      import_as_beta: 0,
      shift_dates: '',
      due_date: '',
      due_time: '',
      auto_releases: 'use existing',
      list_status: 'active'
    }),
    listStatus: 'active',
    draggedCourse: null,
    dropOverStatus: '',
    droppedOnStatus: '',
    coursesBeforeDrag: [],
    courseLists: [
      { status: 'active', label: 'Active' },
      { status: 'sandbox', label: 'Sandbox' },
      { status: 'archived', label: 'Archived' }
    ],
    courseListsTooltip: {
      fallbackPlacement: ['left'],
      placement: 'left',
      title: 'Active: the courses you are working with. Sandbox: courses you brought in to look through rather than to teach. Archived: courses you are done with. To move a course, drag it by its handle onto a tab, or use its archive button. Moving a course only changes your own My Courses page; it doesn\'t change what students (or your co-instructors) see. To hide a course from students, use Shown.'
    },
    newCourseForm: new Form({
      school: '',
      name: '',
      beta: '0',
      alpha: '0',
      term: 'N/A',
      lms: '0',
      grade_passback: 'automatic',
      public_description: '',
      private_description: '',
      section: 'Main',
      crn: '1',
      start_date: '',
      end_date: '',
      public: '0',
      whitelisted_domains: [],
      anonymous_users: '0',
      formative: '0'
    })
  }),
  computed: {
    ...mapGetters({
      user: 'auth/user'
    }),
    canSortIntoLists () {
      return Boolean(this.user) && [2, 5].includes(this.user.role)
    },
    courseCounts () {
      const counts = { active: 0, sandbox: 0, archived: 0 }
      for (const course of this.courses) {
        counts[this.courseListStatus(course)]++
      }
      return counts
    },
    visibleCourses: {
      get () {
        return this.canSortIntoLists
          ? this.courses.filter(course => this.courseListStatus(course) === this.listStatus)
          : this.courses
      },
      // dragging reorders only the courses in the current list: put them back into the same slots of the full list
      // so the courses in the other lists keep their places
      set (reorderedVisibleCourses) {
        if (!this.canSortIntoLists) {
          this.courses = reorderedVisibleCourses
          return
        }
        const reordered = [...reorderedVisibleCourses]
        this.courses = this.courses.map(course => this.courseListStatus(course) === this.listStatus
          ? reordered.shift()
          : course)
      }
    }
  },
  watch: {
    courseToImport (newValue, oldValue) {
      if (newValue !== oldValue) {
        this.courseToImportForm.import_as_beta = 0
        this.courseToImportForm.auto_releases = false
        this.showImportAsBeta = false
        this.disableYesImportCourse = true
      }
    }
  },
  beforeDestroy () {
    window.removeEventListener('keydown', this.quickSave)
    window.removeEventListener('keydown', this.forceImportModalClose)
    try {
      if (this.centrifuge) {
        this.centrifuge.disconnect()
      }
    } catch (error) {
      // won't be a function for all the other ones that haven't been defined on the page
    }
  },
  mounted () {
    if (this.user.role === 3) {
      this.$router.push({ name: 'students.courses.index' })
      return
    }
    window.addEventListener('keydown', this.quickSave)
    window.addEventListener('keydown', this.forceImportModalClose)
    this.getCourses()
    this.getLastCourseSchool()

    let atIndex = this.user.email.indexOf('@')
    let domain = this.user.email.slice(atIndex + 1)
    this.newCourseForm.whitelisted_domains = [domain]
    this.getTooltipTarget = getTooltipTarget
    initTooltips(this)
    this.fields = (this.user.role === 2)
      ? [{
        key: 'name',
        label: 'Name',
        sortable: true
      },
        'shown',
        {
          key: 'start_date',
          sortable: true
        },
        {
          key: 'end_date',
          sortable: true
        },
        'actions'
      ]
      : [{
        key: 'name',
        label: 'Name',
        sortable: true
      },
        'sections',
        {
          key: 'start_date',
          sortable: true
        },
        {
          key: 'end_date',
          sortable: true
        },
        'actions'
      ]
  },
  methods: {
    initCentrifuge,
    courseListStatus (course) {
      return ['active', 'sandbox', 'archived'].includes(course.list_status) ? course.list_status : 'active'
    },
    // dragging a course by its handle: dropped on a row it reorders the list as before; dropped on another list's tab
    // it moves the course there and the order stays as it was
    courseDragStart (event) {
      this.draggedCourse = this.visibleCourses[event.oldIndex] || null
      this.dropOverStatus = ''
      this.droppedOnStatus = ''
      this.coursesBeforeDrag = [...this.courses]
    },
    canDropOn (status) {
      return this.draggedCourse && status !== this.courseListStatus(this.draggedCourse)
    },
    courseDragOver (event, status) {
      if (!this.canDropOn(status)) {
        return
      }
      event.preventDefault()
      if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'move'
      }
      this.dropOverStatus = status
    },
    courseDragLeave (status) {
      if (this.dropOverStatus === status) {
        this.dropOverStatus = ''
      }
    },
    courseDrop (event, status) {
      if (!this.canDropOn(status)) {
        return
      }
      event.preventDefault()
      this.droppedOnStatus = status
    },
    async courseDragEnd () {
      const course = this.draggedCourse
      const status = this.droppedOnStatus
      this.draggedCourse = null
      this.dropOverStatus = ''
      this.droppedOnStatus = ''
      if (course && status) {
        // the rows may have shuffled on the way to the tab: put them back before moving the course
        this.courses = this.coursesBeforeDrag
        await this.moveCourse(course, status)
        return
      }
      await this.saveNewOrder()
    },
    async moveCourse (course, status) {
      try {
        const { data } = await axios.patch(`/api/course-orders/${course.id}/status`, { status })
        this.$noty[data.type](data.message)
        if (data.type === 'success') {
          course.list_status = status
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    isMobile,
    async continueToCloneOrImport () {
      this.checkedForDiscussItOrClickerOrOpenEndedInRealTimeQuestions = true
      this.$bvModal.hide('modal-discuss-it-or-clicker-or-open-ended-in-realtime-questions-exist')
      this.importType === 'clone'
        ? await this.clone(this.courseToClone)
        : await this.handleImportCourse()
    },
    forceImportModalClose (event) {
      if (event.key === 'Escape') {
        this.$bvModal.hide('modal-import-course')
      }
    },
    quickSave (event) {
      if (event.ctrlKey && event.key === 'S') {
        this.createCourse()
      }
    },
    initCloneCourse (course) {
      // no longer do the shift assignment modal
      this.importType = 'clone'
      this.courseToClone = course
      this.cloneCourseOption = null
      this.checkForBeta()
    },
    checkForBeta () {
      this.checkedForDiscussItOrClickerOrOpenEndedInRealTimeQuestions = false
      if (this.courseToClone.is_beta_course) {
        this.cloneCourseOption = 'as-beta'
        this.$bvModal.show('modal-clone-beta')
      } else {
        this.clone(this.courseToClone)
      }
    },
    async getAlphaCourseFromBetaCourse (course) {
      try {
        const { data } = await axios.get(`/api/beta-courses/get-alpha-course-from-beta-course/${course.id}`)
        if (data.type === 'error') {
          this.$noty.error(data.message)
          return false
        }
        return data.alpha_course
      } catch (error) {
        this.$noty.error(error.message)
      }
      return false
    },
    async checkForDiscussItClickerOrOpenEndedQuestionsInRealTimeAssignment (course, importType) {
      try {
        const { data } = await axios.get(`/api/assignment-sync-question/discuss-it-clicker-or-open-ended-questions-by-course-or-assignment/course/${course.id}`)
        if (data.type === 'success') {
          this.resetClickerSettingsToDefault = '0'
          this.resetDiscussItSettingsToDefault = '0'
          this.removeOpenEndedQuestionsFromRealTimeAssignments = '0'
          this.discussItQuestionsExist = data.discuss_it_questions_exist
          if (this.discussItQuestionsExist) {
            this.resetDiscussItSettingsToDefault = '1'
          }
          this.clickerQuestionsExist = data.clicker_questions_exist
          if (this.clickerQuestionsExist) {
            this.resetClickerSettingsToDefault = '1'
          }
          this.openEndedQuestionsInRealTimeAssignmentExist = data.open_ended_questions_in_real_time_assignment_exist
          if (this.openEndedQuestionsInRealTimeAssignmentExist) {
            this.removeOpenEndedQuestionsFromRealTimeAssignments = '1'
          }
          if (this.discussItQuestionsExist || this.clickerQuestionsExist || this.openEndedQuestionsInRealTimeAssignmentExist) {
            this.$bvModal.show('modal-discuss-it-or-clicker-or-open-ended-in-realtime-questions-exist')
          } else {
            this.checkedForDiscussItOrClickerOrOpenEndedInRealTimeQuestions = true
            this.importType = importType
            this.importType === 'clone' ? await this.clone(course) : await this.handleImportCourse()
          }
        } else {
          this.$noty.error(data.message)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async clone (course) {
      if (!this.checkedForDiscussItOrClickerOrOpenEndedInRealTimeQuestions) {
        this.courseToClone = course
        this.resetDiscussItSettingsToDefault = '1'
        await this.checkForDiscussItClickerOrOpenEndedQuestionsInRealTimeAssignment(course, 'clone')
        return
      }
      this.courseToImportForm.action = 'clone'
      this.courseToImportForm.list_status = 'active'
      if (this.cloneCourseOption === 'as-beta') {
        course = await this.getAlphaCourseFromBetaCourse(course)
        this.$bvModal.hide('modal-clone-beta')
        if (!course) {
          return false
        }
        this.courseToImportForm.import_as_beta = true
      }
      this.centrifuge = await this.initCentrifuge()
      const sub = this.centrifuge.newSubscription(`import-copy-course-${this.user.id}`)
      const courseImportedCopied = this.courseImportedCopied
      sub.on('publication', function (ctx) {
        console.log(ctx)
        courseImportedCopied(ctx)
      }).subscribe()
      this.importingCourse = true
      this.importedCourse = {
        name: course.name,
        id: course.id
      }
      this.courseToImportForm.reset_discuss_it_settings_to_default = +this.resetDiscussItSettingsToDefault === 1
      this.courseToImportForm.reset_clicker_settings_to_default = +this.resetClickerSettingsToDefault === 1
      this.courseToImportForm.remove_open_ended_questions_from_real_time_assignments = +this.removeOpenEndedQuestionsFromRealTimeAssignments === 1

      try {
        const { data } = await this.courseToImportForm.post(`/api/courses/import/${course.id}`)
        this.$bvModal.hide('modal-clone-beta')
        if (data.type === 'error') {
          this.importingCourse = false
          this.$noty.error(data.message)
          return false
        }
        this.$bvModal.hide('modal-shift-assignments')
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
        }
        this.importingCourse = false
      }
      if (this.importingCourse) {
        this.$bvModal.hide('modal-clone-beta')
        this.$bvModal.show(`modal-importing-course-${course.id}`)
      }
    },
    async saveNewOrder () {
      let orderedCourses = []
      for (let i = 0; i < this.courses.length; i++) {
        orderedCourses.push(this.courses[i].id)
      }

      let noChange = true
      for (let i = 0; i < this.currentOrderedCourses.length; i++) {
        if (this.currentOrderedCourses[i] !== this.courses[i]) {
          noChange = false
        }
      }
      if (noChange) {
        return false
      }
      try {
        const { data } = await axios.patch(`/api/course-orders`, { ordered_courses: orderedCourses })
        this.$noty[data.type](data.message)

        if (data.type === 'success') {
          for (let i = 0; i < this.courses.length; i++) {
            this.courses[i].order = i + 1
          }
          this.currentOrderedCourses = this.courses
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async doNotShowBetaCourseDatesWarnings () {
      try {
        const { data } = await axios.post(`/api/beta-courses/do-not-show-beta-course-dates-warning`)
        if (data.type === 'error') {
          this.$noty.error(data.message)

          return false
        }
        this.showBetaCourseDatesWarning = false
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async getImportCourseWarnings (courseId) {
      this.importAsBeta = 0
      this.showFormativeMessage = false
      if (!courseId) {
        return false
      }
      try {
        const { data } = await axios.get(`/api/courses/warnings/${courseId}`)
        if (data.type === 'error') {
          this.$noty.error(data.message)
          return false
        }
        this.showFormativeMessage = Boolean(data.formative)
        if (data.alpha === 1 && this.user.email !== 'commons@libertexts.org') {
          this.showImportAsBeta = true
        }
        if (data.has_auto_releases) {
          this.courseToImportForm.auto_releases = 'use existing'
        }
        this.disableYesImportCourse = false
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async getLastCourseSchool () {
      try {
        const { data } = await axios.get(`/api/courses/last-school`)
        if (data.type !== 'success') {
          this.$noty.error(data.message)

          return false
        }
        this.newCourseForm.school = data.last_school_name
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async courseImportedCopied (ctx) {
      console.log(ctx)
      this.importingCourseMessage = ctx.data
      this.importingCourse = false
      await this.getCourses()
    },
    async initImportCourse () {
      this.importType = 'import'
      this.disableYesImportCourse = true
      this.importAsBeta = 0
      this.showImportAsBeta = false
      try {
        const { data } = await axios.get(`/api/courses/importable`)
        if (data.type === 'error') {
          this.$noty.error(data.message)

          return false
        }
        this.importableCourses = data.importable_courses
        this.formattedImportableCourses = data.importable_courses.map(course => ({
          course_id: course.course_id,
          formatted_course: course.formatted_course
        }))
        this.courseToImport = null
        this.courseToImportForm.list_status = 'active'
        this.$bvModal.show('modal-import-course')
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    getFormattedCourseName (courseId) {
      const found = this.importableCourses.find(course => course.course_id === courseId)
      return found ? found.formatted_course : ''
    },
    async handleImportCourse () {
      if (!this.checkedForDiscussItOrClickerOrOpenEndedInRealTimeQuestions) {
        this.resetDiscussItSettingsToDefault = '0'
        this.resetClickerSettingsToDefault = '0'
        this.removeOpenEndedQuestionsFromRealTimeAssignments = '0'
        await this.checkForDiscussItClickerOrOpenEndedQuestionsInRealTimeAssignment({ id: this.courseToImport }, 'import')
        return
      }
      this.centrifuge = await initCentrifuge()
      const sub = this.centrifuge.newSubscription(`import-copy-course-${this.user.id}`)
      const courseImportedCopied = this.courseImportedCopied
      sub.on('publication', function (ctx) {
        courseImportedCopied(ctx)
      }).subscribe()
      this.importingCourse = true
      try {
        const IdOfCourseToImport = this.courseToImport
        this.courseToImportForm.action = 'import'
        this.importedCourse = { name: this.getFormattedCourseName(IdOfCourseToImport), id: IdOfCourseToImport }
        this.courseToImportForm.reset_discuss_it_settings_to_default = +this.resetDiscussItSettingsToDefault === 1
        this.courseToImportForm.reset_clicker_settings_to_default = +this.resetClickerSettingsToDefault === 1
        this.courseToImportForm.remove_open_ended_questions_from_real_time_assignments = +this.removeOpenEndedQuestionsFromRealTimeAssignments === 1

        const { data } = await this.courseToImportForm.post(`/api/courses/import/${IdOfCourseToImport}`)
        this.courseToImport = null
        if (data.type === 'error') {
          this.$noty.error(data.message)
          this.importingCourse = false
          return false
        }
        this.$bvModal.hide('modal-import-course')
        this.$bvModal.show(`modal-importing-course-${IdOfCourseToImport}`)
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
          this.importingCourse = false
        }
      }
      this.courseToImport = null
    },
    showCourseWarning (course) {
      this.course = course
      this.course.shown || this.user.email === 'commons@libretexts.org'
        ? this.submitShowCourse()
        : this.$bvModal.show('modal-show-course-warning')
    },
    async submitShowCourse () {
      try {
        const { data } = await axios.patch(`/api/courses/${this.course.id}/show-course/${Number(this.course.shown)}`)
        this.$noty[data.type](data.message)

        if (data.type === 'error') {
          return false
        }
        this.course.shown = !this.course.shown
        this.course.access_code = data.course_access_code
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async submitAddGraderToCourse (bvModalEvt) {
      bvModalEvt.preventDefault()
      try {
        const { data } = await this.graderForm.post('/api/graders')
        this.$noty[data.type](data.message)

        if (data.type === 'success') {
          this.resetAll('modal-course-grader-access-code')
        }
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
        }
      }
    },
    async createCourse () {
      try {
        const { data } = await this.newCourseForm.post('/api/courses')
        this.$noty[data.type](data.message)

        this.resetAll('modal-course-details')
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
        } else {
          this.$nextTick(() => fixInvalid())
          this.allFormErrors = this.newCourseForm.errors.flatten()
          this.$bvModal.show('modal-form-errors-course')
        }
      }
    },
    getProperties (course) {
      this.$router.push(`/instructors/courses/${course.id}/properties`)
    },
    showGradebook (courseId) {
      this.$router.push(`/courses/${courseId}/gradebook`)
    },
    async deleteCourse (course) {
      this.courseId = course.id
      this.courseName = course.name
      try {
        const { data } = await axios.get(`/api/beta-courses/get-from-alpha-course/${this.courseId}`)
        if (data.type !== 'success') {
          return false
        }
        data.beta_courses.length
          ? this.$bvModal.show('modal-cannot-delete-course-with-at-least-one-tethered-beta-course')
          : this.$bvModal.show('modal-delete-course')
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async handleDeleteCourse () {
      this.processingDeletingCourse = true
      try {
        const { data } = await this.deleteCourseForm.delete(`/api/courses/${this.courseId}`)
        this.$noty[data.type](data.message)
        this.resetAll('modal-delete-course')
      } catch (error) {
        if (!error.message.includes('status code 422')) {
          this.$noty.error(error.message)
        } else {
          this.$nextTick(() => fixInvalid())
          this.allFormErrors = this.deleteCourseForm.errors.flatten()
          this.$bvModal.show('modal-form-errors-delete-course')
        }
      }
      this.processingDeletingCourse = false
    },
    editCourse (course) {
      this.$refs.tooltip.$emit('close')
      this.courseId = course.id
      this.form.name = course.name
      this.form.start_date = course.start_date
      this.form.end_date = course.end_date
      this.$bvModal.show('modal-course-details')
    },
    resetModalForms () {
      this.newCourseForm.name = ''
      this.newCourseForm.start_date = ''
      this.newCourseForm.end_date = ''
      this.courseId = false
      this.newCourseForm.errors.clear()
    },
    resetAll (modalId) {
      this.courseId = ''
      this.courseName = ''
      this.deleteCourseForm.confirmation = ''
      this.getCourses()
      this.resetModalForms()
      // Hide the modal manually
      this.$nextTick(() => {
        this.$bvModal.hide(modalId)
      })
    },
    async getCourses () {
      try {
        const { data } = await axios.get('/api/courses')
        if (data.type === 'error') {
          this.$noty.error(data.message)
        } else {
          this.canViewCourses = true
          this.hasCourses = data.courses && data.courses.length > 0
          this.showNoCoursesAlert = !this.hasCourses
          this.showBetaCourseDatesWarning = data.showBetaCourseDatesWarning
          this.courses = data.courses
          this.hasBetaCourses = this.courses.filter(course => course.is_beta_course).length
          this.currentOrderedCourses = this.courses
          console.log(data.courses)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    }
  },
  metaInfo () {
    return { title: 'My Courses' }
  }
}
</script>
<style>
body, html {
  overflow: visible;

}

svg:focus, svg:active:focus {
  outline: none !important;
}

/* the move-to dropdown sits in the row of action icons, so it should look like one of them: Bootstrap-Vue
   enlarges icons inside buttons and dropdown toggles to 125% and bottom-aligns them, and a btn-group is
   middle-aligned, which made the archive icon bigger and lower than the plain icon links beside it */
.move-course-dropdown {
  vertical-align: baseline;
}

.move-course-dropdown .btn-link {
  font-size: inherit;
  line-height: inherit;
  vertical-align: baseline;
}

.move-course-dropdown .btn-link .b-icon.bi {
  font-size: 100%;
  vertical-align: -0.15em;
}

/* while a course is dragged, the other lists' tabs show they can take it */
.course-list-tabs .nav-link.course-list-drop-target {
  border: 1px dashed #0058E6;
  border-bottom-color: transparent;
}

.course-list-tabs .nav-link.course-list-drop-over {
  background-color: #e7f0ff;
  border-style: solid;
}

/* the page title already draws a line right above the table, so drop the table's own top border */
.courses-table > thead > tr > th {
  border-top: 0;
}
</style>

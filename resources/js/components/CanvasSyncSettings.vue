<template>
  <!-- for schools whose Canvas admin has enabled ADAPT's sync permissions (email:canvasSyncAdmins), or has been
       asked to (then the instructor can check whether they have) -->
  <div v-if="loaded && status.is_canvas && status.linked && (status.ready || status.enabled || status.waiting_on_admin)"
       class="mt-2"
  >
    <div v-if="!status.ready && !status.enabled" class="d-flex align-items-center small">
      <span class="mr-2">Two-way sync with Canvas: waiting on your school's Canvas administrator to enable it.</span>
      <QuestionCircleTooltip :id="`canvas-sync-waiting-tooltip-${courseId}`" />
      <b-tooltip :target="`canvas-sync-waiting-tooltip-${courseId}`" triggers="hover focus" delay="500">
        Your Canvas administrator has been asked to enable a few permissions for ADAPT. "Check again" asks Canvas
        whether they have: if so, you'll choose how the first sync goes and turn it on (and the sync becomes
        available to everyone at your school); if not, you'll see what's still missing.
      </b-tooltip>
      <b-button class="ml-2"
                size="sm"
                variant="info"
                :disabled="saving"
                @click="askForPermission"
      >
        Check again
      </b-button>
    </div>
    <div v-else class="d-flex align-items-center flex-wrap">
      <span class="mr-2">Two-way sync with Canvas</span>
      <toggle-button
        class="ml-1 mt-1"
        tabindex="0"
        :width="60"
        :value="status.enabled"
        :sync="true"
        :font-size="14"
        :color="toggleColors"
        :disabled="saving"
        :aria-label="status.enabled ? 'The two-way Canvas sync is on' : 'The two-way Canvas sync is off'"
        :labels="{checked: 'On', unchecked: 'Off'}"
        @change="toggle"
      />
      <b-button v-if="status.enabled && status.needs_permission && !status.paused"
                class="ml-2"
                size="sm"
                variant="info"
                :disabled="saving"
                @click="askForPermission"
      >
        Give ADAPT permission
      </b-button>
      <b-button v-if="status.enabled && !status.needs_permission && !status.paused"
                v-b-tooltip="{ title: 'Checks every linked assignment against Canvas now instead of waiting for the next automatic check (when you open this page, and hourly).', delay: '500', trigger: 'hover' }"
                class="ml-2"
                size="sm"
                variant="info"
                @click="syncNow"
      >
        Sync now
      </b-button>
      <a href="#" class="ml-3 small" @click.prevent="$bvModal.show(`modal-canvas-sync-how-${courseId}`)">
        How the sync works
      </a>
      <a v-if="status.enabled && status.assignments.length"
         href="#"
         class="ml-3 small"
         @click.prevent="$bvModal.show(`modal-canvas-sync-status-${courseId}`)"
      >
        Status and log<span v-if="numberWithProblems"> ({{ numberWithProblems }} need attention)</span>
      </a>
    </div>
    <div v-if="status.paused" class="mt-2">
      <b-icon icon="pause-circle-fill" class="mr-1" aria-hidden="true" />
      <strong>The Canvas sync is paused.</strong> Your school's Canvas administrator changed ADAPT's access, and it
      needs a few permissions back. Nothing is lost: once they've fixed it, use "Check again" and ADAPT catches up
      with everything changed in the meantime.
      <b-button size="sm" variant="info" class="ml-1" :disabled="saving" @click="askForPermission">
        Check again
      </b-button>
    </div>
    <div v-if="status.enabled && status.sync_error && !status.paused" class="small text-danger">
      The last sync didn't run: {{ status.sync_error }}
      <b-button v-if="syncErrorNeedsReconnect" size="sm" variant="primary" class="ml-1" @click="reconnect">
        Reconnect to Canvas
      </b-button>
    </div>
    <div v-if="status.enabled && status.pending_total > 0 && !pendingShownElsewhere" class="mt-2">
      <b-icon icon="exclamation-circle-fill" class="mr-1" aria-hidden="true" />
      <strong>{{ status.pending_total === 1 ? '1 change' : `${status.pending_total} changes` }} made in Canvas
        {{ status.pending_total === 1 ? 'is' : 'are' }} waiting for your OK.</strong>
      Nothing changes in ADAPT until you decide. You'll also get an email summary within the hour, but you don't need
      to wait for it.
      <b-button size="sm" variant="primary" class="ml-1" @click="openPending">
        Review now
      </b-button>
    </div>

    <div v-if="status.enabled && !status.paused && status.sections_unmatched > 0" class="mt-2">
      <b-icon icon="diagram-3-fill" class="mr-1" aria-hidden="true" />
      <strong>{{ status.sections_unmatched === 1 ? '1 section isn\'t' : `${status.sections_unmatched} sections aren't` }}
        matched with Canvas yet.</strong>
      Students in {{ status.sections_unmatched === 1 ? 'it' : 'them' }} stay where they are until you match
      {{ status.sections_unmatched === 1 ? 'it' : 'them' }}.
      <b-button size="sm" variant="primary" class="ml-1" @click="openSections">
        Match sections
      </b-button>
    </div>

    <!-- Match sections -->
    <b-modal :id="`modal-canvas-sync-sections-${courseId}`"
             title="Match Sections with Canvas"
             size="lg"
             hide-header-close
             no-close-on-backdrop
             no-close-on-esc
    >
      <CanvasSectionMatcher v-if="sectionsShown"
                            ref="sectionMatcher"
                            :course-id="courseId"
                            :sync-enabled="status.enabled"
                            @saved="sectionsSaved"
      />
      <template #modal-footer>
        <b-button size="sm" @click="$bvModal.hide(`modal-canvas-sync-sections-${courseId}`)">
          Cancel
        </b-button>
        <b-button size="sm" variant="primary" :disabled="saving" @click="saveSections">
          Save
        </b-button>
      </template>
    </b-modal>

    <!-- How the sync works -->
    <b-modal :id="`modal-canvas-sync-how-${courseId}`"
             title="How the Two-Way Sync with Canvas Works"
             size="lg"
             hide-header-close
             no-close-on-backdrop
             no-close-on-esc
    >
      <CanvasSyncExplanation />
      <template #modal-footer="{ ok }">
        <b-button size="sm" variant="primary" @click="ok()">
          Got it
        </b-button>
      </template>
    </b-modal>

    <!-- Turning the sync on: the instructor chooses how the first sync goes -->
    <b-modal :id="`modal-canvas-sync-turn-on-${courseId}`"
             title="Turn On the Two-Way Sync with Canvas"
             size="lg"
             hide-header-close
             no-close-on-backdrop
             no-close-on-esc
    >
      <p>
        The first sync makes each linked assignment the same in ADAPT and Canvas. After that, ADAPT keeps them in
        step: what you change in ADAPT is copied to Canvas, and what's changed in Canvas waits for your OK (except
        publishing, which is copied straight away). <a href="#" @click.prevent="$bvModal.show(`modal-canvas-sync-how-${courseId}`)">More about how the sync works</a>
      </p>
      <div v-if="turnOnStep === 'checking'" class="text-center my-3">
        <b-spinner small /> Checking the sections...
      </div>
      <div v-if="turnOnStep === 'sections'">
        <h2 class="h6">
          Step 1 of 2: Match sections
        </h2>
        <CanvasSectionMatcher ref="turnOnMatcher" :course-id="courseId" />
      </div>
      <h2 v-if="turnOnStep === 'preview' && hadSectionsStep" class="h6">
        Step 2 of 2: The first sync
      </h2>
      <div v-if="turnOnStep === 'preview' && preview.loading" class="text-center my-3">
        <b-spinner small /> Comparing this course with Canvas...
      </div>
      <b-alert :show="turnOnStep === 'preview' && !preview.loading && Boolean(preview.error)" variant="danger">
        {{ preview.error }}
      </b-alert>
      <div v-if="turnOnStep === 'preview' && !preview.loading && !preview.error">
        <p v-if="status.time_zone_note" class="small text-muted">
          <b-icon icon="clock" aria-hidden="true" /> {{ status.time_zone_note }}
        </p>
        <div v-if="preview.assignments.length">
          <p class="mb-2">
            <strong>{{ preview.assignments.length === 1 ? '1 assignment is' : `${preview.assignments.length} assignments are` }}
              different in ADAPT and Canvas right now.</strong> For the first sync, which should win where they differ?
          </p>
          <b-form-radio-group v-model="firstWinner" stacked class="mb-3">
            <b-form-radio value="adapt">
              <strong>Make Canvas match ADAPT</strong> (recommended: ADAPT's settings decide students' access and grades)
            </b-form-radio>
            <b-form-radio value="canvas">
              <strong>Make ADAPT match Canvas</strong>
            </b-form-radio>
          </b-form-radio-group>
          <div class="preview-table">
            <table class="table table-sm small mb-0">
              <thead>
                <tr>
                  <th scope="col">
                    Assignment
                  </th>
                  <th scope="col">
                    What's different
                  </th>
                  <th scope="col" :class="{'table-success': firstWinner === 'adapt'}">
                    In ADAPT
                  </th>
                  <th scope="col" :class="{'table-success': firstWinner === 'canvas'}">
                    In Canvas
                  </th>
                </tr>
              </thead>
              <tbody>
                <template v-for="assignment in preview.assignments">
                  <tr v-if="assignment.error" :key="`preview-${assignment.id}-error`">
                    <td>{{ assignment.name }}</td>
                    <td colspan="3" class="text-danger">
                      {{ assignment.error }}
                    </td>
                  </tr>
                  <tr v-for="(difference, index) in assignment.differences" :key="`preview-${assignment.id}-${difference.item}`">
                    <td>{{ index === 0 ? assignment.name : '' }}</td>
                    <td>{{ difference.label }}</td>
                    <td :class="{'table-success': firstWinner === 'adapt'}">
                      {{ difference.adapt }}
                    </td>
                    <td :class="{'table-success': firstWinner === 'canvas' && !difference.canvas_note}">
                      {{ difference.canvas }}
                      <div v-if="firstWinner === 'canvas' && difference.canvas_note" class="text-danger">
                        Not copied: {{ difference.canvas_note }}
                      </div>
                    </td>
                  </tr>
                </template>
              </tbody>
            </table>
          </div>
          <p class="small text-muted mt-2 mb-0">
            The highlighted column is what both sides will have after the first sync.
          </p>
        </div>
        <p v-else-if="!preview.alreadySynced.length" class="mb-0">
          Every linked assignment is already the same in ADAPT and Canvas, so the first sync won't change anything.
        </p>
        <div v-if="preview.alreadySynced.length" :class="{'mt-3': preview.assignments.length}">
          <p class="mb-2">
            <strong>{{ preview.alreadySynced.length === 1 ? '1 assignment follows' : `${preview.alreadySynced.length} assignments follow` }}
              its own rules{{ preview.assignments.length ? ', not the choice above' : '' }}:</strong>
            <span v-if="preview.alreadySynced.some(assignment => assignment.created_in_adapt)">
              assignments created in ADAPT start as copies of ADAPT's, so Canvas is made to match ADAPT (Canvas creates
              them unpublished, for example);</span>
            <span v-if="preview.alreadySynced.some(assignment => !assignment.created_in_adapt)">
              assignments synced before carry on from where the sync left off: what changed in ADAPT goes to Canvas,
              and what changed in Canvas waits for your OK (published is copied straight away).</span>
          </p>
          <div class="preview-table">
            <table class="table table-sm small mb-0">
              <thead>
                <tr>
                  <th scope="col">
                    Assignment
                  </th>
                  <th scope="col">
                    What's different
                  </th>
                  <th scope="col">
                    In ADAPT
                  </th>
                  <th scope="col">
                    In Canvas
                  </th>
                  <th scope="col">
                    When the sync is on
                  </th>
                </tr>
              </thead>
              <tbody>
                <template v-for="assignment in preview.alreadySynced">
                  <tr v-if="assignment.error" :key="`synced-${assignment.id}-error`">
                    <td>{{ assignment.name }}</td>
                    <td colspan="4" class="text-danger">
                      {{ assignment.error }}
                    </td>
                  </tr>
                  <tr v-for="(difference, index) in assignment.differences" :key="`synced-${assignment.id}-${difference.item}`">
                    <td>{{ index === 0 ? assignment.name : '' }}</td>
                    <td>{{ difference.label }}</td>
                    <td :class="{'table-success': difference.outcome === 'to_canvas' || difference.outcome === 'refused'}">
                      {{ difference.adapt }}
                    </td>
                    <td :class="{'table-success': difference.outcome === 'to_adapt'}">
                      {{ difference.canvas }}
                    </td>
                    <td>
                      {{ outcomeText(difference) }}
                    </td>
                  </tr>
                </template>
              </tbody>
            </table>
          </div>
        </div>
      </div>
      <template #modal-footer>
        <b-button size="sm" @click="$bvModal.hide(`modal-canvas-sync-turn-on-${courseId}`)">
          Cancel
        </b-button>
        <b-button v-if="turnOnStep === 'sections'" size="sm" variant="primary" :disabled="saving" @click="sectionsThenPreview">
          Save sections and continue
        </b-button>
        <b-button v-if="turnOnStep === 'preview'"
                  size="sm"
                  variant="primary"
                  :disabled="preview.loading || Boolean(preview.error) || saving"
                  @click="turnOn"
        >
          Turn on the sync
        </b-button>
      </template>
    </b-modal>

    <!-- Changes made in Canvas, waiting for the instructor -->
    <b-modal :id="`modal-canvas-sync-pending-${courseId}`"
             title="Changes Made in Canvas"
             size="xl"
             hide-header-close
             no-close-on-backdrop
             no-close-on-esc
    >
<p v-if="status.time_zone_note" class="small text-muted">
        <b-icon icon="clock" aria-hidden="true" /> {{ status.time_zone_note }}
      </p>
      <div v-if="pendingLoading" class="text-center my-3">
        <b-spinner small /> Loading...
      </div>
      <p v-if="!pendingLoading && !pending.length && !removals.length" class="mb-0">
        There are no changes from Canvas waiting for you. Everything you decided on is under "Status and recent
        changes".
      </p>
      <b-card v-if="!pendingLoading && removals.length" class="mb-3" no-body>
        <b-card-header class="py-2">
          <strong>Students no longer in the Canvas course</strong>
        </b-card-header>
        <b-card-body class="py-2 small">
          These students were removed from the Canvas course but are still enrolled in ADAPT. Nothing has been changed.
          Unenrolling deletes the student's work in this course (submissions, scores, extensions); keeping them leaves
          everything as it is, and you won't be asked about them again.
        </b-card-body>
        <table class="table table-sm small mb-0">
          <tbody>
            <tr v-for="student in removals" :key="`removed-${student.user_id}`">
              <td>
                {{ student.name }} <span class="text-muted">{{ student.email }}</span>
              </td>
              <td>{{ student.section }}</td>
              <td class="text-right text-nowrap">
                <b-button size="sm" variant="danger" :disabled="deciding" @click="decideRemoved(student, 'unenroll')">
                  Unenroll from ADAPT
                </b-button>
                <b-button size="sm" variant="outline-secondary" class="ml-1" :disabled="deciding" @click="decideRemoved(student, 'keep')">
                  Keep in ADAPT
                </b-button>
              </td>
            </tr>
          </tbody>
        </table>
      </b-card>
      <div v-if="!pendingLoading && pending.length">
        <p>
          These were changed in Canvas. ADAPT hasn't changed anything yet. For each one, choose:
        </p>
        <ul>
          <li><strong>Accept</strong>: ADAPT takes Canvas's value.</li>
          <li><strong>Keep ADAPT's</strong>: nothing changes in ADAPT, and Canvas is set back to match ADAPT.</li>
        </ul>
        <p class="small text-muted">
          Not ready to decide? Close this: the changes will wait here, and nothing changes until you decide. If you
          change the same thing in ADAPT first, ADAPT's change is kept and sent to Canvas.
        </p>
      </div>
      <b-card v-for="assignment in pending" :key="`pending-${assignment.id}`" class="mb-3" no-body>
        <b-card-header class="d-flex justify-content-between align-items-center py-2">
          <strong>{{ assignment.name }}</strong>
          <span>
            <b-button size="sm" variant="primary" :disabled="deciding" @click="decide(assignment, 'accept')">
              Accept all
            </b-button>
            <b-button size="sm" variant="outline-secondary" class="ml-1" :disabled="deciding" @click="decide(assignment, 'keep_adapt')">
              Keep ADAPT's for all
            </b-button>
          </span>
        </b-card-header>
        <table class="table table-sm small mb-0">
          <thead>
            <tr>
              <th scope="col">
                What changed
              </th>
              <th scope="col">
                In ADAPT now
              </th>
              <th scope="col">
                In Canvas
              </th>
              <th scope="col" class="text-right">
                Your decision
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="change in assignment.changes" :key="`pending-${assignment.id}-${change.item}`">
              <td>{{ change.label }}</td>
              <td>{{ change.adapt }}</td>
              <td>{{ change.canvas }}</td>
              <td class="text-right text-nowrap">
                <b-button size="sm" variant="primary" :disabled="deciding" @click="decide(assignment, 'accept', [change.item])">
                  Accept
                </b-button>
                <b-button size="sm" variant="outline-secondary" class="ml-1" :disabled="deciding" @click="decide(assignment, 'keep_adapt', [change.item])">
                  Keep ADAPT's
                </b-button>
              </td>
            </tr>
          </tbody>
        </table>
        <b-card-footer v-if="assignment.late_penalties_may_change" class="small text-muted py-2">
          This assignment has late penalties. If you accept a new due date, ADAPT will show you which students'
          penalties change before anything is recalculated.
        </b-card-footer>
      </b-card>
      <template #modal-footer>
        <b-button size="sm"
                  :variant="pending.length || removals.length ? 'secondary' : 'primary'"
                  @click="$bvModal.hide(`modal-canvas-sync-pending-${courseId}`)"
        >
          {{ pending.length || removals.length ? 'Decide later' : 'Close' }}
        </b-button>
      </template>
    </b-modal>

    <!-- Status and log -->
    <b-modal :id="`modal-canvas-sync-status-${courseId}`"
             title="Canvas Sync: Status and Log"
             size="xl"
             hide-header-close
             no-close-on-backdrop
             no-close-on-esc
             @show="load"
    >
      <p v-if="status.time_zone_note" class="small text-muted">
        <b-icon icon="clock" aria-hidden="true" /> {{ status.time_zone_note }}
      </p>
      <b-tabs content-class="mt-3" small>
        <b-tab title="Assignments" active>
          <b-alert :show="Boolean(status.sync_error)" variant="danger" class="small">
            The last sync of this course didn't run: {{ status.sync_error }}
          </b-alert>
          <table class="table table-striped table-sm small">
            <thead>
              <tr>
                <th scope="col">
                  Assignment
                </th>
                <th scope="col">
                  Last synced
                </th>
                <th scope="col">
                  Waiting for you
                </th>
                <th v-if="hasIssues" scope="col">
                  Issues
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="assignment in status.assignments" :key="`canvas-sync-${assignment.id}`">
                <td>{{ assignment.name }}</td>
                <td>{{ assignment.last_synced_at ? formatDate(assignment.last_synced_at) : 'Not yet' }}</td>
                <td>
                  <a v-if="assignment.pending"
                     href="#"
                     class="badge badge-warning canvas-sync-waiting"
                     @click.prevent="openPending"
                  >
                    {{ assignment.pending === 1 ? '1 change' : `${assignment.pending} changes` }} from Canvas
                  </a>
                  <span v-else class="canvas-sync-ok">Nothing</span>
                </td>
                <td v-if="hasIssues">
                  <span v-if="assignment.last_error" class="canvas-sync-issue">{{ assignment.last_error }}</span>
                  <ul v-if="assignment.warnings.length" class="mb-0 pl-3 canvas-sync-issue">
                    <li v-for="(warning, index) in assignment.warnings" :key="`warning-${assignment.id}-${index}`">
                      {{ warning }}
                    </li>
                  </ul>
                </td>
              </tr>
            </tbody>
          </table>
          <p v-if="!hasIssues && allSynced && !status.sync_error" class="small text-muted mb-0">
            Everything is in step with Canvas.
          </p>
          <p v-if="!allSynced && !status.sync_error" class="small text-muted mb-0">
            Assignments not synced yet are usually picked up within a minute of turning the sync on or pressing
            "Sync now".
          </p>
        </b-tab>
        <b-tab title="Sections" @click="loadSectionPairs">
          <p>
            Each ADAPT section can be matched with a Canvas section. Students are placed in the ADAPT section that goes
            with their Canvas section, when they first open an assignment from Canvas and at every sync, and each
            section's dates are kept the same on both sides.
          </p>
          <div v-if="sectionPairsLoading" class="text-center my-3">
            <b-spinner small /> Getting the sections from Canvas...
          </div>
          <p v-else-if="sectionPairsError" class="small text-danger">
            {{ sectionPairsError }}
          </p>
          <template v-else-if="sectionPairs.length">
            <table class="table table-sm small">
              <thead>
                <tr>
                  <th scope="col">
                    ADAPT section
                  </th>
                  <th scope="col">
                    Canvas section
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="pair in sectionPairs" :key="`pair-${pair.id}`">
                  <td>{{ pair.name }} <span class="text-muted">({{ studentCount(pair.students) }})</span></td>
                  <td>
                    <span v-if="pair.canvas">{{ pair.canvas.name }}
                      <span class="text-muted">({{ studentCount(pair.canvas.students) }})</span></span>
                    <span v-else-if="pair.suggested">{{ pair.suggested.name }}
                      <span class="text-muted">(same name: matched at the next sync)</span></span>
                    <span v-else-if="pair.unpaired" class="text-muted">Left unmatched (ADAPT only)</span>
                    <span v-else class="text-danger">Not matched yet</span>
                  </td>
                </tr>
              </tbody>
            </table>
            <p v-if="canvasLeftOut.length" class="small">
              <strong>Canvas sections not matched:</strong> {{ canvasLeftOut.join(', ') }}. Their students stay in
              whichever ADAPT section they're in.
            </p>
          </template>
          <CanvasSectionsPermissionNote :course-id="courseId" :status="status.sections_in_canvas || null"/>
          <b-button size="sm" variant="primary" @click="openSections">
            Match sections
          </b-button>
        </b-tab>
        <b-tab title="Log" @click="loadChanges">
          <div v-if="changesLoading" class="text-center my-3">
            <b-spinner small /> Loading...
          </div>
          <p v-if="!changesLoading && !changes.length" class="mb-0">
            The sync hasn't changed anything yet.
          </p>
          <div v-if="!changesLoading && changes.length" class="changes-table">
            <table class="table table-sm small mb-0">
              <thead>
                <tr>
                  <th scope="col">
                    When
                  </th>
                  <th scope="col">
                    Assignment
                  </th>
                  <th scope="col">
                    What
                  </th>
                  <th scope="col">
                    Direction
                  </th>
                  <th scope="col">
                    From
                  </th>
                  <th scope="col">
                    To
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="change in changes" :key="`change-${change.id}`">
                  <td class="text-nowrap">
                    {{ formatDate(change.at) }}
                  </td>
                  <td>{{ change.assignment_name }}</td>
                  <td>{{ change.label }}</td>
                  <td>
                    <b-badge :variant="directions[change.direction].variant">
                      {{ directions[change.direction].label }}
                    </b-badge>
                    <div v-if="change.note" class="text-muted">
                      {{ change.note }}
                    </div>
                  </td>
                  <td>{{ change.from }}</td>
                  <td>{{ change.to }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </b-tab>
      </b-tabs>
      <template #modal-footer="{ ok }">
        <b-button size="sm" variant="primary" @click="ok()">
          Close
        </b-button>
      </template>
    </b-modal>

    <b-modal :id="`modal-canvas-sync-permission-${courseId}`"
             title="Give ADAPT Permission in Canvas"
             hide-header-close
             no-close-on-backdrop
             no-close-on-esc
             @ok="goToCanvas"
    >
      <p>
        For the sync, ADAPT needs a few more permissions in Canvas (reading and updating dates on this course's
        assignments, its sections and groups, and its rubrics). You'll go to Canvas to authorize them, then come
        back here to choose how the first sync goes.
      </p>
      <p class="small text-muted mb-0">
        If your school's Canvas doesn't allow these permissions yet, you'll come back with a message saying so, and
        we'll let your Canvas administrator know what to enable.
      </p>
      <template #modal-footer="{ ok, cancel }">
        <b-button size="sm" @click="cancel()">
          Cancel
        </b-button>
        <b-button size="sm" variant="primary" @click="ok()">
          Go to Canvas
        </b-button>
      </template>
    </b-modal>
  </div>
</template>

<script>
import axios from 'axios'
import { ToggleButton } from 'vue-js-toggle-button'
import QuestionCircleTooltip from '~/components/QuestionCircleTooltip.vue'
import CanvasSyncExplanation from '~/components/CanvasSyncExplanation.vue'
import CanvasSectionMatcher from '~/components/CanvasSectionMatcher.vue'
import CanvasSectionsPermissionNote from '~/components/CanvasSectionsPermissionNote.vue'
import { setCanvasSyncEnabled } from '~/helpers/CanvasSyncConfirm'

export default {
  name: 'CanvasSyncSettings',
  components: { ToggleButton, QuestionCircleTooltip, CanvasSyncExplanation, CanvasSectionMatcher, CanvasSectionsPermissionNote },
  props: {
    courseId: {
      type: Number,
      required: true
    },
    // the page shows the "waiting for your OK" banner itself (the assignments page, above the table)
    pendingShownElsewhere: {
      type: Boolean,
      default: false
    }
  },
  data: () => ({
    toggleColors: window.config.toggleColors,
    loaded: false,
    lateCheckEmitted: false,
    oauthUrl: '',
    saving: false,
    firstWinner: 'adapt',
    preview: { loading: false, error: '', assignments: [], alreadySynced: [] },
    pending: [],
    removals: [],
    pendingLoading: false,
    sectionsShown: false,
    turnOnStep: 'preview',
    hadSectionsStep: false,
    deciding: false,
    changes: [],
    changesLoading: false,
    sectionPairs: [],
    canvasLeftOut: [],
    sectionPairsLoading: false,
    sectionPairsError: '',
    directions: {
      to_canvas: { label: 'ADAPT → Canvas', variant: 'info' },
      to_adapt: { label: 'Canvas → ADAPT', variant: 'primary' },
      kept_adapt: { label: "Kept ADAPT's", variant: 'secondary' },
      refused: { label: 'Canvas change not taken', variant: 'warning' },
      dropped: { label: "ADAPT's change kept", variant: 'secondary' },
      roster_moved: { label: 'Moved to Canvas section', variant: 'primary' },
      roster_placed: { label: 'Placed in Canvas section', variant: 'primary' },
      roster_added: { label: 'Added from Canvas', variant: 'primary' },
      roster_renamed: { label: 'Renamed from Canvas', variant: 'primary' },
      roster_unenrolled: { label: 'Unenrolled', variant: 'danger' },
      roster_kept: { label: 'Kept in ADAPT', variant: 'secondary' }
    },
    status: {
      is_canvas: false,
      linked: false,
      has_access_token: false,
      enabled: false,
      ready: false,
      waiting_on_admin: false,
      needs_permission: false,
      paused: false,
      sync_error: null,
      time_zone_note: null,
      pending_total: 0,
      pending_removals: 0,
      sections_unmatched: null,
      sections_in_canvas: null,
      assignments: []
    }
  }),
  computed: {
    hasIssues () {
      return this.status.assignments.some(assignment => assignment.last_error || assignment.warnings.length)
    },
    allSynced () {
      return this.status.assignments.every(assignment => assignment.last_synced_at)
    },
    // Canvas stopped accepting ADAPT's access for this instructor: going through Canvas's grant page again fixes it
    syncErrorNeedsReconnect () {
      return /\(401\)|access to your (Canvas )?course|reconnect|Invalid access token/i.test(this.status.sync_error || '')
    },
    numberWithProblems () {
      return this.status.assignments.filter(assignment => assignment.last_error).length + (this.status.sync_error ? 1 : 0)
    }
  },
  async mounted () {
    await this.load()
    // from an assignment's page ("Review now"): open the list of changes waiting
    if (this.$route && this.$route.query.canvas_sync === 'review') {
      const query = Object.assign({}, this.$route.query)
      delete query.canvas_sync
      this.$router.replace({ query }).catch(() => {})
      if (this.status.enabled) {
        this.openPending()
      }
    }
    // back from Canvas after giving ADAPT permission: finish turning the sync on
    if (this.$route && this.$route.query.canvas_sync === 'turn-on') {
      const query = Object.assign({}, this.$route.query)
      delete query.canvas_sync
      this.$router.replace({ query }).catch(() => {})
      if (this.status.ready && !this.status.enabled && !this.status.needs_permission) {
        this.openTurnOn()
      }
    }
  },
  methods: {
    async reconnect () {
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/permission-url`)
        if (data.type !== 'success' || !data.oauth_url) {
          this.$noty.error(data.message || 'ADAPT could not reach Canvas. Please try again.')
          return
        }
        location.href = data.oauth_url
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async load () {
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}`)
        if (data.type === 'error') {
          this.$noty.error(data.message)
          return false
        }
        this.status = data
        this.loaded = true
        setCanvasSyncEnabled(this.courseId, data.enabled && data.ready && !data.needs_permission)
        // for the assignments table: changes from Canvas waiting, and what Canvas changed in the last week
        const rows = {}
        data.assignments.forEach(assignment => {
          rows[assignment.id] = { pending: assignment.pending, recent: assignment.recent_from_canvas }
        })
        this.$emit('canvas-sync-rows', rows)
        this.$emit('canvas-sync-pending', data.enabled ? (data.pending_total || 0) : 0)
        // points changed in Canvas that ADAPT didn't take: the page shows them once, until closed
        this.$emit('canvas-sync-refused-points', data.refused_points || [])
        // due dates copied from Canvas that may have changed late penalties: the page asks about them
        // (RecalculateLatePenaltiesModal) and then calls latePenaltyCheckDone
        const toCheck = data.assignments.filter(assignment => assignment.late_penalty_check)
        if (toCheck.length && !this.lateCheckEmitted) {
          this.lateCheckEmitted = true
          this.$emit('check-late-penalties', toCheck.map(assignment => ({ id: assignment.id, name: assignment.name })))
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    async toggle () {
      if (!this.status.enabled) {
        if (this.status.needs_permission) {
          await this.askForPermission()
        } else {
          this.openTurnOn()
        }
        return
      }
      this.saving = true
      try {
        const { data } = await axios.patch(`/api/canvas-sync/courses/${this.courseId}`, { enabled: false })
        this.$noty[data.type](data.message)
        if (data.type !== 'error') {
          this.status.enabled = false
          setCanvasSyncEnabled(this.courseId, false)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.saving = false
    },
    async openTurnOn () {
      this.firstWinner = 'adapt'
      this.hadSectionsStep = false
      this.turnOnStep = 'checking'
      this.$bvModal.show(`modal-canvas-sync-turn-on-${this.courseId}`)
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/sections`)
        if (data.type === 'success' && data.unmatched > 0) {
          this.hadSectionsStep = true
          this.turnOnStep = 'sections'
          return
        }
      } catch (error) {
        // the sections can still be matched later
      }
      await this.loadPreview()
    },
    async sectionsThenPreview () {
      this.saving = true
      const saved = this.$refs.turnOnMatcher && await this.$refs.turnOnMatcher.save()
      this.saving = false
      if (saved) {
        await this.loadPreview()
      }
    },
    async loadPreview () {
      this.turnOnStep = 'preview'
      this.preview = { loading: true, error: '', assignments: [], alreadySynced: [] }
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/first-sync-preview`)
        this.preview = {
          loading: false,
          error: data.type === 'success' ? '' : data.message,
          assignments: data.assignments || [],
          alreadySynced: data.already_synced || []
        }
      } catch (error) {
        this.preview = { loading: false, error: error.message, assignments: [], alreadySynced: [] }
      }
    },
    // what the sync does with a difference on an assignment synced before
    outcomeText (difference) {
      return {
        to_canvas: "ADAPT's goes to Canvas",
        to_adapt: "Canvas's is copied to ADAPT",
        waits: "Canvas's waits for your OK",
        refused: `ADAPT's goes back to Canvas: ${difference.note}`
      }[difference.outcome] || ''
    },
    async turnOn () {
      this.saving = true
      try {
        const { data } = await axios.patch(`/api/canvas-sync/courses/${this.courseId}`, {
          enabled: true,
          first_winner: this.firstWinner
        })
        if (data.type === 'permission') {
          this.$bvModal.hide(`modal-canvas-sync-turn-on-${this.courseId}`)
          this.showPermissionModal(data.oauth_url)
        } else {
          this.$noty[data.type](data.message)
          if (data.type !== 'error') {
            this.status.enabled = true
            setCanvasSyncEnabled(this.courseId, true)
            this.$bvModal.hide(`modal-canvas-sync-turn-on-${this.courseId}`)
            setTimeout(() => this.load(), 8000)
            setTimeout(() => this.load(), 30000)
          }
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.saving = false
    },
    async openPending () {
      this.$bvModal.show(`modal-canvas-sync-pending-${this.courseId}`)
      await this.loadPending()
    },
    async loadPending () {
      this.pendingLoading = true
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/pending`)
        if (data.type !== 'success') {
          this.$noty.error(data.message)
        } else {
          this.pending = data.assignments
          this.removals = data.removals || []
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.pendingLoading = false
    },
    async decide (assignment, decision, items = null) {
      this.deciding = true
      try {
        const { data } = await axios.post(`/api/canvas-sync/courses/${this.courseId}/pending`, {
          assignment_id: assignment.id,
          decision,
          items
        })
        this.$noty[data.type](data.message)
        if (data.type !== 'error') {
          await this.loadPending()
          await this.load()
          this.$emit('canvas-sync-decided', assignment.id)
          if (data.late_penalty_check) {
            // the late penalty question opens on its own (one popup at a time); "Review now" brings the rest back
            this.$bvModal.hide(`modal-canvas-sync-pending-${this.courseId}`)
            this.$emit('check-late-penalties', [{ id: assignment.id, name: assignment.name }])
          }
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.deciding = false
    },
    openSections () {
      this.sectionsShown = true
      this.$bvModal.hide(`modal-canvas-sync-status-${this.courseId}`)
      this.$bvModal.show(`modal-canvas-sync-sections-${this.courseId}`)
    },
    async saveSections () {
      this.saving = true
      const saved = this.$refs.sectionMatcher && await this.$refs.sectionMatcher.save()
      this.saving = false
      if (saved) {
        this.$bvModal.hide(`modal-canvas-sync-sections-${this.courseId}`)
      }
    },
    async sectionsSaved () {
      this.status.sections_unmatched = 0
      this.sectionPairs = []
      setTimeout(() => this.load(), 8000)
    },
    studentCount (number) {
      return number === 1 ? '1 student' : `${number} students`
    },
    // how the sections are matched now, for the Sections tab
    async loadSectionPairs () {
      this.sectionPairsLoading = true
      this.sectionPairsError = ''
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/sections`)
        if (data.type !== 'success') {
          this.sectionPairsError = data.message || "ADAPT couldn't get the Canvas sections."
        } else {
          const canvasById = {}
          data.canvas_sections.forEach(section => {
            canvasById[section.id] = section
          })
          this.sectionPairs = data.adapt_sections.map(section => ({
            id: section.id,
            name: section.name,
            students: section.students,
            canvas: section.canvas_section_id ? canvasById[section.canvas_section_id] || { name: 'a Canvas section no longer in the course', students: 0 } : null,
            suggested: section.suggested_canvas_section_id ? canvasById[section.suggested_canvas_section_id] : null,
            unpaired: section.unpaired
          }))
          // each side has one section: they go together
          if (this.sectionPairs.length === 1 && data.canvas_sections.length === 1 && !this.sectionPairs[0].canvas &&
            !this.sectionPairs[0].unpaired) {
            this.sectionPairs[0].canvas = data.canvas_sections[0]
          }
          const used = this.sectionPairs.map(pair => pair.canvas || pair.suggested).filter(Boolean).map(section => section.id)
          this.canvasLeftOut = data.canvas_sections
            .filter(section => !used.includes(section.id))
            .map(section => `${section.name} (${this.studentCount(section.students)})`)
        }
      } catch (error) {
        this.sectionPairsError = error.message
      }
      this.sectionPairsLoading = false
    },
    async decideRemoved (student, decision) {
      if (decision === 'unenroll') {
        const confirmed = await this.$bvModal.msgBoxConfirm(
          `Unenrolling ${student.name} deletes their work in this course: submissions, scores, extensions and extra credit. This can't be undone.`, {
            title: 'Unenroll from ADAPT?',
            buttonSize: 'sm',
            okVariant: 'danger',
            okTitle: 'Unenroll and delete their work',
            cancelTitle: 'Cancel',
            hideHeaderClose: true,
            noCloseOnBackdrop: true,
            noCloseOnEsc: true,
            centered: true
          })
        if (!confirmed) {
          return
        }
      }
      this.deciding = true
      try {
        const { data } = await axios.post(`/api/canvas-sync/courses/${this.courseId}/removed`, {
          user_id: student.user_id,
          decision
        })
        this.$noty[data.type || 'error'](data.message || 'ADAPT could not save your decision.')
        if (data.type !== 'error') {
          await this.loadPending()
          await this.load()
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.deciding = false
    },
    async loadChanges () {
      this.changesLoading = true
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/changes`)
        if (data.type !== 'success') {
          this.$noty.error(data.message)
        } else {
          this.changes = data.changes
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.changesLoading = false
    },
    async askForPermission () {
      try {
        const { data } = await axios.get(`/api/canvas-sync/courses/${this.courseId}/permission-url`)
        if (data.type !== 'success') {
          this.$noty.error(data.message || 'ADAPT could not get the Canvas permission page.')
          return false
        }
        this.showPermissionModal(data.oauth_url)
      } catch (error) {
        this.$noty.error(error.message)
      }
    },
    showPermissionModal (oauthUrl) {
      // anything but a Canvas address (e.g. the page itself, when the server doesn't know the route) is an error
      if (!oauthUrl || !/^https?:\/\//.test(oauthUrl)) {
        this.$noty.error('ADAPT could not get the Canvas permission page. Please try again or contact us for assistance.')
        return
      }
      this.oauthUrl = oauthUrl
      this.$bvModal.show(`modal-canvas-sync-permission-${this.courseId}`)
    },
    goToCanvas () {
      if (this.oauthUrl) {
        location.href = this.oauthUrl
      }
    },
    async syncNow () {
      // the button is disabled while it works, so the browser never tells the tooltip the mouse left: close it now
      this.$root.$emit('bv::hide::tooltip')
      // (not disabled while it works: a disabled button never tells its tooltip the mouse left, so it stayed up)
      if (this.saving) {
        return
      }
      this.saving = true
      try {
        const { data } = await axios.post(`/api/canvas-sync/courses/${this.courseId}/sync-now`)
        this.$noty[data.type](data.message)
        if (data.type !== 'error') {
          // the sync runs in the background; show its result once it has had time to finish
          setTimeout(() => this.load(), 8000)
          setTimeout(() => this.load(), 30000)
        }
      } catch (error) {
        this.$noty.error(error.message)
      }
      this.saving = false
    },
    formatDate (date) {
      return new Date(String(date).replace(' ', 'T') + (String(date).includes('Z') || String(date).includes('+') ? '' : 'Z')).toLocaleString()
    }
  }
}
</script>

<style scoped>
.canvas-sync-ok {
  color: #1e7e34;
}
.canvas-sync-waiting {
  font-size: 100%;
  font-weight: normal;
  white-space: normal;
  text-align: left;
}
.canvas-sync-issue {
  color: #b02a37;
}
.preview-table, .changes-table {
  max-height: 50vh;
  overflow-y: auto;
}
</style>

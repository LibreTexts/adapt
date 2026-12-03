<template>
  <div>
    <!-- Fixed column widths: with automatic ones, the columns resized whenever a chosen match changed a button's
         width, so every dropdown in the column jumped sideways -->
    <table id="matching-table" class="table table-striped matching-table">
      <thead>
      <tr>
        <th scope="col" class="matching-table__term">
          Term to match
        </th>
        <th scope="col" class="matching-table__match">
          {{ showAnswer ? 'Correct match' : 'Chosen match' }}
        </th>
      </tr>
      </thead>
      <tbody>
      <tr v-for="(item,index) in termsToMatch" :key="`matching-answer-${item.identifier}`">
        <th scope="row">
          <div v-html="formatQuestionMediaPlayer(item.termToMatch, mediaUploads)"/>
        </th>
        <td :class="qtiJson.studentResponse ? 'd-flex' : ''">
          <!-- Correct answer: show each match in its slot, with nothing to choose -->
          <div v-if="showAnswer"
               class="matching-answer"
               :data-term="item.identifier"
               v-html="formatQuestionMediaPlayer(getChosenMatchTerm(item), mediaUploads)"
          />
          <div v-else class="matching-choice">
            <b-dropdown :id="`matching-answer-${item.identifier}`"
                        :ref="`dropdown-${item.identifier}`"
                        :html="getChosenMatch(item)"
                        class="matching-dropdown m-md-2"
                        menu-class="qti-matching-dropdown-menu"
                        no-flip
                        :variant="item.chosenMatchIdentifier === null ? 'secondary' : 'info'"
                        @shown="onDropdownShown(item)"
            >
              <div v-if="item.chosenMatchIdentifier !== null"
                   class="dropdown-match-item dropdown-match-item__clear"
                   @click="clearChosenMatch(item)"
              >
                <b-icon-arrow-counterclockwise class="mr-1"/>Clear selection
              </div>
              <div v-for="possibleMatch in getAvailableMatches(item)"
                   :key="`possible-match-${possibleMatch.identifier}`"
                   class="dropdown-match-item"
              >
                <!-- Unified layout when any item in the list is a media player -->
                <div v-if="hasMediaPlayer" class="dropdown-match-item__media-row">
                  <span v-html="formatQuestionMediaPlayer(possibleMatch.matchingTerm, mediaUploads)"
                        class="dropdown-match-item__player"
                  />
                  <button class="btn btn-info btn-block dropdown-match-item__select-btn"
                          @click.stop="updateChosenMatch(item, possibleMatch)"
                  >
                    Select
                  </button>
                </div>

                <!-- Pure text list — direct click -->
                <div v-else
                     class="dropdown-match-item__text"
                     @click="updateChosenMatch(item, possibleMatch)"
                >
                  <span v-html="possibleMatch.matchingTerm"/>
                </div>
              </div>
            </b-dropdown>

            <!-- Render the selected media player inline below the dropdown -->
            <div v-if="chosenMatchHasMediaPlayer(item)"
                 class="chosen-media-player mt-2 ml-2"
                 v-html="formatQuestionMediaPlayer(getChosenMatchTerm(item), mediaUploads)"
            />
          </div>

          <div v-if="qtiJson.studentResponse
              && qtiJson.studentResponse[index].chosenMatchIdentifier === item.chosenMatchIdentifier
              && qtiJson.studentResponse[index].hasOwnProperty('answeredCorrectly')"
               class="mt-3 ml-1"
          >
            <b-icon-check-circle-fill v-if="qtiJson.studentResponse[index].answeredCorrectly"
                                      class="text-success mr-2"
                                      scale="1.5"
            />
            <b-icon-x-circle-fill v-if="!qtiJson.studentResponse[index].answeredCorrectly"
                                  class="text-danger mr-2"
                                  scale="1.5"
            />
          </div>
          <template v-if="!showAnswer">
            <input type="hidden" class="form-control is-invalid">
            <div class="help-block invalid-feedback">
              {{ item.errorMessage }}
            </div>
          </template>
        </td>
      </tr>
      </tbody>
    </table>
    <b-card v-if="termsToMatchWithFeedback.length"
            border-variant="info"
            header="Feedback"
            header-bg-variant="info"
            header-text-variant="white"
            header-class="pt-2 pb-2 pl-3"
    >
      <b-table
        :items="termsToMatchWithFeedback"
        :fields="feedbackFields"
        aria-label="Feedback"
        striped
        hover
        responsive
        head-variant="info"
        :no-border-collapse="true"
      >
        <template v-slot:cell(termToMatch)="data">
          <div v-html="data.item.termToMatch"/>
        </template>
        <template v-slot:cell(feedback)="data">
          <div v-html="data.item.feedback"/>
        </template>
      </b-table>
    </b-card>
  </div>
</template>

<script>
import $ from 'jquery'
import { formatQuestionMediaPlayer } from '../../helpers/Questions'

export default {
  name: 'MatchingViewer',
  props: {
    qtiJson: {
      type: Object,
      default: () => {}
    },
    showResponseFeedback: {
      type: Boolean,
      default: true
    },
    mediaUploads: {
      type: Array,
      default: () => []
    },
    // The correct answer is being shown (the answer is in qtiJson.studentResponse): matches aren't selectable
    showAnswer: {
      type: Boolean,
      default: false
    }
  },
  data: () => ({
    feedbackFields: ['termToMatch', 'feedback'],
    showQtiAnswer: false,
    termsToMatch: [],
    possibleMatches: [],
    doNotRepeatErrorMessage: '',
    matchingFeedbacks: ''
  }),
  computed: {
    hasMediaPlayer () {
      const currentDomain = window.location.origin
      return this.possibleMatches.some(match =>
        match.matchingTerm &&
        match.matchingTerm.includes(`${currentDomain}/question-media-player/`)
      )
    },
    termsToMatchWithFeedback () {
      return this.qtiJson.termsToMatch.filter(item => item.feedback && item.feedback !== '')
    },
    nonNullPossibleMatches () {
      return this.possibleMatches.filter(possibleMatch => possibleMatch.identifier !== null)
    }
  },
  mounted () {
    this.termsToMatch = this.qtiJson.termsToMatch
    this.possibleMatches = this.qtiJson.possibleMatches
    this.getMatchingFeedbacks()
    let html
    let chooseMatchMessage = 'Choose a match'
    for (let i = 0; i < this.possibleMatches.length; i++) {
      let possibleMatch = this.possibleMatches[i]
      html = $.parseHTML(possibleMatch.matchingTerm)
      if ($(html).find('img').length) {
        chooseMatchMessage = 'Choose a match from the images below'
        $(html).find('img').each(function () {
          $(this).attr('width', '')
          $(this).attr('height', '')
          possibleMatch.matchingTerm = $(this).prop('outerHTML')
        })
      }
    }
    this.possibleMatches.push({ identifier: null, matchingTerm: chooseMatchMessage })
    for (let i = 0; i < this.termsToMatch.length; i++) {
      if (this.qtiJson.studentResponse) {
        this.termsToMatch[i].chosenMatchIdentifier = this.qtiJson.studentResponse.find(
          response => response.identifier === this.termsToMatch[i].identifier
        ).chosenMatchIdentifier
      } else {
        this.termsToMatch[i].chosenMatchIdentifier = null
        this.termsToMatch[i].errorMessage = ''
      }
    }
    if (this.showAnswer) {
      this.$nextTick(() => {
        this.convertMathJaxV2ToV3(this.$el)
        Promise.resolve(this.typesetMath(this.$el)).catch(error => console.error(error))
      })
    } else if (this.qtiJson.studentResponse) {
      // previously saved matches are shown in the buttons too
      this.$nextTick(() => this.termsToMatch.forEach(item => {
        if (item.chosenMatchIdentifier !== null) {
          this.typesetChosenMatch(item)
        }
      }))
    }
  },
  methods: {
    formatQuestionMediaPlayer,
    getAvailableMatches (item) {
      const chosenIdentifiers = this.termsToMatch
        .filter(termToMatch => termToMatch.chosenMatchIdentifier !== null)
        .map(termToMatch => termToMatch.chosenMatchIdentifier)
      return this.nonNullPossibleMatches.filter(possibleMatch => !chosenIdentifiers.includes(possibleMatch.identifier))
    },
    clearChosenMatch (item) {
      item.errorMessage = ''
      item.chosenMatchIdentifier = null
      // Close the dropdown by clicking the toggle button
      this.$nextTick(() => {
        const toggle = document.querySelector(`#matching-answer-${item.identifier} .btn`)
        if (toggle) toggle.click()
        this.typesetMatchLists()
      })
      this.$forceUpdate()
    },
    onDropdownShown (item) {
      this.typesetMatchList(item)
      if (!this.hasMediaPlayer) return
      this.$forceUpdate()
      const menu = document.querySelector('ul.dropdown-menu.show')
      if (menu) {
        menu.style.width = '250px'
        menu.style.minWidth = '250px'
      }
    },
    getMatchingFeedbacks () {
      if (!this.qtiJson?.termsToMatch) return
      for (let i = 0; i < this.qtiJson.termsToMatch.length; i++) {
        let termToMatch = this.qtiJson.termsToMatch[i]
        console.log(termToMatch)
      }
    },
    getChosenMatch (item) {
      const match = this.possibleMatches.find(
        possibleMatch => possibleMatch.identifier === item.chosenMatchIdentifier
      )
      if (!match) return 'Choose a match'
      const currentDomain = window.location.origin
      if (match.matchingTerm.includes(`${currentDomain}/question-media-player/`)) {
        return '&#9654; Audio selected'
      }
      return match.matchingTerm.replace('<p>', '').replace('</p>', '')
    },
    getChosenMatchTerm (item) {
      const match = this.possibleMatches.find(
        possibleMatch => possibleMatch.identifier === item.chosenMatchIdentifier
      )
      return match ? match.matchingTerm : ''
    },
    chosenMatchHasMediaPlayer (item) {
      if (item.chosenMatchIdentifier === null) return false
      const match = this.possibleMatches.find(
        possibleMatch => possibleMatch.identifier === item.chosenMatchIdentifier
      )
      if (!match) return false
      const currentDomain = window.location.origin
      return match.matchingTerm.includes(`${currentDomain}/question-media-player/`)
    },
    updateChosenMatch (item, possibleMatch) {
      item.errorMessage = ''
      item.chosenMatchIdentifier = possibleMatch.identifier
      // Close the dropdown by clicking the toggle button
      this.$nextTick(() => {
        const toggle = document.querySelector(`#matching-answer-${item.identifier} .btn`)
        if (toggle) toggle.click()
        $(`#matching-answer-${item.identifier}`).find('.dropdown-toggle')
          .removeClass('dropdown-toggle')
          .css('border-radius', '4px')
        this.typesetChosenMatch(item)
        this.typesetMatchLists()
      })
      this.$forceUpdate()
    },
    // The button's text is replaced with the chosen match's raw HTML, which MathJax hasn't seen
    // (it typesets the question once, when it loads), so typeset the button again.
    // A chosen match leaves every term's list and comes back when it's unchosen, as a new entry MathJax hasn't seen,
    // so the lists are typeset again whenever a choice changes (and when one is opened, in case).
    typesetMatchLists () {
      this.termsToMatch.forEach(item => this.typesetMatchList(item))
    },
    typesetMatchList (item) {
      const menu = this.$el.querySelector(`[id="matching-answer-${item.identifier}"] .dropdown-menu`)
      if (!menu) {
        return
      }
      this.convertMathJaxV2ToV3(menu)
      Promise.resolve(this.typesetMath(menu)).catch(error => console.error(error))
    },
    typesetChosenMatch (item) {
      const toggle = this.$el.querySelector(`[id="matching-answer-${item.identifier}__BV_toggle_"]`)
      if (!toggle) {
        return
      }
      this.convertMathJaxV2ToV3(toggle)
      Promise.resolve(this.typesetMath(toggle)).catch(error => console.error(error))
    }
  }
}
</script>

<style scoped>
.matching-table {
  table-layout: fixed;
}
.matching-table__term {
  width: 45%;
}
.matching-table__match {
  width: 55%;
}

/* A long chosen match wraps inside its column instead of widening it. The choice keeps its natural width (it isn't
   squeezed by the error message next to it once an answer is saved) and leaves room for the check mark. */
.matching-choice {
  flex-shrink: 0;
  max-width: calc(100% - 2.5rem);
}
.matching-answer {
  display: inline-block;
  max-width: 100%;
  margin: 0.5rem;
  padding: 0.375rem 0.75rem;
  border: 1px solid #28a745;
  border-radius: 4px;
  background-color: #d4edda;
}
.matching-answer >>> p:last-child {
  margin-bottom: 0;
}
.matching-answer >>> img {
  max-width: 100%;
  height: auto;
}
.matching-dropdown >>> .btn {
  white-space: normal;
  text-align: left;
}
.matching-dropdown >>> .btn img {
  max-width: 100%;
  height: auto;
}

/* Wider menu when media players are present */
.matching-dropdown-wide-menu {
  min-width: 480px !important;
  max-height: 60vh;
  overflow-y: auto;
}

/* Each option row */
.dropdown-match-item {
  padding: 6px 12px;
  border-bottom: 1px solid #e9ecef;
}
.dropdown-match-item:last-child {
  border-bottom: none;
}

/* "Clear selection" row shown once a match has been chosen */
.dropdown-match-item__clear {
  cursor: pointer;
  padding: 6px 0 6px 12px;
  color: #0d6efd;
  font-weight: 500;
  white-space: nowrap;
}
.dropdown-match-item__clear:hover {
  background-color: #f8f9fa;
  text-decoration: underline;
}

/* Text-only option */
.dropdown-match-item__text {
  cursor: pointer;
  padding: 4px 0;
}
.dropdown-match-item__text:hover {
  background-color: #f8f9fa;
}

/* Media (or mixed) row: player on top, Select button flush below */
.dropdown-match-item__media-row {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 8px 0;
}

/* Allow iframe interaction inside the menu */
.dropdown-match-item__player {
  display: block;
  pointer-events: auto;
}

/* Full-width Select button sits tight under the player */
.dropdown-match-item__select-btn {
  width: 100%;
}

/* Selected media player rendered below the dropdown toggle */
.chosen-media-player {
  width: 480px;
}

.chosen-media-player >>> iframe.question-media-player {
  display: block;
  min-height: 120px;
}
</style>

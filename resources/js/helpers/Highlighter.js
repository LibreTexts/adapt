import $ from 'jquery'

// A highlight word is saved twice: inside [brackets] in the prompt and as a response's text. The two can reach the page
// written differently: the editor saves "é" as "&eacute;", and the server turns the prompt's "&eacute;" back into "é"
// (when it re-signs image links) but leaves the responses alone. Unicode also has two ways to write an accented letter.
// So match by the text as it reads: entities decoded, then in one Unicode form.
export function highlightKey (text) {
  const decoded = new DOMParser().parseFromString(String(text), 'text/html').documentElement.textContent
  return decoded.normalize('NFC')
}

export function addHighlights (highlightedText, responses) {
  const unmatched = [...(responses || [])]
  return highlightedText.replace(/\[([^\]]*)]/g, (bracketed, text) => {
    const key = highlightKey(text)
    const index = unmatched.findIndex(response => highlightKey(response.text) === key)
    if (index === -1) {
      return bracketed
    }
    const response = unmatched.splice(index, 1)[0]
    let highlightedCss = 'color:black;cursor: pointer;background-color: #FEFDC9;padding: 2px 5px;line-height: 15px;height: 20px;'
    let highlightedClass = 'response'
    if (response.selected) {
      highlightedCss += 'border-color:black;border-width:2px;border-style:solid'
      highlightedClass += ' selected'
    }
    return `<a onclick="return false" tabindex="0" style="color:black"><span id="${response.identifier}" style="${highlightedCss}" class="${highlightedClass}">${response.text}</span></a>`
  })
}

const notSelectedCss = {
  'border-color': 'none',
  'border-width': '1px',
  'border-style': 'none'
}
const selectedCss = {
  'border-color': 'black',
  'border-width': '2px',
  'border-style': 'solid'
}

export function toggleSelected () {
  $('.response').on('click', function () {
    if ($(this).hasClass('selected')) {
      $(this).removeClass('selected')
      $(this).css(notSelectedCss)
    } else {
      $(this).addClass('selected')
      $(this).css(selectedCss)
    }
  })
}

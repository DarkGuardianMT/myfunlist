export function moveTabFocus(event, index) {
  const buttons = event.currentTarget.parentElement.querySelectorAll('[role="tab"]')
  const target = {
    Home: 0,
    End: buttons.length - 1,
    ArrowLeft: (index - 1 + buttons.length) % buttons.length,
    ArrowRight: (index + 1) % buttons.length,
  }[event.key]
  if (!Number.isInteger(target)) return
  event.preventDefault()
  buttons[target].focus()
}

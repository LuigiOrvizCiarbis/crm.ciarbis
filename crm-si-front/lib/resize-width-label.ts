/**
 * Cartel con el ancho en px que acompaña a una manija de arrastre (menú lateral, columna de
 * chats). Se dibuja directo en el DOM, igual que el ancho durante el arrastre: actualizarlo en
 * cada pointermove no re-renderiza React.
 */
export function showWidthLabel(target: HTMLElement, initial: number) {
  const label = document.createElement("div")
  label.setAttribute("aria-hidden", "true")
  label.dataset.testid = "resize-width-label"
  label.className =
    "pointer-events-none absolute top-1/2 right-3 z-30 -translate-y-1/2 rounded-md bg-foreground px-2 py-1 text-xs font-medium tabular-nums text-background shadow-md"
  label.textContent = `${initial} px`
  target.appendChild(label)
  return {
    update: (width: number) => {
      label.textContent = `${width} px`
    },
    remove: () => label.remove(),
  }
}

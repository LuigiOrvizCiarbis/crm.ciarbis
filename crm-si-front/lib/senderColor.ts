import type { CSSProperties } from "react"

/**
 * Color por autor (agentes y participantes de grupo), automático y sin límite:
 * el tono sale del id por proporción áurea sobre los tonos libres, así ids
 * consecutivos quedan lejos y cada persona tiene el mismo color en todos los chats.
 *
 * Se saltean los tonos que ya significan algo en una burbuja: cian/turquesa de
 * acción (las burbujas propias; 221 clásico, 195–198 en BIMS), violeta de la IA
 * y rojo de error.
 */
const RESERVED_HUES: ReadonlyArray<readonly [number, number]> = [
  [10, 40], // error
  [180, 240], // acción: burbujas propias
  [265, 305], // IA
]

// Proporción áurea sobre el tramo libre (no 137.5° fijos: con 230° libres eso
// es casi 3/5 de vuelta y repetiría color cada 5 ids).
const GOLDEN_RATIO_CONJUGATE = (Math.sqrt(5) - 1) / 2

const FREE_ARCS = freeArcs()
const FREE_SPAN = FREE_ARCS.reduce((total, [from, to]) => total + to - from, 0)

/** Tramos libres de la rueda, en orden; el último cruza 360 y vuelve a 0. */
function freeArcs(): Array<[number, number]> {
  const arcs: Array<[number, number]> = []
  let cursor = RESERVED_HUES[0][1]
  for (const [from, to] of RESERVED_HUES.slice(1)) {
    arcs.push([cursor, from])
    cursor = to
  }
  arcs.push([cursor, 360 + RESERVED_HUES[0][0]])
  return arcs
}

export function senderHue(id: number): number {
  let offset = ((id * GOLDEN_RATIO_CONJUGATE) % 1) * FREE_SPAN
  for (const [from, to] of FREE_ARCS) {
    if (offset < to - from) return Math.round(from + offset) % 360
    offset -= to - from
  }
  return FREE_ARCS[0][0]
}

/** Fija el tono del autor para las clases `sender*` del elemento y sus hijos. */
export function senderHueStyle(id: number): CSSProperties {
  return { "--sender-hue": senderHue(id) } as CSSProperties
}

/**
 * Tinte tenue de burbuja: lleva el texto normal del tema. Peor caso en los tonos
 * libres: foreground ≥ 11:1 y muted-foreground ≥ 4.7:1, en claro y oscuro.
 */
export const senderTint = "bg-[oklch(0.93_0.045_var(--sender-hue))] dark:bg-[oklch(0.31_0.05_var(--sender-hue))]"

/** Nombre del autor en su tono: ≥ 4.9:1 sobre el tinte, el fondo y una burbuja gris en todos los tonos libres. */
export const senderInk = "text-[oklch(0.47_0.13_var(--sender-hue))] dark:text-[oklch(0.8_0.12_var(--sender-hue))]"

/** Barra de una cita en el tono del autor. */
export const senderEdge = "border-[oklch(0.6_0.14_var(--sender-hue))] dark:border-[oklch(0.72_0.12_var(--sender-hue))]"

/** Barra de una cita dentro de la burbuja propia (fondo de acción): tono claro que se ve sobre él. */
export const senderEdgeOnAccent = "border-[oklch(0.88_0.1_var(--sender-hue))]"

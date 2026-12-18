const formatters = new Map<string, Intl.NumberFormat>()

/**
 * Contador exacto con separador de miles del idioma activo (es: 1.234, en: 1,234).
 * `useGrouping: "always"` porque CLDR no agrupa los números de 4 cifras en español.
 */
export function formatCount(count: number, language: string): string {
  let formatter = formatters.get(language)
  if (!formatter) {
    formatter = new Intl.NumberFormat(language, { useGrouping: "always" })
    formatters.set(language, formatter)
  }
  return formatter.format(count)
}

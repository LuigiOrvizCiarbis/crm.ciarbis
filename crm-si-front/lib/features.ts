/**
 * Interruptores de funciones que están apagadas por ahora en la interfaz, sin
 * borrar su lógica ni sus datos.
 */

/**
 * Clientes en Contactos: el selector "Todos | Clientes" (barra, menú ⋯ y
 * filtros del teléfono) y las tarjetas de cobranzas Al día / Por vencer /
 * Vencidos. Apagado desde V5.15.4: Clientes se va a mostrar en Finanzas cuando
 * se rehaga. El backend sigue calculando el resumen y aceptando
 * `billing=clients`; para volver a mostrarlo alcanza con ponerlo en true.
 */
export const CONTACTS_CLIENTS_UI_ENABLED = false

/**
 * Ajustes › Cobranza (plantillas de avisos de pago): oculta para todos los
 * roles, owner incluido, desde V5.14.4 hasta que se rehaga Finanzas. Sale del
 * índice y del menú de Ajustes, y /configuracion/cobranza vuelve a Ajustes.
 * Las plantillas, las automatizaciones de cobranza y los endpoints siguen
 * igual, así que los avisos que ya están andando se siguen mandando. Para
 * volver a mostrarla alcanza con ponerlo en true.
 */
export const BILLING_SETTINGS_UI_ENABLED = false

/** Secciones de Ajustes apagadas: su ruta directa redirige al índice. */
export const HIDDEN_SETTINGS_SLUGS: readonly string[] = BILLING_SETTINGS_UI_ENABLED ? [] : ["cobranza"]

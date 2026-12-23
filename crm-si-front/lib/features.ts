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

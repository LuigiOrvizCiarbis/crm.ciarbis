<?php

namespace App\Enums;

/**
 * Qué vio mal un operador en una respuesta de la IA: al tomar la conversación
 * o al calificarla con 👎. Los valores son las categorías de los scores en
 * Langfuse: cambiarlos parte el historial en dos.
 */
enum AiInterventionReason: string
{
    case WrongAnswer = 'wrong_answer';
    case MissingInfo = 'missing_info';
    case CustomerAskedForHuman = 'customer_asked_human';
    case Other = 'other';
}

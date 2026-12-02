<?php

namespace App\Enums;

/**
 * Por qué un operador tomó una conversación que venía atendiendo la IA. Los
 * valores son las categorías del score en Langfuse: cambiarlos parte el
 * historial en dos.
 */
enum AiInterventionReason: string
{
    case WrongAnswer = 'wrong_answer';
    case MissingInfo = 'missing_info';
    case CustomerAskedForHuman = 'customer_asked_human';
    case Other = 'other';
}

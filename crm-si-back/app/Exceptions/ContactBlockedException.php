<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/**
 * Envío a un contacto bloqueado. Es un InvalidArgumentException (error de
 * negocio): los controllers y jobs que ya los manejan lo devuelven como 422 o
 * marcan el envío como fallido; el resto cae en render().
 */
class ContactBlockedException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('El contacto está bloqueado.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}

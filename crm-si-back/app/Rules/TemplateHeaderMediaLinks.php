<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * URL del archivo de encabezado (image/video/document) en los componentes de
 * envío de una plantilla. Meta rechaza con "(#100) Param
 * template.components.parameters.image.link is not a valid URI" una URL sin
 * esquema (`www.…`), con espacios u otros caracteres sin codificar: validarla
 * al recibirla evita que una difusión falle en cada destinatario.
 *
 * Va como regla de `components` y no como `components.*.parameters.*.image.link`:
 * con una regla anidada, `validated()` descarta todo lo que no valida (tipo,
 * id del archivo, parámetros del body) y la difusión sale sin componentes.
 */
class TemplateHeaderMediaLinks implements ValidationRule
{
    public const MESSAGE = 'La URL del archivo de encabezado no es válida: pegá la dirección completa (https://…), sin espacios.';

    private const KINDS = ['image', 'video', 'document'];

    private const MAX_LENGTH = 2000;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        foreach (is_array($value) ? $value : [] as $component) {
            foreach ((array) ($component['parameters'] ?? []) as $parameter) {
                foreach (self::KINDS as $kind) {
                    if (is_array($parameter) && array_key_exists('link', (array) ($parameter[$kind] ?? [])) && ! $this->validLink($parameter[$kind]['link'])) {
                        $fail(self::MESSAGE);

                        return;
                    }
                }
            }
        }
    }

    private function validLink(mixed $link): bool
    {
        return is_string($link) && strlen($link) <= self::MAX_LENGTH && Str::isUrl($link, ['http', 'https']);
    }
}

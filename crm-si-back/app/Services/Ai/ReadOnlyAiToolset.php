<?php

namespace App\Services\Ai;

/**
 * Herramientas para el borrador que revisa una persona: sólo las que
 * consultan. Las que le mandan algo al cliente (catálogo, fichas, link de
 * pago) o cambian datos (turnos) actuarían antes de que la persona decida.
 */
final class ReadOnlyAiToolset implements AiToolset
{
    private const DRAFT_RULE = 'BORRADOR: estás redactando una respuesta que una persona del equipo revisa antes de enviarla. '
        .'Sólo podés usar herramientas de consulta: no podés mandar catálogo, fichas, formularios ni links, ni agendar o cambiar turnos. '
        .'Si hace falta, escribí la respuesta como si la persona fuera a hacerlo; nunca digas que ya lo hiciste.';

    /** @var list<AiTool> */
    private readonly array $definitions;

    public function __construct(private readonly AiToolset $toolset)
    {
        $this->definitions = array_values(array_filter($toolset->definitions(), fn (AiTool $tool) => $tool->readOnly));
    }

    public function definitions(): array
    {
        return $this->definitions;
    }

    public function call(string $name, array $input): string
    {
        foreach ($this->definitions as $tool) {
            if ($tool->name === $name) {
                return $this->toolset->call($name, $input);
            }
        }

        return 'Herramienta no disponible en un borrador.';
    }

    public function promptSection(): string
    {
        return implode("\n\n", array_filter([$this->toolset->promptSection(), self::DRAFT_RULE], fn (string $section) => $section !== ''));
    }

    public function fallbackMessage(): ?string
    {
        return null;
    }

    public function deliveredReply(): ?string
    {
        return null;
    }
}

<?php

namespace App\Services\Ai\LeadQualification;

use Carbon\CarbonImmutable;

/** Un mensaje de la conversación del contacto, ya convertido a texto. */
final readonly class TranscriptLine
{
    public const AUTHOR_CONTACT = 'contact';

    public const AUTHOR_SELLER = 'seller';

    /** Respuestas automáticas, plantillas y automatizaciones: contexto, nunca evidencia. */
    public const AUTHOR_BOT = 'bot';

    private const AUTHOR_LABELS = [
        self::AUTHOR_CONTACT => 'Cliente',
        self::AUTHOR_SELLER => 'Vendedor',
        self::AUTHOR_BOT => 'Bot',
    ];

    public function __construct(
        public CarbonImmutable $at,
        public string $channel,
        public string $author,
        public string $text,
    ) {}

    public function render(): string
    {
        return sprintf('[%s · %s · %s] %s', $this->at->format('Y-m-d H:i'), $this->channel, self::AUTHOR_LABELS[$this->author], $this->text);
    }

    /** @return array{at: string, channel: string, author: string, text: string} */
    public function toArray(): array
    {
        return [
            'at' => $this->at->toIso8601String(),
            'channel' => $this->channel,
            'author' => $this->author,
            'text' => $this->text,
        ];
    }

    /** @param  array{at: string, channel: string, author: string, text: string}  $data */
    public static function fromArray(array $data): self
    {
        return new self(CarbonImmutable::parse($data['at']), $data['channel'], $data['author'], $data['text']);
    }
}

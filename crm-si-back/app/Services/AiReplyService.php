<?php

namespace App\Services;

use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Models\AdReferral;
use App\Models\AiConfig;
use App\Models\Conversation;
use App\Models\HumanHandoff;
use App\Models\Message;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Ai\AiProviderFactory;
use App\Services\Ai\AiReplyDecision;
use App\Services\Ai\AiToolset;
use App\Services\Ai\AiToolsetGroup;
use App\Services\Ai\BotPrompt;
use App\Services\Ai\CatalogProductSearch;
use App\Services\Ai\ConversationProducts;
use App\Services\Ai\InboundAudioTranscriber;
use App\Services\Ai\ReadOnlyAiToolset;
use App\Services\Commerce\CommerceToolsetFactory;
use App\Services\Observability\Langfuse\LangfuseNames;
use App\Services\Observability\Langfuse\LangfusePrompts;
use App\Services\Observability\Langfuse\LangfuseTracer;
use App\Services\Observability\Langfuse\ObservationType;
use App\Services\Observability\Langfuse\PromptVersion;
use App\Services\Scheduling\AppointmentToolsetFactory;
use App\Services\Shipping\ShippingQuoteToolsetFactory;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Genera respuestas automáticas de IA para conversaciones entrantes.
 *
 * Arma el historial multi-turno desde la tabla messages del CRM
 * (INBOUND => role user, OUTBOUND => role assistant) y delega la llamada al
 * driver del proveedor configurado por el tenant (Claude, OpenAI, etc.).
 */
class AiReplyService
{
    public function __construct(
        private readonly CatalogProductSearch $catalogSearch,
        private readonly AppointmentToolsetFactory $appointmentToolsets,
        private readonly CommerceToolsetFactory $commerceToolsets,
        private readonly ShippingQuoteToolsetFactory $shippingToolsets,
        private readonly LangfusePrompts $prompts,
        private readonly InboundAudioTranscriber $audioTranscriber,
        private readonly PhoneLocationResolver $phoneLocations,
        private readonly ConversationProducts $conversationProducts,
    ) {}

    /**
     * DEFAULT_SYSTEM_PROMPT, HISTORY_OVERRIDE_RULE y HANDOFF_RULE son el
     * respaldo y el texto inicial: el vigente se edita en Langfuse (BotPrompt).
     */
    public const DEFAULT_SYSTEM_PROMPT = 'Sos un asistente de atención al cliente que responde mensajes de WhatsApp '
        .'en nombre de la empresa. Respondé en el mismo idioma del cliente, de forma breve, cordial y útil. '
        .'Si no sabés algo o el cliente pide hablar con una persona, derivá la conversación al equipo. '
        .'Nunca inventes precios, promociones ni datos de la empresa.';

    /**
     * Regla anti-contaminación de historial. Cuando el tenant actualiza su
     * prompt con la conversación ya empezada, el historial queda lleno de
     * respuestas viejas del bot diciendo "no tengo esa información" y el
     * modelo imita ese patrón en vez de usar el prompt nuevo. Tiene que ir
     * al FINAL del system prompt (después del catálogo): probado en prod,
     * en el medio del prompt no alcanza para revertir el patrón.
     */
    public const HISTORY_OVERRIDE_RULE = 'IMPORTANTE — REGLA FINAL: La información de este system prompt es la '
        .'única fuente de verdad y SIEMPRE prevalece sobre lo dicho antes en la conversación. Si en mensajes '
        .'anteriores respondiste que no tenías o no sabías algún dato (horarios, direcciones, sucursales, '
        .'servicios, productos) que SÍ figura acá arriba, eso fue un error: ignorá esas respuestas y contestá '
        .'ahora con los datos de este prompt. Los productos de este prompt son solo los resultados de búsqueda de '
        .'los últimos mensajes: que un producto del que ya hablaste no aparezca acá no significa que no exista ni '
        .'que te hayas equivocado. Nunca desmientas lo que dijiste de un producto por eso.';

    /**
     * Refuerzo de la regla anterior, anexado al último mensaje del cliente.
     * Con muchas negativas viejas acumuladas en el historial, la regla en el
     * system prompt sola no alcanza (probado en prod con ~8 negativas: el
     * modelo seguía imitando su propio patrón). La misma instrucción dentro
     * del turno user sí lo revierte. El cliente de WhatsApp nunca ve esto:
     * solo viaja en el payload a la API.
     */
    public const HISTORY_OVERRIDE_NOTE = '[Nota del sistema: respondé usando la información del system prompt '
        .'vigente, aunque en mensajes anteriores hayas dicho que no la tenías.]';

    /**
     * Cómo ve la IA un audio del cliente: lo que dijo va a continuación. Sin
     * la palabra "transcripto": con ella el modelo le hablaba al cliente de
     * "la transcripción" en vez de responderle (ver VOICE_NOTE_RULE).
     */
    public const AUDIO_TRANSCRIPT_PREFIX = '[Mensaje de voz del cliente]: ';

    /**
     * Audio del cliente sin transcripción usable. Sin esto el audio no llegaba
     * al modelo y un audio solo quedaba sin respuesta: así pide que lo escriba.
     */
    public const AUDIO_UNHEARD = '[El cliente envió un audio que no se pudo escuchar]';

    /** Va en el system prompt solo si en el historial hay un audio del cliente. */
    public const VOICE_NOTE_RULE = 'MENSAJES DE VOZ: los audios del cliente te llegan como texto, marcados con '
        .'"[Mensaje de voz del cliente]". Respondé a lo que dijo como si lo hubieras escuchado. Nunca menciones '
        .'transcripciones ni digas que el audio no te llegó. Si ves "[El cliente envió un audio que no se pudo escuchar]", '
        .'pedile que te lo escriba.';

    /**
     * Cómo ve la IA un archivo (PDF, Excel…): sabe que llegó y cómo se llama,
     * pero no su contenido. Antes los archivos no llegaban al modelo y un
     * archivo solo quedaba sin respuesta.
     */
    public const FILE_NOTICE = '[El cliente envió un archivo: %s. No podés abrirlo ni ver su contenido.]';

    /** Un video: el modelo no lo ve, solo sabe que llegó (y su texto, si trae). */
    public const VIDEO_NOTICE = '[El cliente envió un video. No podés verlo.]';

    /** Contacto compartido: nombre y teléfono de cada tarjeta, p. ej. alguien que el cliente recomienda. */
    public const CONTACT_NOTICE = '[El cliente compartió un contacto: %s]';

    /**
     * Variable de la plantilla de Configuración → Asistente IA. Sin reemplazo
     * llegaba literal al modelo ("Sos el asistente de atención de {{tenant_name}}").
     */
    private const TENANT_NAME_PLACEHOLDER = '{{tenant_name}}';

    /**
     * Encabezado de la información del sitio web del tenant. Va después de sus
     * instrucciones y, si se contradicen, prevalecen las instrucciones.
     */
    public const WEBSITE_CONTEXT_HEADER = "## Información de la empresa (sitio web)\n"
        .'Datos tomados del sitio web de la empresa. Si contradicen las instrucciones de arriba, prevalecen las instrucciones.';

    /**
     * Encabezado del anuncio de Meta por el que entró el cliente. Con un
     * anuncio "Click to WhatsApp" el primer mensaje es un texto automático
     * ("Quiero más información") y sin esto el modelo no sabía de qué
     * producto o propiedad le preguntaban.
     */
    public const AD_CONTEXT_HEADER = "## Anuncio por el que escribió el cliente\n"
        .'El cliente llegó tocando este anuncio de la empresa. Si pide información sin decir de qué (por ejemplo '
        .'"Quiero más información"), asumí que es sobre lo que muestra el anuncio.';

    /** Tope del texto del anuncio en el prompt: Meta no lo limita y viaja en cada respuesta. */
    private const AD_BODY_MAX_CHARS = 1000;

    /**
     * Zona deducida de la característica del teléfono del cliente, para hablar
     * de envíos sin preguntarle de dónde es. Es donde se dio de alta la línea,
     * no donde vive hoy: por eso el modelo propone la localidad y la confirma.
     * {{location}} se reemplaza por la zona; la versión editada en Langfuse
     * tiene que conservarlo.
     */
    public const LOCATION_RULE = "## Ubicación probable del cliente\n"
        .'Por la característica de su teléfono, el cliente probablemente es de {{location}}. Usalo para orientar lo que depende de '
        .'dónde está (envíos, costo y plazo de entrega, sucursal o zona de cobertura) sin preguntarle de dónde es. Es donde '
        .'se dio de alta su línea, no necesariamente donde vive: antes de cotizar o confirmar un envío, confirmá el destino '
        .'proponiendo esa localidad (por ejemplo "¿El envío sería a Córdoba?"). Si el cliente dice otra ubicación, vale la suya. '
        .'No le digas que la sacaste de su número.';

    private const LOCATION_PLACEHOLDER = '{{location}}';

    /**
     * Traduce el "derivá" de cualquier prompt de tenant a la herramienta: el
     * texto del modelo no deriva nada. Sin esto, un prompt como "si falta una
     * tarifa, derivá al equipo" hace que el modelo lo prometa sólo en texto y
     * la IA siga contestando. Va sólo en la llamada que ofrece la herramienta.
     */
    public const HANDOFF_RULE = 'DERIVACIÓN A UNA PERSONA: derivar, pasar la consulta al equipo, que lo contacte un asesor '
        .'o que una persona le responda significa usar la herramienta request_human_handoff en esta misma respuesta. '
        .'Nunca le digas al cliente que una persona lo va a atender o le va a pasar un dato sin usarla.';

    /**
     * Genera el borrador de respuesta que revisa una persona, o null si no se
     * pudo. Nunca lanza: los drivers loguean y devuelven null para no romper el flujo.
     *
     * Sólo ofrece herramientas de consulta (p. ej. horarios libres): las que
     * mandan algo al cliente o cambian datos actuarían antes de que la persona
     * revise el borrador.
     */
    public function respond(Conversation $conversation, AiConfig $config): ?string
    {
        $model = $config->model ?: $config->provider->defaultModel();

        // Si el modelo no procesa imágenes, las fotos entrantes se mandan como
        // placeholder de texto en vez de bloque visual: un modelo text-only
        // rechaza contenido multimodal y generate() devolvería null.
        $allowImages = $config->provider->modelSupportsVision($model);

        $messages = $this->buildHistory($conversation, $allowImages);

        if (empty($messages)) {
            return null;
        }

        $provider = AiProviderFactory::make($config);

        if (! $provider) {
            return null;
        }

        $toolset = $this->toolsetFor($conversation, $config);
        $toolset = $toolset ? new ReadOnlyAiToolset($toolset) : null;

        $systemPrompt = $this->systemPrompt($config, $conversation->tenant_id, (string) $conversation->tenant?->name, $messages, $toolset, ad: $this->latestAd($conversation), location: $this->leadLocation($conversation), conversationId: $conversation->id);
        // Input del raíz del trace (si hay uno activo) = el mensaje del cliente; el prompt completo queda en cada generación.
        $this->tracer()->current()->input($this->lastCustomerText($messages));

        return $provider->generate(
            $messages,
            $systemPrompt,
            $model,
            $toolset?->definitions() ? $toolset : null,
        );
    }

    /** Herramientas de agenda, venta y envíos disponibles en la conversación, o null si no hay ninguna. */
    private function toolsetFor(Conversation $conversation, AiConfig $config): ?AiToolsetGroup
    {
        $toolsets = array_filter([
            $this->appointmentToolsets->forConversation($conversation),
            $this->commerceToolsets->forConversation($conversation),
            $this->shippingToolsets->forConversation($conversation, $config->human_handoff_enabled !== false),
        ]);

        return $toolsets === [] ? null : new AiToolsetGroup(...$toolsets);
    }

    /**
     * Respuesta de autoreply en una sola llamada al modelo (más las rondas de
     * herramientas). Con herramientas, la derivación es una herramienta más
     * del mismo loop: antes había una llamada previa solo para decidir si
     * derivar, y su texto se descartaba. La
     * derivación conoce la agenda: "quiero cambiar mi turno" lo resuelve el
     * bot con sus herramientas, no un humano.
     */
    public function decide(Conversation $conversation, AiConfig $config): AiReplyDecision
    {
        $model = $config->model ?: $config->provider->defaultModel();
        $allowImages = $config->provider->modelSupportsVision($model);
        $messages = $this->buildHistory($conversation, $allowImages);
        if (empty($messages)) {
            return AiReplyDecision::reply(null);
        }
        $provider = AiProviderFactory::make($config);
        if (! $provider) {
            return AiReplyDecision::reply(null);
        }

        // Con la derivación apagada para el tenant, ni la herramienta ni su regla se ofrecen.
        $offerHandoff = $config->human_handoff_enabled !== false;
        $toolset = $this->toolsetFor($conversation, $config);
        $systemPrompt = $this->systemPrompt($config, $conversation->tenant_id, (string) $conversation->tenant?->name, $messages, $toolset, $offerHandoff, $this->latestAd($conversation), $this->leadLocation($conversation), $conversation->id);
        $this->tracer()->current()->input($this->lastCustomerText($messages));

        if (! $toolset) {
            return $provider->decide($messages, $systemPrompt, $model, $offerHandoff);
        }

        $decision = $provider->decideWithTools($messages, $systemPrompt, $model, $toolset, $offerHandoff);
        if ($decision->requestsHandoff() || $decision->reply !== null) {
            return $decision;
        }

        // Una herramienta actuó (p. ej. reservó un turno) pero el modelo no
        // redactó la respuesta: el cliente igual tiene que enterarse. Si la
        // respuesta ya salió con una herramienta, sólo queda el aviso de otra.
        $fallback = $toolset->fallbackMessage();

        return $fallback === null && $decision->wasDelivered() ? $decision : AiReplyDecision::reply($fallback);
    }

    /**
     * Mime types de imagen que los modelos de visión aceptan. Un mime fuera de
     * esta lista degrada a placeholder de texto.
     */
    private const SUPPORTED_IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    private const CATALOG_HEADER = "## Productos relacionados con la consulta\n"
        .'Resultados del catálogo actual para el último mensaje. Usá solo datos del catálogo de este prompt; '
        ."no inventes productos ni precios.\n";

    /**
     * La búsqueda sigue el último mensaje del cliente: lo hablado antes sale de
     * esa lista. Sin esta sección, ante "¿me pasás el link?" la IA (que toma
     * el prompt como única verdad) desmentía precios que había dado bien.
     */
    private const EARLIER_CATALOG_HEADER = "## Productos de mensajes anteriores\n"
        .'También son del catálogo actual: lo que ya dijiste de estos productos sigue valiendo, no lo desmientas. '
        ."La lista tiene un tope: un producto mencionado antes que no figure acá también sigue valiendo.\n";

    private const MORE_MATCHES = "\n- Hay más productos coincidentes; ofrecé precisar nombre, código o categoría.";

    /** Mensajes anteriores del cliente cuyos productos siguen en el contexto. */
    private const EARLIER_CATALOG_TURNS = 3;

    /**
     * Últimos N mensajes en orden cronológico, mapeados a roles de la API.
     * La API exige que el primer mensaje sea "user" y no acepta contenidos vacíos.
     *
     * El texto viaja como string plano; las imágenes entrantes viajan como lista
     * de bloques neutrales {type: 'text'|'image', ...} que cada driver traduce al
     * formato multimodal de su API. Para acotar costo, solo las últimas
     * AI_MAX_IMAGES imágenes se envían como bloque visual; las más viejas (o las
     * que no se pueden leer/soportar) degradan a un placeholder de texto.
     *
     * $allowImages=false (modelo text-only) fuerza que TODAS las imágenes
     * degraden a placeholder: mandar bloques visuales a un modelo sin visión
     * haría que generate() devuelva null en vez de responder.
     *
     * @return array<int, array{role: string, content: string|array<int, array<string, mixed>>}>
     */
    private function buildHistory(Conversation $conversation, bool $allowImages = true): array
    {
        $maxHistory = (int) config('services.ai.max_history', 20);

        $recent = $conversation->messages()
            ->withoutTrashed()
            ->whereIn('message_type', MessageType::readByAi())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($maxHistory)
            ->get()
            ->reverse()
            ->values();

        $this->audioTranscriber->transcribePending($recent, $conversation->tenant_id);

        // Solo las últimas imágenes ENTRANTES van como bloque visual (contadas
        // de la más reciente hacia atrás). Marcamos sus IDs para decidir al
        // construir. Con un modelo text-only no se marca ninguna: todas degradan
        // a texto. Las imágenes salientes (mandadas por un humano/bot) nunca son
        // visuales: los bloques de imagen de OpenAI/Anthropic son user-content y
        // en un turno assistant harían fallar generate().
        $maxImages = $allowImages ? (int) config('services.ai.max_images', 3) : 0;
        $visualImageIds = $recent
            ->filter(fn (Message $m) => $m->message_type === MessageType::Image
                && $m->direction === MessageDirection::INBOUND)
            ->reverse()
            ->take($maxImages)
            ->pluck('id')
            ->all();

        $handoffs = $this->handoffsSince($conversation, $recent->first()?->created_at);
        $messages = [];
        foreach ($recent as $message) {
            $entry = $this->historyEntry($message, in_array($message->id, $visualImageIds, true));
            if ($entry === null) {
                continue;
            }

            // La nota va en el primer mensaje nuestro después de la derivación
            // (el aviso del bot o la respuesta de la persona del equipo).
            while ($entry['role'] === 'assistant' && $handoffs !== [] && $handoffs[0]->created_at <= $message->created_at) {
                $entry['content'] = $this->appendNote($entry['content'], $this->handoffNote(array_shift($handoffs)));
            }
            $messages[] = $entry;
        }

        // El primer mensaje debe ser del usuario: recortar turnos assistant iniciales.
        while (! empty($messages) && $messages[0]['role'] !== 'user') {
            array_shift($messages);
        }

        // Si el último turno no es del contacto no hay nada nuevo que responder.
        if (empty($messages) || end($messages)['role'] !== 'user') {
            return [];
        }

        // Solo hay riesgo de contaminación si el bot ya habló en el historial.
        $hasAssistantTurns = collect($messages)->contains(fn ($m) => $m['role'] === 'assistant');

        if ($hasAssistantTurns) {
            $lastIndex = count($messages) - 1;
            $messages[$lastIndex]['content'] = $this->appendNote($messages[$lastIndex]['content'], self::HISTORY_OVERRIDE_NOTE);
        }

        return $messages;
    }

    /**
     * Derivaciones creadas dentro de la ventana del historial, de la más vieja
     * a la más nueva.
     *
     * @return list<HumanHandoff>
     */
    private function handoffsSince(Conversation $conversation, ?CarbonInterface $since): array
    {
        if ($since === null) {
            return [];
        }

        return $conversation->humanHandoffs()
            ->where('created_at', '>=', $since)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * En el historial la derivación es solo un texto del bot ("te paso con el
     * equipo"): sin esta nota el modelo deducía que no había pasado, se
     * desdecía ("no te derivé") y volvía a ofrecerla como pendiente.
     */
    private function handoffNote(HumanHandoff $handoff): string
    {
        $outcome = match ($handoff->status) {
            'resolved' => 'una persona del equipo tomó la conversación y respondió',
            'cancelled' => 'después la derivación se cerró y volviste a atender vos',
            default => 'el equipo todavía no respondió',
        };
        $summary = trim((string) $handoff->summary);

        return '[Nota interna, el cliente no la ve: acá la conversación se derivó a una persona del equipo'
            .($summary !== '' ? " ({$summary})" : '').'; '.$outcome.'. La derivación sí se hizo: '
            .'no digas que no ocurrió ni la ofrezcas como algo pendiente.]';
    }

    /**
     * Convierte un mensaje en una entrada de historial, o null si no aporta nada
     * (texto vacío). Las imágenes marcadas como "visuales" van como bloque de
     * imagen; el resto degrada a un placeholder de texto.
     *
     * @return array{role: string, content: string|array<int, array<string, mixed>>}|null
     */
    private function historyEntry(Message $message, bool $asVisual): ?array
    {
        $role = $message->direction === MessageDirection::INBOUND ? 'user' : 'assistant';
        $caption = trim((string) $message->content);

        if ($message->message_type === MessageType::Audio) {
            return ['role' => $role, 'content' => $this->audioText($message)];
        }

        if ($message->message_type === MessageType::Document) {
            return ['role' => $role, 'content' => $this->withCaption($this->fileNotice($message), $caption)];
        }

        if ($message->message_type === MessageType::Video) {
            $notice = $message->direction === MessageDirection::INBOUND ? self::VIDEO_NOTICE : '[Se envió un video al cliente]';

            return ['role' => $role, 'content' => $this->withCaption($notice, $caption)];
        }

        if ($message->message_type === MessageType::Contacts) {
            return ['role' => $role, 'content' => $this->contactNotice($message)];
        }

        if ($message->message_type !== MessageType::Image) {
            $text = $this->withSentCards($message, $caption);

            return $text === '' ? null : ['role' => $role, 'content' => $text];
        }

        $imageBlock = $asVisual ? $this->imageBlock($message) : null;

        if ($imageBlock === null) {
            // Imagen no enviable como bloque (saliente, vieja, ilegible o mime no
            // soportado): el modelo al menos sabe que hubo una imagen. El texto
            // refleja quién la mandó para no confundir al modelo.
            $placeholder = $message->direction === MessageDirection::INBOUND
                ? '[El cliente envió una imagen]'
                : '[Se envió una imagen al cliente]';
            $content = $this->withCaption($placeholder, $caption);

            return ['role' => $role, 'content' => $content];
        }

        $blocks = [$imageBlock];
        if ($caption !== '') {
            $blocks[] = ['type' => 'text', 'text' => $caption];
        }

        return ['role' => $role, 'content' => $blocks];
    }

    /** Los audios del equipo no se transcriben: el modelo solo sabe que hubo uno. */
    private function audioText(Message $message): string
    {
        if ($message->direction !== MessageDirection::INBOUND) {
            return '[Se envió un audio al cliente]';
        }

        $transcript = trim((string) $message->transcript);

        return $transcript === '' ? self::AUDIO_UNHEARD : self::AUDIO_TRANSCRIPT_PREFIX.$transcript;
    }

    private function fileNotice(Message $message): string
    {
        $name = trim((string) $message->media_filename) ?: 'sin nombre';

        return $message->direction === MessageDirection::INBOUND
            ? sprintf(self::FILE_NOTICE, $name)
            : "[Se envió un archivo al cliente: {$name}]";
    }

    /**
     * Cada tarjeta como "Nombre (teléfono)". Los corchetes se sacan para no
     * cortar el aviso, que la búsqueda del catálogo reconoce por ellos.
     */
    private function contactNotice(Message $message): string
    {
        $cards = array_map(function (mixed $card): string {
            $name = trim((string) ($card['name']['formatted_name'] ?? '')) ?: 'sin nombre';
            $phone = trim((string) ($card['phones'][0]['phone'] ?? ''));

            return str_replace(['[', ']'], '', $phone === '' ? $name : "{$name} ({$phone})");
        }, array_values((array) $message->contacts));
        $description = $cards === [] ? 'sin datos' : implode('; ', $cards);

        return $message->direction === MessageDirection::INBOUND
            ? sprintf(self::CONTACT_NOTICE, $description)
            : "[Se compartió un contacto con el cliente: {$description}]";
    }

    private function withCaption(string $notice, string $caption): string
    {
        return $caption === '' ? $notice : $notice."\n".$caption;
    }

    /**
     * Las fichas o el catálogo que salieron con el mensaje. Sin esto el modelo
     * solo veía el texto ("Te mando opciones…"), dudaba de haberlas enviado y
     * las volvía a mandar.
     */
    private function withSentCards(Message $message, string $text): string
    {
        $interactive = (array) $message->interactive;
        if ($message->direction !== MessageDirection::OUTBOUND) {
            return $text;
        }

        $note = match ($interactive['kind'] ?? null) {
            'catalog' => '[Se envió el catálogo completo]',
            'products' => $this->sentCardsNote((array) ($interactive['items'] ?? [])),
            default => null,
        };

        return $note === null ? $text : trim($text."\n".$note);
    }

    /** @param  array<int, mixed>  $items */
    private function sentCardsNote(array $items): ?string
    {
        $names = array_values(array_unique(array_filter(array_map(
            fn (mixed $item): string => trim((string) ($item['name'] ?? '')),
            $items,
        ))));

        return $names === [] ? null : '[Se enviaron las fichas: '.str_replace(['[', ']'], '', implode(', ', $names)).']';
    }

    /**
     * Bloque neutral de imagen {type: 'image', mime, data} con el binario en
     * base64 leído del disco público, o null si no se puede leer, el mime no es
     * soportado o excede el tope de tamaño. Nunca lanza.
     *
     * @return array{type: string, mime: string, data: string}|null
     */
    private function imageBlock(Message $message): ?array
    {
        $mime = (string) $message->media_mime_type;

        if (! in_array($mime, self::SUPPORTED_IMAGE_MIMES, true)) {
            return null;
        }

        $path = $message->publicDiskPath();

        if ($path === null || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        $maxBytes = (int) config('services.ai.max_image_bytes', 5242880);

        try {
            if (Storage::disk('public')->size($path) > $maxBytes) {
                return null;
            }

            $binary = Storage::disk('public')->get($path);
        } catch (\Throwable $e) {
            Log::warning('AiReplyService: no se pudo leer imagen para el historial', [
                'message_id' => $message->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($binary === null || $binary === '') {
            return null;
        }

        return [
            'type' => 'image',
            'mime' => $mime,
            'data' => base64_encode($binary),
        ];
    }

    /**
     * Anexa una nota interna a un turno. Si el contenido es multimodal, la
     * nota va en un bloque de texto (nuevo o el existente); si es string
     * plano, se concatena.
     *
     * @param  string|array<int, array<string, mixed>>  $content
     * @return string|array<int, array<string, mixed>>
     */
    private function appendNote(string|array $content, string $note): string|array
    {
        if (is_string($content)) {
            return $content."\n\n".$note;
        }

        // Buscar el último bloque de texto para anexar ahí.
        for ($i = count($content) - 1; $i >= 0; $i--) {
            if (($content[$i]['type'] ?? null) === 'text') {
                $content[$i]['text'] .= "\n\n".$note;

                return $content;
            }
        }

        // No había bloque de texto (imagen sin caption): agregar uno.
        $content[] = ['type' => 'text', 'text' => $note];

        return $content;
    }

    /** @param  string  $tenantName  Reemplaza {{tenant_name}}; viene de la relación ya cargada de la conversación. */
    private function systemPrompt(AiConfig $config, int $tenantId, string $tenantName, array $messages, ?AiToolset $toolset = null, bool $offersHandoff = false, ?AdReferral $ad = null, ?string $location = null, ?int $conversationId = null): string
    {
        $base = $this->basePrompt($config, $tenantId);
        $voiceNoteRule = $this->hasCustomerAudio($messages) ? $this->prompts->resolve(BotPrompt::VoiceNoteRule) : null;
        $handoffRule = $offersHandoff ? $this->prompts->resolve(BotPrompt::HandoffRule) : null;
        $locationRule = $location !== null ? $this->prompts->resolve(BotPrompt::LocationRule) : null;
        $historyRule = $this->prompts->resolve(BotPrompt::HistoryOverrideRule);
        $this->tracePromptVersions($base, array_filter([$voiceNoteRule, $handoffRule, $locationRule, $historyRule]));

        $sections = array_filter([
            self::withTenantName(trim($base->text), $tenantName),
            $this->websiteSection($config),
            $this->adSection($ad),
            $locationRule === null ? '' : str_replace(self::LOCATION_PLACEHOLDER, $location, $locationRule->text),
            $this->catalogSection($tenantId, $messages, $ad, $conversationId),
            $toolset?->promptSection() ?? '',
            $voiceNoteRule?->text ?? '',
            $handoffRule?->text ?? '',
        ], fn (string $section) => $section !== '');

        // HISTORY_OVERRIDE_RULE siempre al final (ver su comentario).
        return implode("\n\n", $sections)."\n\n".$historyRule->text;
    }

    /** @param  array<int, array{role: string, content: string|array<int, array<string, mixed>>}>  $messages */
    private function hasCustomerAudio(array $messages): bool
    {
        foreach ($messages as $message) {
            if ($message['role'] === 'user' && is_string($message['content'])
                && (str_starts_with($message['content'], self::AUDIO_TRANSCRIPT_PREFIX) || str_starts_with($message['content'], self::AUDIO_UNHEARD))) {
                return true;
            }
        }

        return false;
    }

    /** El prompt del tenant (se edita en el CRM) o, si no cargó uno, el prompt por defecto. */
    private function basePrompt(AiConfig $config, int $tenantId): PromptVersion
    {
        if (filled($config->system_prompt)) {
            return new PromptVersion(LangfusePrompts::tenantPromptName($tenantId), $config->system_prompt, $config->langfuse_prompt_version);
        }

        return $this->prompts->resolve(BotPrompt::DefaultSystemPrompt);
    }

    /**
     * Las generaciones se vinculan al prompt base, el que cambia por tenant.
     * Una generación admite un solo prompt: las versiones de las reglas
     * comunes quedan en la metadata del trace.
     *
     * @param  array<int, PromptVersion>  $rules
     */
    private function tracePromptVersions(PromptVersion $base, array $rules): void
    {
        $root = $this->tracer()->current();
        if ($base->version !== null) {
            $root->linkPrompt($base->name, $base->version);
        }

        $versions = [];
        foreach ($rules as $rule) {
            if ($rule->version !== null) {
                $versions[$rule->name] = $rule->version;
            }
        }
        if ($versions !== []) {
            $root->metadata(['rule_prompt_versions' => $versions]);
        }
    }

    /**
     * Reemplaza {{tenant_name}}. Público para que "Probar conexión" mida el
     * mismo prompt que se usa en producción.
     */
    public static function withTenantName(string $prompt, string $tenantName): string
    {
        return str_replace(self::TENANT_NAME_PLACEHOLDER, $tenantName, $prompt);
    }

    private function websiteSection(AiConfig $config): string
    {
        $context = trim((string) $config->website_context);

        return $context === '' ? '' : self::WEBSITE_CONTEXT_HEADER."\n".$context;
    }

    /**
     * El último anuncio por el que entró el cliente a esta conversación. Sin
     * scope de tenant: el job corre sin usuario autenticado.
     */
    private function latestAd(Conversation $conversation): ?AdReferral
    {
        $ad = AdReferral::withoutGlobalScopes()
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('referred_at')
            ->orderByDesc('id')
            ->first(['ad_id', 'headline', 'body', 'source_url']);

        // En el trace: permite filtrar y comparar respuestas por anuncio.
        if ($ad?->ad_id !== null) {
            $this->tracer()->current()->metadata(['ad_id' => $ad->ad_id]);
        }

        return $ad;
    }

    /**
     * Zona probable del cliente según su teléfono, o null si no tiene uno
     * válido (Instagram y Messenger no lo traen).
     */
    private function leadLocation(Conversation $conversation): ?string
    {
        $location = $this->phoneLocations->locate($conversation->contact?->phone);

        // En el trace: permite comparar respuestas por zona.
        if ($location !== null) {
            $this->tracer()->current()->metadata(['lead_location' => $location]);
        }

        return $location;
    }

    private function adSection(?AdReferral $ad): string
    {
        $lines = array_filter([
            'Título' => trim((string) $ad?->headline),
            'Texto' => mb_substr(trim((string) $ad?->body), 0, self::AD_BODY_MAX_CHARS),
            'Link' => trim((string) $ad?->source_url),
        ], fn (string $value) => $value !== '');
        // Un link solo no dice qué muestra el anuncio.
        if (! isset($lines['Título']) && ! isset($lines['Texto'])) {
            return '';
        }

        $details = array_map(fn (string $label, string $value) => "{$label}: {$value}", array_keys($lines), $lines);

        return self::AD_CONTEXT_HEADER."\n".implode("\n", $details);
    }

    /**
     * Selección de productos relevantes para el turno actual. El job de cola
     * corre sin Auth: la búsqueda filtra explícitamente por tenant. Si el
     * cliente no nombró nada buscable, se busca por el anuncio por el que entró.
     */
    private function catalogSection(int $tenantId, array $messages, ?AdReferral $ad = null, ?int $conversationId = null): string
    {
        $maxProducts = max(1, (int) config('services.ai.catalog_max_products', 12));
        $maxDescription = (int) config('services.ai.catalog_max_description_chars', 300);
        $maxChars = (int) config('services.ai.catalog_max_chars', 12000);
        $span = $this->tracer()->current()->child(LangfuseNames::SEARCH_CATALOG, ObservationType::Retriever);
        $adText = trim($ad?->headline.' '.$ad?->body);
        $result = $this->catalogSearch->search($tenantId, $messages, $maxProducts, $adText);
        // Lo que se buscó de verdad: sin la nota interna ni los avisos de imagen, audio o archivo.
        $span->input(['query' => $result['query'], 'terms' => $result['terms'], 'from_ad' => $result['from_ad']])->output([
            'active' => $result['active'],
            'matches' => $result['matches'],
            'broad' => $result['broad'],
            'catalog_question' => $result['catalog_question'],
            'products' => array_map(fn (Product $product) => ['id' => $product->id, 'name' => $product->name, 'price' => $product->price], $result['products']),
        ])->end();

        if ($result['active'] === 0) {
            return '';
        }

        $shownIds = array_map(fn (Product $product) => $product->id, $result['products']);
        $earlier = $this->earlierTurnProducts($tenantId, $messages, $maxProducts, $shownIds, $adText);
        $earlier['products'] = $this->withConversationProducts($tenantId, $conversationId, $earlier['products'], $shownIds, $maxProducts);
        $fields = $result['fields'] ?: $earlier['fields'];
        // Los talles van en el contexto para que el modelo elija variantes reales.
        (new EloquentCollection([...$result['products'], ...$earlier['products']]))->load(['variants' => fn ($query) => $query->withoutGlobalScopes()]);

        $sections = [];
        $remaining = $maxChars;
        if ($result['matches'] === 0) {
            $note = $this->noMatchNote($result);
            if ($note !== '') {
                $sections[] = $note;
                $remaining -= mb_strlen($note) + 2;
            }
        } else {
            $reserveMore = $result['matches'] > 1 ? mb_strlen(self::MORE_MATCHES) : 0;
            $lines = $this->catalogLines($result['products'], $maxDescription, $fields, max(0, $remaining - mb_strlen(self::CATALOG_HEADER) - $reserveMore));
            if ($lines !== []) {
                $section = self::CATALOG_HEADER.implode("\n", $lines).($result['matches'] > count($lines) ? self::MORE_MATCHES : '');
                $sections[] = $section;
                $remaining -= mb_strlen($section) + 2;
            }
        }

        $earlierLines = $this->catalogLines($earlier['products'], $maxDescription, $fields, max(0, $remaining - mb_strlen(self::EARLIER_CATALOG_HEADER)));
        if ($earlierLines !== []) {
            $sections[] = self::EARLIER_CATALOG_HEADER.implode("\n", $earlierLines);
        }

        return implode("\n\n", $sections);
    }

    /**
     * Texto del último mensaje del cliente para el trace, sin la nota interna
     * (la búsqueda también la descarta); '[imagen]' si es multimodal.
     */
    private function lastCustomerText(array $messages): string
    {
        $customer = array_values(array_filter($messages, fn (array $message) => $message['role'] === 'user'));
        $content = end($customer)['content'] ?? '';

        return is_string($content) ? trim(str_replace(self::HISTORY_OVERRIDE_NOTE, '', $content)) : '[imagen]';
    }

    private function tracer(): LangfuseTracer
    {
        return app(LangfuseTracer::class);
    }

    /** Aviso cuando la consulta es sobre el catálogo pero no nombra ni encuentra productos. */
    private function noMatchNote(array $result): string
    {
        if (! $result['catalog_question']) {
            return '';
        }

        if ($result['broad']) {
            return "## Catálogo de productos\n"
                ."Hay {$result['active']} productos activos. Pedí una categoría, nombre o código para mostrar opciones concretas; "
                .'no inventes productos ni precios.';
        }

        return "## Catálogo de productos\n"
            ."Hay {$result['active']} productos activos, pero no se encontró una coincidencia para esta consulta. "
            .'No inventes productos ni precios. Pedí un nombre, código o categoría más específico.';
    }

    /**
     * Productos que la IA tuvo en el contexto en los turnos anteriores: la
     * búsqueda se repite con la conversación hasta cada mensaje previo del
     * cliente, los más recientes primero. Con el mismo anuncio: si no, los
     * productos que trajo el "Quiero más información" del anuncio (las fichas
     * que ya se mandaron) desaparecían en el mensaje siguiente.
     *
     * @param  list<int>  $excludeIds  los que ya trae la búsqueda del último mensaje
     * @return array{products: list<Product>, fields: array<string, string>}
     */
    private function earlierTurnProducts(int $tenantId, array $messages, int $limit, array $excludeIds, string $adText = ''): array
    {
        $messages = array_values($messages);
        $customerIndexes = array_keys(array_filter($messages, fn (array $message) => $message['role'] === 'user'));
        $turns = [];
        $fields = [];

        foreach (array_slice(array_reverse($customerIndexes), 1, self::EARLIER_CATALOG_TURNS) as $index) {
            $result = $this->catalogSearch->search($tenantId, array_slice($messages, 0, $index + 1), $limit, $adText);
            $fields = $fields ?: $result['fields'];
            $turns[] = $result['products'];
        }

        return ['products' => $this->interleaveTurns($turns, $limit, $excludeIds), 'fields' => $fields];
    }

    /**
     * Los productos que el agente ya mostró, cotizó o puso en un formulario van
     * primero, aunque los últimos mensajes no los nombren: sin esto, ante
     * "cotizame a Neuquén" el body que había cotizado a CABA ya no estaba en
     * el prompt y el agente derivaba por no tener su ID.
     *
     * @param  list<Product>  $products  los de la búsqueda en mensajes anteriores
     * @param  list<int>  $excludeIds  los que ya trae la búsqueda del último mensaje
     * @return list<Product>
     */
    private function withConversationProducts(int $tenantId, ?int $conversationId, array $products, array $excludeIds, int $limit): array
    {
        $ids = $conversationId === null ? [] : array_values(array_diff($this->conversationProducts->recall($conversationId), $excludeIds));
        if ($ids === []) {
            return $products;
        }

        $used = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $merged = [];
        foreach ([...array_filter(array_map(fn (int $id) => $used->get($id), $ids)), ...$products] as $product) {
            $merged[$product->id] ??= $product;
        }

        return array_slice(array_values($merged), 0, $limit);
    }

    /**
     * Reparte el tope entre los mensajes: primero el mejor resultado de cada
     * uno (del más reciente al más viejo), después el segundo, y así. Llenarlo
     * con el mensaje más reciente dejaba afuera lo hablado antes: "Bebé" traía
     * 12 bodies y sacaba el conjunto que el bot acababa de ofrecer, y el bot
     * terminaba desmintiéndose.
     *
     * @param  list<list<Product>>  $turns
     * @param  list<int>  $excludeIds
     * @return list<Product>
     */
    private function interleaveTurns(array $turns, int $limit, array $excludeIds): array
    {
        $products = [];
        $depth = max([0, ...array_map('count', $turns)]);
        for ($rank = 0; $rank < $depth && count($products) < $limit; $rank++) {
            foreach ($turns as $turn) {
                $product = $turn[$rank] ?? null;
                if ($product !== null && ! in_array($product->id, $excludeIds, true)) {
                    $products[$product->id] ??= $product;
                }
            }
        }

        return array_slice(array_values($products), 0, $limit);
    }

    /**
     * Líneas que entran en el presupuesto de caracteres; si ni la primera
     * entra, se intenta con sólo nombre y precio.
     *
     * @param  list<Product>  $products
     * @return list<string>
     */
    private function catalogLines(array $products, int $maxDescription, array $fields, int $budget): array
    {
        $lines = [];
        $used = 0;

        foreach ($products as $product) {
            $line = $this->formatCatalogLine($product, $maxDescription, $fields);
            $length = mb_strlen($line) + ($lines === [] ? 0 : 1);
            if ($used + $length > $budget) {
                if ($lines === []) {
                    $line = $this->formatCatalogLine($product, 0, []);
                    if (mb_strlen($line) <= $budget) {
                        $lines[] = $line;
                    }
                }
                break;
            }
            $lines[] = $line;
            $used += $length;
        }

        return $lines;
    }

    /**
     * Cada producto es una línea "- ..." del catálogo: saltos de línea en
     * nombre o descripción romperían el formato de lista, se colapsan a espacio.
     * Lleva el ID y, si tiene variantes, los talles con y sin stock.
     */
    private function formatCatalogLine(Product $product, int $maxDescription, array $fields): string
    {
        $parts = [preg_replace('/\s+/u', ' ', trim($product->name)), "ID {$product->id}"];

        if ($product->price !== null) {
            $parts[] = '$'.number_format((float) $product->price, 2);
        }

        if ($maxDescription > 0 && filled($product->description)) {
            $description = preg_replace('/\s+/u', ' ', trim($product->description));

            if (mb_strlen($description) > $maxDescription) {
                $description = mb_substr($description, 0, $maxDescription).'…';
            }

            $parts[] = $description;
        }

        foreach ($fields as $key => $label) {
            $value = ($product->custom_data ?? [])[$key] ?? null;
            if (is_array($value)) {
                $value = implode(', ', array_filter($value, 'is_scalar'));
            }
            if (! is_scalar($value) || (string) $value === '') {
                continue;
            }
            $clean = preg_replace('/\s+/u', ' ', trim((string) $value));
            $cleanLabel = preg_replace('/\s+/u', ' ', trim($label));
            $parts[] = $cleanLabel.': '.mb_strimwidth($clean, 0, 120, '…');
        }

        if ($product->relationLoaded('variants') && $product->variants->isNotEmpty()) {
            [$inStock, $outOfStock] = $product->variants->partition(
                fn (ProductVariant $variant) => in_array($variant->stock_status, ['instock', 'onbackorder'], true),
            );
            if ($inStock->isNotEmpty()) {
                $parts[] = 'Variantes con stock: '.$inStock
                    ->map(fn (ProductVariant $variant) => self::variantDescription($variant)." (ID de variante {$variant->id})")
                    ->implode(', ');
            }
            if ($outOfStock->isNotEmpty()) {
                $parts[] = 'Variantes sin stock: '.$outOfStock->map(fn (ProductVariant $variant) => self::variantDescription($variant))->implode(', ');
            }
        }

        return '- '.implode(' — ', $parts);
    }

    /**
     * Variante con el nombre de cada atributo de la tienda ("Talle 3",
     * "Talle 4 / Color Azul", "Peso 3kg"). Solo con el valor, un talle
     * numérico junto a su ID quedaba ambiguo: con "3 (variante 5)" el modelo
     * ofrecía el talle 5 con 3 unidades.
     */
    private static function variantDescription(ProductVariant $variant): string
    {
        $attributes = [];
        foreach ((array) $variant->attribute_values as $name => $value) {
            // Un talle "0" es un valor válido: solo se descartan los vacíos.
            if (trim((string) $value) !== '') {
                $attributes[] = is_string($name) ? "{$name} {$value}" : (string) $value;
            }
        }

        return $attributes !== [] ? implode(' / ', $attributes) : 'Única';
    }
}

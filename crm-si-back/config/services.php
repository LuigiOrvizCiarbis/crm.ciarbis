<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Config de IA. El proveedor, la API key, el modelo y el enabled son
    // por-tenant (tabla ai_configs, BYOK). Acá solo queda lo global.
    'ai' => [
        // Cantidad de mensajes de historial que se mandan al modelo por respuesta.
        'max_history' => env('AI_MAX_HISTORY', 20),
        // Cota del catálogo inyectado al system prompt, para no exceder el
        // límite de contexto del proveedor (haría que generate() devuelva null).
        'catalog_max_products' => env('AI_CATALOG_MAX_PRODUCTS', 12),
        'catalog_max_description_chars' => env('AI_CATALOG_MAX_DESCRIPTION_CHARS', 300),
        'catalog_max_chars' => env('AI_CATALOG_MAX_CHARS', 12000),
        // Cantidad máxima de imágenes del historial que se envían como bloque
        // visual al modelo (las más viejas degradan a un placeholder de texto,
        // para acotar costo y tokens). Cota de tamaño por imagen en bytes.
        'max_images' => env('AI_MAX_IMAGES', 3),
        'max_image_bytes' => env('AI_MAX_IMAGE_BYTES', 5242880),
        // Audios del cliente: se transcriben antes de responder, con el mismo
        // proveedor que el dictado del asistente. Tope de audios por respuesta
        // y de tiempo total, para dejar margen a la respuesta dentro del job.
        'audio_transcription' => [
            'max_per_reply' => env('AI_AUDIO_TRANSCRIPTION_MAX_PER_REPLY', 3),
            'budget_seconds' => env('AI_AUDIO_TRANSCRIPTION_BUDGET_SECONDS', 20),
        ],
        // Timeout (segundos) del request de generación al proveedor. Los mensajes
        // con imágenes (visión) tardan bastante más que texto puro: con 10s el
        // request cortaba antes de que el modelo respondiera y el autoreply
        // quedaba sin respuesta. 60s cubre visión con Opus/GPT-4o holgadamente.
        'generate_timeout' => env('AI_GENERATE_TIMEOUT', 60),
        // Presupuesto total (segundos) de una generación con herramientas (agenda
        // de turnos): varias rondas modelo → herramienta → modelo. Debe dejar
        // margen bajo el timeout de 120s de GenerateAiReplyJob para enviar la
        // respuesta (ver ToolLoopDeadline).
        'tool_loop_budget_seconds' => env('AI_TOOL_LOOP_BUDGET_SECONDS', 80),
        // Traducciones de chat: usan la misma API key BYOK del tenant, pero un
        // modelo económico independiente del modelo elegido para el bot.
        'translation_models' => [
            'openai' => env('AI_OPENAI_TRANSLATION_MODEL', 'gpt-5-mini'),
            'claude' => env('AI_CLAUDE_TRANSLATION_MODEL', 'claude-haiku-4-5-20251001'),
        ],
        // Generación de "información del sitio": misma key BYOK, modelo económico.
        'website_context_models' => [
            'openai' => env('AI_OPENAI_WEBSITE_CONTEXT_MODEL', 'gpt-5-mini'),
            'claude' => env('AI_CLAUDE_WEBSITE_CONTEXT_MODEL', 'claude-haiku-4-5-20251001'),
        ],
        // Calificador de leads: misma key BYOK, modelo económico fijo por proveedor.
        'qualifier_models' => [
            'openai' => env('AI_OPENAI_QUALIFIER_MODEL', 'gpt-5-mini'),
            'claude' => env('AI_CLAUDE_QUALIFIER_MODEL', 'claude-haiku-4-5-20251001'),
        ],
        'qualifier' => [
            // Tenants del piloto separados por coma; '*' = todos.
            'pilot_tenant_ids' => env('AI_QUALIFIER_PILOT_TENANTS', ''),
            // Minutos sin mensajes antes de analizar (la charla terminó).
            'quiet_minutes' => (int) env('AI_QUALIFIER_QUIET_MINUTES', 15),
            'daily_cap' => (int) env('AI_QUALIFIER_DAILY_CAP', 6),
            'max_messages' => (int) env('AI_QUALIFIER_MAX_MESSAGES', 60),
            'max_days' => (int) env('AI_QUALIFIER_MAX_DAYS', 30),
            'timeout' => (int) env('AI_QUALIFIER_TIMEOUT', 60),
            // Incluye el razonamiento oculto de los modelos gpt-5: no bajarlo de 2048.
            'max_tokens' => (int) env('AI_QUALIFIER_MAX_TOKENS', 2048),
            // Meta para habilitar el modo automático sin advertencia.
            'auto_min_reviewed' => 40,
            'auto_min_accept_rate' => 0.9,
            // USD por millón de tokens [input, output], para estimar el costo del análisis inicial.
            'prices' => [
                'claude-haiku-4-5-20251001' => [1.0, 5.0],
                'gpt-5-mini' => [0.25, 2.0],
            ],
            // Key de plataforma para correr el examen de referencia (lead-qualifier:eval).
            'eval_api_key' => env('AI_QUALIFIER_EVAL_API_KEY'),
            'eval_provider' => env('AI_QUALIFIER_EVAL_PROVIDER', 'claude'),
        ],
        // Asistente interno del CRM (consultas del equipo sobre su workspace).
        // source=tenant: usa la key BYOK del workspace (AiConfig) con un modelo
        // económico. source=platform: usa nuestra key o servidor; driver
        // ollama|openai|anthropic|openai-compatible (url para ollama y
        // openai-compatible; en Docker sobre Mac: http://host.docker.internal:11434).
        'assistant' => [
            'source' => env('AI_ASSISTANT_SOURCE', 'tenant'),
            'tenant_models' => [
                'openai' => env('AI_ASSISTANT_OPENAI_MODEL', 'gpt-5-mini'),
                'claude' => env('AI_ASSISTANT_CLAUDE_MODEL', 'claude-haiku-4-5-20251001'),
            ],
            'platform' => [
                'driver' => env('AI_ASSISTANT_DRIVER', 'ollama'),
                'key' => env('AI_ASSISTANT_API_KEY'),
                'url' => env('AI_ASSISTANT_URL'),
                'model' => env('AI_ASSISTANT_MODEL', 'qwen3:8b'),
            ],
            // Mensajes previos del hilo que se reenvían al modelo en cada turno.
            'max_history_messages' => env('AI_ASSISTANT_MAX_HISTORY_MESSAGES', 10),
            // Corta una respuesta que encadena herramientas sin control.
            'max_input_tokens_per_run' => env('AI_ASSISTANT_MAX_INPUT_TOKENS_PER_RUN', 30000),
            // Cupo diario por workspace (input + output). Solo aplica con
            // source=platform, que pagamos nosotros. 0 = sin límite.
            'daily_token_limit_per_tenant' => env('AI_ASSISTANT_DAILY_TOKEN_LIMIT', 200000),
            'per_minute_per_user' => env('AI_ASSISTANT_PER_MINUTE', 10),
            // Dictado por voz. Con key de OpenAI del workspace se transcribe con
            // ella; si no (p. ej. key de Claude, que no transcribe), con la
            // nuestra (driver groq|openai|openai-compatible).
            'transcription' => [
                'openai_model' => env('AI_ASSISTANT_OPENAI_TRANSCRIPTION_MODEL', 'gpt-4o-mini-transcribe'),
                'platform' => [
                    'driver' => env('AI_ASSISTANT_TRANSCRIPTION_DRIVER', 'groq'),
                    'key' => env('AI_ASSISTANT_TRANSCRIPTION_API_KEY'),
                    'url' => env('AI_ASSISTANT_TRANSCRIPTION_URL'),
                    'model' => env('AI_ASSISTANT_TRANSCRIPTION_MODEL', 'whisper-large-v3-turbo'),
                ],
                // Tope del archivo: 5 min de nota de voz entran holgados.
                'max_kb' => env('AI_ASSISTANT_TRANSCRIPTION_MAX_KB', 10240),
                'timeout' => env('AI_ASSISTANT_TRANSCRIPTION_TIMEOUT', 60),
                // Cupo diario de audio por workspace, en segundos. Solo aplica
                // cuando transcribe la key nuestra. 0 = sin límite.
                'daily_audio_seconds_limit_per_tenant' => env('AI_ASSISTANT_TRANSCRIPTION_DAILY_SECONDS', 1800),
            ],
        ],
        'website_context' => [
            // Timeout del request al proveedor para redactar la información.
            'timeout' => env('AI_WEBSITE_CONTEXT_TIMEOUT', 90),
            // Páginas internas a leer además de la URL ingresada.
            'max_pages' => env('AI_WEBSITE_CONTEXT_MAX_PAGES', 10),
            // Tiempo máximo (segundos) de lectura del sitio antes de cortar.
            'crawl_budget_seconds' => env('AI_WEBSITE_CONTEXT_CRAWL_BUDGET', 25),
        ],
        // Extracción de datos desde documentos. Al documento se le saca el texto
        // localmente con pdftotext y se manda TEXTO al modelo (no el PDF), así
        // cualquier modelo de texto sirve y el costo baja ~10x contra visión.
        'extraction' => [
            'model' => env('AI_CLAUDE_EXTRACTION_MODEL', 'claude-opus-5'),
            // Timeout del request al proveedor. Debe quedar por debajo del timeout
            // del job, que a su vez queda por debajo del --timeout del worker.
            'timeout' => env('AI_EXTRACTION_TIMEOUT', 120),
            'max_tokens' => env('AI_EXTRACTION_MAX_TOKENS', 8000),
            // Cotas del documento. Excederlas es un error explícito, NO se trunca:
            // el modelo interpretaría lo que quedó afuera como dato ausente y
            // devolvería null para cláusulas que sí están en el contrato.
            'max_chars' => env('AI_EXTRACTION_MAX_CHARS', 120000),
            'max_pages' => env('AI_EXTRACTION_MAX_PAGES', 100),
            'max_file_bytes' => env('AI_EXTRACTION_MAX_FILE_BYTES', 20971520), // 20 MB
            // Mínimo de caracteres por página para considerarla legible.
            'min_page_chars' => env('AI_EXTRACTION_MIN_PAGE_CHARS', 20),
            // pdftotext: timeout del proceso y tope de memoria virtual (KB) via
            // ulimit -v. El worker de producción tiene 256 MB: sin esta cota un
            // PDF patológico puede provocar OOM y matar el worker entero.
            'pdftotext_timeout' => env('AI_EXTRACTION_PDFTOTEXT_TIMEOUT', 30),
            'pdftotext_memory_kb' => env('AI_EXTRACTION_PDFTOTEXT_MEMORY_KB', 131072), // 128 MB
            // TTL de un job en processing antes de que el watchdog lo recupere.
            // Cubre worker muerto por OOM/deploy, que dejaría la fila colgada.
            'lease_seconds' => env('AI_EXTRACTION_LEASE_SECONDS', 600),
            // Horas que sobrevive un PDF subido que nunca llegó a usarse (el
            // usuario cerró el diálogo antes de encolar). Un asset referenciado
            // por una extracción o por un campo File no se borra nunca.
            'orphan_ttl_hours' => env('AI_EXTRACTION_ORPHAN_TTL_HOURS', 24),
            // Fallback para PDFs escaneados (sin capa de texto): se rasterizan
            // las páginas y se mandan como imágenes a un modelo con visión.
            // Cuesta bastante más que el camino de texto, así que sólo se activa
            // cuando pdftotext no encontró nada.
            'vision' => [
                'enabled' => env('AI_EXTRACTION_VISION_ENABLED', true),
                // 120 DPI: legible para OCR del modelo y ~4 MB en base64 para un
                // contrato de 13 páginas, holgado contra el tope de 32 MB de la API.
                'dpi' => env('AI_EXTRACTION_VISION_DPI', 120),
                // Tope de páginas: cada una es una imagen y el costo escala lineal.
                'max_pages' => env('AI_EXTRACTION_VISION_MAX_PAGES', 20),
                // Cota del payload total en base64, por debajo del límite de la API.
                'max_total_bytes' => env('AI_EXTRACTION_VISION_MAX_TOTAL_BYTES', 20971520),
                // Memoria propia (KB): rasterizar es mucho más pesado que extraer
                // texto — poppler reserva el bitmap RGB completo de la página más
                // los buffers del encoder JPEG. Reusar el tope de pdftotext
                // (128 MB) mata la conversión de escaneos con imágenes grandes.
                'memory_kb' => env('AI_EXTRACTION_VISION_MEMORY_KB', 786432), // 768 MB
                // Timeout total del rasterizado, sin escalar por página: el job
                // tiene su propio timeout y el lease del watchdog corre en
                // paralelo, así que esto no puede crecer sin control.
                'timeout' => env('AI_EXTRACTION_VISION_TIMEOUT', 120),
            ],
        ],
    ],

    'facebook' => [
        'app_id' => env('FACEBOOK_APP_ID'),
        'app_secret' => env('FACEBOOK_APP_SECRET'),
        'graph_version' => env('FACEBOOK_GRAPH_API_VERSION', 'v26.0'),
        'verify_token' => env('FACEBOOK_VERIFY_TOKEN', 'embbebedsecret'),
        // Base pública desde la que Meta puede fetchear media saliente (imágenes,
        // audio) enviada por attachment.url. Debe ser HTTPS y accesible desde
        // internet. En local requiere un túnel (p. ej. ngrok). Fallback a app.url.
        'public_media_base_url' => env('META_PUBLIC_MEDIA_BASE_URL', env('APP_URL')),
    ],

    // Número central de SI CRM que avisa al número del canal (coexistence)
    // cuando la IA deriva una conversación a un humano. Sus webhooks llegan
    // al mismo /whatsapp-webhook de la app y se separan por phone_number_id.
    'si_crm_alerts' => [
        'enabled' => (bool) env('SI_CRM_ALERTS_ENABLED', false),
        'phone_number_id' => env('SI_CRM_ALERTS_WA_PHONE_NUMBER_ID'),
        'waba_id' => env('SI_CRM_ALERTS_WA_WABA_ID'),
        'access_token' => env('SI_CRM_ALERTS_WA_ACCESS_TOKEN'),
        'display_number' => env('SI_CRM_ALERTS_WA_DISPLAY_NUMBER'),
        'handoff_templates' => [
            'es' => env('SI_CRM_ALERTS_HANDOFF_TEMPLATE_ES', 'si_crm_alerts_handoff_es'),
            'en' => env('SI_CRM_ALERTS_HANDOFF_TEMPLATE_EN', 'si_crm_alerts_handoff_en'),
        ],
    ],

    'instagram' => [
        // Permiso exacto de mensajería de Instagram: verificar el nombre vigente
        // en el dashboard de Meta (App Review). Documentado como
        // 'instagram_manage_messages' al momento de implementar.
        'messaging_permission' => env('INSTAGRAM_MESSAGING_PERMISSION', 'instagram_manage_messages'),
        'comments_permission' => env('INSTAGRAM_COMMENTS_PERMISSION', 'instagram_manage_comments'),
    ],

    'meta' => [
        // Tag HUMAN_AGENT (Messenger + Instagram): permite que una PERSONA responda
        // hasta 7 días después del último mensaje del contacto. Requiere el feature
        // "Human Agent" aprobado en App Review de la app de Meta. Prohibido para IA.
        'human_agent_enabled' => env('META_HUMAN_AGENT_ENABLED', false),

        // Conversions API for Business Messaging: avisa a Meta ventas/leads de chats
        // que vinieron de anuncios. Lista de plataformas habilitadas (whatsapp,
        // facebook, instagram), mismos valores que ad_referrals.platform. Cada una
        // requiere su permiso aprobado: whatsapp_business_manage_events, page_events,
        // instagram_manage_events. Vacío = apagado.
        'conversions_api_platforms' => array_values(array_filter(array_map('trim', explode(',', (string) env('META_CONVERSIONS_API_PLATFORMS', ''))))),
    ],

    'google_calendar' => [
        'client_id' => env('GOOGLE_CALENDAR_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CALENDAR_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_CALENDAR_REDIRECT_URI'),
        // Timeout (segundos) de cada request HTTP a Google. Sin esto el SDK no
        // corta nunca y la consulta de disponibilidad del bot podría colgar el
        // job de IA más allá de su timeout.
        'http_timeout' => env('GOOGLE_CALENDAR_HTTP_TIMEOUT', 20),
    ],

    // App de Mercado Libre (developers.mercadolibre.com.ar → Mis aplicaciones).
    // Cada tenant conecta su cuenta de vendedor por OAuth; redirect_uri tiene que
    // coincidir exacto con el registrado en la app (GET /api/mercadolibre/callback).
    'mercadolibre' => [
        'client_id' => env('MERCADOLIBRE_CLIENT_ID'),
        'client_secret' => env('MERCADOLIBRE_CLIENT_SECRET'),
        'redirect_uri' => env('MERCADOLIBRE_REDIRECT_URI'),
        // Dominio de autorización del país de las cuentas (.com.ar, .com.mx, .com.uy…).
        'auth_url' => env('MERCADOLIBRE_AUTH_URL', 'https://auth.mercadolibre.com.ar'),
    ],

    // GIFs del composer de Chats (V5.23). Sin key, el botón GIF no aparece.
    'giphy' => [
        'key' => env('GIPHY_API_KEY'),
        'rating' => env('GIPHY_RATING', 'pg'),
    ],

    // Apify (cuenta de la plataforma, no del tenant): corre el actor que lee los
    // avisos de ZonaProp. ZonaProp está detrás de Cloudflare, por eso no se
    // scrapea directo. El mapeo de campos (ZonaPropCatalogWriter) sigue la
    // salida de este actor: cambiarlo implica revisar ese mapeo.
    'apify' => [
        'token' => env('APIFY_TOKEN'),
        'zonaprop_actor' => env('APIFY_ZONAPROP_ACTOR', 'solidcode~zonaprop-scraper'),
        // Tope de avisos por corrida (se paga por aviso). Si una inmobiliaria lo
        // alcanza, el sync no desactiva los faltantes porque la lista quedó cortada.
        'zonaprop_max_results' => (int) env('APIFY_ZONAPROP_MAX_RESULTS', 1000),
    ],

];

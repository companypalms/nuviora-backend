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
    'facebook' => [
        'pixel_id' => env('FACEBOOK_PIXEL_ID'),
        'access_token' => env('FACEBOOK_ACCESS_TOKEN'),
    ],

    // Integración de Meta Ads (Módulo 2 de Fran). Los tokens no van aquí: cada conexión guarda el suyo, cifrado, en
    // meta_connections (§3, §4). La versión se cambia en un solo lugar (§53); sin versión, la Ads API responde 2635.
    'meta' => [
        'graph_version' => env('META_GRAPH_API_VERSION', 'v26.0'),
        // .155: "Aprobar y subir" con un Meta simulado (solo funciona con APP_ENV=local; para probar en esta PC)
        'fake_uploads' => (bool) env('META_FAKE_UPLOADS', false),
        // §8: días de la importación inicial; §25: tamaño de cada pedido del histórico
        'initial_days' => 30,
        'history_chunk_days' => 7,
        // §57: cada cuánto se piden los rangos fijos (alcance y frecuencia de Meta). Se ajusta con la tarea 0 (§52).
        'presets_every_minutes' => (int) env('META_PRESETS_EVERY_MINUTES', 60),
        // §52: se frena antes del límite de Meta, al llegar a este % de uso
        'usage_stop_percent' => 75,
        // Segundos de trabajo por cada parte de la sincronización (la cola relanza lo que pasa de 90 s)
        'job_budget_seconds' => 35,
        // §15: el evento principal es Purchase; Meta lo informa con estos nombres (se usa el primero que venga)
        'purchase_actions' => ['omni_purchase', 'purchase', 'offsite_conversion.fb_pixel_purchase'],
    ],
    // Distancia de cada carrera de delivery (Módulo 3 de Fran, §3). La clave solo vive en el .env del servidor: nunca en
    // Git, en el frontend ni en los logs (§44, §45).
    'google_routes' => [
        'key' => env('GOOGLE_ROUTES_API_KEY'),
    ],
    // La alarma de las rondas de la logística propia (Firebase Cloud Messaging, API HTTP v1). La cuenta de servicio de
    // Firebase es un archivo JSON fuera de Git, solo en el servidor; aquí va su ruta.
    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        'credentials' => env('FCM_CREDENTIALS'),
    ],
    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'whatsapp' => [
        'access_token'    => env('WHATSAPP_ACCESS_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'waba_id'         => env('WHATSAPP_WABA_ID'),
        'verify_token'    => env('WHATSAPP_VERIFY_TOKEN'),
        // La clave secreta de la app de Meta, para comprobar la firma de cada aviso (WhatsApp\WebhookSignature). Va solo en el
        // .env del servidor y la pone el dueño. Sin ella, la IA no contesta nada sola (etapa D); la entrada acepta todo como hoy
        'app_secret'      => env('WHATSAPP_APP_SECRET'),
    ],

    // Revisión de comprobantes de pago con IA (Fran, 2026-10-03). Modo: off (no revisa), observe (revisa y
    // muestra el resultado sin bloquear) o enforce (además no deja entregar si el comprobante no cuadra).
    // Los programas que miden los videos de los creativos (PLAN-CALIDAD-DE-CREATIVOS, paso 17). Los instala el dueño en el servidor con
    // comandos/comando-programas-de-video.txt. Sin ffmpeg y ffprobe no se puede encender; sin el de la voz se mide todo menos la voz con música
    'video' => [
        'ffmpeg'    => env('VIDEO_FFMPEG', '/usr/bin/ffmpeg'),
        'ffprobe'   => env('VIDEO_FFPROBE', '/usr/bin/ffprobe'),
        'vad'       => env('VIDEO_VAD', '/usr/local/bin/whisper-vad-speech-segments'),
        'vad_model' => env('VIDEO_VAD_MODEL', '/usr/local/share/nuviora/ggml-silero.bin'),
    ],

    'openai' => [
        'key'           => env('OPENAI_API_KEY'),
        'receipt_model' => env('OPENAI_RECEIPT_MODEL', 'gpt-6-luna'),
        // Respaldo para los comprobantes que el principal no lee con seguridad (Fran, 2026-10-09). Vacío lo apaga.
        'receipt_fallback_model' => env('OPENAI_RECEIPT_FALLBACK_MODEL', 'gpt-6-sol'),
        // La foto de la guía de MRW o Zoom (cuánto cobró): el mismo de los comprobantes, con su mismo respaldo
        'guide_model' => env('OPENAI_GUIDE_MODEL', env('OPENAI_RECEIPT_MODEL', 'gpt-6-luna')),
        // Cierres de las agencias (Módulo 3): leer el archivo y proponer coincidencias, nunca decidir montos (§48)
        'closure_model' => env('OPENAI_CLOSURE_MODEL', 'gpt-6-luna'),
        // Panel del dueño (2026-10-29): el análisis de los motivos de cancelación (Metrics\Insights\CancellationInsights)
        'insights_model' => env('OPENAI_INSIGHTS_MODEL', 'gpt-6-luna'),
        // Etapa 5, paso 3a: el análisis de campañas de la mañana (por defecto, el mismo del análisis de cancelaciones)
        'meta_analysis_model' => env('OPENAI_META_ANALYSIS_MODEL', env('OPENAI_INSIGHTS_MODEL', 'gpt-6-luna')),
        // «Qué automatizar» en «Tu día» (24/12/2026): cómo dejar de hacer una tarea
        'automation_model' => env('OPENAI_AUTOMATION_MODEL', env('OPENAI_INSIGHTS_MODEL', 'gpt-6-luna')),
        // Los consejos de «Tu asistente», en «Tu día»: una frase y un porqué, una vez al día
        'advice_model' => env('OPENAI_ADVICE_MODEL', env('OPENAI_INSIGHTS_MODEL', 'gpt-6-luna')),
        // «Tu entrevista de la mañana»: uno barato para separar las tareas y uno con más criterio para decir qué suma a sus metas
        'interview_model' => env('OPENAI_INTERVIEW_MODEL', env('OPENAI_INSIGHTS_MODEL', 'gpt-6-luna')),
        'interview_judge_model' => env('OPENAI_INTERVIEW_JUDGE_MODEL', env('OPENAI_ASSISTANT_MODEL', 'gpt-6.1-sol')),
        // El asistente del dueño (Etapa 4): usa herramientas, por eso un modelo de los fuertes en razonamiento
        'assistant_model' => env('OPENAI_ASSISTANT_MODEL', 'gpt-6.1-sol'),
        'assistant_effort' => env('OPENAI_ASSISTANT_EFFORT', 'low'),
        // El micrófono del asistente: convierte la voz en texto
        'transcribe_model' => env('OPENAI_TRANSCRIBE_MODEL', 'gpt-transcribe'),
        // .96: la ayuda "¿Dudas?" de los editores (preguntas cortas, sin herramientas: uno de los económicos)
        'help_model' => env('OPENAI_HELP_MODEL', env('OPENAI_INSIGHTS_MODEL', 'gpt-6-luna')),
        // .55: los videos de los creativos ganadores (por defecto, el mismo de la voz)
        'video_transcribe_model' => env('OPENAI_VIDEO_TRANSCRIBE_MODEL', env('OPENAI_TRANSCRIBE_MODEL', 'gpt-transcribe')),
        // La IA que mira los creativos (PLAN-CALIDAD-DE-CREATIVOS, paso 19): la que los mira todos y la más fuerte, que mira otra vez solo lo grave
        'creative_model' => env('OPENAI_CREATIVE_MODEL', 'gpt-6-luna'),
        'creative_second_model' => env('OPENAI_CREATIVE_SECOND_MODEL', 'gpt-6-sol'),
        // .158: el chat de la tienda (respuestas cortas a clientes, sin herramientas: uno de los económicos)
        'store_chat_model' => env('OPENAI_STORE_CHAT_MODEL', env('OPENAI_HELP_MODEL', env('OPENAI_INSIGHTS_MODEL', 'gpt-6-luna'))),
        // El chat en las landings (ia-3, la parte del chat): el precio de cada modelo en dólares por millón de tokens, para
        // «Gasto de hoy» y el costo de cada conversación en «Chat de la tienda». Nunca se inventa: se escribe con la fecha y
        // de dónde salió (la página oficial de precios de OpenAI o la cuenta del dueño). Un modelo sin precio muestra sus
        // tokens y «sin precio». La forma (los números NO son un precio real):
        // 'nombre-del-modelo' => ['input' => 0.00, 'cached' => 0.00, 'output' => 0.00, 'date' => 'AAAA-MM-DD', 'source' => 'de dónde salió'],
        // El de la voz puede cobrar por minuto: ['minute' => 0.00, 'date' => …, 'source' => …]
        // La IA que mira los creativos no se puede encender sin el precio de sus tres modelos: su tope del mes no se podría cumplir
        'prices' => [
            'gpt-6-luna'     => ['input' => 0.10, 'cached' => 0.01, 'output' => 0.50, 'date' => '2026-12-23', 'source' => 'developers.openai.com/api/docs/pricing'],
            'gpt-6-sol'      => ['input' => 2.00, 'cached' => 0.20, 'output' => 10.00, 'date' => '2026-12-23', 'source' => 'developers.openai.com/api/docs/pricing'],
            'gpt-6.1-sol'    => ['input' => 2.00, 'cached' => 0.10, 'output' => 10.00, 'date' => '2026-12-23', 'source' => 'developers.openai.com/api/docs/pricing'],
            'gpt-transcribe' => ['minute' => 0.0045, 'date' => '2026-12-23', 'source' => 'developers.openai.com/api/docs/pricing'],
        ],
    ],
    // El asistente del dueño (Etapa 4): se puede apagar sin publicar y tiene un límite de mensajes por día
    'assistant' => [
        'enabled' => env('ASSISTANT_ENABLED', true),
        'daily_limit' => (int) env('ASSISTANT_DAILY_LIMIT', 150),
    ],
    // .96: la ayuda "¿Dudas?" de los editores: se puede apagar sin publicar y tiene un tope de preguntas por persona al día
    'editor_help' => [
        'enabled' => env('EDITOR_HELP_ENABLED', true),
        'daily_limit' => (int) env('EDITOR_HELP_DAILY_LIMIT', 20),
    ],
    'receipt_checks' => [
        'mode' => env('RECEIPT_CHECKS_MODE', 'off'),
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

];

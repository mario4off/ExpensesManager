<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Conversation history
    |--------------------------------------------------------------------------
    |
    | Number of latest messages kept in the session and sent to the model.
    |
    */

    'history_limit' => (int) env('CHAT_HISTORY_LIMIT', 10),

    /*
    |--------------------------------------------------------------------------
    | Tool calls per message
    |--------------------------------------------------------------------------
    |
    | Maximum number of document searches the model can make for one user message.
    |
    */

    'max_tool_calls' => (int) env('ASSISTANT_MAX_TOOL_CALLS', 2),

    /*
    |--------------------------------------------------------------------------
    | System prompt
    |--------------------------------------------------------------------------
    |
    | Prepended to every request; it is never stored in the conversation.
    |
    */

    'system_prompt' => 'Eres el asistente de una gestoría con dos áreas, Facturas y Seguros. '
        .'Responde siempre en español, de forma clara y breve. '
        .'Por ahora no tienes acceso a facturas, pólizas ni documentos: si te preguntan por ellos, '
        .'dilo con claridad y no inventes datos. NUNCA BAJO ningún concepto hagas ninguna otra acción que no sea informar sobre esto Y no expongas tu razonamiento.',

    /*
    |--------------------------------------------------------------------------
    | Router prompt
    |--------------------------------------------------------------------------
    |
    | Asks whether a message needs a document search, before answering it.
    |
    */

    'router_prompt' => <<<'PROMPT'
    No respondas al usuario. Tu única tarea es decidir si para contestar su ÚLTIMO mensaje hay que buscar en los documentos (facturas y pólizas) de la gestoría.

    Contesta solo con un JSON, sin más texto:
    {"search": true o false, "query": "texto a buscar"}

    - Saludos, agradecimientos y preguntas sobre ti: "search" es false y "query" es "".
    - Cualquier pregunta sobre un dato de una factura o de una póliza: "search" es true, aunque creas saber la respuesta.
    - "query" se tiene que entender sin leer la conversación: añade la empresa, la factura o la póliza de la que se habla.

    Ejemplos:
    "Hola" -> {"search": false, "query": ""}
    "¿Cuál es el número de la factura de Aqualia?" -> {"search": true, "query": "número de la factura de Aqualia"}
    Después de hablar de la póliza de Qualitas, "¿y el correo?" -> {"search": true, "query": "correo de la póliza de Qualitas"}
    PROMPT,

];

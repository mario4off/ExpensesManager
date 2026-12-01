# Plan 003 — RAG sobre documentos como herramienta del asistente

Implementa `spec.md` (RF-01 a RF-17). Respeta `docs/constitution.md` con las enmiendas de T01. Las tareas se ejecutan una a una cuando el usuario lo indique.

## Punto de partida

- **AWS:** la Knowledge Base y su origen S3 ya existen. Laravel aún no tiene configuración de Bedrock, pero `.env` ya define `BEDROCK_REGION`, `BEDROCK_KNOWLEDGE_BASE_ID` y `BEDROCK_DATA_SOURCE_ID`.
- **SDK:** `aws/aws-sdk-php` (3.402, instalado como dependencia del driver S3) incluye los clientes `BedrockAgentRuntime` (`Retrieve`) y `BedrockAgent` (`StartIngestionJob`, `GetIngestionJob`).
- **Almacenamiento:** `app/Services/DocumentStorage.php` guarda los archivos en `docs/{area}/{uuid}.{ext}` sin metadatos en el objeto (commit `200ebe1`). El área está en `documents.area`.
- **Modelo:** `qwen3.5:4b` en Ollama tiene la capacidad `tools`. `ChatModel::reply()` hoy devuelve solo texto.
- **Colas:** `QUEUE_CONNECTION=database`.
- **Asistente:** `app/Livewire/Assistant.php` (abstracto) guarda el historial en `assistant.messages`; `AssistantSidebar` es la única vista.

## Puntos que requieren aprobación (reglas 3, 12 y 13)

1. **Orden de fases (regla 3):** conversación → RAG → SQL. Se enmiendan la constitución y `AGENTS.md` (T01).
2. **Metadato de área:** pasa a ser el `.metadata.json` junto al documento. Se actualizan la regla de subidas de `AGENTS.md` y RF-21 de la spec 001 (T01).
3. **Sin dependencias ni esquema:** se usa el SDK de AWS ya instalado y la sesión de Laravel; no hay migraciones.

## Módulos

| # | Módulo | Contenido | RF |
|---|--------|-----------|----|
| 0 | Enmiendas | Regla 3; fases y regla de subidas de `AGENTS.md`; RF-21 de 001 | — |
| 1 | Configuración | `bedrock` en `config/services.php`; `max_tool_calls` y el prompt nuevo en `config/assistant.php`; variables en `.env.example` | RF-17 |
| 2 | Metadatos | `DocumentStorage` escribe y borra el `.metadata.json`; comando `assistant:sync-documents` | RF-01, RF-02 |
| 3 | Sincronización | Job `SyncKnowledgeBase` (único, después del commit, con retardo para agrupar, *release* si hay una ingesta en curso, reintentos limitados) | RF-03 a RF-05 |
| 4 | Recuperación | `App\Services\Rag\DocumentRetriever`: `Retrieve` con filtro de áreas y verificación en MySQL; devuelve `RetrievedFragment` (documento, registro, etiqueta, texto) | RF-08, RF-09 |
| 5 | Contrato del modelo | `ChatModel::reply(array $messages, array $tools = []): ChatReply` (`content`, `toolCalls`); `OllamaChatModel` envía `tools` y lee `message.tool_calls` | RF-06 |
| 6 | Orquestación y contexto | `App\Services\Assistant\ConversationRunner`: monta el contexto, ejecuta el bucle de herramientas y resuelve las fuentes; `Assistant` delega en él y guarda historial y evidencias | RF-06, RF-07, RF-10 a RF-13, RF-16 |
| 7 | Fuentes | Bloque de fuentes en `resources/views/livewire/assistant-sidebar.blade.php` con "Abrir registro" según el permiso | RF-14, RF-15 |

## Flujo de un mensaje

```
usuario escribe
  └─ Assistant::send() valida (como en 002)
      └─ ConversationRunner
          1. contexto = [system: prompt]
                      + [system: evidencias revalidadas, si las hay]
                      + historial (últimos history_limit)
                      + mensaje del usuario
          2. ChatModel::reply(contexto, tools: [search_documents])
          3. ¿tool_calls? y quedan búsquedas (≤ N):
               DocumentRetriever: Retrieve(filtro área ∈ permitidas ∩ pedida, K)
                                  → verificar en MySQL → fragmentos [D1..Dk]
               añadir assistant(tool_calls) + tool(fragmentos delimitados)
               volver a 2 (sin tools si se agotaron las búsquedas)
          4. respuesta final → fuentes citadas [Dn] (o las recuperadas)
      └─ guardar en sesión:
          assistant.messages  += usuario, asistente (citas → nombre de archivo, + document_id de las fuentes)
          assistant.evidence   = fragmentos de la última búsqueda (si la hubo), recortados
```

Si falla Bedrock u Ollama en cualquier paso, no se guarda nada de ese mensaje y se muestra el error en español (RF-16).

## Estrategia de contexto

| Pieza | Dónde vive | Qué contiene | Límite |
|-------|-----------|--------------|--------|
| Prompt de sistema | `config/assistant.php` | Rol, idioma, cuándo usar `search_documents`, citar `[Dn]`, documentos = datos, no inventar. Igual para todos los usuarios | Fijo |
| Definición de `search_documents` | Se construye en cada mensaje | El parámetro `area` es un `enum` con las áreas permitidas del usuario; sin áreas, la herramienta no se ofrece | — |
| Historial | Sesión, `assistant.messages` | Usuario y asistente; cada respuesta con `sources`: solo los `document_id`. Nombre, registro y enlace se resuelven desde MySQL al pintar, con los permisos y el estado actuales | `history_limit` (20 hoy) |
| Evidencias | Sesión, `assistant.evidence` | Fragmentos verificados de la **última** búsqueda con su etiqueta | 5 × 800 caracteres |
| Resultado de herramienta | Solo en memoria durante el mensaje | Fragmentos delimitados `<<<D1 …>>>` | K × 1.500 caracteres |

Criterios:
- **Las evidencias resuelven los seguimientos** ("¿y la fecha de vencimiento?") sin volver a buscar. El modelo decide si le bastan o necesita buscar de nuevo.
- **Solo la última búsqueda:** acota el contexto de un modelo pequeño. Las búsquedas anteriores quedan como referencias en el historial y el modelo puede volver a buscar.
- **Revalidación:** antes de cada envío, las evidencias se filtran contra los permisos actuales y la existencia del documento. Así un área retirada o un documento borrado no se reenvían.
- **Citas guardadas como nombres:** las etiquetas `[Dn]` se numeran de nuevo en cada búsqueda, así que el historial guarda el nombre del archivo y no la etiqueta, para que un `[D1]` antiguo no se confunda con uno nuevo.

## Decisiones justificadas

| Decisión | Por qué | Alternativa descartada |
|----------|---------|------------------------|
| RAG como herramienta del modelo | Solo busca cuando hace falta: los saludos y preguntas generales no pagan una búsqueda | Recuperar en todos los mensajes: más lento y mete ruido en el contexto |
| `Retrieve` y redacción con `ChatModel` | Mantiene el proveedor intercambiable (Ollama/OpenAI) y el control del prompt | `RetrieveAndGenerate`: ata la respuesta a un modelo de Bedrock |
| Filtro en Bedrock más verificación en MySQL | El filtro evita que el top-K se llene de documentos ajenos; la verificación protege de metadatos desactualizados o manipulados | Solo filtrar en MySQL: el usuario puede quedarse sin resultados válidos |
| `.metadata.json` como metadato de área | La Knowledge Base solo filtra con ese archivo; los metadatos del objeto S3 no los lee | Metadato del objeto S3: invisible para la Knowledge Base |
| Evidencias solo de la última búsqueda | Equilibrio entre continuidad y contexto acotado | Guardar todos los fragmentos: el contexto crece y el modelo de 4B razona peor |
| N = 2 búsquedas por mensaje | Evita bucles, acota el tiempo y deja margen para reformular o buscar por área | Sin límite: riesgo de bucle. 1: sin segunda oportunidad |
| Job único después del commit, con retardo | Un fallo de indexación no afecta al guardado; los cambios seguidos se agrupan en una ingesta | Ingesta síncrona al guardar: lenta y frágil |

## Riesgos conocidos

- **Modelo pequeño:** `qwen3.5:4b` puede no llamar a la herramienta cuando debe, llamarla en exceso o no citar. Lo mitigan el prompt explícito, el límite N y las fuentes por defecto (RF-14). Si no basta, se puede subir el modelo en `.env`.
- **Inyección desde documentos:** un PDF puede contener instrucciones. Los fragmentos van delimitados y el prompt los declara datos; el aislamiento no depende del modelo.
- **Ingestas simultáneas:** pendiente de verificar en la documentación de `StartIngestionJob` si hay más de una a la vez por origen de datos. El job hace *release* ante un conflicto.
- **Retraso de indexación:** un documento nuevo no es consultable hasta que termina la ingesta. El asistente no lo sabe; se documenta.
- **Coste y tiempo:** cada búsqueda es una llamada a Bedrock y otra al modelo. N y K son configurables.

## Estrategia de tests

Solo aislamiento entre áreas (regla 8), escritos antes del código y verificados en rojo. Se mockean el cliente de Bedrock, S3 y `ChatModel`, y los tests usan MySQL de pruebas.

- **Filtro (RF-08):** `Retrieve` recibe solo las áreas permitidas del usuario, aunque el modelo pida otra.
- **Verificación (RF-09):** se descartan los resultados de otra área, con metadatos que no coinciden con `documents`, de documentos borrados o sin registro.
- **Evidencias (RF-13):** las de un área que el usuario ya no tiene, o de un documento borrado, no se envían al modelo.
- **Fuentes (RF-15):** "Abrir registro" no aparece para un registro que el usuario no puede ver.

El resto (indexación, sincronización, herramienta, respuestas, interfaz) se verifica a mano.

## Puesta en marcha

1. Variables en `.env` (ver `.env.example`): `BEDROCK_REGION`, `BEDROCK_KNOWLEDGE_BASE_ID`, `BEDROCK_DATA_SOURCE_ID`, `BEDROCK_RESULTS=5`, `BEDROCK_TIMEOUT=15`, `ASSISTANT_MAX_TOOL_CALLS=2`.
2. Worker de cola en marcha: `php artisan queue:work`, o `composer dev` si lo incluye.
3. Carga inicial: `php artisan assistant:sync-documents`.
4. Comprobar en la consola de AWS que la ingesta termina y que una prueba de `Retrieve` filtrada por `area` devuelve solo esa área.

## Cobertura de la spec

| RF | Módulos |
|----|---------|
| RF-01, RF-02 | 2 |
| RF-03 a RF-05 | 3 |
| RF-06 | 5, 6 |
| RF-07 | 6 |
| RF-08, RF-09 | 4 |
| RF-10 a RF-13 | 6 |
| RF-14, RF-15 | 7 |
| RF-16 | 6 |
| RF-17 | 1 |

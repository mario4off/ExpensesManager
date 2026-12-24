# Plan 003 — RAG sobre documentos con router de búsqueda

Implementa `spec.md` (RF-01 a RF-18; RF-12 retirado). Respeta `docs/constitution.md` con las enmiendas de T01. Las tareas se ejecutan una a una cuando el usuario lo indique.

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
| 1 | Configuración | `bedrock` en `config/services.php`; los prompts del router y de respuesta en `config/assistant.php`; variables en `.env.example` | RF-17 |
| 2 | Metadatos | `DocumentStorage` escribe y borra el `.metadata.json`; comando `assistant:sync-documents` | RF-01, RF-02 |
| 3 | Sincronización | Job `SyncKnowledgeBase`: se encola después del commit, lanza la ingesta y registra el fallo si lo hay | RF-03, RF-04, RF-05 |
| 4 | Recuperación | `App\Services\Rag\DocumentRetriever`: `Retrieve` con filtro de áreas, y de `document_id` si se acota a un documento, y verificación en MySQL; devuelve `RetrievedFragment` (documento, registro, etiqueta, texto) | RF-08, RF-09 |
| 5 | Contrato del modelo | `ChatModel::reply(array $messages, array $tools = []): ChatReply` (`content`, `toolCalls`); `OllamaChatModel` envía `tools` y lee `message.tool_calls` | RF-06 |
| 6 | Router | `App\Services\Assistant\SearchRouter`: con `ChatModel::reply()` sin herramientas, devuelve si hay que buscar, la consulta y el documento; `CitedDocuments` le da la lista de documentos citados | RF-06, RF-07 |
| 7 | Orquestación | `App\Services\Assistant\ConversationRunner`: router, búsqueda, respuesta con los fragmentos y fuentes, en ese orden | RF-10, RF-11, RF-13, RF-16, RF-18 |
| 8 | Fuentes | Bloque de fuentes en `resources/views/livewire/assistant-sidebar.blade.php` con "Abrir registro" según el permiso | RF-14, RF-15 |

## Flujo de un mensaje

```
usuario escribe
  └─ Assistant::send() valida (como en 002)
      └─ ConversationRunner
          1. SearchRouter: ¿buscar? consulta y documento citado      (sin áreas, se salta)
          2. si hay que buscar: DocumentRetriever → verificar en MySQL → [D1..Dk]
          3. ChatModel::reply(prompt + aviso de áreas sin permiso, si buscó y le falta alguna + fragmentos delimitados + historial)
          4. fuentes = documentos recuperados
      └─ guardar en sesión: usuario y asistente (+ document_id de las fuentes)
```

Si falla Bedrock u Ollama en cualquier paso, no se guarda nada de ese mensaje y se muestra el error en español (RF-16).

## Estrategia de contexto

| Pieza | Dónde vive | Qué contiene | Límite |
|-------|-----------|--------------|--------|
| Prompt del router | `config/assistant.php` | Cuándo buscar, consulta autónoma y formato `{"search", "query", "document"}`, con los documentos citados | Fijo |
| Prompt de respuesta | `config/assistant.php` | Rol, idioma, responder solo con los fragmentos, sin mencionarlos, documentos = datos | Fijo |
| Historial | Sesión, `assistant.messages` | Usuario y asistente; cada respuesta con `sources`: solo los `document_id` | `history_limit` (10) |
| Fragmentos | Solo en memoria durante el mensaje | Delimitados `<<<DOCUMENTO …>>>` | K × 1.500 caracteres |

## Decisiones justificadas

| Decisión | Por qué | Alternativa descartada |
|----------|---------|------------------------|
| Router antes de responder | El modelo pequeño se salta la búsqueda con una herramienta e inventa; decidir aparte la hace explícita | Herramienta del modelo: probada y descartada. Buscar en todos los mensajes: paga búsquedas en saludos |
| `Retrieve` y redacción con `ChatModel` | Mantiene el proveedor intercambiable (Ollama/OpenAI) y el control del prompt | `RetrieveAndGenerate`: ata la respuesta a un modelo de Bedrock |
| Filtro en Bedrock más verificación en MySQL | El filtro evita que el top-K se llene de documentos ajenos; la verificación protege de metadatos desactualizados o manipulados | Solo filtrar en MySQL: el usuario puede quedarse sin resultados válidos |
| `.metadata.json` como metadato de área | La Knowledge Base solo filtra con ese archivo; los metadatos del objeto S3 no los lee | Metadato del objeto S3: invisible para la Knowledge Base |
| No guardar fragmentos en sesión | Menos código y ningún fragmento que pueda quedar fuera de los permisos | Guardar los de la última búsqueda: obliga a revalidarlos en cada mensaje |
| Una búsqueda por mensaje | Sin bucle, fácil de leer y de medir | Varias: necesita herramientas y límite de vueltas |
| Job sencillo después del commit | Un fallo de indexación no afecta al guardado | Ingesta síncrona al guardar: lenta y frágil. Job único con retardo y agrupación: demasiado para un experimento |

## Riesgos conocidos

- **Modelo pequeño:** el router puede equivocarse al decidir o al reescribir, y la respuesta puede leer mal los fragmentos.
- **Inyección desde documentos:** un PDF puede contener instrucciones. Los fragmentos van delimitados y el prompt los declara datos; el aislamiento no depende del modelo.
- **Aviso de falta de permiso:** lo redacta el modelo y puede fallar; no se filtra nada, porque los fragmentos de esa área nunca le llegan. Preguntar por un área sin permiso sigue costando una búsqueda.
- **Ingestas simultáneas:** Bedrock rechaza una ingesta si hay otra en curso. El job vuelve a la cola pasado un minuto, hasta 10 intentos; si se agotan, queda en el log y se resuelve con `assistant:sync-documents`.
- **Seguimientos:** dependen de que el router reescriba bien. Si no indica `document`, se busca en todas las áreas y puede traer otra factura; la fuente mostrada permite verlo. Un documento deja de ofrecerse cuando su mensaje sale de `history_limit`.
- **Retraso de indexación:** un documento nuevo no es consultable hasta que termina la ingesta. El asistente no lo sabe; se documenta.
- **Coste y tiempo:** cada mensaje hace dos llamadas al modelo, y los que buscan una a Bedrock.

## Estrategia de tests

Solo aislamiento entre áreas (regla 8), escritos antes del código y verificados en rojo. Se mockean el cliente de Bedrock, S3 y `ChatModel`, y los tests usan MySQL de pruebas.

- **Filtro (RF-08):** `Retrieve` recibe solo las áreas permitidas del usuario.
- **Router (RF-06, RF-07):** con un `ChatModel` simulado: un saludo no busca, una pregunta busca con la consulta reescrita y una decisión ilegible busca con el mensaje.
- **Documento (RF-06, RF-08):** solo se ofrecen documentos citados que el usuario puede ver; el filtro se suma al de área y un nombre fuera de la lista se ignora.
- **Verificación (RF-09):** se descartan los resultados de otra área, con metadatos que no coinciden con `documents`, de documentos borrados o sin registro.
- **Aviso (RF-18):** el modelo recibe el aviso del área que le falta al usuario, Bedrock solo busca en las permitidas y un usuario con todas las áreas no recibe aviso.
- **Fuentes (RF-15):** "Abrir registro" no aparece para un registro que el usuario no puede ver.

El resto (indexación, sincronización, respuestas, interfaz) se comprueba con los servicios simulados.

## Puesta en marcha (la hace el usuario)

1. Variables en `.env` (ver `.env.example`): `BEDROCK_REGION`, `BEDROCK_KNOWLEDGE_BASE_ID`, `BEDROCK_DATA_SOURCE_ID`, `BEDROCK_RESULTS=5`, `BEDROCK_TIMEOUT=15`.
2. Worker de cola en marcha: `php artisan queue:work`, o `composer dev` si lo incluye.
3. Carga inicial: `php artisan assistant:sync-documents`.

## Cobertura de la spec

| RF | Módulos |
|----|---------|
| RF-01, RF-02 | 2 |
| RF-03, RF-04, RF-05 | 3 |
| RF-06 | 6 |
| RF-07 | 6 |
| RF-08, RF-09 | 4 |
| RF-10, RF-11, RF-13 | 7 |
| RF-14, RF-15 | 8 |
| RF-16 | 7 |
| RF-17 | 1 |
| RF-18 | 7 |

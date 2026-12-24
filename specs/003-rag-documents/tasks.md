# Tareas 003 — RAG sobre documentos como herramienta del asistente

Divide `plan.md` en tareas de menos de 30 minutos, ordenadas por dependencia. Cada tarea indica los RF de `spec.md` que cubre. Se ejecutan una a una cuando el usuario lo indique.

**Regla común:** solo las tareas de aislamiento entre áreas (T05 y T08) empiezan escribiendo su test Pest y comprobando que falla; el resto se cierra con su "Hecho cuando", manual o de comando. En todas, `./vendor/bin/pest` sigue en verde y `./vendor/bin/pint` no cambia nada. Los tests mockean Bedrock, S3 y el modelo (regla 9).

## Fase 0 — Enmiendas

- [x] **T01 — Enmendar la constitución, `AGENTS.md` y la spec 001.** Regla 3: conversación → RAG → SQL. `AGENTS.md`: fases en ese orden y regla de subidas con el `.metadata.json` como metadato de área. Spec 001: RF-21 describe el `.metadata.json` en lugar del metadato del objeto S3. Depende de: —. RF: —
  **Hecho cuando:** el usuario aprueba el texto y los tres documentos son coherentes con esta spec.

## Fase 1 — Base/

- [ ] **T02 — Configurar Bedrock en Laravel.** `bedrock` en `config/services.php` (región, Knowledge Base, origen de datos, resultados, tiempo de espera), `max_tool_calls` en `config/assistant.php` y las variables en `.env.example` sin secretos. Depende de: T01. RF: RF-17
  **Hecho cuando:** `php artisan tinker` lanza un `Retrieve` de prueba contra la Knowledge Base con los valores de `.env` y obtiene respuesta (aunque esté vacía).

## Fase 2 — Indexación

- [ ] **T03 — Escribir los metadatos y el comando de carga.** `DocumentStorage` escribe `<archivo>.metadata.json` (`area`, `document_id`) al guardar y lo borra al borrar. Comando `assistant:sync-documents`: crea los que falten de documentos vinculados, borra los huérfanos y solicita una ingesta; repetible. Depende de: T02. RF: RF-01, RF-02
  **Hecho cuando:** tras ejecutar el comando, cada documento vinculado tiene su `.metadata.json` en S3, la ingesta termina en la consola de AWS y un `Retrieve` filtrado por `area` devuelve solo esa área (comprobación manual).
- [ ] **T04 — Sincronizar en segundo plano.** Job `SyncKnowledgeBase`: se encola después del commit al subir, sustituir o borrar un documento, lanza la ingesta y registra los fallos sin contenido documental. Sin agrupar ni reintentar. Depende de: T03. RF: RF-03, RF-05
  **Hecho cuando:** con el worker en marcha, subir y borrar un documento lanza una ingesta; con Bedrock mal configurado, el registro se guarda igual y el log recoge el fallo.

## Fase 3 — Recuperación

- [ ] **T05 — Recuperar con aislamiento por área.** `DocumentRetriever`: `Retrieve` con filtro `area ∈ permitidas ∩ pedida`, más `document_id` si se acota a un documento, y K resultados; verificación de cada resultado en MySQL (ruta, id, área, factura o póliza); fragmentos etiquetados. **Test primero:** el filtro solo lleva las áreas del usuario, también al acotar a un documento; un documento de un área no permitida no se consulta; y se descartan los resultados ajenos, manipulados o huérfanos. Depende de: T02. RF: RF-08, RF-09
  **Hecho cuando:** los tests de aislamiento fallan antes de implementar y pasan después; en tinker, un usuario de Facturas no recupera fragmentos de pólizas.

## Fase 4 — Asistente

- [ ] **T06 — Añadir herramientas al contrato del modelo.** `ChatModel::reply(array $messages, array $tools = []): ChatReply` con `content` y `toolCalls`; `OllamaChatModel` envía `tools`, lee `message.tool_calls` y mantiene la limpieza de `<think>`. Depende de: —. RF: RF-06
  **Hecho cuando:** en tinker, con Ollama real y una herramienta de prueba, una pregunta que la necesita devuelve un `toolCall` con argumentos y un saludo devuelve texto sin herramientas.
- [ ] **T07 — Orquestar la conversación con contexto.** `ConversationRunner`: prompt de sistema nuevo (con las reglas de búsqueda autónoma y de uso de `document`), historial, lista de documentos citados para `document` (existentes y permitidos), bucle de herramientas con máximo N, respuesta con citas, fuentes resueltas; `Assistant` guarda el historial (citas como nombres, con referencias) sin fragmentos; errores en español sin guardar nada. Depende de: T05, T06. RF: RF-06, RF-07, RF-10, RF-11, RF-13, RF-16
  **Hecho cuando:** con Ollama y Bedrock reales, un saludo no busca, una pregunta sobre un documento busca y cita, tras preguntar el número de una factura, "¿y el consumo de esa factura?" busca solo en ese documento, y nunca hay más de N búsquedas por mensaje.

## Fase 5 — Interfaz

- [ ] **T08 — Mostrar las fuentes en la barra lateral.** Bajo cada respuesta, las fuentes citadas (o las recuperadas si no cita ninguna), con nombre de archivo, factura o póliza y "Abrir registro" solo si el usuario puede ver el registro. **Test primero:** sin permiso sobre el registro no aparece el enlace. Depende de: T07. RF: RF-14, RF-15
  **Hecho cuando:** el test pasa y, en el panel, "Abrir registro" lleva a la edición de la factura o póliza correcta.

## Cierre

- [ ] **T09 — Verificación final.** Depende de: T04, T08. RF: RF-01 a RF-17
  **Hecho cuando:** el usuario recorre RF-01 a RF-17 con Ollama y Bedrock reales, `./vendor/bin/pest` está en verde y `./vendor/bin/pint` no cambia nada.

## Cobertura de RF

| RF | Tareas |
|----|--------|
| RF-01, RF-02 | T03 |
| RF-03, RF-05 | T04 |
| RF-06 | T06, T07 |
| RF-07 | T07 |
| RF-08, RF-09 | T05 |
| RF-10, RF-11, RF-13 | T07 |
| RF-14, RF-15 | T08 |
| RF-16 | T07 |
| RF-17 | T02 |

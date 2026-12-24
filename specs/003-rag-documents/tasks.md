# Tareas 003 — RAG sobre documentos con router de búsqueda

Divide `plan.md` en tareas de menos de 30 minutos, ordenadas por dependencia. Cada tarea indica los RF de `spec.md` que cubre. Se ejecutan una a una cuando el usuario lo indique.

**Regla común:** las tareas marcadas con **Test primero** empiezan escribiendo su test Pest y comprobando que falla; el resto se cierra con su "Hecho cuando", manual o de comando. En todas, `./vendor/bin/pest` sigue en verde y `./vendor/bin/pint` no cambia nada. Los tests mockean Bedrock, S3 y el modelo (regla 9).

## Fase 0 — Enmiendas

- [x] **T01 — Enmendar la constitución, `AGENTS.md` y la spec 001.** Regla 3: conversación → RAG → SQL. `AGENTS.md`: fases en ese orden y regla de subidas con el `.metadata.json` como metadato de área. Spec 001: RF-21 describe el `.metadata.json` en lugar del metadato del objeto S3. Depende de: —. RF: —
  **Hecho cuando:** el usuario aprueba el texto y los tres documentos son coherentes con esta spec.

## Fase 1 — Base/

- [x] **T02 — Configurar Bedrock en Laravel.** `bedrock` en `config/services.php` (región, Knowledge Base, origen de datos, resultados, tiempo de espera), `max_tool_calls` en `config/assistant.php` y las variables en `.env.example` sin secretos. Depende de: T01. RF: RF-17
  **Hecho cuando:** `config('services.bedrock')` y `config('assistant.max_tool_calls')` devuelven los valores de `.env`.

## Fase 2 — Indexación

- [x] **T03 — Escribir los metadatos y el comando de carga.** `DocumentStorage` escribe `<archivo>.metadata.json` (`area`, `document_id`) al guardar y lo borra al borrar. Comando `assistant:sync-documents`: crea los que falten de documentos vinculados, borra los huérfanos y solicita una ingesta; repetible. Depende de: T02. RF: RF-01, RF-02
  **Hecho cuando:** con S3 y Bedrock simulados, guardar un documento crea su `.metadata.json` y borrarlo lo elimina; el comando crea los que faltan, borra los huérfanos, solicita una ingesta y se puede repetir.
- [x] **T04 — Sincronizar en segundo plano.** Job `SyncKnowledgeBase`: se encola después del commit al subir, sustituir o borrar un documento, lanza la ingesta y registra los fallos sin contenido documental. Sin agrupar; solo reintenta si ya hay otra ingesta en curso. Depende de: T03. RF: RF-03, RF-04, RF-05
  **Hecho cuando:** con la cola y Bedrock simulados, subir, sustituir o borrar un documento encola una ingesta; si Bedrock falla, el registro se guarda igual y el log recoge el fallo.

## Fase 3 — Recuperación

- [x] **T05 — Recuperar con aislamiento por área.** `DocumentRetriever`: `Retrieve` con filtro `area ∈ permitidas ∩ pedida`, más `document_id` si se acota a un documento, y K resultados; verificación de cada resultado en MySQL (ruta, id, área, factura o póliza); fragmentos etiquetados. **Test primero:** el filtro solo lleva las áreas del usuario, también al acotar a un documento; un documento de un área no permitida no se consulta; y se descartan los resultados ajenos, manipulados o huérfanos. Depende de: T02. RF: RF-08, RF-09
  **Hecho cuando:** los tests de aislamiento fallan antes de implementar y pasan después; con Bedrock simulado, un usuario de Facturas no recupera fragmentos de pólizas.

## Fase 4 — Asistente

- [x] **T06 — Añadir herramientas al contrato del modelo.** `ChatModel::reply(array $messages, array $tools = []): ChatReply` con `content` y `toolCalls`; `OllamaChatModel` envía `tools`, lee `message.tool_calls` y mantiene la limpieza de `<think>`. Depende de: —. RF: RF-06
  **Hecho cuando:** con la respuesta de Ollama simulada, una llamada a herramienta devuelve un `toolCall` con argumentos y un texto normal llega sin herramientas.
### Buscar y responder

- [x] **T07 — Decidir si hay que buscar.** `SearchRouter` y su prompt: una llamada al modelo que devuelve si se busca y con qué consulta. Aún no se conecta al chat. **Test primero.** Depende de: T06. RF: RF-06, RF-07
  **Hecho cuando:** con el modelo simulado, un saludo no pide búsqueda, una pregunta devuelve su consulta y una respuesta ilegible busca con el mensaje del usuario.
- [x] **T08 — Responder con los fragmentos.** `ConversationRunner`: router, `DocumentRetriever` si hay que buscar, y respuesta con los fragmentos delimitados. Prompt: responder solo con ellos y no inventar. Sin citas y aún sin conectar al chat. **Test primero.** Depende de: T05, T07. RF: RF-06, RF-10, RF-13
  **Hecho cuando:** con el modelo y Bedrock simulados, si no hay que buscar no se llama a Bedrock, si hay que buscar el modelo recibe los fragmentos, y sin áreas permitidas no hay router ni búsqueda.
- [x] **T09 — Conectar el chat.** `Assistant` usa `ConversationRunner` y trata los fallos de Bedrock como los de Ollama. **Test primero.** Depende de: T08. RF: RF-11, RF-13, RF-16
  **Hecho cuando:** la sesión guarda la pregunta y la respuesta sin fragmentos, un fallo de Bedrock muestra el error en español sin guardar nada y, en el panel, el usuario comprueba que responde sobre un documento.

- [x] **T10 — Avisar de la falta de permiso.** Si se ha buscado y al usuario le falta algún área, `ConversationRunner` añade tras `answer_prompt` un aviso con las áreas que no puede consultar; sin ninguna área, `system_prompt` dice que el usuario no está autorizado. **Test primero.** Depende de: T09. RF: RF-18
  **Hecho cuando:** con el modelo y Bedrock simulados, un usuario de Facturas recibe el aviso de Seguros (y al revés), Bedrock solo busca en su área y un `admin` no recibe aviso; en el panel, el usuario comprueba la respuesta.

### Citas

- [x] **T11 — Citar los documentos.** El prompt pide citar con `[Dn]`; `ConversationRunner` cambia cada etiqueta por el nombre del archivo, descarta las que no existan y devuelve los `document_id` de las fuentes. **Test primero.** Depende de: T09. RF: RF-10, RF-11, RF-14
  **Hecho cuando:** una cita válida muestra el nombre del archivo, una inventada desaparece y, si buscó sin citar, las fuentes son los documentos recuperados.
- [x] **T12 — Guardar las fuentes en la sesión.** `Assistant` guarda los `document_id` junto a la respuesta; el modelo no los recibe. **Test primero.** Depende de: T11. RF: RF-11
  **Hecho cuando:** la respuesta guardada lleva sus fuentes solo si las hay, y el texto enviado al modelo no las incluye.

### Repreguntas sobre un documento

- [x] **T13 — Listar los documentos ya citados.** `CitedDocuments`: a partir de las fuentes del historial, los documentos que existen y el usuario puede ver. **Test primero.** Depende de: T12. RF: RF-06
  **Hecho cuando:** no aparecen los borrados ni los de un área no permitida, y dos archivos con el mismo nombre se distinguen por su factura o póliza.
- [x] **T14 — Elegir el documento en el router.** `SearchRouter` recibe esa lista y puede indicar `document`. **Test primero.** Depende de: T13. RF: RF-06, RF-08
  **Hecho cuando:** el router devuelve el documento elegido y un nombre fuera de la lista se ignora.
- [x] **T15 — Buscar solo en ese documento.** `ConversationRunner` pasa el documento elegido a `DocumentRetriever`, que ya sabe filtrar por él. **Test primero.** Depende de: T14. RF: RF-08
  **Hecho cuando:** con Bedrock simulado, el filtro lleva el `document_id` elegido además de las áreas, y sin documento lleva solo las áreas.

## Fase 5 — Interfaz

- [x] **T16 — Mostrar las fuentes en el panel.** Bajo cada respuesta, nombre del archivo y factura o póliza, solo de los documentos que el usuario puede ver. **Test primero.** Depende de: T12. RF: RF-14, RF-15
  **Hecho cuando:** se ven las fuentes de la respuesta, un saludo no muestra ninguna y no aparece un documento sin permiso.
- [ ] **T17 — Añadir "Abrir registro".** Enlace a la edición de la factura o póliza, solo si el usuario puede ver el registro. **Test primero.** Depende de: T16. RF: RF-15
  **Hecho cuando:** sin permiso no aparece el enlace y, en el panel, lleva al registro correcto.

## Cierre

- [ ] **T18 — Quitar `max_tool_calls`.** Se borra de `config/assistant.php` y de `.env.example`: el router hace una sola búsqueda. Depende de: T09. RF: RF-07
  **Hecho cuando:** no queda ninguna referencia en el código ni en la configuración.
- [ ] **T19 — Verificación final.** Depende de: T04, T10, T15, T17, T18. RF: RF-01 a RF-18
  **Hecho cuando:** RF-01 a RF-18 están comprobados con los servicios simulados, `./vendor/bin/pest` está en verde y `./vendor/bin/pint` no cambia nada.

## Cobertura de RF

| RF | Tareas |
|----|--------|
| RF-01, RF-02 | T03 |
| RF-03, RF-04, RF-05 | T04 |
| RF-06 | T07, T08, T13, T14 |
| RF-07 | T07, T18 |
| RF-08 | T05, T14, T15 |
| RF-09 | T05 |
| RF-10 | T08, T11 |
| RF-11 | T09, T11, T12 |
| RF-13 | T08, T09 |
| RF-14 | T11, T16 |
| RF-15 | T16, T17 |
| RF-16 | T09 |
| RF-17 | T02 |
| RF-18 | T10 |

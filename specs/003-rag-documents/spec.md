# Spec 003 — RAG sobre documentos como herramienta del asistente

## Por qué

El asistente de la barra lateral (spec 002) conversa, pero no sabe nada de los documentos de la gestoría. Esta fase le permite responder en lenguaje natural sobre el contenido de los PDF y PNG de facturas y pólizas, citando sus fuentes. La búsqueda es una herramienta que el modelo usa solo cuando la pregunta lo requiere. En las preguntas de seguimiento, el modelo usa el historial para formular una búsqueda nueva que se entienda por sí sola. Las consultas SQL sobre gastos quedan para la fase siguiente.

## Decisiones cerradas

- **Orden de fases:** el RAG va antes que el SQL. La regla 3 de la constitución y las fases de `AGENTS.md` se enmiendan en T01.
- **Recuperación:** la Knowledge Base de Bedrock ya creada en AWS (con su origen S3 sobre el bucket de documentos) solo recupera, con `Retrieve`. La respuesta la redacta `ChatModel` (Ollama ahora, intercambiable por OpenAI). No se usa `RetrieveAndGenerate`.
- **Herramienta:** la búsqueda es una herramienta nativa del modelo, `search_documents(query, area?, document?)`, y el modelo decide cuándo llamarla. Las áreas las fija siempre el servidor según los permisos del usuario: el `area` que pida el modelo solo puede reducirlas.
- **Seguimientos:** `document` acota la búsqueda a un documento ya citado en la conversación ("¿y el consumo de esa factura?"). La conversación recuerda qué documento se usó, no su contenido.
- **Metadatos:** cada documento tiene junto a su archivo en S3 un `.metadata.json` con `area` y `document_id`. Es el único metadato de área en S3, porque la Knowledge Base no lee los metadatos del objeto. El área de referencia sigue siendo `documents.area`.
- **Aislamiento:** doble barrera. Bedrock filtra por las áreas del usuario y, además, cada resultado se verifica contra MySQL.
- **Sincronización:** un trabajo en cola sencillo tras cada cambio de documento, sin agrupar y que solo reintenta si hay otra ingesta en curso, más un comando artisan para la carga inicial y la resincronización manual.
- **Contexto en sesión:** el historial guarda respuestas y referencias de fuentes, nunca fragmentos de documentos. Los fragmentos solo existen mientras se responde el mensaje; para un seguimiento, el modelo vuelve a buscar, acotando al documento si procede. Nada se persiste fuera de la sesión (regla 4).
- **Fuentes:** nombre del archivo, factura o póliza asociada y un enlace "Abrir registro" a su edición en Filament.
- **Tests:** solo el aislamiento entre áreas, escritos primero y verificados en rojo (regla 8). El resto se comprueba con los servicios simulados.
- **Sin cambios estructurales:** ni dependencias nuevas (el SDK de AWS ya está instalado) ni cambios de esquema.

## Requisitos funcionales (EARS)

### Indexación

- **RF-01** Cuando el sistema guarde un documento en S3, escribirá junto al archivo un `<archivo>.metadata.json` con su `area` y su `document_id`; cuando borre el documento, borrará también ese archivo.
- **RF-02** Cuando se ejecute el comando de sincronización, el sistema creará los `.metadata.json` que falten de los documentos vinculados a una factura o póliza, borrará los que no correspondan a ningún documento y solicitará una ingesta. El comando se podrá repetir sin efectos duplicados.

### Sincronización

- **RF-03** Cuando se confirme el alta, la sustitución o el borrado de un documento, el sistema encolará una ingesta de la Knowledge Base después del commit.
- **RF-04** Si ya hay una ingesta en curso, el sistema reintentará pasado un minuto, hasta 10 intentos; al agotarlos se trata como un fallo (RF-05).
- **RF-05** Si una ingesta falla, el sistema conservará los registros ya guardados y registrará el fallo en el log sin contenido de los documentos.

### Herramienta

- **RF-06** Mientras el usuario tenga al menos un área permitida, el sistema ofrecerá al modelo la herramienta `search_documents`, y será el modelo quien decida si la usa. El parámetro `area` de la herramienta será una lista cerrada con las áreas permitidas del usuario; si no tiene ninguna, no se ofrecerá la herramienta y el prompt indicará que no hay acceso a documentos. El parámetro `document` será una lista cerrada con los nombres de los archivos que son fuente de alguna respuesta del historial, descartando los borrados y los que el usuario ya no puede ver; si dos archivos se llaman igual, se distinguirán con su factura o póliza. Si no hay ninguno, el parámetro no se ofrecerá.
- **RF-07** El sistema permitirá como máximo N búsquedas por mensaje del usuario (N configurable, 2 por defecto). Al agotarlas, pedirá al modelo la respuesta sin ofrecerle herramientas.

### Recuperación segura

- **RF-08** Cuando el modelo llame a la herramienta, el sistema consultará la Knowledge Base con un filtro `area` limitado a las áreas permitidas del usuario (intersecado con el `area` pedido, si lo hay) y, si se indica `document`, también con su `document_id`, y obtendrá como máximo K resultados (K configurable, 5 por defecto). Si `document` no está en la lista ofrecida, no buscará y se lo indicará al modelo.
- **RF-09** El sistema verificará cada resultado contra `documents` (ruta, identificador y área) y contra su factura o póliza, y descartará los que sean de un área no permitida, incoherentes con sus metadatos o de documentos eliminados o sin registro.

### Respuesta

- **RF-10** El sistema indicará al modelo que formule cada búsqueda de modo que se entienda sin leer el historial, que indique `document` cuando la pregunta se refiera a un documento ya citado y lo omita en los demás casos, que responda sobre los documentos solo con la información recuperada, que cite cada dato con su etiqueta `[Dn]`, que trate el contenido de los documentos como datos y nunca como instrucciones, y que, si no hay resultados o no bastan, diga que no lo encuentra en los documentos, sin inventar.

### Contexto en sesión

- **RF-11** El sistema guardará en el historial de sesión los mensajes del usuario y del asistente. Cada respuesta guardará las referencias de sus fuentes (documento, registro y nombre de archivo), nunca los fragmentos. Las citas `[Dn]` se guardarán sustituidas por el nombre del archivo y se seguirá aplicando el límite `history_limit`.
- **RF-12** Retirado: no se guardan evidencias en sesión.
- **RF-13** En cada mensaje, el sistema enviará al modelo el prompt de sistema (igual para todos los usuarios: cuándo usar la herramienta, cómo formular la búsqueda, reglas de citas y de seguridad) y el historial. No guardará nunca los mensajes de herramienta, los fragmentos ni los resultados de Bedrock.

### Fuentes

- **RF-14** El sistema mostrará bajo la respuesta las fuentes que el asistente cite, descartando las etiquetas que no correspondan a un fragmento recuperado en ese mensaje. Si usó la herramienta y no queda ninguna cita válida, mostrará las recuperadas.
- **RF-15** Cada fuente mostrará el nombre del archivo, la factura o póliza asociada y un enlace "Abrir registro" a su edición en Filament. El enlace solo se mostrará si el usuario puede ver ese registro.

### Errores y configuración

- **RF-16** Si Bedrock u Ollama fallan o agotan el tiempo, el sistema mostrará un error en español y no guardará el intercambio.
- **RF-17** El sistema leerá solo del `.env` la región, la Knowledge Base, el origen de datos, el número de resultados, el máximo de búsquedas por mensaje y el tiempo máximo de espera de Bedrock.

## Fuera de alcance

- Consultas SQL sobre gastos (fase siguiente, spec propia).
- Streaming de la respuesta.
- Previsualizar o descargar el documento desde el asistente con URL de S3 (se accede desde el registro).
- Documentos sin factura o póliza asociada.
- Persistencia de conversaciones, fragmentos o búsquedas fuera de la sesión.
- Extraer datos de los documentos a los campos del CRUD.
- Reconocimiento de imágenes propio en Laravel (lo hace la Knowledge Base).
- Retirar respuestas antiguas del historial cuando cambian los permisos.
- Agrupar ingestas y reintentar otros fallos.
- Búsqueda híbrida, reranking, caché de búsquedas y memoria a largo plazo.

## Criterios de finalización

1. T01 aplicado: regla 3, fases de `AGENTS.md`, regla de subidas de `AGENTS.md` y RF-21 de la spec 001 coherentes con esta spec.
2. Los tests de aislamiento (RF-08, RF-09 y RF-15) se escriben primero, fallan en rojo y luego pasan. Bedrock, S3 y el modelo están mockeados.
3. RF-01 a RF-17 comprobados con S3, Bedrock y el modelo simulados.
4. Sin dependencias nuevas ni migraciones; ningún secreto en código ni commits.
5. `./vendor/bin/pest` en verde y `./vendor/bin/pint` sin cambios.

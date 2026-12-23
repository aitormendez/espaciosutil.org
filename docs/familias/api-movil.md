# Familias en la API móvil

Las familias que se configuran en [WordPress](../context/cde-familias.md) organizan tanto el índice de la web como el de la app. Para cambiar el nombre, el orden, la adscripción de una serie o su [símbolo](iconos.md), se edita el catálogo o la serie en WordPress. La app recibe los cambios al volver a cargar el curso.

## Lecturas con familias

La [API móvil](../../site/web/app/mu-plugins/cde-mobile/api.php) admite la opción `include=families` desde el 22 de diciembre de 2026.

| Petición | Qué recibe la app |
| --- | --- |
| `GET /wp-json/cde-mobile/v1/course?include=families` | `series_groups` para agrupar las series del índice y `continue_family` para identificar la familia en «Continuar». |
| `GET /wp-json/cde-mobile/v1/lessons/{lessonId}?include=families` | `family_context` para contrastar la familia de la lección abierta con el índice. |

Sin la opción se conservan la estructura de la respuesta y el cálculo de revisión anteriores. Esta ampliación es de solo lectura. No requiere migraciones ni consultas a otros servicios.

## Resolución de la familia y del símbolo

El [adaptador móvil](../../site/web/app/mu-plugins/cde-mobile/families.php) recibe solo las series que el alumno puede consultar. Comparte con Sage tanto la [asignación de familias](../../site/web/app/mu-plugins/cde-families/families.php) como su [presentación y ordenación](../../site/web/app/mu-plugins/cde-families/presentation.php). La respuesta añade `series_groups` con referencias a los nodos ya autorizados, respetando el orden editorial, las bandas históricas y «Otras series» al final. Para la Guía no hay distintivo en lección ni en continuidad. El color lima solo se aplica a la última banda sin asignación cuando la preceden otros grupos.

Los campos `continue_family` del curso y `family_context` del detalle contienen `series_node_id` y `group_key` o un valor nulo. La resolución contrasta la raíz del árbol autorizado con todos los términos de la lección y sus antecesores. Si las raíces son ambiguas, falta el dato o no coinciden, se omite el distintivo. Una lectura de progreso no calcula grupos.

El símbolo opcional se proyecta como geometría monocroma con caja, trazado absoluto y grosor. Los adjuntos SVG se leen de la biblioteca local de Medios. Los cuatro símbolos históricos usan sus recursos del tema. El grosor cero indica relleno. Solo se admiten los segmentos M, L, C y Z de la colección. Se limitan tamaño, componentes y coordenadas. Las imágenes no compatibles producen un icono nulo. El nombre sigue legible y la revisión incluye cualquier cambio de presentación efectiva. No se envían XML, rutas locales, IDs de adjunto ni scripts.

## Diagnóstico

- **Faltan las franjas del índice.** Comprobar que la petición de curso incluye `include=families` y que cada raíz de tipo `series` figura una sola vez en `series_node_ids`. Si la agrupación falta o es incoherente, la app muestra la lista completa de series autorizadas sin agrupar.
- **Falta el distintivo de una lección.** Comprobar primero si es la Guía. Para las demás, contrastar los términos de la lección y sus antecesores con la serie del índice. La app solo muestra el distintivo cuando coinciden el identificador de serie y la clave de grupo.
- **Falta solo el símbolo.** Revisar el adjunto y la geometría admitida antes de cambiar la adscripción de la serie.
- **La consulta falla.** Una sesión ausente o inválida devuelve `401`, la falta de acceso devuelve `403` y una lección inexistente o sin publicar devuelve `404`. Las [comprobaciones de acceso](../../site/web/app/mu-plugins/cde-mobile/access.php) se mantienen para ambas modalidades. Las respuestas llevan `Cache-Control: private, no-store` y `Vary: Authorization`.

## Verificación y entrega del 22 de diciembre de 2026

El [esquema del servidor](../../site/web/app/mu-plugins/cde-mobile/contract.json) refleja el [contrato de la app](https://github.com/aitormendez/app-cde-movil/blob/main/docs/api/familias-v1.md). Desde la raíz del repositorio, ejecutar `php site/tests/cde-mobile-families.php`. La [prueba en memoria](../../site/tests/cde-mobile-families.php) pasó 33 comprobaciones con datos sintéticos, incluidos los once símbolos del catálogo y los cuatro históricos. La opción `--json` permite contrastar las respuestas con OpenAPI.

El [despliegue de familias en producción](https://github.com/aitormendez/espaciosutil.org/actions/runs/51073598666) publicó `10be53b` de `main` como versión `20261222134855`. Se cotejaron las huellas de los siete archivos de ejecución y las respuestas privadas sin sesión. La lectura del adaptador en producción confirmó 11 familias definidas y 16 series visibles, cada una en un solo grupo. Las familias 01, 02, 04 y 09 reunían 11, 2, 1 y 1 series respectivamente. La Guía era la única serie sin asignación.

Se comprobó la familia 04 en «La construcción del relato» y la ausencia de distintivo en «Presentación del curso». La [entrega posterior de presentaciones](https://github.com/aitormendez/espaciosutil.org/actions/runs/51091734413) incorporó estos cambios en `6dcb365` y sustituyó la versión anterior por `20261222151048`.

Las compilaciones de Google Play y TestFlight se distribuyeron a grupos internos con la API de producción. El [registro de la app](https://github.com/aitormendez/app-cde-movil/blob/main/docs/entregas/familias-de-series-2026-12-22.md) recoge las versiones, las capturas y las pruebas pendientes en teléfonos físicos con una cuenta autorizada.

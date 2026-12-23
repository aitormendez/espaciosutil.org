# Buscador de lecciones de la app

La ruta privada `POST /wp-json/cde-mobile/v1/lessons/search` recibe un cuerpo como `{"query":"creación de la realidad","page":1}` con la sesión móvil habitual. Envía la consulta en el cuerpo para evitar incluirla en la URL. La respuesta se sirve con `private, no-store`. No se guarda historial de consultas. La búsqueda pública de la web conserva su funcionamiento.

El [contrato](../site/web/app/mu-plugins/cde-mobile/contract.json) define `LessonSearchRequest` y `LessonSearchPage`. La solicitud admite hasta 120 caracteres y requiere al menos una palabra significativa de dos caracteres. La página comienza en 1. La API devuelve el total autorizado, la página y diez coincidencias como máximo. Cada fila incluye el identificador de lección y un fragmento plano de hasta 200 caracteres cuando el título no contiene todos los términos. La app recupera contexto y progreso de su índice. También usa ese índice para ofrecer [etiquetas](etiquetas-api-movil.md) y series.

El [buscador](../site/web/app/mu-plugins/cde-mobile/search.php) utiliza las comprobaciones de sesión y membresía del despachador y aplica el acceso individual antes de leer el texto o contar la coincidencia. Busca en título, introducción, extracto y resumen. El lector de estudio extrae el texto visible. Se prioriza la frase del título y después los títulos con todos los términos, con desempate por orden de curso y clave de nodo. Cada página se calcula contra el contenido vigente sin mantener un segundo índice permanente.

## Verificación y entrega

Ejecutar `php site/tests/cde-mobile-search.php` y `php site/tests/cde-mobile-families.php` desde la raíz de la web. El primero usa el despachador y los controles de acceso del complemento con funciones de WordPress, sesiones y datos simulados. La opción `--json` exporta los casos para la prueba nativa de la app. Antes de distribuir, verificar en staging el acceso con dos cuentas de permisos distintos, las búsquedas en contenido real y la latencia con el catálogo completo. Publicar la ruta junto con la extensión de etiquetas antes de distribuir la app. No hay migración de base de datos.

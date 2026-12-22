# Presentaciones de lecciones en la API móvil

Las lecturas de `cde-mobile/v1` comparten con el visor web el estado de publicación y la composición de `cde-presentations`. El contrato de la aplicación está en `docs/api/openapi.json` y `docs/api/presentaciones-v1.md` del proyecto App móvil. Para estas dos operaciones prevalece sobre el ejemplo inicial del apartado 9 de «Presentaciones CDE, contrato v1».

- `GET /lessons/{lessonId}/presentation` devuelve `schema_version`, `lesson_id`, `available` y `presentation`. Si se desactiva o vacía la presentación, devuelve 200 con `available=false` y `presentation=null`. Si está activa, la composición incluye `revision`, `page_count` y `slides`. Cada página incluye número editorial, texto alternativo y variantes por ancho en píxeles.
- `GET /lessons/{lessonId}/presentation/{revision}/{page}/{width}` devuelve el WebP verificado. La URL del manifiesto se interpreta respecto a la base móvil del entorno activo. La referencia de cada página puede apuntar a otro paquete y a otra posición de origen. Se conserva la URL de `admin-post.php` para la web y la previsualización editorial.

El cliente envía la sesión Bearer en ambas solicitudes. Cada lectura comprueba HTTPS, sesión, membresía y permiso sobre la lección de la ruta. Los datos se sirven con `Cache-Control: private, no-store` y `Vary: Authorization`. La respuesta REST queda sin datos serializables al servir una imagen. El filtro de salida solo transmite el archivo para la solicitud y la respuesta autorizadas. HEAD omite el cuerpo.

Una sesión inválida devuelve 401. El acceso denegado devuelve 403. Una lección o variante retirada devuelve 404. Una revisión sustituida devuelve 409 con `presentation_revision_changed`. Una referencia rota o una imagen dañada produce 503. La app puede consultar el manifiesto de nuevo sin alterar el progreso, el cuestionario ni la navegación del índice.

## Verificación local

Desde la raíz, ejecutar `php site/tests/cde-mobile-presentations.php` con PHP y GD con soporte WebP. La prueba crea y retira dos paquetes en un directorio temporal, simula la sesión y la frontera con WordPress y PMPro, y comprueba composición, orden, permisos, entrega, cabeceras, errores y compatibilidad con las URLs web. Ejecutar también `php site/tests/cde-mobile-families.php`.

Antes del despliegue hay que comprobar en staging la respuesta REST completa a través del servidor web, con un alumno autorizado y una lección publicada. Comparar el orden con la web, retirar una página y verificar que se rechaza la revisión anterior. Confirmar que no se almacena el contenido privado en cachés intermedias.

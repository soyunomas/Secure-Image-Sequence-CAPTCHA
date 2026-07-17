# Informe de pruebas — Secure Image Sequence CAPTCHA 1.6.0

## Fase 1: primitivas de seguridad

Superadas:

- Hash de sesión anónima.
- Vinculación del token al contexto y objeto.
- Aceptación y rechazo de HMAC de solución.
- Coincidencia CIDR IPv4 e IPv6.
- Rechazo de cabeceras reenviadas desde pares no confiables.
- Aceptación únicamente desde CIDR de proxy confiables.
- Resolución de `X-Forwarded-For` de derecha a izquierda.
- Consumo atómico y rechazo de replay.
- Rate limiting por ventana fija.
- Techo adicional por IP resistente a la rotación de cookies.

Comando: `php tests/test-security.php`

## Fase 2: imágenes y protocolo del desafío

Superadas:

- El paquete contiene 40 imágenes PNG válidas de 256 × 256 píxeles.
- Animales, frutas, objetos y vehículos contienen 10 imágenes cada uno.
- Todas las categorías incluyen al menos nueve candidatas válidas.
- Creación de nueve candidatas distintas y solución ordenada de cuatro imágenes.
- Catálogos MO válidos con 106 cadenas traducidas para español, alemán y francés.
- Traducción de la pregunta, nombres de imágenes y estados dinámicos de JavaScript según el idioma de WordPress.
- Ausencia de etiquetas semánticas en el texto alternativo.
- Ausencia de rutas o nombres originales en las URLs candidatas.
- Ausencia de la secuencia correcta en texto plano dentro del transitorio.
- Aceptación de la secuencia correcta.
- Rechazo de replay.
- Rechazo de respuesta incorrecta y consumo inmediato.
- Mutación del flujo PNG manteniendo una firma PNG válida.

Comandos: `php tests/test-challenge.php` y comprobación de integridad del paquete.

## Fase 3: integración WordPress

Superadas:

- Arranque de la clase principal mediante stubs de WordPress.
- Saneamiento estricto de casillas y límites numéricos.
- Fallback de fuente de imagen inválida.
- Saneamiento de CIDR y rechazo de redes globales.
- Sintaxis PHP de todos los archivos ejecutables.
- Sintaxis JavaScript.
- Bloqueo HTTP de los scripts PHP de prueba.

Comandos: `php tests/test-plugin-smoke.php`, `php -l` y `node --check assets/js/sisc-captcha.js`.

## Fase 4: regresiones de seguridad

Comprobadas:

- Taxonomía fuera de REST.
- Bloqueo de comentarios REST anónimos.
- Eliminación del método anónimo `wp.newComment` en XML-RPC.
- Callback XML-RPC público.
- Separación de contadores de comentarios y login.
- Consumo antes de comparar la solución.
- Ausencia de `wp_hash_password()` para el pequeño espacio de respuestas.
- Endpoint opaco y metadatos genéricos.
- Exigencia de CIDR confiables y rechazo de redes globales.
- Límite de selección en frontend.

Comando: `python3 tests/test-static.py`.

## Entorno y limitaciones

Las pruebas se ejecutan en un entorno aislado de PHP, Node y Python, no en una instalación completa de WordPress con navegador. La rama sin GD se prueba directamente. El código mantiene compatibilidad con PHP 7.4.

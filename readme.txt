=== Secure Image Sequence CAPTCHA ===
Contributors: soyunomas
Tags: captcha, comments, login, registration, security, brute force
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Protege comentarios, inicio de sesión y registro con desafíos visuales de secuencia, de un solo uso y vinculados a una sesión segura.

== Description ==

Secure Image Sequence CAPTCHA 1.6.0 protege comentarios, inicio de sesión y registro mediante una secuencia ordenada de cuatro imágenes entre nueve candidatas.

La versión 1.6.0 incluye:

* 40 imágenes PNG de 256 x 256 píxeles, 10 por categoría.
* Categorías de animales, frutas, objetos y vehículos.
* Cuadrícula de 9 candidatas y respuesta ordenada de 4 imágenes sin duplicados.
* Inglés como idioma base y traducciones completas al español, alemán y francés.
* Protección configurable e independiente para comentarios, login y registro.
* Bloqueo opcional de acceso por IP con intentos y duración configurables.

= Protocolo seguro =

* Un único intento por desafío, consumido atómicamente incluso si la respuesta es incorrecta.
* URLs de imagen opacas y metadatos genéricos; los nombres, categorías y rutas originales no aparecen en el DOM.
* HMAC-SHA-256 con secreto del servidor y comparación en tiempo constante.
* Vinculación a una sesión anónima HttpOnly, al contexto del formulario y al ID de la entrada cuando corresponde.
* Caducidad de tres minutos y protección contra replay.
* Límites separados para generación, validación, imágenes, comentarios y bloqueo de login.
* Techos por IP resistentes a la rotación de cookies.
* Cabeceras de proxy aceptadas únicamente desde CIDR de proxy confiables configurados por el administrador.
* Resolución de `X-Forwarded-For` de derecha a izquierda y rechazo de CIDR globales.
* Contadores independientes para comentarios y login.
* Bloqueo por defecto de comentarios anónimos mediante REST y XML-RPC cuando el CAPTCHA de comentarios está activo.
* Gestión de categorías personalizadas restringida a administradores.
* Validación de firma, MIME, tamaño, dimensiones y píxeles antes de decodificar imágenes personalizadas.

= Imágenes y accesibilidad =

Las 40 ilustraciones se crearon individualmente con un modelo generativo, tomando el estilo anterior como referencia, y se normalizaron a PNG opaco sin texto, logotipos ni marcas de agua.

La interfaz admite teclado, foco visible, orden numerado, reinicio de selección, límite de cuatro elecciones, instrucciones accesibles y estados mediante `aria-live`.

Cuando PHP GD está disponible se aplican pequeñas transformaciones por desafío. Sin GD se modifica de forma segura el flujo codificado para impedir la identificación directa mediante hashes estáticos.

= Idiomas =

El CAPTCHA sigue el idioma activo de WordPress. Inglés es el idioma de reserva y el paquete incluye español, alemán y francés. También reutiliza la traducción base para variantes regionales como `es_MX`, `de_AT` o `fr_CA`.

La pregunta, los 40 nombres, las instrucciones, los estados JavaScript, los errores y los ajustes están traducidos. En categorías personalizadas se muestran los títulos escritos por el propietario en la biblioteca de medios.

== Installation ==

1. Realiza una copia de seguridad del sitio.
2. Sube el ZIP desde Plugins > Añadir nuevo > Subir plugin.
3. Activa el plugin o sustituye la versión anterior.
4. Abre Ajustes > Image Sequence CAPTCHA.
5. Activa Comentarios, Login y/o Registro.
6. Revisa la fuente de imágenes y el bloqueo de acceso.
7. Conserva `REMOTE_ADDR` salvo que utilices un proxy o CDN y conozcas sus CIDR reales.

Las opciones de la versión 1.5.0 se conservan. Las configuraciones antiguas de cabeceras IP se restablecen al modo seguro hasta configurar proxies confiables. Los desafíos pendientes de versiones anteriores quedan invalidados.

== Frequently Asked Questions ==

= ¿Cuántas imágenes incluye cada categoría? =

Cada categoría contiene 10 imágenes y el desafío muestra 9 candidatas distintas. La décima imagen permite variar la cuadrícula entre desafíos.

= ¿Qué idiomas incluye? =

Inglés, español, alemán y francés. El idioma se selecciona automáticamente mediante la configuración activa de WordPress. Para otros idiomas se utiliza el inglés como reserva.

= ¿Cómo funcionan las imágenes personalizadas? =

Crea categorías CAPTCHA en la biblioteca de medios y asigna al menos 9 imágenes ráster distintas a cada categoría. Se admiten JPEG, PNG, GIF, WebP y AVIF. SVG se excluye deliberadamente. Los títulos de los adjuntos forman el texto de la pregunta.

= ¿Por qué se bloquean comentarios anónimos por REST y XML-RPC? =

Esas interfaces no muestran el CAPTCHA del navegador y permitirían evitarlo. Los desarrolladores pueden modificar este comportamiento con `sisc_block_anonymous_rest_comments` y `sisc_block_xmlrpc_comments` después de implementar una comprobación equivalente.

= ¿Qué configuro detrás de Cloudflare u otro proxy? =

Introduce únicamente las redes que pueden conectar directamente con el servidor de origen y selecciona después la cabecera correspondiente. Una cabecera reenviada se ignora si `REMOTE_ADDR` no pertenece a uno de esos CIDR. No utilices `0.0.0.0/0` ni `::/0`.

= ¿Puede un bot resolver el CAPTCHA? =

Un sistema avanzado de visión artificial puede resolver CAPTCHAs visuales. Esta versión elimina la resolución directa mediante HTML, nombres de archivo o URLs, e impide reintentos sobre el mismo desafío. En sitios de alto riesgo debe combinarse con moderación, antispam, límites del servidor y, cuando proceda, un WAF.

== Upgrade Notice ==

= 1.6.0 =

Actualización de seguridad mayor. Después de sustituir 1.5.0, revisa los CIDR de proxies confiables y prueba cada formulario protegido. Se conservan las opciones, pero los desafíos pendientes se invalidan.

== Changelog ==

= 1.6.0 =

* Seguridad: eliminada la fuga de respuestas mediante `alt`, HTML, nombres de archivo y rutas.
* Seguridad: añadido endpoint opaco, sesión anónima, vinculación al formulario y consumo atómico de un solo intento.
* Seguridad: sustituido `wp_hash` por HMAC-SHA-256 con secreto del servidor.
* Seguridad: añadidos límites independientes y techos por IP resistentes a la rotación de cookies.
* Seguridad: añadido bloqueo HTTP 429 tras fallos reiterados de CAPTCHA en comentarios.
* Seguridad: las cabeceras proxy requieren CIDR confiables y `X-Forwarded-For` se resuelve de derecha a izquierda.
* Seguridad: rechazados CIDR globales y valores múltiples en cabeceras de una sola IP.
* Seguridad: separados los contadores de comentarios y login.
* Seguridad: bloqueados por defecto los bypass anónimos REST/XML-RPC de comentarios.
* Seguridad: corregido el callback XML-RPC.
* Seguridad: restringida a administradores la gestión de categorías CAPTCHA.
* Seguridad: añadida validación real de imágenes y excluido SVG.
* Imágenes: sustituido el conjunto anterior de 34 recursos por 40 imágenes, 10 por categoría.
* UX: ampliada la cuadrícula de 7 a 9 candidatas y conservada la secuencia de 4.
* UX: añadidos teclado, foco, orden visible, reinicio y estado accesible.
* Idiomas: añadidos inglés, español, alemán y francés para el desafío, sus 40 objetos, JavaScript, errores y ajustes.
* Mantenimiento: añadidas limpieza horaria, desinstalación completa y pruebas de regresión.
* Compatibilidad: conservadas las opciones de 1.5.0 e invalidados los desafíos pendientes de protocolos anteriores.

= 1.5.0 =

* **Corrección de fuga de información:** deshabilitado por defecto el endpoint REST que exponía los nombres de las categorías CAPTCHA.
* **Fortalecimiento frente a IP spoofing:** reescrita la detección de IP para evitar cabeceras falsificadas y mejorar el uso detrás de proxies y CDN.
* **Protección de soluciones:** las respuestas pasaron a almacenarse mediante `wp_hash` en lugar de texto plano. En 1.6.0 este mecanismo se sustituye por HMAC-SHA-256.
* **Experiencia de uso:** añadida una herramienta de diagnóstico de IP en la página de ajustes.
* **Mantenimiento:** añadida limpieza completa de términos de taxonomía durante la desinstalación.
* **Hardening:** añadidos archivos `index.php` vacíos para impedir el listado de directorios.

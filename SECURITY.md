# Política de seguridad

La compilación auditada de la versión 1.6.0 limita generación, validación e imágenes tanto por sesión como por IP validada. Las categorías CAPTCHA personalizadas requieren `manage_options`, y cada archivo ráster se vuelve a comprobar por firma, tamaño y dimensiones antes de decodificarse.

Comunica las vulnerabilidades de forma privada al propietario del repositorio antes de abrir un issue público. Incluye versión afectada, condiciones de reproducción, impacto y una prueba de concepto mínima.

## Límites del diseño

La versión 1.6.0 está diseñada para impedir la correlación trivial mediante HTML, el replay, la fuerza bruta contra un desafío persistente, el bypass mediante cabeceras de proxy falsificadas y el bypass de comentarios por interfaces alternativas. No afirma que el reconocimiento visual sea irresoluble.

En sitios de alto valor debe combinarse con moderación, Akismet u otro sistema de reputación/contenido, límites del WAF y versiones actuales de WordPress y PHP.

## Configuración de proxies

Las cabeceras reenviadas solo se utilizan cuando la dirección del par directo pertenece a un CIDR confiable configurado por el administrador. Se rechazan CIDR globales. Conserva `REMOTE_ADDR` salvo que el origen solo sea accesible a través de las redes de proxy configuradas.

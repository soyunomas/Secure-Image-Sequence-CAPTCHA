import gettext
from pathlib import Path
root=Path(__file__).resolve().parents[1]
php=(root/'includes/class-sisc-plugin.php').read_text()
challenge=(root/'includes/class-sisc-challenge.php').read_text()
security=(root/'includes/class-sisc-security.php').read_text()
js=(root/'assets/js/sisc-captcha.js').read_text()
manifest=(root/'images/manifest.php').read_text()
plugin=(root/'includes/class-sisc-plugin.php').read_text()
translations_ok=True
translation_samples={
 'es_ES':('Selecciona estas imágenes en orden: %s','gato','Selección completada.'),
 'de_DE':('Wähle diese Bilder in der angegebenen Reihenfolge aus: %s','Katze','Auswahl abgeschlossen.'),
 'fr_FR':('Sélectionnez ces images dans l’ordre : %s','chat','Sélection terminée.'),
}
for locale,expected in translation_samples.items():
 mo=root/'languages'/f'secure-image-sequence-captcha-{locale}.mo'
 try:
  with mo.open('rb') as stream: catalogue=gettext.GNUTranslations(stream)
  actual=(catalogue.gettext('Select these images in order: %s'),catalogue.gettext('cat'),catalogue.gettext('Selection complete.'))
  translations_ok=translations_ok and actual==expected
 except (OSError,EOFError):
  translations_ok=False
checks={
 'REST taxonomy disabled': "'show_in_rest'       => false" in php,
 'anonymous REST comments blocked': 'block_anonymous_rest_comments' in php,
 'XML-RPC anonymous comment method removed': "unset( $methods['wp.newComment'] )" in php,
 'XML-RPC failure callback public': 'public function record_xmlrpc_login_failure' in php,
 'comment failures separated from login counter': "rate_limited_ip( 'failed_comments'" in php,
 'one-time challenge marker': 'consume_once( $key )' in challenge,
 'challenge consumed before solution check': challenge.index('consume_once( $key )') < challenge.index('verify_solution_hmac'),
 'no password hashing for small solution space': 'wp_hash_password' not in challenge,
 'opaque image endpoint': "'action' => 'sisc_image'" in challenge,
 'generic alternative text': 'CAPTCHA option %d' in challenge,
 'trusted CIDR required for proxy headers': 'ip_matches_any_cidr' in security,
 'IP limiter resists cookie rotation': 'rate_limited_ip' in security and "request_rate_limited( 'generate_'" in challenge,
 'PHP tests blocked over HTTP': "'cli' !== PHP_SAPI" in (root/'tests/bootstrap.php').read_text() and "'cli' !== PHP_SAPI" in (root/'tests/test-plugin-smoke.php').read_text(),
 'custom taxonomy restricted to admins': "'assign_terms' => 'manage_options'" in php,
 'custom image decode bounds': 'MAX_IMAGE_PIXELS' in challenge and 'inspect_image_file' in challenge,
 'catch-all trusted CIDR rejected': '$prefix > 0' in security,
 'XFF chain resolved right to left': 'resolve_x_forwarded_for' in security and 'for ( $i = count( $chain ) - 1; $i >= 0; $i-- )' in security,
 'custom SVG excluded': "'image/avif'" in challenge and "'image/svg+xml'" not in challenge,
 'same-origin image policy': 'Cross-Origin-Resource-Policy: same-origin' in challenge,
 'frontend limits selection length': 'selected.length >= expectedLength' in js,
 'nine visible candidates configured': "define( 'SISC_TOTAL_IMAGES', 9 );" in (root/'secure-image-sequence-captcha.php').read_text(),
 'ten images declared per category': manifest.count("array( 'label' =>") == 40,
 'bundled labels translated at runtime': 'translate_predefined_label' in challenge,
 'JavaScript status messages localized': 'wp_localize_script' in plugin and 'SISCCaptchaI18n' in js,
 'Spanish German and French catalogues': translations_ok,
}
failed=[name for name,ok in checks.items() if not ok]
for name,ok in checks.items(): print(('PASS' if ok else 'FAIL')+': '+name)
if failed: raise SystemExit(1)

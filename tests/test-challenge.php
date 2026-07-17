<?php
require __DIR__ . '/bootstrap.php';
function check( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit(1); } }

echo "Running SISC challenge tests...\n";
$_COOKIE['sisc_session'] = str_repeat( 'c', 64 );
$_SERVER['REMOTE_ADDR'] = '203.0.113.20';
$security = new SISC_Security( array( 'proxy_header' => 'none', 'trusted_proxy_cidrs' => '' ) );
$service = new SISC_Challenge_Service( array( 'image_source' => 'predefined' ), $security );
$challenge = $service->create( 'comments', 99 );
check( ! is_wp_error( $challenge ), 'challenge creation' );
check( SISC_TOTAL_IMAGES === count( $challenge['images'] ), 'candidate count' );
check( false === strpos( $challenge['images'][0]['alt'], 'sol' ), 'semantic labels absent from alt text' );
check( false === strpos( $challenge['images'][0]['url'], '.png' ), 'source filename absent from URL' );
check( false === strpos( $challenge['images'][0]['url'], '/set-' ), 'source set absent from URL' );

$data = get_transient( SISC_CHALLENGE_PREFIX . $challenge['key'] );
check( is_array( $data ), 'challenge transient exists' );
check( ! isset( $data['correct_sequence'] ), 'plaintext solution not stored' );
$ids = array_keys( $data['images'] );
$solution = null;
foreach ( $ids as $a ) foreach ( $ids as $b ) foreach ( $ids as $c ) foreach ( $ids as $d ) {
	if ( count( array_unique( array($a,$b,$c,$d) ) ) < 4 ) { continue; }
	$candidate = implode( ',', array($a,$b,$c,$d) );
	if ( $security->verify_solution_hmac( $data['solution_hmac'], $challenge['key'], $candidate ) ) { $solution = $candidate; break 4; }
}
check( null !== $solution, 'test recovered solution for validation fixture' );
$input = array( 'key'=>$challenge['key'], 'token'=>$challenge['token'], 'sequence'=>$solution, 'website'=>'' );
check( true === $service->validate( 'comments', 99, $input ), 'correct solution accepted' );
$replay = $service->validate( 'comments', 99, $input );
check( is_wp_error( $replay ), 'replay rejected' );

$wrong_challenge = $service->create( 'comments', 99 );
check( ! is_wp_error( $wrong_challenge ), 'second challenge creation' );
$wrong_data = get_transient( SISC_CHALLENGE_PREFIX . $wrong_challenge['key'] );
$wrong_ids = array_keys( $wrong_data['images'] );
$wrong_sequence = implode( ',', array_reverse( array_slice( $wrong_ids, 0, 4 ) ) );
$wrong = $service->validate( 'comments', 99, array( 'key'=>$wrong_challenge['key'], 'token'=>$wrong_challenge['token'], 'sequence'=>$wrong_sequence, 'website'=>'' ) );
check( is_wp_error( $wrong ), 'wrong solution rejected' );
check( false === get_transient( SISC_CHALLENGE_PREFIX . $wrong_challenge['key'] ), 'wrong attempt consumes challenge' );

echo "PASS: all challenge tests\n";

$png = file_get_contents( glob( SISC_PLUGIN_DIR . 'images/animals/*.png' )[0] );
$method = new ReflectionMethod( SISC_Challenge_Service::class, 'mutate_image_bytes' );
$method->setAccessible( true );
$mutated = $method->invoke( $service, $png, str_repeat( 'e', 32 ), 'image/png' );
check( $mutated !== $png, 'fallback image bytes are challenge-specific' );
check( substr( $mutated, 0, 8 ) === substr( $png, 0, 8 ), 'mutated PNG remains a PNG stream' );
echo "PASS: encoded image mutation\n";

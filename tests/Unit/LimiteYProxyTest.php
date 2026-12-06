<?php
/**
 * El límite de peticiones no puede tumbar las notificaciones de verdad.
 *
 * Se contaban **todas** las peticiones por IP: 31 POST basura por minuto bastaban para que Redsys
 * recibiera 429 en las notificaciones buenas, que es un DoS trivial contra el cobro. Y detrás de un
 * proxy, todas las peticiones comparten `REMOTE_ADDR`, con lo que el filtro de IP no distinguía a
 * nadie (gateway#68).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Payment_Handler;
use Convoca\Gateway\Redsys_Client;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class LimiteYProxyTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_filtros'] = array();
		$GLOBALS['__gw_get_var'] = null;

		delete_transient( 'convoca_notify_rt_' . md5( '195.76.9.10' ) );

		$_SERVER['REMOTE_ADDR'] = '195.76.9.10';

		if ( ! defined( 'CONVOCA_GATEWAY_SECRET_KEY' ) ) {
			define( 'CONVOCA_GATEWAY_SECRET_KEY', base64_encode( str_repeat( 'A', 24 ) ) );
		}
	}

	/**
	 * Limpieza.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_filtros'] = array();
		$GLOBALS['__gw_get_var'] = null;

		// El contador del minuto se vive en la IP de Redsys: se limpia o las pruebas siguientes se
		// encuentran un 429 que no han provocado.
		delete_transient( 'convoca_notify_rt_' . md5( '195.76.9.10' ) );

		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );

		parent::tearDown();
	}

	/**
	 * Notificación firmada y válida.
	 *
	 * @return array<string, string>
	 */
	private function notificacion_valida(): array {
		$params = array(
			'Ds_Order'             => 'PED-68',
			'Ds_Amount'            => '1000',
			'Ds_Response'          => '0000',
			'Ds_AuthorisationCode' => 'AUT-1',
			'Ds_Currency'          => Redsys_Client::CURRENCY_EUR,
			'Ds_MerchantCode'      => Redsys_Client::merchant_code(),
		);

		$mp      = base64_encode( (string) json_encode( $params ) );
		$version = Redsys_Client::signature_version();

		return array(
			'Ds_SignatureVersion'   => $version,
			'Ds_MerchantParameters' => $mp,
			'Ds_Signature'          => 'HMAC_SHA512_V2' === $version
				? Redsys_Client::sign_sha512_v2( $mp, 'PED-68' )
				: Redsys_Client::sign( $mp, 'PED-68' ),
		);
	}

	/**
	 * Llamada al método privado que resuelve la IP.
	 *
	 * @return string
	 */
	private function ip(): string {
		$metodo = new ReflectionMethod( Payment_Handler::class, 'client_ip' );

		return (string) $metodo->invoke( new Payment_Handler() );
	}

	/**
	 * Sin proxy declarado, se usa `REMOTE_ADDR` y `X-Forwarded-For` no se toca.
	 */
	public function test_sin_proxy_declarado_no_se_cree_la_cabecera(): void {
		$_SERVER['REMOTE_ADDR']          = '203.0.113.9';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';

		$this->assertSame( '203.0.113.9', $this->ip(), 'la cabecera sin más la puede falsear cualquiera' );
	}

	/**
	 * Con el proxy declarado, sí: la IP del cliente es la de la cabecera.
	 */
	public function test_con_proxy_declarado_se_lee_la_cabecera(): void {
		$_SERVER['REMOTE_ADDR']          = '127.0.0.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';

		add_filter( 'convoca_gateway_trusted_proxies', static fn( $ips ) => array_merge( $ips, array( '127.0.0.1' ) ) );

		$this->assertSame( '1.2.3.4', $this->ip() );
	}

	/**
	 * Con varios saltos, la del cliente es la última que no es un proxy conocido.
	 */
	public function test_con_varios_saltos_coge_la_del_cliente(): void {
		$_SERVER['REMOTE_ADDR']          = '127.0.0.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 10.0.0.5';

		add_filter(
			'convoca_gateway_trusted_proxies',
			static fn( $ips ) => array_merge( $ips, array( '127.0.0.1', '10.0.0.5' ) )
		);

		$this->assertSame( '1.2.3.4', $this->ip() );
	}

	/**
	 * Lo que de verdad importa: las firmas basura **no** dejan sin servicio a las buenas.
	 */
	public function test_las_firmas_basura_no_frenan_una_notificacion_valida(): void {
		$GLOBALS['__gw_posts'][ 1401 ] = 'pago';
		$GLOBALS['__gw_get_var']       = 1401;
		$GLOBALS['__gw_meta'][ 1401 ]  = array(
			'_convoca_status'       => 'pending',
			'_convoca_origin'       => 'enlace',
			'_convoca_origin_id'    => '0',
			'_convoca_amount_cents' => 1000,
		);

		$handler   = new Payment_Handler();
		$basura    = array( 'Ds_Signature' => 'no-vale' );

		// El atacante agota el contador con firmas inválidas.
		for ( $i = 0; $i < 40; $i++ ) {
			$handler->process_notification( $basura );
		}

		$resultado = $handler->process_notification( $this->notificacion_valida() );

		$this->assertTrue( $resultado, 'una notificación bien firmada no se frena por el abuso de otro' );
		$this->assertSame( 'paid', (string) ( $GLOBALS['__gw_meta'][ 1401 ]['_convoca_status'] ?? '' ) );
	}

	/**
	 * Y las firmas inválidas sí se frenan.
	 */
	public function test_las_firmas_invalidas_se_frenan(): void {
		$handler = new Payment_Handler();

		$ultimo = null;

		for ( $i = 0; $i < 40; $i++ ) {
			$ultimo = $handler->process_notification( array( 'Ds_Signature' => 'no-vale' ) );
		}

		$this->assertInstanceOf( \WP_Error::class, $ultimo );
		$this->assertSame( 'too_many_requests', $ultimo->get_error_code() );
	}
}

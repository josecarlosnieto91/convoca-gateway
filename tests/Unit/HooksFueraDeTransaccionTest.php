<?php
/**
 * Los hooks de negocio se disparan después del COMMIT.
 *
 * Antes iban dentro de la transacción: si un hook lanzaba una excepción se deshacía el cambio de
 * estado —con Redsys ya habiendo cobrado— y el correo que el hook ya había enviado se repetía en cada
 * reintento. En `process_return` la excepción dejaba un fatal en la página OK (gateway#72).
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Core\Logger;
use Convoca\Core\Utils;
use Convoca\Gateway\Payment_Handler;
use Convoca\Gateway\Redsys_Client;
use PHPUnit\Framework\TestCase;

final class HooksFueraDeTransaccionTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_caps']    = array( 'convoca_view_payments' => true );
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_get_var'] = null;
		$GLOBALS['__gw_sql']     = array();
		$GLOBALS['__gw_orden']   = array();

		Logger::$escritos = array();
		Logger::$logs     = array();
		Utils::$lanzados  = array();

		$_GET  = array();
		$_POST = array();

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
		// Se dejan vacíos, no desajustados: otras pruebas de la suite dan por hecho que existen.
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_caps']    = array();
		$GLOBALS['__gw_options'] = array();
		$GLOBALS['__gw_get_var'] = null;
		$GLOBALS['__gw_sql']     = array();
		$GLOBALS['__gw_orden']   = array();

		unset( $GLOBALS['__gw_hook_lanza'] );
		unset( $_SERVER['REMOTE_ADDR'] );

		Logger::$escritos = array();
		Utils::$lanzados  = array();

		$_GET  = array();
		$_POST = array();

		parent::tearDown();
	}

	/**
	 * Pago pendiente en el almacén.
	 *
	 * @param int $id Identificador.
	 * @return int
	 */
	private function pago( int $id ): int {
		$GLOBALS['__gw_posts'][ $id ] = 'pago';
		$GLOBALS['__gw_get_var']      = $id;

		$GLOBALS['__gw_meta'][ $id ] = array(
			'_convoca_status'        => 'pending',
			'_convoca_origin'        => 'enlace',
			'_convoca_origin_id'     => '0',
			'_convoca_amount_cents'  => 3000,
			'_convoca_product_desc'  => 'Cuota anual',
		);

		return $id;
	}

	/**
	 * Notificación firmada y coherente con el pago.
	 *
	 * @param string $order Pedido.
	 * @return array<string, string>
	 */
	private function notificacion( string $order ): array {
		$params = array(
			'Ds_Order'             => $order,
			'Ds_Amount'            => '3000',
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
				? Redsys_Client::sign_sha512_v2( $mp, $order )
				: Redsys_Client::sign( $mp, $order ),
		);
	}

	/**
	 * Estado del pago.
	 *
	 * @param int $id Pago.
	 * @return string
	 */
	private function estado( int $id ): string {
		return (string) ( $GLOBALS['__gw_meta'][ $id ]['_convoca_status'] ?? '' );
	}

	/**
	 * Un hook que revienta no deshace el cobro: el pago queda pagado y el aviso es OK.
	 */
	public function test_un_hook_que_revienta_no_deshace_el_cobro(): void {
		$id = $this->pago( 1101 );

		$GLOBALS['__gw_hook_lanza'] = 'la creación de la cuota ha fallado';

		$resultado = ( new Payment_Handler() )->process_notification( $this->notificacion( 'PED-J72-A' ) );

		$this->assertTrue( $resultado, 'Redsys tiene que recibir OK: el dinero está cobrado' );
		$this->assertSame( 'paid', $this->estado( $id ), 'el COMMIT va antes que el hook' );

		$errores = array_filter(
			Logger::$escritos,
			static function ( $entrada ) {
				return 'error' === ( $entrada[0] ?? '' );
			}
		);

		$this->assertNotEmpty( $errores, 'el fallo del hook tiene que quedar en el log' );
	}

	/**
	 * Y el COMMIT va de verdad antes del hook, no solo «no revienta».
	 */
	public function test_el_commit_va_antes_del_hook(): void {
		$this->pago( 1102 );

		( new Payment_Handler() )->process_notification( $this->notificacion( 'PED-J72-B' ) );

		$orden = $GLOBALS['__gw_orden'];

		$pos_commit = array_search( 'sql:COMMIT', $orden, true );
		$pos_hook   = null;

		foreach ( $orden as $indice => $evento ) {
			if ( 0 === strpos( (string) $evento, 'hook:convoca_gateway_payment_completed' ) ) {
				$pos_hook = $indice;
				break;
			}
		}

		$this->assertNotFalse( $pos_commit, 'la notificación tiene que confirmar la transacción' );
		$this->assertNotNull( $pos_hook, 'el hook de pago completado tiene que salir' );
		$this->assertLessThan( $pos_hook, $pos_commit, 'COMMIT primero, aviso después' );
	}

	/**
	 * Un pago fallido también avisa después de confirmar.
	 */
	public function test_el_pago_fallido_tambien_avisa_despues(): void {
		$id = $this->pago( 1103 );

		$params = array(
			'Ds_Order'             => 'PED-J72-C',
			'Ds_Amount'            => '3000',
			'Ds_Response'          => '0190',
			'Ds_AuthorisationCode' => '',
			'Ds_Currency'          => Redsys_Client::CURRENCY_EUR,
			'Ds_MerchantCode'      => Redsys_Client::merchant_code(),
		);

		$mp      = base64_encode( (string) json_encode( $params ) );
		$version = Redsys_Client::signature_version();

		$notificacion = array(
			'Ds_SignatureVersion'   => $version,
			'Ds_MerchantParameters' => $mp,
			'Ds_Signature'          => 'HMAC_SHA512_V2' === $version
				? Redsys_Client::sign_sha512_v2( $mp, 'PED-J72-C' )
				: Redsys_Client::sign( $mp, 'PED-J72-C' ),
		);

		( new Payment_Handler() )->process_notification( $notificacion );

		$this->assertSame( 'failed', $this->estado( $id ) );

		$orden = implode( ' | ', $GLOBALS['__gw_orden'] );

		$this->assertStringContainsString( 'hook:convoca_gateway_payment_failed', $orden );
		$this->assertLessThan(
			strpos( $orden, 'hook:convoca_gateway_payment_failed' ),
			strpos( $orden, 'sql:COMMIT' ),
			'el aviso de fallo también va después del COMMIT'
		);
	}

	/**
	 * Un hook que revienta no deja la página OK en fatal ni impide devolver OK.
	 */
	public function test_el_retorno_no_revienta_si_falla_un_hook(): void {
		$this->pago( 1104 );

		$params = array(
			'Ds_Order'             => 'PED-J72-D',
			'Ds_Amount'            => '3000',
			'Ds_Response'          => '0000',
			'Ds_AuthorisationCode' => 'AUT-1',
			'Ds_Currency'          => Redsys_Client::CURRENCY_EUR,
			'Ds_MerchantCode'      => Redsys_Client::merchant_code(),
		);

		$mp      = base64_encode( (string) json_encode( $params ) );
		$version = Redsys_Client::signature_version();

		$retorno = array(
			'Ds_SignatureVersion'   => $version,
			'Ds_MerchantParameters' => $mp,
			'Ds_Signature'          => 'HMAC_SHA512_V2' === $version
				? Redsys_Client::sign_sha512_v2( $mp, 'PED-J72-D' )
				: Redsys_Client::sign( $mp, 'PED-J72-D' ),
		);

		$GLOBALS['__gw_hook_lanza'] = 'el correo ha fallado';

		$resultado = ( new Payment_Handler() )->process_return( $retorno );

		$this->assertTrue( $resultado );
	}
}

<?php
/**
 * La notificación y el retorno del mismo cobro validan lo mismo.
 *
 * El retorno no miraba la moneda (gateway#78): la notificación exigía `Ds_Currency` y el retorno no,
 * así que el mismo aviso se aceptaba por una vía y se rechazaba por la otra.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Payment_Handler;
use Convoca\Gateway\Redsys_Client;
use PHPUnit\Framework\TestCase;

final class ValidacionCobroTest extends TestCase {

	/**
	 * Entorno limpio.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_options'] = array(
			'convoca_gateway_settings' => array(
				'merchant_code' => '999008881',
				'terminal'      => '001',
				'secret_key'    => 'clave-de-prueba-suficientemente-larga',
				'environment'   => 'test',
			),
		);
		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_get_var'] = null;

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
		$GLOBALS['__gw_get_var'] = null;

		parent::tearDown();
	}

	/**
	 * Pago pendiente de 10 €.
	 *
	 * @param int $id Identificador.
	 * @return int
	 */
	private function pago( int $id ): int {
		$GLOBALS['__gw_posts'][ $id ] = 'pago';
		$GLOBALS['__gw_get_var']      = $id;

		$GLOBALS['__gw_meta'][ $id ] = array(
			'_convoca_status'       => 'pending',
			'_convoca_origin'       => 'enlace',
			'_convoca_origin_id'    => '0',
			'_convoca_amount_cents' => 1000,
		);

		return $id;
	}

	/**
	 * Retorno firmado con los parámetros dados.
	 *
	 * @param array<string, string> $extra Parámetros adicionales o sustitutos.
	 * @return array<string, string>
	 */
	private function retorno( array $extra ): array {
		$params = array_merge(
			array(
				'Ds_Order'             => 'PED-78',
				'Ds_Amount'            => '1000',
				'Ds_Response'          => '0000',
				'Ds_AuthorisationCode' => 'AUT-1',
				'Ds_Currency'          => Redsys_Client::CURRENCY_EUR,
				'Ds_MerchantCode'      => Redsys_Client::merchant_code(),
			),
			$extra
		);

		$mp      = base64_encode( (string) json_encode( $params ) );
		$version = Redsys_Client::signature_version();

		return array(
			'Ds_SignatureVersion'   => $version,
			'Ds_MerchantParameters' => $mp,
			'Ds_Signature'          => 'HMAC_SHA512_V2' === $version
				? Redsys_Client::sign_sha512_v2( $mp, (string) $params['Ds_Order'] )
				: Redsys_Client::sign( $mp, (string) $params['Ds_Order'] ),
		);
	}

	/**
	 * Un retorno correcto se procesa.
	 */
	public function test_un_retorno_correcto_pasa(): void {
		$id = $this->pago( 1601 );

		$resultado = ( new Payment_Handler() )->process_return( $this->retorno( array() ) );

		$this->assertTrue( $resultado );
		$this->assertSame( 'paid', (string) ( $GLOBALS['__gw_meta'][ $id ]['_convoca_status'] ?? '' ) );
	}

	/**
	 * Un retorno en otra moneda se rechaza: antes se aceptaba.
	 */
	public function test_un_retorno_en_otra_moneda_se_rechaza(): void {
		$id = $this->pago( 1602 );

		$resultado = ( new Payment_Handler() )->process_return( $this->retorno( array( 'Ds_Currency' => '840' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'currency_mismatch', $resultado->get_error_code() );
		$this->assertSame( 'pending', (string) ( $GLOBALS['__gw_meta'][ $id ]['_convoca_status'] ?? '' ) );
	}

	/**
	 * Un retorno con otro comercio se rechaza.
	 */
	public function test_un_retorno_con_otro_comercio_se_rechaza(): void {
		$this->pago( 1603 );

		$resultado = ( new Payment_Handler() )->process_return( $this->retorno( array( 'Ds_MerchantCode' => '123456789' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'merchant_mismatch', $resultado->get_error_code() );
	}

	/**
	 * Un retorno con otro terminal se rechaza.
	 */
	public function test_un_retorno_con_otro_terminal_se_rechaza(): void {
		$this->pago( 1604 );

		$resultado = ( new Payment_Handler() )->process_return(
			$this->retorno(
				array(
					'Ds_Terminal' => '002',
					'Ds_Currency' => Redsys_Client::CURRENCY_EUR,
				)
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'terminal_mismatch', $resultado->get_error_code() );
	}

	/**
	 * Con el terminal correcto, pasa.
	 */
	public function test_el_terminal_correcto_no_estorba(): void {
		$this->pago( 1605 );

		$resultado = ( new Payment_Handler() )->process_return( $this->retorno( array( 'Ds_Terminal' => '001' ) ) );

		$this->assertTrue( $resultado );
	}

	/**
	 * Un importe distinto se rechaza en el retorno igual que en la notificación.
	 */
	public function test_un_importe_distinto_se_rechaza(): void {
		$this->pago( 1606 );

		$resultado = ( new Payment_Handler() )->process_return( $this->retorno( array( 'Ds_Amount' => '2000' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $resultado );
		$this->assertSame( 'amount_mismatch', $resultado->get_error_code() );
	}
}

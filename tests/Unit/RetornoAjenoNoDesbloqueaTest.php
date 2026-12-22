<?php
/**
 * La página OK solo se desbloquea con la clave del pago o con un retorno que sea SUYO.
 *
 * Un retorno firmado de otro pago (por ejemplo un donativo propio de 0,50 €) no puede
 * autorizar la página de un pago ajeno ni pintar el enlace firmado con su token.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Payment_Handler;
use Convoca\Gateway\Redsys_Client;
use PHPUnit\Framework\TestCase;

final class RetornoAjenoNoDesbloqueaTest extends TestCase {

	private const MERCHANT_CODE = '999999999';

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['__gw_meta']    = array();
		$GLOBALS['__gw_posts']   = array();
		$GLOBALS['__gw_get_var'] = null;
		$GLOBALS['__gw_sql']     = array();
		$GLOBALS['__gw_options'] = array(
			'convoca_gateway_settings' => array(
				'merchant_code' => self::MERCHANT_CODE,
				'secret_key'    => 'clave-de-prueba-para-retorno',
				'environment'   => 'test',
			),
		);
		$_GET                    = array();
		$_POST                   = array();

		$redsys = new \ReflectionClass( Redsys_Client::class );
		$redsys->setStaticPropertyValue( 'settings', null );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__gw_meta'], $GLOBALS['__gw_posts'], $GLOBALS['__gw_get_var'], $GLOBALS['__gw_sql'], $GLOBALS['__gw_options'] );
		$_GET  = array();
		$_POST = array();

		$redsys = new \ReflectionClass( Redsys_Client::class );
		$redsys->setStaticPropertyValue( 'settings', null );

		parent::tearDown();
	}

	/**
	 * Pago de prueba.
	 *
	 * @param int                  $id   Identificador.
	 * @param array<string, mixed> $meta Metadatos sin prefijo.
	 * @return void
	 */
	private function pago( int $id, array $meta ): void {
		$GLOBALS['__gw_posts'][ $id ] = 'pago';
		foreach ( $meta as $clave => $valor ) {
			$GLOBALS['__gw_meta'][ $id ][ '_convoca_' . $clave ] = $valor;
		}
	}

	/**
	 * Retorno firmado como lo manda Redsys.
	 *
	 * @param array<string, string> $campos Campos del comerciante.
	 * @return array<string, string>
	 */
	private function retorno( array $campos ): array {
		$mp_b64 = rtrim( strtr( base64_encode( (string) json_encode( $campos ) ), '+/', '-_' ), '=' );

		return array(
			'Ds_SignatureVersion'   => Redsys_Client::signature_version(),
			'Ds_MerchantParameters' => $mp_b64,
			'Ds_Signature'          => Redsys_Client::sign( $mp_b64, (string) $campos['Ds_Order'] ),
		);
	}

	/**
	 * El ataque: retorno firmado de un pago propio contra la URL de un pago ajeno pendiente.
	 */
	public function test_un_retorno_de_otro_pago_no_desbloquea_el_token_ajeno(): void {
		$this->pago(
			800,
			array(
				'order_id'     => 'PED-VICTIMA',
				'status'       => 'pending',
				'amount_cents' => 2500,
				'product_desc' => 'Cuota ajena',
				'link_key'     => 'token-victima',
				'origin'       => 'enlace',
			)
		);
		$this->pago(
			801,
			array(
				'order_id'     => 'PED-ATACANTE',
				'status'       => 'pending',
				'amount_cents' => 50,
				'link_key'     => 'token-atacante',
				'origin'       => 'enlace',
			)
		);
		$GLOBALS['__gw_get_var'] = 801;

		$retorno = $this->retorno(
			array(
				'Ds_Order'        => 'PED-ATACANTE',
				'Ds_Amount'       => '50',
				'Ds_Response'     => '0000',
				'Ds_Currency'     => Redsys_Client::CURRENCY_EUR,
				'Ds_MerchantCode' => self::MERCHANT_CODE,
			)
		);

		$_GET = array_merge(
			array( 'convoca_gateway_pago' => '800' ),
			$retorno
		);

		$html = ( new Payment_Handler() )->render_ok_page( array() );

		$this->assertStringNotContainsString( 'token-victima', $html, 'El token del pago ajeno no puede salir en la URL.' );
		$this->assertStringNotContainsString( 'convoca_gateway_key', $html, 'No se firma un enlace del pago ajeno.' );
		$this->assertStringNotContainsString( 'Intentar completar el pago', $html, 'No se ofrece reintentar el pago ajeno.' );
		$this->assertStringNotContainsString( 'Cuota ajena', $html );
	}

	/**
	 * Un retorno del propio pago sí confirma y muestra el resultado.
	 */
	public function test_un_retorno_del_propio_pago_si_confirma(): void {
		$this->pago(
			802,
			array(
				'order_id'     => 'PED-PROPIO',
				'status'       => 'pending',
				'amount_cents' => 2500,
				'product_desc' => 'Cuota propia',
				'link_key'     => 'token-propio',
				'origin'       => 'enlace',
			)
		);
		$GLOBALS['__gw_get_var'] = 802;

		$retorno = $this->retorno(
			array(
				'Ds_Order'        => 'PED-PROPIO',
				'Ds_Amount'       => '2500',
				'Ds_Response'     => '0000',
				'Ds_Currency'     => Redsys_Client::CURRENCY_EUR,
				'Ds_MerchantCode' => self::MERCHANT_CODE,
			)
		);

		$_GET = array_merge(
			array( 'convoca_gateway_pago' => '802' ),
			$retorno
		);

		$html = ( new Payment_Handler() )->render_ok_page( array() );

		$this->assertStringContainsString( 'Pago completado', $html );
		$this->assertStringContainsString( 'Cuota propia', $html );
	}

	/**
	 * Si el retorno propio fue denegado, sin clave válida en la URL no se pinta el enlace con token.
	 */
	public function test_un_retorno_denegado_sin_clave_no_pinta_el_enlace_firmado(): void {
		$this->pago(
			803,
			array(
				'order_id'     => 'PED-DENEGADO',
				'status'       => 'pending',
				'amount_cents' => 2500,
				'product_desc' => 'Cuota',
				'link_key'     => 'token-denegado',
				'origin'       => 'enlace',
			)
		);
		$GLOBALS['__gw_get_var'] = 803;

		$retorno = $this->retorno(
			array(
				'Ds_Order'        => 'PED-DENEGADO',
				'Ds_Amount'       => '2500',
				'Ds_Response'     => '0190',
				'Ds_Currency'     => Redsys_Client::CURRENCY_EUR,
				'Ds_MerchantCode' => self::MERCHANT_CODE,
			)
		);

		$_GET = array_merge(
			array( 'convoca_gateway_pago' => '803' ),
			$retorno
		);

		$html = ( new Payment_Handler() )->render_ok_page( array() );

		$this->assertStringNotContainsString( 'token-denegado', $html, 'Sin la clave del enlace no se entrega el enlace firmado.' );
		$this->assertStringNotContainsString( 'convoca_gateway_key', $html );
	}
}

<?php
/**
 * Ida y vuelta de la firma de Redsys con la misma versión.
 *
 * El formulario se firmaba siempre en V1 y enviaba la constante V1, mientras la verificación exigía
 * la versión **configurada**. Con `HMAC_SHA512_V2` puesto, Redsys devolvía la notificación firmada en
 * V2 y el plugin la rechazaba: no se confirmaba ningún pago (gateway#75).
 *
 * Además `HMAC_SHA256_V2` no existe en Redsys: las únicas son `HMAC_SHA256_V1` y `HMAC_SHA512_V2`.
 *
 * @package Convoca\Gateway\Tests
 */

namespace Convoca\Gateway\Tests;

use Convoca\Gateway\Redsys_Client;
use PHPUnit\Framework\TestCase;

final class FirmaVersionTest extends TestCase {

	/**
	 * Configura el comercio con la versión pedida.
	 *
	 * @param string $version Versión.
	 * @return void
	 */
	private function configurar( string $version ): void {
		$GLOBALS['__gw_options'] = array(
			'convoca_gateway_settings' => array(
				'signature_version' => $version,
				'merchant_code'     => '999008881',
				'secret_key'        => base64_encode( str_repeat( 'clave-de-prueba-', 3 ) ),
				'environment'       => 'test',
			),
		);

		// `settings()` cachea la configuración en un estático: sin esto, el primer caso fijaría la
		// versión para todos los demás.
		$cache = new \ReflectionProperty( Redsys_Client::class, 'settings' );
		$cache->setValue( null, null );
	}

	/**
	 * Solo existen dos versiones; lo demás cae a V1.
	 */
	public function test_solo_hay_dos_versiones(): void {
		$this->configurar( 'HMAC_SHA512_V2' );
		$this->assertSame( 'HMAC_SHA512_V2', Redsys_Client::signature_version() );

		$this->configurar( 'HMAC_SHA256_V1' );
		$this->assertSame( 'HMAC_SHA256_V1', Redsys_Client::signature_version() );

		// La inventada cae a V1, que es lo que Redsys entiende.
		$this->configurar( 'HMAC_SHA256_V2' );
		$this->assertSame( 'HMAC_SHA256_V1', Redsys_Client::signature_version() );
	}

	/**
	 * El formulario envía la versión configurada, no una constante.
	 */
	public function test_el_formulario_envia_la_version_configurada(): void {
		$this->configurar( 'HMAC_SHA512_V2' );

		$html = Redsys_Client::build_form(
			array(
				'order_id'   => '0001',
				'amount_cents' => 1500,
				'url_ok'     => 'https://ejemplo.test/ok',
				'url_ko'     => 'https://ejemplo.test/ko',
			)
		);

		$this->assertStringContainsString( 'name="Ds_SignatureVersion" value="HMAC_SHA512_V2"', $html );
	}

	/**
	 * Y una notificación firmada en V2 se valida.
	 *
	 * Es la ida y vuelta: si el plugin firmara en una versión y validara en otra, Redsys cobraría y
	 * el plugin rechazaría el aviso. La notificación se construye como la manda Redsys —con
	 * `Ds_Order`—, no como los parámetros del formulario, que usan `DS_MERCHANT_ORDER`.
	 */
	public function test_una_notificacion_en_v2_se_valida(): void {
		$this->configurar( 'HMAC_SHA512_V2' );

		$params = array(
			'Ds_Order'    => '0002',
			'Ds_Amount'   => '2500',
			'Ds_Response' => '0000',
		);

		$mp = base64_encode( (string) json_encode( $params ) );

		$notificacion = array(
			'Ds_SignatureVersion'   => 'HMAC_SHA512_V2',
			'Ds_MerchantParameters' => $mp,
			'Ds_Signature'          => Redsys_Client::sign_sha512_v2( $mp, '0002' ),
		);

		$this->assertIsArray( Redsys_Client::verify_notification( $notificacion ), 'la notificación en V2 tiene que validarse' );
	}

	/**
	 * Y una notificación en V1 se valida igual, para que el cambio no rompa a quien ya cobra.
	 */
	public function test_una_notificacion_en_v1_sigue_validandose(): void {
		$this->configurar( 'HMAC_SHA256_V1' );

		$params = array(
			'Ds_Order'    => '0003',
			'Ds_Amount'   => '1000',
			'Ds_Response' => '0000',
		);

		$mp = base64_encode( (string) json_encode( $params ) );

		$notificacion = array(
			'Ds_SignatureVersion'   => 'HMAC_SHA256_V1',
			'Ds_MerchantParameters' => $mp,
			'Ds_Signature'          => Redsys_Client::sign( $mp, '0003' ),
		);

		$this->assertIsArray( Redsys_Client::verify_notification( $notificacion ) );
	}

	/**
	 * Una respuesta REST que diga `HMAC_SHA256_V2` se rechaza de forma explícita (#104).
	 *
	 * Esa versión no existe en Redsys y antes se verificaba con la derivación SHA-512 de V2: una
	 * firma SHA-256 legítima habría fallado siempre con `invalid_signature`. Se rechaza con un
	 * motivo claro en el registro en vez de aparentar soporte.
	 */
	public function test_rest_rechaza_la_version_sha256_v2_sin_soporte(): void {
		$this->configurar( 'HMAC_SHA512_V2' );
		\Convoca\Core\Logger::$escritos = array();

		$payload = array(
			'Ds_Order'    => '0004',
			'Ds_Amount'   => '2500',
			'Ds_Response' => '0000',
		);
		$mp      = Redsys_Client::base64url_encode( (string) json_encode( $payload ) );

		// Firma conceptualmente SHA-256 V2: derivación AES-128-CBC + HMAC-SHA256.
		$derived   = openssl_encrypt( '0004', 'aes-128-cbc', substr( (string) Redsys_Client::secret_key(), 0, 16 ), OPENSSL_RAW_DATA, str_repeat( "\0", 16 ) );
		$firma_v2  = Redsys_Client::base64url_encode( hash_hmac( 'sha256', $mp, base64_encode( (string) $derived ), true ) );

		$resultado = Redsys_Client::verify_rest_response(
			array(
				'Ds_SignatureVersion'   => 'HMAC_SHA256_V2',
				'Ds_MerchantParameters' => $mp,
				'Ds_Signature'          => $firma_v2,
			)
		);

		$this->assertFalse( $resultado, 'HMAC_SHA256_V2 no es una versión de Redsys y no se acepta' );
		$mensajes = array_column( \Convoca\Core\Logger::$escritos, 1 );
		$this->assertNotEmpty(
			array_filter( $mensajes, static fn( $m ) => false !== strpos( (string) $m, 'no soportada' ) ),
			'el rechazo deja motivo en el registro'
		);
	}
}

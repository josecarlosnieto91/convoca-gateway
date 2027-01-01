<?php

/**
 * Convoca Gateway
 *
 * @package    Convoca\Gateway
 * @subpackage Includes
 *
 * @copyright  Copyright (C) 2026 Jose Carlos Nieto Ramos
 * @license    GPL-2.0-or-later
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 */

/**
 * Admin settings page for Redsys gateway credentials.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin_Settings extends \Convoca\Core\Admin\Pantalla_Admin {


	/** Option key. */
	private const OPTION = 'convoca_gateway_settings';

	/**
	 * Ganchos de la pantalla, en una lista en vez del constructor copiado.
	 *
	 * Los ganchos, el orden y las prioridades son los de antes; lo que cambia es dónde está escrito el
	 * constructor, que era el mismo (copiado) en las seis pantallas del ecosistema.
	 *
	 * @return array<string, string> Gancho => método de esta clase.
	 */
	protected function ganchos(): array {
		return array(
			'admin_menu'                             => 'add_menu',
			'admin_init'                             => 'register_settings',
			'wp_ajax_convoca_diagnostic_run'         => 'ajax_diagnostic_run',
			'wp_ajax_convoca_gateway_diagnostic_fix' => 'ajax_diagnostic_fix',
			'wp_ajax_convoca_gateway_preview_email'  => 'ajax_preview_email',
			'admin_notices'                          => 'secret_key_warning',
		);
	}

	/**
	 * Show admin notice if secret key decryption failed.
	 */
	public function secret_key_warning(): void {
		if ( ! get_option( 'convoca_gateway_secret_needs_reentry' ) ) {
			return;
		}
		?>
		<div class="convoca-alert convoca-alert--danger" style="display:block;margin-bottom:20px;">
			<p>
				<strong>Convoca Gateway:</strong> La clave secreta de Redsys no se pudo descifrar correctamente.
				Esto puede deberse a un cambio en las claves de seguridad de WordPress.
				Por favor, <a href="<?php echo esc_url( admin_url( 'admin.php?page=conv-gateway-settings' ) ); ?>">vuelve a introducir la clave secreta</a>.
			</p>
		</div>
		<?php
	}

	public function add_menu(): void {
		$this->registrar_subpagina(
			'conv-gateway-payments',
			__( 'Ajustes del TPV', 'convoca-gateway' ),
			__( 'Ajustes del TPV', 'convoca-gateway' ),
			'manage_options',
			'conv-gateway-settings',
			array( $this, 'render_page' )
		);

		// Add hidden detail page for tab selection (it's called from Admin_Payments).
		$this->registrar_subpagina(
			null, // Hidden.
			__( 'Detalle de Pago', 'convoca-gateway' ),
			__( 'Detalle', 'convoca-gateway' ),
			'convoca_view_payments',
			'conv-gateway-payments-detail',
			array( new Admin_Payments(), 'render_page' )
		);
	}

	/**
	 * Quita del ajuste guardado las claves de recurrencia retiradas (#26).
	 *
	 * @param array<string, mixed> $settings Ajustes.
	 * @return array<string, mixed>
	 */
	public static function strip_recurring_settings( array $settings ): array {
		foreach ( array( 'recurring_enabled', 'recurring_period', 'recurring_max_charges', 'recurring_grace_period' ) as $clave ) {
			unset( $settings[ $clave ] );
		}
		return $settings;
	}

	/**
	 * Limpia una vez los ajustes de recurrencia que quedaron guardados sin consumidor (#26).
	 */
	private function limpiar_recurrencia_guardada(): void {
		$settings = get_option( 'convoca_gateway_settings', array() );
		if ( ! is_array( $settings ) ) {
			return;
		}
		$limpio = self::strip_recurring_settings( $settings );
		if ( $limpio !== $settings ) {
			update_option( 'convoca_gateway_settings', $limpio );
		}
	}

	public function register_settings(): void {
		$this->limpiar_recurrencia_guardada();
		register_setting(
			'convoca_gateway_settings_group',
			self::OPTION,
			array(
				'sanitize_callback' => array( $this, 'sanitize' ),
			)
		);

		add_settings_section(
			'convoca_gateway_redsys',
			__( 'Configuración Redsys', 'convoca-gateway' ),
			fn() => print '<p>' . esc_html__( 'Introduce los datos proporcionados por tu banco para el TPV Virtual.', 'convoca-gateway' ) . '</p>',
			'conv-gateway-settings'
		);

		$fields = array(
			'merchant_code'  => array(
				'label' => 'FUC (Código comercio)',
				'type'  => 'text',
				'desc'  => __( 'En Producción, el FUC y la clave que te dio tu banco. En Prueba, un comercio habilitado en el sandbox: el público es 999008881 con terminal 1 y su clave de pruebas. Un FUC de producción en modo Prueba acaba en «Pantalla de excepción».', 'convoca-gateway' ),
			),
			'terminal'       => array(
				'label' => 'Terminal',
				'type'  => 'text',
				'desc'  => __( 'Normalmente 001; el comercio público de pruebas usa 1.', 'convoca-gateway' ),
			),
			'default_method' => array(
				'label'   => __( 'Método de pago por defecto', 'convoca-gateway' ),
				'type'    => 'select',
				'options' => array(
					'any'           => __( 'Cualquiera (el usuario elige)', 'convoca-gateway' ),
					'tarjeta'       => __( 'Tarjeta', 'convoca-gateway' ),
					'bizum'         => __( 'Bizum', 'convoca-gateway' ),
					'transferencia' => __( 'Transferencia', 'convoca-gateway' ),
				),
				'desc'    => __( 'Método preseleccionado cuando el pago no especifica uno (inscripciones, altas, enlaces «Cualquiera»). El pagador siempre puede cambiarlo en la página de pago.', 'convoca-gateway' ),
			),
			'secret_key'     => array(
				'label' => 'Clave secreta (SHA-256)',
				'type'  => 'password',
				'desc'  => 'La clave de firma proporcionada por el banco',
			),
			'environment'    => array(
				'label'   => 'Entorno',
				'type'    => 'select',
				'options' => array(
					'test'       => 'Test (sandbox)',
					'production' => 'Producción',
				),
				'desc'    => '⚠️ Usa "Test" durante el desarrollo',
			),
		);

		foreach ( $fields as $key => $field ) {
			add_settings_field(
				'convoca_gateway_' . $key,
				$field['label'],
				fn() => $this->render_form_field( $key, $field ),
				'conv-gateway-settings',
				'convoca_gateway_redsys'
			);
		}

		// Transfer section.
		add_settings_section(
			'convoca_gateway_transfer',
			__( 'Configuración Transferencia Bancaria', 'convoca-gateway' ),
			fn() => print '<p>' . esc_html__( 'Datos para mostrar a los usuarios que elijan pagar por transferencia.', 'convoca-gateway' ) . '</p>',
			'conv-gateway-settings'
		);

		$transfer_fields = array(
			'iban'         => array(
				'label' => 'IBAN',
				'type'  => 'text',
				'desc'  => 'ESxx xxxx xxxx xxxx xxxx xxxx',
			),
			'beneficiary'  => array(
				'label' => 'Titular / Beneficiario',
				'type'  => 'text',
				'desc'  => 'Nombre de la asociación',
			),
			'instructions' => array(
				'label' => 'Instrucciones adicionales',
				'type'  => 'textarea',
				'desc'  => 'Ej: "Indica tu nombre y DNI en el concepto"',
			),
		);

		foreach ( $transfer_fields as $key => $field ) {
			add_settings_field(
				'convoca_gateway_' . $key,
				$field['label'],
				fn() => $this->render_form_field( $key, $field ),
				'conv-gateway-settings',
				'convoca_gateway_transfer'
			);
		}

		// Emails section (Standard).
		add_settings_section(
			'convoca_gateway_emails',
			__( 'Notificaciones por Email', 'convoca-gateway' ),
			fn() => print '<p>' . esc_html__( 'Configura los correos automáticos tras un pago con éxito.', 'convoca-gateway' ) . '</p>',
			'conv-gateway-settings'
		);

		$email_fields = array(
			'email_confirmation' => array(
				'label' => __( 'Habilitar confirmación de pago', 'convoca-gateway' ),
				'type'  => 'checkbox',
				'desc'  => __( 'Envía un email al usuario cuando el pago se completa.', 'convoca-gateway' ),
			),
			'email_sender_name'  => array(
				'label' => __( 'Nombre del remitente', 'convoca-gateway' ),
				'type'  => 'text',
				'desc'  => 'Ej: ' . get_bloginfo( 'name' ),
			),
		);

		// Recibo automático de cuotas e inscripciones (PRO, activado por defecto).
		if ( \Convoca\Core\License_Manager::has_pro( 'gateway' ) ) {
			$email_fields['auto_receipt_fees'] = array(
				'label' => __( 'Recibo automático de cuotas e inscripciones', 'convoca-gateway' ),
				'type'  => 'checkbox',
				'desc'  => __( 'Al cobrarse una cuota o una inscripción se envía el recibo a quien paga, al correo que dejó al apuntarse. Activado por defecto.', 'convoca-gateway' ),
			);
		} else {
			add_settings_field(
				'convoca_gateway_auto_receipt_fees_locked',
				__( 'Recibo automático de cuotas e inscripciones', 'convoca-gateway' ),
				function () {
					print '<div class="convoca-alert convoca-alert--info" style="display:block;margin:0;padding:12px 16px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;"><p style="margin:0;">🔒 <strong>' . esc_html__( 'Recibo automático de cuotas e inscripciones', 'convoca-gateway' ) . '</strong> ' . esc_html__( 'es una funcionalidad PRO.', 'convoca-gateway' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=convoca-license' ) ) . '" style="font-weight:600;">' . esc_html__( 'Activa tu licencia', 'convoca-gateway' ) . '</a> ' . esc_html__( 'para enviar el recibo de cada cuota y cada inscripción.', 'convoca-gateway' ) . '</p></div>';
				},
				'conv-gateway-settings',
				'convoca_gateway_emails'
			);
		}

		foreach ( $email_fields as $key => $field ) {
			add_settings_field(
				'convoca_gateway_' . $key,
				$field['label'],
				fn() => $this->render_form_field( $key, $field ),
				'conv-gateway-settings',
				'convoca_gateway_emails'
			);
		}

		// Email Templates section (Tab: Correos).
		$email_templates = array(
			'email_success_subject' => array(
				'label' => __( 'Asunto (Éxito)', 'convoca-gateway' ),
				'type'  => 'text',
				'desc'  => __( 'Asunto del correo tras un pago exitoso.', 'convoca-gateway' ),
			),
			'email_success_body'    => array(
				'label' => __( 'Cuerpo (Éxito)', 'convoca-gateway' ),
				'type'  => 'textarea',
				'desc'  => __( 'Contenido del correo tras un pago exitoso. Se envía como HTML: puedes usar <p>, <a>, <strong>, etc. Si lo dejas vacío se usará la plantilla por defecto.', 'convoca-gateway' ),
			),
			'email_failed_subject'  => array(
				'label' => __( 'Asunto (Fallo)', 'convoca-gateway' ),
				'type'  => 'text',
				'desc'  => __( 'Asunto del correo tras un pago fallido.', 'convoca-gateway' ),
			),
			'email_failed_body'     => array(
				'label' => __( 'Cuerpo (Fallo)', 'convoca-gateway' ),
				'type'  => 'textarea',
				'desc'  => __( 'Contenido del correo tras un pago fallido. Se envía como HTML: puedes usar <p>, <a>, <strong>, etc. Si lo dejas vacío se usará la plantilla por defecto.', 'convoca-gateway' ),
			),
		);

		add_settings_section(
			'convoca_gateway_email_templates',
			__( 'Personalización de Plantillas', 'convoca-gateway' ),
			static function () {
				print '<p>' . esc_html__( 'Usa variables: {importe} (12,50 €), {metodo} (Tarjeta), {fecha} (01/01/2027 10:00), {producto} (Taller de prueba), {enlace_inscripcion} (https://…/inscripcion/123), {enlace_pago} (https://…/pago), {recibo_url} (https://…/recibo/123) y {motivo} (Tu banco rechazó la operación). La previsualización las sustituye por valores de ejemplo.', 'convoca-gateway' ) . '</p>';
			},
			'conv-gateway-settings-emails'
		);

		foreach ( $email_templates as $key => $field ) {
			add_settings_field(
				'convoca_gateway_' . $key,
				$field['label'],
				fn() => $this->render_form_field( $key, $field ),
				'conv-gateway-settings-emails',
				'convoca_gateway_email_templates'
			);
		}

		// Pages section.
		add_settings_section(
			'convoca_gateway_pages',
			__( 'Páginas de pago', 'convoca-gateway' ),
			fn() => print '<p>' . esc_html__( 'Crea páginas con los shortcodes indicados y selecciónalas aquí.', 'convoca-gateway' ) . '</p>',
			'conv-gateway-settings'
		);

		// Links section (D21).
		add_settings_section(
			'convoca_gateway_links',
			__( 'Enlaces de pago', 'convoca-gateway' ),
			fn() => print '<p>' . esc_html__( 'Caducidad por defecto de los enlaces de pago y aviso previo.', 'convoca-gateway' ) . '</p>',
			'conv-gateway-settings'
		);

		$link_fields = array(
			'link_expiry_days'         => array(
				'label' => __( 'Caducidad por defecto (días)', 'convoca-gateway' ),
				'type'  => 'number',
				'desc'  => __( 'Días de validez de un enlace de pago si no se indica otra fecha. Por defecto 7.', 'convoca-gateway' ),
			),
			'link_expiry_notice_hours' => array(
				'label' => __( 'Aviso previo (horas)', 'convoca-gateway' ),
				'type'  => 'number',
				'desc'  => __( 'Horas antes de caducar en las que se envía el email de aviso. Por defecto 24.', 'convoca-gateway' ),
			),
		);

		foreach ( $link_fields as $key => $field ) {
			add_settings_field(
				'convoca_gateway_' . $key,
				$field['label'],
				fn() => $this->render_form_field( $key, $field ),
				'conv-gateway-settings',
				'convoca_gateway_links'
			);
		}

		// Privacidad del formulario de pago (deber de información, art. 13 RGPD).
		add_settings_section(
			'convoca_gateway_privacidad',
			__( 'Privacidad del formulario de pago', 'convoca-gateway' ),
			fn() => print '<p>' . esc_html__( 'Texto informativo que aparece en el formulario de pago, antes del botón. No es una casilla de consentimiento: el pago se apoya en la ejecución de un contrato, así que la ley exige informar, no pedir permiso. El responsable del tratamiento es de cada entidad: revísalo.', 'convoca-gateway' ) . '</p>',
			'conv-gateway-settings'
		);

		$privacidad_fields = array(
			'privacidad_texto' => array(
				'label' => __( 'Texto informativo', 'convoca-gateway' ),
				'type'  => 'textarea',
				'desc'  => __( 'Responsable, finalidad, base jurídica, destinatarios y derechos. Si lo dejas vacío se usa un texto por defecto con el nombre del sitio, y el diagnóstico lo avisa.', 'convoca-gateway' ),
			),
			'privacidad_url'   => array(
				'label' => __( 'Enlace a la política de privacidad', 'convoca-gateway' ),
				'type'  => 'text',
				'desc'  => __( 'Si lo dejas vacío se usa la página de privacidad de WordPress (Ajustes → Privacidad).', 'convoca-gateway' ),
			),
		);

		foreach ( $privacidad_fields as $key => $field ) {
			add_settings_field(
				'convoca_gateway_' . $key,
				$field['label'],
				fn() => $this->render_form_field( $key, $field ),
				'conv-gateway-settings',
				'convoca_gateway_privacidad'
			);
		}

		// Receipts section (D23/D24).
		add_settings_section(
			'convoca_gateway_receipts',
			__( 'Recibos y justificantes', 'convoca-gateway' ),
			fn() => print '<p>' . esc_html__( 'Datos de la asociación mostrados en los recibos y justificantes de donación.', 'convoca-gateway' ) . '</p>',
			'conv-gateway-settings'
		);

		$receipt_fields = array(
			'org_name'    => array(
				'label' => __( 'Nombre de la entidad', 'convoca-gateway' ),
				'type'  => 'text',
				'desc'  => __( 'Por defecto se usa el nombre del sitio.', 'convoca-gateway' ),
			),
			'org_cif'     => array(
				'label' => __( 'CIF / NIF', 'convoca-gateway' ),
				'type'  => 'text',
				'desc'  => __( 'Ej: G-12345678', 'convoca-gateway' ),
			),
			'org_address' => array(
				'label' => __( 'Domicilio fiscal', 'convoca-gateway' ),
				'type'  => 'text',
				'desc'  => __( 'Dirección social de la asociación.', 'convoca-gateway' ),
			),
		);

		foreach ( $receipt_fields as $key => $field ) {
			add_settings_field(
				'convoca_gateway_' . $key,
				$field['label'],
				fn() => $this->render_form_field( $key, $field ),
				'conv-gateway-settings',
				'convoca_gateway_receipts'
			);
		}

		$page_fields = array(
			'payment_page_id' => __( 'Página de pago ([convoca_pago])', 'convoca-gateway' ),
			'ok_page_id'      => __( 'Página de éxito ([convoca_pago_ok])', 'convoca-gateway' ),
			'ko_page_id'      => __( 'Página de error ([convoca_pago_ko])', 'convoca-gateway' ),
		);

		foreach ( $page_fields as $key => $label ) {
			add_settings_field(
				'convoca_gateway_' . $key,
				$label,
				fn() => $this->render_page_dropdown( $key, $label ),
				'conv-gateway-settings',
				'convoca_gateway_pages'
			);
		}
	}

	/**
	 * Campos que se fijan en una instalación concreta (una demo, por ejemplo).
	 *
	 * @return array<int, string>
	 */
	public static function locked_fields(): array {
		return array( 'merchant_code', 'terminal', 'secret_key', 'bizum_merchant_code', 'environment' );
	}

	/**
	 * ¿Están fijados los datos del TPV en esta instalación?
	 *
	 * El filtro lo activa el sitio. Una demo lo enciende para que nadie cambie las claves ni el
	 * entorno desde el panel: si alguien pone `production` en una demo con comercio de pruebas,
	 * el visitante acaba en un cobro real que no existe.
	 */
	public static function settings_locked(): bool {
		return (bool) apply_filters( 'convoca_gateway_settings_locked', false );
	}

	/**
	 * Render a standard form field.
	 *
	 * @param array<string, mixed> $field
	 */
	private function render_form_field( string $key, array $field ): void {
		// Check if constant is defined in wp-config.php.
		$is_constant = false;
		if ( $key === 'secret_key' && defined( 'CONVOCA_GATEWAY_SECRET_KEY' ) ) {
			$is_constant = true;
		}
		if ( $key === 'merchant_code' && defined( 'CONVOCA_GATEWAY_MERCHANT_CODE' ) ) {
			$is_constant = true;
		}

		if ( self::settings_locked() && in_array( $key, self::locked_fields(), true ) ) {
			printf(
				'<input type="text" id="%1$s" aria-label="%2$s" value="%3$s" class="regular-text" disabled>
                 <p class="description"><em>%4$s</em></p>',
				esc_attr( 'convoca_gateway_' . $key ),
				esc_attr( (string) ( $field['label'] ?? $key ) ),
				esc_attr__( 'Fijado en esta instalación', 'convoca-gateway' ),
				esc_html__( 'En esta instalación los datos del TPV no se pueden cambiar.', 'convoca-gateway' )
			);
			return;
		}

		if ( $is_constant ) {
			printf(
				'<input type="text" id="%1$s" aria-label="%2$s" value="********" class="regular-text" disabled>
                 <p class="description"><em>%3$s</em></p>',
				esc_attr( 'convoca_gateway_' . $key ),
				esc_attr( (string) ( $field['label'] ?? $key ) ),
				esc_html__( 'Definido en wp-config.php', 'convoca-gateway' )
			);
			return;
		}

		$settings = get_option( self::OPTION, array() );
		$value    = $settings[ $key ] ?? '';

		// Email template fields: show the built-in default when empty so the
		// admin always sees what would be sent (editable, HTML allowed in body).
		$template_defaults = \Convoca\Gateway\Email_Notifications::default_templates();
		if ( array_key_exists( $key, $template_defaults ) && '' === $value ) {
			$value = $template_defaults[ $key ];
		}
		$type = $field['type'] ?? 'text';

		// Don't show encrypted secret key value.
		if ( $key === 'secret_key' && str_starts_with( $value, 'enc:' ) ) {
			$value = '';
		}

		if ( $key === 'default_method' && '' === $value ) {
			// Show the effective default so the visible option matches what
			// Redsys_Client::default_method() would return when unset.
			$value = \Convoca\Gateway\Redsys_Client::default_method();
		}

		// Los plazos muestran su valor efectivo si la opción no trae la clave o está vacía:
		// un campo vacío guardaba 1 día / 1 hora en vez de 7 / 24 (#123).
		if ( 'link_expiry_days' === $key && absint( $value ) < 1 ) {
			$value = (string) \Convoca\Gateway\Link_Expiry::default_expiry_days();
		}
		if ( 'link_expiry_notice_hours' === $key && absint( $value ) < 1 ) {
			$value = (string) \Convoca\Gateway\Link_Expiry::notice_hours();
		}

		// Nombre accesible en cada control: el texto de la fila vive en el `<th>` del form-table,
		// que no asocia con el campo (#108).
		$id_accesible     = 'convoca_gateway_' . $key;
		$nombre_accesible = (string) ( $field['label'] ?? $key );

		if ( $type === 'select' ) {
			printf( '<select id="%s" aria-label="%s" name="%s[%s]">', esc_attr( $id_accesible ), esc_attr( $nombre_accesible ), esc_attr( self::OPTION ), esc_attr( $key ) );
			foreach ( $field['options'] as $v => $l ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( $v ), selected( $value, $v, false ), esc_html( $l ) );
			}
			echo '</select>';
		} elseif ( $type === 'checkbox' ) {
			printf(
				'<input type="checkbox" id="%s" aria-label="%s" name="%s[%s]" value="1" %s>',
				esc_attr( $id_accesible ),
				esc_attr( $nombre_accesible ),
				esc_attr( self::OPTION ),
				esc_attr( $key ),
				checked( $value, '1', false )
			);
		} elseif ( $type === 'textarea' ) {
			// Email bodies are HTML templates: give a code-style editor area.
			$is_html_body = in_array( $key, array( 'email_success_body', 'email_failed_body' ), true );
			$classes      = $is_html_body ? 'large-text code' : 'regular-text';
			$rows         = $is_html_body ? 10 : 4;
			printf(
				'<textarea id="%s" aria-label="%s" name="%s[%s]" class="%s" rows="%d">%s</textarea>',
				esc_attr( $id_accesible ),
				esc_attr( $nombre_accesible ),
				esc_attr( self::OPTION ),
				esc_attr( $key ),
				esc_attr( $classes ),
				(int) $rows,
				esc_textarea( $value )
			);
		} else {
			printf(
				'<input type="%s" id="%s" aria-label="%s" name="%s[%s]" value="%s" class="regular-text" %s>',
				esc_attr( $type ),
				esc_attr( $id_accesible ),
				esc_attr( $nombre_accesible ),
				esc_attr( self::OPTION ),
				esc_attr( $key ),
				esc_attr( $value ),
				$key === 'secret_key' ? 'placeholder="' . esc_attr__( 'Introduce clave para actualizar...', 'convoca-gateway' ) . '"' : ''
			);
		}

		if ( ! empty( $field['desc'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( $field['desc'] ) );
		}
	}

	/**
	 * Render a page dropdown.
	 *
	 * @param string $key   Clave del ajuste.
	 * @param string $label Etiqueta visible del campo (nombre accesible del desplegable).
	 */
	private function render_page_dropdown( string $key, string $label = '' ): void {
		$settings = get_option( self::OPTION, array() );
		$selected = (int) ( $settings[ $key ] ?? 0 );
		$id       = 'convoca_gateway_' . $key;

		if ( '' !== $label ) {
			printf( '<label class="screen-reader-text" for="%s">%s</label>', esc_attr( $id ), esc_html( $label ) );
		}

		wp_dropdown_pages(
			array(
				'id'                => $id,
				'name'              => esc_attr( self::OPTION . '[' . $key . ']' ),
				'selected'          => (int) $selected,
				'show_option_none'  => __( '— Seleccionar página —', 'convoca-gateway' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_dropdown_pages() escapes show_option_none internally.
				'option_none_value' => 0,
			)
		);
	}

	/**
	 * Sanitize settings before saving.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	/**
	 * ¿Es un IBAN con formato y dígito de control correctos?
	 *
	 * El formato solo no basta: `ES91 2100 0418 4502 0005 1332` y una cuenta inventada tienen la
	 * misma pinta. El mod-97 es lo que distingue una de otra (gateway#79).
	 *
	 * @param string $iban IBAN tal cual lo escribe la persona.
	 * @return bool
	 */
	public static function iban_valido( string $iban ): bool {
		$limpio = strtoupper( preg_replace( '/\s+/', '', $iban ) ?? '' );

		// ISO 13616: entre 15 y 34 caracteres; la longitud exacta depende del país.
		$largo = strlen( $limpio );

		if ( $largo < 15 || $largo > 34 || ! preg_match( '/^[A-Z]{2}\d{2}[0-9A-Z]+$/', $limpio ) ) {
			return false;
		}

		// Los cuatro primeros caracteres van al final y las letras se convierten en números (A=10).
		$reordenado = substr( $limpio, 4 ) . substr( $limpio, 0, 4 );
		$numeros    = '';

		foreach ( str_split( $reordenado ) as $caracter ) {
			$numeros .= ctype_alpha( $caracter ) ? (string) ( ord( $caracter ) - 55 ) : $caracter;
		}

		// Módulo 97 por trozos: el número completo no cabe en un entero.
		$resto = 0;
		foreach ( str_split( $numeros, 9 ) as $trozo ) {
			$resto = ( (int) ( $resto . $trozo ) ) % 97;
		}

		return 1 === $resto;
	}

	/**
	 * Sanea y valida los ajustes que llegan del panel.
	 *
	 * @param array<string, mixed> $input Campos enviados.
	 * @return array<string, mixed> Ajustes listos para guardar.
	 */
	public function sanitize( array $input ): array {
		// Invalidate diagnostic cache to reflect changes immediately.
		Diagnostic::run_all( true );

		$old_settings = get_option( self::OPTION, array() );
		$locked       = self::settings_locked();
		$tab          = (string) ( $input['_tab'] ?? '' );
		$new_secret   = $locked ? '' : ( $input['secret_key'] ?? '' );

		// Cada pestaña del panel envía solo SUS campos. Lo que no viene se conserva: antes,
		// guardar «Correos» borraba el FUC, el IBAN, las páginas de retorno y devolvía el
		// entorno a `test` (auditoría 2026-12, gateway#60).
		$campo  = static function ( string $key, string $defecto = '' ) use ( $input, $old_settings ): string {
			return array_key_exists( $key, $input ) ? (string) $input[ $key ] : (string) ( $old_settings[ $key ] ?? $defecto );
		};
		$errors = array();

		// Validate merchant_code: must be exactly 9 digits (FUC).
		$merchant_code = $locked ? (string) ( $old_settings['merchant_code'] ?? '' ) : sanitize_text_field( $campo( 'merchant_code' ) );
		if ( ! empty( $merchant_code ) && ! preg_match( '/^\d{9}$/', $merchant_code ) ) {
			$errors[] = __( 'El código de comercio debe tener exactamente 9 dígitos.', 'convoca-gateway' );
			// Un FUC malo no puede sustituir al bueno: con el cifrado en marcha se guardaría y se
			// cobraría con un comercio que Redsys no conoce (#106).
			$merchant_code = (string) ( $old_settings['merchant_code'] ?? '' );
		}

		// Validate terminal: must be numeric, max 3 digits.
		$terminal = $locked ? (string) ( $old_settings['terminal'] ?? '001' ) : sanitize_text_field( $campo( 'terminal', '001' ) );
		if ( ! empty( $terminal ) && ! preg_match( '/^\d{1,3}$/', $terminal ) ) {
			$errors[] = __( 'El número de terminal debe tener entre 1 y 3 dígitos.', 'convoca-gateway' );
			$terminal = (string) ( $old_settings['terminal'] ?? '001' );
		}

		// Validate environment.
		$environment = $locked
			? (string) ( $old_settings['environment'] ?? 'test' )
			: ( in_array( $campo( 'environment', 'test' ), array( 'test', 'production' ), true )
				? $campo( 'environment', 'test' )
				: (string) ( $old_settings['environment'] ?? 'test' ) );

		// Validate IBAN format if provided.
		$iban = sanitize_text_field( $campo( 'iban' ) );

		if ( '' !== $iban && ! self::iban_valido( $iban ) ) {
			$errors[] = __( 'El IBAN no tiene un formato válido o el dígito de control no cuadra.', 'convoca-gateway' );
			// Un IBAN malo no puede sustituir al bueno: se publica en la página de transferencia y
			// las transferencias se van a otro sitio o se devuelven (gateway#79).
			$iban = (string) ( $old_settings['iban'] ?? '' );
		}

		// Show errors if any.
		if ( ! empty( $errors ) ) {
			add_settings_error( 'convoca_gateway_settings', 'convoca_gateway_validation', implode( '<br>', $errors ), 'error' );
		}

		// Handle secret key: only update if new value provided.
		if ( empty( $new_secret ) ) {
			$secret_to_save = $old_settings['secret_key'] ?? '';
		} elseif ( str_starts_with( (string) $new_secret, 'enc:' ) ) {
			// Ya viene cifrada (botón «Reparar» del diagnóstico o un update_option programático):
			// cifrarla otra vez dejaba la clave descifrada como la cadena `enc:…` y tumbaba
			// todas las firmas (auditoría 2026-12, gateway#61).
			$secret_to_save = (string) $new_secret;
		} elseif ( strlen( $new_secret ) < 16 ) {
			// Una clave corta no se guarda: se avisa y se conserva la que había. Guardarla dejaba
			// los cobros firmados con algo que Redsys no acepta, y el aviso pasaba desapercibido
			// porque el panel decía «guardado» (#79).
			add_settings_error( 'convoca_gateway_settings', 'convoca_gateway_secret_short', __( 'La clave secreta debe tener al menos 16 caracteres. No se ha guardado.', 'convoca-gateway' ), 'error' );
			$secret_to_save = (string) ( $old_settings['secret_key'] ?? '' );
		} else {
			$secret_to_save = Redsys_Client::encrypt_key( $new_secret );
		}

		// Plazos de los enlaces: un campo vacío o 0 guardaba 1 día / 1 hora (`absint('')=0` y
		// `max(1, 0)=1`) en vez de 7 / 24 (#123). Si el campo no viene (otra pestaña) se
		// conserva el plazo guardado válido; si viene vacío o no hay guardado válido, cae al
		// default de Link_Expiry.
		$link_expiry_days = array_key_exists( 'link_expiry_days', $input )
			? absint( $input['link_expiry_days'] )
			: absint( $old_settings['link_expiry_days'] ?? 0 );
		if ( $link_expiry_days < 1 ) {
			$link_expiry_days = \Convoca\Gateway\Link_Expiry::DEFAULT_DAYS;
		}

		$link_expiry_notice_hours = array_key_exists( 'link_expiry_notice_hours', $input )
			? absint( $input['link_expiry_notice_hours'] )
			: absint( $old_settings['link_expiry_notice_hours'] ?? 0 );
		if ( $link_expiry_notice_hours < 1 ) {
			$link_expiry_notice_hours = \Convoca\Gateway\Link_Expiry::DEFAULT_NOTICE_HOURS;
		}

		return array(
			'merchant_code'            => $merchant_code,
			'terminal'                 => $terminal,
			'default_method'           => in_array( $campo( 'default_method', 'any' ), array( 'any', 'tarjeta', 'bizum', 'transferencia' ), true ) ? $campo( 'default_method', 'any' ) : 'any',
			'secret_key'               => $secret_to_save,
			'environment'              => $environment,
			'iban'                     => $iban,
			'beneficiary'              => sanitize_text_field( $campo( 'beneficiary' ) ),
			'instructions'             => sanitize_textarea_field( $campo( 'instructions' ) ),
			'payment_page_id'          => absint( $campo( 'payment_page_id', '0' ) ),
			'ok_page_id'               => absint( $campo( 'ok_page_id', '0' ) ),
			'ko_page_id'               => absint( $campo( 'ko_page_id', '0' ) ),
			// La casilla «Habilitar confirmación de pago» se pinta en la pestaña General
			// (sección convoca_gateway_emails del formulario conv-gateway-settings), así
			// que su valor solo se toca al guardar General. Guardar Correos la conserva.
			'email_confirmation'       => 'general' === $tab ? ( isset( $input['email_confirmation'] ) ? '1' : '0' ) : (string) ( $old_settings['email_confirmation'] ?? '1' ),
			'auto_receipt_fees'        => 'general' === $tab && \Convoca\Core\License_Manager::has_pro( 'gateway' ) ? ( isset( $input['auto_receipt_fees'] ) ? '1' : '0' ) : (string) ( $old_settings['auto_receipt_fees'] ?? '1' ),
			'email_sender_name'        => sanitize_text_field( $campo( 'email_sender_name' ) ),
			'email_success_subject'    => sanitize_text_field( $campo( 'email_success_subject' ) ),
			'email_success_body'       => wp_kses_post( $campo( 'email_success_body' ) ),
			'email_failed_subject'     => sanitize_text_field( $campo( 'email_failed_subject' ) ),
			'email_failed_body'        => wp_kses_post( $campo( 'email_failed_body' ) ),
			// Los dos campos del aviso de privacidad se pintaban, pero no se devolvían aquí: la
			// entidad rellenaba su texto RGPD, guardaba, y el formulario seguía con el genérico
			// (y el diagnóstico avisando de algo que el panel no dejaba resolver). gateway#77.
			'privacidad_texto'         => sanitize_textarea_field( $campo( 'privacidad_texto' ) ),
			'privacidad_url'           => esc_url_raw( $campo( 'privacidad_url' ) ),
			'link_expiry_days'         => $link_expiry_days,
			'link_expiry_notice_hours' => $link_expiry_notice_hours,
			'org_name'                 => sanitize_text_field( $campo( 'org_name' ) ),
			'org_cif'                  => sanitize_text_field( $campo( 'org_cif' ) ),
			'org_address'              => sanitize_text_field( $campo( 'org_address' ) ),
		);
	}


	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Security Guard: Check if critical dependencies are missing.
		if ( ! class_exists( '\\Convoca\\Core\\Utils' ) ) {
			echo '<div class="notice notice-warning"><p>⚠️ ' . esc_html__( 'Convoca Core no está activo. Algunas funciones de la pasarela podrían no estar disponibles.', 'convoca-gateway' ) . '</p></div>';
		}

		if ( self::settings_locked() ) {
			echo '<div class="notice notice-info"><p>' .
				esc_html__( 'Los datos del TPV (comercio, terminal, clave y entorno) están fijados en esta instalación y no se pueden cambiar desde aquí.', 'convoca-gateway' ) .
				'</p></div>';
		}

		$settings   = get_option( self::OPTION, array() );
		$env        = $settings['environment'] ?? 'test';
		$active_tab = wp_unslash( $_GET['tab'] ?? 'general' );
		?>
		<div class="wrap conv-gateway-settings-wrap">
			<?php
			// Los errores de validación de `sanitize()` y los del cifrado de core viven en el
			// transitorio `settings_errors`: sin esta llamada no se pinta ninguno y guardar «no
			// hace nada» sin decir por qué (#106).
			settings_errors();
			?>
			<div class="conv-gateway-admin-header" style="margin-bottom: 20px;">
				<div>
					<h1 style="margin: 0; padding: 0;"><?php esc_html_e( 'Ajustes del TPV', 'convoca-gateway' ); ?></h1>
					<p style="margin: 5px 0 0; color: #50575e; font-size: 1.1em;"><?php esc_html_e( 'Pasarela de pago — Redsys · Configuración y estado de transacciones', 'convoca-gateway' ); ?></p>
				</div>
			</div>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Secciones de los ajustes del TPV', 'convoca-gateway' ); ?>">
				<a href="?page=conv-gateway-settings&tab=general" class="nav-tab <?php echo $active_tab === 'general' ? 'nav-tab-active' : ''; ?>"<?php echo $active_tab === 'general' ? ' aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'General', 'convoca-gateway' ); ?>
				</a>
				<a href="?page=conv-gateway-settings&tab=emails" class="nav-tab <?php echo $active_tab === 'emails' ? 'nav-tab-active' : ''; ?>"<?php echo $active_tab === 'emails' ? ' aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Correos', 'convoca-gateway' ); ?>
				</a>
				<a href="?page=conv-gateway-settings&tab=status" class="nav-tab <?php echo $active_tab === 'status' ? 'nav-tab-active' : ''; ?>"<?php echo $active_tab === 'status' ? ' aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Estado', 'convoca-gateway' ); ?>
					<?php
					$badge = Diagnostic::get_menu_badge();
					if ( $badge['severity'] !== 'ok' ) :
						?>
						<span class="conv-gateway-diagnostic-badge conv-gateway-badge--<?php echo esc_attr( $badge['severity'] ); ?>">
							<?php echo $badge['severity'] === 'error' ? '✗' : '⚠'; ?>
						</span>
					<?php endif; ?>
				</a>
			</nav>

			<?php if ( $active_tab === 'status' ) : ?>
				<?php $this->render_status_tab(); ?>
			<?php elseif ( $active_tab === 'general' ) : ?>
				<?php if ( $env === 'test' ) : ?>
					<div class="convoca-alert convoca-alert--info" style="display:block;margin-bottom:20px;">
						<p>🧪 <strong>Modo TEST activo.</strong> Los pagos se procesan en el sandbox de Redsys.
							Tarjeta de prueba: <code>4548 8120 4940 0004</code> — CVV: <code>123</code> — Caducidad: <code>12/34</code>
						</p>
					</div>
				<?php else : ?>
					<div class="convoca-alert convoca-alert--warning" style="display:block;margin-bottom:20px;">
						<p>⚡ <strong><?php esc_html_e( 'Modo PRODUCCIÓN activo.', 'convoca-gateway' ); ?></strong>
						<?php
						/* translators: %s: name of the user's bank entity (filterable). */
						echo esc_html( sprintf( __( 'Los pagos son reales y van a %s.', 'convoca-gateway' ), apply_filters( 'convoca_gateway_bank_entity', __( 'tu entidad bancaria', 'convoca-gateway' ) ) ) );
						?>
						</p>
					</div>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( $active_tab !== 'status' ) : ?>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'convoca_gateway_settings_group' );
				// La pestaña que se está guardando: el saneado conserva los campos de las demás.
				?>
				<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[_tab]" value="<?php echo esc_attr( $active_tab ); ?>">
				<?php

				if ( $active_tab === 'emails' ) {
					do_settings_sections( 'conv-gateway-settings-emails' );
					?>
					<hr>
					<button type="button" class="button js-conv-gateway-preview-email" data-type="success"><?php esc_html_e( 'Previsualizar Éxito', 'convoca-gateway' ); ?></button>
					<button type="button" class="button js-conv-gateway-preview-email" data-type="failed"><?php esc_html_e( 'Previsualizar Fallo', 'convoca-gateway' ); ?></button>
					<?php
				} else {
					do_settings_sections( 'conv-gateway-settings' );
				}

				submit_button( __( 'Guardar configuración', 'convoca-gateway' ) );
				?>
			</form>
			<?php endif; ?>
		</div>

		<script>
		document.addEventListener('DOMContentLoaded', function() {
			// Preview Emails.
			document.querySelectorAll('.js-conv-gateway-preview-email').forEach(function(btn) {
				btn.addEventListener('click', function() {
					const type = this.dataset.type;
					const subjectInput = type === 'success' ? document.querySelector('input[name="convoca_gateway_settings[email_success_subject]"]') : document.querySelector('input[name="convoca_gateway_settings[email_failed_subject]"]');
					const bodyInput = type === 'success' ? document.querySelector('textarea[name="convoca_gateway_settings[email_success_body]"]') : document.querySelector('textarea[name="convoca_gateway_settings[email_failed_body]"]');

					const previewWindow = window.open('', '_blank', 'width=680,height=640');
					const fdPreview = new FormData();
					fdPreview.append('action', 'convoca_gateway_preview_email');
					fdPreview.append('nonce', '<?php echo esc_js( wp_create_nonce( 'convoca_gateway_preview_nonce' ) ); ?>');
					fdPreview.append('subject', subjectInput ? subjectInput.value : '');
					fdPreview.append('body', bodyInput ? bodyInput.value : '');
					fetch(ajaxurl, { method: 'POST', body: fdPreview })
						.then(r => r.json())
						.then(response => {
							if ( ! previewWindow ) { return; }
							const doc = (response && response.success && response.data.html) ? response.data.html : '<p>No se pudo generar la previsualización.</p>';
							previewWindow.document.open();
							previewWindow.document.write(doc);
							previewWindow.document.close();
						})
						.catch(() => {
							if (previewWindow) { previewWindow.close(); }
						});
				});
			});

			// Run Diagnostic.
			const btnDiagnostic = document.getElementById('conv-gateway-run-diagnostic');
			if (btnDiagnostic) {
				btnDiagnostic.addEventListener('click', function() {
					const btn = this;
					btn.disabled = true;
					btn.textContent = 'Ejecutando...';

					const fd = new FormData();
					fd.append('action', 'convoca_gateway_diagnostic_run');
					fd.append('nonce', '<?php echo esc_js( wp_create_nonce( 'convoca_gateway_diagnostic_nonce' ) ); ?>');

					fetch(ajaxurl, {
						method: 'POST',
						body: fd
					})
					.then(r => r.json())
					.then(response => {
						if (response.success) {
							location.reload();
						} else {
							alert(response.data.message || 'Error al ejecutar diagnóstico');
							btn.disabled = false;
							btn.textContent = 'Forzar comprobación';
						}
					}).catch(() => {
						alert('Error de conexión.');
						btn.disabled = false;
						btn.textContent = 'Forzar comprobación';
					});
					});
					}

					// Diagnostic Fixes.
					document.querySelectorAll('.conv-gateway-fix-button').forEach(function(btn) {
					btn.addEventListener('click', function() {
					const fix = this.dataset.fix;
					this.disabled = true;
					this.textContent = 'Aplicando...';

					const fd = new FormData();
					fd.append('action', 'convoca_gateway_diagnostic_fix');
					fd.append('nonce', '<?php echo esc_js( wp_create_nonce( 'convoca_gateway_diagnostic_nonce' ) ); ?>');
					fd.append('fix', fix);

					fetch(ajaxurl, {
						method: 'POST',
						body: fd
					})
					.then(r => r.json())
					.then(response => {
						if (response.success) {
							alert(response.data.message);
							location.reload();
						} else {
							alert(response.data.message || 'Error al aplicar reparación');
							this.disabled = false;
							this.textContent = 'Reparar';
						}
					}).catch(() => {
						alert('Error de conexión.');
						this.disabled = false;
						this.textContent = 'Reparar';
					});
					});
					});
					});
		</script>
		<style>
		.conv-gateway-diagnostic-badge { margin-left: 5px; }
		.conv-gateway-badge--ok { color: #0a7c3f; }
		.conv-gateway-badge--warning { color: #a65d00; }
		.conv-gateway-badge--error { color: #b32d2e; }
		.conv-gateway-diagnostic-row { padding: 12px; border-bottom: 1px solid #e0e0e0; }
		.conv-gateway-diagnostic-row:last-child { border-bottom: none; }
		.conv-gateway-diagnostic-row .conv-gateway-severity-icon { font-size: 1.2em; margin-right: 8px; }
		.conv-gateway-diagnostic-row .conv-gateway-severity-ok { color: #0a7c3f; }
		.conv-gateway-diagnostic-row .conv-gateway-severity-warning { color: #a65d00; }
		.conv-gateway-diagnostic-row .conv-gateway-severity-error { color: #b32d2e; }
		.conv-gateway-diagnostic-row .conv-gateway-message { display: block; margin-top: 4px; color: #666; font-size: 0.9em; }
		.conv-gateway-diagnostic-row .conv-gateway-fix-info { display: block; margin-top: 4px; color: #50575e; font-size: 0.9em; }
		.conv-gateway-diagnostic-children { margin-left: 20px; border-left: 2px solid #e0e0e0; padding-left: 10px; margin-top: 8px; }
		.conv-gateway-summary { display: flex; align-items: center; gap: 10px; margin-bottom: 20px; padding: 15px; background: #f8f9fa; border-radius: 8px; }
		.conv-gateway-summary-icon { font-size: 2em; }
		.conv-gateway-summary-text h2 { margin: 0; font-size: 1.3em; }
		.conv-gateway-summary-text p { margin: 5px 0 0 0; color: #666; }
		</style>
		<?php
	}

	private function render_status_tab(): void {
		$results      = Diagnostic::run_all();
		$has_errors   = Diagnostic::has_errors( $results );
		$has_warnings = Diagnostic::has_warnings( $results );

		if ( $has_errors ) {
			$summary_icon  = '✗';
			$summary_class = 'error';
			$summary_text  = 'Hay errores de configuración que deben resolverse';
			$summary_title = 'Estado: Errores detectados';
		} elseif ( $has_warnings ) {
			$summary_icon  = '⚠';
			$summary_class = 'warning';
			$summary_text  = 'Hay advertencias que podrían afectar el funcionamiento';
			$summary_title = 'Estado: Advertencias';
		} else {
			$summary_icon  = '✓';
			$summary_class = 'success';
			$summary_text  = 'Todos los componentes están configurados correctamente';
			$summary_title = 'Estado: Todo correcto';
		}
		?>
		<div class="conv-gateway-diagnostic-wrapper">
			<div class="conv-gateway-summary">
				<div class="conv-gateway-summary-icon conv-gateway-badge--<?php echo esc_attr( $summary_class ); ?>">
					<?php echo esc_html( $summary_icon ); ?>
				</div>
				<div class="conv-gateway-summary-text">
					<h2><?php echo esc_html( $summary_title ); ?></h2>
					<p><?php echo esc_html( $summary_text ); ?></p>
				</div>
				<button type="button" id="conv-gateway-run-diagnostic" class="button button-primary" style="margin-left: auto;">
					Forzar comprobación
				</button>
			</div>

			<div class="conv-gateway-diagnostic-results">
				<?php foreach ( $results as $result ) : ?>
					<?php
					$severity = $result['severity'];
					$icon     = $severity === 'ok' ? '✓' : ( $severity === 'warning' ? '⚠' : '✗' );
					?>
					<div class="conv-gateway-diagnostic-row">
						<div class="conv-gateway-diagnostic-header">
							<span class="conv-gateway-severity-icon conv-gateway-severity-<?php echo esc_attr( $severity ); ?>">
								<?php echo esc_html( $icon ); ?>
							</span>
							<strong><?php echo esc_html( $result['title'] ); ?></strong>
						</div>
						<span class="conv-gateway-message"><?php echo esc_html( $result['message'] ); ?></span>
						<?php if ( ! empty( $result['fix'] ) ) : ?>
							<span class="conv-gateway-fix-info"><?php echo esc_html( $result['fix'] ); ?></span>
							<?php if ( ! empty( $result['fix_callback'] ) ) : ?>
								<button type="button" class="button button-small conv-gateway-fix-button" data-fix="<?php echo esc_attr( $result['slug'] ); ?>">
									Reparar
								</button>
							<?php endif; ?>
						<?php endif; ?>

						<?php if ( ! empty( $result['children'] ) ) : ?>
							<div class="conv-gateway-diagnostic-children">
								<?php foreach ( $result['children'] as $child ) : ?>
									<?php
									$child_severity = $child['severity'];
									$child_icon     = $child_severity === 'ok' ? '✓' : ( $child_severity === 'warning' ? '⚠' : '✗' );
									?>
									<div class="conv-gateway-diagnostic-row">
										<span class="conv-gateway-severity-icon conv-gateway-severity-<?php echo esc_attr( $child_severity ); ?>">
											<?php echo esc_html( $child_icon ); ?>
										</span>
										<span><?php echo esc_html( $child['title'] ); ?></span>
										<span class="conv-gateway-message"><?php echo esc_html( $child['message'] ); ?></span>
										<?php if ( ! empty( $child['fix'] ) ) : ?>
											<span class="conv-gateway-fix-info"><?php echo esc_html( $child['fix'] ); ?></span>
											<?php if ( ! empty( $child['fix_callback'] ) ) : ?>
												<button type="button" class="button button-small conv-gateway-fix-button" data-fix="<?php echo esc_attr( $child['slug'] ); ?>">
													Reparar
												</button>
											<?php endif; ?>
										<?php endif; ?>
									</div>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Valores de ejemplo para previsualizar las plantillas de correo (#118).
	 *
	 * Es la misma lista que sustituye el motor en `Email_Notifications::get_template_vars()`,
	 * con un valor legible para cada marcador.
	 *
	 * @return array<string, string>
	 */
	public static function preview_samples(): array {
		return array(
			'{importe}'            => '12,50 €',
			'{metodo}'             => __( 'Tarjeta', 'convoca-gateway' ),
			'{fecha}'              => '01/01/2027 10:00',
			'{producto}'           => __( 'Taller de prueba', 'convoca-gateway' ),
			'{enlace_inscripcion}' => 'https://ejemplo.org/inscripcion/123',
			'{enlace_pago}'        => 'https://ejemplo.org/pago/?convoca_gateway_pago=123',
			'{motivo}'             => __( 'Tu banco rechazó la operación.', 'convoca-gateway' ),
			'{recibo_url}'         => 'https://ejemplo.org/recibo/123',
		);
	}

	/**
	 * HTML completo del correo tal cual se envía, con las variables ya sustituidas (#118).
	 *
	 * @param string $subject Asunto del formulario.
	 * @param string $body    Cuerpo HTML del formulario.
	 * @return string Documento HTML.
	 */
	public static function preview_email_html( string $subject, string $body ): string {
		$muestras = self::preview_samples();
		$asunto   = str_replace( array_keys( $muestras ), array_values( $muestras ), $subject );
		$cuerpo   = str_replace( array_keys( $muestras ), array_values( $muestras ), $body );

		if ( class_exists( '\Convoca\Core\Email_Layout' ) ) {
			return (string) \Convoca\Core\Email_Layout::render( $cuerpo, $asunto );
		}

		// Sin el núcleo cargado (pruebas sueltas): el mismo documento con los estilos del correo.
		$asunto_escapado = esc_html( $asunto );
		return '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>' . $asunto_escapado . '</title>'
			. '<style>body{margin:0;padding:0;background:#f4f0ed;font-family:Helvetica,Arial,sans-serif}'
			. '.email-wrapper{max-width:600px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 4px 24px rgba(50,0,40,0.08)}'
			. '.email-body{padding:36px 32px;color:#1e293b;font-size:16px;line-height:1.7}'
			. '.email-body h2{font-size:20px;margin:24px 0 12px}.email-body a{color:#135e96;font-weight:600;text-decoration:underline}</style>'
			. '</head><body><div class="email-wrapper"><div class="email-body"><h2>' . $asunto_escapado . '</h2>' . $cuerpo . '</div></div></body></html>';
	}

	/**
	 * Previsualización por AJAX de la plantilla de correo (Éxito o Fallo) (#118).
	 */
	public function ajax_preview_email(): void {
		check_ajax_referer( 'convoca_gateway_preview_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sin permisos', 'convoca-gateway' ) ) );
		}

		$subject = sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) );
		$body    = wp_kses_post( wp_unslash( $_POST['body'] ?? '' ) );

		wp_send_json_success( array( 'html' => self::preview_email_html( $subject, $body ) ) );
	}

	public function ajax_diagnostic_run(): void {
		check_ajax_referer( 'convoca_gateway_diagnostic_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sin permisos', 'convoca-gateway' ) ) );
		}

		Diagnostic::run_all( true );
		wp_send_json_success( array( 'message' => __( 'Diagnóstico completado', 'convoca-gateway' ) ) );
	}

	public function ajax_diagnostic_fix(): void {
		check_ajax_referer( 'convoca_gateway_diagnostic_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sin permisos', 'convoca-gateway' ) ) );
		}

		$fix = sanitize_text_field( wp_unslash( $_POST['fix'] ?? '' ) );

		$result = array(
			'success' => false,
			'message' => __( 'Acción no encontrada', 'convoca-gateway' ),
		);

		switch ( $fix ) {
			case 'terminal':
				$result = Diagnostic::fix_default_terminal();
				break;
			case 'payment_page':
			case 'ok_page':
			case 'ko_page':
			case 'return_pages':
				$result = Diagnostic::fix_create_pages();
				break;
		}

		if ( $result['success'] ) {
			Diagnostic::run_all( true );
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
		}
	}
}

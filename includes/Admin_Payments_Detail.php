<?php
/**
 * La ficha de un pago en el panel: solo presentación.
 *
 * Estaba dentro de `Admin_Payments::render_detail()` con 210 líneas, complejidad ciclomática 26 y
 * un NPath de 2.239.488 — el método más caro del plugin. Aquí cada bloque es un método corto y la
 * clase que lo contiene empieza sin métodos, así que se puede partir sin disparar la regla de clase.
 *
 * @package ConvocaGateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ficha de un pago.
 */
final class Admin_Payments_Detail {

	/**
	 * Aviso de la devolución, si la hubo: verde si salió, rojo con el motivo si el TPV la rechazó.
	 *
	 * Estaba dentro de `render_page()` y le daba dos ramas de complejidad que no tienen que ver con
	 * pintar el listado.
	 *
	 * @return void
	 */
	public static function aviso_devolucion(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- solo lectura de un aviso.
		$refund = isset( $_GET['convoca_refund'] ) ? sanitize_key( wp_unslash( $_GET['convoca_refund'] ) ) : '';
		$motivo = isset( $_GET['convoca_motivo'] ) ? sanitize_text_field( rawurldecode( wp_unslash( (string) $_GET['convoca_motivo'] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'ok' === $refund ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Devolución ejecutada.', 'convoca-gateway' ) . '</p></div>';
		} elseif ( 'error' === $refund ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'No se pudo devolver: ', 'convoca-gateway' ) . esc_html( $motivo ) . '</p></div>';
		}
	}

	/**
	 * Pinta la ficha completa.
	 *
	 * @param int                 $id   Pago.
	 * @param array<string,mixed> $meta Metadatos.
	 * @param array<int,mixed>    $logs Eventos.
	 * @return void
	 */
	public function render( int $id, array $meta, array $logs ): void {
		$es_enlace = 'link_payment' === (string) ( $meta['origin'] ?? '' );
		/* translators: %s: número de pedido. */
		$titulo = sprintf( $es_enlace ? __( 'Enlace #%s', 'convoca-gateway' ) : __( 'Pago #%s', 'convoca-gateway' ), (string) ( $meta['order_id'] ?? '' ) );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( $titulo ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=conv-gateway-payments' ) ); ?>" class="button">&lsaquo; <?php echo esc_html__( 'Volver al listado', 'convoca-gateway' ); ?></a>

			<div id="poststuff">
				<div id="post-body" class="metabox-holder columns-2">
					<div id="post-body-content">
						<?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML propio, escapado dentro.
						echo $this->caja_info( $meta );
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- idem.
						echo $this->caja_logs( $logs );
						?>
					</div>

					<div id="postbox-container-1" class="postbox-container">
						<?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- idem.
						echo $this->caja_acciones( $id, $meta );
						?>
					</div>
				</div>
			</div>
		</div>
		<style>
			.full-width { width: 100%; text-align: center; }
		</style>
		<?php
	}

	/**
	 * La caja con los datos del pago.
	 *
	 * @param array<string,mixed> $meta Metadatos.
	 * @return string HTML.
	 */
	private function caja_info( array $meta ): string {
		ob_start();
		?>
		<div class="postbox">
			<h2 class="hndle"><span><?php esc_html_e( 'Información del Pago', 'convoca-gateway' ); ?></span></h2>
			<div class="inside">
				<table class="form-table">
					<?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- filas propias, escapadas dentro.
					echo $this->filas_base( $meta );
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- idem.
					echo $this->filas_recibo_y_justificante( $meta );
					?>
				</table>
			</div>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Las filas que siempre están.
	 *
	 * @param array<string,mixed> $meta Metadatos.
	 * @return string HTML.
	 */
	private function filas_base( array $meta ): string {
		// Pares en vez de un array con claves: las claves con acento hacen que PHPCS cuente distinto
		// en el runner y en local (bytes contra caracteres) y desalinea las flechas.
		$origen_id = (int) ( $meta['origin_id'] ?? 0 );
		$filas     = array(
			array( __( 'Pedido', 'convoca-gateway' ), '<code>' . esc_html( (string) ( $meta['order_id'] ?? '' ) ) . '</code>' ),
			array( __( 'Estado', 'convoca-gateway' ), CPT_Pago::badge( (string) ( $meta['status'] ?? '' ) ) ),
			array( __( 'Importe', 'convoca-gateway' ), '<strong>' . CPT_Pago::format_amount( (int) ( $meta['amount_cents'] ?? 0 ) ) . '</strong>' ),
			array( __( 'Método', 'convoca-gateway' ), esc_html( CPT_Pago::method_label( (string) ( $meta['method'] ?? '' ) ) ) ),
			array( __( 'Origen', 'convoca-gateway' ), esc_html( CPT_Pago::origin_label( (string) ( $meta['origin'] ?? '' ) ) ) . ( $origen_id > 0 ? ' (#' . $origen_id . ')' : '' ) ),
			array( __( 'Concepto', 'convoca-gateway' ), esc_html( (string) ( $meta['product_desc'] ?? '' ) ) ),
			array( __( 'Código Autorización', 'convoca-gateway' ), esc_html( (string) ( $meta['redsys_auth_code'] ?? '' ) ?: '—' ) ),
		);

		$html = '';
		foreach ( $filas as $fila ) {
			$html .= '<tr><th>' . esc_html( $fila[0] ) . '</th><td>' . $fila[1] . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- el valor ya viene escapado.
		}

		$respuesta = (string) ( $meta['redsys_response'] ?? '' );
		$html     .= '<tr><th>' . esc_html__( 'Respuesta Redsys', 'convoca-gateway' ) . '</th><td><code>' . esc_html( '' !== $respuesta ? $respuesta : '—' ) . '</code>';

		if ( '' !== $respuesta ) {
			$html .= '<br><span class="description">' . esc_html( Redsys_Client::get_response_message( $respuesta ) ) . '</span>';
		}

		return $html . '</td></tr>';
	}

	/**
	 * Las filas que solo salen si hay recibo o justificante.
	 *
	 * @param array<string,mixed> $meta Metadatos.
	 * @return string HTML.
	 */
	private function filas_recibo_y_justificante( array $meta ): string {
		$html = '';

		if ( ! empty( $meta['receipt_number'] ) ) {
			$html .= '<tr><th>' . esc_html__( 'Número de recibo', 'convoca-gateway' ) . '</th><td><code>' . esc_html( (string) $meta['receipt_number'] ) . '</code>';

			if ( ! empty( $meta['receipt_pdf'] ) ) {
				$html .= '<br><a href="' . esc_url( (string) $meta['receipt_pdf'] ) . '" class="button" target="_blank">' . esc_html__( 'Ver recibo', 'convoca-gateway' ) . '</a>';
			}

			$html .= '</td></tr>';
		}

		if ( ! empty( $meta['proof_file'] ) ) {
			$html .= '<tr><th>' . esc_html__( 'Justificante de pago', 'convoca-gateway' ) . '</th><td><a href="' . esc_url( (string) $meta['proof_file'] ) . '" class="button" target="_blank"><span class="dashicons dashicons-media-document" style="vertical-align: middle;"></span> ' . esc_html__( 'Ver justificante', 'convoca-gateway' ) . '</a></td></tr>';
		}

		return $html;
	}

	/**
	 * La caja del registro de eventos.
	 *
	 * @param array<int,mixed> $logs Eventos.
	 * @return string HTML.
	 */
	private function caja_logs( array $logs ): string {
		ob_start();
		?>
		<div class="postbox">
			<h2 class="hndle"><span><?php esc_html_e( 'Registro de eventos (Logs)', 'convoca-gateway' ); ?></span></h2>
			<div class="inside">
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Fecha', 'convoca-gateway' ); ?></th>
							<th><?php esc_html_e( 'Nivel', 'convoca-gateway' ); ?></th>
							<th><?php esc_html_e( 'Mensaje', 'convoca-gateway' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $logs ) ) : ?>
							<tr><td colspan="3"><?php esc_html_e( 'No hay eventos registrados.', 'convoca-gateway' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( array_reverse( $logs ) as $log ) : ?>
								<tr>
									<td><?php echo esc_html( (string) ( $log['timestamp'] ?? '—' ) ); ?></td>
									<td><?php echo CPT_Pago::badge( (string) ( $log['level'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge returns safe HTML ?></td>
									<td><?php echo esc_html( (string) ( $log['message'] ?? '' ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * La caja de acciones.
	 *
	 * @param int                 $id   Pago.
	 * @param array<string,mixed> $meta Metadatos.
	 * @return string HTML.
	 */
	private function caja_acciones( int $id, array $meta ): string {
		// Una plantilla de enlace no es un cobro: no se confirma a mano, no se reenvía un recibo
		// ni se marca como donación. Se ofrece su URL y el acceso a editarla (#116).
		if ( 'link_payment' === (string) ( $meta['origin'] ?? '' ) ) {
			return $this->caja_enlace( $id );
		}

		$estado = (string) ( $meta['status'] ?? '' );
		$pagado = 'paid' === $estado;
		// «Confirmar pago manual» solo tiene sentido mientras el pago espera cobro. En un reembolsado
		// lo dejaba como cobrado con la devolución intacta (gateway#76).
		$puede_marcar_pagado = in_array( $estado, array( 'pending', 'failed' ), true );

		ob_start();
		?>
		<div class="postbox">
			<h2 class="hndle"><span><?php esc_html_e( 'Acciones', 'convoca-gateway' ); ?></span></h2>
			<div class="inside">
				<?php
				if ( Admin_Record_Actions::user_can() ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML propio, escapado dentro.
					echo $this->accion_reenvio( $id, $pagado );
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- idem.
					echo $this->accion_donacion( $id, $meta );
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- idem.
					echo $this->accion_estado( $id, $pagado, $puede_marcar_pagado );
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- idem.
				echo $this->enlace_origen( $meta );
				?>
			</div>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * La caja de una plantilla de enlace: su URL para copiar y el acceso a editar (#116).
	 *
	 * @param int $id Enlace (plantilla).
	 * @return string HTML.
	 */
	private function caja_enlace( int $id ): string {
		$token = (string) get_post_meta( $id, '_convoca_link_key', true );
		$url   = Payment_Handler::build_payment_url( $id, $token );

		ob_start();
		?>
		<div class="postbox">
			<h2 class="hndle"><span><?php esc_html_e( 'Enlace de pago', 'convoca-gateway' ); ?></span></h2>
			<div class="inside">
				<p><?php esc_html_e( 'Esta ficha es una plantilla de enlace, no un cobro: cada pago con ella emite un cobro independiente.', 'convoca-gateway' ); ?></p>
				<label class="screen-reader-text" for="convoca_gateway_enlace_url"><?php esc_html_e( 'URL del enlace', 'convoca-gateway' ); ?></label>
				<input type="text" id="convoca_gateway_enlace_url" class="large-text code" readonly value="<?php echo esc_url( $url ); ?>" onclick="this.select();">
				<p>
					<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=conv-gateway-links&action=edit&id=' . $id ) ); ?>"><?php esc_html_e( 'Editar enlace', 'convoca-gateway' ); ?></a>
				</p>
			</div>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Reenviar el correo de confirmación.
	 *
	 * @param int  $id     Pago.
	 * @param bool $pagado Si está pagado.
	 * @return string HTML.
	 */
	private function accion_reenvio( int $id, bool $pagado ): string {
		ob_start();
		?>
		<form method="post">
			<?php wp_nonce_field( 'convoca_gateway_resend_' . $id ); ?>
			<button type="submit" name="convoca_gateway_resend_email" class="button button-large" <?php echo $pagado ? '' : 'disabled'; ?>>
				<?php esc_html_e( 'Reenviar email de confirmación', 'convoca-gateway' ); ?>
			</button>
			<p class="description"><?php esc_html_e( 'Solo disponible para pagos completados.', 'convoca-gateway' ); ?></p>
		</form>
		<hr>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Marcar el pago como donación.
	 *
	 * @param int                 $id   Pago.
	 * @param array<string,mixed> $meta Metadatos.
	 * @return string HTML.
	 */
	private function accion_donacion( int $id, array $meta ): string {
		ob_start();
		?>
		<form method="post">
			<?php wp_nonce_field( 'convoca_gateway_donacion_' . $id ); ?>
			<label>
				<input type="checkbox" name="convoca_gateway_es_donacion" value="1" <?php checked( '1' === (string) ( $meta['es_donacion'] ?? '' ) ); ?>>
				<?php esc_html_e( 'Este pago es una donación', 'convoca-gateway' ); ?>
			</label>
			<button type="submit" name="convoca_gateway_toggle_donacion" class="button button-small"><?php esc_html_e( 'Guardar', 'convoca-gateway' ); ?></button>
			<p class="description"><?php esc_html_e( 'Si se marca, el recibo se sustituye por un justificante de donación (Ley 49/2002) con numeración D-AÑO-NNN.', 'convoca-gateway' ); ?></p>
		</form>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Confirmar el pago a mano o marcarlo como reembolsado.
	 *
	 * @param int  $id                  Pago.
	 * @param bool $pagado              Si está pagado.
	 * @param bool $puede_marcar_pagado Si el estado permite marcarlo a mano.
	 * @return string HTML.
	 */
	private function accion_estado( int $id, bool $pagado, bool $puede_marcar_pagado = true ): string {
		ob_start();

		if ( ! $pagado && $puede_marcar_pagado ) {
			?>
			<hr>
			<form method="post" onsubmit="return confirm('<?php echo esc_js( __( '¿Confirmas que has recibido el dinero de este pago?', 'convoca-gateway' ) ); ?>');">
				<?php wp_nonce_field( 'convoca_gateway_mark_paid_' . $id ); ?>
				<button type="submit" name="convoca_gateway_mark_paid" class="button button-primary full-width"><?php esc_html_e( 'Confirmar Pago Manual', 'convoca-gateway' ); ?></button>
				<p class="description"><?php esc_html_e( 'Úsalo para confirmar transferencias recibidas.', 'convoca-gateway' ); ?></p>
			</form>
			<?php
		} elseif ( Refunds::disponible( $id ) ) {
			// Solo se ofrece devolución si queda saldo y el estado lo admite: en un pago `refunded`
			// pintaba «Devolver 0,00 €» y el manejador siempre lo rechazaba (#105).
			?>
			<hr>
			<?php $pendiente = CPT_Pago::format_amount( Refunds::pendiente( $id ) ); ?>
			<form method="post" onsubmit="return confirm('<?php echo esc_js( sprintf( /* translators: %s: importe */ __( '¿Devolver %s por el TPV? No se puede deshacer.', 'convoca-gateway' ), $pendiente ) ); ?>');">
				<?php wp_nonce_field( 'convoca_gateway_refund_' . $id ); ?>
				<button type="submit" name="convoca_gateway_refund_payment" class="button button-link-delete" style="color: #d63638;"><?php echo esc_html( sprintf( /* translators: %s: importe */ __( 'Devolver %s por el TPV', 'convoca-gateway' ), $pendiente ) ); ?></button>
			</form>
			<?php
		}

		return (string) ob_get_clean();
	}

	/**
	 * Enlace a la inscripción de origen, si la hay.
	 *
	 * @param array<string,mixed> $meta Metadatos.
	 * @return string HTML.
	 */
	private function enlace_origen( array $meta ): string {
		if ( 'enroll' !== (string) ( $meta['origin'] ?? '' ) || empty( $meta['origin_id'] ) ) {
			return '<hr>';
		}

		return '<hr><a href="' . esc_url( admin_url( 'post.php?post=' . (int) $meta['origin_id'] . '&action=edit' ) ) . '" class="button full-width">'
			. esc_html__( 'Ver inscripción original', 'convoca-gateway' ) . '</a>';
	}
}

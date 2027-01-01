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
 * Admin list table and management for payments.
 *
 * @package Convoca\Gateway
 */

namespace Convoca\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Admin_Payments extends \WP_List_Table {

	/**
	 * Cabeceras de la tabla. WordPress la asigna de forma dinamica en prepare_items(),
	 * y desde PHP 8.2 crear propiedades dinamicas esta deprecado: se declara aqui para
	 * que el aviso no acabe en el registro de avisos del sitio (medido: salia en la
	 * propia ejecucion de los tests y el CI lo daba por bueno).
	 *
	 * El tipo es el mismo que declara `WP_List_Table` (array<int, array|string>|null): si
	 * aqui se declarase `array` a secas, PHPStan lo caza como PHPDoc no covariante en la
	 * propiedad sobrescrita (medido: el job de PHPStan del CI en rojo).
	 *
	 * El nombre `$_column_headers` lo fija el contrato de WP_List_Table; renombrarla
	 * romperia la herencia. Excepcion declarada, no estandar relajado.
	 *
	 * @var array<int, array<mixed>|string>|null
	 */
	protected $_column_headers = array(); // phpcs:ignore PSR2.Classes.PropertyDeclaration.Underscore

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_csv_export_early' ) );
		add_action( 'admin_post_convoca_gateway_export_payments_pdf', array( $this, 'handle_pdf_export_request' ) );
		add_action( 'admin_post_convoca_gateway_refund', array( $this, 'handle_refund_request' ) );
		add_action( 'admin_init', array( $this, 'init_list_table' ) );
		add_action( 'admin_init', array( $this, 'preparar_detalle' ) );
	}

	/**
	 * Initialize WP_List_Table parent; deferred because convert_to_screen()
	 * is only available after admin_init.
	 */
	public function init_list_table(): void {
		if ( ! function_exists( 'convert_to_screen' ) ) {
			require_once ABSPATH . 'wp-admin/includes/screen.php';
		}
		parent::__construct(
			array(
				'singular' => 'pago',
				'plural'   => 'pagos',
				'ajax'     => false,
				'screen'   => 'conv-gateway-payments',
			)
		);
	}

	/**
	 * Handle CSV export before headers are sent.
	 */
	public function handle_csv_export_early(): void {
		if ( isset( $_GET['page'] ) && 'conv-gateway-payments' === $_GET['page'] && isset( $_GET['action'] ) && 'export_csv' === $_GET['action'] ) {
			if ( check_admin_referer( 'convoca_gateway_export_csv' ) ) {
				CSV_Exporter::export( $this->build_export_query_args() );
			}
		}
	}

	/**
	 * Handle PDF export request (admin-post.php?action=convoca_gateway_export_payments_pdf).
	 */
	public function handle_pdf_export_request(): void {
		if ( check_admin_referer( 'convoca_gateway_export_payments_pdf' ) ) {
			PDF_Exporter::export( $this->build_export_query_args() );
		}
	}


	public function add_menu(): void {
		// Main Gateway Menu.
		add_menu_page(
			__( 'Convoca Pagos', 'convoca-gateway' ),
			__( 'Pagos', 'convoca-gateway' ),
			'convoca_view_payments',
			'conv-gateway-payments',
			array( $this, 'render_page' ),
			'dashicons-cart',
			26
		);

		// Submenu: Payments.
		add_submenu_page(
			'conv-gateway-payments',
			__( 'Pagos Convoca', 'convoca-gateway' ),
			__( 'Pagos Convoca', 'convoca-gateway' ),
			'convoca_view_payments',
			'conv-gateway-payments',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Acciones en bloque del listado. El borrado pide confirmación después.
	 */
	protected function get_bulk_actions(): array {
		if ( ! Admin_Record_Actions::user_can() ) {
			return array();
		}

		return array( 'convoca_delete' => __( 'Eliminar', 'convoca-gateway' ) );
	}

	public function get_columns(): array {
		return array(
			'cb'       => __( '<input type="checkbox" />', 'convoca-gateway' ),
			'order_id' => __( 'Pedido', 'convoca-gateway' ),
			'amount'   => __( 'Importe', 'convoca-gateway' ),
			'method'   => __( 'Método', 'convoca-gateway' ),
			'status'   => __( 'Estado', 'convoca-gateway' ),
			'origin'   => __( 'Origen', 'convoca-gateway' ),
			'date'     => __( 'Fecha', 'convoca-gateway' ),
			'refund'   => __( 'Devolución', 'convoca-gateway' ),
		);
	}

	public function get_sortable_columns(): array {
		return array(
			'date'   => array( 'date', true ),
			'amount' => array( 'amount_cents', false ),
		);
	}

	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		$get_data      = wp_unslash( $_GET );
		$status_filter = $get_data['status_filter'] ?? '';
		$method_filter = $get_data['method_filter'] ?? '';
		$origin_filter = $get_data['origin_filter'] ?? '';

		echo '<div class="alignleft actions">';

		// Status Filter.
		echo '<select name="status_filter" aria-label="' . esc_attr__( 'Estado', 'convoca-gateway' ) . '">';
		printf( '<option value="">— %s —</option>', esc_html__( 'Todos los estados', 'convoca-gateway' ) );
		foreach ( CPT_Pago::status() as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $status_filter, $key, false ), esc_html( $label ) );
		}
		echo '</select>';

		// Method Filter.
		$metodos = array(
			'tarjeta'       => 'Tarjeta',
			'bizum'         => 'Bizum',
			'transferencia' => 'Transferencia',
		);
		echo '<select name="method_filter" aria-label="' . esc_attr__( 'Método', 'convoca-gateway' ) . '">';
		printf( '<option value="">— %s —</option>', esc_html__( 'Todos los métodos', 'convoca-gateway' ) );
		foreach ( $metodos as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $method_filter, $key, false ), esc_html( $label ) );
		}
		echo '</select>';

		// Origin Filter: mismo mapa que la columna (`CPT_Pago::origins()`), no una copia (#107).
		$origenes = CPT_Pago::origins();
		echo '<select name="origin_filter" aria-label="' . esc_attr__( 'Origen', 'convoca-gateway' ) . '">';
		printf( '<option value="">— %s —</option>', esc_html__( 'Todos los orígenes', 'convoca-gateway' ) );
		foreach ( $origenes as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $origin_filter, $key, false ), esc_html( $label ) );
		}
		echo '</select>';

		$desde = (string) ( $get_data['from_date'] ?? '' );
		$hasta = (string) ( $get_data['to_date'] ?? '' );
		echo '<label class="screen-reader-text" for="convoca_from_date">' . esc_html__( 'Desde', 'convoca-gateway' ) . '</label>';
		echo '<input type="date" id="convoca_from_date" name="from_date" value="' . esc_attr( $desde ) . '" title="' . esc_attr__( 'Desde', 'convoca-gateway' ) . '">';
		echo '<label class="screen-reader-text" for="convoca_to_date">' . esc_html__( 'Hasta', 'convoca-gateway' ) . '</label>';
		echo '<input type="date" id="convoca_to_date" name="to_date" value="' . esc_attr( $hasta ) . '" title="' . esc_attr__( 'Hasta', 'convoca-gateway' ) . '">';

		submit_button( __( 'Filtrar', 'convoca-gateway' ), '', 'filter_action', false );

		// Export CSV button.
		echo ' <a href="' . esc_url( wp_nonce_url( add_query_arg( 'action', 'export_csv' ), 'convoca_gateway_export_csv' ) ) . '" class="button button-secondary">' . esc_html__( 'Exportar CSV', 'convoca-gateway' ) . '</a>';

		echo '</div>';
	}

	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		$per_page     = 20;
		$current_page = $this->get_pagenum();
		$get_data     = wp_unslash( $_GET );
		$orderby      = $get_data['orderby'] ?? 'date';
		$order        = $get_data['order'] ?? 'desc';
		$search       = $get_data['s'] ?? '';

		$args = self::consulta( $get_data );

		if ( 'amount' === $orderby ) {
			$args['orderby']  = 'meta_value_num';
			$args['meta_key'] = '_convoca_amount_cents';
		} else {
			$args['orderby'] = 'date';
		}

		$args['order']          = $order;
		$args['posts_per_page'] = $per_page;
		$args['paged']          = $current_page;

		$query       = new \WP_Query( $args );
		$this->items = (array) $query->posts;

		$this->set_pagination_args(
			array(
				'total_items' => $query->found_posts,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Consulta del listado, sin orden ni paginación.
	 *
	 * Vive aquí para que el contador del panel (core#150) use **la misma** consulta que la pantalla
	 * filtrada: si se contara por otro camino, el panel diría un número y el listado otro. Cualquier
	 * filtro que se añada al listado entra sola en la cuenta.
	 *
	 * @param array<string, mixed> $get_data Parámetros de la pantalla (los de `$_GET`).
	 * @return array<string, mixed> Argumentos de `WP_Query`.
	 */
	public static function consulta( array $get_data ): array {
		$search = $get_data['s'] ?? '';

		$args = array(
			'post_type'   => 'pago',
			'post_status' => array( 'publish', 'pending', 'draft', 'private', 'future' ),
		);

		if ( ! empty( $search ) ) {
			$args['meta_query'][] = array(
				'key'     => '_convoca_order_id',
				'value'   => $search,
				'compare' => 'LIKE',
			);
		}

		// Un enlace de pago es una plantilla, no un cobro: vive en «Enlaces de Pago».
		// Se excluye aquí para que no se confunda con un pago pendiente. La condición va
		// con NOT EXISTS porque los registros antiguos pueden no tener el metadato, y un
		// `!=` a secas los dejaría fuera.
		$args['meta_query']['convoca_sin_enlaces'] = self::condicion_sin_enlaces();

		foreach ( array( 'status', 'method' ) as $key ) {
			if ( ! empty( $get_data[ $key . '_filter' ] ) ) {
				$args['meta_query'][] = array(
					'key'   => '_convoca_' . $key,
					'value' => sanitize_text_field( (string) $get_data[ $key . '_filter' ] ),
				);
			}
		}

		// Origen: «Socio/a» incluye también el slug legacy `socios` (#107).
		if ( ! empty( $get_data['origin_filter'] ) ) {
			$args['meta_query'][] = self::condicion_origen( sanitize_text_field( (string) $get_data['origin_filter'] ) );
		}

		$rango = Payment_Date_Filter::meta( $get_data );
		if ( $rango ) {
			$args['meta_query'][] = $rango;
		}

		return $args;
	}

	/**
	 * Condición de meta_query para un filtro de origen, con sus slugs legacy (#107).
	 *
	 * @param string $origen Origen canónico del filtro.
	 * @return array<string, mixed>
	 */
	private static function condicion_origen( string $origen ): array {
		$slugs = CPT_Pago::origin_slugs( $origen );

		return count( $slugs ) > 1
			? array(
				'key'     => '_convoca_origin',
				'value'   => $slugs,
				'compare' => 'IN',
			)
			: array(
				'key'   => '_convoca_origin',
				'value' => $slugs[0],
			);
	}

	/**
	 * Pagos pendientes de cobro, con el criterio del listado.
	 *
	 * @return int
	 */
	public static function contar_pendientes(): int {
		$args = self::consulta( array( 'status_filter' => 'pending' ) );

		$args['posts_per_page']         = -1;
		$args['fields']                 = 'ids';
		$args['no_found_rows']          = true;
		$args['update_post_meta_cache'] = false;
		$args['update_post_term_cache'] = false;

		$query = new \WP_Query( $args );

		return count( (array) $query->posts );
	}

	/**
	 * Aporta al panel los pagos pendientes (core#150).
	 *
	 * @param array<string, array{texto: string, cuenta: int, url: string}> $items Avisos ya aportados.
	 * @return array<string, array{texto: string, cuenta: int, url: string}>
	 */
	public static function anunciar_pendientes( array $items ): array {
		if ( ! current_user_can( 'convoca_view_payments' ) ) {
			return $items;
		}

		$items['pagos_pendientes'] = array(
			'texto'  => __( 'pagos pendientes de cobro', 'convoca-gateway' ),
			'cuenta' => self::contar_pendientes(),
			'url'    => admin_url( 'admin.php?page=conv-gateway-payments&status_filter=pending' ),
		);

		return $items;
	}

	/**
	 * Default column renderer.
	 *
	 * @param \WP_Post $item Row item (WP_Post from WP_Query).
	 * @param string   $column_name Column slug.
	 */
	public function column_default( $item, $column_name ): string {
		$meta = CPT_Pago::get_meta( $item->ID );
		return $meta[ $column_name ] ?? '—';
	}

	/**
	 * Columna de devolución: solo aparece si se puede devolver.
	 *
	 * @param \WP_Post $item Pago.
	 * @return string
	 */
	public function column_refund( $item ): string {
		$pago_id = (int) $item->ID;

		if ( ! Refunds::disponible( $pago_id ) || ! Admin_Record_Actions::user_can() ) {
			return '—';
		}

		$total = CPT_Pago::format_amount( Refunds::pendiente( $pago_id ) );
		$nonce = wp_nonce_field( 'convoca_refund_' . $pago_id, '_wpnonce', true, false );

		return sprintf(
			'<form method="post" action="%1$s" style="display:inline" onsubmit="return confirm(%2$s);">%3$s<input type="hidden" name="action" value="convoca_gateway_refund"><input type="hidden" name="pago" value="%4$d"><button type="submit" class="button">%5$s</button></form><br><small>%6$s</small>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_js( sprintf( /* translators: %s: importe */ __( '¿Devolver %s por el TPV? No se puede deshacer.', 'convoca-gateway' ), $total ) ),
			$nonce,
			$pago_id,
			esc_html__( 'Devolver', 'convoca-gateway' ),
			esc_html( $total )
		);
	}

	/**
	 * Ejecuta la devolución pedida desde el listado.
	 *
	 * @return void
	 */
	public function handle_refund_request(): void {
		$pago_id = isset( $_POST['pago'] ) ? absint( wp_unslash( $_POST['pago'] ) ) : 0;

		check_admin_referer( 'convoca_refund_' . $pago_id );

		if ( ! Admin_Record_Actions::user_can() ) {
			wp_die( esc_html__( 'No tienes permiso para devolver pagos.', 'convoca-gateway' ), '', array( 'response' => 403 ) );
		}

		$resultado = Refunds::ejecutar( $pago_id, 0, __( 'Devolución desde el panel', 'convoca-gateway' ) );

		$destino = admin_url( 'admin.php?page=conv-gateway-payments' );

		if ( is_wp_error( $resultado ) ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'convoca_refund' => 'error',
						'convoca_motivo' => rawurlencode( $resultado->get_error_message() ),
					),
					$destino
				)
			);
			exit;
		}

		wp_safe_redirect( add_query_arg( 'convoca_refund', 'ok', $destino ) );
		exit;
	}

	/**
	 * Column renderer.
	 *
	 * @param \WP_Post $item Row item (WP_Post from WP_Query).
	 */
	public function column_cb( $item ): string {
		$meta   = CPT_Pago::get_meta( $item->ID );
		$pedido = (string) ( $meta['order_id'] ?? '' );
		$nombre = '' !== $pedido ? $pedido : '#' . (int) $item->ID;
		/* translators: %s: número de pedido del pago. */
		$etiqueta = sprintf( __( 'Seleccionar pago %s', 'convoca-gateway' ), $nombre );
		return sprintf( '<input type="checkbox" name="pago[]" value="%s" aria-label="%s" />', $item->ID, esc_attr( $etiqueta ) );
	}

	/**
	 * Column renderer.
	 *
	 * @param \WP_Post $item Row item (WP_Post from WP_Query).
	 */
	public function column_order_id( $item ): string {
		$meta = CPT_Pago::get_meta( $item->ID );
		$url  = admin_url( 'admin.php?page=conv-gateway-payments-detail&id=' . $item->ID );

		$actions = array(
			'view' => sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Ver detalle', 'convoca-gateway' ) ),
		);

		if ( $meta['origin'] === 'enroll' && $meta['origin_id'] ) {
			$insc_url          = admin_url( 'admin.php?page=convoca-core-enroll&inscripcion_id=' . (int) $meta['origin_id'] );
			$actions['origin'] = sprintf( '<a href="%s" target="_blank">%s</a>', esc_url( $insc_url ), esc_html__( 'Ver inscripción', 'convoca-gateway' ) );
		}
		if ( $meta['origin'] === 'members' && $meta['origin_id'] ) {
			$member_url        = admin_url( 'admin.php?page=conv-members&member_id=' . (int) $meta['origin_id'] );
			$actions['origin'] = sprintf( '<a href="%s" target="_blank">%s</a>', esc_url( $member_url ), esc_html__( 'Ver miembro', 'convoca-gateway' ) );
		}

		if ( Admin_Record_Actions::user_can() ) {
			$actions['delete'] = sprintf(
				'<a href="%s" class="submitdelete" aria-label="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=conv-gateway-payments&action=delete&id=' . $item->ID ) ),
				esc_attr__( 'Eliminar este pago', 'convoca-gateway' ),
				esc_html__( 'Eliminar', 'convoca-gateway' )
			);
		}

		return sprintf( '<strong><a href="%s">%s</a></strong> %s', esc_url( $url ), esc_html( $meta['order_id'] ), $this->row_actions( $actions ) );
	}

	/**
	 * Column renderer.
	 *
	 * @param \WP_Post $item Row item (WP_Post from WP_Query).
	 */
	public function column_amount( $item ): string {
		$meta = CPT_Pago::get_meta( $item->ID );

		// Un enlace de donativo no tiene importe: lo pone quien aporta.
		if ( ! empty( $meta['open_amount'] ) ) {
			return esc_html__( 'Importe libre', 'convoca-gateway' );
		}

		return CPT_Pago::format_amount( (int) ( $meta['amount_cents'] ?? 0 ) );
	}

	/**
	 * Column renderer.
	 *
	 * @param \WP_Post $item Row item (WP_Post from WP_Query).
	 */
	public function column_method( $item ): string {
		$meta = CPT_Pago::get_meta( $item->ID );
		return CPT_Pago::method_label( (string) $meta['method'] );
	}

	/**
	 * Column renderer.
	 *
	 * @param \WP_Post $item Row item (WP_Post from WP_Query).
	 */
	public function column_status( $item ): string {
		$meta = CPT_Pago::get_meta( $item->ID );
		return CPT_Pago::badge( $meta['status'] );
	}

	/**
	 * Column renderer.
	 *
	 * @param \WP_Post $item Row item (WP_Post from WP_Query).
	 */
	public function column_origin( $item ): string {
		$meta = CPT_Pago::get_meta( $item->ID );
		return CPT_Pago::origin_label( (string) $meta['origin'] );
	}

	/**
	 * Column renderer.
	 *
	 * @param \WP_Post $item Row item (WP_Post from WP_Query).
	 */
	public function column_date( $item ): string {
		$meta = CPT_Pago::get_meta( $item->ID );
		return esc_html( $meta['created_at'] );
	}

	public function render_page(): void {

		Admin_Payments_Detail::aviso_devolucion();

		// Borrado: la acción (de fila o en bloque) lleva a la pantalla de confirmación.
		$borrado = Admin_Record_Actions::pending_action();
		if ( 'convoca_delete' === $borrado || ( isset( $_GET['action'] ) && 'delete' === $_GET['action'] ) ) {
			Admin_Record_Actions::render_confirm( 'pago', Admin_Record_Actions::requested_ids( 'pago' ) );
			return;
		}

		if ( isset( $_GET['action'] ) && 'view' === $_GET['action'] || isset( $_GET['page'] ) && 'conv-gateway-payments-detail' === $_GET['page'] ) {
			$this->render_detail();
			return;
		}

		$this->prepare_items();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Pagos Convoca', 'convoca-gateway' ); ?></h1>
			<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=conv-gateway-payments&action=export_csv' ), 'convoca_gateway_export_csv' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Exportar a CSV', 'convoca-gateway' ); ?></a>
			<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=convoca_gateway_export_payments_pdf' ), 'convoca_gateway_export_payments_pdf' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Exportar PDF', 'convoca-gateway' ); ?></a>
			<hr class="wp-header-end">

			<?php Admin_Record_Actions::maybe_notice( 'pago' ); ?>

			<form method="get">
				<input type="hidden" name="page" value="conv-gateway-payments">
				<?php
				$this->search_box( __( 'Buscar pedido', 'convoca-gateway' ), 'search_id' );
				$this->display();
				?>
			</form>
		</div>
		<?php
	}

	/* ── Detail View ───────────────────────────────── */

	public function render_detail(): void {
		$id = (int) ( wp_unslash( $_GET['id'] ?? 0 ) );
		if ( ! $id || 'pago' !== get_post_type( $id ) ) {
			wp_die(
				esc_html__( 'Pago no encontrado.', 'convoca-gateway' ),
				esc_html__( 'Pago no encontrado', 'convoca-gateway' ),
				array( 'response' => 404 )
			);
		}

		$meta = CPT_Pago::get_meta( $id );

		$logs = \Convoca\Core\Logger::get_logs(
			array(
				'object_id' => $id,
				'limit'     => 50,
			)
		) ?: array();

		$this->handle_detail_actions( $id, $meta );

		( new Admin_Payments_Detail() )->render( $id, $meta, $logs );
	}

	/**
	 * Prepara el detalle antes de que WordPress imprima la cabecera (#116).
	 *
	 * `wp-admin/admin-header.php` ya ha impreso `<title>` cuando corre el callback de la
	 * página: el filtro `admin_title` enganchado dentro de `render_detail()` llegaba tarde y
	 * la pestaña salía con el título genérico. Aquí, en `admin_init`, el filtro se engancha a
	 * tiempo y un id inválido se corta con `wp_die` y estado 404 real, con su título propio.
	 *
	 * @return void
	 */
	public function preparar_detalle(): void {
		if ( ! $this->es_pantalla_de_detalle() ) {
			return;
		}

		$id = (int) ( wp_unslash( $_GET['id'] ?? 0 ) );
		if ( ! $id || 'pago' !== get_post_type( $id ) ) {
			wp_die(
				esc_html__( 'Pago no encontrado.', 'convoca-gateway' ),
				esc_html__( 'Pago no encontrado', 'convoca-gateway' ),
				array( 'response' => 404 )
			);
		}

		$meta             = CPT_Pago::get_meta( $id );
		$titulo_documento = sprintf( __( 'Pago %s', 'convoca-gateway' ), (string) ( $meta['order_id'] ?? '' ) );

		add_filter(
			'admin_title',
			static function ( $admin_title, $title = '' ) use ( $titulo_documento ) {
				$sitio = (string) get_bloginfo( 'name', 'display' );

				return '' !== $sitio ? $titulo_documento . ' ‹ ' . $sitio : $titulo_documento;
			},
			10,
			2
		);
	}

	/**
	 * ¿La petición actual es la ficha de un pago?
	 *
	 * @return bool
	 */
	private function es_pantalla_de_detalle(): bool {
		$pagina = isset( $_GET['page'] ) ? (string) wp_unslash( $_GET['page'] ) : '';

		if ( 'conv-gateway-payments-detail' === $pagina ) {
			return true;
		}

		return 'conv-gateway-payments' === $pagina && isset( $_GET['action'] ) && 'view' === $_GET['action'];
	}

	/**
	 * Reenvía el correo de confirmación y dice si salió (#95).
	 *
	 * @param int $id Pago.
	 * @return void
	 */
	private function accion_reenviar_email( int $id ): void {
		$reenviado = (bool) apply_filters( 'convoca_gateway_resend_email', false, $id );
		if ( $reenviado ) {
			$correo = (string) get_post_meta( $id, '_convoca_payer_email', true );
			/* translators: %s: email address. */
			echo '<div class="updated"><p>' . esc_html( sprintf( __( 'Email de confirmación reenviado a %s.', 'convoca-gateway' ), $correo ) ) . '</p></div>';
			return;
		}
		echo '<div class="error"><p>' . esc_html__( 'No se pudo reenviar el email de confirmación: el pago no está completado, no tiene correo del pagador o el envío ha fallado.', 'convoca-gateway' ) . '</p></div>';
	}

	/**
	 * Las cuatro acciones de la ficha: reenvío, devolución, pago manual y donación.
	 *
	 * Estaban dentro de `render_detail()` y le daban complejidad 26; aquí cada una es una rama
	 * corta y la ficha se queda en pintar.
	 *
	 * @param int                 $id   Pago.
	 * @param array<string,mixed> $meta Metadatos, que se refrescan si alguna acción cambia algo.
	 * @return void
	 */
	private function handle_detail_actions( int $id, array &$meta ): void {
		// Cualquier acción de la ficha mueve el libro de caja: exige gestión, no solo lectura (#22).
		$acciones = array( 'convoca_gateway_resend_email', 'convoca_gateway_refund_payment', 'convoca_gateway_mark_paid', 'convoca_gateway_toggle_donacion' );
		$intento  = array_intersect_key( $_POST, array_flip( $acciones ) );
		if ( ! empty( $intento ) && ! Admin_Record_Actions::user_can() ) {
			wp_die( esc_html__( 'No tienes permiso para modificar pagos.', 'convoca-gateway' ), '', array( 'response' => 403 ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- cada rama verifica su nonce con check_admin_referer().
		if ( isset( $_POST['convoca_gateway_resend_email'] ) && check_admin_referer( 'convoca_gateway_resend_' . $id ) ) {
			$this->accion_reenviar_email( $id );
		}

		if ( isset( $_POST['convoca_gateway_refund_payment'] ) && check_admin_referer( 'convoca_gateway_refund_' . $id ) ) {
			$devolucion = $this->handle_refund( $id );

			if ( is_wp_error( $devolucion ) ) {
				echo '<div class="error"><p>' . esc_html__( 'No se pudo devolver: ', 'convoca-gateway' ) . esc_html( $devolucion->get_error_message() ) . '</p></div>';
			} else {
				echo '<div class="updated"><p>' . esc_html__( 'Devolución ejecutada.', 'convoca-gateway' ) . '</p></div>';
			}

			$meta = CPT_Pago::get_meta( $id );
		}

		if ( isset( $_POST['convoca_gateway_mark_paid'] ) && check_admin_referer( 'convoca_gateway_mark_paid_' . $id ) ) {
			$marcado = $this->handle_manual_paid( $id );

			if ( is_wp_error( $marcado ) ) {
				echo '<div class="error"><p>' . esc_html( $marcado->get_error_message() ) . '</p></div>';
			} else {
				echo '<div class="updated"><p>' . esc_html__( 'Pago marcado como PAGADO manualmente.', 'convoca-gateway' ) . '</p></div>';
			}

			$meta = CPT_Pago::get_meta( $id );
		}

		if ( isset( $_POST['convoca_gateway_toggle_donacion'] ) && check_admin_referer( 'convoca_gateway_donacion_' . $id ) ) {
			$this->handle_toggle_donacion( $id );
			echo '<div class="updated"><p>' . esc_html__( 'Marcador de donación actualizado.', 'convoca-gateway' ) . '</p></div>';
			$meta = CPT_Pago::get_meta( $id );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/* ── CSV Export ───────────────────────────────── */

	/**
	 * Condición meta_query que excluye las plantillas de enlace del listado y la exportación.
	 *
	 * @return array<int|string, mixed>
	 */
	private static function condicion_sin_enlaces(): array {
		return array(
			'relation' => 'OR',
			array(
				'key'     => '_convoca_origin',
				'value'   => 'link_payment',
				'compare' => '!=',
			),
			array(
				'key'     => '_convoca_origin',
				'compare' => 'NOT EXISTS',
			),
		);
	}

	/**
	 * Build WP_Query args for export (CSV/PDF), respecting list filters.
	 *
	 * @return array<string, mixed>
	 */
	private function build_export_query_args(): array {
		$get_data = wp_unslash( $_GET );
		$orderby  = $get_data['orderby'] ?? 'date';
		$order    = $get_data['order'] ?? 'desc';
		$search   = $get_data['s'] ?? '';

		$args = array(
			'post_type'   => 'pago',
			'post_status' => 'publish',
			'orderby'     => 'meta_value',
			'meta_key'    => '_convoca_created_at',
			'order'       => $order,
			// La exportación ve lo mismo que el listado: los enlaces son plantillas, no cobros.
			'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- filtro acotado por el listado.
				'convoca_sin_enlaces' => self::condicion_sin_enlaces(),
			),
		);

		// Search by order_id.
		if ( ! empty( $search ) ) {
			$args['meta_query'][] = array(
				'key'     => '_convoca_order_id',
				'value'   => $search,
				'compare' => 'LIKE',
			);
		}

		// Filters from GET.
		foreach ( array( 'status', 'method', 'origin' ) as $key ) {
			if ( ! empty( $get_data[ $key . '_filter' ] ) ) {
				$args['meta_query'][] = array(
					'key'   => '_convoca_' . $key,
					'value' => sanitize_text_field( $get_data[ $key . '_filter' ] ),
				);
			}
		}

		$rango = Payment_Date_Filter::meta( $get_data );
		if ( $rango ) {
			$args['meta_query'][] = $rango;
		}

		return $args;
	}

	/**
	 * Mark payment as refunded.
	 */
	/**
	 * Devuelve el pago por el TPV.
	 *
	 * @param int $id Pago.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function handle_refund( int $id ): array|\WP_Error {
		// Marcar «reembolsado» sin mover el dinero dejaba un pago que decía devuelto y seguía cobrado.
		// Ahora se devuelve de verdad por el TPV.
		return Refunds::ejecutar( $id, 0, __( 'Devolución desde el detalle del pago', 'convoca-gateway' ) );
	}

	/**
	 * Mark payment as paid manually.
	 */
	private function handle_manual_paid( int $id ): true|\WP_Error {
		// Solo desde un pago que aún espera cobro. Antes se podía pulsar en cualquier cosa que no
		// estuviera `paid` —reembolsado, parcialmente reembolsado, fallido— y dejaba un pago
		// reembolsado como cobrado, con `_convoca_refunded_cents` intacto, y volvía a disparar los
		// hooks de pago completado (gateway#76).
		$estado = (string) get_post_meta( $id, '_convoca_status', true );

		if ( 'pending' !== $estado && 'failed' !== $estado ) {
			return new \WP_Error(
				'estado_no_permitido',
				sprintf(
					/* translators: %s: estado actual del pago */
					__( 'No se puede marcar como pagado un pago en estado «%s». Solo desde pendiente o fallido.', 'convoca-gateway' ),
					'' === $estado ? __( 'desconocido', 'convoca-gateway' ) : $estado
				)
			);
		}

		update_post_meta( $id, '_convoca_status', 'paid' );
		update_post_meta( $id, '_convoca_paid_at', current_time( 'mysql' ) );
		delete_transient( 'convoca_gateway_dashboard_stats' );

		\Convoca\Core\Logger::log(
			__( 'Pago marcado como PAGADO manualmente.', 'convoca-gateway' ),
			'info',
			'Gateway/ManualPaid',
			$id
		);

		$meta = CPT_Pago::get_meta( $id );
		\Convoca\Core\Utils::do_action( 'convoca_gateway_payment_completed', 'convoca_payment_completed', $id, $meta['origin'], (int) $meta['origin_id'], $meta );

		return true;
	}

	/**
	 * Toggle the donation flag on a payment (D24).
	 */
	private function handle_toggle_donacion( int $id ): void {
		$is_donation = isset( $_POST['convoca_gateway_es_donacion'] );
		update_post_meta( $id, '_convoca_es_donacion', $is_donation ? '1' : '0' );

		\Convoca\Core\Logger::log(
			$is_donation ? __( 'Pago marcado como donación.', 'convoca-gateway' ) : __( 'Pago desmarcado como donación.', 'convoca-gateway' ),
			'info',
			'Gateway/Donation',
			$id
		);
	}
}

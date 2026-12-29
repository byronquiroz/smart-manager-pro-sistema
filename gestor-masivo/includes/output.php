<?php
namespace GestorMasivo;

defined( 'ABSPATH' ) || exit;

/** Exportación CSV (manual y programada) y facturas imprimibles. */
class Output {
	public static function hooks() {
		add_action( 'admin_post_gmas_export', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_gmas_invoices', array( __CLASS__, 'invoices' ) );
		add_action( 'gmas_scheduled_export', array( __CLASS__, 'scheduled' ) );
		add_filter(
			'cron_schedules',
			function ( $list ) {
				$list['gmas_monthly'] = array( 'interval' => 30 * DAY_IN_SECONDS, 'display' => 'Cada 30 días' );
				return $list;
			}
		);
	}

	private static function request() {
		check_admin_referer( 'gmas_output' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- JSON validado campo por campo al construir la consulta.
		$data = json_decode( wp_unslash( $_POST['data'] ?? '' ), true );
		if ( ! is_array( $data ) || ! Access::can_open( (string) ( $data['type'] ?? '' ) ) ) {
			wp_die( 'No tiene acceso a este panel.', '', array( 'response' => 403 ) );
		}
		return $data;
	}

	public static function cell( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		$value = (string) $value;
		// Evita que Excel ejecute como fórmula un texto escrito por un cliente.
		return '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) && ! is_numeric( $value ) ? "'" . $value : $value;
	}

	public static function write_csv( $handle, $type, $query, $ids, $keys ) {
		$cols   = Schema::columns( $type );
		$keys   = array_values( array_intersect( $keys ? $keys : array_keys( $cols ), array_keys( $cols ) ) );
		$engine = new Engine( $type );
		fwrite( $handle, "\xEF\xBB\xBF" );
		$head = array( 'ID' );
		foreach ( $keys as $key ) {
			$head[] = $cols[ $key ]['label'];
		}
		fputcsv( $handle, $head, ',', '"', '' );
		$offset = 0;
		$count  = 0;
		do {
			$batch = null !== $ids ? array_slice( $ids, $offset, 200 ) : $query->ids( 200, $offset );
			$offset += 200;
			foreach ( $engine->rows( $batch, $keys ) as $row ) {
				$line = array( $row['id'] );
				foreach ( $keys as $key ) {
					$value = $row[ $key ];
					if ( is_array( $value ) ) {
						$names = array();
						foreach ( $value as $id ) {
							$names[] = html_entity_decode( (string) ( $cols[ $key ]['options'][ $id ] ?? $id ), ENT_QUOTES, 'UTF-8' );
						}
						$value = implode( ' | ', $names );
					}
					$line[] = self::cell( $value );
				}
				fputcsv( $handle, $line, ',', '"', '' );
				++$count;
			}
			self::free_memory();
		} while ( count( $batch ) === 200 );
		return $count;
	}

	private static function free_memory() {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	public static function download() {
		$data = self::request();
		no_time_limit();
		try {
			$ids   = ! empty( $data['ids'] ) ? wp_parse_id_list( $data['ids'] ) : null;
			$query = new Query( $data['type'], $data['query'] ?? array() );
			$query->count(); // Valida los filtros antes de enviar cabeceras.
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( str_replace( ':', '-', $data['type'] ) . '-' . wp_date( 'Y-m-d-His' ) ) . '.csv"' );
		self::write_csv( fopen( 'php://output', 'w' ), $data['type'], $query, $ids, (array) ( $data['cols'] ?? array() ) );
		exit;
	}

	/* ---------- Exportaciones programadas ---------- */

	public static function exports() {
		$list = get_option( 'gmas_exports' );
		return is_array( $list ) ? $list : array();
	}

	public static function save_export( $export ) {
		$list                  = self::exports();
		$list[ $export['id'] ] = $export;
		update_option( 'gmas_exports', $list, false );
		wp_clear_scheduled_hook( 'gmas_scheduled_export', array( $export['id'] ) );
		$first = date_create_immutable( 'today ' . $export['time'], wp_timezone() );
		if ( $first->getTimestamp() <= time() ) {
			$first = $first->modify( '+1 day' );
		}
		wp_schedule_event( $first->getTimestamp(), $export['every'], 'gmas_scheduled_export', array( $export['id'] ) );
	}

	public static function delete_export( $id ) {
		$list = self::exports();
		unset( $list[ $id ] );
		update_option( 'gmas_exports', $list, false );
		wp_clear_scheduled_hook( 'gmas_scheduled_export', array( $id ) );
	}

	public static function scheduled( $id ) {
		$list = self::exports();
		if ( ! isset( $list[ $id ] ) ) {
			return;
		}
		$export   = $list[ $id ];
		$previous = get_current_user_id();
		wp_set_current_user( $export['user_id'] );
		Schema::flush();
		$result = 'Sin acceso al panel';
		if ( Access::can_open( $export['type'] ) ) {
			// El archivo contiene datos personales: vive en la carpeta temporal del sistema y se borra al enviarlo.
			$dir  = get_temp_dir() . 'gmas-' . wp_generate_password( 20, false );
			$file = $dir . '/' . sanitize_file_name( $export['name'] . '-' . wp_date( 'Y-m-d' ) ) . '.csv';
			try {
				mkdir( $dir, 0700 );
				$handle = fopen( $file, 'w' );
				$count  = self::write_csv( $handle, $export['type'], new Query( $export['type'], $export['query'] ), null, $export['cols'] );
				fclose( $handle );
				$sent   = wp_mail( $export['email'], '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $export['name'], "Exportación programada: {$count} registros.", '', array( $file ) );
				$result = $sent ? "Enviado ({$count} registros)" : 'Error: el correo no se pudo enviar';
			} catch ( \Throwable $e ) {
				$result = 'Error: ' . $e->getMessage();
			}
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir );
			}
		}
		wp_set_current_user( $previous );
		Schema::flush();
		$list = self::exports();
		if ( isset( $list[ $id ] ) ) {
			$list[ $id ]['last'] = wp_date( 'Y-m-d H:i' ) . ' — ' . $result;
			update_option( 'gmas_exports', $list, false );
		}
	}

	/* ---------- Facturas ---------- */

	public static function invoice_settings() {
		return wp_parse_args(
			get_option( 'gmas_invoice', array() ),
			array( 'title' => 'Factura', 'company' => get_bloginfo( 'name' ), 'tax_id' => '', 'logo' => '', 'footer' => 'Gracias por su compra.' )
		);
	}

	public static function invoices() {
		$data = self::request();
		if ( 'shop_order' !== $data['type'] ) {
			wp_die( 'Solo se imprimen facturas de pedidos.' );
		}
		$query  = new Query( 'shop_order', $data['query'] ?? array() );
		$ids    = ! empty( $data['ids'] ) ? wp_parse_id_list( $data['ids'] ) : $query->ids( 500 );
		$orders = array_filter( array_map( 'wc_get_order', array_slice( $ids, 0, 500 ) ) );
		$set    = self::invoice_settings();
		$store  = array_filter( array( get_option( 'woocommerce_store_address' ), get_option( 'woocommerce_store_address_2' ), trim( get_option( 'woocommerce_store_postcode' ) . ' ' . get_option( 'woocommerce_store_city' ) ) ) );
		nocache_headers();
		include GMAS_DIR . 'includes/invoice-template.php';
		exit;
	}
}

function no_time_limit() {
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 ); // phpcs:ignore
	}
}

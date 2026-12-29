<?php
/**
 * Plugin Name: Gestor Masivo para WooCommerce
 * Description: Planilla tipo Excel para administrar productos, pedidos, cupones, usuarios, entradas, medios y taxonomías: edición en línea y masiva, búsqueda avanzada, vistas, tareas con deshacer, CSV y facturas.
 * Version: 1.0.3
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: gestor-masivo
 * WC requires at least: 8.2
 */

namespace GestorMasivo;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.3';
define( 'GMAS_FILE', __FILE__ );
define( 'GMAS_DIR', plugin_dir_path( __FILE__ ) );

foreach ( array( 'access', 'schema', 'query', 'engine', 'tasks', 'output', 'rest', 'admin' ) as $gmas_file ) {
	require_once GMAS_DIR . 'includes/' . $gmas_file . '.php';
}

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

register_activation_hook( __FILE__, array( Tasks::class, 'install' ) );
register_deactivation_hook(
	__FILE__,
	function () {
		wp_unschedule_hook( 'gmas_run_task' );
		wp_unschedule_hook( 'gmas_scheduled_export' );
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'gmas_db_version' ) !== VERSION ) {
			Tasks::install();
		}
		Tasks::hooks();
		Output::hooks();
		Rest::hooks();
		Admin::hooks();
	}
);

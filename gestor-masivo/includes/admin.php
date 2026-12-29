<?php
namespace GestorMasivo;

defined( 'ABSPATH' ) || exit;

class Admin {
	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'bar' ), 80 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function menu() {
		if ( Rest::panels() ) {
			add_menu_page( 'Gestor Masivo', 'Gestor Masivo', 'read', 'gestor-masivo', array( __CLASS__, 'page' ), 'dashicons-editor-table', 56 );
		}
	}

	/** Acceso en la barra superior, en el escritorio y en la web, solo para quien puede abrir algún panel. */
	public static function bar( $bar ) {
		$panels = is_user_logged_in() ? Rest::panels() : array();
		if ( ! $panels ) {
			return;
		}
		$url = admin_url( 'admin.php?page=gestor-masivo' );
		// El estilo en línea evita cargar una hoja de estilos en toda la web; en móvil WordPress solo muestra sus propios accesos.
		$style = '<style>#wpadminbar #wp-admin-bar-gestor-masivo>.ab-item:before{content:"\\f535";top:2px}@media(max-width:782px){#wpadminbar li#wp-admin-bar-gestor-masivo{display:block}#wpadminbar #wp-admin-bar-gestor-masivo>.ab-item{width:52px;padding:0;overflow:hidden;text-indent:100%;white-space:nowrap;position:relative}#wpadminbar #wp-admin-bar-gestor-masivo>.ab-item:before{position:absolute;inset:0;margin:0;text-indent:0;text-align:center;font:32px/46px dashicons}}</style>';
		$bar->add_node( array( 'id' => 'gestor-masivo', 'title' => 'Gestor Masivo', 'href' => $url, 'meta' => array( 'html' => $style ) ) );
		foreach ( array( 'product', 'shop_order', 'shop_coupon', 'user' ) as $type ) {
			if ( isset( $panels[ $type ] ) ) {
				$bar->add_node( array( 'parent' => 'gestor-masivo', 'id' => 'gestor-masivo-' . $type, 'title' => esc_html( $panels[ $type ] ), 'href' => add_query_arg( 'panel', $type, $url ) ) );
			}
		}
	}

	public static function page() {
		echo '<div id="gmas-app"><p class="gmas-boot">Cargando el gestor…</p></div>';
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_gestor-masivo' !== $hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'gestor-masivo', plugins_url( 'assets/app.css', GMAS_FILE ), array(), (string) filemtime( GMAS_DIR . 'assets/app.css' ) );
		wp_enqueue_script( 'gestor-masivo', plugins_url( 'assets/app.js', GMAS_FILE ), array( 'wp-api-fetch' ), (string) filemtime( GMAS_DIR . 'assets/app.js' ), true );
		wp_add_inline_script(
			'gestor-masivo',
			'window.GMAS=' . wp_json_encode(
				array(
					'ns'     => Rest::NS,
					'panels' => Rest::panels(),
					'admin'  => current_user_can( 'manage_options' ),
					'post'   => admin_url( 'admin-post.php' ),
					'nonce'  => wp_create_nonce( 'gmas_output' ),
					'user'   => get_current_user_id(),
					'email'  => wp_get_current_user()->user_email,
				),
				JSON_HEX_TAG
			) . ';',
			'before'
		);
	}
}

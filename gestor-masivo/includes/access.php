<?php
namespace GestorMasivo;

defined( 'ABSPATH' ) || exit;

/**
 * Quién puede abrir cada panel. Los permisos del plugin solo restringen: el usuario
 * siempre necesita además las capacidades nativas de WordPress/WooCommerce.
 */
class Access {
	const DEFAULTS = array(
		'shop_manager' => array( 'product', 'shop_order', 'shop_coupon', 'tax:product_cat', 'tax:product_tag' ),
		'editor'       => array( 'post', 'page' ),
	);

	public static function rules() {
		$rules = get_option( 'gmas_access' );
		return is_array( $rules ) ? $rules : array( 'roles' => self::DEFAULTS, 'emails' => array() );
	}

	public static function can_open( $type ) {
		$user = wp_get_current_user();
		if ( ! $user->exists() || ! self::native_cap( $type ) ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$rules = self::rules();
		foreach ( (array) $user->roles as $role ) {
			if ( in_array( $type, $rules['roles'][ $role ] ?? array(), true ) ) {
				return true;
			}
		}
		return in_array( $type, $rules['emails'][ strtolower( $user->user_email ) ] ?? array(), true );
	}

	private static function native_cap( $type ) {
		if ( 'user' === $type ) {
			return current_user_can( 'list_users' ) && current_user_can( 'edit_users' );
		}
		if ( 0 === strpos( $type, 'tax:' ) ) {
			$tax = get_taxonomy( substr( $type, 4 ) );
			return $tax && current_user_can( $tax->cap->manage_terms );
		}
		$object = get_post_type_object( $type );
		return $object && current_user_can( $object->cap->edit_others_posts );
	}
}

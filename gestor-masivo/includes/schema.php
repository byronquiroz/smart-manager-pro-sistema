<?php
namespace GestorMasivo;

defined( 'ABSPATH' ) || exit;

/** Describe los paneles y las columnas de cada uno. */
class Schema {
	private static $cache = array();

	/** Tipos con lógica interna de WordPress/WooCommerce que no se deben tratar como entradas genéricas. */
	const HIDDEN = array( 'product_variation', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription', 'scheduled-action' );

	public static function types() {
		$types = array();
		if ( class_exists( 'WooCommerce' ) ) {
			$types['product']     = array( 'label' => 'Productos', 'engine' => 'product' );
			$types['shop_order']  = array( 'label' => 'Pedidos', 'engine' => 'order' );
			$types['shop_coupon'] = array( 'label' => 'Cupones', 'engine' => 'coupon' );
		}
		$types['user'] = array( 'label' => class_exists( 'WooCommerce' ) ? 'Clientes y usuarios' : 'Usuarios', 'engine' => 'user' );
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $name => $object ) {
			if ( isset( $types[ $name ] ) || in_array( $name, self::HIDDEN, true ) || 0 === strpos( $name, 'wp_' ) ) {
				continue;
			}
			$types[ $name ] = array( 'label' => $object->labels->name, 'engine' => 'post' );
		}
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $name => $tax ) {
			if ( 0 !== strpos( $name, 'wp_' ) ) {
				$types[ 'tax:' . $name ] = array( 'label' => $tax->labels->name, 'engine' => 'term' );
			}
		}
		return $types;
	}

	public static function hpos() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/** Columnas indexadas por clave, o array vacío si el tipo no existe. */
	public static function columns( $type ) {
		if ( isset( self::$cache[ $type ] ) ) {
			return self::$cache[ $type ];
		}
		$types = self::types();
		if ( ! isset( $types[ $type ] ) ) {
			return array();
		}
		$method = $types[ $type ]['engine'] . '_columns';
		$out    = array();
		foreach ( self::$method( $type ) as $key => $col ) {
			$out[ $key ] = array_merge(
				array(
					'key'     => $key,
					'type'    => 'text',
					'src'     => null,
					'edit'    => true,
					'show'    => false,
					'width'   => 140,
					'options' => null,
				),
				$col
			);
		}
		self::$cache[ $type ] = apply_filters( 'gmas_columns', $out, $type );
		return self::$cache[ $type ];
	}

	public static function flush() {
		self::$cache = array();
	}

	/** Versión para el navegador (sin detalles de SQL). */
	public static function for_client( $type ) {
		$list = array();
		foreach ( self::columns( $type ) as $col ) {
			$options = null;
			if ( null !== $col['options'] ) {
				$options = array();
				foreach ( $col['options'] as $value => $label ) {
					$options[] = array( (string) $value, html_entity_decode( (string) $label, ENT_QUOTES, 'UTF-8' ) );
				}
			}
			$list[] = array(
				'key'     => $col['key'],
				'label'   => $col['label'],
				'type'    => $col['type'],
				'edit'    => $col['edit'],
				'show'    => $col['show'],
				'width'   => $col['width'],
				'filter'  => null !== $col['src'],
				'sort'    => null !== $col['src'] && 'multi' !== $col['type'],
				'options' => $options,
			);
		}
		return $list;
	}

	private static function c( $label, $type, $src, $extra = array() ) {
		return array_merge( array( 'label' => $label, 'type' => $type, 'src' => $src ), $extra );
	}

	private static function terms( $taxonomy, $path = true ) {
		$terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 5000, 'orderby' => 'name' ) );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$by_id = array();
		foreach ( $terms as $term ) {
			$by_id[ $term->term_id ] = $term;
		}
		$out = array();
		foreach ( $by_id as $id => $term ) {
			$name   = $term->name;
			$parent = $term->parent;
			$guard  = 0;
			while ( $path && $parent && isset( $by_id[ $parent ] ) && $guard++ < 10 ) {
				$name   = $by_id[ $parent ]->name . ' > ' . $name;
				$parent = $by_id[ $parent ]->parent;
			}
			$out[ $id ] = $name;
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		return $out;
	}

	private static function product_columns() {
		$ro     = array( 'edit' => false );
		$show   = array( 'show' => true );
		$num    = array( 'show' => true, 'width' => 110 );
		$tax    = array( '' => 'Estándar' );
		foreach ( \WC_Tax::get_tax_class_slugs() as $slug ) {
			$tax[ $slug ] = $slug;
		}
		$cols = array(
			'image_id'           => self::c( 'Imagen', 'image', array( 'meta', '_thumbnail_id' ), array( 'show' => true, 'width' => 70 ) ),
			'name'               => self::c( 'Nombre', 'text', array( 'col', 'post_title' ), array( 'show' => true, 'width' => 260 ) ),
			'description'        => self::c( 'Descripción', 'longtext', array( 'col', 'post_content' ), array( 'show' => true, 'width' => 260 ) ),
			'type'               => self::c( 'Tipo', 'select', array( 'product_type' ), array( 'edit' => false, 'show' => true, 'width' => 100, 'options' => wc_get_product_types() + array( 'variation' => 'Variación' ) ) ),
			'sku'                => self::c( 'SKU', 'text', array( 'meta', '_sku' ), $show ),
			'regular_price'      => self::c( 'Precio normal', 'number', array( 'meta', '_regular_price' ), $num ),
			'sale_price'         => self::c( 'Precio rebajado', 'number', array( 'meta', '_sale_price' ), $num ),
			'date_on_sale_from'  => self::c( 'Rebaja desde', 'date', array( 'meta', '_sale_price_dates_from' ), array( 'dt' => 'ts' ) ),
			'date_on_sale_to'    => self::c( 'Rebaja hasta', 'date', array( 'meta', '_sale_price_dates_to' ), array( 'dt' => 'ts' ) ),
			'manage_stock'       => self::c( 'Gestionar stock', 'bool', array( 'meta', '_manage_stock' ), array( 'store' => 'yesno', 'show' => true, 'width' => 110 ) ),
			'stock_quantity'     => self::c( 'Stock', 'number', array( 'meta', '_stock' ), array( 'show' => true, 'width' => 90 ) ),
			'stock_status'       => self::c( 'Estado de stock', 'select', array( 'meta', '_stock_status' ), array( 'show' => true, 'options' => wc_get_product_stock_status_options() ) ),
			'backorders'         => self::c( 'Reservas', 'select', array( 'meta', '_backorders' ), array( 'options' => wc_get_product_backorder_options() ) ),
			'low_stock_amount'   => self::c( 'Umbral stock bajo', 'number', array( 'meta', '_low_stock_amount' ) ),
			'category_ids'       => self::c( 'Categorías', 'multi', array( 'tax', 'product_cat' ), array( 'show' => true, 'width' => 200, 'options' => self::terms( 'product_cat' ) ) ),
			'tag_ids'            => self::c( 'Etiquetas', 'multi', array( 'tax', 'product_tag' ), array( 'width' => 180, 'options' => self::terms( 'product_tag' ) ) ),
			'attributes'         => self::c( 'Atributos', 'text', null, array( 'edit' => false, 'show' => true, 'width' => 200 ) ),
			'status'             => self::c( 'Estado', 'select', array( 'col', 'post_status' ), array( 'show' => true, 'width' => 110, 'options' => get_post_statuses() ) ),
			'catalog_visibility' => self::c( 'Visibilidad', 'select', null, array( 'options' => wc_get_product_visibility_options() ) ),
			'featured'           => self::c( 'Destacado', 'bool', array( 'flag', 'product_visibility', 'featured' ), array( 'store' => 'int' ) ),
			'short_description'  => self::c( 'Descripción corta', 'longtext', array( 'col', 'post_excerpt' ), array( 'width' => 220 ) ),
			'weight'             => self::c( 'Peso', 'number', array( 'meta', '_weight' ) ),
			'length'             => self::c( 'Largo', 'number', array( 'meta', '_length' ) ),
			'width'              => self::c( 'Ancho', 'number', array( 'meta', '_width' ) ),
			'height'             => self::c( 'Alto', 'number', array( 'meta', '_height' ) ),
			'shipping_class_id'  => self::c( 'Clase de envío', 'select', array( 'term_id', 'product_shipping_class' ), array( 'options' => array( '0' => '—' ) + self::terms( 'product_shipping_class' ) ) ),
			'tax_status'         => self::c( 'Estado de impuesto', 'select', array( 'meta', '_tax_status' ), array( 'options' => array( 'taxable' => 'Imponible', 'shipping' => 'Solo envío', 'none' => 'Ninguno' ) ) ),
			'tax_class'          => self::c( 'Clase de impuesto', 'select', array( 'meta', '_tax_class' ), array( 'options' => $tax ) ),
			'virtual'            => self::c( 'Virtual', 'bool', array( 'meta', '_virtual' ), array( 'store' => 'yesno' ) ),
			'downloadable'       => self::c( 'Descargable', 'bool', array( 'meta', '_downloadable' ), array( 'store' => 'yesno' ) ),
			'sold_individually'  => self::c( 'Venta individual', 'bool', array( 'meta', '_sold_individually' ), array( 'store' => 'yesno' ) ),
			'reviews_allowed'    => self::c( 'Valoraciones', 'bool', array( 'col', 'comment_status' ), array( 'store' => 'openclosed' ) ),
			'global_unique_id'   => self::c( 'GTIN / EAN', 'text', array( 'meta', '_global_unique_id' ) ),
			'purchase_note'      => self::c( 'Nota de compra', 'longtext', array( 'meta', '_purchase_note' ) ),
			'menu_order'         => self::c( 'Orden', 'number', array( 'col', 'menu_order' ) ),
			'slug'               => self::c( 'Slug', 'text', array( 'col', 'post_name' ) ),
			'total_sales'        => self::c( 'Ventas totales', 'number', array( 'meta', 'total_sales' ), $ro ),
			'date_created'       => self::c( 'Creado', 'datetime', array( 'col', 'post_date' ), array( 'dt' => 'local' ) ),
			'parent_id'          => self::c( 'ID padre', 'number', array( 'col', 'post_parent' ), $ro ),
		);
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			$name = wc_attribute_taxonomy_name( $attribute->attribute_name );
			$cols[ 'attr:' . $name ] = self::c( 'Atributo: ' . $attribute->attribute_label, 'multi', array( 'tax', $name ), array( 'width' => 170, 'options' => self::terms( $name ) ) );
		}
		$skip = array( '_price', '_product_attributes', '_product_image_gallery', '_edit_lock', '_edit_last', '_product_version', '_wc_average_rating', '_wc_review_count', '_wc_rating_count', '_default_attributes', '_children', '_upsell_ids', '_crosssell_ids', '_downloadable_files', '_download_limit', '_download_expiry', '_product_url', '_button_text', '_variation_description', '_cogs_total_value' );
		return $cols + self::meta_columns( array( 'product', 'product_variation' ), $cols, $skip );
	}

	private static function order_columns() {
		$hpos = self::hpos();
		$src  = function ( $hpos_src, $legacy ) use ( $hpos ) {
			return $hpos ? $hpos_src : $legacy;
		};
		$gateways = array();
		foreach ( WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array() as $id => $gateway ) {
			$gateways[ $id ] = $gateway->get_method_title() ? $gateway->get_method_title() : $id;
		}
		$ro   = array( 'edit' => false );
		$cols = array(
			'status'               => self::c( 'Estado', 'select', $src( array( 'col', 'status' ), array( 'col', 'post_status' ) ), array( 'show' => true, 'width' => 150, 'options' => wc_get_order_statuses() ) ),
			'date_created'         => self::c( 'Fecha', 'datetime', $src( array( 'col', 'date_created_gmt' ), array( 'col', 'post_date' ) ), array( 'show' => true, 'width' => 150, 'dt' => $hpos ? 'gmt' : 'local' ) ),
			'billing_first_name'   => null,
			'billing_last_name'    => null,
			'items'                => self::c( 'Artículos', 'text', null, array( 'edit' => false, 'show' => true, 'width' => 260 ) ),
			'total'                => self::c( 'Total', 'number', $src( array( 'col', 'total_amount' ), array( 'meta', '_order_total' ) ), array( 'edit' => false, 'show' => true, 'width' => 100 ) ),
			'currency'             => self::c( 'Moneda', 'select', $src( array( 'col', 'currency' ), array( 'meta', '_order_currency' ) ), array( 'options' => get_woocommerce_currencies() ) ),
			'shipping_total'       => self::c( 'Costo envío', 'number', $src( array( 'op', 'shipping_total_amount' ), array( 'meta', '_order_shipping' ) ), $ro ),
			'discount_total'       => self::c( 'Descuento', 'number', $src( array( 'op', 'discount_total_amount' ), array( 'meta', '_cart_discount' ) ), $ro ),
			'total_tax'            => self::c( 'Impuestos', 'number', $src( array( 'col', 'tax_amount' ), array( 'meta', '_order_tax' ) ), array( 'edit' => false ) + ( $hpos ? array() : array( 'src' => null ) ) ),
			'coupons'              => self::c( 'Cupones usados', 'text', null, $ro ),
			'shipping_method'      => self::c( 'Método de envío', 'text', null, $ro ),
			'payment_method'       => self::c( 'Método de pago', 'select', $src( array( 'col', 'payment_method' ), array( 'meta', '_payment_method' ) ), array( 'options' => array( '' => '—' ) + $gateways ) ),
			'payment_method_title' => self::c( 'Título del pago', 'text', $src( array( 'col', 'payment_method_title' ), array( 'meta', '_payment_method_title' ) ) ),
			'transaction_id'       => self::c( 'ID transacción', 'text', $src( array( 'col', 'transaction_id' ), array( 'meta', '_transaction_id' ) ) ),
			'customer_id'          => self::c( 'ID cliente', 'number', $src( array( 'col', 'customer_id' ), array( 'meta', '_customer_user' ) ) ),
			'customer_note'        => self::c( 'Nota del cliente', 'longtext', $src( array( 'col', 'customer_note' ), array( 'col', 'post_excerpt' ) ), array( 'width' => 200 ) ),
			'date_paid'            => self::c( 'Fecha de pago', 'datetime', $src( array( 'op', 'date_paid_gmt' ), array( 'meta', '_date_paid' ) ), array( 'dt' => $hpos ? 'gmt' : 'ts' ) ),
			'date_completed'       => self::c( 'Completado el', 'datetime', $src( array( 'op', 'date_completed_gmt' ), array( 'meta', '_date_completed' ) ), array( 'dt' => $hpos ? 'gmt' : 'ts' ) ),
		);
		$fields = array( 'first_name' => 'Nombre', 'last_name' => 'Apellido', 'company' => 'Empresa', 'address_1' => 'Dirección', 'address_2' => 'Dirección 2', 'city' => 'Ciudad', 'state' => 'Región', 'postcode' => 'Código postal', 'country' => 'País', 'email' => 'Email', 'phone' => 'Teléfono' );
		foreach ( array( 'billing' => 'Fact.', 'shipping' => 'Envío' ) as $kind => $prefix ) {
			foreach ( $fields as $field => $label ) {
				if ( 'shipping' === $kind && 'email' === $field ) {
					continue;
				}
				$key          = $kind . '_' . $field;
				$cols[ $key ] = self::c( "$prefix $label", 'text', $src( array( 'addr', $kind, $field ), array( 'meta', '_' . $key ) ), array( 'show' => in_array( $key, array( 'billing_first_name', 'billing_last_name', 'billing_email' ), true ) ) );
			}
		}
		$skip = array( '_edit_lock', '_edit_last', '_order_key', '_cart_hash', '_order_version', '_prices_include_tax', '_billing_address_index', '_shipping_address_index', '_recorded_sales', '_recorded_coupon_usage_counts', '_order_stock_reduced', '_new_order_email_sent', '_download_permissions_granted', '_customer_ip_address', '_customer_user_agent', '_paid_date', '_completed_date', '_cart_discount_tax', '_order_shipping_tax' );
		return $cols + self::meta_columns( array( 'shop_order' ), $cols, $skip, $hpos ? 'order' : 'post' );
	}

	private static function coupon_columns() {
		$cols = array(
			'code'                   => self::c( 'Código', 'text', array( 'col', 'post_title' ), array( 'show' => true, 'width' => 180 ) ),
			'discount_type'          => self::c( 'Tipo de descuento', 'select', array( 'meta', 'discount_type' ), array( 'show' => true, 'width' => 180, 'options' => wc_get_coupon_types() ) ),
			'amount'                 => self::c( 'Importe', 'number', array( 'meta', 'coupon_amount' ), array( 'show' => true, 'width' => 100 ) ),
			'date_expires'           => self::c( 'Caduca', 'date', array( 'meta', 'date_expires' ), array( 'show' => true, 'dt' => 'ts' ) ),
			'usage_limit'            => self::c( 'Límite de uso', 'number', array( 'meta', 'usage_limit' ), array( 'show' => true ) ),
			'usage_limit_per_user'   => self::c( 'Límite por usuario', 'number', array( 'meta', 'usage_limit_per_user' ), array( 'show' => true ) ),
			'usage_count'            => self::c( 'Usos', 'number', array( 'meta', 'usage_count' ), array( 'edit' => false, 'show' => true, 'width' => 80 ) ),
			'status'                 => self::c( 'Estado', 'select', array( 'col', 'post_status' ), array( 'show' => true, 'options' => get_post_statuses() ) ),
			'description'            => self::c( 'Descripción', 'longtext', array( 'col', 'post_excerpt' ), array( 'width' => 220 ) ),
			'individual_use'         => self::c( 'Uso individual', 'bool', array( 'meta', 'individual_use' ), array( 'store' => 'yesno' ) ),
			'free_shipping'          => self::c( 'Envío gratis', 'bool', array( 'meta', 'free_shipping' ), array( 'store' => 'yesno' ) ),
			'exclude_sale_items'     => self::c( 'Excluir rebajados', 'bool', array( 'meta', 'exclude_sale_items' ), array( 'store' => 'yesno' ) ),
			'minimum_amount'         => self::c( 'Gasto mínimo', 'number', array( 'meta', 'minimum_amount' ) ),
			'maximum_amount'         => self::c( 'Gasto máximo', 'number', array( 'meta', 'maximum_amount' ) ),
			'limit_usage_to_x_items' => self::c( 'Límite de artículos', 'number', array( 'meta', 'limit_usage_to_x_items' ) ),
			'date_created'           => self::c( 'Creado', 'datetime', array( 'col', 'post_date' ), array( 'edit' => false, 'dt' => 'local' ) ),
		);
		$skip = array( '_edit_lock', '_edit_last', 'coupon_amount', 'product_ids', 'exclude_product_ids', 'product_categories', 'exclude_product_categories', 'customer_email', '_used_by', 'expiry_date' );
		return $cols + self::meta_columns( array( 'shop_coupon' ), $cols, $skip );
	}

	private static function post_columns( $type ) {
		$media = 'attachment' === $type;
		$cols  = array(
			'post_title'   => self::c( 'Título', 'text', array( 'col', 'post_title' ), array( 'show' => true, 'width' => 280 ) ),
			'post_status'  => self::c( 'Estado', 'select', array( 'col', 'post_status' ), array( 'show' => ! $media, 'edit' => ! $media, 'options' => $media ? array( 'inherit' => 'Heredado' ) : get_post_statuses() ) ),
			'post_date'    => self::c( 'Fecha', 'datetime', array( 'col', 'post_date' ), array( 'show' => true, 'width' => 150, 'dt' => 'local' ) ),
			'post_author'  => self::c( 'ID autor', 'number', array( 'col', 'post_author' ), array( 'width' => 90 ) ),
			'post_name'    => self::c( 'Slug', 'text', array( 'col', 'post_name' ), array( 'show' => ! $media ) ),
			'post_excerpt' => self::c( $media ? 'Leyenda' : 'Extracto', 'longtext', array( 'col', 'post_excerpt' ), array( 'width' => 220, 'show' => $media ) ),
			'post_content' => self::c( $media ? 'Descripción' : 'Contenido', 'longtext', array( 'col', 'post_content' ), array( 'width' => 240 ) ),
			'post_parent'  => self::c( $media ? 'Adjunto a (ID)' : 'ID padre', 'number', array( 'col', 'post_parent' ), array( 'show' => $media ) ),
			'menu_order'   => self::c( 'Orden', 'number', array( 'col', 'menu_order' ) ),
			'comment_status' => self::c( 'Comentarios', 'bool', array( 'col', 'comment_status' ), array( 'store' => 'openclosed' ) ),
		);
		if ( $media ) {
			$cols = array( 'preview' => self::c( 'Vista previa', 'image', null, array( 'edit' => false, 'show' => true, 'width' => 80 ) ) ) + $cols;
			$cols['post_mime_type']                    = self::c( 'Tipo de archivo', 'text', array( 'col', 'post_mime_type' ), array( 'edit' => false, 'show' => true ) );
			$cols['meta:_wp_attachment_image_alt'] = self::c( 'Texto alternativo', 'text', array( 'meta', '_wp_attachment_image_alt' ), array( 'show' => true, 'width' => 200 ) );
		} elseif ( post_type_supports( $type, 'thumbnail' ) ) {
			$cols = array( 'meta:_thumbnail_id' => self::c( 'Imagen', 'image', array( 'meta', '_thumbnail_id' ), array( 'show' => true, 'width' => 70 ) ) ) + $cols;
		}
		foreach ( get_object_taxonomies( $type, 'objects' ) as $name => $tax ) {
			if ( $tax->show_ui ) {
				$cols[ 'tax:' . $name ] = self::c( $tax->labels->name, 'multi', array( 'tax', $name ), array( 'show' => true, 'width' => 180, 'options' => self::terms( $name ) ) );
			}
		}
		$skip = array( '_edit_lock', '_edit_last', '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme' );
		return $cols + self::meta_columns( array( $type ), $cols, $skip );
	}

	private static function user_columns() {
		$roles = array( '' => '— Sin rol —' );
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$roles[ $slug ] = translate_user_role( $name );
		}
		$cols = array(
			'user_login'      => self::c( 'Usuario', 'text', array( 'col', 'user_login' ), array( 'edit' => false, 'show' => true ) ),
			'user_email'      => self::c( 'Email', 'text', array( 'col', 'user_email' ), array( 'show' => true, 'width' => 220 ) ),
			'meta:first_name' => self::c( 'Nombre', 'text', array( 'meta', 'first_name' ), array( 'show' => true ) ),
			'meta:last_name'  => self::c( 'Apellido', 'text', array( 'meta', 'last_name' ), array( 'show' => true ) ),
			'display_name'    => self::c( 'Nombre visible', 'text', array( 'col', 'display_name' ) ),
			'role'            => self::c( 'Rol', 'select', array( 'role' ), array( 'show' => true, 'options' => $roles ) ),
			'user_url'        => self::c( 'Web', 'text', array( 'col', 'user_url' ) ),
			'user_registered' => self::c( 'Registro', 'datetime', array( 'col', 'user_registered' ), array( 'edit' => false, 'show' => true, 'dt' => 'gmt', 'width' => 150 ) ),
			'meta:description' => self::c( 'Biografía', 'longtext', array( 'meta', 'description' ) ),
		);
		if ( class_exists( 'WooCommerce' ) ) {
			$ro                    = array( 'edit' => false, 'show' => true, 'width' => 110 );
			$cols['orders_count'] = self::c( 'Pedidos', 'number', null, $ro );
			$cols['total_spent']  = self::c( 'Total gastado (LTV)', 'number', null, $ro );
			$cols['last_order']   = self::c( 'Último pedido', 'datetime', null, array( 'width' => 150 ) + $ro );
			foreach ( array( 'billing' => 'Fact.', 'shipping' => 'Envío' ) as $kind => $prefix ) {
				foreach ( array( 'first_name' => 'Nombre', 'last_name' => 'Apellido', 'company' => 'Empresa', 'address_1' => 'Dirección', 'address_2' => 'Dirección 2', 'city' => 'Ciudad', 'state' => 'Región', 'postcode' => 'Código postal', 'country' => 'País', 'phone' => 'Teléfono' ) as $field => $label ) {
					$cols[ "meta:{$kind}_{$field}" ] = self::c( "$prefix $label", 'text', array( 'meta', "{$kind}_{$field}" ) );
				}
			}
		}
		return $cols;
	}

	private static function term_columns( $type ) {
		$tax  = substr( $type, 4 );
		$cols = array(
			'name'        => self::c( 'Nombre', 'text', array( 'col', 'name' ), array( 'show' => true, 'width' => 240 ) ),
			'slug'        => self::c( 'Slug', 'text', array( 'col', 'slug' ), array( 'show' => true, 'width' => 200 ) ),
			'description' => self::c( 'Descripción', 'longtext', array( 'tt', 'description' ), array( 'show' => true, 'width' => 280 ) ),
			'count'       => self::c( 'Elementos', 'number', array( 'tt', 'count' ), array( 'edit' => false, 'show' => true, 'width' => 100 ) ),
		);
		if ( is_taxonomy_hierarchical( $tax ) ) {
			$cols['parent'] = self::c( 'Superior', 'select', array( 'tt', 'parent' ), array( 'show' => true, 'width' => 200, 'options' => array( '0' => '—' ) + self::terms( $tax ) ) );
		}
		if ( 'product_cat' === $tax ) {
			$cols = array( 'meta:thumbnail_id' => self::c( 'Imagen', 'image', array( 'meta', 'thumbnail_id' ), array( 'show' => true, 'width' => 70 ) ) ) + $cols;
		}
		return $cols;
	}

	/** Campos personalizados detectados en los registros más recientes. */
	private static function meta_columns( $post_types, $known, $skip, $store = 'post' ) {
		global $wpdb;
		$cache_key = 'gmas_meta_' . md5( implode( ',', $post_types ) . $store );
		$keys      = get_transient( $cache_key );
		if ( ! is_array( $keys ) ) {
			$in = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
			// phpcs:disable WordPress.DB
			if ( 'order' === $store ) {
				$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.meta_key FROM {$wpdb->prefix}wc_orders_meta m JOIN (SELECT id FROM {$wpdb->prefix}wc_orders WHERE type IN ($in) ORDER BY id DESC LIMIT 500) r ON r.id=m.order_id LIMIT 300", $post_types ) );
			} else {
				$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.meta_key FROM {$wpdb->postmeta} m JOIN (SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($in) ORDER BY ID DESC LIMIT 500) r ON r.ID=m.post_id LIMIT 300", $post_types ) );
			}
			// phpcs:enable
			set_transient( $cache_key, $keys, 10 * MINUTE_IN_SECONDS );
		}
		$used = array_flip( $skip );
		foreach ( $known as $col ) {
			if ( $col && ! empty( $col['src'] ) && 'meta' === $col['src'][0] ) {
				$used[ $col['src'][1] ] = 1;
			}
		}
		$out = array();
		foreach ( $keys as $key ) {
			if ( isset( $used[ $key ] ) || 0 === strpos( $key, 'attribute_' ) || 0 === strpos( $key, '_transient' ) || 0 === strpos( $key, '_wp_trash' ) || 0 === strpos( $key, '_oembed' ) ) {
				continue;
			}
			$out[ 'meta:' . $key ] = self::c(
				'Campo: ' . $key,
				'text',
				array( 'meta', $key ),
				// Los campos protegidos (con guion bajo) pueden alterar el comportamiento interno de otros plugins.
				array( 'custom' => true, 'edit' => ! is_protected_meta( $key, 'post' ) || current_user_can( 'manage_options' ) )
			);
		}
		return $out;
	}
}

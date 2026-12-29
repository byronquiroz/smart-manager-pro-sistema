<?php
namespace GestorMasivo;

defined( 'ABSPATH' ) || exit;

/** Lee y escribe registros usando siempre las API de WordPress y WooCommerce. */
class Engine {
	const PRICES      = array( 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to' );
	const PARENT_ONLY = array( 'name', 'slug', 'category_ids', 'tag_ids', 'featured', 'catalog_visibility', 'short_description', 'sold_individually', 'reviews_allowed' );

	private $type;
	private $engine;
	private $cols;

	public function __construct( $type ) {
		$types = Schema::types();
		if ( ! isset( $types[ $type ] ) ) {
			throw new \InvalidArgumentException( 'Panel desconocido.' );
		}
		$this->type   = $type;
		$this->engine = $types[ $type ]['engine'];
		$this->cols   = Schema::columns( $type );
	}

	/* ---------- Conversión de valores ---------- */

	public static function number( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		// Solo se acepta coma decimal si es inequívoca: "1.234,5" o "12,50"; nunca se adivinan separadores de miles.
		if ( preg_match( '/^-?\d+,\d+$/', $value ) ) {
			$value = str_replace( ',', '.', $value );
		}
		if ( ! preg_match( '/^-?(\d+(\.\d+)?|\.\d+)$/', $value ) ) {
			throw new \InvalidArgumentException( "«{$value}» no es un número válido." );
		}
		return $value;
	}

	public static function boolean( $value ) {
		return true === $value || in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'si', 'sí', 'true', 'verdadero' ), true );
	}

	public function normalize( $col, $value ) {
		switch ( $col['type'] ) {
			case 'number':
			case 'image':
				return self::number( $value );
			case 'bool':
				return self::boolean( $value );
			case 'date':
			case 'datetime':
				$value = trim( (string) $value );
				if ( '' === $value ) {
					return '';
				}
				if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})([T ]\d{2}:\d{2}(:\d{2})?)?$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
					throw new \InvalidArgumentException( "«{$value}» no es una fecha válida (use AAAA-MM-DD)." );
				}
				$date = date_create_immutable( str_replace( 'T', ' ', $value ), wp_timezone() );
				if ( ! $date ) {
					throw new \InvalidArgumentException( "«{$value}» no es una fecha válida." );
				}
				return $date->format( 'date' === $col['type'] ? 'Y-m-d' : 'Y-m-d H:i' );
			case 'select':
				$value = (string) $value;
				if ( isset( $col['options'][ $value ] ) ) {
					return $value;
				}
				$found = $this->match_labels( $col, $value );
				if ( 1 !== count( $found ) ) {
					throw new \InvalidArgumentException( "«{$value}» no es una opción válida de «{$col['label']}»." );
				}
				return (string) $found[0];
			case 'multi':
				if ( ! is_array( $value ) ) {
					$value = array_filter( array_map( 'trim', explode( '|', (string) $value ) ), 'strlen' );
				}
				$out = array();
				foreach ( $value as $item ) {
					if ( isset( $col['options'][ $item ] ) ) {
						$out[] = (int) $item;
						continue;
					}
					$found = $this->match_labels( $col, (string) $item );
					if ( 1 !== count( $found ) ) {
						throw new \InvalidArgumentException( "«{$item}» no existe (o es ambiguo) en «{$col['label']}»." );
					}
					$out[] = (int) $found[0];
				}
				$out = array_values( array_unique( $out ) );
				sort( $out );
				return $out;
		}
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( current_user_can( 'unfiltered_html' ) ) {
			return $value;
		}
		return 'longtext' === $col['type'] ? wp_kses_post( $value ) : sanitize_text_field( $value );
	}

	private function match_labels( $col, $label ) {
		$out = array();
		foreach ( (array) $col['options'] as $key => $text ) {
			if ( 0 === strcasecmp( html_entity_decode( (string) $text ), $label ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/* ---------- Lectura ---------- */

	public function prime( $ids ) {
		if ( ! $ids ) {
			return;
		}
		if ( 'user' === $this->engine ) {
			cache_users( $ids );
		} elseif ( 'term' === $this->engine ) {
			_prime_term_caches( $ids );
		} elseif ( 'order' === $this->engine && Schema::hpos() ) {
			wc_get_orders( array( 'include' => $ids, 'post__in' => $ids, 'limit' => count( $ids ), 'type' => 'shop_order' ) );
		} else {
			_prime_post_caches( $ids );
		}
	}

	public function rows( $ids, $keys = null ) {
		$this->prime( $ids );
		$rows = array();
		foreach ( $ids as $id ) {
			$row = $this->read( $id, $keys );
			if ( $row ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	public function read( $id, $keys = null ) {
		$object = $this->load( $id );
		if ( ! $object ) {
			return null;
		}
		$row = array( 'id' => (int) $id );
		foreach ( $keys ? array_intersect( $keys, array_keys( $this->cols ) ) : array_keys( $this->cols ) as $key ) {
			$row[ $key ] = $this->get( $object, $this->cols[ $key ] );
			if ( 'image' === $this->cols[ $key ]['type'] ) {
				$image                 = 'preview' === $key ? $id : (int) $row[ $key ];
				$row[ '_url_' . $key ] = $image ? (string) wp_get_attachment_image_url( $image, 'thumbnail', true ) : '';
			}
		}
		$row['_link'] = $this->link( $object, $id );
		$row['_name'] = $this->name( $object );
		if ( 'product' === $this->engine ) {
			$row['_variation'] = $object->is_type( 'variation' ) ? $this->variation_label( $object ) : '';
		}
		return $row;
	}

	private function variation_label( $product ) {
		$label = wp_strip_all_tags( wc_get_formatted_variation( $product, true, false ) );
		return '' !== $label ? html_entity_decode( $label, ENT_QUOTES, 'UTF-8' ) : 'Variación #' . $product->get_id();
	}

	private static function attributes_text( $product ) {
		if ( $product->is_type( 'variation' ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_get_formatted_variation( $product, true, true ) ), ENT_QUOTES, 'UTF-8' );
		}
		$out = array();
		foreach ( $product->get_attributes( 'edit' ) as $attribute ) {
			$values = array();
			foreach ( $attribute->is_taxonomy() ? (array) $attribute->get_terms() : $attribute->get_options() as $value ) {
				$values[] = $value instanceof \WP_Term ? $value->name : $value;
			}
			$out[] = wc_attribute_label( $attribute->get_name() ) . ': ' . implode( ' | ', $values );
		}
		return implode( '; ', $out );
	}

	private function load( $id ) {
		$id = (int) $id;
		switch ( $this->engine ) {
			case 'product':
				$object = wc_get_product( $id );
				return $object && 'trash' !== $object->get_status() ? $object : null;
			case 'order':
				$object = wc_get_order( $id );
				return $object && 'shop_order' === $object->get_type() && 'trash' !== $object->get_status() ? $object : null;
			case 'coupon':
				$post = get_post( $id );
				return $post && 'shop_coupon' === $post->post_type && 'trash' !== $post->post_status ? new \WC_Coupon( $id ) : null;
			case 'user':
				$object = get_userdata( $id );
				return $object && ( ! is_multisite() || is_user_member_of_blog( $id ) ) ? $object : null;
			case 'term':
				$object = get_term( $id, substr( $this->type, 4 ) );
				return $object instanceof \WP_Term ? $object : null;
		}
		$post = get_post( $id );
		return $post && $post->post_type === $this->type && 'trash' !== $post->post_status ? $post : null;
	}

	private function name( $object ) {
		switch ( $this->engine ) {
			case 'product':
				return $object->get_name();
			case 'order':
				return 'Pedido #' . $object->get_order_number();
			case 'coupon':
				return $object->get_code();
			case 'user':
				return $object->user_login;
			case 'term':
				return $object->name;
		}
		return $object->post_title;
	}

	private function link( $object, $id ) {
		switch ( $this->engine ) {
			case 'order':
				return $object->get_edit_order_url();
			case 'user':
				return get_edit_user_link( $id );
			case 'term':
				return (string) get_edit_term_link( $object );
			case 'product':
				$id = $object->is_type( 'variation' ) ? $object->get_parent_id() : $id;
		}
		return (string) get_edit_post_link( $id, 'raw' );
	}

	private function get( $object, $col ) {
		$value = $this->raw( $object, $col );
		if ( $value instanceof \WC_DateTime ) {
			return $value->date( 'date' === $col['type'] ? 'Y-m-d' : 'Y-m-d H:i' );
		}
		switch ( $col['type'] ) {
			case 'bool':
				return self::boolean( 'open' === $value ? 1 : $value );
			case 'multi':
				$value = array_map( 'intval', (array) $value );
				sort( $value );
				return $value;
			case 'number':
			case 'image':
				if ( null === $value || '' === $value || ! is_numeric( $value ) || ( 'image' === $col['type'] && ! (int) $value ) ) {
					return '';
				}
				return false !== strpos( (string) $value, '.' ) ? rtrim( rtrim( (string) $value, '0' ), '.' ) : (string) $value;
			case 'date':
			case 'datetime':
				if ( ! $value || 0 === strpos( (string) $value, '0000' ) ) {
					return '';
				}
				if ( 'user_registered' === $col['key'] ) {
					$value = get_date_from_gmt( $value );
				}
				return substr( (string) $value, 0, 'date' === $col['type'] ? 10 : 16 );
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			return wp_json_encode( $value, JSON_UNESCAPED_UNICODE );
		}
		return (string) $value;
	}

	private function raw( $object, $col ) {
		$key  = $col['key'];
		$meta = 0 === strpos( $key, 'meta:' ) ? substr( $key, 5 ) : null;
		switch ( $this->engine ) {
			case 'product':
				if ( 0 === strpos( $key, 'attr:' ) ) {
					$tax = substr( $key, 5 );
					if ( $object->is_type( 'variation' ) ) {
						$slug = $object->get_attributes( 'edit' )[ $tax ] ?? '';
						$term = $slug ? get_term_by( 'slug', $slug, $tax ) : null;
						return $term ? array( $term->term_id ) : array();
					}
					$attribute = $object->get_attributes( 'edit' )[ $tax ] ?? null;
					return $attribute instanceof \WC_Product_Attribute ? $attribute->get_options() : array();
				}
				if ( 'attributes' === $key ) {
					return self::attributes_text( $object );
				}
				if ( 'type' === $key ) {
					return $object->get_type();
				}
				if ( 'name' === $key && $object->is_type( 'variation' ) ) {
					return $object->get_name();
				}
				// El stock puede heredarse del producto principal: 'edit' devuelve el valor propio.
			case 'coupon':
			case 'order':
				if ( null !== $meta ) {
					return $object->get_meta( $meta, true, 'edit' );
				}
				if ( 'order' === $this->engine ) {
					if ( 'items' === $key ) {
						$items = array();
						foreach ( $object->get_items() as $item ) {
							$items[] = $item->get_name() . ' × ' . $item->get_quantity();
						}
						return implode( ', ', $items );
					}
					if ( 'coupons' === $key ) {
						return implode( ', ', $object->get_coupon_codes() );
					}
					if ( 'shipping_method' === $key ) {
						return $object->get_shipping_method();
					}
					if ( 'status' === $key ) {
						return 'wc-' . $object->get_status();
					}
				}
				$getter = "get_$key";
				return is_callable( array( $object, $getter ) ) ? $object->$getter( 'edit' ) : '';
			case 'user':
				if ( null !== $meta ) {
					return get_user_meta( $object->ID, $meta, true );
				}
				if ( 'role' === $key ) {
					return $object->roles ? reset( $object->roles ) : '';
				}
				if ( 'orders_count' === $key ) {
					return wc_get_customer_order_count( $object->ID );
				}
				if ( 'total_spent' === $key ) {
					return wc_format_decimal( wc_get_customer_total_spent( $object->ID ), 2 );
				}
				if ( 'last_order' === $key ) {
					$order = wc_get_customer_last_order( $object->ID );
					return $order ? $order->get_date_created() : '';
				}
				return $object->$key;
			case 'term':
				return null !== $meta ? get_term_meta( $object->term_id, $meta, true ) : $object->$key;
		}
		if ( null !== $meta ) {
			return get_post_meta( $object->ID, $meta, true );
		}
		if ( 0 === strpos( $key, 'tax:' ) ) {
			$terms = get_the_terms( $object->ID, substr( $key, 4 ) );
			return is_array( $terms ) ? wp_list_pluck( $terms, 'term_id' ) : array();
		}
		return 'preview' === $key ? $object->ID : $object->$key;
	}

	/* ---------- Escritura ---------- */

	private function authorize( $id, $delete = false ) {
		if ( 'user' === $this->engine ) {
			$ok = current_user_can( $delete ? 'delete_user' : 'edit_user', $id );
		} elseif ( 'term' === $this->engine ) {
			$ok = current_user_can( $delete ? 'delete_term' : 'edit_term', $id );
		} elseif ( 'order' === $this->engine ) {
			// Con HPOS no existe un post por pedido, así que se comprueba la capacidad del tipo.
			$ok = current_user_can( $delete ? 'delete_others_shop_orders' : 'edit_others_shop_orders' );
		} else {
			$ok = current_user_can( $delete ? 'delete_post' : 'edit_post', $id );
		}
		if ( ! $ok ) {
			throw new \RuntimeException( 'No tiene permiso para modificar este registro.' );
		}
	}

	/**
	 * Aplica cambios a un registro. Es todo o nada: si un campo falla no se guarda ninguno.
	 *
	 * @param int            $id      Registro.
	 * @param array|callable $changes Valores por clave, o función que los calcula a partir de un lector.
	 * @return array Lista de [clave, anterior, nuevo].
	 */
	public function update( $id, $changes ) {
		$this->authorize( $id );
		$object = $this->load( $id );
		if ( ! $object ) {
			throw new \RuntimeException( 'El registro no existe o está en la papelera.' );
		}
		if ( is_callable( $changes ) ) {
			$changes = $changes(
				function ( $key ) use ( $object ) {
					return $this->get( $object, $this->col( $key ) );
				}
			);
		}
		$before = array();
		$todo   = array();
		foreach ( $changes as $key => $value ) {
			$col = $this->col( $key );
			if ( ! $col['edit'] ) {
				throw new \InvalidArgumentException( "«{$col['label']}» es de solo lectura." );
			}
			$value = $this->normalize( $col, $value );
			$prev  = $this->get( $object, $col );
			if ( $prev === $value || ( 'number' === $col['type'] && is_numeric( $prev ) && is_numeric( $value ) && (float) $prev === (float) $value ) ) {
				continue;
			}
			if ( ! empty( $col['custom'] ) && ! is_scalar( $this->raw( $object, $col ) ?? '' ) ) {
				throw new \InvalidArgumentException( "«{$col['label']}» contiene datos estructurados y no se puede editar aquí." );
			}
			$before[ $key ] = $prev;
			$todo[ $key ]   = $value;
		}
		if ( ! $todo ) {
			return array();
		}
		$method = 'save_' . $this->engine;
		$this->$method( $object, $todo );
		$object = $this->load( $id );
		$log    = array();
		foreach ( $before as $key => $prev ) {
			$new = $object ? $this->get( $object, $this->cols[ $key ] ) : null;
			if ( $new !== $prev ) {
				$log[] = array( $key, $prev, $new );
			}
		}
		return $log;
	}

	private function col( $key ) {
		if ( ! isset( $this->cols[ $key ] ) ) {
			throw new \InvalidArgumentException( "Campo desconocido: {$key}." );
		}
		return $this->cols[ $key ];
	}

	private static function check( $result ) {
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( wp_strip_all_tags( $result->get_error_message() ) );
		}
		return $result;
	}

	private function save_product( $product, $values ) {
		if ( $product->is_type( array( 'variable', 'grouped' ) ) && array_intersect( self::PRICES, array_keys( $values ) ) ) {
			throw new \InvalidArgumentException( 'Este tipo de producto no tiene precio propio: edite sus variaciones o productos agrupados.' );
		}
		if ( $product->is_type( 'variation' ) ) {
			foreach ( self::PARENT_ONLY as $key ) {
				if ( isset( $values[ $key ] ) ) {
					throw new \InvalidArgumentException( "«{$this->cols[ $key ]['label']}» se edita en el producto principal, no en la variación." );
				}
			}
		}
		if ( isset( $values['stock_quantity'] ) && '' !== $values['stock_quantity'] && ! ( $values['manage_stock'] ?? true === $product->get_manage_stock( 'edit' ) ) ) {
			throw new \InvalidArgumentException( 'Active «Gestionar stock» para poder cambiar la cantidad.' );
		}
		foreach ( $values as $key => $value ) {
			if ( 0 === strpos( $key, 'meta:' ) ) {
				$product->update_meta_data( substr( $key, 5 ), $value );
			} elseif ( 0 === strpos( $key, 'attr:' ) ) {
				$this->set_attribute( $product, substr( $key, 5 ), $value );
			} elseif ( 'date_on_sale_to' === $key && $value ) {
				$product->set_date_on_sale_to( $value . ' 23:59:59' );
			} else {
				$product->{"set_$key"}( $value );
			}
		}
		$regular = $product->get_regular_price( 'edit' );
		$sale    = $product->get_sale_price( 'edit' );
		if ( ( isset( $values['regular_price'] ) || isset( $values['sale_price'] ) ) && '' !== $sale && ( '' === $regular || (float) $sale >= (float) $regular ) ) {
			throw new \InvalidArgumentException( "El precio rebajado ({$sale}) debe ser menor que el normal ({$regular})." );
		}
		if ( (float) $regular < 0 || (float) $sale < 0 ) {
			throw new \InvalidArgumentException( 'El precio no puede ser negativo.' );
		}
		$product->save();
	}

	private function set_attribute( $product, $tax, $ids ) {
		if ( $product->is_type( 'variation' ) ) {
			if ( count( $ids ) > 1 ) {
				throw new \InvalidArgumentException( 'Una variación solo admite un valor por atributo.' );
			}
			$attributes         = $product->get_attributes( 'edit' );
			$attributes[ $tax ] = $ids ? get_term( $ids[0], $tax )->slug : '';
			$product->set_attributes( $attributes );
			return;
		}
		$attributes = $product->get_attributes( 'edit' );
		if ( ! $ids ) {
			unset( $attributes[ $tax ] );
		} else {
			$old  = $attributes[ $tax ] ?? null;
			$item = new \WC_Product_Attribute();
			$item->set_id( wc_attribute_taxonomy_id_by_name( $tax ) );
			$item->set_name( $tax );
			$item->set_options( $ids );
			$item->set_position( $old ? $old->get_position() : count( $attributes ) );
			$item->set_visible( $old ? $old->get_visible() : true );
			$item->set_variation( $old ? $old->get_variation() : false );
			$attributes[ $tax ] = $item;
		}
		$product->set_attributes( $attributes );
	}

	private function save_order( $order, $values ) {
		foreach ( $values as $key => $value ) {
			if ( 'status' === $key ) {
				continue;
			}
			if ( 0 === strpos( $key, 'meta:' ) ) {
				$order->update_meta_data( substr( $key, 5 ), $value );
			} else {
				$order->{"set_$key"}( $value );
			}
		}
		if ( isset( $values['status'] ) ) {
			$order->set_status( substr( $values['status'], 3 ), 'Gestor Masivo:', true );
		}
		$order->save();
	}

	private function save_coupon( $coupon, $values ) {
		if ( isset( $values['code'] ) ) {
			$other = wc_get_coupon_id_by_code( $values['code'], $coupon->get_id() );
			if ( '' === $values['code'] || $other ) {
				throw new \InvalidArgumentException( 'El código está vacío o ya existe en otro cupón.' );
			}
		}
		foreach ( $values as $key => $value ) {
			if ( 0 === strpos( $key, 'meta:' ) ) {
				$coupon->update_meta_data( substr( $key, 5 ), $value );
			} else {
				$coupon->{"set_$key"}( $value );
			}
		}
		// La validación de WooCommerce (p. ej. porcentaje > 100) depende del tipo, que puede fijarse después del importe.
		if ( 'percent' === $coupon->get_discount_type( 'edit' ) && (float) $coupon->get_amount( 'edit' ) > 100 ) {
			throw new \InvalidArgumentException( 'Un descuento porcentual no puede superar 100.' );
		}
		$coupon->save();
	}

	private function save_post( $post, $values ) {
		$data = array();
		foreach ( $values as $key => $value ) {
			if ( 0 === strpos( $key, 'meta:' ) || 0 === strpos( $key, 'tax:' ) ) {
				continue;
			}
			if ( 'comment_status' === $key ) {
				$value = $value ? 'open' : 'closed';
			}
			if ( 'post_author' === $key && ! get_userdata( (int) $value ) ) {
				throw new \InvalidArgumentException( 'El autor no existe.' );
			}
			if ( 'post_parent' === $key && (int) $value && ( (int) $value === $post->ID || ! get_post( (int) $value ) ) ) {
				throw new \InvalidArgumentException( 'El ID padre no es válido.' );
			}
			if ( 'post_date' === $key ) {
				if ( '' === $value ) {
					throw new \InvalidArgumentException( 'La fecha no puede quedar vacía.' );
				}
				$data['edit_date']     = true;
				$data['post_date_gmt'] = get_gmt_from_date( $value . ':00' );
				$value                .= ':00';
			}
			$data[ $key ] = $value;
		}
		$object = get_post_type_object( $this->type );
		if ( in_array( $data['post_status'] ?? '', array( 'publish', 'private', 'future' ), true ) && ! current_user_can( $object->cap->publish_posts ) ) {
			throw new \RuntimeException( 'No tiene permiso para publicar.' );
		}
		foreach ( $values as $key => $value ) {
			if ( 0 === strpos( $key, 'tax:' ) && ! current_user_can( get_taxonomy( substr( $key, 4 ) )->cap->assign_terms ) ) {
				throw new \RuntimeException( 'No tiene permiso para asignar estos términos.' );
			}
		}
		if ( $data ) {
			self::check( wp_update_post( wp_slash( array( 'ID' => $post->ID ) + $data ), true ) );
		}
		foreach ( $values as $key => $value ) {
			if ( 0 === strpos( $key, 'meta:' ) ) {
				if ( '' === $value ) {
					delete_post_meta( $post->ID, substr( $key, 5 ) );
				} else {
					update_post_meta( $post->ID, substr( $key, 5 ), wp_slash( $value ) );
				}
			} elseif ( 0 === strpos( $key, 'tax:' ) ) {
				self::check( wp_set_object_terms( $post->ID, $value, substr( $key, 4 ) ) );
			}
		}
	}

	private function save_user( $user, $values ) {
		if ( isset( $values['role'] ) ) {
			if ( get_current_user_id() === $user->ID ) {
				throw new \RuntimeException( 'No puede cambiar su propio rol desde aquí.' );
			}
			if ( ! current_user_can( 'promote_user', $user->ID ) ) {
				throw new \RuntimeException( 'No tiene permiso para cambiar roles.' );
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			$editable = get_editable_roles();
			if ( '' !== $values['role'] && ! isset( $editable[ $values['role'] ] ) ) {
				throw new \RuntimeException( 'No tiene permiso para asignar ese rol.' );
			}
			if ( count( $user->roles ) > 1 ) {
				throw new \RuntimeException( 'El usuario tiene varios roles; edítelo en su perfil para no perderlos.' );
			}
		}
		$data = array();
		if ( isset( $values['user_email'] ) ) {
			$owner = email_exists( $values['user_email'] );
			if ( ! is_email( $values['user_email'] ) || ( $owner && $owner !== $user->ID ) ) {
				throw new \InvalidArgumentException( 'El email no es válido o ya está en uso.' );
			}
		}
		foreach ( array( 'user_email', 'display_name', 'user_url' ) as $key ) {
			if ( isset( $values[ $key ] ) ) {
				$data[ $key ] = $values[ $key ];
			}
		}
		if ( $data ) {
			self::check( wp_update_user( wp_slash( array( 'ID' => $user->ID ) + $data ) ) );
		}
		if ( isset( $values['role'] ) ) {
			( new \WP_User( $user->ID ) )->set_role( $values['role'] );
		}
		foreach ( $values as $key => $value ) {
			if ( 0 === strpos( $key, 'meta:' ) ) {
				update_user_meta( $user->ID, substr( $key, 5 ), wp_slash( $value ) );
			}
		}
	}

	private function save_term( $term, $values ) {
		$data = array();
		foreach ( $values as $key => $value ) {
			if ( 0 === strpos( $key, 'meta:' ) ) {
				continue;
			}
			if ( 'parent' === $key && (int) $value && ( (int) $value === $term->term_id || term_is_ancestor_of( $term->term_id, (int) $value, $term->taxonomy ) ) ) {
				throw new \InvalidArgumentException( 'Un término no puede depender de sí mismo ni de sus descendientes.' );
			}
			$data[ $key ] = $value;
		}
		if ( $data ) {
			self::check( wp_update_term( $term->term_id, $term->taxonomy, wp_slash( $data ) ) );
		}
		foreach ( $values as $key => $value ) {
			if ( 0 === strpos( $key, 'meta:' ) ) {
				update_term_meta( $term->term_id, substr( $key, 5 ), wp_slash( $value ) );
			}
		}
	}

	/* ---------- Crear, duplicar, eliminar ---------- */

	public function supports( $action ) {
		$no = array(
			'create'    => array( 'user', 'media' ),
			'duplicate' => array( 'user', 'media', 'term', 'order' ),
			'trash'     => array( 'user', 'media', 'term' ),
		);
		$engine = 'attachment' === $this->type ? 'media' : $this->engine;
		return ! in_array( $engine, $no[ $action ] ?? array(), true );
	}

	public function create( $values ) {
		if ( ! $this->supports( 'create' ) ) {
			throw new \RuntimeException( 'Este panel no permite crear registros.' );
		}
		if ( 'term' === $this->engine ) {
			$tax  = substr( $this->type, 4 );
			$name = trim( (string) ( $values['name'] ?? '' ) );
			if ( ! current_user_can( get_taxonomy( $tax )->cap->edit_terms ) ) {
				throw new \RuntimeException( 'No tiene permiso para crear términos.' );
			}
			$parent = isset( $this->cols['parent'], $values['parent'] ) ? (int) $this->normalize( $this->cols['parent'], $values['parent'] ) : 0;
			$term   = self::check( wp_insert_term( wp_slash( '' !== $name ? $name : 'Nuevo término ' . wp_generate_password( 4, false ) ), $tax, array( 'parent' => $parent ) ) );
			$id     = $term['term_id'];
			unset( $values['parent'] );
		} else {
			$object = get_post_type_object( $this->type );
			if ( ! current_user_can( $object->cap->create_posts ) ) {
				throw new \RuntimeException( 'No tiene permiso para crear registros.' );
			}
			if ( 'product' === $this->engine ) {
				if ( isset( $values['type'] ) && 'variation' === $values['type'] ) {
					throw new \InvalidArgumentException( 'No se pueden crear variaciones sueltas.' );
				}
				$class   = 'WC_Product_' . ucfirst( (string) ( $values['type'] ?? 'simple' ) );
				$item    = in_array( $values['type'] ?? 'simple', array( 'simple', 'variable', 'grouped', 'external' ), true ) && class_exists( $class ) ? new $class() : new \WC_Product_Simple();
				$item->set_name( 'Producto nuevo' );
				$item->set_status( 'draft' );
				$id = $item->save();
			} elseif ( 'order' === $this->engine ) {
				$id = self::check( wc_create_order( array( 'status' => 'pending', 'created_via' => 'gestor-masivo' ) ) )->get_id();
			} elseif ( 'coupon' === $this->engine ) {
				$item = new \WC_Coupon();
				$item->set_code( 'nuevo-' . strtolower( wp_generate_password( 8, false ) ) );
				$item->set_status( 'draft' );
				$id = $item->save();
			} else {
				$id = self::check( wp_insert_post( array( 'post_type' => $this->type, 'post_title' => 'Sin título', 'post_status' => 'draft' ), true ) );
			}
		}
		// Al importar llegan columnas de solo lectura (tipo, ventas, etc.): no aplican a un registro nuevo.
		foreach ( array_keys( $values ) as $key ) {
			if ( isset( $this->cols[ $key ] ) && ! $this->cols[ $key ]['edit'] ) {
				unset( $values[ $key ] );
			}
		}
		try {
			$this->update( $id, $values );
		} catch ( \Throwable $e ) {
			// El registro recién creado no tiene datos del usuario todavía: se descarta para no dejar basura.
			$this->delete( $id, true );
			throw $e;
		}
		return (int) $id;
	}

	public function duplicate( $id ) {
		$object = $this->load( $id );
		if ( ! $object || ! $this->supports( 'duplicate' ) ) {
			throw new \RuntimeException( 'Este registro no se puede duplicar.' );
		}
		$this->authorize( $id );
		if ( ! current_user_can( get_post_type_object( $this->type )->cap->create_posts ) ) {
			throw new \RuntimeException( 'No tiene permiso para crear registros.' );
		}
		if ( 'product' === $this->engine ) {
			if ( $object->is_type( 'variation' ) ) {
				throw new \RuntimeException( 'Las variaciones se duplican junto con su producto.' );
			}
			if ( ! class_exists( 'WC_Admin_Duplicate_Product' ) ) {
				require_once WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php';
			}
			return ( new \WC_Admin_Duplicate_Product() )->product_duplicate( $object )->get_id();
		}
		if ( 'coupon' === $this->engine ) {
			$copy = clone $object;
			$copy->set_id( 0 );
			$base = $object->get_code() . '-copia';
			$code = $base;
			for ( $i = 2; wc_get_coupon_id_by_code( $code ); $i++ ) {
				$code = $base . '-' . $i;
			}
			$copy->set_code( $code );
			$copy->set_usage_count( 0 );
			$copy->set_used_by( array() );
			$copy->set_status( 'draft' );
			$copy->set_date_created( null );
			return $copy->save();
		}
		$data = array( 'post_status' => 'draft', 'post_title' => $object->post_title . ' (copia)', 'post_author' => get_current_user_id() );
		foreach ( array( 'post_type', 'post_content', 'post_excerpt', 'post_parent', 'menu_order', 'comment_status', 'ping_status', 'post_password' ) as $key ) {
			$data[ $key ] = $object->$key;
		}
		$new = self::check( wp_insert_post( wp_slash( $data ), true ) );
		foreach ( get_object_taxonomies( $this->type ) as $tax ) {
			wp_set_object_terms( $new, wp_get_object_terms( $id, $tax, array( 'fields' => 'ids' ) ), $tax );
		}
		foreach ( get_post_meta( $id ) as $key => $list ) {
			if ( in_array( $key, array( '_edit_lock', '_edit_last', '_wp_old_slug' ), true ) ) {
				continue;
			}
			foreach ( $list as $value ) {
				add_post_meta( $new, $key, wp_slash( maybe_unserialize( $value ) ) );
			}
		}
		return (int) $new;
	}

	/** Devuelve false si el registro ya no existía. */
	public function delete( $id, $permanent = false ) {
		$object = $this->load( $id );
		if ( ! $object ) {
			return false;
		}
		$this->authorize( $id, true );
		if ( ! $permanent && ! $this->supports( 'trash' ) ) {
			throw new \RuntimeException( 'Este tipo de registro no tiene papelera.' );
		}
		if ( ! $permanent && 'order' !== $this->engine && ! EMPTY_TRASH_DAYS ) {
			throw new \RuntimeException( 'La papelera está desactivada en este sitio.' );
		}
		switch ( $this->engine ) {
			case 'order':
				$done = $object->delete( $permanent );
				break;
			case 'product':
				$done = $permanent ? $object->delete( true ) : wp_trash_post( $id );
				break;
			case 'user':
				if ( get_current_user_id() === (int) $id ) {
					throw new \RuntimeException( 'No puede eliminar su propio usuario.' );
				}
				require_once ABSPATH . 'wp-admin/includes/user.php';
				$done = wp_delete_user( $id, get_current_user_id() );
				break;
			case 'term':
				$done = self::check( wp_delete_term( $id, $object->taxonomy ) );
				if ( 0 === $done ) {
					throw new \RuntimeException( 'No se puede eliminar el término predeterminado.' );
				}
				break;
			default:
				$done = 'attachment' === $this->type ? wp_delete_attachment( $id, true ) : ( $permanent ? wp_delete_post( $id, true ) : wp_trash_post( $id ) );
		}
		if ( ! $done ) {
			throw new \RuntimeException( 'WordPress no pudo eliminar el registro.' );
		}
		return true;
	}

	public function restore( $id ) {
		$this->authorize( $id, true );
		if ( 'order' === $this->engine ) {
			$order = wc_get_order( $id );
			$ok    = $order && 'trash' === $order->get_status() && $order->untrash();
		} else {
			// wp_untrash_post deja las entradas como borrador salvo que se pida el estado original.
			$keep = function ( $status, $post_id, $previous ) {
				return $previous;
			};
			add_filter( 'wp_untrash_post_status', $keep, 99, 3 );
			$ok = 'trash' === get_post_status( $id ) && wp_untrash_post( $id );
			remove_filter( 'wp_untrash_post_status', $keep, 99 );
		}
		if ( ! $ok ) {
			throw new \RuntimeException( 'El registro ya no está en la papelera.' );
		}
	}

	public function find_by_sku( $sku ) {
		return 'product' === $this->engine && '' !== trim( (string) $sku ) ? (int) wc_get_product_id_by_sku( $sku ) : 0;
	}

	/* ---------- Edición masiva ---------- */

	/** Operaciones válidas por tipo de columna. */
	public static function operations( $type ) {
		$text = array( 'set', 'append', 'prepend', 'replace', 'copy', 'copy_record', 'clear' );
		$map  = array(
			'text'     => $text,
			'longtext' => $text,
			'number'   => array( 'set', 'inc', 'dec', 'inc_pct', 'dec_pct', 'round', 'copy', 'copy_record', 'clear' ),
			'select'   => array( 'set', 'copy', 'copy_record' ),
			'bool'     => array( 'set', 'copy', 'copy_record' ),
			'multi'    => array( 'add', 'remove', 'set', 'copy_record', 'clear' ),
			'date'     => array( 'set', 'days', 'copy', 'copy_record', 'clear' ),
			'datetime' => array( 'set', 'days', 'copy', 'copy_record', 'clear' ),
			'image'    => array( 'set', 'copy_record', 'clear' ),
		);
		return $map[ $type ] ?? array();
	}

	public function validate_actions( $actions ) {
		$clean = array();
		foreach ( (array) $actions as $action ) {
			$col = $this->col( (string) ( $action['field'] ?? '' ) );
			$op  = (string) ( $action['op'] ?? '' );
			if ( ! $col['edit'] || ! in_array( $op, self::operations( $col['type'] ), true ) ) {
				throw new \InvalidArgumentException( "Operación no válida para «{$col['label']}»." );
			}
			$value = $action['value'] ?? '';
			if ( in_array( $op, array( 'inc', 'dec', 'inc_pct', 'dec_pct', 'round', 'days', 'copy_record' ), true ) ) {
				$value = self::number( $value );
				if ( '' === $value ) {
					throw new \InvalidArgumentException( "Falta un número en la acción de «{$col['label']}»." );
				}
			} elseif ( 'copy' === $op ) {
				$this->col( (string) $value );
			} elseif ( in_array( $op, array( 'set', 'add', 'remove' ), true ) ) {
				$value = $this->normalize( $col, $value );
				if ( '' === $value && 'number' === $col['type'] ) {
					throw new \InvalidArgumentException( "Falta el valor de «{$col['label']}» (use «Vaciar» para borrarlo)." );
				}
			} elseif ( 'replace' === $op && '' === (string) $value ) {
				throw new \InvalidArgumentException( 'Indique el texto que desea buscar.' );
			}
			if ( 'copy_record' === $op && ! $this->load( $value ) ) {
				throw new \InvalidArgumentException( "El registro de origen #{$value} no existe." );
			}
			$clean[] = array( 'field' => $col['key'], 'op' => $op, 'value' => $value, 'value2' => (string) ( $action['value2'] ?? '' ) );
		}
		if ( ! $clean ) {
			throw new \InvalidArgumentException( 'Agregue al menos una acción.' );
		}
		return $clean;
	}

	public function apply( $id, $actions ) {
		$product = 'product' === $this->engine ? $this->load( $id ) : null;
		if ( $product ) {
			// Productos y variaciones se editan juntos: a cada uno se le aplica solo lo que le corresponde.
			$skip    = $product->is_type( 'variation' ) ? self::PARENT_ONLY : ( $product->is_type( array( 'variable', 'grouped' ) ) ? self::PRICES : array() );
			$actions = array_filter(
				$actions,
				function ( $action ) use ( $skip ) {
					return ! in_array( $action['field'], $skip, true );
				}
			);
		}
		return $this->update(
			$id,
			function ( $get ) use ( $actions ) {
				$values = array();
				foreach ( $actions as $action ) {
					$key            = $action['field'];
					$current        = $values[ $key ] ?? $get( $key );
					$values[ $key ] = $this->compute( $action, $current, $values, $get );
				}
				return $values;
			}
		);
	}

	private function compute( $action, $current, $values, $get ) {
		$col = $this->col( $action['field'] );
		$arg = $action['value'];
		switch ( $action['op'] ) {
			case 'set':
				return $arg;
			case 'clear':
				return 'multi' === $col['type'] ? array() : '';
			case 'append':
				return $current . $arg;
			case 'prepend':
				return $arg . $current;
			case 'replace':
				return str_replace( $arg, $action['value2'], $current );
			case 'copy':
				$source = $values[ $arg ] ?? $get( $arg );
				return is_array( $source ) ? implode( ', ', $source ) : ( is_bool( $source ) ? (int) $source : $source );
			case 'copy_record':
				$row = $this->read( (int) $arg, array( $col['key'] ) );
				if ( ! $row ) {
					throw new \RuntimeException( 'El registro de origen ya no existe.' );
				}
				return $row[ $col['key'] ];
			case 'add':
				return array_merge( $current, $arg );
			case 'remove':
				return array_values( array_diff( $current, $arg ) );
			case 'days':
				if ( '' === $current ) {
					return '';
				}
				return date_create_immutable( $current, wp_timezone() )->modify( (int) $arg . ' days' )->format( 'date' === $col['type'] ? 'Y-m-d' : 'Y-m-d H:i' );
		}
		// Operaciones aritméticas: un valor vacío (sin precio, sin stock) sigue vacío.
		if ( '' === $current ) {
			return '';
		}
		$number = (float) $current;
		$arg    = (float) $arg;
		switch ( $action['op'] ) {
			case 'inc':
				$number += $arg;
				break;
			case 'dec':
				$number -= $arg;
				break;
			case 'inc_pct':
				$number *= 1 + $arg / 100;
				break;
			case 'dec_pct':
				$number *= 1 - $arg / 100;
				break;
			case 'round':
				$number = $arg > 0 ? round( $number / $arg ) * $arg : $number;
		}
		$decimals = in_array( $col['key'], array( 'regular_price', 'sale_price', 'amount', 'minimum_amount', 'maximum_amount' ), true ) ? wc_get_price_decimals() : 4;
		$text     = number_format( $number, $decimals, '.', '' );
		return false !== strpos( $text, '.' ) ? rtrim( rtrim( $text, '0' ), '.' ) : $text;
	}
}

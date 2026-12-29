<?php
namespace GestorMasivo;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB -- las expresiones provienen del esquema interno; los valores siempre pasan por prepare().

/** Traduce búsqueda, filtros y orden a SQL. */
class Query {
	private $type;
	private $engine;
	private $cols;
	private $args;
	private $id;

	public function __construct( $type, $args ) {
		$types        = Schema::types();
		$this->type   = $type;
		$this->engine = $types[ $type ]['engine'];
		$this->cols   = Schema::columns( $type );
		$this->args   = $args;
		$this->id     = 'term' === $this->engine ? 'b.term_id' : ( 'order' === $this->engine && Schema::hpos() ? 'b.id' : 'b.ID' );
	}

	public function ids( $limit, $offset = 0 ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( "SELECT {$this->id} " . $this->from_where() . $this->order() . $wpdb->prepare( ' LIMIT %d OFFSET %d', $limit, $offset ) ) );
	}

	public function count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) ' . $this->from_where() );
	}

	/** SELECT listo para llenar la cola de una tarea sin cargar los IDs en memoria. */
	public function insert_select( $task_id ) {
		return 'SELECT ' . (int) $task_id . ", {$this->id} " . $this->from_where();
	}

	private function hpos_order() {
		return 'order' === $this->engine && Schema::hpos();
	}

	private function from_where() {
		global $wpdb;
		$where = array();
		if ( 'user' === $this->engine ) {
			$from = "FROM {$wpdb->users} b";
			if ( is_multisite() ) {
				$where[] = $wpdb->prepare( "EXISTS (SELECT 1 FROM {$wpdb->usermeta} x WHERE x.user_id=b.ID AND x.meta_key=%s)", $wpdb->get_blog_prefix() . 'capabilities' );
			}
		} elseif ( 'term' === $this->engine ) {
			$from    = "FROM {$wpdb->terms} b JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=b.term_id";
			$where[] = $wpdb->prepare( 'tt.taxonomy=%s', substr( $this->type, 4 ) );
		} elseif ( $this->hpos_order() ) {
			$from    = "FROM {$wpdb->prefix}wc_orders b";
			$where[] = "b.type='shop_order'";
			$where[] = "b.status NOT IN ('trash','auto-draft','wc-checkout-draft')";
		} else {
			$from  = "FROM {$wpdb->posts} b";
			$types = 'product' === $this->type && ! empty( $this->args['variations'] ) ? array( 'product', 'product_variation' ) : array( $this->type );
			$where[] = "b.post_type IN ('" . implode( "','", array_map( 'esc_sql', $types ) ) . "')";
			$where[] = "b.post_status NOT IN ('trash','auto-draft','wc-checkout-draft')";
			if ( count( $types ) > 1 ) {
				$where[] = "(b.post_type='product' OR EXISTS (SELECT 1 FROM {$wpdb->posts} pp WHERE pp.ID=b.post_parent AND pp.post_type='product' AND pp.post_status<>'trash'))";
			}
		}
		$search = trim( (string) ( $this->args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$where[] = $this->search( $search );
		}
		$filter = $this->filter( $this->args['filter'] ?? array() );
		if ( $filter ) {
			$where[] = $filter;
		}
		return $from . ( $where ? ' WHERE ' . implode( ' AND ', $where ) : '' );
	}

	private function order() {
		$col = $this->cols[ $this->args['sort'] ?? '' ] ?? null;
		$dir = 'asc' === strtolower( (string) ( $this->args['dir'] ?? '' ) ) ? 'ASC' : 'DESC';
		if ( $col && $col['src'] && 'multi' !== $col['type'] ) {
			$expr = $this->expr( $col );
			if ( 'number' === $col['type'] || 'ts' === ( $col['dt'] ?? '' ) ) {
				$expr = "CAST(NULLIF($expr,'') AS DECIMAL(20,4))";
			}
			return " ORDER BY $expr $dir, {$this->id} $dir";
		}
		if ( 'product' === $this->type && ! empty( $this->args['variations'] ) ) {
			return " ORDER BY IF(b.post_type='product_variation',b.post_parent,b.ID) $dir, b.post_type='product_variation', b.menu_order, b.ID";
		}
		return " ORDER BY {$this->id} $dir";
	}

	/** Expresión SQL escalar para una columna. */
	private function expr( $col ) {
		global $wpdb;
		$src = $col['src'];
		switch ( $src[0] ) {
			case 'col':
				return 'b.' . $src[1];
			case 'tt':
				return 'tt.' . $src[1];
			case 'meta':
				$map = array(
					'user' => array( $wpdb->usermeta, 'user_id' ),
					'term' => array( $wpdb->termmeta, 'term_id' ),
				);
				list( $table, $fk ) = $map[ $this->engine ] ?? ( $this->hpos_order() ? array( $wpdb->prefix . 'wc_orders_meta', 'order_id' ) : array( $wpdb->postmeta, 'post_id' ) );
				return $wpdb->prepare( "(SELECT m.meta_value FROM $table m WHERE m.$fk={$this->id} AND m.meta_key=%s LIMIT 1)", $src[1] );
			case 'addr':
				return "(SELECT a.{$src[2]} FROM {$wpdb->prefix}wc_order_addresses a WHERE a.order_id=b.id AND a.address_type='{$src[1]}' LIMIT 1)";
			case 'op':
				return "(SELECT o.{$src[1]} FROM {$wpdb->prefix}wc_order_operational_data o WHERE o.order_id=b.id LIMIT 1)";
			case 'flag':
				return $wpdb->prepare( "(SELECT COUNT(*) FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} x ON x.term_taxonomy_id=r.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id=x.term_id WHERE r.object_id=b.ID AND x.taxonomy=%s AND t.slug=%s)", $src[1], $src[2] );
			case 'term_id':
				return $wpdb->prepare( "COALESCE((SELECT x.term_id FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} x ON x.term_taxonomy_id=r.term_taxonomy_id WHERE r.object_id=b.ID AND x.taxonomy=%s LIMIT 1),0)", $src[1] );
			case 'product_type':
				return "IF(b.post_type='product_variation','variation',COALESCE((SELECT t.slug FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} x ON x.term_taxonomy_id=r.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id=x.term_id WHERE r.object_id=b.ID AND x.taxonomy='product_type' LIMIT 1),'simple'))";
			case 'role':
				return $wpdb->prepare( "(SELECT m.meta_value FROM {$wpdb->usermeta} m WHERE m.user_id=b.ID AND m.meta_key=%s LIMIT 1)", $wpdb->get_blog_prefix() . 'capabilities' );
		}
		return "''";
	}

	private function search( $text ) {
		global $wpdb;
		$keys = array(
			'product' => array( 'name', 'sku', 'global_unique_id' ),
			'order'   => array( 'billing_first_name', 'billing_last_name', 'billing_email', 'billing_phone', 'billing_company', 'transaction_id' ),
			'coupon'  => array( 'code', 'description' ),
			'user'    => array( 'user_login', 'user_email', 'display_name', 'meta:first_name', 'meta:last_name' ),
			'term'    => array( 'name', 'slug' ),
			'post'    => array( 'post_title', 'post_name', 'post_content' ),
		);
		$and = array();
		// Cada palabra debe aparecer en alguno de los campos: así "ana perez" encuentra nombre + apellido.
		foreach ( array_slice( preg_split( '/\s+/u', $text ), 0, 8 ) as $word ) {
			$or = array();
			foreach ( $keys[ $this->engine ] as $key ) {
				if ( isset( $this->cols[ $key ] ) ) {
					$or[] = $wpdb->prepare( $this->esc( $this->expr( $this->cols[ $key ] ) ) . ' LIKE %s', '%' . $wpdb->esc_like( $word ) . '%' );
				}
			}
			if ( 'product' === $this->type && ! empty( $this->args['variations'] ) ) {
				// Al encontrar un producto se listan también sus variaciones.
				$like = '%' . $wpdb->esc_like( $word ) . '%';
				$or[] = $wpdb->prepare( "(b.post_type='product_variation' AND EXISTS (SELECT 1 FROM {$wpdb->posts} q LEFT JOIN {$wpdb->postmeta} k ON k.post_id=q.ID AND k.meta_key='_sku' WHERE q.ID=b.post_parent AND (q.post_title LIKE %s OR k.meta_value LIKE %s)))", $like, $like );
			}
			if ( ctype_digit( ltrim( $word, '#' ) ) ) {
				$or[] = $wpdb->prepare( "{$this->id}=%d", ltrim( $word, '#' ) );
			}
			$and[] = '(' . implode( ' OR ', $or ) . ')';
		}
		return implode( ' AND ', $and );
	}

	/** Una expresión ya preparada puede contener %: se escapa antes de volver a pasar por prepare(). */
	private function esc( $expr ) {
		return str_replace( '%', '%%', $expr );
	}

	private function filter( $filter ) {
		$parts = array();
		foreach ( (array) ( $filter['groups'] ?? array() ) as $group ) {
			$rules = array();
			foreach ( (array) ( $group['rules'] ?? array() ) as $rule ) {
				$rules[] = $this->rule( $rule );
			}
			if ( $rules ) {
				$parts[] = '(' . implode( 'or' === strtolower( $group['op'] ?? 'and' ) ? ' OR ' : ' AND ', $rules ) . ')';
			}
		}
		return $parts ? '(' . implode( 'or' === strtolower( $filter['op'] ?? 'and' ) ? ' OR ' : ' AND ', $parts ) . ')' : '';
	}

	/** Una regla inválida es un error: ignorarla ampliaría en silencio el alcance de una edición masiva. */
	private function rule( $rule ) {
		global $wpdb;
		$key   = (string) ( $rule['field'] ?? '' );
		$op    = (string) ( $rule['op'] ?? '' );
		$value = $rule['value'] ?? '';
		if ( 'id' === $key ) {
			$ids = wp_parse_id_list( is_array( $value ) ? implode( ',', $value ) : (string) $value );
			return "{$this->id} " . ( 'not_in' === $op ? 'NOT IN' : 'IN' ) . ' (' . ( $ids ? implode( ',', $ids ) : '0' ) . ')';
		}
		$col = $this->cols[ $key ] ?? null;
		if ( ! $col || ! $col['src'] ) {
			throw new \InvalidArgumentException( "No se puede filtrar por el campo «{$key}»." );
		}
		if ( 'multi' === $col['type'] ) {
			return $this->multi_rule( $col, $op, $value );
		}
		$expr = $this->expr( $col );
		$e    = $this->esc( $expr );
		if ( 'role' === $col['src'][0] ) {
			$likes = array();
			foreach ( (array) $value as $role ) {
				$likes[] = '' === $role ? "COALESCE($expr,'') IN ('','a:0:{}')" : $wpdb->prepare( "$e LIKE %s", '%' . $wpdb->esc_like( '"' . $role . '"' ) . '%' );
			}
			$sql = '(' . implode( ' OR ', $likes ? $likes : array( '0' ) ) . ')';
			return 'neq' === $op ? "NOT COALESCE($sql,0)" : $sql;
		}
		if ( 'empty' === $op ) {
			return 'datetime' === $col['type'] && 'ts' !== ( $col['dt'] ?? '' ) ? "($expr IS NULL)" : "($expr IS NULL OR $expr='')";
		}
		if ( 'not_empty' === $op ) {
			return 'datetime' === $col['type'] && 'ts' !== ( $col['dt'] ?? '' ) ? "($expr IS NOT NULL)" : "($expr IS NOT NULL AND $expr<>'')";
		}
		switch ( $col['type'] ) {
			case 'number':
			case 'image':
				$n    = "CAST(NULLIF($e,'') AS DECIMAL(20,4))";
				$vals = is_array( $value ) ? array_values( $value ) : array( $value );
				$vals = array_map( array( Engine::class, 'number' ), $vals );
				if ( ! isset( $vals[0] ) || '' === $vals[0] || ( 'between' === $op && ( ! isset( $vals[1] ) || '' === $vals[1] ) ) ) {
					throw new \InvalidArgumentException( "Falta un número en el filtro «{$col['label']}»." );
				}
				if ( 'between' === $op ) {
					return $wpdb->prepare( "$n BETWEEN CAST(%s AS DECIMAL(20,4)) AND CAST(%s AS DECIMAL(20,4))", $vals[0], $vals[1] );
				}
				$ops = array( 'eq' => '=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=' );
				if ( 'neq' === $op ) {
					return $wpdb->prepare( "($n IS NULL OR $n<>CAST(%s AS DECIMAL(20,4)))", $vals[0] );
				}
				$this->need( isset( $ops[ $op ] ), $col );
				return $wpdb->prepare( "$n{$ops[$op]}CAST(%s AS DECIMAL(20,4))", $vals[0] );
			case 'date':
			case 'datetime':
				return $this->date_rule( $col, $e, $op, $value );
			case 'bool':
				$this->need( in_array( $op, array( 'eq', 'neq' ), true ), $col );
				$want  = Engine::boolean( $value ) === ( 'eq' === $op );
				$store = $col['store'] ?? 'yesno';
				$test  = 'int' === $store ? "$expr>0" : ( 'openclosed' === $store ? "$expr='open'" : "$expr='yes'" );
				return $want ? "COALESCE($test,0)" : "NOT COALESCE($test,0)";
			case 'select':
				$this->need( in_array( $op, array( 'eq', 'neq' ), true ), $col );
				$vals = array_map( 'strval', (array) $value );
				$this->need( (bool) $vals, $col );
				$sql = $wpdb->prepare( "COALESCE($e,'') IN (" . implode( ',', array_fill( 0, count( $vals ), '%s' ) ) . ')', $vals );
				return 'neq' === $op ? "NOT $sql" : $sql;
		}
		$value = is_array( $value ) ? implode( ' ', $value ) : (string) $value;
		$like  = $wpdb->esc_like( $value );
		$c     = "COALESCE($e,'')";
		switch ( $op ) {
			case 'eq':
				return $wpdb->prepare( "$c=%s", $value );
			case 'neq':
				return $wpdb->prepare( "$c<>%s", $value );
			case 'contains':
				return $wpdb->prepare( "$c LIKE %s", "%$like%" );
			case 'not_contains':
				return $wpdb->prepare( "$c NOT LIKE %s", "%$like%" );
			case 'starts':
				return $wpdb->prepare( "$c LIKE %s", "$like%" );
			case 'ends':
				return $wpdb->prepare( "$c LIKE %s", "%$like" );
		}
		$this->need( false, $col );
	}

	private function need( $ok, $col ) {
		if ( ! $ok ) {
			throw new \InvalidArgumentException( "Filtro incompleto o no válido en «{$col['label']}»." );
		}
	}

	private function date_rule( $col, $e, $op, $value ) {
		global $wpdb;
		$vals   = is_array( $value ) ? array_values( $value ) : array( $value );
		$bounds = array();
		foreach ( $vals as $val ) {
			$day = date_create_immutable( (string) $val, wp_timezone() );
			$this->need( $val && $day, $col );
			$bounds[] = array( $day->setTime( 0, 0 ), $day->setTime( 0, 0 )->modify( '+1 day' ) );
		}
		$mode = $col['dt'] ?? 'local';
		$fmt  = function ( $date ) use ( $mode ) {
			if ( 'ts' === $mode ) {
				return (string) $date->getTimestamp();
			}
			return ( 'gmt' === $mode ? $date->setTimezone( new \DateTimeZone( 'UTC' ) ) : $date )->format( 'Y-m-d H:i:s' );
		};
		$x = 'ts' === $mode ? "CAST(NULLIF($e,'') AS SIGNED)" : $e;
		$p = 'ts' === $mode ? '%d' : '%s';
		switch ( $op ) {
			case 'eq':
				return $wpdb->prepare( "($x>=$p AND $x<$p)", $fmt( $bounds[0][0] ), $fmt( $bounds[0][1] ) );
			case 'lt':
				return $wpdb->prepare( "$x<$p", $fmt( $bounds[0][0] ) );
			case 'gt':
				return $wpdb->prepare( "$x>=$p", $fmt( $bounds[0][1] ) );
			case 'between':
				$this->need( isset( $bounds[1] ), $col );
				return $wpdb->prepare( "($x>=$p AND $x<$p)", $fmt( $bounds[0][0] ), $fmt( $bounds[1][1] ) );
		}
		$this->need( false, $col );
	}

	private function multi_rule( $col, $op, $value ) {
		global $wpdb;
		$tax    = $col['src'][1];
		$object = 'product' === $this->engine ? "IN (b.ID, IF(b.post_type='product_variation',b.post_parent,0))" : '=b.ID';
		$base   = $wpdb->prepare( "SELECT 1 FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} x ON x.term_taxonomy_id=r.term_taxonomy_id WHERE r.object_id $object AND x.taxonomy=%s", $tax );
		if ( 'empty' === $op || 'not_empty' === $op ) {
			return ( 'empty' === $op ? 'NOT ' : '' ) . "EXISTS ($base)";
		}
		$ids = wp_parse_id_list( $value );
		$this->need( $ids && in_array( $op, array( 'has', 'not_has' ), true ), $col );
		if ( is_taxonomy_hierarchical( $tax ) ) {
			foreach ( $ids as $id ) {
				$children = get_term_children( $id, $tax );
				$ids      = is_wp_error( $children ) ? $ids : array_merge( $ids, $children );
			}
		}
		return ( 'not_has' === $op ? 'NOT ' : '' ) . "EXISTS ($base AND x.term_id IN (" . implode( ',', array_map( 'intval', $ids ) ) . '))';
	}
}

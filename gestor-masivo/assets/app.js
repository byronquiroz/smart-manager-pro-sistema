/* Gestor Masivo — interfaz de planilla. Sin dependencias salvo wp.apiFetch y wp.media. */
( function () {
	'use strict';
	const G = window.GMAS;
	const app = document.getElementById( 'gmas-app' );
	let ROW = 38;
	const PER = 100, CHECK_W = 40, ID_W = 74;

	/* ---------- Utilidades ---------- */
	function h( tag, props, ...kids ) {
		const el = document.createElement( tag );
		for ( const [ k, v ] of Object.entries( props || {} ) ) {
			if ( v === null || v === undefined || v === false ) continue;
			if ( k.startsWith( 'on' ) ) el.addEventListener( k.slice( 2 ), v );
			else if ( k === 'style' ) Object.assign( el.style, v );
			else if ( k in el && ! k.startsWith( 'aria' ) && k !== 'list' && k !== 'role' ) el[ k ] = v;
			else el.setAttribute( k, v === true ? '' : v );
		}
		el.append( ...kids.flat( 3 ).filter( ( k ) => k !== null && k !== undefined && k !== false ) );
		return el;
	}
	const api = ( path, data, method ) => wp.apiFetch( { path: G.ns + path, method: method || ( data ? 'POST' : 'GET' ), data } );
	const nf = ( n ) => Number( n ).toLocaleString();
	const wait = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );
	const same = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );
	const plural = ( n, one, many ) => nf( n ) + ' ' + ( n === 1 ? one : many );
	const btn = ( label, onclick, cls, extra ) => h( 'button', { type: 'button', className: 'button ' + ( cls || '' ), onclick, ...extra }, label );
	const toasts = h( 'div', { className: 'gmas-toasts', role: 'status', 'aria-live': 'polite' } );
	function toast( text, bad, action ) {
		const t = h( 'div', { className: 'gmas-toast' + ( bad ? ' is-bad' : '' ) }, h( 'span', {}, text ),
			action && h( 'button', { type: 'button', onclick: () => { t.remove(); action[ 1 ](); } }, action[ 0 ] ),
			h( 'button', { type: 'button', 'aria-label': 'Cerrar aviso', onclick: () => t.remove() }, '×' ) );
		toasts.append( t );
		setTimeout( () => t.remove(), bad ? 12000 : 7000 );
	}
	const fail = ( e ) => toast( ( e && e.message ) || 'No se pudo conectar con el servidor.', true );

	/** Diálogo modal; build(body, close) puede devolver los botones del pie. */
	function dialog( title, build, wide ) {
		const body = h( 'div', { className: 'gmas-dlg-body' } );
		const foot = h( 'div', { className: 'gmas-dlg-foot' } );
		const d = h( 'dialog', { className: 'gmas-dlg' + ( wide ? ' is-wide' : '' ), 'aria-label': title },
			h( 'div', { className: 'gmas-dlg-head' }, h( 'h2', {}, title ), h( 'button', { type: 'button', className: 'gmas-x', 'aria-label': 'Cerrar', onclick: () => d.close() }, '×' ) ), body, foot );
		// Cierre temporal (biblioteca de medios): el diálogo volverá a abrirse con su contenido.
		d.addEventListener( 'close', ( e ) => { if ( d.away ) e.stopImmediatePropagation(); } );
		d.addEventListener( 'close', () => { d.remove(); grid.focus(); } );
		app.append( d );
		foot.append( ...( build( body, () => d.close(), d ) || [] ).filter( Boolean ) );
		d.showModal();
		d.append( toasts );
		d.addEventListener( 'close', () => app.append( toasts ) );
		return d;
	}
	function ask( title, text, label, danger ) {
		return new Promise( ( resolve ) => {
			let ok = false;
			const d = dialog( title, ( body, close ) => {
				body.append( h( 'p', {}, text ) );
				return [ btn( 'Cancelar', close ), btn( label, () => { ok = true; close(); }, danger ? 'gmas-danger' : 'button-primary' ) ];
			} );
			d.addEventListener( 'close', () => resolve( ok ) );
		} );
	}

	/* ---------- Estado ---------- */
	const S = {
		type: null, schema: null, cols: {}, view: [], rows: [], total: 0, page: 0, end: false, loading: false, seq: 0,
		search: '', filter: null, sort: '', dir: 'desc', variations: false,
		dirty: new Map(), errors: new Map(), history: [], sel: new Set(), all: false,
		cur: { r: 0, c: 0 }, anchor: null, tmp: -1, preset: '',
	};
	const store = {
		get( k ) { try { return JSON.parse( localStorage.getItem( 'gmas:' + G.user + ':' + k ) ); } catch ( e ) { return null; } },
		set( k, v ) { try { localStorage.setItem( 'gmas:' + G.user + ':' + k, JSON.stringify( v ) ); } catch ( e ) { /* almacenamiento bloqueado */ } },
	};
	/** Las variaciones se muestran bajo su producto salvo que el usuario las haya ocultado. */
	const showVars = ( type ) => type === 'product' && store.get( 'variations' ) !== false;
	const query = () => ( { search: S.search, filter: S.filter, sort: S.sort, dir: S.dir, variations: S.variations } );
	const colList = () => S.view.map( ( v ) => S.cols[ v.key ] );
	const dirtyCount = () => [ ...S.dirty.values() ].reduce( ( n, o ) => n + Object.keys( o ).length, 0 );
	const val = ( row, key ) => { const d = S.dirty.get( row.id ); return d && key in d ? d[ key ] : row[ key ]; };

	const PREDEF = {
		product: [
			{ name: 'Stock', data: { cols: [ 'image_id', 'name', 'type', 'sku', 'manage_stock', 'stock_quantity', 'stock_status', 'backorders', 'low_stock_amount' ], variations: true } },
			{ name: 'Lista de precios', data: { cols: [ 'image_id', 'name', 'type', 'sku', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to' ], variations: true } },
			{ name: 'Borradores', data: { rule: [ 'status', 'eq', 'draft' ] } },
			{ name: 'Agotados', data: { rule: [ 'stock_status', 'eq', 'outofstock' ], variations: true } },
		],
		shop_order: [
			{ name: 'Por enviar', data: { rule: [ 'status', 'eq', 'wc-processing' ], cols: [ 'status', 'date_created', 'billing_first_name', 'billing_last_name', 'items', 'shipping_method', 'shipping_address_1', 'shipping_city', 'shipping_state', 'billing_phone', 'customer_note' ] } },
		],
		shop_coupon: [ { name: 'Caducados', data: { rule: [ 'date_expires', 'lt', 'hoy' ] } } ],
		attachment: [ { name: 'Medios sin adjuntar', data: { rule: [ 'post_parent', 'eq', '0' ] } } ],
		user: [ { name: 'Clientes', data: { rule: [ 'role', 'eq', 'customer' ] } } ],
	};
	const OPS = {
		text: [ [ 'contains', 'contiene' ], [ 'not_contains', 'no contiene' ], [ 'eq', 'es igual a' ], [ 'neq', 'no es igual a' ], [ 'starts', 'empieza con' ], [ 'ends', 'termina con' ], [ 'empty', 'está vacío' ], [ 'not_empty', 'no está vacío' ] ],
		number: [ [ 'eq', '=' ], [ 'neq', '≠' ], [ 'gt', '>' ], [ 'gte', '≥' ], [ 'lt', '<' ], [ 'lte', '≤' ], [ 'between', 'entre' ], [ 'empty', 'está vacío' ], [ 'not_empty', 'no está vacío' ] ],
		date: [ [ 'eq', 'es el día' ], [ 'lt', 'antes de' ], [ 'gt', 'después de' ], [ 'between', 'entre' ], [ 'empty', 'está vacío' ], [ 'not_empty', 'no está vacío' ] ],
		select: [ [ 'eq', 'es' ], [ 'neq', 'no es' ] ],
		bool: [ [ 'eq', 'es' ] ],
		multi: [ [ 'has', 'incluye alguno de' ], [ 'not_has', 'no incluye' ], [ 'empty', 'está vacío' ], [ 'not_empty', 'no está vacío' ] ],
		image: [ [ 'empty', 'está vacío' ], [ 'not_empty', 'no está vacío' ] ],
	};
	OPS.longtext = OPS.text;
	OPS.datetime = OPS.date;
	const BULK = {
		set: 'Establecer en', append: 'Agregar al final', prepend: 'Agregar al inicio', replace: 'Buscar y reemplazar', copy: 'Copiar desde el campo', copy_record: 'Copiar desde el registro (ID)', clear: 'Vaciar',
		inc: 'Aumentar en', dec: 'Disminuir en', inc_pct: 'Aumentar en %', dec_pct: 'Disminuir en %', round: 'Redondear al múltiplo de', add: 'Agregar', remove: 'Quitar', days: 'Sumar días (use − para restar)',
	};

	/* ---------- Estructura ---------- */
	const panelSel = h( 'select', { 'aria-label': 'Panel', className: 'gmas-panel', onchange: () => openPanel( panelSel.value ) },
		Object.entries( G.panels ).map( ( [ k, l ] ) => h( 'option', { value: k }, l ) ) );
	const viewSel = h( 'select', { 'aria-label': 'Vista', onchange: () => pickView( viewSel.value ) } );
	let typing;
	const searchBox = h( 'input', { type: 'search', placeholder: 'Buscar', 'aria-label': 'Buscar', oninput: () => { clearTimeout( typing ); typing = setTimeout( () => change( { search: searchBox.value.trim() } ), 350 ); } } );
	const filterBtn = btn( 'Filtros', () => filterDialog() );
	const varBox = h( 'input', { type: 'checkbox', onchange: async () => { const on = varBox.checked; if ( await change( { variations: on } ) ) store.set( 'variations', on ); } } );
	const varLabel = h( 'label', { className: 'gmas-check' }, varBox, 'Mostrar variaciones' );
	const saveBtn = btn( 'Guardar', () => save(), 'button-primary' );
	const discardBtn = btn( 'Descartar', async () => {
		if ( await ask( 'Descartar cambios', `Se perderán ${ plural( dirtyCount(), 'cambio', 'cambios' ) } sin guardar.`, 'Descartar cambios', true ) ) discard();
	} );
	const addBtn = btn( 'Agregar', addRow );
	const bulkBtn = btn( 'Edición masiva', () => bulkDialog() );
	const dupBtn = btn( 'Duplicar', () => action( 'duplicate' ) );
	const delBtn = btn( 'Eliminar', () => deleteDialog() );
	const invoiceBtn = btn( 'Facturas', () => needSelection() && submit( 'gmas_invoices', { type: S.type, ...scope(), query: query() }, true ) );
	const exportBtn = btn( 'Exportar', () => exportDialog() );
	const importBtn = btn( 'Importar', () => importDialog() );
	const stockBtn = btn( 'Historial de stock', () => { const row = S.rows[ S.cur.r ]; if ( row && row.id > 0 ) stockDialog( row ); }, '', { title: 'Movimientos de stock de la fila activa' } );
	const colsBtn = btn( 'Columnas', () => columnsDialog() );
	const zenBtn = btn( 'Pantalla completa', () => {
		const on = document.body.classList.toggle( 'gmas-zen' );
		zenBtn.textContent = on ? 'Salir de pantalla completa' : 'Pantalla completa';
		draw();
	} );
	const head = h( 'div', { className: 'gmas-head', role: 'row' } );
	const canvas = h( 'div', { className: 'gmas-canvas', role: 'rowgroup' } );
	const empty = h( 'div', { className: 'gmas-empty' } );
	const grid = h( 'div', { className: 'gmas-grid', role: 'grid', tabIndex: 0, 'aria-label': 'Planilla' }, head, canvas );
	const info = h( 'span' ), chips = h( 'span', { className: 'gmas-chips' } );
	const heading = h( 'h1', { className: 'screen-reader-text' }, 'Gestor Masivo' );
	app.replaceChildren( heading,
		h( 'div', { className: 'gmas-bar' }, panelSel, viewSel, btn( 'Guardar vista', () => saveViewDialog() ), searchBox, filterBtn, varLabel, h( 'span', { className: 'gmas-grow' } ), btn( 'Tareas', () => tasksDialog() ), G.admin && btn( 'Ajustes', () => settingsDialog() ), btn( 'Atajos', helpDialog ), zenBtn ),
		h( 'div', { className: 'gmas-bar' }, saveBtn, discardBtn, h( 'span', { className: 'gmas-sep' } ), addBtn, bulkBtn, dupBtn, delBtn, h( 'span', { className: 'gmas-sep' } ), exportBtn, importBtn, invoiceBtn, stockBtn, colsBtn ),
		h( 'div', { className: 'gmas-frame' }, grid, empty ),
		h( 'div', { className: 'gmas-status' }, info, chips ), toasts );

	/* ---------- Carga ---------- */
	async function openPanel( type ) {
		if ( S.dirty.size && ! ( await ask( 'Cambios sin guardar', `Hay ${ plural( dirtyCount(), 'cambio', 'cambios' ) } sin guardar en este panel. Si continúa, se perderán.`, 'Cambiar de panel', true ) ) ) {
			panelSel.value = S.type;
			return;
		}
		try {
			const schema = await api( '/schema?type=' + encodeURIComponent( type ) );
			Object.assign( S, { type, schema, search: '', filter: null, sort: '', dir: 'desc', variations: showVars( type ), preset: '', cols: {} } );
			ROW = type === 'product' ? 54 : 38;
			app.style.setProperty( '--row', ROW + 'px' );
			schema.columns.forEach( ( c ) => ( S.cols[ c.key ] = c ) );
			const saved = store.get( 'cols:' + type );
			if ( type === 'product' && saved && ! store.get( 'desc' ) && ! saved.some( ( v ) => v.key === 'description' ) ) {
				// Diseños guardados antes de la 1.0.3: la descripción se incorpora una sola vez, junto al nombre.
				saved.splice( saved.findIndex( ( v ) => v.key === 'name' ) + 1, 0, { key: 'description', width: 260 } );
				store.set( 'cols:' + type, saved );
			}
			if ( type === 'product' ) store.set( 'desc', 1 );
			S.view = saved && saved.some( ( v ) => S.cols[ v.key ] ) ? saved.filter( ( v ) => S.cols[ v.key ] ) : defaultView();
		} catch ( e ) {
			panelSel.value = S.type || '';
			return fail( e );
		}
		store.set( 'panel', type );
		panelSel.value = type;
		searchBox.value = '';
		searchBox.placeholder = 'Buscar en ' + G.panels[ type ].toLowerCase();
		const can = S.schema.can;
		addBtn.hidden = ! can.create;
		dupBtn.hidden = ! can.duplicate;
		importBtn.hidden = ! can.create;
		varLabel.hidden = type !== 'product';
		stockBtn.hidden = type !== 'product';
		invoiceBtn.hidden = type !== 'shop_order';
		fillViews();
		discard( true );
		reload();
	}
	const defaultView = () => S.schema.columns.filter( ( c ) => c.show ).map( ( c ) => ( { key: c.key, width: c.width } ) );
	const rememberCols = () => { if ( ! S.preset ) store.set( 'cols:' + S.type, S.view ); };

	/** Cambia el alcance de la consulta; las ediciones pendientes se guardan antes para no perderlas de vista. */
	async function change( patch ) {
		if ( S.dirty.size && ! ( await ask( 'Cambios sin guardar', `Guarde o descarte primero ${ plural( dirtyCount(), 'cambio', 'cambios' ) }. ¿Desea descartarlos?`, 'Descartar y continuar', true ) ) ) {
			searchBox.value = S.search;
			varBox.checked = S.variations;
			viewSel.value = S.preset;
			return false;
		}
		discard( true );
		Object.assign( S, patch );
		reload();
		return true;
	}
	function reload() {
		Object.assign( S, { rows: [], total: 0, page: 0, end: false, all: false, cur: { r: 0, c: 0 }, anchor: null, loading: false } );
		S.sel.clear();
		S.seq++;
		varBox.checked = S.variations;
		grid.scrollTop = 0;
		drawHead();
		more();
	}
	async function more() {
		if ( S.loading || S.end ) return;
		const seq = S.seq;
		S.loading = true;
		draw();
		try {
			const r = await api( '/rows', { type: S.type, page: S.page + 1, per_page: PER, cols: S.view.map( ( v ) => v.key ), ...query() } );
			if ( seq !== S.seq ) return;
			const have = new Set( S.rows.map( ( x ) => x.id ) );
			S.rows.push( ...r.rows.filter( ( x ) => ! have.has( x.id ) ) );
			S.page++;
			if ( r.total !== undefined ) S.total = r.total;
			S.end = S.page * PER >= S.total;
		} catch ( e ) {
			if ( seq !== S.seq ) return;
			S.end = true;
			fail( e );
		}
		S.loading = false;
		draw();
	}

	/* ---------- Dibujo ---------- */
	const width = () => CHECK_W + ID_W + S.view.reduce( ( n, v ) => n + v.width, 0 );
	function drawHead() {
		const allBox = h( 'input', { type: 'checkbox', 'aria-label': 'Seleccionar todos los resultados', checked: S.all, onchange: () => { S.all = allBox.checked; S.sel.clear(); draw(); } } );
		head.style.width = width() + 'px';
		const sorter = ( key, label ) => h( 'button', { type: 'button', className: 'gmas-sort', title: 'Ordenar', onclick: () => change( { sort: key, dir: S.sort === key && S.dir === 'asc' ? 'desc' : 'asc' } ) }, label, S.sort === key && h( 'span', { 'aria-hidden': 'true' }, S.dir === 'asc' ? ' ↑' : ' ↓' ) );
		head.replaceChildren(
			h( 'div', { className: 'gmas-c is-check', role: 'columnheader', style: { width: CHECK_W + 'px' } }, allBox ),
			h( 'div', { className: 'gmas-c is-id', role: 'columnheader', style: { width: ID_W + 'px', left: CHECK_W + 'px' } }, sorter( '', 'ID' ) ),
			...S.view.map( ( v, i ) => {
				const c = S.cols[ v.key ];
				const cell = h( 'div', { className: 'gmas-c' + ( c.type === 'number' ? ' is-num' : '' ), role: 'columnheader', draggable: true, title: c.label + ( c.edit ? '' : ' (solo lectura)' ), style: { width: v.width + 'px' },
					'aria-sort': S.sort === c.key ? ( S.dir === 'asc' ? 'ascending' : 'descending' ) : null,
					ondragstart: ( e ) => e.dataTransfer.setData( 'text/plain', String( i ) ), ondragover: ( e ) => e.preventDefault(),
					ondrop: ( e ) => { e.preventDefault(); const from = +e.dataTransfer.getData( 'text/plain' ); S.view.splice( i, 0, S.view.splice( from, 1 )[ 0 ] ); rememberCols(); drawHead(); draw(); } },
				c.sort ? sorter( c.key, c.label ) : h( 'span', {}, c.label ),
				h( 'span', { className: 'gmas-resize', draggable: true, ondragstart: ( e ) => { e.preventDefault(); e.stopPropagation(); }, onpointerdown: ( e ) => {
					e.preventDefault();
					const x = e.clientX, w = v.width, el = e.target;
					el.setPointerCapture( e.pointerId );
					el.onpointermove = ( m ) => { v.width = Math.max( 60, w + m.clientX - x ); cell.style.width = v.width + 'px'; head.style.width = width() + 'px'; draw(); };
					el.onpointerup = () => { el.onpointermove = null; rememberCols(); };
				} } ) );
				return cell;
			} ) );
	}
	const labelOf = ( c, v ) => { const o = c.options && c.options.find( ( x ) => x[ 0 ] === String( v ) ); return o ? o[ 1 ] : String( v ?? '' ); };
	function asText( c, v ) {
		if ( v === null || v === undefined ) return '';
		if ( c.type === 'bool' ) return v ? 'Sí' : 'No';
		if ( c.type === 'multi' ) return ( v || [] ).map( ( x ) => labelOf( c, x ) ).join( ' | ' );
		if ( c.type === 'select' ) return labelOf( c, v );
		return String( v );
	}
	/** Campos con un lápiz visible para editarlos con un solo clic. */
	const PEN = new Set( [ 'name', 'description', 'short_description', 'post_title', 'post_content' ] );
	const plains = new Map();
	const plain = ( s ) => {
		if ( ! /[<&]/.test( s ) ) return s;
		if ( ! plains.has( s ) ) {
			if ( plains.size > 3000 ) plains.clear();
			// Un espacio entre etiquetas evita que se peguen las palabras de bloques contiguos.
			plains.set( s, new DOMParser().parseFromString( s.replace( /</g, ' <' ), 'text/html' ).body.textContent.replace( /\s+/g, ' ' ).trim() );
		}
		return plains.get( s );
	};
	const area = () => { const a = S.anchor || S.cur, b = S.cur; return { r1: Math.min( a.r, b.r ), r2: Math.max( a.r, b.r ), c1: Math.min( a.c, b.c ), c2: Math.max( a.c, b.c ) }; };
	function cellNode( row, r, v, i, box ) {
		const c = S.cols[ v.key ], value = val( row, c.key ), d = S.dirty.get( row.id );
		const active = r === S.cur.r && i === S.cur.c;
		let inner;
		if ( c.type === 'image' ) {
			const src = d && c.key in d ? d[ '_url_' + c.key ] || '' : row[ '_url_' + c.key ];
			inner = src ? h( 'img', { src, alt: '', loading: 'lazy' } ) : h( 'span', { className: 'gmas-dim' }, '—' );
		} else if ( c.type === 'bool' ) inner = h( 'span', { className: value ? 'gmas-yes' : 'gmas-dim' }, value ? 'Sí' : 'No' );
		else if ( c.type === 'multi' ) inner = h( 'span', {}, asText( c, value ).split( ' | ' ).map( ( x ) => x.split( ' > ' ).pop() ).join( ', ' ) );
		else if ( c.key === 'name' && row._variation && ! ( d && c.key in d ) ) inner = h( 'span', { className: 'gmas-varname' }, '— ' + row._variation );
		else inner = h( 'span', {}, c.type === 'longtext' || c.type === 'text' ? plain( String( value ?? '' ) ).slice( 0, 160 ) : asText( c, value ) );
		return h( 'div', { id: active ? 'gmas-active' : null, role: 'gridcell', 'aria-readonly': c.edit ? null : 'true', style: { width: v.width + 'px' },
			title: c.type === 'image' ? null : asText( c, value ).slice( 0, 300 ),
			className: 'gmas-c is-' + c.type + ( active ? ' is-active' : '' ) + ( r >= box.r1 && r <= box.r2 && i >= box.c1 && i <= box.c2 ? ' is-range' : '' ) + ( d && c.key in d ? ' is-dirty' : '' ) + ( c.edit ? '' : ' is-ro' ),
			'data-r': r, 'data-c': i }, inner, PEN.has( c.key ) && c.edit && ! ( c.key === 'name' && row._variation ) && h( 'span', { className: 'gmas-pen', title: 'Editar ' + c.label.toLowerCase(), 'aria-hidden': 'true' } ) );
	}
	let frame;
	function draw() { cancelAnimationFrame( frame ); frame = requestAnimationFrame( paint ); }
	function paint() {
		if ( ! S.schema ) return;
		const top = grid.scrollTop, first = Math.max( 0, Math.floor( top / ROW ) - 6 ), last = Math.min( S.rows.length, Math.ceil( ( top + grid.clientHeight ) / ROW ) + 6 );
		const box = area(), out = [];
		canvas.style.height = S.rows.length * ROW + 'px';
		canvas.style.width = width() + 'px';
		for ( let r = first; r < last; r++ ) {
			const row = S.rows[ r ], on = S.all || S.sel.has( row.id ), err = S.errors.get( row.id );
			out.push( h( 'div', { role: 'row', 'aria-rowindex': r + 2, className: 'gmas-row' + ( on ? ' is-on' : '' ) + ( err ? ' is-err' : '' ) + ( row._variation ? ' is-var' : '' ), style: { top: r * ROW + 'px', width: width() + 'px' } },
				h( 'div', { className: 'gmas-c is-check', role: 'gridcell', style: { width: CHECK_W + 'px' } }, h( 'input', { type: 'checkbox', checked: on, disabled: row.id < 0, 'aria-label': 'Seleccionar ' + ( row._name || row.id ), onclick: ( e ) => pick( r, e.shiftKey ) } ) ),
				h( 'div', { className: 'gmas-c is-id', role: 'gridcell', title: err || null, style: { width: ID_W + 'px', left: CHECK_W + 'px' } }, row.id < 0 ? 'Nuevo' : row._link ? h( 'a', { href: row._link, target: '_blank', rel: 'noopener', title: err || 'Abrir en WordPress' }, row.id ) : row.id ),
				S.view.map( ( v, i ) => cellNode( row, r, v, i, box ) ) ) );
		}
		canvas.replaceChildren( ...out );
		if ( canvas.querySelector( '#gmas-active' ) ) grid.setAttribute( 'aria-activedescendant', 'gmas-active' );
		else grid.removeAttribute( 'aria-activedescendant' );
		grid.setAttribute( 'aria-rowcount', S.total + 1 );
		const n = dirtyCount(), sel = S.all ? S.total : S.sel.size, filters = ( S.filter ? S.filter.groups : [] ).reduce( ( k, g ) => k + g.rules.length, 0 );
		empty.textContent = S.rows.length ? '' : S.loading ? 'Cargando…' : S.search || S.filter ? 'Ningún registro coincide con la búsqueda. Quite o cambie los filtros.' : 'Todavía no hay registros en este panel.';
		empty.hidden = ! empty.textContent;
		saveBtn.disabled = discardBtn.disabled = ! S.dirty.size && ! S.rows.some( ( x ) => x.id < 0 );
		saveBtn.textContent = n ? `Guardar (${ nf( n ) })` : 'Guardar';
		dupBtn.disabled = delBtn.disabled = invoiceBtn.disabled = ! sel;
		filterBtn.textContent = filters ? `Filtros (${ filters })` : 'Filtros';
		filterBtn.classList.toggle( 'is-on', !! filters );
		info.textContent = `${ plural( S.total, 'registro', 'registros' ) }` + ( S.rows.length < S.total ? `, ${ nf( S.rows.length ) } cargados` : '' ) + ( sel ? ` · ${ plural( sel, 'seleccionado', 'seleccionados' ) }` : '' ) + ( S.loading && S.rows.length ? ' · Cargando más…' : '' );
		chips.replaceChildren( ...( filters ? [ h( 'button', { type: 'button', className: 'button-link', onclick: () => change( { filter: null } ) }, 'Quitar filtros' ) ] : [] ) );
		if ( ! S.end && ! S.loading && last > S.rows.length - 30 ) more();
	}
	grid.addEventListener( 'scroll', draw );
	new ResizeObserver( draw ).observe( grid );

	let lastPick = null;
	function pick( r, shift ) {
		const id = S.rows[ r ].id;
		if ( S.all ) {
			S.all = false;
			S.rows.forEach( ( x ) => x.id > 0 && S.sel.add( x.id ) );
			S.sel.delete( id );
			if ( S.rows.length < S.total ) toast( `La selección quedó limitada a los ${ nf( S.sel.size ) } registros cargados.` );
		} else {
			const on = ! S.sel.has( id );
			const [ a, b ] = shift && lastPick !== null ? [ Math.min( r, lastPick ), Math.max( r, lastPick ) ] : [ r, r ];
			for ( let i = a; i <= b; i++ ) if ( S.rows[ i ].id > 0 ) S.sel[ on ? 'add' : 'delete' ]( S.rows[ i ].id );
		}
		lastPick = r;
		drawHead();
		draw();
	}
	const scope = () => ( S.all ? {} : { ids: [ ...S.sel ] } );
	const selCount = () => ( S.all ? S.total : S.sel.size );
	const needSelection = () => selCount() > 0 || ( toast( 'Seleccione al menos un registro.', true ), false );

	/* ---------- Edición ---------- */
	function setCells( changes, silent ) {
		const undo = [];
		changes.forEach( ( { row, key, value, url } ) => {
			const c = S.cols[ key ], d = S.dirty.get( row.id ) || {};
			undo.push( { row, key, had: key in d, value: d[ key ], url: d[ '_url_' + key ] } );
			if ( same( row[ key ], value ) && row.id > 0 ) { delete d[ key ]; delete d[ '_url_' + key ]; } else { d[ key ] = value; if ( c.type === 'image' ) Object.defineProperty( d, '_url_' + key, { value: url || '', configurable: true, writable: true } ); }
			if ( Object.keys( d ).length ) S.dirty.set( row.id, d ); else S.dirty.delete( row.id );
		} );
		if ( undo.length && ! silent ) S.history.push( undo );
		draw();
	}
	function undoLocal() {
		const last = S.history.pop();
		if ( ! last ) return toast( 'No hay ediciones sin guardar que deshacer. Para revertir cambios guardados, abra Tareas.' );
		last.reverse().forEach( ( u ) => {
			const d = S.dirty.get( u.row.id ) || {};
			if ( u.had ) { d[ u.key ] = u.value; if ( u.url !== undefined ) Object.defineProperty( d, '_url_' + u.key, { value: u.url, configurable: true, writable: true } ); } else delete d[ u.key ];
			if ( Object.keys( d ).length ) S.dirty.set( u.row.id, d ); else S.dirty.delete( u.row.id );
		} );
		draw();
	}
	function discard( quiet ) {
		S.dirty.clear();
		S.errors.clear();
		S.history = [];
		S.rows = S.rows.filter( ( r ) => r.id > 0 );
		if ( ! quiet ) draw();
	}
	/** Interpreta texto pegado o escrito según el tipo de columna; lanza un mensaje si no es válido. */
	function parse( c, text ) {
		text = text.trim();
		const find = ( t ) => { const o = c.options.filter( ( x ) => x[ 1 ].toLowerCase() === t.toLowerCase() || x[ 0 ] === t ); if ( o.length !== 1 ) throw new Error( `«${ t }» no es una opción de «${ c.label }».` ); return o[ 0 ][ 0 ]; };
		switch ( c.type ) {
			case 'number':
				if ( text === '' ) return '';
				if ( /^-?\d+,\d+$/.test( text ) ) text = text.replace( ',', '.' );
				if ( ! /^-?(\d+(\.\d+)?|\.\d+)$/.test( text ) ) throw new Error( `«${ text }» no es un número.` );
				return text;
			case 'bool': return /^(1|s[ií]|yes|true)$/i.test( text );
			case 'select': return find( text );
			case 'multi': return text ? text.split( '|' ).map( ( t ) => +find( t.trim() ) ).sort( ( a, b ) => a - b ) : [];
			case 'date': case 'datetime': {
				if ( ! text ) return '';
				const m = text.match( /^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2}))?/ );
				if ( ! m ) throw new Error( `«${ text }» no es una fecha AAAA-MM-DD.` );
				return c.type === 'date' ? m[ 1 ] : m[ 1 ] + ' ' + ( m[ 2 ] || '00:00' );
			}
			case 'image': if ( text && ! /^\d+$/.test( text ) ) throw new Error( 'Pegue el ID de la imagen.' ); return text;
		}
		return text;
	}
	function move( r, c, extend ) {
		if ( ! S.rows.length ) return;
		if ( extend ) S.anchor = S.anchor || { ...S.cur }; else S.anchor = null;
		S.cur = { r: Math.max( 0, Math.min( S.rows.length - 1, r ) ), c: Math.max( 0, Math.min( S.view.length - 1, c ) ) };
		const y = S.cur.r * ROW, visible = grid.clientHeight - head.offsetHeight;
		if ( y < grid.scrollTop ) grid.scrollTop = y; else if ( y + ROW > grid.scrollTop + visible ) grid.scrollTop = y + ROW - visible;
		const x = S.view.slice( 0, S.cur.c ).reduce( ( n, v ) => n + v.width, 0 ), w = S.view[ S.cur.c ].width, room = grid.clientWidth - CHECK_W - ID_W;
		if ( x < grid.scrollLeft ) grid.scrollLeft = x; else if ( x + w > grid.scrollLeft + room ) grid.scrollLeft = x + w - room;
		draw();
	}
	function pickImage( done ) {
		const m = wp.media( { title: 'Elegir imagen', library: { type: 'image' }, multiple: false } );
		m.on( 'select', () => { const a = m.state().get( 'selection' ).first().toJSON(); done( String( a.id ), ( a.sizes && a.sizes.thumbnail ? a.sizes.thumbnail : a ).url ); } );
		m.on( 'open', () => m.content.mode( 'browse' ) );
		m.open();
	}
	function edit( initial ) {
		const { r, c } = S.cur, row = S.rows[ r ], col = row && colList()[ c ];
		if ( ! col ) return;
		if ( ! col.edit ) return toast( `«${ col.label }» es de solo lectura.` );
		if ( col.key === 'name' && row._variation ) return toast( 'El nombre se cambia en el producto principal; la variación lo toma de ahí.' );
		const key = col.key, value = val( row, key );
		const commit = ( v, url ) => setCells( [ { row, key, value: v, url } ] );
		if ( col.type === 'bool' ) return commit( ! value );
		if ( col.type === 'image' ) return pickImage( commit );
		if ( col.type === 'longtext' ) {
			dialog( `${ col.label }: ${ plain( row._name || 'registro nuevo' ) }`, ( body, close, d ) => {
				const t = h( 'textarea', { rows: 14, value: initial !== undefined ? initial : value || '', 'aria-label': col.label } );
				body.append( t, h( 'p', { className: 'description' }, 'Admite HTML. Ctrl+Entrar para aplicar.' ) );
				const apply = () => { commit( t.value ); close(); };
				t.addEventListener( 'keydown', ( e ) => { if ( e.key === 'Enter' && ( e.ctrlKey || e.metaKey ) ) apply(); } );
				return [ btn( 'Cancelar', close ), btn( 'Aplicar', apply, 'button-primary' ) ];
			}, true );
			return;
		}
		if ( col.type === 'multi' ) {
			dialog( `${ col.label }: ${ row._name || 'registro nuevo' }`, ( body, close ) => {
				const f = checklist( col, value || [] );
				body.append( f.el );
				return [ btn( 'Cancelar', close ), btn( 'Aplicar', () => { commit( f.get() ); close(); }, 'button-primary' ) ];
			} );
			return;
		}
		paint();
		const cell = canvas.querySelector( '#gmas-active' );
		if ( ! cell ) return;
		let input;
		if ( col.type === 'select' ) input = h( 'select', {}, col.options.map( ( o ) => h( 'option', { value: o[ 0 ] }, o[ 1 ] ) ) );
		else input = h( 'input', { type: { date: 'date', datetime: 'datetime-local' }[ col.type ] || 'text', inputMode: col.type === 'number' ? 'decimal' : '' } );
		input.value = initial !== undefined && col.type !== 'select' && ! col.type.startsWith( 'date' ) ? initial : String( value ?? '' ).replace( col.type === 'datetime' ? ' ' : /$^/, 'T' );
		input.setAttribute( 'aria-label', col.label );
		input.className = 'gmas-editor';
		let open = true;
		const rect = cell.getBoundingClientRect(), base = app.getBoundingClientRect();
		Object.assign( input.style, { left: rect.left - base.left + 'px', top: rect.top - base.top + 'px', width: Math.max( rect.width, PEN.has( key ) ? Math.min( 520, base.right - rect.left - 20 ) : 120 ) + 'px', height: rect.height + 'px' } );
		const close = ( ok ) => {
			if ( ! open ) return true;
			if ( ok ) {
				let v;
				try { v = parse( col, input.value ); } catch ( e ) { toast( e.message, true ); ok = false; }
				if ( ok && ! same( v, value ) ) commit( v );
			}
			open = false;
			input.remove();
			return ok;
		};
		input.addEventListener( 'blur', () => close( true ) );
		grid.addEventListener( 'scroll', () => close( true ), { once: true } );
		input.addEventListener( 'keydown', ( e ) => {
			e.stopPropagation();
			if ( e.key === 'Escape' ) { close( false ); grid.focus(); }
			if ( e.key === 'Enter' || e.key === 'Tab' ) { e.preventDefault(); close( true ); grid.focus(); e.key === 'Tab' ? move( r, c + ( e.shiftKey ? -1 : 1 ) ) : move( r + ( e.shiftKey ? -1 : 1 ), c ); }
			if ( e.key === 's' && ( e.ctrlKey || e.metaKey ) ) { e.preventDefault(); close( true ); save(); }
		} );
		app.append( input );
		input.focus();
		if ( initial === undefined && input.select ) input.select();
	}
	canvas.addEventListener( 'mousedown', ( e ) => {
		const cell = e.target.closest( '[data-r]' );
		if ( ! cell || e.button ) return;
		e.preventDefault();
		grid.focus();
		const again = e.target.closest( '.gmas-pen' ) || e.detail === 2 && +cell.dataset.r === S.cur.r && +cell.dataset.c === S.cur.c;
		move( +cell.dataset.r, +cell.dataset.c, e.shiftKey );
		// Cada clic redibuja las celdas y el navegador perdería el evento dblclick: se detecta aquí.
		if ( again ) return edit();
		const over = ( m ) => { const t = m.target.closest && m.target.closest( '[data-r]' ); if ( t && ( +t.dataset.r !== S.cur.r || +t.dataset.c !== S.cur.c ) ) move( +t.dataset.r, +t.dataset.c, true ); };
		document.addEventListener( 'mousemove', over );
		document.addEventListener( 'mouseup', () => document.removeEventListener( 'mousemove', over ), { once: true } );
	} );
	grid.addEventListener( 'keydown', ( e ) => {
		if ( e.target !== grid || ! S.rows.length ) return;
		const { r, c } = S.cur, mod = e.ctrlKey || e.metaKey, page = Math.floor( grid.clientHeight / ROW ) - 2;
		const go = { ArrowUp: [ r - 1, c ], ArrowDown: [ r + 1, c ], ArrowLeft: [ r, c - 1 ], ArrowRight: [ r, c + 1 ], PageUp: [ r - page, c ], PageDown: [ r + page, c ], Home: [ mod ? 0 : r, 0 ], End: [ mod ? S.rows.length - 1 : r, S.view.length - 1 ] }[ e.key ];
		if ( go ) { e.preventDefault(); return move( go[ 0 ], go[ 1 ], e.shiftKey ); }
		if ( mod ) {
			const k = e.key.toLowerCase();
			if ( k === 's' ) { e.preventDefault(); save(); }
			if ( k === 'z' ) { e.preventDefault(); undoLocal(); }
			if ( k === 'd' ) { e.preventDefault(); fillDown(); }
			if ( k === 'f' ) { e.preventDefault(); searchBox.focus(); }
			return;
		}
		if ( e.key === 'Enter' || e.key === 'F2' ) { e.preventDefault(); edit(); } else if ( e.key === 'Delete' || e.key === 'Backspace' ) { e.preventDefault(); clearCells(); } else if ( e.key === ' ' ) { e.preventDefault(); colList()[ c ].type === 'bool' ? edit() : S.rows[ r ].id > 0 && pick( r ); } else if ( e.key.length === 1 && ! e.altKey ) {
			const t = colList()[ c ].type;
			if ( t !== 'bool' && t !== 'image' ) { e.preventDefault(); edit( t === 'multi' ? undefined : e.key ); }
		}
	} );
	function clearCells() {
		const b = area(), out = [];
		for ( let r = b.r1; r <= b.r2; r++ ) for ( let i = b.c1; i <= b.c2; i++ ) {
			const c = colList()[ i ];
			if ( c.edit && ! [ 'bool', 'select' ].includes( c.type ) ) out.push( { row: S.rows[ r ], key: c.key, value: c.type === 'multi' ? [] : '' } );
		}
		setCells( out );
	}
	function fillDown() {
		const b = area(), out = [];
		if ( b.r1 === b.r2 ) return toast( 'Seleccione varias filas (Mayús + flechas) para rellenar hacia abajo.' );
		for ( let i = b.c1; i <= b.c2; i++ ) {
			const c = colList()[ i ], src = S.rows[ b.r1 ], d = S.dirty.get( src.id );
			if ( c.edit ) for ( let r = b.r1 + 1; r <= b.r2; r++ ) out.push( { row: S.rows[ r ], key: c.key, value: val( src, c.key ), url: d && c.key in d ? d[ '_url_' + c.key ] : src[ '_url_' + c.key ] } );
		}
		setCells( out );
	}
	const quote = ( s ) => ( /[\t\n"]/.test( s ) ? '"' + s.replace( /"/g, '""' ) + '"' : s );
	document.addEventListener( 'copy', ( e ) => {
		if ( document.activeElement !== grid || ! S.rows.length ) return;
		const b = area(), lines = [];
		for ( let r = b.r1; r <= b.r2; r++ ) lines.push( colList().slice( b.c1, b.c2 + 1 ).map( ( c ) => quote( asText( c, val( S.rows[ r ], c.key ) ) ) ).join( '\t' ) );
		e.clipboardData.setData( 'text/plain', lines.join( '\n' ) );
		e.preventDefault();
	} );
	document.addEventListener( 'paste', ( e ) => {
		if ( document.activeElement !== grid || ! S.rows.length ) return;
		e.preventDefault();
		const data = parseCsv( e.clipboardData.getData( 'text/plain' ).replace( /\r?\n$/, '' ), '\t' ), b = area(), out = [], bad = [];
		// Un solo valor copiado rellena todo el rango seleccionado, como en Excel.
		const one = data.length === 1 && data[ 0 ].length === 1, rows = one ? b.r2 - b.r1 + 1 : data.length, cols = one ? b.c2 - b.c1 + 1 : Math.max( ...data.map( ( x ) => x.length ) );
		for ( let y = 0; y < rows && b.r1 + y < S.rows.length; y++ ) for ( let x = 0; x < cols && b.c1 + x < S.view.length; x++ ) {
			const c = colList()[ b.c1 + x ], text = one ? data[ 0 ][ 0 ] : data[ y ][ x ];
			if ( text === undefined || ! c.edit ) continue;
			try { out.push( { row: S.rows[ b.r1 + y ], key: c.key, value: parse( c, text ) } ); } catch ( err ) { bad.push( err.message ); }
		}
		setCells( out );
		if ( ! one && b.r1 + rows > S.rows.length ) toast( `Se omitieron ${ b.r1 + rows - S.rows.length } filas pegadas: no hay más registros cargados.`, true );
		if ( bad.length ) toast( `${ plural( bad.length, 'celda omitida', 'celdas omitidas' ) }: ${ bad[ 0 ] }`, true );
	} );
	function addRow() {
		const row = { id: S.tmp--, _name: '' };
		S.view.forEach( ( v ) => { const t = S.cols[ v.key ].type; row[ v.key ] = t === 'multi' ? [] : t === 'bool' ? false : ''; } );
		S.rows.unshift( row );
		grid.scrollTop = 0;
		move( 0, Math.max( 0, colList().findIndex( ( c ) => c.edit && c.type === 'text' ) ) );
		grid.focus();
	}
	let saving = false;
	async function save() {
		const fresh = S.rows.filter( ( r ) => r.id < 0 && ! S.dirty.has( r.id ) ).map( ( r ) => [ r.id, {} ] );
		const list = [ ...S.dirty, ...fresh ];
		if ( saving || ! list.length ) return;
		saving = true;
		saveBtn.disabled = true;
		saveBtn.textContent = 'Guardando…';
		S.errors.clear();
		let task = 0, bad = [], ok = 0;
		try {
			for ( let i = 0; i < list.length; i += 50 ) {
				const part = list.slice( i, i + 50 ), sent = new Map( part.map( ( [ id, v ] ) => [ id, { ...v } ] ) );
				const res = await api( '/save', { type: S.type, task_id: task, title: `Edición en línea (${ plural( list.length, 'registro', 'registros' ) })`, cols: S.view.map( ( v ) => v.key ), rows: part.map( ( [ id, values ] ) => ( { id: Math.max( 0, id ), ref: id, values } ) ) } );
				task = res.task_id;
				const byId = new Map( res.rows.map( ( r ) => [ r.id, r ] ) );
				for ( const [ ref, id ] of Object.entries( res.saved ) ) {
					const at = S.rows.findIndex( ( r ) => r.id === +ref ), now = S.dirty.get( +ref ) || {};
					ok++;
					// Conserva lo que se haya escrito mientras la petición estaba en curso.
					const rest = Object.fromEntries( Object.entries( now ).filter( ( [ k, v ] ) => ! same( v, sent.get( +ref )[ k ] ) ) );
					S.dirty.delete( +ref );
					if ( Object.keys( rest ).length ) S.dirty.set( id, rest );
					if ( at >= 0 && byId.has( id ) ) S.rows[ at ] = byId.get( id );
				}
				S.total += res.created;
				res.errors.forEach( ( [ ref, msg ] ) => { S.errors.set( +ref, msg ); bad.push( msg ); } );
			}
		} catch ( e ) { fail( e ); }
		saving = false;
		S.history = [];
		if ( ok ) toast( plural( ok, 'registro guardado', 'registros guardados' ) + '.', false, [ 'Deshacer', () => undoTask( task ) ] );
		if ( bad.length ) toast( `${ plural( bad.length, 'registro no se guardó', 'registros no se guardaron' ) }: ${ bad[ 0 ] }`, true );
		draw();
	}
	window.addEventListener( 'beforeunload', ( e ) => { if ( S.dirty.size ) e.preventDefault(); } );

	/* ---------- Campos de formulario ---------- */
	function checklist( col, value ) {
		const on = new Set( value.map( String ) );
		const list = h( 'div', { className: 'gmas-list' } );
		const find = h( 'input', { type: 'search', placeholder: 'Buscar opción', 'aria-label': 'Buscar opción', oninput: () => fill() } );
		const fill = () => {
			const t = find.value.toLowerCase(), hits = col.options.filter( ( o ) => o[ 1 ].toLowerCase().includes( t ) );
			hits.sort( ( a, b ) => on.has( b[ 0 ] ) - on.has( a[ 0 ] ) );
			list.replaceChildren( ...hits.slice( 0, 300 ).map( ( o ) => h( 'label', { className: 'gmas-check' }, h( 'input', { type: 'checkbox', checked: on.has( o[ 0 ] ), onchange: ( e ) => on[ e.target.checked ? 'add' : 'delete' ]( o[ 0 ] ) } ), o[ 1 ] ) ), hits.length ? '' : 'Sin opciones.', hits.length > 300 ? h( 'p', { className: 'description' }, `Mostrando 300 de ${ hits.length }. Escriba para acotar.` ) : '' );
		};
		fill();
		return { el: h( 'div', { className: 'gmas-checklist' }, find, list ), get: () => [ ...on ].map( Number ).sort( ( a, b ) => a - b ) };
	}
	function valueField( col, value, many ) {
		const label = { 'aria-label': 'Valor' };
		if ( col.type === 'multi' ) return checklist( col, Array.isArray( value ) ? value : [] );
		if ( col.type === 'bool' ) { const s = h( 'select', label, h( 'option', { value: '1' }, 'Sí' ), h( 'option', { value: '' }, 'No' ) ); s.value = value === false ? '' : '1'; return { el: s, get: () => !! s.value }; }
		if ( col.type === 'select' ) { const s = h( 'select', label, col.options.map( ( o ) => h( 'option', { value: o[ 0 ] }, o[ 1 ] ) ) ); if ( value !== undefined && value !== '' ) s.value = Array.isArray( value ) ? value[ 0 ] : value; return { el: s, get: () => s.value }; }
		if ( col.type === 'image' ) { let id = value || ''; const s = h( 'span', {}, id ? '#' + id : 'Sin elegir' ); return { el: h( 'span', {}, btn( 'Elegir imagen', () => { pickImageOver( ( i ) => { id = i; s.textContent = '#' + i; } ); } ), ' ', s ), get: () => id }; }
		const type = col.type === 'date' || ( col.type === 'datetime' && many ) ? 'date' : col.type === 'datetime' ? 'datetime-local' : col.type === 'number' ? 'number' : 'text';
		const i = col.type === 'longtext' && ! many ? h( 'textarea', { ...label, rows: 4, value: value || '' } ) : h( 'input', { ...label, type, step: 'any', value: value === undefined || Array.isArray( value ) ? '' : value } );
		return { el: i, get: () => i.value };
	}
	/** Un <dialog> modal bloquea el resto de la página, incluida la biblioteca de medios: se cierra mientras se elige. */
	function pickImageOver( done ) {
		const d = document.querySelector( 'dialog.gmas-dlg[open]' );
		const m = wp.media( { title: 'Elegir imagen', library: { type: 'image' }, multiple: false } );
		m.on( 'select', () => done( String( m.state().get( 'selection' ).first().id ) ) );
		if ( d ) {
			d.away = true;
			d.close();
			m.on( 'close', () => { d.away = false; d.showModal(); } );
		}
		m.on( 'open', () => m.content.mode( 'browse' ) );
		m.open();
	}
	const fieldSelect = ( cols, value, onchange ) => { const s = h( 'select', { 'aria-label': 'Campo', onchange: () => onchange( s.value ) }, h( 'option', { value: '' }, 'Elija un campo' ), cols.map( ( c ) => h( 'option', { value: c.key }, c.label ) ) ); s.value = value || ''; return s; };

	/* ---------- Filtros ---------- */
	function filterDialog() {
		const cols = [ { key: 'id', label: 'ID', type: 'id' }, ...S.schema.columns.filter( ( c ) => c.filter ) ];
		const groups = h( 'div' );
		let groupOp;
		const makeRule = ( rule ) => {
			const box = h( 'div', { className: 'gmas-rule' } ), opBox = h( 'span' ), valBox = h( 'span', { className: 'gmas-grow' } );
			let get = () => '', op, col;
			const drawVal = ( v ) => {
				valBox.replaceChildren();
				get = () => '';
				if ( ! col || [ 'empty', 'not_empty' ].includes( op.value ) ) return;
				if ( col.type === 'id' ) { const i = h( 'input', { type: 'text', placeholder: '12, 34, 56', 'aria-label': 'Lista de ID', value: v || '' } ); valBox.append( i ); get = () => i.value; return; }
				if ( op.value === 'between' ) { const a = valueField( col, v && v[ 0 ], true ), b = valueField( col, v && v[ 1 ], true ); valBox.append( a.el, ' y ', b.el ); get = () => [ a.get(), b.get() ]; return; }
				const f = valueField( col, v, true );
				valBox.append( f.el );
				get = f.get;
			};
			const pickCol = ( key, r ) => {
				col = cols.find( ( c ) => c.key === key );
				op = h( 'select', { 'aria-label': 'Condición', onchange: () => drawVal() }, ( ! col ? [] : col.type === 'id' ? [ [ 'in', 'es uno de' ], [ 'not_in', 'no es ninguno de' ] ] : OPS[ col.type ] ).map( ( o ) => h( 'option', { value: o[ 0 ] }, o[ 1 ] ) ) );
				if ( r ) op.value = r.op;
				opBox.replaceChildren( op );
				drawVal( r && r.value );
			};
			box.append( fieldSelect( cols, rule && rule.field, ( k ) => pickCol( k ) ), opBox, valBox, h( 'button', { type: 'button', className: 'gmas-x', 'aria-label': 'Quitar condición', onclick: () => box.remove() }, '×' ) );
			pickCol( rule && rule.field, rule );
			box.read = () => col && { field: col.key, op: op.value, value: get() };
			return box;
		};
		const makeGroup = ( g ) => {
			const rules = h( 'div', {}, ( g && g.rules.length ? g.rules : [ null ] ).map( makeRule ) );
			const op = h( 'select', { 'aria-label': 'Unión dentro del grupo' }, h( 'option', { value: 'and' }, 'Cumple todas (Y)' ), h( 'option', { value: 'or' }, 'Cumple alguna (O)' ) );
			op.value = ( g && g.op ) || 'and';
			const box = h( 'div', { className: 'gmas-group' }, h( 'div', { className: 'gmas-group-head' }, op, h( 'button', { type: 'button', className: 'button-link', onclick: () => box.remove() }, 'Quitar grupo' ) ), rules, btn( 'Agregar condición', () => rules.append( makeRule() ) ) );
			box.read = () => ( { op: op.value, rules: [ ...rules.children ].map( ( r ) => r.read() ).filter( Boolean ) } );
			return box;
		};
		const load = ( f ) => { groupOp.value = ( f && f.op ) || 'and'; groups.replaceChildren( ...( f && f.groups.length ? f.groups : [ null ] ).map( makeGroup ) ); };
		const read = () => { const g = [ ...groups.children ].map( ( x ) => x.read() ).filter( ( x ) => x.rules.length ); return g.length ? { op: groupOp.value, groups: g } : null; };
		dialog( 'Filtros', ( body, close ) => {
			groupOp = h( 'select', {}, h( 'option', { value: 'and' }, 'se cumplen todos los grupos (Y)' ), h( 'option', { value: 'or' }, 'se cumple algún grupo (O)' ) );
			body.append( presetPicker( 'search', load, read, 'filtro' ), h( 'label', { className: 'gmas-line' }, 'Mostrar registros si ', groupOp ), groups, btn( 'Agregar grupo', () => groups.append( makeGroup() ) ) );
			load( S.filter );
			return [ btn( 'Quitar filtros', () => { close(); change( { filter: null } ); } ), btn( 'Aplicar filtros', () => { const f = read(); close(); change( { filter: f } ); }, 'button-primary' ) ];
		}, true );
	}
	/** Selector de configuraciones guardadas, compartido por filtros y edición masiva. */
	function presetPicker( kind, load, read, noun ) {
		const sel = h( 'select', { 'aria-label': 'Guardados', onchange: () => { const p = S.schema.presets.find( ( x ) => x.id === +sel.value ); if ( p ) load( p.data ); del.hidden = ! p || ! ( p.mine || G.admin ); } } );
		const fill = () => sel.replaceChildren( h( 'option', { value: '' }, `Cargar ${ noun } guardado` ), ...S.schema.presets.filter( ( p ) => p.kind === kind ).map( ( p ) => h( 'option', { value: p.id }, p.name + ( p.shared ? ' (compartido)' : '' ) ) ) );
		const name = h( 'input', { type: 'text', placeholder: `Nombre del ${ noun }`, 'aria-label': `Nombre del ${ noun }` } ), shared = h( 'input', { type: 'checkbox' } );
		const del = btn( 'Borrar', async () => { try { await api( '/presets/' + sel.value, null, 'DELETE' ); S.schema.presets = S.schema.presets.filter( ( p ) => p.id !== +sel.value ); fill(); del.hidden = true; } catch ( e ) { fail( e ); } } );
		del.hidden = true;
		fill();
		return h( 'div', { className: 'gmas-presets' }, sel, del, h( 'span', { className: 'gmas-grow' } ), name, h( 'label', { className: 'gmas-check' }, shared, 'Compartir' ), btn( 'Guardar', async () => {
			try {
				const data = read();
				if ( ! data ) return toast( 'No hay nada que guardar todavía.', true );
				S.schema.presets.push( await api( '/presets', { type: S.type, kind, name: name.value, shared: shared.checked, data } ) );
				name.value = '';
				fill();
				toast( 'Guardado.' );
			} catch ( e ) { fail( e ); }
		} ) );
	}

	/* ---------- Vistas y columnas ---------- */
	function fillViews() {
		const mine = S.schema.presets.filter( ( p ) => p.kind === 'view' ), pre = PREDEF[ S.type ] || [];
		viewSel.replaceChildren( h( 'option', { value: '' }, 'Vista general' ), ...( pre.length ? [ h( 'optgroup', { label: 'Predefinidas' }, pre.map( ( p, i ) => h( 'option', { value: 'p' + i }, p.name ) ) ) ] : [] ), ...( mine.length ? [ h( 'optgroup', { label: 'Guardadas' }, mine.map( ( p ) => h( 'option', { value: p.id }, p.name + ( p.shared ? ' (compartida)' : '' ) ) ) ) ] : [] ) );
		viewSel.value = S.preset;
	}
	async function pickView( id ) {
		const patch = { preset: id, search: '', filter: null, sort: '', dir: 'desc', variations: showVars( S.type ) };
		const saved = store.get( 'cols:' + S.type );
		patch.view = ! id && saved ? saved.filter( ( v ) => S.cols[ v.key ] ) : defaultView();
		if ( id ) {
			const d = id[ 0 ] === 'p' ? PREDEF[ S.type ][ +id.slice( 1 ) ].data : S.schema.presets.find( ( p ) => p.id === +id ).data;
			if ( d.cols ) patch.view = d.cols.map( ( c ) => ( typeof c === 'string' ? { key: c, width: S.cols[ c ] && S.cols[ c ].width } : { ...c } ) ).filter( ( v ) => S.cols[ v.key ] );
			const now = new Date(), today = [ now.getFullYear(), now.getMonth() + 1, now.getDate() ].map( ( n ) => String( n ).padStart( 2, '0' ) ).join( '-' );
			if ( d.rule ) patch.filter = { op: 'and', groups: [ { op: 'and', rules: [ { field: d.rule[ 0 ], op: d.rule[ 1 ], value: d.rule[ 2 ] === 'hoy' ? today : d.rule[ 2 ] } ] } ] };
			[ 'filter', 'sort', 'dir', 'variations', 'search' ].forEach( ( k ) => { if ( d[ k ] !== undefined ) patch[ k ] = d[ k ]; } );
		}
		if ( await change( patch ) ) searchBox.value = S.search;
	}
	function saveViewDialog() {
		const cur = S.schema.presets.find( ( p ) => p.id === +S.preset );
		dialog( 'Guardar vista', ( body, close ) => {
			const name = h( 'input', { type: 'text', autofocus: true } ), shared = h( 'input', { type: 'checkbox' } );
			body.append( h( 'p', {}, 'La vista recuerda las columnas, su orden y ancho, los filtros, la búsqueda y el orden actuales.' ), h( 'label', { className: 'gmas-field' }, 'Nombre', name ), h( 'label', { className: 'gmas-check' }, shared, 'Compartir con otros usuarios de este panel' ) );
			return [ cur && ( cur.mine || G.admin ) && btn( `Borrar «${ cur.name }»`, async () => {
				try { await api( '/presets/' + cur.id, null, 'DELETE' ); S.schema.presets = S.schema.presets.filter( ( p ) => p !== cur ); S.preset = ''; fillViews(); close(); pickView( '' ); } catch ( e ) { fail( e ); }
			}, 'gmas-danger' ), btn( 'Guardar vista', async () => {
				try { const p = await api( '/presets', { type: S.type, kind: 'view', name: name.value, shared: shared.checked, data: { cols: S.view, ...query() } } ); S.schema.presets.push( p ); S.preset = String( p.id ); fillViews(); close(); toast( 'Vista guardada.' ); } catch ( e ) { fail( e ); }
			}, 'button-primary' ) ];
		} );
	}
	function columnsDialog() {
		let view = S.view.map( ( v ) => ( { ...v } ) );
		dialog( 'Columnas', ( body, close ) => {
			const find = h( 'input', { type: 'search', placeholder: 'Buscar columna', 'aria-label': 'Buscar columna', oninput: () => fill() } ), list = h( 'div', { className: 'gmas-list is-tall' } );
			const fill = () => {
				const t = find.value.toLowerCase(), on = view.map( ( v ) => S.cols[ v.key ] ), off = S.schema.columns.filter( ( c ) => ! on.includes( c ) );
				list.replaceChildren( ...[ ...on, ...off ].filter( ( c ) => c.label.toLowerCase().includes( t ) ).map( ( c ) => {
					const i = view.findIndex( ( v ) => v.key === c.key ), swap = ( n ) => { [ view[ i ], view[ i + n ] ] = [ view[ i + n ], view[ i ] ]; fill(); };
					return h( 'div', { className: 'gmas-colrow' }, h( 'label', { className: 'gmas-check' }, h( 'input', { type: 'checkbox', checked: i >= 0, onchange: () => { if ( i >= 0 ) view.splice( i, 1 ); else view.push( { key: c.key, width: c.width } ); fill(); } } ), c.label, c.edit ? '' : h( 'span', { className: 'gmas-dim' }, ' solo lectura' ) ),
						i >= 0 && h( 'span', {}, h( 'button', { type: 'button', className: 'gmas-x', disabled: i === 0, 'aria-label': 'Subir ' + c.label, onclick: () => swap( -1 ) }, '↑' ), h( 'button', { type: 'button', className: 'gmas-x', disabled: i === view.length - 1, 'aria-label': 'Bajar ' + c.label, onclick: () => swap( 1 ) }, '↓' ) ) );
				} ) );
			};
			fill();
			body.append( find, list );
			return [ btn( 'Restablecer', () => { view = defaultView(); fill(); } ), btn( 'Aplicar', async () => {
				if ( ! view.length ) return toast( 'Deje al menos una columna visible.', true );
				close();
				const old = S.view;
				if ( await change( { view } ) ) rememberCols(); else S.view = old;
			}, 'button-primary' ) ];
		} );
	}

	/* ---------- Tareas ---------- */
	/** Ejecuta una tarea mostrando su avance; al cerrar el diálogo continúa por cron. */
	function runTask( task, done ) {
		let watching = true;
		const bar = h( 'progress', { max: task.total || 1, value: 0 } ), text = h( 'p', {} ), errs = h( 'div' );
		const stop = btn( 'Detener', async () => { try { await api( `/tasks/${ task.id }/cancel`, {} ); } catch ( e ) { fail( e ); } } ), shut = btn( 'Seguir en segundo plano', () => d.close(), 'button-primary' );
		const d = dialog( task.title, ( body ) => { body.append( bar, text, errs ); return [ stop, shut ]; } );
		d.addEventListener( 'close', () => { watching = false; } );
		const show = () => { bar.max = task.total || 1; bar.value = task.done + task.failed; text.textContent = `${ nf( task.done + task.failed ) } de ${ nf( task.total ) } registros` + ( task.failed ? `, ${ nf( task.failed ) } con error` : '' ); };
		( async () => {
			let tries = 0;
			show();
			while ( watching && task.status === 'running' ) {
				const before = task.done + task.failed;
				try { task = await api( `/tasks/${ task.id }/run`, {} ); tries = 0; } catch ( e ) { if ( ++tries > 4 ) { fail( e ); break; } await wait( 1500 * tries ); }
				show();
				if ( before === task.done + task.failed ) await wait( 1500 );
			}
			if ( task.status !== 'running' ) {
				if ( watching ) {
					text.textContent = ( task.status === 'cancelled' ? 'Detenida. ' : task.status === 'failed' ? 'No se pudo completar. ' : 'Terminada. ' ) + `${ plural( task.done, 'registro procesado', 'registros procesados' ) }` + ( task.failed ? `, ${ nf( task.failed ) } con error.` : '.' );
					errs.append( errorList( task.errors ) );
					stop.remove();
					shut.textContent = 'Cerrar';
					if ( task.can_undo && task.kind !== 'undo' ) shut.before( btn( 'Deshacer', () => { d.close(); undoTask( task.id ); } ) );
				}
				( done || ( () => reload() ) )( task );
			}
		} )();
	}
	const errorList = ( list, word ) => ( list && list.length ? h( 'details', { open: list.length < 6 }, h( 'summary', {}, plural( list.length, 'error', 'errores' ) ), h( 'ul', { className: 'gmas-errors' }, list.map( ( [ id, m ] ) => h( 'li', {}, id ? `${ word || '#' }${ id }: ${ m }` : m ) ) ) ) : '' );
	async function undoTask( id ) {
		if ( S.dirty.size ) return toast( 'Guarde o descarte sus cambios antes de deshacer una tarea.', true );
		try { runTask( await api( `/tasks/${ id }/undo`, {} ) ); } catch ( e ) { fail( e ); }
	}
	async function action( kind ) {
		if ( ! needSelection() ) return;
		if ( S.dirty.size ) return toast( 'Guarde o descarte sus cambios antes de continuar.', true );
		try { runTask( await api( '/tasks', { type: S.type, kind, ...( S.all ? { query: query() } : scope() ) } ) ); } catch ( e ) { fail( e ); }
	}
	function deleteDialog() {
		if ( ! needSelection() ) return;
		const n = selCount(), what = plural( n, 'registro', 'registros' ), trash = S.schema.can.trash;
		dialog( `Eliminar ${ what }`, ( body, close ) => {
			body.append( h( 'p', {}, `${ G.panels[ S.type ] }: ${ what }` + ( S.all ? ' (todos los resultados actuales).' : '.' ) ), trash ? h( 'p', {}, 'La papelera se puede deshacer desde Tareas. La eliminación definitiva no.' ) : h( 'p', {}, S.type === 'user' ? 'No se puede deshacer. El contenido de estos usuarios pasará a su nombre.' : 'Este panel no tiene papelera: la eliminación no se puede deshacer.' ) );
			return [ btn( 'Cancelar', close ), btn( 'Eliminar definitivamente', () => { close(); action( 'delete' ); }, 'gmas-danger' ), trash && btn( 'Mover a la papelera', () => { close(); action( 'trash' ); }, 'button-primary' ) ];
		} );
	}
	function bulkDialog() {
		if ( S.dirty.size ) return toast( 'Guarde o descarte sus cambios antes de una edición masiva.', true );
		const cols = S.schema.columns.filter( ( c ) => c.edit ), n = selCount();
		const list = h( 'div' );
		const make = ( a ) => {
			const box = h( 'div', { className: 'gmas-rule' } ), opBox = h( 'span' ), valBox = h( 'span', { className: 'gmas-grow' } );
			let col, op, get = () => ( {} );
			const drawVal = ( v, v2 ) => {
				valBox.replaceChildren();
				get = () => ( {} );
				if ( ! col || op.value === 'clear' ) return;
				if ( op.value === 'replace' ) { const x = h( 'input', { type: 'text', placeholder: 'Buscar', 'aria-label': 'Buscar', value: v || '' } ), y = h( 'input', { type: 'text', placeholder: 'Reemplazar por', 'aria-label': 'Reemplazar por', value: v2 || '' } ); valBox.append( x, y ); get = () => ( { value: x.value, value2: y.value } ); return; }
				if ( op.value === 'copy' ) { const s = fieldSelect( S.schema.columns, v, () => {} ); valBox.append( s ); get = () => ( { value: s.value } ); return; }
				const f = [ 'set', 'add', 'remove' ].includes( op.value ) ? valueField( col, v ) : valueField( { type: [ 'append', 'prepend' ].includes( op.value ) ? 'text' : 'number' }, v );
				valBox.append( f.el );
				get = () => ( { value: f.get() } );
			};
			const pickCol = ( key, x ) => {
				col = S.cols[ key ];
				op = h( 'select', { 'aria-label': 'Acción', onchange: () => drawVal() }, ( col ? S.schema.operations[ col.type ] : [] ).map( ( o ) => h( 'option', { value: o }, BULK[ o ] ) ) );
				if ( x ) op.value = x.op;
				opBox.replaceChildren( op );
				drawVal( x && x.value, x && x.value2 );
			};
			box.append( fieldSelect( cols, a && a.field, ( k ) => pickCol( k ) ), opBox, valBox, h( 'button', { type: 'button', className: 'gmas-x', 'aria-label': 'Quitar acción', onclick: () => box.remove() }, '×' ) );
			pickCol( a && a.field, a );
			box.read = () => col && { field: col.key, op: op.value, ...get() };
			return box;
		};
		const read = () => { const l = [ ...list.children ].map( ( x ) => x.read() ).filter( Boolean ); return l.length ? { actions: l } : null; };
		dialog( 'Edición masiva', ( body, close ) => {
			const target = h( 'select', {}, n > 0 && ! S.all && h( 'option', { value: 'sel' }, plural( n, 'registro seleccionado', 'registros seleccionados' ) ), h( 'option', { value: 'all' }, `Todos los resultados actuales (${ nf( S.total ) })` ) );
			const title = h( 'input', { type: 'text', placeholder: 'Ej.: Alza de precios de enero' } ), later = h( 'input', { type: 'checkbox', onchange: () => { when.hidden = ! later.checked; go.textContent = later.checked ? 'Programar' : 'Aplicar cambios'; } } ), when = h( 'input', { type: 'datetime-local', hidden: true, 'aria-label': 'Fecha y hora' } );
			const note = h( 'p', { className: 'description' }, S.type === 'shop_order' ? 'Cambiar el estado de un pedido envía los correos habituales de WooCommerce y ajusta el stock.' : 'Podrá deshacer esta edición desde Tareas.' + ( S.type === 'product' ? ' Los precios se aplican a productos simples y variaciones; las categorías, etiquetas y demás datos generales, al producto principal.' : '' ) );
			list.append( make() );
			body.append( presetPicker( 'bulk', ( d ) => list.replaceChildren( ...d.actions.map( make ) ), read, 'conjunto de acciones' ), h( 'label', { className: 'gmas-field' }, 'Aplicar a', target ), h( 'div', { className: 'gmas-field' }, 'Acciones, en orden', list, btn( 'Agregar acción', () => list.append( make() ) ) ), h( 'label', { className: 'gmas-field' }, 'Nombre de la tarea (opcional)', title ), h( 'div', { className: 'gmas-line' }, h( 'label', { className: 'gmas-check' }, later, 'Programar para más tarde' ), when ), note );
			const go = btn( 'Aplicar cambios', async () => {
				const data = read();
				if ( ! data ) return toast( 'Elija al menos un campo.', true );
				if ( later.checked && ! when.value ) return toast( 'Indique la fecha y hora.', true );
				go.disabled = true;
				try {
					const t = await api( '/tasks', { type: S.type, kind: 'bulk', title: title.value, actions: data.actions, run_at: later.checked ? when.value : '', ...( target.value === 'sel' ? { ids: [ ...S.sel ] } : { query: query() } ) } );
					close();
					if ( t.status === 'scheduled' ) toast( `Programada para ${ t.run_at }.` ); else runTask( t );
				} catch ( e ) { fail( e ); go.disabled = false; }
			}, 'button-primary' );
			return [ btn( 'Cancelar', close ), go ];
		}, true );
	}
	const STATUS = { pending: 'Pendiente', scheduled: 'Programada', running: 'En curso', filling: 'Preparando', done: 'Terminada', failed: 'Falló', cancelled: 'Cancelada' };
	function tasksDialog() {
		dialog( 'Tareas', ( body, close ) => {
			const load = async () => {
				body.textContent = 'Cargando…';
				try {
					const list = await api( '/tasks' );
					body.replaceChildren( list.length ? h( 'table', { className: 'widefat striped' }, h( 'thead', {}, h( 'tr', {}, [ 'Tarea', 'Panel', 'Estado', 'Registros', 'Usuario', 'Fecha', '' ].map( ( x ) => h( 'th', {}, x ) ) ) ), h( 'tbody', {}, list.map( ( t ) => h( 'tr', {}, h( 'td', {}, h( 'button', { type: 'button', className: 'button-link', onclick: () => detail( t ) }, t.title ) ), h( 'td', {}, t.panel ), h( 'td', {}, STATUS[ t.status ] + ( t.failed ? `, ${ t.failed } con error` : '' ) ), h( 'td', {}, t.status === 'scheduled' ? `~${ nf( t.total ) }` : `${ nf( t.done ) } de ${ nf( t.total ) }` ), h( 'td', {}, t.user ), h( 'td', {}, t.status === 'scheduled' ? 'Se ejecutará ' + t.run_at : t.created ), h( 'td', {},
						t.can_undo && btn( t.kind === 'undo' ? 'Rehacer' : 'Deshacer', () => { close(); undoTask( t.id ); } ), t.status === 'running' && btn( 'Continuar', () => { close(); runTask( t ); } ),
						[ 'scheduled', 'running', 'pending' ].includes( t.status ) && btn( 'Cancelar', async () => { try { await api( `/tasks/${ t.id }/cancel`, {} ); load(); } catch ( e ) { fail( e ); } } ) ) ) ) ) ) : h( 'p', {}, 'Aquí aparecerán sus ediciones, importaciones y tareas programadas, con la opción de deshacerlas.' ) );
				} catch ( e ) { fail( e ); }
			};
			const detail = async ( t ) => {
				try {
					const rows = await api( `/tasks/${ t.id }/details`, {} );
					body.replaceChildren( h( 'p', {}, btn( 'Volver', load ), ' ', h( 'strong', {}, t.title ) ), errorList( t.errors ), rows.length ? h( 'table', { className: 'widefat striped' }, h( 'thead', {}, h( 'tr', {}, [ 'ID', 'Campo', 'Antes', 'Después', '' ].map( ( x ) => h( 'th', {}, x ) ) ) ), h( 'tbody', {}, rows.map( ( r ) => h( 'tr', {}, h( 'td', {}, r.record ), h( 'td', {}, r.field ), h( 'td', {}, r.prev ), h( 'td', {}, r.next ), h( 'td', {}, r.undone ? 'Deshecho' : '' ) ) ) ) ) : h( 'p', {}, 'Sin cambios registrados.' ), rows.length === 500 ? h( 'p', { className: 'description' }, 'Se muestran los primeros 500 cambios.' ) : '' );
				} catch ( e ) { fail( e ); }
			};
			load();
		}, true );
	}

	/* ---------- Exportar e importar ---------- */
	function submit( act, data, blank ) {
		const f = h( 'form', { method: 'post', action: G.post, target: blank ? '_blank' : '' }, Object.entries( { action: act, _wpnonce: G.nonce, data: JSON.stringify( data ) } ).map( ( [ name, value ] ) => h( 'input', { type: 'hidden', name, value } ) ) );
		// form.action queda tapado por el campo "action": se fija como atributo.
		f.setAttribute( 'action', G.post );
		document.body.append( f );
		f.submit();
		f.remove();
	}
	function exportDialog() {
		dialog( 'Exportar CSV', ( body, close ) => {
			const n = selCount(), what = h( 'select', {}, n > 0 && ! S.all && h( 'option', { value: 'sel' }, plural( n, 'registro seleccionado', 'registros seleccionados' ) ), h( 'option', { value: 'all' }, `Todos los resultados actuales (${ nf( S.total ) })` ) ), which = h( 'select', {}, h( 'option', { value: 'view' }, 'Columnas visibles' ), h( 'option', { value: 'all' }, 'Todas las columnas' ) );
			const cols = () => ( which.value === 'view' ? S.view.map( ( v ) => v.key ) : [] );
			const name = h( 'input', { type: 'text', value: G.panels[ S.type ] } ), email = h( 'input', { type: 'email', value: G.email } ), every = h( 'select', {}, h( 'option', { value: 'daily' }, 'Cada día' ), h( 'option', { value: 'weekly' }, 'Cada semana' ), h( 'option', { value: 'gmas_monthly' }, 'Cada 30 días' ) ), time = h( 'input', { type: 'time', value: '08:00' } ), list = h( 'ul', { className: 'gmas-errors' } );
			const fill = () => list.replaceChildren( ...S.schema.exports.map( ( x ) => h( 'li', {}, `${ x.name } → ${ x.email }, ${ { daily: 'diaria', weekly: 'semanal', gmas_monthly: 'cada 30 días' }[ x.every ] } a las ${ x.time }${ x.last ? '. Última: ' + x.last : '' } `, h( 'button', { type: 'button', className: 'button-link', onclick: async () => { try { await api( '/exports/' + x.id, null, 'DELETE' ); S.schema.exports = S.schema.exports.filter( ( y ) => y !== x ); fill(); } catch ( e ) { fail( e ); } } }, 'Borrar' ) ) ) );
			fill();
			body.append( h( 'label', { className: 'gmas-field' }, 'Registros', what ), h( 'label', { className: 'gmas-field' }, 'Columnas', which ),
				h( 'details', { open: S.schema.exports.length > 0 }, h( 'summary', {}, 'Programar envío por correo' ), h( 'p', { className: 'description' }, 'Se enviarán los registros que cumplan la búsqueda y los filtros actuales en cada momento.' ), list, h( 'div', { className: 'gmas-two' }, h( 'label', { className: 'gmas-field' }, 'Nombre', name ), h( 'label', { className: 'gmas-field' }, 'Enviar a', email ), h( 'label', { className: 'gmas-field' }, 'Frecuencia', every ), h( 'label', { className: 'gmas-field' }, 'Hora', time ) ), btn( 'Programar envío', async () => {
					try { S.schema.exports.push( await api( '/exports', { type: S.type, name: name.value, email: email.value, every: every.value, time: time.value, query: query(), cols: cols() } ) ); fill(); toast( 'Envío programado.' ); } catch ( e ) { fail( e ); }
				} ) ) );
			return [ btn( 'Cancelar', close ), btn( 'Descargar CSV', () => { submit( 'gmas_export', { type: S.type, query: query(), cols: cols(), ...( what.value === 'sel' ? scope() : {} ) } ); close(); }, 'button-primary' ) ];
		} );
	}
	function parseCsv( text, sep ) {
		const rows = [];
		let row = [], cell = '', q = false;
		for ( let i = 0; i < text.length; i++ ) {
			const ch = text[ i ];
			if ( q ) { if ( ch === '"' ) { if ( text[ i + 1 ] === '"' ) { cell += '"'; i++; } else q = false; } else cell += ch; } else if ( ch === '"' && cell === '' ) q = true; else if ( ch === sep ) { row.push( cell ); cell = ''; } else if ( ch === '\n' ) { row.push( cell.replace( /\r$/, '' ) ); rows.push( row ); row = []; cell = ''; } else cell += ch;
		}
		row.push( cell.replace( /\r$/, '' ) );
		rows.push( row );
		return rows;
	}
	function importDialog() {
		if ( S.dirty.size ) return toast( 'Guarde o descarte sus cambios antes de importar.', true );
		dialog( 'Importar CSV', ( body, close, d ) => {
			let data = [], maps = [], stop = false;
			const file = h( 'input', { type: 'file', accept: '.csv,text/csv' } ), box = h( 'div' ), useId = h( 'input', { type: 'checkbox', checked: true } ), skip = h( 'input', { type: 'checkbox', checked: true } ), sku = h( 'input', { type: 'checkbox' } );
			body.append( h( 'p', {}, 'Use un archivo exportado desde aquí o cualquier CSV con una fila de encabezados. ' + ( S.type === 'product' ? 'Los productos se reconocen por ID o SKU; el resto se crea.' : 'Los registros se reconocen por ID; el resto se crea.' ) ), file, box );
			file.addEventListener( 'change', async () => {
				if ( ! file.files[ 0 ] ) return;
				const buf = await file.files[ 0 ].arrayBuffer();
				let text;
				// Excel en español suele guardar en Windows-1252.
				try { text = new TextDecoder( 'utf-8', { fatal: true } ).decode( buf ); } catch ( e ) { text = new TextDecoder( 'windows-1252' ).decode( buf ); }
				const line = text.split( '\n' )[ 0 ], sep = [ ',', ';', '\t' ].sort( ( a, b ) => line.split( b ).length - line.split( a ).length )[ 0 ];
				data = parseCsv( text, sep ).map( ( cells, i ) => ( { line: i + 1, cells } ) ).filter( ( r ) => r.cells.some( ( x ) => x.trim() ) );
				const heads = ( data.shift() || { cells: [] } ).cells, cols = [ { key: 'id', label: 'ID' }, ...S.schema.columns.filter( ( c ) => c.edit || c.key === 'type' ) ];
				const norm = ( s ) => s.toLowerCase().trim();
				maps = heads.map( ( t ) => { const c = cols.find( ( x ) => norm( x.key ) === norm( t ) || norm( x.label ) === norm( t ) ), s = fieldSelect( cols, c && c.key, () => {} ); s.options[ 0 ].textContent = 'No importar'; return s; } );
				box.replaceChildren( h( 'p', {}, h( 'strong', {}, plural( data.length, 'fila', 'filas' ) ), ' por importar. Revise a qué campo corresponde cada columna.' ),
					h( 'div', { className: 'gmas-list is-tall' }, h( 'table', { className: 'widefat striped' }, h( 'thead', {}, h( 'tr', {}, h( 'th', {}, 'En el archivo' ), h( 'th', {}, 'Ejemplo' ), h( 'th', {}, 'Campo' ) ) ), h( 'tbody', {}, heads.map( ( t, i ) => h( 'tr', {}, h( 'td', {}, t ), h( 'td', { className: 'gmas-dim' }, ( ( data[ 0 ] && data[ 0 ].cells[ i ] ) || '' ).slice( 0, 50 ) ), h( 'td', {}, maps[ i ] ) ) ) ) ) ),
					h( 'label', { className: 'gmas-check' }, useId, 'Usar la columna ID para actualizar registros existentes' ), h( 'label', { className: 'gmas-check' }, skip, 'Ignorar celdas vacías (si no, vacían el campo)' ), S.type === 'product' ? h( 'label', { className: 'gmas-check' }, sku, 'Generar SKU para productos nuevos que no lo tengan' ) : '' );
				go.disabled = ! data.length;
			} );
			d.addEventListener( 'close', () => { stop = true; } );
			const go = btn( 'Importar', async () => {
				const keys = maps.map( ( s ) => s.value ), used = keys.filter( Boolean );
				if ( ! used.some( ( k ) => k !== 'id' ) ) return toast( 'Asigne al menos una columna.', true );
				if ( new Set( used ).size !== used.length ) return toast( 'Hay dos columnas asignadas al mismo campo.', true );
				const rows = data.map( ( r ) => {
					const out = { id: 0, ref: r.line, values: {} };
					keys.forEach( ( k, i ) => {
						const v = ( r.cells[ i ] ?? '' ).replace( /^'(?=[=+\-@\t])/, '' );
						if ( k === 'id' ) { if ( useId.checked ) out.id = parseInt( v, 10 ) || 0; } else if ( k && ( v.trim() !== '' || ! skip.checked ) ) out.values[ k ] = v;
					} );
					return out;
				} );
				const bar = h( 'progress', { max: rows.length, value: 0 } ), text = h( 'p', {}, 'Importando. No cierre esta ventana.' ), errors = [];
				let task = 0, ok = 0, made = 0;
				body.replaceChildren( bar, text );
				go.remove();
				for ( let i = 0; i < rows.length && ! stop; i += 20 ) {
					try {
						const res = await api( '/save', { type: S.type, kind: 'import', task_id: task, title: 'Importación: ' + file.files[ 0 ].name, auto_sku: sku.checked, rows: rows.slice( i, i + 20 ) } );
						task = res.task_id;
						ok += Object.keys( res.saved ).length;
						made += res.created;
						errors.push( ...res.errors );
					} catch ( e ) {
						// No se reintenta: el servidor pudo haber creado parte del lote y se duplicaría.
						errors.push( [ rows[ i ].ref, `Se interrumpió la importación en esta fila: ${ e.message || 'sin conexión' }. Revise Tareas antes de repetir.` ] );
						break;
					}
					bar.value = i + 20;
				}
				text.textContent = `${ plural( ok, 'fila importada', 'filas importadas' ) } (nuevas: ${ nf( made ) }, actualizadas: ${ nf( ok - made ) }). Puede deshacerla desde Tareas.`;
				body.append( errorList( errors, 'Fila ' ) );
				if ( stop ) toast( `Importación interrumpida: ${ plural( ok, 'fila importada', 'filas importadas' ) }.`, true );
				reload();
			}, 'button-primary', { disabled: true } );
			return [ btn( 'Cerrar', close ), go ];
		}, true );
	}

	/* ---------- Ajustes y ayuda ---------- */
	async function settingsDialog() {
		let set;
		try { set = await api( '/settings' ); } catch ( e ) { return fail( e ); }
		dialog( 'Ajustes', ( body, close ) => {
			const types = Object.entries( set.types ), emails = h( 'div' );
			const boxes = ( on ) => { const l = types.map( ( [ k, t ] ) => { const i = h( 'input', { type: 'checkbox', checked: on.includes( k ), value: k } ); return h( 'label', { className: 'gmas-check' }, i, t ); } ); return { el: h( 'div', { className: 'gmas-access' }, l ), get: () => l.map( ( x ) => x.firstChild ).filter( ( i ) => i.checked ).map( ( i ) => i.value ) }; };
			const roles = Object.entries( set.roles ).map( ( [ slug, name ] ) => ( { slug, name, f: boxes( set.access.roles[ slug ] || [] ) } ) );
			const person = ( mail, on ) => { const i = h( 'input', { type: 'email', value: mail, placeholder: 'correo@ejemplo.com', 'aria-label': 'Correo del usuario' } ), f = boxes( on ), b = h( 'div', { className: 'gmas-group' }, h( 'div', { className: 'gmas-group-head' }, i, h( 'button', { type: 'button', className: 'button-link', onclick: () => b.remove() }, 'Quitar' ) ), f.el ); b.read = () => [ i.value.trim(), f.get() ]; return b; };
			Object.entries( set.access.emails ).forEach( ( [ m, on ] ) => emails.append( person( m, on ) ) );
			const inv = Object.fromEntries( Object.entries( set.invoice ).map( ( [ k, v ] ) => [ k, k === 'footer' ? h( 'textarea', { rows: 2, value: v } ) : h( 'input', { type: k === 'logo' ? 'url' : 'text', value: v } ) ] ) );
			body.append( h( 'h3', {}, 'Acceso por rol' ), h( 'p', { className: 'description' }, 'Los administradores ven todo. Los demás necesitan, además de esta autorización, los permisos propios de WordPress para editar ese contenido.' ),
				roles.map( ( r ) => h( 'details', { className: 'gmas-group' }, h( 'summary', {}, r.name ), r.f.el ) ).reduce( ( f, x ) => { f.append( x ); return f; }, h( 'div' ) ),
				h( 'h3', {}, 'Acceso por usuario' ), emails, btn( 'Agregar usuario', () => emails.append( person( '', [] ) ) ), h( 'h3', {}, 'Facturas' ),
				h( 'div', { className: 'gmas-two' }, [ [ 'title', 'Título del documento' ], [ 'company', 'Empresa' ], [ 'tax_id', 'RUT / NIF' ], [ 'logo', 'URL del logotipo' ] ].map( ( [ k, l ] ) => h( 'label', { className: 'gmas-field' }, l, inv[ k ] ) ) ), h( 'label', { className: 'gmas-field' }, 'Pie de página', inv.footer ) );
			return [ btn( 'Cancelar', close ), btn( 'Guardar ajustes', async () => {
				try { await api( '/settings', { access: { roles: Object.fromEntries( roles.map( ( r ) => [ r.slug, r.f.get() ] ) ), emails: Object.fromEntries( [ ...emails.children ].map( ( x ) => x.read() ).filter( ( x ) => x[ 0 ] ) ) }, invoice: Object.fromEntries( Object.entries( inv ).map( ( [ k, e ] ) => [ k, e.value ] ) ) } ); close(); toast( 'Ajustes guardados.' ); } catch ( e ) { fail( e ); }
			}, 'button-primary' ) ];
		}, true );
	}
	function helpDialog() {
		dialog( 'Atajos de teclado', ( body, close ) => {
			body.append( h( 'dl', { className: 'gmas-keys' }, [ [ 'Flechas', 'Moverse; con Mayús amplía la selección' ], [ 'Entrar o F2', 'Editar la celda' ], [ 'Escribir', 'Reemplaza el valor' ], [ 'Tab', 'Confirmar y pasar a la derecha (al editar)' ], [ 'Esc', 'Cancelar la edición' ], [ 'Espacio', 'Marcar la fila, o cambiar Sí/No' ], [ 'Supr', 'Vaciar celdas' ], [ 'Ctrl+C, Ctrl+V', 'Copiar y pegar, también con Excel' ], [ 'Ctrl+D', 'Rellenar hacia abajo' ], [ 'Ctrl+Z', 'Deshacer lo no guardado' ], [ 'Ctrl+S', 'Guardar' ], [ 'Ctrl+F', 'Buscar' ] ].flatMap( ( [ k, t ] ) => [ h( 'dt', {}, k ), h( 'dd', {}, t ) ] ) ) );
			return [ btn( 'Cerrar', close, 'button-primary' ) ];
		} );
	}
	async function stockDialog( row ) {
		try {
			const list = await api( '/stock/' + row.id );
			dialog( 'Historial de stock: ' + row._name, ( body, close ) => {
				body.append( list.length ? h( 'table', { className: 'widefat striped' }, h( 'thead', {}, h( 'tr', {}, [ 'Fecha', 'Antes', 'Después', 'Origen', 'Usuario' ].map( ( x ) => h( 'th', {}, x ) ) ) ), h( 'tbody', {}, list.map( ( r ) => h( 'tr', {}, r.map( ( x ) => h( 'td', {}, x ) ) ) ) ) ) : h( 'p', {}, 'Sin movimientos registrados desde que se activó el plugin.' ) );
				return [ btn( 'Cerrar', close, 'button-primary' ) ];
			}, true );
		} catch ( e ) { fail( e ); }
	}

	const wanted = new URLSearchParams( location.search ).get( 'panel' ) || store.get( 'panel' );
	openPanel( G.panels[ wanted ] ? wanted : Object.keys( G.panels )[ 0 ] );
}() );

/**
 * Carrier selector of the order meta box, run with the real catalog.
 */
'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const vm = require( 'vm' );
const assert = require( 'assert' );
const { test } = require( 'node:test' );

const root = path.join( __dirname, '..', '..', 'assets', 'js' );
const SELECT = '#dianxiaomi_tracking_provider';
const NAME = '#dianxiaomi_tracking_provider_name';
const REQUIRED = '#dianxiaomi_tracking_required_fields';
const NUMBER = '#dianxiaomi_tracking_number';

function decode( html ) {
	return html.replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' ).replace( /&quot;/g, '"' ).replace( /&amp;/g, '&' );
}

/**
 * Open the box for an order. The select starts with the empty option printed by PHP.
 */
function openBox( { configured = [], provider = '', name = '', required = '' } ) {
	const values = {
		'#dianxiaomi_tracking_provider_hidden': provider,
		'#dianxiaomi_couriers_selected': JSON.stringify( configured ),
		[ NAME ]: name,
		[ REQUIRED ]: required,
		[ NUMBER ]: '',
		[ SELECT ]: '',
	};
	const markup = [];
	const visible = new Set();
	const handlers = {};

	function jQuery( selector ) {
		if ( selector && typeof selector === 'object' ) {
			return selector;
		}
		const api = {
			length: 1,
			val( next ) {
				if ( arguments.length === 0 ) {
					return values[ selector ];
				}
				values[ selector ] = next;
				return api;
			},
			on( eventName, callback ) {
				handlers[ selector + ' ' + eventName ] = callback;
				return api;
			},
			trigger( eventName ) {
				const callback = handlers[ selector + ' ' + eventName ];
				if ( callback ) {
					callback.call( api );
				}
				return api;
			},
			hide() {
				visible.delete( selector );
				return api;
			},
			show() {
				visible.add( selector );
				return api;
			},
			append( html ) {
				markup.push( html );
				if ( html.includes( 'selected="selected"' ) ) {
					values[ selector ] = decode( html.match( /value="([^"]*)"/ )[ 1 ] );
				}
				return api;
			},
			selectWoo: () => api,
			data: () => '',
			parent: () => jQuery( selector + ' parent' ),
		};
		return api;
	}
	jQuery.each = ( collection, callback ) => {
		Object.keys( collection ).forEach( ( key ) => callback.call( collection[ key ], key, collection[ key ] ) );
	};
	jQuery.isArray = Array.isArray;

	const context = vm.createContext( { jQuery } );
	for ( const file of [ 'util.js', 'couriers.js', 'admin.js', 'footer.js' ] ) {
		vm.runInContext( fs.readFileSync( path.join( root, file ), 'utf8' ), context );
	}

	return {
		values,
		visible,
		markup,
		options: markup.map( ( html ) => {
			const parts = html.match( /^<option [^<>]*value="([^"<>]*)"[^<>"]*(?:"selected")?[^<>]*>([^<>]*)<\/option>$/ );
			return parts ? [ decode( parts[ 1 ] ), decode( parts[ 2 ] ) ] : html;
		} ),
		change( selector, value ) {
			jQuery( selector ).val( value ).trigger( 'change' );
		},
	};
}

test( 'a carrier stored by the API is written as text in the selector', () => {
	const provider = 'J&copy "T" <i>x';
	const name = '<img src=x onerror="alert(1)">';
	const box = openBox( { configured: [ 'ups' ], provider, name } );
	assert.deepStrictEqual( box.options, [ [ provider, name ], [ 'ups', 'UPS' ] ] );
	assert.strictEqual( box.values[ SELECT ], provider );
} );

test( 'a carrier missing from the settings and without a stored name stays readable', () => {
	assert.deepStrictEqual( openBox( { configured: [ 'ups' ], provider: 'YunExpress' } ).options, [ [ 'ups', 'UPS' ], [ 'YunExpress', 'YunExpress' ] ] );

	const box = openBox( { configured: [ 'ups' ], provider: 'b2ceurope' } );
	assert.deepStrictEqual( box.options, [ [ 'b2ceurope', 'B2C Europe' ], [ 'ups', 'UPS' ] ] );
	assert.ok( box.visible.has( '#dianxiaomi_tracking_postal' ), 'the required postal code stayed hidden' );
} );

test( 'a configured carrier that left the catalog is still offered for its order', () => {
	const box = openBox( { configured: [ 'ups', 'old-carrier' ], provider: 'old-carrier', name: 'Old Carrier' } );
	assert.deepStrictEqual( box.options, [ [ 'old-carrier', 'Old Carrier' ], [ 'ups', 'UPS' ] ] );
	assert.strictEqual( box.values[ SELECT ], 'old-carrier' );
} );

test( 'clearing the carrier clears its name and required fields', () => {
	const box = openBox( { configured: [ 'ups', 'b2ceurope' ], provider: 'b2ceurope', name: 'B2C Europe', required: 'tracking_postal_code,tracking_destination_country' } );
	box.change( SELECT, '' );
	assert.deepStrictEqual( [ box.values[ NAME ], box.values[ REQUIRED ] ], [ '', '' ] );
	assert.ok( ! box.visible.has( '#dianxiaomi_tracking_postal' ) );

	box.change( SELECT, 'b2ceurope' );
	assert.deepStrictEqual( [ box.values[ NAME ], box.values[ REQUIRED ] ], [ 'B2C Europe', 'tracking_postal_code,tracking_destination_country' ] );
	assert.ok( box.visible.has( '#dianxiaomi_tracking_postal' ) );
} );

test( 'typing a number selects the carrier only when the store has a single one', () => {
	const single = openBox( { configured: [ 'ups' ] } );
	assert.strictEqual( single.values[ SELECT ], '' );
	single.change( NUMBER, '1Z' );
	assert.deepStrictEqual( [ single.values[ SELECT ], single.values[ NAME ] ], [ 'ups', 'UPS' ] );

	const several = openBox( { configured: [ 'ups', 'fedex' ] } );
	several.change( NUMBER, '1Z' );
	assert.strictEqual( several.values[ SELECT ], '' );
} );

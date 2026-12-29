/**
 * The message demo must follow every edit. Pasting with the mouse fires "input", never "keyup".
 */
'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const vm = require( 'vm' );
const assert = require( 'assert' );

const values = {
	'#plugin': 'dianxiaomi',
	'#couriers': '',
	'#track_message_1': 'Sent via ',
	'#track_message_2': 'Number ',
};
const handlers = {};
let demo = '';

function jQuery( selector ) {
	if ( typeof selector === 'function' ) {
		selector();
		return undefined;
	}
	const api = {
		val( next ) {
			if ( arguments.length === 0 ) {
				return values[ selector ];
			}
			values[ selector ] = next;
			return api;
		},
		on( eventNames, callback ) {
			eventNames.split( ' ' ).forEach( ( eventName ) => {
				handlers[ selector + ' ' + eventName ] = callback;
			} );
			return api;
		},
		html( next ) {
			demo = next;
			return api;
		},
		append: () => api,
		selectWoo: () => api,
		data: () => '',
		parent: () => api,
		show: () => api,
		hide: () => api,
	};
	return api;
}
jQuery.each = ( list, callback ) => list.forEach( ( item, index ) => callback( index, item ) );

const root = path.join( __dirname, '..', '..', 'assets', 'js' );
const context = vm.createContext( { jQuery } );
[ 'util.js', 'couriers.js', 'setting.js' ].forEach( ( file ) => {
	vm.runInContext( fs.readFileSync( path.join( root, file ), 'utf8' ), context );
} );
assert.strictEqual( demo, 'Sent via UPS<br/>Number 1Z0X118A0324011613' );

function edit( selector, value ) {
	values[ selector ] = value;
	const handler = handlers[ selector + ' input' ];
	if ( handler ) {
		handler();
	}
}
edit( '#track_message_1', 'Pasted ' );
assert.strictEqual( demo, 'Pasted UPS<br/>Number 1Z0X118A0324011613' );
edit( '#track_message_2', 'Code ' );
assert.strictEqual( demo, 'Pasted UPS<br/>Code 1Z0X118A0324011613' );

console.log( 'settings-regression: ok' );

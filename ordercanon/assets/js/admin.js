/* OrderCanon admin – vanilla JS, progressive enhancement only. */
( function () {
	'use strict';

	var cod = document.getElementById( 'oc_cod_only' );
	var methods = document.getElementById( 'oc_methods' );
	function syncMethods() {
		if ( ! cod || ! methods ) { return; }
		var off = cod.checked;
		methods.style.opacity = off ? '0.5' : '1';
		methods.querySelectorAll( 'input' ).forEach( function ( i ) { i.disabled = off; } );
	}
	if ( cod ) { cod.addEventListener( 'change', syncMethods ); syncMethods(); }

	var preset = document.getElementById( 'oc_timeout_preset' );
	var wrap = document.getElementById( 'oc_timeout_custom_wrap' );
	function syncTimeout() {
		if ( preset && wrap ) { wrap.style.display = preset.value === 'custom' ? '' : 'none'; }
	}
	if ( preset ) { preset.addEventListener( 'change', syncTimeout ); syncTimeout(); }

	var copy = document.getElementById( 'oc_copy_webhook' );
	var url = document.getElementById( 'oc_webhook_url' );
	if ( copy && url ) {
		copy.addEventListener( 'click', function () {
			url.select();
			if ( navigator.clipboard ) { navigator.clipboard.writeText( url.value ); } else { document.execCommand( 'copy' ); }
		} );
	}
} )();
